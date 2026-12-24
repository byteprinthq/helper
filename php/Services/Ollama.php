<?php

declare(strict_types=1);

namespace Helper\Services;

use Closure;
use stdClass;

/** Ollama on a machine of the owner: /api/chat, one JSON object on each line. */
final class Ollama extends Service
{
    private string $thinking = '';

    protected function path(): string
    {
        return '/api/chat';
    }

    protected function headers(): array
    {
        // Ollama itself has no keys, but some people put it behind a door that wants one.
        return $this->key === '' ? [] : ["Authorization: Bearer $this->key"];
    }

    protected function body(string $system, array $conversation, array $tools, array $without): array
    {
        $messages = [['role' => 'system', 'content' => $system]];
        foreach ($conversation as $part) {
            if ($part['who'] === 'looks') {
                foreach ($part['results'] as $one) {
                    $messages[] = ['role' => 'tool', 'tool_name' => $one['name'], 'content' => $one['text']];
                }
            } else {
                $messages[] = $part['who'] === 'model' && isset($part['turn']) ? $part['turn']->raw : ['role' => $part['who'] === 'model' ? 'assistant' : 'user', 'content' => $part['text']];
            }
        }

        return array_filter([
            'model' => $this->model,
            'stream' => true,
            // Without this Ollama takes a small window and forgets the beginning without a word.
            'options' => ['num_ctx' => $this->context, 'num_predict' => min($this->tokens, intdiv($this->context, 3))],
            'messages' => $messages,
            'tools' => array_map(fn (array $tool): array => ['type' => 'function', 'function' => ['name' => $tool['name'], 'description' => $tool['description'], 'parameters' => $tool['schema']]], $tools),
        ], fn (mixed $value): bool => $value !== []);
    }

    protected function begin(): void
    {
        $this->thinking = '';
    }

    protected function line(string $line, Turn $turn, Closure $say): void
    {
        $event = trim($line) === '' ? null : json_decode($line, true);
        if (! is_array($event)) {
            return;
        }
        if (isset($event['error'])) {
            throw $this->broke($event['error']);
        }
        $this->thinking .= (string) ($event['message']['thinking'] ?? '');
        $text = (string) ($event['message']['content'] ?? '');
        if ($text !== '') {
            $turn->text .= $text;
            $say($text);
        }
        foreach ($event['message']['tool_calls'] ?? [] as $call) {
            $input = $call['function']['arguments'] ?? [];
            $turn->calls[] = ['id' => 'call_'.count($turn->calls), 'name' => (string) ($call['function']['name'] ?? ''), 'input' => is_array($input) ? $input : self::input((string) $input)];
        }
        if ($event['done'] ?? false) {
            $turn->complete = true;
            $turn->end = ($event['done_reason'] ?? '') === 'length' ? 'length' : '';
            $turn->in = (int) ($event['prompt_eval_count'] ?? 0);
            $turn->out = (int) ($event['eval_count'] ?? 0);
        }
    }

    protected function end(Turn $turn): void
    {
        if ($turn->end !== '') {
            $turn->calls = [];
        }
        $turn->raw = array_filter([
            'role' => 'assistant',
            'content' => $turn->text,
            'thinking' => $this->thinking,
            'tool_calls' => array_map(fn (array $call): array => ['type' => 'function', 'function' => ['name' => $call['name'], 'arguments' => $call['input'] ?: new stdClass]], $turn->calls),
        ], fn (mixed $value, string $key): bool => $key === 'role' || $key === 'content' || ($value !== '' && $value !== []), ARRAY_FILTER_USE_BOTH);
    }
}
