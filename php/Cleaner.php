<?php

declare(strict_types=1);

namespace Helper;

use Pterodactyl\Models\Server;
use Throwable;

/**
 * Takes private things out of a text before it leaves the panel. The same thing gets the same number, so the text can still be followed.
 * Lines stay lines: line 12 of the cleaned text is line 12 of the file.
 */
final class Cleaner
{
    /** What a covered place looks like, for example "[password 1]". */
    public const string MARK = '~\[(?:password|token|session|address|email|home|word) \d+\]~';

    /** Lines with one of these are never changed by a proposal. */
    public const string CLOSED = '~\[(?:password|token|session|word) \d+\]~';

    /** Already taken out. */
    private const string OUT = '(?!\[(?:address|password|token|session|email|home|word) \d+\])';

    /** @var array<string, array<string, int>> what was found, by kind */
    private array $seen = [];

    /** @var array<string, int> how often something was taken out, by kind */
    public array $counts = [];

    /**
     * @param  list<string>  $secrets  values that are secret on this server
     * @param  list<string>  $words  what the person wants out as well
     */
    public function __construct(private readonly array $secrets = [], private readonly array $words = []) {}

    /**
     * Passwords the panel knows for this server: in its variables and its databases.
     *
     * @return list<string>
     */
    public static function secrets(Server $server): array
    {
        $values = [];
        foreach ($server->variables()->get() as $variable) {
            if (preg_match('~pass|pwd|secret|token|key|auth|login|gslt|webhook~i', $variable->env_variable.' '.$variable->name)) {
                $values[] = (string) ($variable->server_value ?? '');
            }
        }
        foreach ($server->databases as $database) {
            try {
                $values[] = (string) decrypt($database->password);
            } catch (Throwable) {
                $values[] = (string) $database->password;
            }
        }

        // Everyday values would tear holes into the text.
        return array_values(array_unique(array_filter(array_map(trim(...), $values), fn (string $value): bool => strlen($value) >= 3 && ! preg_match('~^(?:true|false|null|none|yes|off|default|changeme|password|admin|root|\d{1,5})$~i', $value))));
    }

