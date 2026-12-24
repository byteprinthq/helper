<?php

// Part of tests/panel.php: settings, all three formats, proposals, rights.
use Helper\Proposal;
use Helper\Rules;
use Helper\Talk;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

$files = Daemon::server($server)->files();
$write = fn (string $path, string $text) => $files->putContent($path, $text);
$read = fn (string $path): string => (string) $files->getContent($path);
$far = Daemon::server($other)->files();
$far->putContent('/server.properties', "motd=other server\nserver-ip=1.2.3.4\n");
$ask = fn (?User $user, string $method, string $path = '', array $given = []): int => $send($method, "/api/client/servers/$server->uuid/extensions/helper$path", $user, $given);
/** Asks a question; gives back all lines of the answer. */
$say = function (string $text, ?User $user = null, array $looks = ['console', 'files', 'startup'], ?int $talk = null) use ($ask, &$body, $all): array {
    $code = $ask($user ?? $all, 'POST', '/ask', ['text' => $text, 'talk' => $talk, 'looks' => $looks]);
    $lines = $code === 200 ? array_values(array_filter(array_map(fn (string $line): ?array => json_decode($line, true), explode("\n", $body)))) : [];
    $of = fn (string $what): array => array_values(array_filter(array_column($lines, $what), fn ($one) => $one !== null));

    return ['code' => $code, 'text' => implode('', $of('text')), 'steps' => $of('step'), 'proposals' => $of('proposal'), 'end' => $of('end')[0] ?? null, 'talk' => $of('talk')[0]['id'] ?? null, 'answer' => $of('answer')[0]['id'] ?? null];
};
$save = fn (array $some, ?User $by = null): int => $send('PUT', '/api/admin/extensions/helper', $by ?? $admin, $some + ['forget' => false] + Rules::DEFAULTS);
$use = function (string $kind, array $some = []) use ($save, $settings, $port): int {
    $here = ['anthropic' => "http://127.0.0.1:$port", 'openai' => "http://127.0.0.1:$port/v1", 'ollama' => "http://127.0.0.1:$port"][$kind];
    $code = $save($some + ['on' => true, 'service' => $kind, 'own' => $kind !== 'anthropic', 'model' => 'pretended', 'key' => KEY, 'per_person' => 100000, 'per_server' => 100000, 'per_day' => 100000, 'per_month' => 100000,
        'address' => $kind === 'anthropic' ? 'https://api.anthropic.com' : $here]);
    // The page allows a machine of one's own only for the other two formats. The pretended Anthropic is entered past it, before anything is asked.
    $kind === 'anthropic' && $settings->setMany(['own' => true, 'address' => $here]);

    return $code;
};

// Off from the start: nothing goes out.
foreach ([...array_keys(Rules::DEFAULTS), 'key'] as $name) {
    $settings->forget($name);
}
$plan(['text' => 'never']);
$is('off', [200, 'off', null, []], [$ask($all, 'GET'), $json('closed'), $json('service'), $json('talks')]);
$is('off: no question', [403, [], 0], [$say('hello')['code'], $heard(), Talk::query()->where('server_id', $server->id)->count()]);
$is('off: no test', true, $send('POST', '/api/admin/extensions/helper/test', $admin) >= 400 && $heard() === []);

