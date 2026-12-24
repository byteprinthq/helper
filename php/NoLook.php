<?php

declare(strict_types=1);

namespace Helper;

use RuntimeException;

/** Something the helper cannot see or propose. The message is for the model, `why` is a word for the page. */
final class NoLook extends RuntimeException
{
    public function __construct(string $message, public readonly string $why = 'closed')
    {
        parent::__construct($message);
    }
}
