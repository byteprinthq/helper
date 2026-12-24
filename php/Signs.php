<?php

declare(strict_types=1);

namespace Helper;

/** Signs nobody can see: they steer, turn the direction around, or look like nothing. In what a press does they have no place. */
final class Signs
{
    private const string HIDDEN = '\p{C}\p{Zl}\p{Zp}\x{A0}\x{34F}\x{115F}\x{1160}\x{1680}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2000}-\x{200A}\x{202F}\x{205F}\x{2800}\x{3000}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1D159}\x{E0100}-\x{E01EF}';

    /** What the person sees is all there is. */
    public static function fine(string $line): bool
    {
        return preg_match('~['.self::HIDDEN.']~u', $line) === 0;
    }

    /** The first hidden sign by its name, for example "U+202E". */
    public static function first(string $line): string
    {
        foreach (self::pieces($line) as $piece) {
            if (isset($piece[1])) {
                return $piece[0];
            }
        }

        return '';
    }

    public static function without(string $text): string
    {
        return preg_replace('~['.self::HIDDEN.']+~u', '', $text) ?? '';
    }

    /**
     * A line as the page draws it: pieces of text, and between them marks for what cannot be seen.
     *
     * @return list<array{0: string, 1?: true}>
     */
    public static function pieces(string $line): array
    {
        $all = [];
        // Bytes that are no text would let the expression for the rest give up, so they are taken out first.
        preg_match_all('~(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++|.~s', $line, $runs);
        foreach ($runs[0] as $run) {
            if (! mb_check_encoding($run, 'UTF-8')) {
                $all[] = [sprintf('0x%02X', ord($run)), true];

                continue;
            }
            foreach (preg_split('~(['.self::HIDDEN.'])~u', $run, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $all[] = self::fine($part) ? [$part] : [match ($part) {
                    "\r" => 'CR',
                    "\n" => 'LF',
                    "\t" => 'TAB',
                    default => sprintf('U+%04X', mb_ord($part, 'UTF-8')),
                }, true];
            }
        }

        return $all;
    }
}
