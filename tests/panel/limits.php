<?php

// Part of tests/panel.php: talks, stop, everything that goes wrong outside, limits, who may ask.
use Helper\Message;
use Helper\Proposal;
use Helper\Rules;
use Helper\Talk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$plan(['text' => 'First.'], ['text' => 'Second.']);
$got = $say('One?');
$two = $say('Two?', talk: $got['talk']);
$messages = $heard()[1]['body']['messages'];
$is('it remembers the talk', [$got['talk'], 3, true, true], [$two['talk'], count($messages), str_contains((string) json_encode($messages[0]), 'One?'), str_contains((string) json_encode($messages[1]), 'First.')]);
$is('show', [200, 4], [$ask($all, 'GET', "/talks/{$got['talk']}"), count($json('messages'))]);
foreach (['owner' => $owner, 'administrator' => $admin, 'reader' => $reader] as $name => $who) {
    $is("not for: $name", [404, 404, 404, 404], [$ask($who, 'GET', "/talks/{$got['talk']}"), $ask($who, 'DELETE', "/talks/{$got['talk']}"), $say('x', $who, talk: $got['talk'])['code'], $ask($who, 'POST', "/messages/{$got['answer']}/stop")]);
}
$is('strangers', [404, 404], [$ask($stranger, 'GET'), $say('x', $stranger)['code']]);
$rights->update(['permissions' => array_values(array_diff($had, [Rules::RIGHT]))]);
$is('without the right', [403, 403, 403], [$ask($all, 'GET'), $say('x')['code'], $ask($all, 'GET', "/talks/{$got['talk']}")]);
$rights->update(['permissions' => $had]);
$is('nobody signed in', 401, $ask(null, 'GET'));
foreach ([['text' => ''], ['text' => str_repeat('a', 4001)], ['text' => ['a']], ['text' => 'a', 'looks' => ['users']], ['text' => 'a', 'looks' => 'console'], ['text' => 'a', 'talk' => 'x', 'looks' => []], ['text' => 'a']] as $bad) {
    $is('not a question: '.substr((string) json_encode($bad), 0, 60), 422, $ask($all, 'POST', '/ask', $bad));
}
$is('delete one', [204, 404], [$ask($all, 'DELETE', "/talks/{$got['talk']}"), $ask($all, 'GET', "/talks/{$got['talk']}")]);
$is('delete all of mine only', [204, 0, true], [$ask($all, 'DELETE', '/talks'), Talk::query()->where('user_id', $all->id)->count(), Talk::query()->where('user_id', $reader->id)->exists()]);
$is('nothing is left of them', 0, Message::query()->whereNotIn('talk_id', Talk::query()->select('id'))->count() + Proposal::query()->whereNotIn('talk_id', Talk::query()->select('id'))->count());

// The press of "stop" comes from another process, as in life.
$plan(['text' => str_repeat('word ', 400), 'pause' => 15]);
$stopper = proc_open([PHP_BINARY, __DIR__.'/stopper.php', (string) $server->id], [], $none);
$start = microtime(true);
$got = $say('Write long');
proc_close($stopper);
$is('stopped', ['stopped', true, true], [$got['end']['state'], strlen($got['text']) > 5 && strlen($got['text']) < 1900, microtime(true) - $start < 60]);

