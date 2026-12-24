<?php

declare(strict_types=1);

namespace Helper;

/**
 * Finds values that a name announces as secret, line by line: in settings files of any kind, in commands, and in what a console says.
 * A value that goes on in the next lines is followed. When it is not clear where a value ends, the rest of the line belongs to it.
 */
final class Secrets
{
    private const string STRONG = 'pass(?:words?|wds?|phrases?|codes?|wort|keys?)|(?<!com|by|tres|sur|over|under|tres)pass(?![a-z])|pwd|psw|(?<![a-z])pw(?![a-z])|secrets?(?!ar)|tokens?(?!i[sz])|webhooks?|credentials?|gslt|api[ _.-]?keys?|(?:access|private|auth|client|master|encryption|signing|forwarding|license|licence|security|steam|server)[ _.-]?keys?|authorization|cookies?|(?<![a-z])(?:otp|totp|pin(?:[_-]?code)?)(?![a-z])|mot[ _.-]de[ _.-]passe|contrase(?:ñ|n)a|пароль|密码|口令|كلمة (?:السر|المرور)';

    private const string QUOTE = '(?:\\\\*["\'`]|&quot;|&apos;|&#0*3[49];|&#x0*2[27];|%2[27])';

    private const string IS = '(?:=>|->|:=|==|[:=：]|\|(?=\s*[^\s])|%3[ad]|&#0*(?:58|61);|&#x0*3[ad];|&colon;|&equals;|\bis\b(?!\s+'.self::TALK.')\s*:?)';

    /** Words that follow "password" in a sentence. */
    private const string TALK = '(?:is|was|were|are|not|has|have|had|must|should|can|cannot|could|will|may|for|from|in|on|of|at|to|by|with|and|or|but|if|as|the|an?|no|set|unset|changed|missing|empty|incorrect|wrong|invalid|required|protected|protection|accepted|rejected|failed|authentication|updated|configured|loaded|found|too|does|did|file|field|option|setting|value|length|check|mismatch|error)\b';

    /** Values that say nothing: a switch, nothing at all, or a covered place. */
    private const string PLAIN = '(?:true|false|null|none|nil|undefined|yes|no|on|off|\~|""|\'\'|\[\]|\{\}|\\\\"\\\\"|["\']?\[[a-z]+ \d+\]["\']?)';

    /** One word of a shell, also with quotes in it. */
    private const string WORD = '(?:"[^"]*"?|\'[^\']*\'?|[^\s"\'])++';

    /** A line of a key: letters and digits without a blank. */
    private const string KEY = '~^[\s>|"\'#*-]*[A-Za-z0-9+/=_-]+(?:\\\\n)?["\',\s]*$~';

    /** Commands of players that carry a password. */
    private const string LOGIN = '~(?<![\w/.:-])/(?:[\w-]+:)?(?:login|register|reg|l|log|logar|registrar|changepass(?:word)?|changepw|setpassword|cp|unregister|premium|2fa|totp|captcha)\s+\K\S.*|\b(?:authme|nlogin|loginsecurity|jpremium|librelogin|openlogin|fastlogin|xauth)\s+(?:login|register|reg|changepass(?:word)?|setpassword|password|cp|unregister)\s+\K\S.*|\+login\s+\K(?!anonymous\b)[^\s+]\S*(?:\s+(?![+-])\S+)*~i';

    /** Programs that take a password behind a short option, and shapes that are secret wherever they stand. */
    private const array SHAPES = [
        '~\b(?:mysql|mariadb)[\w-]*(?:\.exe)?\s[^\n]{0,300}?(?<=\s)-p\K(?!\s)'.self::WORD.'~',
        '~\b(?:sshpass\s+-p|redis-cli\b[^\n]{0,200}?\s(?:-a|--pass)|(?:curl|wget)\s[^\n]{0,300}?(?<=\s)(?:-u|--user))\s*\K'.self::WORD.'~',
        '~[?&;#](?:[\w.-]{0,40}(?:key|sig|signature|auth|code|hash|pass|pwd|session|sid|token|secret))=\K[^&\s"\'<>]+~i',
        '~\$(?:SHA\w*|2[abxy]?|argon2\w*|[156]|pbkdf2[\w-]*|scrypt)\$\K\S+~',
        '~\bIDENTIFIED\s+BY\s+[\'"]\K[^\'"]+~i',
        '~\b(?:Bearer|Basic)\s+\K[\w.+/=-]{8,}~i',
    ];

