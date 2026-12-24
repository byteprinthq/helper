<?php

declare(strict_types=1);

namespace Helper\Services;

use Closure;
use Helper\Reach;
use Helper\Trouble;

/**
 * One way to talk to a model. The conversation is the same for all of them, a list of
 * ['who' => 'person', 'text' => …], ['who' => 'model', 'text' => …, 'turn' => Turn|null] and ['who' => 'looks', 'results' => [['id', 'name', 'text'], …]].
 */
abstract class Service
{
    /** A line of the stream longer than this is no answer. */
    private const int LINE = 2_000_000;

    private string $rest = '';

    public function __construct(protected readonly string $address, protected readonly string $key, protected readonly string $model, protected readonly int $tokens, protected readonly int $context, private readonly bool $own) {}

    public static function of(string $kind, string $address, string $key, string $model, int $tokens, int $context, bool $own): self
    {
        $class = match ($kind) {
            'anthropic' => Anthropic::class,
            'openai' => OpenAi::class,
            'ollama' => Ollama::class,
            default => throw new Trouble('not_ready', 409),
        };

        return new $class(rtrim($address, '/'), $key, $model, $tokens, $context, $own);
    }

    /**
     * @param  list<array<string, mixed>>  $conversation
     * @param  list<array{name: string, description: string, schema: array<string, mixed>}>  $tools
     * @param  Closure(string): void  $say  words as they come
     * @param  Closure(): bool  $on
     */
    final public function ask(string $system, array $conversation, array $tools, int $seconds, Closure $say, Closure $on): Turn
    {
        $without = [];
        $until = microtime(true) + $seconds;
        // Services that speak "the same" format differ in what they know. What one of them does not know is left out in the next try.
        for ($try = 0; ; $try++) {
            $turn = new Turn;
            $this->begin();
            $this->rest = '';
            $body = json_encode($this->body($system, $conversation, $tools, $without), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $answer = Reach::post($this->address.$this->path(), $this->own, $this->headers(), $body, max(1, (int) ceil($until - microtime(true))),
                fn (string $piece) => $this->pieces($piece, $turn, $say), $on);
            if ($answer['stopped']) {
                $turn->stopped = true;

                return $turn;
            }
            if ($answer['status'] === 200) {
                $this->line($this->rest, $turn, $say);
                $this->end($turn);
                if (! $turn->complete) {
                    throw new Trouble($turn->text === '' && $turn->calls === [] ? 'no_stream' : 'broken', 502);
                }

                return $turn;
            }
            $again = in_array($answer['status'], [400, 422], true) && $try < 3 ? $this->unknown($answer['error'], $without) : null;
            if ($again === null) {
                throw $this->trouble($answer['status'], $answer['error'], $tools !== []);
            }
            $without[] = $again;
        }
    }

    abstract protected function path(): string;

    /** @return list<string> */
    abstract protected function headers(): array;

    /**
     * @param  list<array<string, mixed>>  $conversation
     * @param  list<array{name: string, description: string, schema: array<string, mixed>}>  $tools
     * @param  list<string>  $without
     * @return array<string, mixed>
     */
    abstract protected function body(string $system, array $conversation, array $tools, array $without): array;

    protected function begin(): void {}

    /** One line of the stream, without its end. */
    abstract protected function line(string $line, Turn $turn, Closure $say): void;

    abstract protected function end(Turn $turn): void;

    /**
     * What to leave out after a 400, or null when that would not help.
     *
     * @param  list<string>  $without
     */
    protected function unknown(string $error, array $without): ?string
    {
        return null;
    }

    private function pieces(string $piece, Turn $turn, Closure $say): void
    {
        $this->rest .= $piece;
        while (($end = strpos($this->rest, "\n")) !== false) {
            $line = rtrim(substr($this->rest, 0, $end), "\r");
            $this->rest = substr($this->rest, $end + 1);
            $this->line($line, $turn, $say);
        }
        if (strlen($this->rest) > self::LINE) {
            throw new Trouble('too_large', 502);
        }
    }

    /** What the service calls the problem is only for the owner, and never with the key in it. */
    protected function trouble(int $status, string $error, bool $tools): Trouble
    {
        $data = json_decode($error, true);
        $said = data_get($data, 'error.message') ?? data_get($data, 'error') ?? data_get($data, 'message') ?? '';
        $said = is_string($said) ? $said : '';
        $code = data_get($data, 'error.details.error_code') ?? data_get($data, 'error.code') ?? '';
        $word = match (true) {
            $status >= 300 && $status < 400 => 'redirect',
            $status === 401 => 'wrong_key',
            $status === 402, $code === 'insufficient_quota', $code === 'enforced_spend_limit_reached' => 'no_money',
            $status === 403 => 'forbidden',
            $status === 404 => 'no_model',
            $status === 413 => 'too_much',
            $status === 429 => 'service_limit',
            $status === 400 && $tools && preg_match('~\btools?\b~i', $said) === 1 && preg_match('~support|enabl|allow|unavailable|template~i', $said) === 1 => 'no_tools',
            $status === 400 && preg_match('~context|too long|maximum.*token~i', $said) === 1 => 'too_much',
            $status >= 500 => 'overloaded',
            default => 'refused_request',
        };

        return new Trouble($word, 502, detail: $this->clean("$status $said"));
    }

    /** An error that came in the middle of a stream. */
    protected function broke(mixed $error): Trouble
    {
        $type = is_array($error) ? (string) ($error['type'] ?? '') : '';
        $said = is_array($error) ? (string) (is_string($error['message'] ?? null) ? $error['message'] : '') : (is_string($error) ? $error : '');

        return new Trouble(match ($type) {
            'overloaded_error', 'api_error', 'server_error' => 'overloaded',
            'rate_limit_error' => 'service_limit',
            'authentication_error' => 'wrong_key',
            default => 'broken',
        }, 502, detail: $this->clean($said));
    }

    private function clean(string $said): string
    {
        $said = $this->key === '' ? $said : str_replace($this->key, '...', $said);
        // Some services repeat a part of the key.
        $said = preg_replace(['~\b(?:sk|key|pk)[-_][\w*.-]{4,}~i', '~[\w-]*\*{3,}[\w-]*~', '~[\p{C}\s]+~u'], ['...', '...', ' '], $said) ?? '';

        return mb_strimwidth(trim($said), 0, 240, '...');
    }

    /** @return array<string, mixed>|null */
    protected static function input(string $json): ?array
    {
        $input = trim($json) === '' ? [] : json_decode($json, true, 32);

        return is_array($input) ? $input : null;
    }
}
