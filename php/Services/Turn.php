<?php

declare(strict_types=1);

namespace Helper\Services;

/** What came back for one request: words, and what the model wants to look at or propose. */
final class Turn
{
    public string $text = '';

    /** @var list<array{id: string, name: string, input: array<string, mixed>|null}> null: it could not be read */
    public array $calls = [];

    /** The answer as the service wants to see it again, exactly as it came. */
    public mixed $raw = null;

    /** The service said that this is all. Without it the stream broke. */
    public bool $complete = false;

    /** '' when all is fine, else `length` or `refused`. */
    public string $end = '';

    public int $in = 0;

    public int $out = 0;

    public bool $stopped = false;
}
