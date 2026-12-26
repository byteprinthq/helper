<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Something the helper would do. It lies here until its person presses. `kind`: file, command, power. `state`: open, running, done, undone.
 * What is shown is read from the same row that is carried out.
 */
final class Proposal extends Model
{
    /** After this time a proposal is only history. */
    public const int HOURS = 24;

    /** The right a press needs, on top of the right to use the helper. */
    private const array RIGHTS = ['file' => ['file.read', 'file.read-content', 'file.update'], 'command' => ['control.console'], 'start' => ['control.start'], 'restart' => ['control.restart']];

    protected $table = 'helpx_proposals';

    protected $guarded = [];

    protected $casts = ['data' => 'encrypted:array', 'copy' => 'encrypted', 'ran_at' => 'datetime'];

    /** @return list<string> */
    public static function rights(string $what): array
    {
        return self::RIGHTS[$what];
    }

    /** @return list<string> */
    public function needs(): array
    {
        return self::RIGHTS[$this->kind === 'power' ? $this->data['signal'] : $this->kind];
    }

    /** @return array<string, mixed> */
    public function shown(User $user, Server $server): array
    {
        $data = $this->data;
        $can = array_all($this->needs(), fn (string $right): bool => $user->can($right, $server));

        $drawn = fn (array $lines): array => array_map(Signs::pieces(...), $lines);
        $hunks = $this->kind === 'file' && $can ? array_map(fn (array $hunk): array => ['line' => $hunk['line'], 'before' => $drawn($hunk['before']), 'after' => $drawn($hunk['after']),
            // Proposals from before 1.1 have none.
            'above' => $drawn($hunk['above'] ?? []), 'below' => $drawn($hunk['below'] ?? [])], $data['hunks']) : [];
        // Tabs at the start of a line are drawn too, but they are nothing to be told about.
        $signs = ! array_all($hunks === [] ? [] : array_merge(...array_map(fn (array $hunk): array => [...$hunk['before'], ...$hunk['after']], $data['hunks'])), fn (string $line): bool => Signs::fine(ltrim($line, "\t ")));

        return ['id' => $this->id, 'message' => $this->message_id, 'kind' => $this->kind, 'why' => $data['why'] ?? '',
            'path' => $data['path'] ?? null, 'hunks' => $hunks, 'command' => isset($data['command']) ? Signs::pieces($data['command']) : null, 'signal' => $data['signal'] ?? null,
            'warn' => [...$data['warn'] ?? [], ...($signs ? ['signs'] : [])], 'state' => $this->state === 'open' && $this->old() ? 'old' : $this->state, 'can' => $can,
            'undo' => $this->kind === 'file' && $this->state === 'done' && $can, 'ran_at' => $this->ran_at?->toIso8601ZuluString()];
    }

    public function old(): bool
    {
        return $this->created_at < now()->subHours(self::HOURS);
    }
}
