<?php

// Part of tests/panel.php: what a person is told when something is refused, missing or not theirs.
use Helper\Count;
use Helper\Rules;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;

// Refused settings name their field, so that the page can say it there.
foreach (['address' => ['on' => true, 'service' => 'openai', 'address' => 'http://api.example.com/v1', 'model' => 'x'], 'model' => ['on' => true, 'service' => 'openai', 'address' => 'https://a.example/v1'], 'key' => ['on' => true, 'service' => 'anthropic', 'address' => 'https://other.example', 'model' => 'x'],
    'per_day' => ['per_day' => 0], 'patterns.0' => ['patterns' => ['*']]] as $field => $bad) {
    $is("refused: $field", [true, $field, true], [$save($bad) >= 400, $json('errors.0.meta.source_field'), $why() !== '']);
}
$is('no address at all', [true, 'address'], [$save(['on' => true, 'service' => 'ollama', 'model' => 'x']) >= 400, $json('errors.0.meta.source_field')]);
$is('a private address with the switch off', [true, 'address', Rules::say('address_private')], [$save(['service' => 'openai', 'address' => 'https://192.168.1.5/v1']) >= 400, $json('errors.0.meta.source_field'), $why()]);

$save(['keep_days' => 0]);
$is('a number out of range', ['keep_days', Rules::say('between', ['min' => '1', 'max' => '365'])], [$json('errors.0.meta.source_field'), $why()]);

// No right to restart
$back();
Subuser::query()->where('server_id', $server->id)->where('user_id', $all->id)->update(['permissions' => json_encode(array_values(array_diff($rights, ['control.restart'])))]);
$plan(['calls' => [$call('propose_power', ['action' => 'restart', 'why' => 'x']), $call('propose_power', ['action' => 'restart', 'why' => 'x'])]], ['text' => 'ok']);
$got = $say('x');
$is('no right to restart: no button, and one sentence', [[], [['what' => 'barred', 'name' => 'restart']]], [$got['proposals'], array_values(array_filter($got['steps'], fn (array $one): bool => $one['what'] === 'barred'))]);
$is('the model is told', true, str_contains((string) json_encode($heard()[0]['body']['system']), 'has no right to: restart the server'));
$back();
$plan(['text' => 'ok']);
$say('x');
$is('nothing is said to somebody who may', false, str_contains((string) json_encode($heard()[0]['body']['system']), 'has no right to'));

$plan(['status' => 401, 'body' => ['error' => ['type' => 'authentication_error', 'message' => 'no']]]);
$is('the page knows why', 'wrong_key', $say('x')['end']['reason'] ?? null);

// What was counted about somebody goes with them; the sum of the panel stays.
DB::table('helpx_use')->delete();
$guest = $person('guest');
Count::add($guest->id, $server->id, 3, 10, 5);
Count::add($all->id, $server->id, 1);
$guest->delete();
$is('a deleted person', [0, 4, 10], [DB::table('helpx_use')->where('user_id', $guest->id)->count(), (int) DB::table('helpx_use')->sum('questions'), (int) DB::table('helpx_use')->sum('tokens_in')]);
Count::add($all->id, 4_000_000, 2);
Count::add(4_000_001, 4_000_000, 2);
Artisan::call('helper:clean');
$is('and a server that is gone', [0, 8], [DB::table('helpx_use')->where('server_id', 4_000_000)->orWhere('user_id', 4_000_001)->count(), (int) DB::table('helpx_use')->sum('questions')]);