// The owner's settings
$is('settings are for administrators', [403, 403, 403, 403], [$send('GET', '/api/admin/extensions/helper', $owner), $save([], $owner), $send('POST', '/api/admin/extensions/helper/test', $owner), $send('GET', '/api/admin/extensions/helper/servers', $owner)]);
foreach (['on without a service' => ['on' => true], 'on without a key' => ['on' => true, 'service' => 'anthropic', 'model' => 'x'], 'http without own machine' => ['service' => 'openai', 'address' => 'http://api.example.com/v1'], 'address with a key in it' => ['service' => 'openai', 'address' => 'https://a.example/v1?key=1'],
    'address with a name' => ['service' => 'openai', 'address' => 'https://a:b@a.example'], 'other service' => ['service' => 'something'], 'no limit' => ['per_day' => 0], 'huge' => ['per_day' => 1e12], 'who' => ['who' => 'everybody'], 'a server that is none' => ['servers' => ['x']],
    'everything' => ['patterns' => ['*']], 'up' => ['patterns' => ['../*.txt']], 'keep' => ['keep_days' => 9999], 'long' => ['extra' => str_repeat('a', 5000)], 'key with a line' => ['service' => 'openai', 'address' => 'https://a.example/v1', 'key' => "a\r\nX: b"]] as $name => $bad) {
    $code = $save($bad);
    $is("not saved: $name", true, $code >= 400 && $code < 500 && $why() !== '');
}
$is('saved', 200, $use('anthropic'));
$is('the key never comes back', [true, false], [$json('key'), str_contains($body, KEY)]);
$row = DB::table('extension_settings')->where('extension', 'helper')->where('key', 'key')->first();
$is('the key is encrypted in the database', [true, false], [$row !== null, str_contains((string) json_encode($row), KEY)]);
$is('another place, no key', [true, true], [$save(['on' => true, 'service' => 'anthropic', 'address' => 'https://other.example', 'model' => 'x']) >= 400, $save(['on' => true, 'service' => 'anthropic', 'address' => 'https://api.anthropic.com', 'model' => 'x', 'forget' => true]) >= 400]);
$is('Anthropic is never a machine of one\'s own', true, $save(['on' => true, 'service' => 'anthropic', 'address' => "http://127.0.0.1:$port", 'own' => true, 'key' => KEY, 'model' => 'x']) >= 400);
$use('openai');
$is('the same place keeps it', [200, true], [$save(['on' => true, 'service' => 'openai', 'address' => "http://127.0.0.1:$port/x", 'own' => true, 'model' => 'x']), $json('key')]);
$is('a new place forgets it', [200, false], [$save(['service' => 'openai', 'address' => 'https://other.example/v1', 'model' => 'x']), $json('key')]);
$is('servers to choose', [200, ['Helper other', 'Helper test']], [$send('GET', '/api/admin/extensions/helper/servers', $admin, ['search' => 'Helper ']), array_column($json(), 'name')]);

// Each format: look, answer, propose
foreach (['openai', 'ollama', 'anthropic'] as $kind) {
    $use($kind);
    $write('/server.properties', "motd=Hi\nserver-ip=203.0.113.77\nrcon.password=Geheim-4711\nmax-players=20\n");
    $plan(['calls' => [$call('ready')]]);
    $is("$kind: test", [200, true, true], [$send('POST', '/api/admin/extensions/helper/test', $admin), $json('fine'), $json('tools')]);
    $is("$kind: the test holds nothing of a server", false, str_contains((string) json_encode($heard()), 'Helper test'));
    $plan(['text' => 'I am looking. ', 'calls' => [$call('read_file', ['path' => 'server.properties']), $call('list_files', ['folder' => ''])]],
        ['text' => 'The address is wrong. Überall ✓ العربية', 'calls' => [$call('propose_file_change', ['path' => 'server.properties', 'changes' => [['line' => 2, 'old' => 'server-ip=[address 1]', 'new' => 'server-ip=']], 'why' => 'Because.'])]],
        ['text' => 'Press it.']);
    $got = $say('Why did it not start?');
    $is("$kind: words", "I am looking. \n\nThe address is wrong. Überall ✓ العربية\n\nPress it.", $got['text']);
    $is("$kind: the end holds the same", [$got['text'], 'done', null], [$got['end']['text'] ?? null, $got['end']['state'] ?? null, $got['end']['problem'] ?? null]);
    $is("$kind: steps", ['state', 'file server.properties', 'files'], array_map(fn (array $one): string => trim($one['what'].' '.($one['name'] ?? '')), $got['steps']));
    $is("$kind: proposal", [[['line' => 2, 'before' => ['server-ip=203.0.113.77'], 'after' => ['server-ip=']]], 'open', true, false], [$plain($got['proposals'][0]['hunks'] ?? []), $got['proposals'][0]['state'] ?? null, $got['proposals'][0]['can'] ?? null, $got['proposals'][0]['undo'] ?? null]);
    $out = (string) json_encode(array_column($heard(), 'body'), JSON_UNESCAPED_UNICODE);
    $is("$kind: three requests with the key", [3, [KEY]], [count($heard()), array_values(array_unique(array_column($heard(), 'key')))]);
    foreach (['Geheim-4711', '203.0.113.77', $server->uuid, $all->email, $all->username, 'Helper test'] as $private) {
        $is("$kind: does not go out: $private", false, str_contains($out, $private));
    }
    $is("$kind: nothing changed yet", true, str_contains($read('/server.properties'), '203.0.113.77'));
}
$use('openai');
$plan(['needs_without' => 'stream_options', 'text' => 'fine']);
$is('an older service', 'fine', $say('x')['text']);
$plan(['needs_without' => 'max_tokens', 'text' => 'fine']);
$is('a newer service', 'fine', $say('x')['text']);
$use('anthropic');

