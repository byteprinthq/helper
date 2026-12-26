<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Throwable;

/** Whether somebody else is at work on a server right now: two that change its files at the same time can leave a mix of both. Asked before every press. */
final class Others
{
    /**
     * Jobs of our other extensions that change files of a server, or stop and start it, by their table. A table is read with the columns `server_id`,
     * `status` and `updated_at` unless it is said here otherwise. `state` null: every row is one at work. `unix`: the time is a number.
     * tests/others.php holds this against what those extensions publish.
     */
    public const array TABLES = [
        'eggsx_changes' => [], 'versions_changes' => [], 'worldx_jobs' => [], 'savex_jobs' => [], 'rusttools_wipes' => [], 'impo_imports' => [], 'tplx_jobs' => [],
        'arktl_jobs' => [], 'palworld_jobs' => [],
        'market_changes' => ['states' => ['reading', 'running', 'undoing']],
        'bakplus_runs' => ['server' => 'uuid'],
        'factorio_changes' => ['state' => 'state', 'time' => 'beat', 'unix' => true],
        'terraria_changes' => ['state' => 'state', 'time' => 'beat', 'unix' => true],
        'appsx_jobs' => ['state' => 'state', 'time' => 'touched', 'unix' => true],
        'zomboidtools_moves' => ['state' => null, 'time' => 'beat', 'unix' => true],
    ];

    /** A row that says nothing any more for so long was left behind. */
    private const int HOURS = 3;

    /** One press at a time on a server. Logs and Helper use the same lock, because both may change the same file. */
    public static function lock(Server $server): Lock
    {
        return Cache::lock("byteprint:press:$server->id", 60);
    }

    /** A question that could not be answered counts as a yes: whoever is about to write waits. */
    public static function atWork(Server $server): bool
    {
        // The panel turns people away while it installs, moves or closes a server. This is for the moment in between, with the panel's own words.
        Server::query()->findOrFail($server->id)->validateCurrentState();
        foreach (self::TABLES as $table => $how) {
            try {
                if (self::busy($server, $table, $how)) {
                    return true;
                }
            } catch (Throwable $problem) {
                report($problem);

                return true;
            }
        }

        return Backup::query()->where('server_id', $server->id)->whereNull('completed_at')->where('created_at', '>', now()->subHours(self::HOURS))->exists();
    }

    /** @param array{server?: string, state?: string|null, states?: list<string>, time?: string, unix?: bool} $how */
    private static function busy(Server $server, string $table, array $how): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }
        $column = $how['server'] ?? 'server_id';
        $state = array_key_exists('state', $how) ? $how['state'] : 'status';
        $time = $how['time'] ?? 'updated_at';
        // Another version of that extension, with a table we do not know: it cannot be asked, which is said once a day.
        if (! Schema::hasColumns($table, array_filter([$column, $state, $time]))) {
            if (Cache::add("helper:unknown:$table", true, 86400)) {
                Log::warning("helper: the table $table is not as expected, so work of that extension is not seen");
            }

            return false;
        }
        $since = now()->subHours(self::HOURS);

        return DB::table($table)->where($column, $column === 'uuid' ? $server->uuid : $server->id)->when($state !== null, fn ($query) => $query->whereIn((string) $state, $how['states'] ?? ['running']))
            ->where($time, '>', ($how['unix'] ?? false) ? $since->getTimestamp() : $since)->exists();
    }
}
