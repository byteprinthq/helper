<?php

declare(strict_types=1);

namespace Helper\Services;

use Closure;
use stdClass;

/** The Messages API of Anthropic, version 2026-10-21, with server-sent events. */
final class Anthropic extends Service
{
    public const string ADDRESS = 'https://api.anthropic.com';

    /** @var array<int, array<string, mixed>> the blocks of the answer, as they have to be sent back */
    private array $blocks = [];

    /** @var array<int, string> */
    private array $json = [];

    protected function path(): string
    {
        return '/v1/messages';
    }

    protected function headers(): array
    {
        return ["x-api-key: $this->key", 'anthropic-version: 2026-10-21', 'Accept: text/event-stream'];
    }

    protected function body(string $system, array $conversation, array $tools, array $without): array
    {
        $messages = [];
        foreach ($conversation as $part) {
            $messages[] = match ($part['who']) {
                'person' => ['role' => 'user', 'content' => $part['text']],
                // Blocks go back exactly as they came, also the ones with thoughts: the service checks that.
                'model' => ['role' => 'assistant', 'content' => isset($part['turn']) ? $part['turn']->raw : $part['text']],
                'looks' => ['role' => 'user', 'content' => array_map(fn (array $one): array => ['type' => 'tool_result', 'tool_use_id' => $one['id'], 'content' => $one['text']], $part['results'])],
            };
        }

        return array_filter([
            'model' => $this->model,
            'max_tokens' => $this->tokens,
            'stream' => true,
            'system' => $system,
            'tools' => array_map(fn (array $tool): array => ['name' => $tool['name'], 'description' => $tool['description'], 'input_schema' => $tool['schema']], $tools),
            'messages' => $messages,
        ], fn (mixed $value): bool => $value !== []);
    }

    protected function begin(): void
    {
        $this->blocks = $this->json = [];
    }

    protected function line(string $line, Turn $turn, Closure $say): void
    {
        if (! str_starts_with($line, 'data:')) {
            return;
        }
        $event = json_decode(substr($line, 5), true);
        $at = (int) ($event['index'] ?? 0);
        $delta = $event['delta'] ?? [];
        switch ($event['type'] ?? '') {
            case 'message_start':
                $usage = $event['message']['usage'] ?? [];
                $turn->in = (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0);
                break;
            case 'content_block_start':
                $this->blocks[$at] = $event['content_block'] ?? [];
                $this->json[$at] = '';
                break;
            case 'content_block_delta':
                match ($delta['type'] ?? '') {
                    'text_delta' => $this->words($at, (string) $delta['text'], $turn, $say),
                    'thinking_delta' => $this->blocks[$at]['thinking'] = ($this->blocks[$at]['thinking'] ?? '').$delta['thinking'],
                    'signature_delta' => $this->blocks[$at]['signature'] = ($this->blocks[$at]['signature'] ?? '').$delta['signature'],
                    'input_json_delta' => $this->json[$at] = ($this->json[$at] ?? '').$delta['partial_json'],
                    default => null,
                };
                break;
            case 'message_delta':
                $turn->end = match ($delta['stop_reason'] ?? '') {
                    'max_tokens', 'model_context_window_exceeded' => 'length',
                    'refusal' => 'refused',
                    default => $turn->end,
                };
                $turn->out = (int) ($event['usage']['output_tokens'] ?? $turn->out);
                break;
            case 'message_stop':
                $turn->complete = true;
                break;
            case 'error':
                throw $this->broke($event['error'] ?? null);
        }
    }

    private function words(int $at, string $text, Turn $turn, Closure $say): void
    {
        $this->blocks[$at]['text'] = ($this->blocks[$at]['text'] ?? '').$text;
        $turn->text .= $text;
        $say($text);
    }

    protected function end(Turn $turn): void
    {
        ksort($this->blocks);
        $raw = [];
        foreach ($this->blocks as $at => $block) {
            if (($block['type'] ?? '') === 'tool_use') {
                $input = self::input($this->json[$at] ?? '');
                // Cut off in the middle: nothing is run then.
                if ($turn->end === '') {
                    $turn->calls[] = ['id' => (string) ($block['id'] ?? ''), 'name' => (string) ($block['name'] ?? ''), 'input' => $input];
                }
                $block['input'] = $input === null || $input === [] ? new stdClass : $input;
            }
            if (($block['type'] ?? '') !== 'text' || trim((string) ($block['text'] ?? '')) !== '') {
                $raw[] = $block;
            }
        }
        $turn->raw = $raw === [] ? null : $raw;
    }
}
