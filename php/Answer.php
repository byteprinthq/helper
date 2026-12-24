<?php

declare(strict_types=1);

namespace Helper;

use Closure;
use Helper\Services\Turn;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** Writes one answer: ask the model, let it look, ask again, until it has said what it wants to say. */
final class Answer
{
    /** All of it together. The web server of the panel waits 300 seconds. */
    private const int SECONDS = 170;

    private const int ROUNDS = 8;

    private const int HISTORY = 12;

    /** Nobody reads more, and it is kept in the database. */
    private const int LETTERS = 100_000;

    private float $until;

    private float $saved = 0;

    private float $asked = 0;

    private float $alive = 0;

    private bool $stop = false;

    /** @var list<array<string, mixed>> */
    private array $steps = [];

    private string $text = '';

    /** @param Closure(array<string, mixed>|null): void $emit one line for the page; null only keeps the connection open */
    public function __construct(private readonly Talk $talk, private readonly Message $message, private readonly Server $server, private readonly User $user, private readonly Closure $emit) {}

    public static function stopKey(int $message): string
    {
        return "helper:stop:$message";
    }

    /** @param list<string> $looks what the person lets it look at */
    public function write(string $question, array $looks): void
    {
        $this->until = microtime(true) + self::SECONDS;
        $in = $out = 0;
        $problem = null;
        try {
            $cleaner = new Cleaner(Cleaner::secrets($this->server));
            $look = new Look($this->server, $this->user, $looks, $cleaner);
            $own = Rules::get('service') === 'ollama';
            // A small window of a model on the own machine is full soon. About two and a half letters are one token.
            $room = $own ? (int) (Rules::number('context') * 1.2) : 120_000;
            $tools = new Tools($look, $cleaner, $this->message, $room, $this->step(...), $this->propose(...));
            $without = Cache::get($this->toolless()) === true;
            for ($round = 0; ; $round++) {
                if ($round === 0) {
                    $conversation = [...$this->history($cleaner, $own ? 4 : self::HISTORY), ['who' => 'person', 'text' => $this->question($question, $tools, $look, $cleaner, $without)]];
                }
                // The tools follow what is allowed right now. The rules stay as they were at the first request: what a model thought is bound to them.
                $look->still();
                $all = $without ? [] : $tools->all();
                $system = $round > 0 ? $system : Prompt::system($this->user->language, array_values(array_filter(['console', 'files', 'startup'], $look->may(...))), ! $without, $tools->cannot());
                try {
                    $turn = $this->ask($system, $conversation, $all);
                } catch (Trouble $no) {
                    // Many small models cannot use tools. Then they get the usual material at once and only answer.
                    if ($no->reason !== 'no_tools' || $without) {
                        throw $no;
                    }
                    Cache::put($this->toolless(), $without = true, now()->addDay());
                    $round = -1;

                    continue;
                }
                $in += $turn->in;
                $out += $turn->out;
                if ($turn->stopped) {
                    break;
                }
                if ($turn->end !== '') {
                    $problem = $turn->end === 'refused' ? 'service_refused' : 'cut';
                    break;
                }
                if ($turn->calls === []) {
                    break;
                }
                if ($round >= self::ROUNDS) {
                    $problem = 'too_many_looks';
                    break;
                }
                $results = [];
                foreach ($turn->calls as $n => $call) {
                    $results[] = ['id' => $call['id'], 'name' => $call['name'], 'text' => match (true) {
                        $this->stop || ! $this->on() => 'ERROR: stopped by the person.',
                        $n >= 8, $round === self::ROUNDS - 1 => 'ERROR: enough looks. Answer now with what you know.',
                        default => $tools->run($call['name'], $call['input']),
                    }];
                }
                if ($this->stop) {
                    break;
                }
                $conversation = [...$conversation, ['who' => 'model', 'text' => $turn->text, 'turn' => $turn], ['who' => 'looks', 'results' => $results]];
                if ($this->text !== '' && ! str_ends_with($this->text, "\n\n")) {
                    $this->say("\n\n");
                }
            }
            if ($problem === null && ! $this->stop && trim($this->text) === '' && ! $this->message->newQuery()->whereKey($this->message->id)->whereExists(fn ($query) => $query->from('helpx_proposals')->whereColumn('message_id', 'helpx_messages.id'))->exists()) {
                $problem = 'empty';
            }
        } catch (Trouble $no) {
            $problem = $no->reason;
        } catch (Throwable $error) {
            report($error);
            $problem = 'failed';
        }
        $this->stop = $this->stop || Cache::pull(self::stopKey($this->message->id)) !== null;
        $this->message->forceFill(['text' => rtrim($this->text), 'steps' => $this->steps, 'state' => $problem !== null ? 'failed' : ($this->stop ? 'stopped' : 'done'), 'problem' => $problem])->save();
        Count::add($this->user->id, $this->server->id, 0, $in, $out);
        if ($problem !== null && $this->text === '' && $out === 0) {
            Count::back($this->user->id, $this->server->id);
        }
        ($this->emit)(['end' => $this->message->shown(), 'left' => Count::left($this->user->id, $this->server->id, Rules::perServer($this->server)), 'limit' => Count::said($this->user->id, $this->server->id, Rules::perServer($this->server))]);
    }

