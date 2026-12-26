<?php

/* Parts that need no server: php tests/unit.php inside a panel with the extension installed (php /app/extensions/helper/tests/unit.php, or copy it anywhere). */
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Helper\Change;
use Helper\Cleaner;
use Helper\NoLook;
use Helper\Reach;
use Helper\Tools;
use Helper\Trouble;
use Helper\Warn;

$bad = $good = 0;
$is = function (string $what, mixed $wanted, mixed $got) use (&$bad, &$good): void {
    $wanted === $got ? $good++ : ($bad++ || true) && print("NOT $what\n  wanted ".json_encode($wanted, JSON_UNESCAPED_UNICODE)."\n  got    ".json_encode($got, JSON_UNESCAPED_UNICODE)."\n");
};
$no = function (callable $do): string {
    try {
        $do();

        return 'fine';
    } catch (NoLook $no) {
        return 'no';
    } catch (Trouble $no) {
        return $no->reason;
    }
};

// Private things
$secrets = "motd=Hello\nrcon.password=\nserver-port=25565\nrcon.password=hunter2;x,y z\ntoken: \"a b c\"\ndatabase:\n  password: 'p w'\n  host: 10.1.2.3\napi_key = zzz111\nmail: me@example.org\nplayer Steve[/203.0.113.9:5555] logged in\nurl=mysql://root:geheim@db/x\n{\"discord\":{\"botToken\":\"abc def\",\"port\":1}}\nenforce-password=true\n-----BEGIN PRIVATE KEY-----\nAAA\nBBB\n-----END PRIVATE KEY-----\nlast=KnownSecret1";
$clean = (new Cleaner(['KnownSecret1']))->clean($secrets);
foreach (['hunter2', 'x,y z', 'a b c', 'p w', '10.1.2.3', 'zzz111', 'me@example.org', '203.0.113.9', 'geheim', 'abc def', 'AAA', 'BBB', 'KnownSecret1'] as $word) {
    $is("covered: $word", false, str_contains($clean, $word));
}
$is('an empty password leaves the next line alone', true, str_contains($clean, "rcon.password=\nserver-port=25565\n"));
$is('a switch is no secret', true, str_contains($clean, 'enforce-password=true'));
$is('lines stay lines', substr_count($secrets, "\n"), substr_count($clean, "\n"));

