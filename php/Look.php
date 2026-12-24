<?php

declare(strict_types=1);

namespace Helper;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Contracts\Files\ReadsFileContents;
use Pterodactyl\Contracts\Servers\ReadsServerLogs;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Throwable;

/**
 * The eyes of the helper: one server, one person, and only what this person sees anyway. Everything that comes out is cleaned.
 * There is no way to name another server here.
 */
final class Look
{
    /** The largest file that can be read as a whole and changed. */
    public const int WHOLE = 512 * 1024;

    private const int LARGEST = 64 * 1024 * 1024;

    /** So much of one look goes to the service. */
    private const int PIECE = 24_000;

    /** Names that are never read or changed, whatever the owner allows: keys, and lists of players with their addresses. */
    private const array NEVER = ['.env*', '*.pem', '*.key', '*.jks', '*.p12', '*.pfx', 'id_*', '*.ppk', 'banned-ips.json', 'usercache.json', '*.gz', '*.zip', '*.jar', '*.db', '*.sqlite*', '.htpasswd', '.netrc', '.git-credentials', '*.secret', '*secret*', '*password*', '*credential*', 'token.*', 'tokens.*', '*.kdbx', '*.asc', '*.gpg'];

    private Hidden $hidden;

    /** @var array<string, array<string, array{file: bool, link: bool, size: int}>> */
    private array $folders = [];

    /** @var array<string, string> */
    private array $read = [];

    /** @var array<string, true> what this answer has looked at */
    private array $used = [];

    /**
     * @param  list<string>  $allowed  of console, files, startup
     * @param  bool  $undo  taking back a change works also when the owner has closed the helper's eyes since then
     */
    /** Whether repairs may be offered for the server that is looked at. */
    public function changes(): bool
    {
        return Rules::changes($this->server);
    }

    public function __construct(private Server $server, private User $user, private readonly array $allowed, private readonly Cleaner $cleaner, private readonly bool $undo = false)
    {
        $this->hidden = Hidden::of($server);
    }

    public function may(string $what): bool
    {
        if ($this->undo) {
            return $what === 'files' && $this->user->can('file.read', $this->server) && $this->user->can('file.read-content', $this->server);
        }

        return in_array($what, $this->allowed, true) && in_array($what, Rules::looks($this->user, $this->server), true);
    }

    /** Asked anew before every look: a right, a switch or the server itself can go while an answer is being written. */
    public function renew(): void
    {
        if ($this->undo) {
            return;
        }
        [$this->user, $this->server] = Rules::now($this->user, $this->server);
        $this->hidden = Hidden::of($this->server);
    }

    /** Before anything is sent: what was read already goes out again with every request, so its rights must still be there. */
    public function still(): void
    {
        $this->renew();
        if (! array_all(array_keys($this->used), $this->may(...))) {
            throw new Trouble('not_allowed', 403);
        }
    }

    /** @return array{User, Server} as they were read last */
    public function who(): array
    {
        return [$this->user, $this->server];
    }

    public function state(): string
    {
        $this->renew();
        $limits = $this->server;
        $lines = ['egg: '.$this->plain((string) $this->server->egg?->name), 'install status: '.($this->server->status ?? 'installed'),
            'limits: memory '.($limits->memory ?: 'unlimited').' MB, disk '.($limits->disk ?: 'unlimited').' MB, cpu '.($limits->cpu ?: 'unlimited').' %',
            'port: '.($this->server->allocation->port ?? 'none')];
        try {
            $now = app(ReadsServerState::class)->read($this->server);
            $lines[] = "power: $now->state";
            $lines[] = 'uses now: memory '.intdiv($now->memoryBytes, 1024 * 1024).' MB, disk '.intdiv($now->diskBytes, 1024 * 1024).' MB, cpu '.round((float) $now->cpuAbsolute).' %, running for '.intdiv($now->uptime, 1000).' s';
        } catch (Throwable) {
            $lines[] = 'power: unknown, the node does not answer';
        }

        return $this->cleaner->clean(implode("\n", $lines));
    }

    /** @return array{text: string, lines: int} */
    public function console(): array
    {
        $this->need('console');
        try {
            $lines = app(ReadsServerLogs::class)->read($this->server);
        } catch (Throwable) {
            throw new NoLook('The console cannot be read right now.', 'failed');
        }
        $text = preg_replace('~\e\[[0-9;?]*[A-Za-z]~', '', implode("\n", $lines)) ?? '';

        return ['text' => $text === '' ? '(empty)' : $this->end($this->cleaner->clean(Utf8::fix($text))), 'lines' => count($lines)];
    }