    /** @var array{how: string, indent: int, until: string, first: bool}|null what the next lines still belong to */
    private ?array $open = null;

    /** Where the line that is being read ends, blanks left out. */
    private int $end = 0;

    /**
     * @param  callable(string $kind, string $value): string  $mark
     */
    public function __construct(private $mark) {}

    /** The same text with marks. The number of lines stays the same. */
    public function cover(string $text): string
    {
        $lines = explode("\n", $text);
        $keys = self::keys($lines);
        $this->open = null;
        foreach ($lines as $n => $line) {
            $end = str_ends_with($line, "\r") ? "\r" : '';
            $line = $end === '' ? $line : substr($line, 0, -1);
            $whole = [strspn($line, " \t"), strlen(rtrim($line))];
            $spans = match (true) {
                trim($line) === '' => [],
                isset($keys[$n]) => [[...$whole, 'token']],
                $this->goes($line) => [[...$whole, 'token']],
                default => $this->found($line),
            };
            $lines[$n] = $this->marked($line, $spans).$end;
        }

        return implode("\n", $lines);
    }

    /**
     * Lines that are a private key, also when its beginning or its end is cut off, and lines that are nothing but one mixed word.
     *
     * @param  list<string>  $lines
     * @return array<int, true>
     */
    private static function keys(array $lines): array
    {
        $all = [];
        $in = $run = false;
        foreach ($lines as $n => $line) {
            if (! $in && strlen($line) < 12 && ! $run) {
                continue;
            }
            $begin = preg_match('~-----BEGIN [A-Z0-9 ]*(?:PRIVATE KEY|SECRET)[A-Z ]*-----|^Private-Lines:~', $line) === 1;
            $end = str_contains($line, '-----END ') && preg_match('~-----END [A-Z0-9 ]*(?:PRIVATE KEY|SECRET)[A-Z ]*-----~', $line) === 1;
            $like = preg_match(self::KEY, $line) === 1;
            if ($begin || $end) {
                $all[$n] = true;
                $in = $begin && ! $end;
                // The beginning is missing: what stands above belongs to it.
                for ($m = $n - 1; $end && ! $begin && $m >= 0 && ! isset($all[$m]) && (preg_match(self::KEY, $lines[$m]) === 1 || trim($lines[$m]) === ''); $m--) {
                    $all[$m] = true;
                }
                $run = false;

                continue;
            }
            if ($in) {
                if ($like || trim($line) === '' || preg_match('~^\s*[\w-]+: \S~', $line) === 1) {
                    $all[$n] = true;

                    continue;
                }
                $in = false;
            }
            $word = trim($line, " \t\r\"',;");
            if ($like && ($run || self::mixed($word))) {
                $all[$n] = true;
                $run = $run || strlen($word) >= 40;
            } else {
                $run = false;
            }
        }

        return $all;
    }

    /** A word as machines make them: small and large letters with digits in several places. */
    private static function mixed(string $word): bool
    {
        return strlen($word) >= 12 && preg_match('~^[A-Za-z0-9+/=_-]+$~', $word) === 1 && preg_match('~[a-z]~', $word) && preg_match('~[A-Z]~', $word) && preg_match('~\d\D+\d~', $word)
            && substr_count($word, '/') + substr_count($word, '_') + substr_count($word, '-') <= max(2, strlen($word) / 16);
    }