// Changes
$file = "motd=Hi\r\nserver-ip=203.0.113.9\r\nrcon.password=hunter22\r\nmax-players=20\r\nmax-players=20\r\nend=1";
$make = fn (array $edits, string $bytes = '', string $path = 'server.properties'): array => Change::make($path, $bytes ?: $file, $edits, new Cleaner);
$do = fn (array $edits, string $bytes = '', string $path = 'server.properties'): string => Change::apply($bytes ?: $file, $make($edits, $bytes, $path)['hunks']);
$edit = fn (int $line, string $old, string $new): array => ['line' => $line, 'old' => $old, 'new' => $new];
$is('one line', str_replace('Hi', 'Hello', $file), $do([$edit(1, 'motd=Hi', 'motd=Hello')]));
$is('a covered address goes', str_replace('=203.0.113.9', '=', $file), $do([$edit(2, 'server-ip=[address 1]', 'server-ip=')]));
$is('the page sees the real old line', ['server-ip=203.0.113.9'], $make([$edit(2, 'server-ip=[address 1]', 'server-ip=')])['hunks'][0]['before']);
$is('a covered address stays', str_replace('server-ip', 'ip', $file), $do([$edit(2, 'server-ip=[address 1]', 'ip=[address 1]')]));
$is('a password line is closed', 'no', $no(fn () => $do([$edit(3, 'rcon.password=[token 1]', 'rcon.password=1')])));
$is('a password cannot be carried elsewhere', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', 'motd=[token 1]')])));
$is('an address cannot be carried elsewhere', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', 'motd=[address 1]')])));
$is('a wrong number with a text that is there once', str_replace('Hi', 'X', $file), $do([$edit(9, 'motd=Hi', 'motd=X')]));
$is('a wrong number with a text that is there twice', 'no', $no(fn () => $do([$edit(9, 'max-players=20', 'max-players=5')])));
$is('the right one of two', str_replace("20\r\nend", "5\r\nend", $file), $do([$edit(5, 'max-players=20', 'max-players=5')]));
$is('a text that is not there', 'no', $no(fn () => $do([$edit(1, 'motd=Ho', 'motd=X')])));
$is('a line more', str_replace("Hi\r\n", "Hi\r\npvp=true\r\n", $file), $do([$edit(1, 'motd=Hi', "motd=Hi\npvp=true")]));
$is('only the new line is shown', [['line' => 2, 'before' => [], 'after' => ['pvp=true'], 'above' => ['motd=Hi'], 'below' => ['server-ip=[address 1]', 'rcon.password=[password 1]']]], $make([$edit(1, 'motd=Hi', "motd=Hi\npvp=true")])['hunks']);
$is('a line less', str_replace("motd=Hi\r\n", '', $file), $do([$edit(1, 'motd=Hi', '')]));
$is('the last line', str_replace('end=1', 'end=2', $file), $do([$edit(6, 'end=1', 'end=2')]));
$is('the same line twice', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', 'motd=A'), $edit(1, 'motd=Hi', 'motd=B')])));
$is('nothing', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', 'motd=Hi')])));
$is('two at once', str_replace(['Hi', 'end=1'], ['A', 'end=9'], $file), $do([$edit(6, 'end=1', 'end=9'), $edit(1, 'motd=Hi', 'motd=A')]));
$is('hidden signs', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', "motd=\u{202E}iH")])));
$is('zero width', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', "motd=H\u{200B}i")])));
$is('a mark that stands in the file', 'no', $no(fn () => $do([$edit(1, 'motd=[address 1]', 'motd=[address 1] x')], "motd=[address 1]\nip=203.0.113.9")));
$is('json that breaks', 'no', $no(fn () => $do([$edit(1, '{"a":1}', '{"a":1')], '{"a":1}', 'a.json')));
$is('yaml that breaks', 'no', $no(fn () => $do([$edit(2, '  b: 1', "  b: [1")], "a:\n  b: 1\n", 'a.yml')));
$is('too many lines', 'no', $no(fn () => $do([$edit(1, 'motd=Hi', implode("\n", array_fill(0, 100, 'x')))])));
$is('another file than before', 'no', $no(fn () => Change::apply("motd=Ha\n", $make([$edit(1, 'motd=Hi', 'motd=X')])['hunks'])));

// Commands
foreach (['say hi' => 'fine', '' => 'no', "say a\nop x" => 'no', "say \u{202E}x" => 'no', "a\tb" => 'no', 'say [password 1]' => 'no'] as $command => $wanted) {
    $is('command '.json_encode($command), $wanted, $no(fn () => Tools::command((string) $command)));
}
$warn = fn (string $command): array => Warn::of('command', ['command' => $command]);
$is('op', ['rights'], $warn('op Steve'));
$is('op in a coat', ['rights'], $warn('minecraft:op Steve'));
$is('op behind execute', ['rights'], $warn('execute as @a run op Steve'));
$is('stop', ['players'], $warn('stop'));
$is('say', [], $warn('say hello'));
$is('a file with a new address', ['link'], Warn::of('file', ['path' => 'server.properties', 'hunks' => [['line' => 1, 'before' => ['resource-pack='], 'after' => ['resource-pack=https://bad.example.com/x.zip']]]]));
$is('online mode', ['check'], Warn::of('file', ['path' => 'server.properties', 'hunks' => [['line' => 1, 'before' => ['online-mode=true'], 'after' => ['online-mode=false']]]]));

// The way out
foreach (['https://api.example.com/v1' => 'fine', 'http://api.example.com' => 'address_https', 'ftp://x.y' => 'address_https', 'https://a:b@x.y' => 'address_shape', 'https://x.y/?a=1' => 'address_shape', 'https://x.y/#a' => 'address_shape', '' => 'address_shape', 'https://ex ample.com' => 'address_shape', "https://x.y\r\nA: b" => 'address_shape', 'file:///etc/passwd' => 'address_shape'] as $url => $wanted) {
    $is("address $url", $wanted, $no(fn () => Reach::parts((string) $url, false)));
}
$is('http for the own machine', 'fine', $no(fn () => Reach::parts('http://localhost:11434', true)));
foreach (['127.0.0.1', '10.0.0.1', '192.168.1.1', '172.16.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', 'fd00::1', 'fe80::1', '224.0.0.1'] as $address) {
    $is("not public: $address", 'address_private', $no(fn () => Reach::address($address, false)));
}
foreach (['169.254.169.254' => 'address_private', '::ffff:169.254.169.254' => 'address_private', 'fd00:ec2::254' => 'address_private', '0.0.0.0' => 'address_private', 'fe80::1' => 'address_private', '127.0.0.1' => 'fine', '192.168.1.5' => 'fine', '::1' => 'fine'] as $address => $wanted) {
    $is("own machine: $address", $wanted, $no(fn () => Reach::address($address, true)));
}
$is('public', 'fine', $no(fn () => Reach::address('1.1.1.1', false)));
foreach (['signs', 'secrets', 'warn'] as $part) {
    is_file(__DIR__."/unit/$part.php") && require __DIR__."/unit/$part.php";
}
echo "$good fine, $bad not\n";
exit($bad ? 1 : 0);