    public function startup(): string
    {
        $this->need('startup');
        $lines = ['docker image: '.$this->server->image, 'start command: '.$this->server->startup];
        foreach ($this->server->variables()->where('user_viewable', true)->get() as $variable) {
            $value = (string) ($variable->server_value ?? $variable->default_value);
            $secret = preg_match('~pass|pwd|secret|token|key|auth|login|gslt|webhook~i', $variable->env_variable.' '.$variable->name) === 1;
            $lines[] = $this->plain($variable->env_variable).' ('.$this->plain($variable->name).') = '.($secret && $value !== '' ? '[token 0]' : $this->plain($this->cleaner->clean(Utf8::fix($value)))).($variable->user_editable ? '' : ' (fixed by the administrators)');
        }

        return $this->cleaner->clean(implode("\n", $lines));
    }

    /** @return array{text: string, path: string} */
    public function folder(string $given): array
    {
        $this->need('files');
        $path = $this->path($given);
        if ($path !== '') {
            $entry = $this->entry($path);
            if ($entry['file'] || $entry['link']) {
                throw new NoLook('This is not a folder.', 'gone');
            }
        }
        $lines = [];
        foreach ($this->in($path) as $name => $entry) {
            $full = $path === '' ? $name : "$path/$name";
            if ($this->hidden->has($full, ! $entry['file'])) {
                continue;
            }
            $lines[] = $this->plain((string) $name).($entry['file'] ? " ({$entry['size']} bytes".($this->fits($full) ? ')' : ', cannot be read)') : '/');
            if (count($lines) >= 200) {
                $lines[] = '(more are not shown)';
                break;
            }
        }

        return ['text' => $lines === [] ? '(empty folder)' : $this->cleaner->clean(implode("\n", $lines)), 'path' => $path];
    }

    /** @return array{text: string, path: string} a piece of a file with the numbers of its lines */
    public function file(string $given, int $from = 0, string $search = ''): array
    {
        $this->need('files');
        $path = $this->path($given);
        $size = $this->readable($path);
        $whole = $size <= self::WHOLE;
        $text = $this->cleaner->clean(Utf8::fix($whole ? $this->whole($path) : $this->tail($path)));
        $lines = explode("\n", $text);
        $number = fn (int $n): string => ($whole ? ($n + 1).'| ' : '').rtrim($lines[$n], "\r");
        $count = count($lines);
        $about = $whole ? "$count lines" : 'a very large file, only its end is here, without line numbers';
        if ($search !== '') {
            $show = [];
            foreach ($lines as $n => $line) {
                if (mb_stripos($line, $search) !== false) {
                    foreach (range(max(0, $n - 2), min($count - 1, $n + 2)) as $near) {
                        $show[$near] = true;
                    }
                }
            }
            ksort($show);
            $body = implode("\n", array_map($number, array_keys($show)));

            return ['text' => $body === '' ? "($about, no line holds that text)" : "($about, lines around the hits)\n".$this->start($body), 'path' => $path];
        }
        $log = str_ends_with(strtolower($path), '.log');
        // A log is read from its end, a settings file from its beginning.
        $order = $log && $from < 1 ? range($count - 1, 0) : ($from <= $count ? range(max(0, $from - 1), $count - 1) : []);
        $take = [];
        $bytes = 0;
        foreach ($order as $n) {
            $line = mb_strcut($number($n), 0, 2000);
            if (($bytes += strlen($line) + 1) > self::PIECE) {
                break;
            }
            $take[$n] = $line;
        }
        ksort($take);
        if ($take === []) {
            return ['text' => "($about, nothing there)", 'path' => $path];
        }
        $about .= count($take) < $count && $whole ? ', shown: '.(array_key_first($take) + 1).' to '.(array_key_last($take) + 1) : '';

        return ['text' => "($about)\n".implode("\n", $take), 'path' => $path];
    }

    /** The real bytes of a file that can be changed. They stay in the panel. */
    public function whole(string $path): string
    {
        $this->need('files');
        if (! isset($this->read[$path])) {
            if ($this->readable($path) > self::WHOLE) {
                throw new NoLook('This file is too large to be changed here.', 'large');
            }
            try {
                $this->read[$path] = app(ReadsFileContents::class)->read($this->server, '/'.$path, self::WHOLE);
            } catch (Throwable) {
                throw new NoLook('This file cannot be read right now.', 'failed');
            }
            Activity::event('server:file.read')->subject($this->server)->property('file', '/'.$path)->log();
        }
        if (str_contains($this->read[$path], "\0")) {
            throw new NoLook('This is not a text file.', 'binary');
        }

        return $this->read[$path];
    }

    public function path(string $given): string
    {
        if (preg_match('~[\p{C}\\\\]~u', $given) !== 0 || strlen($given) > 1000 || in_array('..', explode('/', $given), true)) {
            throw new NoLook('This path cannot be used. Paths start at the folder of the server, for example logs/latest.log.', 'closed');
        }

        return Path::clean($given);
    }

