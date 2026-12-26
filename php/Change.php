<?php

declare(strict_types=1);

namespace Helper;

use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * A change of lines in a file. `hunks` is all there is: the page shows them, and the press does exactly them.
 * Two hashes make sure of it: of the file as it was, and of the file as it will be.
 *
 * @phpstan-type Hunk array{line: int, before: list<string>, after: list<string>, above?: list<string>, below?: list<string>}
 */
final class Change
{
    private const int MOST_LINES = 80;

    /**
     * @param  list<mixed>  $edits  what the model gave: line, old, new
     * @return array{path: string, hunks: list<Hunk>, was: string, will: string}
     */
    public static function make(string $path, string $bytes, array $edits, Cleaner $cleaner): array
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            throw new NoLook('This file is not UTF-8 text, so it cannot be changed here.', 'binary');
        }
        $real = self::lines($bytes);
        $seen = self::lines($cleaner->clean($bytes));
        $hunks = [];
        foreach ($edits as $edit) {
            if (! is_array($edit) || ! is_string($edit['old'] ?? null) || ! is_string($edit['new'] ?? null)) {
                throw new NoLook('Each change needs line, old and new.');
            }
            $old = self::lines(rtrim($edit['old'], "\r\n"));
            $new = $edit['new'] === '' ? [] : self::lines(rtrim($edit['new'], "\r\n"));
            $at = self::find($seen, $old, (int) ($edit['line'] ?? 0));
            // Lines at both ends that stay the same are not part of the change.
            while ($old !== [] && $new !== [] && $old[0] === $new[0]) {
                array_shift($old);
                array_shift($new);
                $at++;
            }
            while ($old !== [] && $new !== [] && end($old) === end($new)) {
                array_pop($old);
                array_pop($new);
            }
            if ($old === [] && $new === []) {
                continue;
            }
            $before = array_slice($real, $at, count($old));
            $hunks[] = ['line' => $at + 1, 'before' => $before, 'after' => self::after($new, array_slice($seen, $at, count($old)), $before, preg_match('~^\t~m', $bytes) === 1)];
        }
        if ($hunks === []) {
            throw new NoLook('This changes nothing.');
        }
        usort($hunks, fn (array $a, array $b): int => $a['line'] <=> $b['line']);
        $end = 0;
        $lines = 0;
        foreach ($hunks as $hunk) {
            if ($hunk['line'] <= $end) {
                throw new NoLook('Two of the changes touch the same lines.');
            }
            $end = max($hunk['line'] + count($hunk['before']) - 1, $hunk['line'] - 1);
            $lines += count($hunk['before']) + count($hunk['after']);
        }
        if ($lines > self::MOST_LINES) {
            throw new NoLook('Too many lines for one change. Propose only what is needed.', 'large');
        }
        // Two lines around it, so that a person sees where it is. With secrets covered, and only to be read: the press does not look at them.
        $many = count($seen) - (end($seen) === '' ? 1 : 0);
        foreach ($hunks as $n => $hunk) {
            $from = $hunk['line'] - 1;
            $free = $n === 0 ? 0 : $hunks[$n - 1]['line'] - 1 + count($hunks[$n - 1]['before']) + count($hunks[$n - 1]['below']);
            $first = max($free, $from - 2);
            $next = $from + count($hunk['before']);
            $hunks[$n]['above'] = array_slice($seen, $first, max(0, $from - $first));
            $hunks[$n]['below'] = array_slice($seen, $next, max(0, min(2, ($hunks[$n + 1]['line'] ?? $many + 1) - 1 - $next)));
        }
        $will = self::apply($bytes, $hunks);
        self::still($path, $bytes, $will);

        return ['path' => $path, 'hunks' => $hunks, 'was' => hash('sha256', $bytes), 'will' => hash('sha256', $will)];
    }

    /** @param list<Hunk> $hunks */
    public static function apply(string $bytes, array $hunks): string
    {
        $lines = explode("\n", $bytes);
        $last = count($lines) - 1;
        // How a line ends in this file. The last one has no end.
        $ends = fn (int $n): ?string => $n < $last && isset($lines[$n]) ? (str_ends_with($lines[$n], "\r") ? "\r" : '') : null;
        foreach (array_reverse($hunks) as $hunk) {
            $at = $hunk['line'] - 1;
            $many = count($hunk['before']);
            if ($at < 0 || $at + $many > count($lines) || self::bare(array_slice($lines, $at, $many)) !== $hunk['before']) {
                throw new NoLook('The file is not as it was.', 'changed');
            }
            // A line more ends like the one above it.
            $near = null;
            for ($n = $at + $many - 1; $n >= 0 && $near === null; $n--) {
                $near = $ends($n);
            }
            $new = [];
            foreach ($hunk['after'] as $n => $line) {
                $new[] = $line.(($n < $many ? $ends($at + $n) : null) ?? $near ?? '');
            }
            if ($at + $many > $last) {
                if ($new !== []) {
                    $new[array_key_last($new)] = (string) end($hunk['after']);
                    if ($many === 0 && $at > 0) {
                        $lines[$at - 1] .= $near ?? '';
                    }
                } elseif ($at > 0 && $many > 0) {
                    $lines[$at - 1] = self::bare([$lines[$at - 1]])[0];
                }
            }
            array_splice($lines, $at, $many, $new);
        }

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return self::bare(explode("\n", $text));
    }

    /** @param list<string> $lines @return list<string> */
    private static function bare(array $lines): array
    {
        return array_map(fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    /**
     * @param  list<string>  $seen
     * @param  list<string>  $old
     */
    private static function find(array $seen, array $old, int $line): int
    {
        $fits = function (int $at) use ($seen, $old): bool {
            foreach ($old as $n => $text) {
                if (! isset($seen[$at + $n]) || rtrim($seen[$at + $n]) !== rtrim($text)) {
                    return false;
                }
            }

            return true;
        };
        if ($line >= 1 && $fits($line - 1)) {
            return $line - 1;
        }
        // Wrong number, right text: fine when the text is there once.
        $places = implode('', $old) === '' ? [] : array_values(array_filter(array_keys($seen), $fits));
        if (count($places) !== 1) {
            throw new NoLook($places === [] ? 'The old text is not in the file like this. Read the file again and copy the lines exactly.' : 'The old text is there several times. Give the right number of the line.');
        }

        return $places[0];
    }

    /**
     * The new lines with the real values where something harmless was covered. Lines with a secret stay closed.
     *
     * @param  list<string>  $new
     * @param  list<string>  $seen  the old lines as the model saw them
     * @param  list<string>  $real  the old lines as they are
     * @param  bool  $tabs  whether the file is indented with tabs
     * @return list<string>
     */
    private static function after(array $new, array $seen, array $real, bool $tabs): array
    {
        $values = [];
        foreach ($seen as $n => $line) {
            if ($line === $real[$n]) {
                if (preg_match(Cleaner::MARK, $line) === 1) {
                    throw new NoLook('This line cannot be changed here.');
                }

                continue;
            }
            if (preg_match(Cleaner::CLOSED, $line) === 1 || preg_match(Cleaner::MARK, $real[$n]) === 1) {
                throw new NoLook('This line holds a private value. The person has to change it in the file manager; say how.');
            }
            // The text between the covered places tells what stood there.
            $parts = preg_split(Cleaner::MARK, $line) ?: [];
            preg_match_all(Cleaner::MARK, $line, $marks);
            if (preg_match('~^'.implode('(.+?)', array_map(fn (string $part): string => preg_quote($part, '~'), $parts)).'$~Dsu', $real[$n], $found) === 1) {
                $values += array_combine($marks[0], array_slice($found, 1));
            }
        }
        foreach ($new as &$line) {
            $line = strtr($line, $values);
            if (preg_match(Cleaner::MARK, $line) === 1) {
                throw new NoLook('The new text holds a covered value. Leave such lines as they are.');
            }
            if (mb_strlen($line) > 2000) {
                throw new NoLook('A line is too long.', 'large');
            }
            // Some files are indented with tabs. A tab stands nowhere else, and it is drawn.
            if (! Signs::fine($tabs ? ltrim($line, "\t ") : $line)) {
                throw new NoLook('The new text holds a sign that cannot be seen ('.Signs::first($tabs ? ltrim($line, "\t ") : $line).'). Write it without such signs, also where the old text has them.');
            }
        }

        return $new;
    }

    /** A file that could be read before must be readable afterwards. */
    private static function still(string $path, string $was, string $will): void
    {
        $kind = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $reads = function (string $text) use ($kind): bool {
            if ($kind === 'json') {
                return json_validate($text);
            }
            try {
                Yaml::parse($text);

                return true;
            } catch (Throwable) {
                return false;
            }
        };
        if (in_array($kind, ['json', 'yml', 'yaml'], true) && class_exists(Yaml::class) && $reads($was) && ! $reads($will)) {
            throw new NoLook("After this change the file would no longer be valid $kind. Check commas, quotes and blanks.");
        }
    }
}
