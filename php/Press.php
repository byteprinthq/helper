<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Pterodactyl\Contracts\Files\WritesFileContents;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** The only place that changes a server, and only called for a press of the person the proposal was made for. */
final readonly class Press
{
    public function __construct(private Server $server, private User $user) {}

    public function run(int $id): Proposal
    {
        return $this->alone($id, function (Proposal $proposal): void {
            if ($proposal->state === 'running' && $proposal->kind === 'file') {
                $this->settle($proposal);

                return;
            }
            if ($proposal->state !== 'open') {
                throw new Trouble($proposal->state === 'running' ? 'press_unclear' : 'press_twice', 409);
            }
            if ($proposal->old()) {
                throw new Trouble('press_old', 409);
            }
            $data = $proposal->data;
            // From here on it counts as pressed, also when the connection breaks in the middle.
            match ($proposal->kind) {
                'file' => $this->change($proposal, $data),
                'command' => $this->mark($proposal, fn () => app(SendsServerCommands::class)->send($this->server, $data['command'])),
                'power' => $this->mark($proposal, fn () => app(SendsServerPower::class)->send($this->server, $data['signal'])),
            };
            $this->note('run', $proposal, $data);
        });
    }

    public function undo(int $id): Proposal
    {
        return $this->alone($id, function (Proposal $proposal): void {
            if ($proposal->kind !== 'file' || $proposal->state !== 'done' || $proposal->copy === null) {
                throw new Trouble('undo_none', 409);
            }
            $data = $proposal->data;
            $copy = base64_decode($proposal->copy, true);
            if (hash('sha256', $this->bytes($data['path'], true)) !== $data['will']) {
                throw new Trouble('undo_changed', 409);
            }
            if ($copy === false || hash('sha256', $copy) !== $data['was']) {
                throw new Trouble('undo_none', 409);
            }
            $this->write($data['path'], $copy);
            $proposal->forceFill(['state' => 'undone', 'copy' => null])->save();
            $this->note('undo', $proposal, $data);
        });
    }

    /** @param callable(Proposal): void $do */
    private function alone(int $id, callable $do): Proposal
    {
        $find = fn (): Proposal => Proposal::query()->where('server_id', $this->server->id)->where('user_id', $this->user->id)->find($id) ?? throw new Trouble('gone', 404);
        Rules::need($this->user, $this->server, ...$find()->needs());
        $lock = Others::lock($this->server);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new Trouble('press_busy', 409);
        }
        try {
            if (Others::atWork($this->server)) {
                throw new Trouble('press_busy', 409);
            }
            $proposal = $find();
            $do($proposal);

            return $proposal;
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $data */
    private function change(Proposal $proposal, array $data): void
    {
        $now = $this->bytes($data['path']);
        if (hash('sha256', $now) !== $data['was']) {
            throw new Trouble('press_changed', 409);
        }
        try {
            $new = Change::apply($now, $data['hunks']);
        } catch (NoLook) {
            throw new Trouble('press_changed', 409);
        }
        if (hash('sha256', $new) !== $data['will']) {
            throw new Trouble('press_changed', 409);
        }
        // The copy first: without it nothing is written.
        $proposal->forceFill(['copy' => base64_encode($now)])->save();
        $this->mark($proposal, fn () => $this->write($data['path'], $new));
    }

    private function mark(Proposal $proposal, callable $do): void
    {
        $proposal->forceFill(['state' => 'running', 'ran_at' => now()])->save();
        try {
            $do();
        } catch (HttpException $no) {
            // The panel's own answer for a command to a server that is off: surely nothing happened.
            $proposal->forceFill(['state' => 'open', 'ran_at' => null])->save();
            throw $no->getStatusCode() === 502 && $proposal->kind === 'command' ? new Trouble('press_off', 409) : $no;
        } catch (DaemonConnectionException $no) {
            if ($no->getStatusCode() >= 400 && $no->getStatusCode() < 500) {
                $proposal->forceFill(['state' => 'open', 'ran_at' => null, 'copy' => null])->save();
                throw new Trouble('press_refused', 409);
            }
            throw new Trouble('press_unclear', 502);
        } catch (Throwable $no) {
            report($no);
            throw new Trouble('press_unclear', 502);
        }
        $proposal->forceFill(['state' => 'done'])->save();
    }

    /** The connection broke while a file was written. The file itself tells whether it arrived. Nothing is written here. */
    private function settle(Proposal $proposal): void
    {
        $now = hash('sha256', $this->bytes($proposal->data['path']));
        $proposal->forceFill(match ($now) {
            $proposal->data['will'] => ['state' => 'done'],
            $proposal->data['was'] => ['state' => 'open', 'copy' => null, 'ran_at' => null],
            default => throw new Trouble('press_unclear', 409),
        })->save();
    }

    private function bytes(string $path, bool $undo = false): string
    {
        // The same door as for looking, with all its checks, but without the switches of the question.
        $look = new Look($this->server, $this->user, ['files'], new Cleaner, $undo);
        try {
            return $look->whole($path);
        } catch (NoLook $no) {
            throw new Trouble(['failed' => 'press_unreachable', 'closed' => 'press_closed'][$no->why] ?? 'press_changed', 409);
        }
    }

    private function write(string $path, string $bytes): void
    {
        app(WritesFileContents::class)->write($this->server, '/'.$path, $bytes);
    }

    /** @param array<string, mixed> $data */
    private function note(string $what, Proposal $proposal, array $data): void
    {
        $about = $data['path'] ?? $data['command'] ?? $data['signal'];
        Activity::event("server:helper.$what")->subject($this->server)->property(['what' => $about, 'proposal' => $proposal->id])->log();
    }
}