    /** The size, or a no with its reason. */
    public function readable(string $path): int
    {
        if ($path === '' || ! $this->fits($path) || $this->hidden->has($path)) {
            throw new NoLook('This file is closed for the helper. The person can open it in the file manager.', 'closed');
        }
        $entry = $this->entry($path);
        if (! $entry['file'] || $entry['link']) {
            throw new NoLook('This is not a file.', 'gone');
        }
        if ($entry['size'] > self::LARGEST) {
            throw new NoLook('This file is too large.', 'large');
        }

        return $entry['size'];
    }

    /** Whether the kind of file is one the owner allows. */
    private function fits(string $path): bool
    {
        $name = Path::name($path);
        // The bin of the extension Trash and the like: folders with a dot in front are not looked into.
        if (array_any(explode('/', dirname($path)), fn (string $part): bool => $part !== '.' && str_starts_with($part, '.')) || Path::any($name, self::NEVER)) {
            return false;
        }

        return $this->undo || array_any((array) Rules::get('patterns'), fn (mixed $one): bool => is_string($one) && Path::fits(str_contains($one, '/') ? $path : $name, ltrim($one, '/')));
    }

    /** Goes down from the root, so the node is never asked for a folder that is not there. @return array{file: bool, link: bool, size: int} */
    private function entry(string $path): array
    {
        $folder = '';
        $parts = explode('/', $path);
        foreach ($parts as $n => $part) {
            $entry = $this->in($folder)[$part] ?? throw new NoLook('There is no such file. Look into the folder first.', 'gone');
            if ($n < count($parts) - 1 && ($entry['file'] || $entry['link'])) {
                throw new NoLook('There is no such file. Look into the folder first.', 'gone');
            }
            $folder = $folder === '' ? $part : "$folder/$part";
        }

        return $entry;
    }

    /** @return array<string, array{file: bool, link: bool, size: int}> */
    private function in(string $folder): array
    {
        if (! isset($this->folders[$folder])) {
            if (count($this->folders) >= 40) {
                throw new NoLook('Enough folders for one question.', 'closed');
            }
            try {
                $found = app(ListsDirectories::class)->list($this->server, '/'.$folder);
            } catch (Throwable) {
                throw new NoLook('The files cannot be reached right now.', 'failed');
            }
            $all = [];
            foreach ($found as $one) {
                $all[(string) ($one['name'] ?? '')] = ['file' => (bool) ($one['file'] ?? true), 'link' => (bool) ($one['symlink'] ?? false), 'size' => (int) ($one['size'] ?? 0)];
            }
            $this->folders[$folder] = $all;
        }

        return $this->folders[$folder];
    }

    /** The end of a large file. Wings sends all of it, only the end is kept. */
    private function tail(string $path): string
    {
        $end = '';
        $sink = FnStream::decorate(Utils::streamFor(fopen('php://memory', 'r+')), ['write' => function (string $bytes) use (&$end): int {
            $end .= $bytes;
            if (strlen($end) > 2 * self::WHOLE) {
                $end = substr($end, -self::WHOLE);
            }

            return strlen($bytes);
        }]);
        try {
            DaemonConnection::forNode($this->server->node)->request('GET', "/api/servers/{$this->server->uuid}/files/contents", ['query' => ['file' => '/'.$path], 'timeout' => 30, 'sink' => $sink]);
        } catch (Throwable) {
            throw new NoLook('This file cannot be read right now.', 'failed');
        }
        Activity::event('server:file.read')->subject($this->server)->property('file', '/'.$path)->log();
        $end = substr($end, -self::WHOLE);
        if (str_contains($end, "\0")) {
            throw new NoLook('This is not a text file.', 'binary');
        }

        return substr($end, (int) strpos($end, "\n") + 1);
    }

    private function need(string $what): void
    {
        $this->renew();
        if (! $this->may($what)) {
            throw new NoLook('The person or the owner of the panel does not let the helper see this.', 'closed');
        }
        $this->used[$what] = true;
    }

    /** Both cut only cleaned text, and only between lines: half a line can be half a secret that nothing recognises any more. */
    private function start(string $text): string
    {
        if (strlen($text) <= self::PIECE) {
            return $text;
        }
        $piece = mb_strcut($text, 0, self::PIECE);

        return substr($piece, 0, strrpos($piece, "\n") ?: strlen($piece))."\n(cut here)";
    }

    private function end(string $text): string
    {
        if (strlen($text) <= self::PIECE) {
            return $text;
        }
        $piece = substr($text, -self::PIECE);
        $line = strpos($piece, "\n");

        return "(cut here)\n".mb_scrub($line === false ? $piece : substr($piece, $line + 1));
    }

    /** One line, without signs that cannot be seen. */
    private function plain(string $text): string
    {
        return mb_strimwidth(preg_replace('~[\p{C}\s]+~u', ' ', Utf8::fix($text)) ?? '', 0, 300, '...');
    }
}
