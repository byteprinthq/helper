<?php

declare(strict_types=1);

namespace Helper;

final class Utf8
{
    /** Text of old programs is often not UTF-8. The number of lines stays the same. */
    public static function fix(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }
}
