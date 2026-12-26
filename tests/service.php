<?php

/*
 * A pretended service in all three formats. It never asks anybody else.
 *     php -S 127.0.0.1:9291 tests/service.php        (PHP_CLI_SERVER_WORKERS=4)
 * What it answers stands in plan.json beside FOLDER, a list with one entry for each request; what it was asked is written to asked.jsonl.
 * Without a plan it plays a small helper by itself, good enough to try the page by hand.
 * The addresses follow each service: /v1/messages, /v1/chat/completions, /api/chat.
 */
$folder = getenv('FOLDER') ?: sys_get_temp_dir().'/helper';
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?? [];
$kind = match (true) {
    str_ends_with($path, '/v1/messages') => 'anthropic',
    str_ends_with($path, '/chat/completions') => 'openai',
    str_ends_with($path, '/api/chat') => 'ollama',
    default => null,
};
if ($kind === null) {
    http_response_code(404);
    exit('{"error":{"type":"not_found_error","message":"no such address"}}');
}
$key = $_SERVER['HTTP_X_API_KEY'] ?? substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7);
file_put_contents("$folder/asked.jsonl", json_encode(['kind' => $kind, 'path' => $path, 'key' => $key, 'version' => $_SERVER['HTTP_ANTHROPIC_VERSION'] ?? null, 'body' => $body])."\n", FILE_APPEND | LOCK_EX);

// Like the real ones: a wrong shape is refused, so that a mistake in the extension shows here.
$bad = function (int $status, string $type, string $message, array $more = []): never {
    http_response_code($status);
    header('Content-Type: application/json');
    exit(json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => $message] + $more]));
};
if ($key === 'wrong') {
    $bad(401, 'authentication_error', 'invalid x-api-key sk-test-wrong****************1234');
}
$messages = $body['messages'] ?? [];
if (! is_string($body['model'] ?? null) || $messages === [] || ($body['stream'] ?? null) !== true) {
    $bad(400, 'invalid_request_error', 'model, messages and stream are needed');
}
if ($kind === 'anthropic') {
    if (($_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '') !== '2026-10-21' || ! is_int($body['max_tokens'] ?? null) || $key === '') {
        $bad(400, 'invalid_request_error', 'version, key and max_tokens are needed');
    }
    foreach (['temperature', 'top_p', 'top_k'] as $gone) {
        isset($body[$gone]) && $bad(400, 'invalid_request_error', "$gone: Extra inputs are not permitted");
    }
    $open = [];
    foreach ($messages as $n => $message) {
        $message['role'] === ($n % 2 === 0 ? 'user' : 'assistant') || $bad(400, 'invalid_request_error', "messages.$n: roles must alternate");
        $blocks = is_array($message['content']) ? $message['content'] : [['type' => 'text', 'text' => $message['content']]];
        $answered = array_column(array_filter($blocks, fn ($one) => $one['type'] === 'tool_result'), 'tool_use_id');
        sort($open);
        sort($answered);
        $open === $answered || $bad(400, 'invalid_request_error', "messages.$n: tool_use ids were found without tool_result blocks");
        foreach ($blocks as $block) {
            if ($block['type'] === 'thinking' && $block['signature'] !== 'signed:'.md5($block['thinking'].json_encode([$body['system'], array_slice($messages, 0, $n)]))) {
                $bad(400, 'invalid_request_error', "messages.$n.content.0: Invalid `signature` in `thinking` block. The block is bound to a different conversation.");
            }
        }
        $open = array_column(array_filter($blocks, fn ($one) => $one['type'] === 'tool_use'), 'id');
    }
    end($messages)['role'] === 'user' || $bad(400, 'invalid_request_error', 'The conversation must end with a user message.');
}

