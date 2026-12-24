<?php

declare(strict_types=1);

namespace Helper;

/** Names and paths. Nothing in here asks the node or the database. */
final class Path
{
    /** A path from the server's own root, without a slash in front. Nothing leads out of it. */
    public static function clean(string $given): string
    {
        $path = [];
        foreach (explode('/', $given) as $part) {
            if ($part === '..') {
                array_pop($path);
            } elseif ($part !== '' && $part !== '.') {
                $path[] = $part;
            }
        }

        return implode('/', $path);
    }

    public static function name(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? $path : substr($path, $cut + 1);
    }

    /** `*` and `?` stand for signs of one name, never for a slash. Capital letters do not matter. */
    public static function fits(string $path, string $pattern): bool
    {
        $wanted = str_replace(['\*', '\?'], ['[^/\x00-\x1f]*', '[^/\x00-\x1f]'], preg_quote($pattern, '~'));

        return preg_match("~^$wanted$~isDu", $path) === 1;
    }

    /** @param iterable<string> $patterns */
    public static function any(string $path, iterable $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (self::fits($path, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** Whether one of the patterns could still be reached through this folder. */
    public static function leads(string $folder, string $pattern): bool
    {
        $depth = substr_count($folder, '/') + 1;
        $parts = explode('/', $pattern);

        return count($parts) > $depth && self::fits($folder, implode('/', array_slice($parts, 0, $depth)));
    }
}
