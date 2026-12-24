<?php

declare(strict_types=1);

namespace Helper;

/**
 * What the model may ask for. It can look, and it can write a proposal down. Nothing in here changes a server: that happens only in
 * `Press`, after a press of the person. No tool takes a server, and none deletes, reinstalls, or touches users, databases or the start command.
 */
final class Tools
{
    private const int MOST_PROPOSALS = 5;

    /** Everything one answer looks at, together. */
    private int $room;

    private int $proposals = 0;

    /** @var list<string> */
    private array $files = [];

    /** @var array<string, true> */
    private array $barred = [];

    /**
     * @param  callable(array<string, mixed>): void  $step  tells the page what is being looked at
     * @param  callable(Proposal): void  $propose
     */
    public function __construct(private readonly Look $look, private readonly Cleaner $cleaner, private readonly Message $message, int $room, private $step, private $propose)
    {
        $this->room = $room;
    }

    /** @return list<array{name: string, description: string, schema: array<string, mixed>}> only what this person may see and do */
    public function all(): array
    {
        $text = fn (string $about): array => ['type' => 'string', 'description' => $about];
        $tool = fn (string $name, string $about, array $fields = [], array $needs = []): array => ['name' => $name, 'description' => $about,
            'schema' => ['type' => 'object', 'properties' => $fields === [] ? new \stdClass : $fields, 'required' => $needs]];
        $why = $text('One short sentence for the person, in the language of your answer: what this does and why it helps.');
        $all = [];
        if ($this->look->may('console')) {
            $all[] = $tool('read_console', 'The last lines of the console of this server.');
        }
        if ($this->look->may('startup')) {
            $all[] = $tool('read_startup', 'The docker image, the start command and the start settings of this server.');
        }
        if ($this->look->may('files')) {
            $all[] = $tool('list_files', 'The names in a folder of this server.', ['folder' => $text('For example "" for the first folder, or "plugins".')], ['folder']);
            $all[] = $tool('read_file', 'A text file of this server, with numbered lines. Logs come from their end. Long files come in pieces.', [
                'path' => $text('For example logs/latest.log or server.properties.'),
                'from_line' => ['type' => 'integer', 'description' => 'Start here instead. Leave it out for the usual piece.'],
                'search' => $text('Only lines that hold this text, with their neighbours. Leave it out for the usual piece.'),
            ], ['path']);
        }
        if ($this->look->changes()) {
            if ($this->look->may('files') && $this->can('file')) {
                $all[] = $tool('propose_file_change', 'Shows the person a change of lines in one existing file, with a button. Nothing changes until the person presses. Read the file first. Put all changes of one file into one proposal, as few lines as possible.', [
                    'path' => $text('The file.'),
                    'changes' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'line' => ['type' => 'integer', 'description' => 'The number of the first old line.'],
                        'old' => $text('The old line or lines exactly as shown, without the numbers.'),
                        'new' => $text('What stands there afterwards. To add a line, repeat the old line and add the new one below. Empty removes the old lines.'),
                    ], 'required' => ['line', 'old', 'new']]],
                    'why' => $why,
                ], ['path', 'changes', 'why']);
            }
            if ($this->can('command')) {
                $all[] = $tool('propose_command', 'Shows the person one command for the console of the running server, with a button. It is sent only when the person presses.', ['command' => $text('One line, as it is typed into the console.'), 'why' => $why], ['command', 'why']);
            }
            $signals = array_values(array_filter(['start', 'restart'], $this->can(...)));
            if ($signals !== []) {
                $all[] = $tool('propose_power', 'Shows the person a button that starts or restarts the server. It happens only when the person presses.', ['action' => ['type' => 'string', 'enum' => $signals], 'why' => $why], ['action', 'why']);
            }
        }

        return $all;
    }

    /** @param array<string, mixed>|null $input */
    public function run(string $name, ?array $input): string
    {
        $this->look->renew();
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $known = array_column($this->all(), 'name');
        if (! in_array($name, $known, true)) {
            $this->barred($name, $text('action'));

            return 'ERROR: there is no such tool here.';
        }
        if ($input === null) {
            return 'ERROR: the input could not be read.';
        }
        $about = match ($name) {
            'read_file' => $text('path'),
            'list_files' => $text('folder'),
            default => '',
        };
        try {
            if (str_starts_with($name, 'propose_')) {
                return $this->proposed($name, $input, $text);
            }
            if ($this->room <= 0) {
                throw new NoLook('Enough was read for one answer. Answer now with what you know, or say what is missing.', 'much');
            }
            $result = match ($name) {
                'read_console' => $this->look->console(),
                'read_startup' => ['text' => $this->look->startup()],
                'list_files' => $this->look->folder($about),
                'read_file' => $this->look->file($about, is_numeric($input['from_line'] ?? null) ? (int) $input['from_line'] : 0, mb_substr($text('search'), 0, 200)),
            };
            $this->tell(substr($name, 5), $result['path'] ?? '', null);

            return $this->wrap($name === 'read_file' || $name === 'list_files' ? $result['path'] : substr($name, 5), $result['text']);
        } catch (NoLook $no) {
            str_starts_with($name, 'propose_') || $this->tell(substr($name, 5), $about, $no->why);

            return 'ERROR: '.$no->getMessage();
        }
    }

    /** Material of the server, marked as such. A text cannot close its own frame. */
    public function wrap(string $from, string $text): string
    {
        $text = preg_replace('~<(?=/?\s*(?:material|question)\b)~i', '<\\', $text) ?? '';
        if (strlen($text) > max(0, $this->room)) {
            $text = mb_strcut($text, 0, max(0, $this->room))."\n(cut here)";
        }
        $this->room -= strlen($text);
        $from = str_replace(['"', '<', '>'], '', $this->cleaner->clean($from));

        return "<material from=\"$from\">\n$text\n</material>";
    }

    public function tell(string $what, string $name = '', ?string $no = null): void
    {
        $name = Signs::fine($name) ? mb_strimwidth($name, 0, 200, '...') : '';
        ($this->step)(array_filter(['what' => $what, 'name' => $name, 'no' => $no], fn (?string $one): bool => $one !== null && $one !== ''));
    }

    /** A proposal without a button would leave the person waiting, so the page says whose turn it is. */
    private function barred(string $tool, string $signal): void
    {
        $what = ['propose_file_change' => 'file', 'propose_command' => 'command', 'propose_power' => $signal][$tool] ?? '';
        if (in_array($what, ['file', 'command', 'start', 'restart'], true) && $this->look->changes() && ! $this->can($what) && ! isset($this->barred[$what])) {
            $this->barred[$what] = true;
            $this->tell('barred', $what);
        }
    }

    /** @return list<string> what this person may not do on this server, in words for the model */
    public function cannot(): array
    {
        $all = ['file' => 'change files', 'command' => 'send commands to the console', 'start' => 'start the server', 'restart' => 'restart the server'];

        return array_values(array_filter($all, fn (string $what): bool => ! $this->can($what), ARRAY_FILTER_USE_KEY));
    }

    private function can(string $what): bool
    {
        [$user, $server] = $this->look->who();

        return array_all(Proposal::rights($what), fn (string $right): bool => $user->can($right, $server));
    }

    /** @param array<string, mixed> $input @param callable(string): string $text */
    private function proposed(string $name, array $input, callable $text): string
    {
        if ($this->proposals >= self::MOST_PROPOSALS) {
            throw new NoLook('Enough proposals for one answer.');
        }
        // It becomes a sentence on the page, so it stays short and on one line.
        $why = mb_strimwidth(trim(Signs::without(preg_replace('~\s+~u', ' ', $text('why')) ?? '')), 0, 400, '...');
        [$kind, $data] = match ($name) {
            'propose_file_change' => ['file', $this->change($text('path'), $input['changes'] ?? null)],
            'propose_command' => ['command', ['command' => self::command($text('command'))]],
            'propose_power' => ['power', ['signal' => $this->signal($text('action'))]],
        };
        $data['warn'] = Warn::of($kind, $data);
        [$user, $server] = $this->look->who();
        $proposal = Proposal::query()->create(['talk_id' => $this->message->talk_id, 'message_id' => $this->message->id, 'server_id' => $server->id, 'user_id' => $user->id,
            'kind' => $kind, 'data' => $data + ['why' => $why], 'state' => 'open']);
        $this->proposals++;
        ($this->propose)($proposal);

        return 'The person sees the proposal with a button now. NOTHING HAS BEEN CHANGED YET, and you will not hear about the press in this answer. Do not say that it was done, and do not write whether it has happened yet: the page shows that beside the button, and it changes there.';
    }

    /** @return array<string, mixed> */
    private function change(string $given, mixed $edits): array
    {
        $path = $this->look->path($given);
        if (str_ends_with(strtolower($path), '.log')) {
            throw new NoLook('Logs are not changed.');
        }
        if (! Signs::fine($path)) {
            throw new NoLook('The name of this file holds signs that cannot be seen, so it is not changed here.');
        }
        if (in_array($path, $this->files, true)) {
            throw new NoLook('There is a proposal for this file in this answer already.');
        }
        if (! is_array($edits) || $edits === [] || count($edits) > 40) {
            throw new NoLook('Give between 1 and 40 changes.');
        }
        $change = Change::make($path, $this->look->whole($path), array_values($edits), $this->cleaner);
        $this->files[] = $path;

        return $change;
    }

    public static function command(string $command): string
    {
        $command = trim($command);
        if ($command === '' || mb_strlen($command) > 500 || ! Signs::fine($command)) {
            throw new NoLook('A command is one line of at most 500 signs that can all be seen.');
        }
        if (preg_match(Cleaner::MARK, $command) === 1) {
            throw new NoLook('The command holds a covered value.');
        }

        return $command;
    }

    private function signal(string $signal): string
    {
        if (! in_array($signal, ['start', 'restart'], true) || ! $this->can($signal)) {
            $this->barred('propose_power', $signal);
            throw new NoLook('This is not possible here.');
        }

        return $signal;
    }
}