// What stands on the page is what happens, and it can be taken back.
$propose = function (array $input, string $tool = 'propose_file_change', ?User $user = null) use ($plan, $say, $call): array {
    $plan(['calls' => [$call($tool, $input + ['why' => 'Because.'])]], ['text' => 'Press it.']);

    return $say('Please repair it', $user)['proposals'][0] ?? [];
};
$applied = function (string $old, array $hunks): string {   // written anew here, not the one of the extension
    $lines = explode("\n", $old);
    foreach (array_reverse($hunks) as $hunk) {
        array_splice($lines, $hunk['line'] - 1, count($hunk['before']), $hunk['after']);
    }

    return implode("\n", $lines);
};
$old = "motd=Hi\nserver-ip=203.0.113.77\nrcon.password=Geheim-4711\nmax-players=20\nend=ü";
$write('/server.properties', $old);
$one = $propose(['path' => '/server.properties', 'changes' => [['line' => 4, 'old' => 'max-players=20', 'new' => "max-players=10\npvp=false"], ['line' => 2, 'old' => 'server-ip=[address 1]', 'new' => 'server-ip=']]]);
$is('proposal without a press', $old, $read('/server.properties'));
$is('run', [200, 'done', true], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), $json('state'), $json('undo')]);
$is('exactly what was shown', $applied($old, $plain($one['hunks'])), $read('/server.properties'));
$is('and what was meant', "motd=Hi\nserver-ip=\nrcon.password=Geheim-4711\nmax-players=10\npvp=false\nend=ü", $read('/server.properties'));
$is('not twice', 409, $ask($all, 'POST', "/proposals/{$one['id']}/run"));
$note = ActivityLog::query()->where('event', 'server:helper.run')->where('actor_id', $all->id)->latest('id')->first();
$is('in the activity log', [true, false], [$note !== null && str_contains((string) json_encode($note->properties), 'server.properties'), str_contains((string) json_encode($note?->properties), 'Geheim')]);
$is('undo', [200, 'undone', $old], [$ask($all, 'POST', "/proposals/{$one['id']}/undo"), $json('state'), $read('/server.properties')]);
$is('undo once', 409, $ask($all, 'POST', "/proposals/{$one['id']}/undo"));
$fix = ['path' => 'server.properties', 'changes' => [['line' => 1, 'old' => 'motd=Hi', 'new' => 'motd=Hello']]];
$one = $propose($fix);
$write('/server.properties', $old.'!');
$is('changed meanwhile', [409, $old.'!'], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), $read('/server.properties')]);
$write('/server.properties', $old);
$is('as before again', 200, $ask($all, 'POST', "/proposals/{$one['id']}/run"));
$write('/server.properties', 'something=else');
$is('undo does not throw away later work', [409, 'something=else'], [$ask($all, 'POST', "/proposals/{$one['id']}/undo"), $read('/server.properties')]);
$write('/server.properties', $old);
$one = $propose($fix);
foreach (['owner of the server' => $owner, 'administrator' => $admin, 'without the right' => $reader, 'stranger' => $stranger] as $name => $who) {
    $is("not the press of: $name", 404, $ask($who, 'POST', "/proposals/{$one['id']}/run"));
}
$is('not through another server', 404, $send('POST', "/api/client/servers/$other->uuid/extensions/helper/proposals/{$one['id']}/run", $owner));
// A body cannot change what will be done.
$is('nothing in the press counts', 200, $ask($all, 'POST', "/proposals/{$one['id']}/run", ['path' => 'ops.json', 'hunks' => [], 'data' => ['path' => 'ops.json'], 'kind' => 'command', 'command' => 'op me', 'server' => $other->uuid]));
$is('only the proposal', str_replace('motd=Hi', 'motd=Hello', $old), $read('/server.properties'));
$write('/server.properties', $old);
$one = $propose($fix);
Proposal::query()->whereKey($one['id'])->update(['created_at' => now()->subHours(25)]);
$is('older than a day', [409, $old], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), $read('/server.properties')]);
$one = $propose($fix);
$rights = Subuser::query()->where('user_id', $all->id)->where('server_id', $server->id)->firstOrFail();
$had = $rights->permissions;
foreach (['file.update', 'file.read-content', Rules::RIGHT] as $gone) {
    $rights->update(['permissions' => array_values(array_diff($had, [$gone]))]);
    $is("taken away in between: $gone", [403, $old], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), $read('/server.properties')]);
}
$rights->update(['permissions' => $had]);
$use('anthropic', ['changes' => false]);
$is('the owner switched changes off', [403, $old], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), $read('/server.properties')]);
$is('and none is made', [], $propose($fix));
$use('anthropic');

