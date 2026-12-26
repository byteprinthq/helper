<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The page of a server. Everybody sees only the own talks, administrators included. */
final class HelperController
{
    public function index(Request $request, Server $server): JsonResponse
    {
        [$user, $closed] = $this->who($request, $server);

        return new JsonResponse([
            'closed' => $closed,
            'service' => $closed === null ? $this->service() : null,
            'looks' => Rules::looks($user, $server),
            'changes' => Rules::changes($server),
            // Only where a plan sets a number: said before it is reached.
            'today' => $closed === null && ($most = Rules::planned($server)) > 0 ? ['used' => Count::ofServer($server->id), 'most' => Rules::perServer($server)] : null,
            'left' => $closed === null ? Count::left($user->id, $server->id, Rules::perServer($server)) : 0,
            'limit' => $closed === null ? Count::said($user->id, $server->id, Rules::perServer($server)) : null,
            'days' => Rules::number('keep_days'),
            'talks' => $this->mine($user, $server)->orderByDesc('updated_at')->orderByDesc('id')->limit(100)->get()
                ->map(fn (Talk $talk): array => ['id' => $talk->id, 'title' => $talk->title, 'at' => $talk->updated_at?->toIso8601ZuluString()]),
        ]);
    }

    public function show(Request $request, Server $server, int $talk): JsonResponse
    {
        [$user] = $this->who($request, $server);

        return new JsonResponse($this->talk($this->find($user, $server, $talk), $user, $server));
    }

    /** What Logs found, for somebody who comes from there. Only asked for then. */
    public function finding(Request $request, Server $server): JsonResponse
    {
        [$user, $closed] = $this->who($request, $server);
        $this->open($closed);
        $asked = $request->validate(['id' => ['required', 'string', 'max:64']]);
        $look = new Look($server, $user, Rules::looks($user, $server), new Cleaner(Cleaner::secrets($server)));
        $found = array_find(Finding::of($server, $user, $look), fn (array $one): bool => $one['id'] === $asked['id']);

        // Inside a word of its own: a bare null would arrive as {}.
        return new JsonResponse(['found' => $found === null ? null : ['id' => $found['id'], 'title' => $found['title'], 'level' => $found['level']]]);
    }

    /** The text that would go to the service. Nothing goes, and nothing is counted. */
    public function preview(Request $request, Server $server): JsonResponse
    {
        [$user, $closed] = $this->who($request, $server);
        $this->open($closed);
        [$text, $looks, $talk, $about] = $this->asked($request, $user, $server, false);
        $talk ??= new Talk;

        return new JsonResponse((new Answer($talk, new Message, $server, $user, static function (): void {}))->preview($text, $looks, $about));
    }

    /** What went to the service for one answer of this person. */
    public function sent(Request $request, Server $server, int $message): JsonResponse
    {
        [$user] = $this->who($request, $server);
        $found = Message::query()->whereKey($message)->whereIn('talk_id', $this->mine($user, $server)->select('id'))->first() ?? throw new Trouble('gone', 404);

        return new JsonResponse($found->sent ?? throw new Trouble('gone', 404));
    }

    /** @return array{string, list<string>, Talk|null, string|null} */
    private function asked(Request $request, User $user, Server $server, bool $needed): array
    {
        $asked = $request->validate(['text' => [$needed ? 'required' : 'nullable', 'string', 'max:4000'], 'talk' => ['nullable', 'integer'], 'looks' => ['present', 'array', 'max:3'], 'looks.*' => ['string', 'in:console,files,startup'], 'logs' => ['nullable', 'string', 'max:64']]);

        return [(string) ($asked['text'] ?? ''), array_values(array_intersect($asked['looks'], Rules::looks($user, $server))), isset($asked['talk']) ? $this->find($user, $server, (int) $asked['talk']) : null, $asked['logs'] ?? null];
    }