    /** @param list<array<string, mixed>> $conversation @param list<array<string, mixed>> $tools */
    private function ask(string $system, array $conversation, array $tools): Turn
    {
        $left = (int) floor($this->until - microtime(true));
        if ($left < 5) {
            throw new Trouble('too_slow', 504);
        }

        return Rules::service()->ask($system, $conversation, $tools, $left, $this->say(...), $this->on(...));
    }

    private function toolless(): string
    {
        return 'helper:toolless:'.md5(Rules::get('address').'|'.Rules::get('model'));
    }

    /** The question with what is always worth a look. */
    private function question(string $question, Tools $tools, Look $look, Cleaner $cleaner, bool $all): string
    {
        $parts = [$tools->wrap('state', $look->state())];
        $before = $this->talk->proposals()->get()->map(fn (Proposal $one): string => $one->kind.' '.($one->data['path'] ?? $one->data['command'] ?? $one->data['signal']).': '
            .(['open' => 'the person has not pressed it', 'done' => 'the person pressed it, it was done', 'undone' => 'was done and then undone'][$one->state] ?? 'unclear'))->take(-10)->implode("\n");
        if ($before !== '') {
            $parts[] = $tools->wrap('earlier proposals', $cleaner->clean($before));
        }
        $this->steps === [] && $tools->tell('state');
        if ($all) {
            foreach (['console' => 'read_console', 'startup' => 'read_startup'] as $what => $name) {
                if ($look->may($what)) {
                    $parts[] = $tools->run($name, []);
                }
            }
            // The two files most games of this kind have. When they are not there, nothing is said about it.
            foreach ($look->may('files') ? ['logs/latest.log', 'server.properties'] : [] as $path) {
                try {
                    $look->readable($path);
                    $parts[] = $tools->run('read_file', ['path' => $path]);
                } catch (NoLook) {
                }
            }
        }

        return implode("\n", $parts)."\n<question>\n".$cleaner->clean(Utf8::fix($question))."\n</question>";
    }

    /** @return list<array{who: string, text: string}> earlier questions with their answers, only what was said */
    private function history(Cleaner $cleaner, int $most): array
    {
        $all = $this->talk->messages()->where('id', '<', $this->message->id)->get()->all();
        array_pop($all);   // the question itself
        $pairs = [];
        for ($n = 0; $n + 1 < count($all); $n++) {
            [$one, $two] = [$all[$n], $all[$n + 1]];
            if ($one->who === 'person' && $two->who === 'model' && trim($two->text) !== '') {
                $pairs[] = [['who' => 'person', 'text' => mb_strcut($cleaner->clean($one->text), 0, 6000)], ['who' => 'model', 'text' => mb_strcut($cleaner->clean($two->text), 0, 6000)]];
            }
        }

        return array_merge(...array_slice($pairs, -intdiv($most, 2)));
    }

    private function say(string $text): void
    {
        if (strlen($this->text) + strlen($text) > self::LETTERS) {
            throw new Trouble('too_large', 502);
        }
        $this->text .= $text;
        ($this->emit)(['text' => $text]);
        $this->save();
    }

    /** @param array<string, mixed> $step */
    private function step(array $step): void
    {
        $this->steps[] = $step;
        ($this->emit)(['step' => $step]);
        $this->saved = 0;
        $this->save();
    }

    private function propose(Proposal $proposal): void
    {
        ($this->emit)(['proposal' => $proposal->shown($this->user, $this->server)]);
    }

    private function save(): void
    {
        if (microtime(true) - $this->saved > 1.5) {
            $this->saved = microtime(true);
            $this->message->forceFill(['text' => $this->text, 'steps' => $this->steps, 'updated_at' => now()])->save();
        }
    }

    /** Whether to go on. Asked often, looks twice a second. */
    private function on(): bool
    {
        $now = microtime(true);
        if (! $this->stop && $now - $this->asked > 0.5) {
            $this->asked = $now;
            $this->stop = Cache::get(self::stopKey($this->message->id)) !== null;
            if ($now - $this->alive > 8) {
                $this->alive = $now;
                ($this->emit)(null);
                Message::query()->whereKey($this->message->id)->update(['updated_at' => now()]);
            }
        }

        return ! $this->stop;
    }
}
