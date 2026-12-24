<?php

// Part of tests/panel.php: takes something away. Started by the pretended service, between a question and its answer.
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[, $what, $server, $user] = $argv;
$row = Subuser::query()->where('server_id', (int) $server)->where('user_id', (int) $user)->firstOrFail();
$without = fn (string ...$rights) => $row->forceFill(['permissions' => array_values(array_diff($row->permissions, $rights))])->save();
$set = fn (array $some) => Extensions::settings('helper')->setMany($some);
match ($what) {
    'helper' => $without('ext.helper.ask'),
    'person' => $row->delete(),
    'files' => $without('file.read-content'),
    'update' => $without('file.update'),
    'suspended' => Server::query()->whereKey((int) $server)->update(['status' => 'suspended']),
    'off' => $set(['on' => false]),
    'owners' => $set(['who' => 'owners']),
    'servers' => $set(['servers' => ['00000000-0000-4000-8000-000000000000']]),
    'look-files' => $set(['files' => false]),
};