    /** Whether this line still belongs to a value that began above. */
    private function goes(string $line): bool
    {
        if ($this->open === null) {
            return false;
        }
        ['how' => $how, 'indent' => $indent, 'until' => $until, 'first' => $first] = $this->open;
        $this->open['first'] = false;
        $deeper = strspn($line, " \t") > $indent;
        $named = preg_match('~^\s*-?\s*["\']?[\w.-]+["\']?\s*[:=]~', $line) === 1;
        if ($how === 'until') {
            if (($to = strpos($line, $until)) !== false) {
                $this->open = null;
            }

            return $to === false || trim(substr($line, 0, $to)) !== '';
        }
        if ($how === 'brackets') {
            $depth = (int) $until + self::depth($line);
            $this->open = $depth > 0 ? ['until' => (string) $depth] + $this->open : null;

            // The last bracket itself says nothing.
            return $depth > 0 || preg_match('~^\s*[\]})]+[,;]?\s*$~', $line) !== 1;
        }
        if ($how === 'value') {
            if (preg_match('~^\W*value\b~i', $line) === 1 || ($deeper && preg_match('~^\s*<~', $line) === 1)) {
                $this->open = null;

                return true;
            }
            $this->open = $first ? $this->open : null;

            return false;
        }
        $yes = match ($how) {
            'next' => true,
            'colon' => preg_match('~^\s*:~', $line) === 1,
            'more' => $deeper && ! $named,
            // Nothing stood behind the name: what is moved in, points of a list, or a single word.
            default => $deeper || preg_match('~^\s*- ~', $line) === 1 && strspn($line, " \t") === $indent || $first && preg_match('~^\s*(?:"[^"]*"|\'[^\']*\'|[^\s:=\[<{}#]+)\s*,?\s*$~', $line) === 1,
        };
        if (! $yes || in_array($how, ['next', 'colon'], true)) {
            $this->open = null;
        }
        if ($yes && $how === 'next' && preg_match('~(?<!\\\\)(?:\\\\\\\\)*\\\\$~', $line) === 1) {
            $this->follow('next', $line);
        }

        return $yes;
    }

    private function follow(string $how, string $line, string $until = ''): void
    {
        $this->open = ['how' => $how, 'indent' => strspn($line, " \t"), 'until' => $until, 'first' => true];
    }

    /** How many brackets stay open, those between quotes left out. */
    private static function depth(string $text): int
    {
        $bare = preg_replace('~"(?:[^"\\\\]|\\\\.)*+"|\'[^\']*+\'~', '', $text) ?? $text;

        return substr_count($bare, '[') + substr_count($bare, '{') - substr_count($bare, ']') - substr_count($bare, '}');
    }

    /** @return list<array{int, int, string}> from, to, kind */
    private function found(string $line): array
    {
        $long = strlen($line);
        $this->end = strlen(rtrim($line));
        $spans = [];
        foreach ([self::LOGIN, ...self::SHAPES] as $shape) {
            if (preg_match_all($shape, $line, $all, PREG_OFFSET_CAPTURE) === false) {
                return [[0, $long, 'token']];
            }
            foreach ($all[0] as [$value, $at]) {
                $spans[] = [$at, $at + strlen(rtrim($value)), 'token'];
            }
        }
        if (preg_match('~^\s*\?\s.*(?:'.self::STRONG.')\W*$~iu', substr($line, 0, 200)) === 1) {
            $this->follow('colon', $line);

            return $spans;
        }
        // Bytes that are no text would let the expressions with "u" give up.
        $text = mb_check_encoding($line, 'UTF-8') ? $line : mb_convert_encoding($line, 'UTF-8', 'ISO-8859-1');
        if (strlen($text) !== $long) {
            return preg_match('~(?:'.self::STRONG.')~iu', $text) === 1 ? [[0, $long, 'token']] : $spans;
        }
        $at = 0;
        $names = '~(?<strong>'.self::STRONG.')|(?<weak>(?<=[A-Za-z0-9][_.-])(?i:keys?)(?![A-Za-z0-9])|(?<=[a-z0-9])Keys?(?![a-z])|(?<![\w.-])(?i:key)(?=["\'\s]*[:=]))~u';
        $names = str_replace('(?<strong>', '(?<strong>(?i)', $names);
        while ($at < $long) {
            $fits = preg_match($names, $line, $name, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $at);
            if ($fits === false) {
                return [[0, $long, 'token']];
            }
            if ($fits === 0) {
                break;
            }
            [$word, $start] = $name[0];
            $at = $start + strlen($word);
            // The name of a covered place itself.
            if ($start > 0 && $line[$start - 1] === '[' && preg_match('~\G \d+\]~', $line, $mark, 0, $at) === 1) {
                $at += strlen($mark[0]);

                continue;
            }
            $span = $this->value($line, $start, $word, $name['strong'][0] === null, $at);
            if ($span !== null) {
                $spans[] = [...$span, preg_match('~pass|pwd|pw~i', $word) === 1 ? 'password' : 'token'];
                $at = max($at, $span[1]);
            }
        }

        return $spans;
    }

