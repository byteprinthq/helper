<?php

declare(strict_types=1);

namespace Helper\Services;

use Closure;

/** Chat completions, the format of OpenAI that many services and programs speak. */
final class OpenAi extends Service
{
    /** @var array<int, array{id: string, name: string, json: string}> */
    private array $calls = [];

    protected function path(): string
    {
        return '/chat/completions';
    }

    protected function headers(): array
    {
        return [...($this->key === '' ? [] : ["Authorization: Bearer $this->key"]), 'Accept: text/event-stream'];
    }

    protected function body(string $system, array $conversation, array $tools, array $without): array
    {
        $messages = [['role' => 'system', 'content' => $system]];
        foreach ($conversation as $part) {
            if ($part['who'] === 'looks') {
                foreach ($part['results'] as $one) {
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $one['id'], 'content' => $one['text']];
                }
            } else {
                $messages[] = $part['who'] === 'model' && isset($part['turn']) ? $part['turn']->raw : ['role' => $part['who'] === 'model' ? 'assistant' : 'user', 'content' => $part['text']];
            }
        }
        $limit = in_array('max_tokens', $without, true) ? 'max_completion_tokens' : 'max_tokens';

        return array_filter([
            'model' => $this->model,
            'stream' => true,
            'stream_options' => in_array('stream_options', $without, true) ? [] : ['include_usage' => true],
            $limit => $this->tokens,
            'messages' => $messages,
            'tools' => array_map(fn (array $tool): array => ['type' => 'function', 'function' => ['name' => $tool['name'], 'description' => $tool['description'], 'parameters' => $tool['schema']]], $tools),
        ], fn (mixed $value): bool => $value !== []);
    }

    protected function unknown(string $error, array $without): ?string
    {
        foreach (['stream_options', 'max_tokens'] as $word) {
            if (str_contains($error, $word) && ! in_array($word, $without, true)) {
                return $word;
            }
        }

        return null;
    }

    protected function begin(): void
    {
        $this->calls = [];
    }

    protected function line(string $line, Turn $turn, Closure $say): void
    {
        if (! str_starts_with($line, 'data:')) {
            return;
        }
        $line = trim(substr($line, 5));
        if ($line === '[DONE]') {
            $turn->complete = true;

            return;
        }
        $event = json_decode($line, true);
        if (isset($event['error'])) {
            throw $this->broke($event['error']);
        }
        if (is_array($event['usage'] ?? null)) {
            $turn->in = (int) ($event['usage']['prompt_tokens'] ?? $turn->in);
            $turn->out = (int) ($event['usage']['completion_tokens'] ?? $turn->out);
        }
        $choice = $event['choices'][0] ?? [];
        $text = $choice['delta']['content'] ?? null;
        if (is_string($text) && $text !== '') {
            $turn->text .= $text;
            $say($text);
        }
        foreach ($choice['delta']['tool_calls'] ?? [] as $n => $call) {
            $at = (int) ($call['index'] ?? $n);
            $this->calls[$at] ??= ['id' => '', 'name' => '', 'json' => ''];
            $this->calls[$at]['id'] = $this->calls[$at]['id'] ?: (string) ($call['id'] ?? '');
            $this->calls[$at]['name'] = $this->calls[$at]['name'] ?: (string) ($call['function']['name'] ?? '');
            $piece = $call['function']['arguments'] ?? '';
            $this->calls[$at]['json'] .= is_array($piece) ? json_encode($piece) : $piece;
        }
        if (isset($choice['finish_reason'])) {
            // Not every service sends [DONE].
            $turn->complete = true;
            $turn->end = match ($choice['finish_reason']) {
                'length' => 'length',
                'content_filter' => 'refused',
                default => '',
            };
        }
    }

    protected function end(Turn $turn): void
    {
        ksort($this->calls);
        $calls = $turn->end === '' ? array_values($this->calls) : [];
        foreach ($calls as $n => &$call) {
            $call['id'] = $call['id'] ?: "call_$n";
            $turn->calls[] = ['id' => $call['id'], 'name' => $call['name'], 'input' => self::input($call['json'])];
        }
        unset($call);
        $turn->raw = ['role' => 'assistant', 'content' => $turn->text];
        if ($calls !== []) {
            $turn->raw['tool_calls'] = array_map(fn (array $call): array => ['id' => $call['id'], 'type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => self::input($call['json']) === null || trim($call['json']) === '' ? '{}' : $call['json']]], $calls);
        }
    }
}