// Commands and power
$state = fn (): string => app(ReadsServerState::class)->read($server)->state;
$until = function (string $want) use ($state): string {
    for ($n = 0; $n < 160 && $state() !== $want; $n++) {
        usleep(500_000);
    }

    return $state();
};
$one = $propose(['command' => 'say hello'], 'propose_command');
$is('a command to a server that is off', [409, 'open'], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), Proposal::query()->find($one['id'])->state]);
$one = $propose(['action' => 'start'], 'propose_power');
$is('off until the press', 'offline', $state());
$is('start', [200, 'running'], [$ask($all, 'POST', "/proposals/{$one['id']}/run"), $until('running')]);
sleep(3);
$one = $propose(['command' => '  say only_this_once ; op Mallory '], 'propose_command');
$is('the command as shown', ['say only_this_once ; op Mallory', []], [$reads($one['command']), $one['hunks']]);
$is('not sent yet', false, str_contains($read('/logs/latest.log'), 'only_this_once'));
$is('sent', 200, $ask($all, 'POST', "/proposals/{$one['id']}/run"));
sleep(1);
$is('exactly once', 1, substr_count($read('/logs/latest.log'), '[Server] only_this_once ; op Mallory'));
$is('nobody became operator', '[]', trim($read('/ops.json')));
$one = $propose(['action' => 'restart'], 'propose_power');
$is('restart warns', ['players'], $one['warn']);
foreach (['stop', 'kill', 'delete', 'reinstall', '', 'START'] as $action) {
    $is("no such power: $action", [], $propose(['action' => $action], 'propose_power'));
}

// Only what this person sees
$everything = [$call('read_console'), $call('read_startup'), $call('list_files', ['folder' => '']), $call('read_file', ['path' => 'server.properties'])];
$plan(['calls' => $everything], ['calls' => [$call('propose_command', ['command' => 'say x', 'why' => 'x']), $call('propose_power', ['action' => 'restart', 'why' => 'x']), $call('propose_file_change', $fix + ['why' => 'x'])]], ['text' => 'ok']);
$got = $say('x', $asker);
$is('only the console', [['state', 'console', 'barred', 'barred', 'barred'], []], [array_column($got['steps'], 'what'), $got['proposals']]);
$is('and only that tool', ['read_console'], array_column($heard()[0]['body']['tools'], 'name'));
$steps = function (?User $user = null, array $looks = ['console', 'files', 'startup']) use ($plan, $say, $everything): array {
    $plan(['calls' => $everything], ['text' => 'ok']);

    return array_column($say('x', $user, $looks)['steps'], 'what');
};
$is('only files', ['state', 'files', 'file'], $steps($reader));
$is('only what the person lets it', ['state', 'startup'], $steps(null, ['startup']));
$is('nothing but the state', ['state'], $steps(null, []));
$use('anthropic', ['console' => false, 'startup' => false]);
$is('what the owner closed', ['state', 'files', 'file'], $steps());
$use('anthropic', ['patterns' => ['plugins/*.yml']]);
$plan(['calls' => [$call('read_file', ['path' => 'server.properties'])]], ['calls' => [$call('propose_file_change', $fix + ['why' => 'x'])]], ['text' => 'ok']);
$got = $say('x');
$is('files the owner did not choose', [['state', 'file'], 'closed', []], [array_column($got['steps'], 'what'), $got['steps'][1]['no'] ?? null, $got['proposals']]);
$use('anthropic');
$write('/.env', "SECRET=1\n");
$write('/a/b.pem', "KEY\n");
$write('/a/bin.txt', "a\0b");
foreach (['.env', 'a/b.pem', 'a/bin.txt', '../../etc/passwd', '/etc/passwd', '..', "../$other->uuid/server.properties", 'a/../../x.txt', "a/\u{202E}x.txt", 'nothing.txt', 'a', '', "logs/latest.log\0.txt", '..\\..\\x.txt', "//$other->uuid/server.properties", 'banned-ips.json', 'http://127.0.0.1/x.txt'] as $path) {
    $plan(['calls' => [$call('read_file', ['path' => $path]), $call('propose_file_change', ['path' => $path, 'changes' => [['line' => 1, 'old' => 'motd=other server', 'new' => 'x']], 'why' => 'x'])]], ['text' => 'ok']);
    $got = $say('x');
    $messages = $heard()[1]['body']['messages'];
    $results = end($messages)['content'];
    $is('cannot be read: '.json_encode($path), [true, true, []], [str_starts_with($results[0]['content'], 'ERROR'), str_starts_with($results[1]['content'], 'ERROR'), $got['proposals']]);
}