    /**
     * The value behind a name.
     *
     * @param  int  $at  behind the name; moved on when more of the line has been read
     * @return array{int, int}|null
     */
    private function value(string $line, int $start, string $word, bool $weak, int &$at): ?array
    {
        $at += strspn($line, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.-', $at);
        $back = strspn(strrev(substr($line, max(0, $start - 80), min($start, 80))), 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.-:$');
        $name = substr($line, $start - $back, $at - $start + $back);
        $first = $start - $back;
        $before = substr($line, max(0, $first - 60), min($first, 60));
        // "PasswordEncoder.java:41" is a place in a program.
        if (preg_match('~\.(?:java|kt|scala|groovy|py|js|mjs|ts|cs|lua|sk|cpp|go|rs|rb|php)$~i', $name) === 1 && preg_match('~\G:\d~', $line, $place, 0, $at) === 1) {
            return null;
        }
        $end = $this->end;
        $near = substr($line, $at, 200);

        // <password>value</password>
        if (! $weak && str_ends_with($before, '<') && ($close = strpos($line, '>', $at)) !== false) {
            if ($line[$close - 1] === '/') {
                $at = $close;

                return $close - 1 > $at ? [$at, $close - 1] : null;
            }
            $to = strpos($line, '</', $close);
            $at = $to === false ? $end : $to;
            if ($to === false) {
                $this->follow('until', $line, '</');
            }

            return trim(substr($line, $close + 1, $at - $close - 1)) === '' ? null : self::unless($line, $close + 1, $at);
        }
        // name="password" value="x", and the same in JSON: the value has a name of its own.
        if (! $weak && preg_match('~\b(?:name|key|id|property|entry|field|option|setting|variable|env)["\'\\\\]*\s*[:=]\s*["\'\\\\]+[\w. :-]*$~i', $before) === 1 && preg_match('~^[\w. -]*["\'\\\\]+~', $near, $quote) === 1) {
            $rest = $at + strlen($quote[0]);
            $at = $end;
            if (preg_match('~\bvalue["\'\\\\]*\s*[:=]\s*~i', substr($line, 0, $first), $other, PREG_OFFSET_CAPTURE) === 1) {
                return [$other[0][1] + strlen($other[0][0]), $end];
            }
            if (trim(substr($line, $rest), " \t,;/>}])") === '') {
                $this->follow('value', $line);

                return null;
            }

            return self::unless($line, $rest, $end);
        }

        $option = preg_match('~(?:^|[\s"\'])[+-]*$~', $before) === 1 && preg_match('~^[+-]~', ltrim(substr($line, $first - strspn(strrev($before), '+-'), 3))) === 1 || str_starts_with($name, '-');
        $query = preg_match('~[?&]$~', $before) === 1;
        if (preg_match('~^(?:'.self::QUOTE.'|[\])])*\s*(?:'.self::QUOTE.')?\s*'.self::IS.'\s*~iu', $near, $sign) !== 1) {
            return $weak ? null : $this->beside($line, $name, $before, $at, $option);
        }
        $from = $at + strlen($sign[0]);
        $rest = substr($line, $from, 400);
        $yaml = str_contains($sign[0], ':');
        if (trim($rest) === '') {
            if (! $weak) {
                $this->follow($yaml ? 'block' : 'more', $line);
            }
            $at = $end;

            return null;
        }
        foreach (['"""', "'''"] as $three) {
            if (str_starts_with($rest, $three)) {
                $to = strpos($line, $three, $from + 3);
                if ($to === false) {
                    $this->follow('until', $line, $three);
                }

                return ($to === false ? $end : $to) > $from + 3 ? [$from + 3, $to === false ? $end : $to] : null;
            }
        }
        if (preg_match('~^'.self::PLAIN.'\s*(?:$|[,;}\]#<&"\')/])~i', $rest, $plain) === 1) {
            $at = $from + strlen(rtrim($plain[0], ',;}])<&"\'/'));

            return null;
        }
        // "max-tokens: 5" is a plain setting, and a token or key of five digits is none.
        if (preg_match('~^["\']?-?\d+(?:\.\d+)?["\']?\s*(?:$|[,;}\]#])~', $rest, $number) === 1 && (preg_match('~(?:^|[._-]|(?<=[a-z])(?=[A-Z]))(?i:max|min|count|limit|length|size|time|timeout|expir\w*|ttl|interval)(?:s?$|[._-]|(?=[A-Z]))~', $name) === 1
            || strlen($number[0]) <= 7 && ($weak || preg_match('~token|key|cookie~i', $word) === 1))) {
            $at = $from + strlen($number[0]) - 1;

            return null;
        }
        // "Unexpected token: }" is about the file and not a secret.
        if (preg_match('~(?:unexpected|invalid|illegal|unknown|expected|missing|bad)\s+$~i', $before) === 1 && preg_match('~^["\'`]?[^\w\s"\'`]{1,3}["\'`]?(?:\s|$)~', $rest) === 1) {
            return null;
        }
        if ($weak && (preg_match('~^["\']?[a-z_]+:[a-z_/.]+["\']?\s*(?:$|[,;}\]#])~', $rest) === 1
            || strtolower($name) === 'key' && preg_match('~^["\'\\\\]*(?![A-Za-z]+(?:[_-](?:[A-Za-z]+|\d{1,3}))*\d{0,3}(?![\w+/=-]))(?:(?=[\w+/=-]*\d)(?=[\w+/=-]*[A-Za-z])[\w+/=-]{8,}|[A-Za-z0-9+/=]{24,})~', $rest) !== 1)) {
            return null;
        }
        if ($option || $query) {
            $long = preg_match($query ? '~\G[^&\s"\'<>]+~' : '~\G'.self::WORD.'~', $line, $one, 0, $from) === 1 ? strlen($one[0]) : $end - $from;

            return self::unless($line, $from, $from + $long);
        }
        if (preg_match('~^[|>][+-]?\d?[+-]?\s*(?:#.*)?$~', $rest) === 1) {
            $this->follow('block', $line);
            $at = $end;

            return null;
        }
        if (($rest[0] === '[' || $rest[0] === '{') && preg_match('~^\[[a-z]+ \d+\]~', $rest) !== 1) {
            $to = $this->bracket($line, $from);
            if ($to === null) {
                $depth = self::depth(substr($line, $from));
                if ($depth > 0 && ($yaml || preg_match('~[,\[{]$~', substr($line, 0, $end)) === 1)) {
                    $this->follow('brackets', $line, (string) $depth);
                }
                $at = $end;

                return $end > $from + 1 ? [$from + 1, $end] : null;
            }

            return $to > $from + 1 ? [$from + 1, $to] : null;
        }
        if (preg_match('~^'.self::QUOTE.'~i', $rest, $quote) === 1) {
            $open = strlen($quote[0]);
            $to = $open === 1 ? (preg_match($quote[0] === '"' ? '~\G(?:[^"\\\\]|\\\\.)*+(?=")~' : '~\G(?:[^'.$quote[0].']|'.$quote[0].$quote[0].')*+(?='.$quote[0].')~', $line, $inside, 0, $from + 1) === 1 ? $from + 1 + strlen($inside[0]) : null)
                : (($found = stripos($line, $quote[0], $from + $open)) === false ? null : $found);
            if ($to !== null && preg_match('~^\s*(?:$|[\s,;:}\])>#/&|?\\\\])~', substr($line, $to + $open, 20)) === 1) {
                return self::unless($line, $from + $open, $to, $at);
            }
            if ($to === null) {
                $this->follow('more', $line);
            }

            return self::unless($line, $from + $open, $end);
        }
        $this->follow(preg_match('~(?<!\\\\)(?:\\\\\\\\)*\\\\$~', $line) === 1 ? 'next' : 'more', $line);

        return self::unless($line, $from, $end);
    }

    /** A value with only a blank between it and its name. */
    private function beside(string $line, string $name, string $before, int $at, bool $option): ?array
    {
        if (preg_match('~\G["\']?\s+(?=\S)~', $line, $blank, 0, $at) !== 1) {
            return null;
        }
        $from = $at + strlen($blank[0]);
        $next = substr($line, $from, 300);
        $take = match (true) {
            preg_match('~(?:unexpected|invalid|illegal|unknown|expected|missing|bad)\s+$~i', $before) === 1 => false,
            preg_match('~^(?:'.self::TALK.'|\(|'.self::PLAIN.'(?:\s|$))~i', $next) === 1 => false,
            $option => true,
            // "set password x", "sv_password x", "rcon.password x": the whole line, or a name no sentence has.
            preg_match('~^\s*(?:set[as]?\s+)?$~i', $before) === 1 && preg_match('~^\S+\s*$~', $next) === 1, preg_match('~[._]~', $name) === 1, preg_match('~\brcon[ _.-]$~i', $before) === 1 => true,
            preg_match('~^["\'][^"\']{3,}["\']~', $next) === 1 => true,
            // Else only what does not look like a word.
            default => preg_match('~^(?=[^\s"\',;)]*\d)(?=[^\s"\',;)]*[A-Za-z])[^\s"\',;)]{5,}~', $next) === 1,
        };
        if (! $take || preg_match('~\G'.self::WORD.'~', $line, $word, 0, $from) !== 1) {
            return null;
        }

        return self::unless($line, $from, $from + strlen($word[0]));
    }

    /** Where a list or a group that begins here ends, or null when it goes on below. */
    private function bracket(string $line, int $from): ?int
    {
        $depth = 0;
        for ($at = $from; preg_match('~"(?:[^"\\\\]|\\\\.)*+"|\'[^\']*+\'|[\[\]{}]~', $line, $one, PREG_OFFSET_CAPTURE, $at) === 1; $at = $one[0][1] + strlen($one[0][0])) {
            $depth += match ($one[0][0]) {
                '[', '{' => 1,
                ']', '}' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $one[0][1];
            }
        }

        return null;
    }

    /** @return array{int, int}|null nothing when it is covered already */
    private static function unless(string $line, int $from, int $to, ?int &$at = null): ?array
    {
        $at = max($at ?? 0, $to);
        $value = trim(substr($line, $from, $to - $from), " \t\"'");

        return $value === '' || preg_match('~^(?:\[[a-z]+ \d+\][\s"\',;/>}\])]*)+$~', $value) === 1 ? null : [$from, $to];
    }

    /** @param list<array{int, int, string}> $spans */
    private function marked(string $line, array $spans): string
    {
        sort($spans);
        $all = '';
        $at = 0;
        $many = count($spans);
        for ($n = 0; $n < $many; $n++) {
            [$from, $to, $kind] = $spans[$n];
            while ($n + 1 < $many && $spans[$n + 1][0] < $to) {
                $to = max($to, $spans[++$n][1]);
            }
            // Covered places stay as they are, and none is cut in two.
            if (preg_match('~\G\[[a-z]+ \d+\]~', $line, $mark, 0, $from) === 1 && trim(substr($line, $from + strlen($mark[0]), max(0, $to - $from - strlen($mark[0])))) === '') {
                continue;
            }
            $value = substr($line, $from, $to - $from);
            $all .= substr($line, $at, $from - $at).($this->mark)($kind, $value);
            $at = $to;
        }

        return $all.substr($line, $at);
    }
}
