<?php

// Part of tests/panel.php: what is taken away while an answer is being written, or while a proposal is open, counts at once.
use Helper\Proposal;
use Helper\Rules;
use Helper\Talk;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Servers\ReadsServerLogs;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;

$all->forceFill(['language' => 'en'])->save();
$write('/server.properties', "motd=Marker-in-the-file\nmax-players=20\n");
$rights = Subuser::query()->where('server_id', $server->id)->where('user_id', $all->id)->value('permissions');
$back = function () use ($server, $all, $rights, $use): void {
    Server::query()->whereKey($server->id)->update(['status' => null]);
    Subuser::query()->where('server_id', $server->id)->where('user_id', $all->id)->delete();
    Subuser::query()->forceCreate(['user_id' => $all->id, 'server_id' => $server->id, 'permissions' => $rights]);
    $use('anthropic');
};
/** The pretended service does it after it was asked and before it answers. */
$first = fn (string $what): array => ['first' => __DIR__."/taker.php $what $server->id $all->id"];
$file = $call('read_file', ['path' => 'server.properties']);
$everything = ['helper' => 'not_allowed', 'person' => 'not_allowed', 'suspended' => 'closed_not_here', 'off' => 'closed_off', 'owners' => 'closed_not_you', 'servers' => 'closed_not_here'];
foreach ($everything as $what => $reason) {
    $back();
    $plan($first($what) + ['calls' => [$file]], ['text' => 'never']);
    $got = $say('x');
    $is("$what gone while it answers: nothing more is sent, nothing is looked at", [Rules::say($reason), 1, []], [$got['end']['problem'], count($heard()), array_values(array_filter($got['steps'], fn (array $step): bool => $step['what'] === 'file'))]);
}
$back();
$plan($first('files') + ['calls' => [$file]], ['text' => 'ok']);
$got = $say('x');
$is('the right to files gone before the look', ['done', false, false], [$got['end']['state'], str_contains((string) json_encode($heard()), 'Marker-in-the-file'), in_array('read_file', array_column($heard()[1]['body']['tools'] ?? [], 'name'), true)]);
$back();
$plan(['calls' => [$file]], $first('files') + ['calls' => [$call('read_console')]], ['text' => 'never']);
$got = $say('x');
$is('gone after the look: what was read is not sent again', [Rules::say('not_allowed'), 2], [$got['end']['problem'], count($heard())]);
$back();
$plan($first('look-files') + ['calls' => [$file]], ['text' => 'ok']);
$say('x');
$is('the owner closes the files', false, str_contains((string) json_encode($heard()), 'Marker-in-the-file'));
$back();
$plan($first('update') + ['calls' => [$call('propose_file_change', ['path' => 'server.properties', 'why' => 'x', 'changes' => [['line' => 2, 'old' => 'max-players=20', 'new' => 'max-players=5']]])]], ['text' => 'ok']);
$is('the right to change files gone: no proposal', [], $say('x')['proposals']);

// An open proposal
$back();
$propose = fn (): array => ['calls' => [$call('propose_file_change', ['path' => 'server.properties', 'why' => 'x', 'changes' => [['line' => 2, 'old' => 'max-players=20', 'new' => 'max-players=5']]])]];
$plan($propose(), ['text' => 'ok']);
$id = $say('x')['proposals'][0]['id'] ?? 0;
$use('anthropic', ['files' => false]);
$is('"Files" off stops an open proposal', [409, Rules::say('press_closed'), "motd=Marker-in-the-file\nmax-players=20\n"], [$ask($all, 'POST', "/proposals/$id/run"), $why(), $read('/server.properties')]);
$use('anthropic');
$is('on again', [200, 'done'], [$ask($all, 'POST', "/proposals/$id/run"), $json('state')]);
$use('anthropic', ['files' => false]);
$is('what was done can still be taken back', [200, "motd=Marker-in-the-file\nmax-players=20\n"], [$ask($all, 'POST', "/proposals/$id/undo"), $read('/server.properties')]);

// The page gets marks for what cannot be seen, and says so.
$use('anthropic');
$write('/server.properties', "motd=a\rb\u{202E}c\nmax-players=20\n");
$plan(['calls' => [$call('propose_file_change', ['path' => 'server.properties', 'why' => "x\u{202E}y", 'changes' => [['line' => 1, 'old' => "motd=a\rb\u{202E}c", 'new' => 'motd=abc']]])]], ['text' => 'ok']);
$one = $say('x')['proposals'][0] ?? [];
$is('marks', [[[['motd=a'], ['CR', true], ['b'], ['U+202E', true], ['c']]], [[['motd=abc']]], ['signs'], 'xy'], [$one['hunks'][0]['before'] ?? null, $one['hunks'][0]['after'] ?? null, $one['warn'] ?? null, $one['why'] ?? null]);

// The console is cleaned as a whole and cut afterwards, between lines.
$secret = 'Zq7rVn2Kp9Lw';
foreach (['a value' => ["password: $secret".str_repeat('x', 200)], 'a key' => ['-----BEGIN PRIVATE KEY-----', ...array_fill(0, 40, str_repeat("Ab3$secret", 4)), '-----END PRIVATE KEY-----']] as $name => $held) {
    // Tried with every shift, so that the cut falls into each part of it once.
    foreach (range(0, 220, 11) as $shift) {
        $tail = str_repeat('y', 100);
        $lines = [...array_fill(0, 40, 'start'), ...$held, ...array_fill(0, intdiv(24_000 - $shift, 101), $tail)];
        $app->bind(ReadsServerLogs::class, fn () => new class($lines) implements ReadsServerLogs
        {
            public function __construct(private array $lines) {}

            public function read(Server $server, int $size = 100): array
            {
                return $this->lines;
            }
        });
        $plan(['calls' => [$call('read_console')]], ['text' => 'ok']);
        $say('x');
        $text = (string) json_encode($heard()[1]['body']['messages'] ?? '');
        $is("console cut in $name, $shift", [false, false], [str_contains($text, 'Kp9Lw'), str_contains($text, str_repeat('x', 30))]);
    }
}
$app->bind(ReadsServerLogs::class, $logs);

// What the service refuses counts from the fourth time on.
DB::table('helpx_use')->delete();
Cache::forget("helper:back:$all->id:".now()->toDateString());
$plan(...array_fill(0, 5, ['status' => 401, 'body' => ['error' => ['type' => 'authentication_error', 'message' => 'no']]]));
$counts = [];
for ($n = 0; $n < 5; $n++) {
    $say('x');
    $counts[] = (int) DB::table('helpx_use')->where('user_id', $all->id)->sum('questions');
}
$is('refused questions', [0, 0, 0, 1, 2], $counts);
Cache::forget("helper:back:$all->id:".now()->toDateString());

$is('at most four at once', [true, 200], [$save(['at_once' => 5]) >= 400, $save(['at_once' => 4])]);

// Old talks go also while the helper is off, and nobody sees them before.
$back();
Talk::query()->where('server_id', $server->id)->update(['updated_at' => now()->subDays(31)]);
$is('old talks are not shown', [200, []], [$ask($all, 'GET'), $json('talks')]);
$save(['on' => false]);
Artisan::call('helper:clean');
$is('and go while the helper is off', 0, Talk::query()->where('server_id', $server->id)->count());
