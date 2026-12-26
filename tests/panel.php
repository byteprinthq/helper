<?php

// Every route through the real panel and a real node, on two servers of its own that are deleted again. No real service is asked:
// tests/service.php plays all three formats on this machine, and here it does whatever a text on the server tells it to do.
// docker cp . <panel>:/tmp/helper/t && docker exec -u <web user> <panel> php /tmp/helper/t/panel.php
declare(strict_types=1);

use Helper\Message;
use Helper\Proposal;
use Helper\Rules;
use Helper\Talk;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, ThrottleRequests::class, ThrottleRequestsWithRedis::class] as $class) {
    $app->bind($class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
}

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', substr((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 700), "\n";
    }
};
$body = '';
$send = function (string $method, string $url, ?User $user = null, array $given = []) use ($app, $kernel, &$body): int {
    $app->forgetScopedInstances();
    $request = Request::create($url, $method, $method === 'GET' ? $given : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($given));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    if ($last instanceof StreamedResponse) {
        $body = '';
        ob_start(function (string $piece) use (&$body): string {
            $body .= $piece;

            return '';
        });
        $last->sendContent();
        ob_end_clean();
    } else {
        $body = (string) $last->getContent();
    }
    if ($last->getStatusCode() >= 500) {
        echo "{$last->getStatusCode()} $url: ", substr($body, 0, 900), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$body): mixed {
    return data_get(json_decode($body, true), $key);
};
$why = fn (): string => (string) $json('errors.0.detail');

// The pretended service
$folder = '/tmp/helper/run-'.getmypid();
mkdir($folder, 0700, true);
$port = 9292;
$service = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__.'/service.php'], [['file', '/dev/null', 'r'], ['file', "$folder/log", 'w'], ['file', "$folder/log", 'a']], $pipes, null, ['FOLDER' => $folder, 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
$plan = function (array ...$steps) use ($folder): void {
    file_put_contents("$folder/plan.json", json_encode($steps));
    file_put_contents("$folder/asked.jsonl", '');
};
$heard = fn (): array => array_values(array_map(fn (string $line): array => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents("$folder/asked.jsonl")))));
/** What a person reads of a drawn line: its text, and the marks in angle brackets. */
$reads = fn (?array $drawn): ?string => $drawn === null ? null : implode('', array_map(fn (array $one): string => isset($one[1]) ? "<$one[0]>" : $one[0], $drawn));
$plain = fn (array $hunks): array => array_map(fn (array $one): array => ['line' => $one['line'], 'before' => array_map($reads, $one['before']), 'after' => array_map($reads, $one['after'])], $hunks);
$call = fn (string $name, array $input = []): array => ['name' => $name, 'input' => $input];

$admin = User::query()->where('username', 'admin')->firstOrFail();
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "helpt-$name", 'email' => "helpt-$name@example.test", 'name_first' => 'Helper', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
$clear = fn () => User::query()->where('username', 'like', 'helpt-%')->where('email', 'like', 'helpt-%@example.test')->delete();
$clear();
[$owner, $all, $reader, $asker, $stranger] = array_map($person, ['owner', 'all', 'reader', 'asker', 'stranger']);
$new = fn (string $name): Server => app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => $owner->id, 'egg_id' => Egg::query()->where('name', 'Test game')->value('id'), 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 128, 'swap' => 0, 'disk' => 500, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
$servers = [];
$settings = Extensions::settings('helper');
$before = collect(Rules::DEFAULTS)->map(fn ($default, $key) => $settings->get($key));
$keyBefore = $settings->get('key');
$usedBefore = DB::table('helpx_use')->get();
const KEY = 'test-key-that-nobody-may-see';

try {
    $servers[] = $server = $new('Helper test');
    $servers[] = $other = $new('Helper other');
    for ($wait = 0; $wait < 90 && Server::query()->whereKey([$server->id, $other->id])->whereNotNull('status')->exists(); $wait++) {
        sleep(1);
    }
    [$server, $other] = [$server->fresh(), $other->fresh()];
    $is('installed', [null, null], [$server->status, $other->status]);
    foreach ([[$all, ['file.read', 'file.read-content', 'file.update', 'control.console', 'control.start', 'control.restart', 'websocket.connect', 'startup.read', Rules::RIGHT]], [$reader, ['file.read', 'file.read-content', Rules::RIGHT]], [$asker, ['websocket.connect', Rules::RIGHT]]] as [$user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => $rights]);
    }
    require __DIR__.'/panel/use.php';
    $logs = $app->getBindings()[Pterodactyl\Contracts\Servers\ReadsServerLogs::class]['concrete'];
    // All of them, or those that are named: panel.php more gone
    foreach (array_slice($argv, 1) ?: ['steer', 'limits', 'more', 'gone', 'told'] as $part) {
        require __DIR__."/panel/$part.php";
    }
} finally {
    proc_terminate($service);
    foreach (glob('/proc/[0-9]*/cmdline') as $file) {   // the workers of the pretended service
        str_contains((string) @file_get_contents($file), "127.0.0.1:$port") && posix_kill((int) basename(dirname($file)), 15);
    }
    foreach ($before as $key => $value) {
        $value === null ? $settings->forget($key) : $settings->setMany([$key => $value]);
    }
    $keyBefore === null ? $settings->forget('key') : $settings->setSecret('key', $keyBefore);
    DB::table('helpx_use')->delete();
    DB::table('helpx_use')->insert($usedBefore->map(fn ($row) => (array) $row)->all());
    foreach ($servers as $one) {
        app(DeletesServers::class)->withForce()->delete($one);
    }
    $clear();
    array_map(unlink(...), glob("$folder/*"));
    rmdir($folder);
}
$ids = array_column($servers, 'id');
$is('nothing is left of its talks', 0, Talk::query()->whereIn('server_id', $ids)->count() + Proposal::query()->whereIn('server_id', $ids)->count());
echo $wrong ? "$wrong of $asked wrong\n" : "panel: $asked checks, all good\n";
exit($wrong ? 1 : 0);
