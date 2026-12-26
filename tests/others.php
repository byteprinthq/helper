<?php

// Whether somebody else is at work on a server: every table of another extension that Others asks, held against the migrations that extension
// publishes, and what happens when a table is missing, different or does not answer.
// php others.php <folder with one folder per published extension, each with its database/migrations>
declare(strict_types=1);

require __DIR__.'/stand.php';

use Helper\Others;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Exceptions\Http\Server\ServerStateConflictException;
use Pterodactyl\Models\Backup;

$written = '';
foreach (glob(($argv[1] ?? __DIR__.'/published').'/*/database/migrations/*.php') ?: [] as $file) {
    $written .= file_get_contents($file);
}
foreach (Others::TABLES as $table => $how) {
    // The columns of this table: what stands between its create and the end of that block.
    $block = preg_match("/create\('$table'.*?\n\s*\}\);/s", $written, $found) === 1 ? $found[0] : '';
    $is("$table: is published", true, $block !== '');
    $time = $how['time'] ?? 'updated_at';
    foreach (array_filter([$how['server'] ?? 'server_id', array_key_exists('state', $how) ? $how['state'] : 'status', $time]) as $column) {
        $is("$table: has $column", true, str_contains($block, "'$column'") || $column === 'updated_at' && str_contains($block, 'timestamps()'));
    }
    $is("$table: its time is a number where it is compared as one", $how['unix'] ?? false, preg_match("/Integer\('$time'\)/", $block) === 1);
}

// Tables made here cannot be rolled back, so only those that are not there are made, and they go again.
$mine = array_values(array_filter(array_keys(Others::TABLES), fn (string $table): bool => ! Schema::hasTable($table)));
$made[] = new class($mine)
{
    public function __construct(private array $mine) {}

    public function down(): void
    {
        array_map(Schema::dropIfExists(...), $this->mine);
    }
};
$said = [];
Event::listen(MessageLogged::class, function (MessageLogged $one) use (&$said): void {
    $said[] = $one->message;
});
$times = function (string $part) use (&$said): int {
    return count(array_filter($said, fn (string $one): bool => str_contains($one, $part)));
};
$is('nobody at work, no table there', false, Others::atWork($server));
$odd = $mine[0];
Cache::forget("helper:unknown:$odd");
Schema::create($odd, fn (Blueprint $table) => $table->increments('id'));
$is('a table that is not as expected does not break us', [false, false], [Others::atWork($server), Others::atWork($server)]);
$is('and is written down once', 1, $times("$odd is not as expected"));
Schema::drop($odd);
foreach ($mine as $table) {
    $how = Others::TABLES[$table];
    [$by, $state, $time] = [$how['server'] ?? 'server_id', array_key_exists('state', $how) ? $how['state'] : 'status', $how['time'] ?? 'updated_at'];
    Schema::create($table, function (Blueprint $new) use ($by, $state, $time, $how): void {
        $by === 'uuid' ? $new->string('uuid', 36) : $new->unsignedInteger($by);
        $state !== null && $new->string($state, 12);
        ($how['unix'] ?? false) ? $new->unsignedBigInteger($time) : $new->timestamp($time);
    });
    $at = fn (int $ago): mixed => ($how['unix'] ?? false) ? time() - $ago : now()->subSeconds($ago);
    $row = fn (mixed $of, string $is, int $ago): array => [$by => $of, $time => $at($ago)] + ($state === null ? [] : [$state => $is]);
    $us = $by === 'uuid' ? $server->uuid : $server->id;
    DB::table($table)->insert([$row($by === 'uuid' ? 'another' : 999999, 'running', 5), $row($us, 'running', 4 * 3600)]);
    $state !== null && DB::table($table)->insert([$row($us, 'done', 5), $row($us, 'failed', 5)]);
    $is("$table: others, old ones and finished ones do not count", false, Others::atWork($server));
    foreach ($state === null ? ['-'] : $how['states'] ?? ['running'] as $word) {
        DB::table($table)->insert($row($us, $word, 5));
        $is("$table: $word counts", true, Others::atWork($server));
        DB::table($table)->where($time, '>', $at(60))->when($state !== null, fn ($query) => $query->where($state, $word))->where($by, $us)->delete();
    }
    $is("$table: over", false, Others::atWork($server));
}
$backup = fn (array $with): Backup => Backup::query()->forceCreate($with + ['server_id' => $server->id, 'uuid' => (string) Illuminate\Support\Str::uuid(), 'name' => 'others-test', 'ignored_files' => '[]', 'disk' => 'wings']);
$one = $backup([]);
$is('a backup that is being made', true, Others::atWork($server));
$one->forceFill(['completed_at' => now()])->save();
$is('and that is done', false, Others::atWork($server));
$one->forceDelete();
$before = $server->status;
foreach (['installing', 'suspended', 'restoring_backup'] as $status) {
    DB::table('servers')->where('id', $server->id)->update(['status' => $status]);
    $thrown = '';
    try {
        Others::atWork($server);
    } catch (Throwable $no) {
        $thrown = $no::class;
    }
    $is("$status since then", ServerStateConflictException::class, $thrown);
}
DB::table('servers')->where('id', $server->id)->update(['status' => $before]);
$last = $mine[count($mine) - 1];
DB::listen(function (QueryExecuted $query) use ($last): void {
    str_contains($query->sql, 'exists(select') && str_contains($query->sql, "`$last`") && throw new RuntimeException('others test: lock wait');
});
$is('no answer counts as at work', true, Others::atWork($server));
$is('and is reported', true, $times('others test: lock wait') > 0);
$end();