// Everything that goes wrong outside gets plain words, and nothing of what the service said that could hold the key.
foreach (['openai', 'ollama', 'anthropic'] as $kind) {
    $use($kind);
    $error = fn (int $status, string $type): array => ['status' => $status, 'body' => ['error' => ['type' => $type, 'code' => $type, 'message' => "$type ".KEY]]];
    foreach (['wrong_key' => $error(401, 'authentication_error'), 'forbidden' => $error(403, 'permission_error'), 'no_model' => $error(404, 'not_found_error'), 'service_limit' => $error(429, 'rate_limit_error'), 'no_money' => $error(402, 'billing_error'),
        'overloaded' => $error(500, 'api_error'), 'refused_request' => $error(400, 'invalid_request_error'), 'too_much' => $error(413, 'request_too_large'), 'redirect' => ['status' => 302, 'to' => 'http://127.0.0.1:1/x', 'body' => ''],
        'broken' => ['text' => 'one two three four five six', 'break' => true], 'no_stream' => ['status' => 200, 'body' => '<html>hello</html>'], 'empty' => ['text' => ''], 'cut' => ['text' => 'long', 'end' => $kind === 'anthropic' ? 'max_tokens' : 'length']] as $reason => $step) {
        $plan($step, $step, $step);
        $got = $say('x');
        $is("$kind: $reason", ['failed', Rules::say($reason), false], [$got['end']['state'] ?? null, $got['end']['problem'] ?? null, str_contains($body, KEY)]);
    }
    $plan($error(401, 'authentication_error'));
    $is("$kind: the test hides the key too", [200, false, false], [$send('POST', '/api/admin/extensions/helper/test', $admin), $json('fine'), str_contains($body, KEY)]);
    $plan(['text' => 'half ', 'error' => 'overloaded_error']);
    $got = $say('x');
    $is("$kind: an error in the middle", ['half ', 'failed', Rules::say('overloaded')], [$got['text'], $got['end']['state'], $got['end']['problem']]);
    $plan(['endless' => 'fast']);
    $start = microtime(true);
    $got = $say('x');
    $is("$kind: endless", [Rules::say('too_large'), true, true], [$got['end']['problem'], microtime(true) - $start < 60, strlen($got['end']['text']) < 200_000]);
    if ($kind !== 'ollama') {
        $plan(['calls' => [['name' => 'read_file', 'json' => '{"path": ']]], ['text' => 'ok']);
        $is("$kind: a broken tool call", 'done', $say('x')['end']['state']);
    }
    $plan(...array_fill(0, 20, ['calls' => [$call('read_console')]]));
    $is("$kind: it never stops looking", [Rules::say('too_many_looks'), true], [$say('x')['end']['problem'], count($heard()) <= 10]);
}
$plan(['text' => 'no', 'end' => 'refusal']);
$is('refused', Rules::say('service_refused'), $say('x')['end']['problem']);
$use('ollama');
$plan(['status' => 400, 'body' => ['error' => 'registry.ollama.ai/library/pretended does not support tools']], ['text' => 'I can only explain.']);
$got = $say('Why?');
$is('a model without tools', ['done', 'I can only explain.', false], [$got['end']['state'], $got['text'], isset($heard()[1]['body']['tools'])]);
$is('gets the settings at once', true, str_contains((string) json_encode($heard()[1]['body']['messages'] ?? ''), 'motd=Hi'));
Cache::forget('helper:toolless:'.md5(Rules::get('address').'|'.Rules::get('model')));
$is('own machine off', true, $save(['on' => true, 'service' => 'ollama', 'address' => "http://127.0.0.1:$port", 'model' => 'x']) >= 400);
$settings->setMany(['own' => false, 'address' => "https://127.0.0.1:$port"]);
$plan(['text' => 'never']);
$is('a private address without permission', [Rules::say('address_private'), []], [$say('x')['end']['problem'], $heard()]);
$use('ollama');
$settings->setMany(['address' => 'http://127.0.0.1:9']);
$is('nobody there', Rules::say('no_contact'), $say('x')['end']['problem']);

// Limits
DB::table('helpx_use')->delete();
$use('anthropic', ['per_person' => 2]);
$plan(...array_fill(0, 9, ['text' => 'ok']));
$is('two for each person', [200, 200, 429, Rules::say('limit_person')], [$say('x')['code'], $say('x')['code'], $say('x')['code'], $why()]);
$is('no request was sent for the third', 2, count($heard()));
$is('left, and why nothing is left', [200, 0, Rules::say('limit_person')], [$ask($all, 'GET'), $json('left'), $json('limit')]);
$is('another person still can', 200, $say('x', $asker)['code']);
foreach (['per_server' => 'limit_server', 'per_day' => 'limit_day', 'per_month' => 'limit_month'] as $limit => $reason) {
    $use('anthropic', [$limit => 3]);
    $is($reason, [429, Rules::say($reason)], [$say('x')['code'], $why()]);
}
$is('counted', [200, 3, true], [$send('GET', '/api/admin/extensions/helper', $admin), $json('use.today.questions'), $json('use.month.in') >= 360]);
$use('anthropic', ['at_once' => 1]);
foreach (['helper:slot:0' => 'busy', "helper:person:$all->id" => 'one_at_a_time'] as $name => $reason) {
    $lock = Cache::lock($name, 20);
    $lock->get();
    $is($reason, [429, Rules::say($reason)], [$say('x')['code'], $why()]);
    $lock->release();
}

// Who and where
$plan(...array_fill(0, 9, ['text' => 'ok']));
$use('anthropic', ['who' => 'owners']);
$is('only owners', [403, 200], [$say('x')['code'], $say('x', $owner)['code']]);
$use('anthropic', ['who' => 'admins']);
$is('only administrators', [403, 403, 200], [$say('x')['code'], $say('x', $owner)['code'], $say('x', $admin)['code']]);
$use('anthropic', ['servers' => [$other->uuid]]);
$is('only another server', [200, 'not_here', 403], [$ask($all, 'GET'), $json('closed'), $say('x')['code']]);
$use('anthropic', ['extra' => 'Our help is on Mondays.']);
$all->forceFill(['language' => 'de'])->save();
$plan(['text' => 'ok']);
$say('x');
$system = (string) json_encode($heard()[0]['body']['system'] ?? '');
$is('own sentences and the language', [true, true], [str_contains($system, 'Our help is on Mondays.'), str_contains($system, 'German')]);
$settings->setMany(['per_person' => 1]);
$is('a no in the language of the person', [429, trans('ext-helper::server.limit_person', [], 'de')], [$say('x')['code'], $why()]);

// Old talks go by themselves.
Talk::query()->where('server_id', $server->id)->update(['updated_at' => now()->subDays(31)]);
Artisan::call('helper:clean');
$is('kept 30 days', 0, Talk::query()->where('server_id', $server->id)->count());