    /** The answer comes as it is written, one line of JSON each. The last line is `end`. It goes on when the page is closed; only "stop" ends it. */
    public function ask(Request $request, Server $server): StreamedResponse
    {
        [$user, $closed] = $this->who($request, $server);
        $this->open($closed);
        [$text, $looks, $talk, $about] = $this->asked($request, $user, $server, true);

        // One question at a time for each person, and only so many at once that the panel has people left for other work.
        $mine = Cache::lock("helper:person:$user->id", 200);
        if (! $mine->get()) {
            throw new Trouble('one_at_a_time', 429);
        }
        $slot = null;
        for ($n = 0; $slot === null && $n < min(4, Rules::number('at_once')); $n++) {
            $lock = Cache::lock("helper:slot:$n", 200);
            $slot = $lock->get() ? $lock : null;
        }
        try {
            if ($slot === null) {
                throw new Trouble('busy', 429);
            }
            Count::take($user->id, $server->id, Rules::perServer($server));
            $talk ??= Talk::query()->create(['server_id' => $server->id, 'user_id' => $user->id, 'title' => mb_strimwidth(trim(preg_replace('~[\p{C}\s]+~u', ' ', $text) ?? ''), 0, 80, '...')]);
            $question = $talk->messages()->create(['who' => 'person', 'text' => $text, 'state' => 'done']);
            $answer = $talk->messages()->create(['who' => 'model', 'text' => '', 'steps' => [], 'state' => 'writing']);
            $talk->touch();
        } catch (\Throwable $problem) {
            $mine->release();
            $slot?->release();
            throw $problem;
        }

        return new StreamedResponse(function () use ($talk, $question, $answer, $server, $user, $text, $about, $looks, $mine, $slot): void {
            ignore_user_abort(true);
            set_time_limit(230);
            $emit = function (?array $line): void {
                if (connection_aborted()) {
                    return;
                }
                echo $line === null ? '' : json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };
            try {
                $emit(['talk' => ['id' => $talk->id, 'title' => $talk->title, 'at' => $talk->updated_at?->toIso8601ZuluString()], 'question' => $question->shown(), 'answer' => $answer->shown()]);
                (new Answer($talk, $answer, $server, $user, $emit))->write($text, $looks, $about);
            } finally {
                $mine->release();
                $slot->release();
            }
        }, headers: ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function stop(Request $request, Server $server, int $message): Response
    {
        [$user] = $this->who($request, $server);
        $found = Message::query()->whereKey($message)->whereIn('talk_id', $this->mine($user, $server)->select('id'))->first() ?? throw new Trouble('gone', 404);
        if ($found->state === 'writing') {
            Cache::put(Answer::stopKey($found->id), 1, 300);
        }

        return new Response(status: 204);
    }

    public function delete(Request $request, Server $server, int $talk): Response
    {
        [$user] = $this->who($request, $server);
        $found = $this->find($user, $server, $talk);
        $this->end($found);
        $found->delete();

        return new Response(status: 204);
    }

    public function clear(Request $request, Server $server): Response
    {
        [$user] = $this->who($request, $server);
        foreach ($this->mine($user, $server)->get() as $talk) {
            $this->end($talk);
            $talk->delete();
        }

        return new Response(status: 204);
    }

    public function run(Request $request, Server $server, int $proposal): JsonResponse
    {
        [$user, $closed] = $this->who($request, $server);
        $this->open($closed);
        if (! Rules::changes($server)) {
            throw new Trouble('no_changes', 403);
        }

        return new JsonResponse((new Press($server, $user))->run($proposal)->shown($user, $server));
    }

    /** Works also when the owner has switched the helper off: what was done can be taken back. */
    public function undo(Request $request, Server $server, int $proposal): JsonResponse
    {
        [$user] = $this->who($request, $server);

        return new JsonResponse((new Press($server, $user))->undo($proposal)->shown($user, $server));
    }

    /** @return array{User, string|null} */
    private function who(Request $request, Server $server): array
    {
        $user = $request->user();
        Rules::need($user, $server, Rules::RIGHT);

        return [$user, Rules::closed($user, $server)];
    }

    private function open(?string $closed): void
    {
        if ($closed !== null) {
            throw new Trouble("closed_$closed", 403);
        }
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Talk> */
    private function mine(User $user, Server $server): \Illuminate\Database\Eloquent\Builder
    {
        // Talks whose time is over are gone, also when nothing has cleaned up while the extension was off.
        return Talk::query()->where('user_id', $user->id)->where('server_id', $server->id)->where('updated_at', '>=', now()->subDays(Rules::number('keep_days')));
    }

    private function find(User $user, Server $server, int $talk): Talk
    {
        return $this->mine($user, $server)->find($talk) ?? throw new Trouble('gone', 404);
    }

    /** An answer that is still being written for a talk that goes. */
    private function end(Talk $talk): void
    {
        foreach ($talk->messages()->where('state', 'writing')->pluck('id') as $id) {
            Cache::put(Answer::stopKey((int) $id), 1, 300);
        }
    }

    /** @return array<string, mixed> */
    private function talk(Talk $talk, User $user, Server $server): array
    {
        return ['id' => $talk->id, 'title' => $talk->title, // What was sent can be large and is asked for by its own press.
            'messages' => $talk->messages()->select(['id', 'talk_id', 'who', 'text', 'steps', 'state', 'problem', 'created_at', 'updated_at'])->selectRaw('sent is not null as has_sent')->get()->map(fn (Message $one): array => $one->shown()),
            'proposals' => $talk->proposals()->get()->map(fn (Proposal $one): array => $one->shown($user, $server))];
    }

    /** Who gets the texts, in the words a person needs. The address of the owner's own machine stays with the owner. @return array<string, mixed> */
    private function service(): array
    {
        $own = (bool) Rules::get('own');

        return ['kind' => Rules::get('service'), 'own' => $own, 'host' => $own ? null : parse_url((string) Rules::get('address'), PHP_URL_HOST), 'model' => Rules::get('model')];
    }
}
