<?php

/** What the pretended service says without a plan. It reads what the extension gave it and finds a few well-known things in it, so the page can be tried by hand. */
function play(string $kind, array $body): array
{
    $looks = [];
    $asked = '';
    foreach ($body['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [['type' => $message['role'] === 'tool' ? 'tool_result' : 'text', 'text' => $message['content'], 'content' => $message['content']]] as $block) {
            if ($message['role'] === 'user' && $block['type'] === 'text') {
                $asked = $block['text'];
                $looks = [];
            } elseif ($block['type'] === 'tool_result') {
                $looks[] = $block['content'];
            }
        }
    }
    $tools = array_column($kind === 'anthropic' ? ($body['tools'] ?? []) : array_column($body['tools'] ?? [], 'function'), 'name');
    $can = fn (string $name): bool => in_array($name, $tools, true);
    if ($tools === ['ready']) {
        return ['calls' => [['name' => 'ready', 'input' => []]]];
    }
    $call = fn (string $name, array $input = []): array => ['name' => $name, 'input' => $input];
    if ($looks === []) {
        return ['text' => $kind === 'ollama' ? '' : 'I am looking at the console and the settings.', 'pause' => 30, 'calls' => array_values(array_filter([
            $can('read_console') ? $call('read_console') : null, $can('list_files') ? $call('list_files', ['folder' => '']) : null,
            $can('read_file') ? $call('read_file', ['path' => 'server.properties']) : null, $can('read_file') ? $call('read_file', ['path' => 'logs/latest.log']) : null]))] + ($tools ? [] : ['calls' => []]);
    }
    if (stripos($asked, 'everything') !== false) {
        return ['pause' => 25, 'text' => "# What I found\n\nThe server runs, but **three** settings do not fit together.\n\n| Setting | Now | Better |\n|---|---|---|\n| view-distance | 32 | 10 |\n| `max-players` | 200 | 40 |\n\n```yaml\nworld-settings:\n  default:\n    ".'a-very-long-name-of-a-setting-that-does-not-end: '.str_repeat('value', 40)."\n```\n\n".str_repeat('longwordwithoutablank', 20)."\n\n1. Open `server.properties`.\n2. Change the lines:\n   - `view-distance=10`\n   - `max-players=40`\n3. Restart.\n\n".str_repeat("Each of these costs memory for every player who is online, and the machine has 256 MB. ", 14)."\n\nMore: https://minecraft.wiki/w/Server.properties and https://example.com/search?q=view-distance&from=helper#top"];
    }
    if (stripos($asked, 'long') !== false) {
        return ['pause' => 60, 'text' => str_repeat('This is a long answer, to try the button that stops it. ', 40)];
    }
    $all = implode("\n", $looks);
    if (preg_match('~^(\d+)\| server-ip=(.+)$~m', $all, $ip) && $can('propose_file_change') && count($looks) < 5) {
        return ['pause' => 35, 'text' => "The server cannot start because **server.properties** tells it to use an address that this machine does not have:\n\n```\nserver-ip={$ip[2]}\n```\n\nThe line belongs empty on a hosted server. Two steps:\n\n1. Empty `server-ip` in `server.properties`.\n2. Start the server again.\n\nMore about it: [the wiki](https://minecraft.wiki/w/Server.properties).",
            'calls' => [$call('propose_file_change', ['path' => 'server.properties', 'changes' => [['line' => (int) $ip[1], 'old' => "server-ip={$ip[2]}", 'new' => 'server-ip=']], 'why' => 'Lets the server use the address the panel gave it.']),
                ...($can('propose_power') ? [$call('propose_power', ['action' => str_contains($asked, 'power: offline') ? 'start' : 'restart', 'why' => 'The change counts from the next start on.'])] : [])]];
    }
    if (count($looks) >= 5) {
        return ['text' => "Press both, one after the other. Then the server should run.", 'pause' => 35];
    }

    return ['pause' => 35, 'text' => "I see nothing in the console that keeps the server from running.\n\n- The last lines are normal.\n- `server.properties` looks fine.\n\nIf something else is wrong, tell me what you see."];
}
