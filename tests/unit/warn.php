<?php

// Part of tests/unit.php: what a person is told before the press.
foreach ([
    'rights' => ['op Steve', '/op Steve', '/ op Steve', 'op  Steve', 'OP Steve', 'minecraft:op Steve', 'sudo Steve op Alex', 'sudo Steve c:/op Alex', '/essentials:sudo * op Alex', 'execute as Steve run op Alex', 'execute as @a at @s run minecraft:op Alex', 'execute run execute run op Alex', 'rcon op Alex', 'rcon-cli op Alex', 'rcon-cli "op Alex"', 'mrcon -H x op Alex', 'rcon say hi', 'sudo Steve say hi', 'lp user Steve parent set admin', 'luckperms user Steve permission set *', 'gamemode creative Steve', 'gamemode 1', 'defaultgamemode creative', 'gmc Steve', 'deop Steve', 'manuadd Steve admin', 'ownerid 1', 'oxide.grant user a b', 'c.grant user a b', 'say hi; op Steve', 'command op Steve', 'whitelist add Steve', 'attribute x run op Alex', 'pex user Steve add *', 'function a:b', 'reload confirm'],
    'join' => ['ban Steve', '/minecraft:ban Steve', 'ban-ip Steve', 'banip Steve', 'tempban Steve 1d', 'pardon Steve', 'unban Steve', 'whitelist on', 'whitelist off', 'whitelist remove Steve', 'whitelist reload', 'execute as @a run ban Steve', 'sudo Steve ban Alex', 'kick Steve', 'global.banid 1', 'ipban 1', 'jail Steve'],
    'world' => ['kill @e', 'minecraft:kill @e[type=cow]', 'kill @a', 'kill', 'execute as @a run kill @s', 'fill 0 0 0 9 9 9 air', 'setblock 0 0 0 air', 'clone 0 0 0 1 1 1 2 2 2', 'save-off', 'clear @a', 'gamerule keepInventory false', '//set air', '//regen', 'killall', 'butcher', 'remove all', 'worldborder set 1', 'mv delete world', 'rg remove spawn', 'co purge t:1d', 'co rollback u:a t:1d', 'data merge entity @e {}', 'summon wither', 'effect clear @a', 'item replace entity @a weapon with air', 'place structure x', 'difficulty peaceful', 'fillbiome 0 0 0 1 1 1 x'],
    'players' => ['stop', '/stop', 'minecraft:stop', 'restart', 'end', 'kick @a', 'execute run stop', 'rcon stop', 'sudo Steve stop', 'say x && stop', 'kickall', 'shutdown', 'quit', 'exit', 'server.stop'],
] as $kind => $commands) {
    foreach ($commands as $command) {
        $is("$kind: $command", true, in_array($kind, $warn($command), true));
    }
}
foreach (['say hello', 'list', 'say do not stop', 'tell Steve op is not for you', 'version', 'plugins', 'tps', 'say the ban list', 'seed', 'help kill', 'msg Steve kill', 'me fill'] as $command) {
    $is("no warning: $command", [], $warn($command));
}