$plan = is_file("$folder/plan.json") ? json_decode((string) file_get_contents("$folder/plan.json"), true) : null;
if ($plan !== null) {
    $step = array_shift($plan) ?? ['text' => 'The plan is over.'];
    file_put_contents("$folder/plan.json", json_encode($plan), LOCK_EX);
} else {
    require_once __DIR__.'/play.php';
    $step = play($kind, $body);
}
if (isset($step['first'])) {
    exec(PHP_BINARY.' '.$step['first']);   // from tests/panel/gone.php
}
if (isset($step['status'])) {
    http_response_code($step['status']);
    isset($step['to']) && header("Location: {$step['to']}");
    header('Content-Type: application/json');
    exit(is_string($step['body'] ?? '') ? ($step['body'] ?? '') : json_encode($step['body']));
}
if (isset($step['needs_without']) && isset($body[$step['needs_without']])) {
    array_unshift($plan, array_diff_key($step, ['needs_without' => 1]));
    file_put_contents("$folder/plan.json", json_encode($plan), LOCK_EX);
    $bad(400, 'invalid_request_error', "Unsupported parameter: '{$step['needs_without']}'");
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: '.($kind === 'ollama' ? 'application/x-ndjson' : 'text/event-stream'));
$send = function (array $event) use ($kind): void {
    echo $kind === 'anthropic' ? "event: {$event['type']}\ndata: ".json_encode($event)."\n\n" : ($kind === 'openai' ? 'data: '.json_encode($event)."\n\n" : json_encode($event)."\n");
    flush();
};
$pause = (int) ($step['pause'] ?? 0);
$text = (string) ($step['text'] ?? '');
$calls = $step['calls'] ?? [];
$pieces = $text === '' ? [] : (preg_split('~(?<=\s)~u', $text) ?: []);
$end = $step['end'] ?? null;
$break = $step['break'] ?? false;   // the connection ends in the middle
$chunk = fn (array $delta, ?string $why = null): array => ['id' => 'c1', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => $body['model'], 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $why]], 'usage' => null];
if ($kind === 'anthropic') {
    $send(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'content' => [], 'model' => $body['model'], 'stop_reason' => null, 'usage' => ['input_tokens' => 120, 'output_tokens' => 1]]]);
    $send(['type' => 'something_new', 'data' => 1]);
    $at = 0;
    if ($step['think'] ?? true) {
        $send(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']]);
        $send(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => '']]);
        $send(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'signed:'.md5(json_encode([$body['system'], $messages]))]]);
        $send(['type' => 'content_block_stop', 'index' => 0]);
        $at = 1;
    }
    if ($text !== '') {
        $send(['type' => 'content_block_start', 'index' => $at, 'content_block' => ['type' => 'text', 'text' => '']]);
        $send(['type' => 'ping']);
    }
}
foreach ($pieces as $n => $piece) {
    $send(match ($kind) {
        'anthropic' => ['type' => 'content_block_delta', 'index' => $at, 'delta' => ['type' => 'text_delta', 'text' => $piece]],
        'openai' => $chunk(['content' => $piece]),
        'ollama' => ['model' => $body['model'], 'message' => ['role' => 'assistant', 'content' => $piece], 'done' => false],
    });
    $pause && usleep($pause * 1000);
    if ($break && $n >= count($pieces) / 2) {
        exit;
    }
}
if (isset($step['error'])) {
    $send($kind === 'anthropic' ? ['type' => 'error', 'error' => ['type' => $step['error'], 'message' => 'Overloaded']] : ['error' => ['type' => $step['error'], 'message' => 'Overloaded']]);
    exit;
}
if ($step['endless'] ?? false) {
    while (! connection_aborted()) {
        $word = str_repeat('more and more ', ($step['endless'] === 'fast') ? 4000 : 1);
        $send(match ($kind) {
            'anthropic' => ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => $word]],
            'openai' => $chunk(['content' => $word]),
            'ollama' => ['message' => ['role' => 'assistant', 'content' => $word], 'done' => false],
        });
        usleep($step['endless'] === 'fast' ? 100 : 100_000);
    }
    exit;
}
if ($kind === 'anthropic') {
    $text !== '' && $send(['type' => 'content_block_stop', 'index' => $at++]);
    foreach ($calls as $n => $call) {
        $send(['type' => 'content_block_start', 'index' => $at, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_'.bin2hex(random_bytes(4)), 'name' => $call['name'], 'input' => new stdClass]]);
        foreach (mb_str_split(isset($call['json']) ? $call['json'] : json_encode((object) $call['input'], JSON_UNESCAPED_UNICODE), 7) as $piece) {
            $send(['type' => 'content_block_delta', 'index' => $at, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $piece]]);
        }
        $send(['type' => 'content_block_stop', 'index' => $at++]);
    }
    $send(['type' => 'message_delta', 'delta' => ['stop_reason' => $end ?? ($calls ? 'tool_use' : 'end_turn')], 'usage' => ['output_tokens' => 40]]);
    $send(['type' => 'message_stop']);
} elseif ($kind === 'openai') {
    foreach ($calls as $n => $call) {
        $json = isset($call['json']) ? $call['json'] : json_encode((object) $call['input'], JSON_UNESCAPED_UNICODE);
        foreach (mb_str_split($json, 7) as $m => $piece) {
            $send($chunk(['tool_calls' => [['index' => $n] + ($m === 0 ? ['id' => "call_$n".bin2hex(random_bytes(3)), 'type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => $piece]] : ['function' => ['arguments' => $piece]])]]));
        }
    }
    $send($chunk([], $end ?? ($calls ? 'tool_calls' : 'stop')));
    isset($body['stream_options']) && ! ($step['silent'] ?? false) && $send(['choices' => [], 'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 40, 'total_tokens' => 160]]);
    echo "data: [DONE]\n\n";
} else {
    $calls && $send(['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => array_map(fn (array $call): array => ['function' => ['name' => $call['name'], 'arguments' => (object) $call['input']]], $calls)], 'done' => false]);
    $send(['message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => $end ?? 'stop', 'prompt_eval_count' => 120, 'eval_count' => 40]);
}