    public function clean(string $text): string
    {
        foreach ($this->known() as $pattern) {
            $text = $this->swap($pattern, 'token', $text);
        }
        $words = $this->words;
        usort($words, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($words as $word) {
            $text = $this->swap('~'.preg_quote($word, '~').'~iu', 'word', $text);
        }
        $text = (new Secrets($this->mark(...)))->cover($text);

        // Name and password inside an address: https://name:password@host
        $text = $this->swap('~(?<=://)'.self::OUT.'[^\s/@:\[\]]*:[^\s/@]+(?=@)~', 'password', $text);
        // Shapes of keys everybody knows.
        $text = $this->swap('~(?<=/api/webhooks/)\d+/[\w-]+~', 'token', $text);
        $text = $this->swap('~\beyJ[\w-]{6,}\.[\w-]{6,}(?:\.[\w-]*)?~', 'token', $text);
        $text = $this->swap('~(?:gh[pousr]_\w{20,}|github_pat_\w{20,}|glpat-[\w-]{16,}|xox[abeprs]-[\w-]{10,}|sk[-_](?:live|test|proj|ant)?[\w-]{20,}|AKIA[0-9A-Z]{16}|AIza[\w-]{30,}|cfxk_\w{10,}|ptl[acr]_\w{20,}|mfa\.[\w-]{60,}|\b[MNO][\w-]{22,28}\.[\w-]{6}\.[\w-]{27,})~', 'token', $text);
        // The session of a Minecraft player.
        $text = $this->swap('~(?<=token:)[\w-]{8,}(?::[\w-]{8,})?~', 'session', $text);
        $text = $this->swap('~(?:session[ _-]?(?:id|key|token)?|sessid|PHPSESSID|\bsid)["\']?\h*(?:[:=]|\bis\b)\h*["\']?\K'.self::OUT.'(?!token:)[\w.:%+/=-]{6,}~i', 'session', $text);
        // A long word as machines make them, such as the text of a key.
        $text = preg_replace_callback('~(?<![A-Za-z0-9+/_=-])(?=[A-Za-z0-9+/_-]*[a-z])[A-Za-z0-9+/_-]{40,}={0,2}~', function (array $found): string {
            $signs = strlen($found[0]) - strlen(str_replace(['/', '_', '-'], '', $found[0]));

            return preg_match('~[A-Z]~', $found[0]) === 1 && preg_match('~\d\D+\d~', $found[0]) === 1 && $signs <= strlen($found[0]) / 12 ? $this->mark('token', $found[0]) : $found[0];
        }, $text) ?? throw new Trouble('not_cleaned');

        $text = $this->swap('~(?<![\w.+-])[\w.+-]{1,64}+@(?:[\w-]+\.)+[A-Za-z]{2,24}~u', 'email', $text);
        // Addresses, also inside other words. Four numbers of a version look the same, so those need their word in front or .jar behind.
        $text = $this->swap('~(?<![\d.])(?<![Vv]ersion )(?<![Vv]ersion ")(?<![Vv]ersion: )(?<!\b[Vv])(?!127\.|0\.0\.0\.0(?!\d)|255\.255\.255\.)(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?!\d|\.\d|[\w.-]{0,80}\.jar)~', 'address', $text);
        $text = $this->swap('~(?<=ip-|ec2-|host-)(?:\d{1,3}-){3}\d{1,3}(?!\d)|(?<![\d-])(?:\d{1,3}-){3}\d{1,3}(?=\.[a-z])~i', 'address', $text);
        $text = preg_replace_callback('~(?<![0-9A-Fa-f:])(?!(?<=\w)::)(?=[0-9A-Fa-f:]{0,44}\d)(?:[0-9A-Fa-f]{0,8}:){2,7}[0-9A-Fa-f]{0,4}(?![0-9A-Fa-f:]*\w?::)~', $this->six(...), $text) ?? throw new Trouble('not_cleaned');
        // Folders of people. The one of the server itself says nothing about anybody.
        $text = $this->swap('~(?<=/home/)(?!container\b)'.self::OUT.'[^/\s:"\']+|(?<=/Users/)(?!Shared\b)'.self::OUT.'[^/\s:"\']+|(?<=:[\\\\/]Users[\\\\/])(?!Public\b)'.self::OUT.'[^\\\\/\r\n:"\']+|(?<=:\\\\\\\\Users\\\\\\\\)(?!Public\b)'.self::OUT.'[^\\\\/\r\n:"\']+~', 'home', $text);

        return $text;
    }

    /** An address of the new kind. Letters in front that could belong to it are tried with and without. @param array{string} $found */
    private function six(array $found): string
    {
        $text = $found[0];
        // "2001:db8::1: refused"
        $tail = str_ends_with($text, ':') && ! str_ends_with($text, '::') ? ':' : '';
        $text = $tail === '' ? $text : substr($text, 0, -1);
        for ($cut = 0; $cut < 8 && $cut < (int) strpos($text, ':') + 1; $cut++) {
            $rest = substr($text, $cut);
            if ($rest === '::1' || substr_count($rest, ':') + (int) (preg_match('~\d[0-9A-Fa-f]{2,3}(?:$|:)|[0-9A-Fa-f]{2,3}\d(?:$|:)~', $rest) === 1) < 3) {
                continue;
            }
            if (filter_var($rest, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return substr($text, 0, $cut).$this->mark('address', $rest).$tail;
            }
        }

        return $found[0];
    }

    /**
     * The values the panel knows, longest first, in the ways they are written: as they are, in other signs, and inside base64.
     *
     * @return list<string>
     */
    private function known(): array
    {
        $patterns = [];
        $secrets = $this->secrets;
        usort($secrets, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            $mixed = preg_match('~\d~', $secret) + preg_match('~\p{L}~u', $secret) + preg_match('~[^\p{L}\d]~u', $secret) > 1;
            $quoted = array_map(fn (string $one): string => preg_quote($one, '~'), array_unique([$secret, rawurlencode($secret), urlencode($secret), trim((string) json_encode($secret), '"'),
                trim((string) json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"'), htmlspecialchars($secret, ENT_QUOTES)]));
            $any = '(?:'.implode('|', $quoted).')';
            if (strlen($secret) < 6) {
                // A short one is only taken out where it stands alone, and a plain word only where it is a value.
                $patterns[] = $mixed ? '~(?<![\w])'.$any.'(?![\w])~' : '~(?:[:=]\h*["\']?|["\'])\K'.$any.'(?![\w])~';

                continue;
            }
            // "Survival" as a password must not take out "survival" everywhere.
            $patterns[] = '~'.$any.'~'.($mixed || strlen($secret) >= 12 ? 'iu' : '');
            // Three ways, depending on what stands before it. The signs at both ends mix with the neighbours, so they are left to the pattern.
            $inside = [];
            foreach ([0, 1, 2] as $before) {
                $first = (int) ceil($before * 8 / 6);
                $last = intdiv(($before + strlen($secret)) * 8, 6);
                $inside[] = preg_quote(substr(base64_encode(str_repeat('a', $before).$secret), $first, $last - $first), '~');
            }
            $inside = array_unique([...$inside, ...array_map(fn (string $one): string => strtr($one, ['\+' => '\-', '/' => '_']), $inside)]);
            $patterns[] = '~(?:'.implode('|', $inside).')[A-Za-z0-9+/_-]*={0,2}~';
        }

        return $patterns;
    }

    private function swap(string $pattern, string $kind, string $text): string
    {
        // A pattern that gives up must not let the text pass as if it were clean.
        return preg_replace_callback($pattern, fn (array $found): string => $this->mark($kind, $found[0]), $text) ?? throw new Trouble('not_cleaned');
    }

    private function mark(string $kind, string $value): string
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + 1;
        $value = $kind === 'word' ? mb_strtolower($value) : $value;
        $number = $this->seen[$kind][$value] ??= count($this->seen[$kind] ?? []) + 1;

        return "[$kind $number]";
    }
}
