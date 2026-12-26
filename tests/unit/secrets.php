<?php

// Part of tests/unit.php: what never reaches the service. All of these are invented. The first word of each value is what must be gone.
use Helper\Cleaner;

$x = 'Zq7rVn2Kp9Lw';   // stands for every secret: it must not be in what comes out
$b = str_repeat('Zq7rVn2Kp9LwAb3dEf5g', 4);
$cover = [
    // YAML
    "password: $x", "  password: '$x'  # old", "password: |\n  $x\n  second$x\nport: 1", "secret: >-\n    $x\nport: 1", "tokens:\n  - $x\n  - b$x\nport: 1", "tokens:\n- $x\n- b$x\nport: 1", "tokens: [$x, b$x]", "tokens: [\n  $x,\n  $x\n]\nport: 1",
    "secrets:\n  discord:\n    main: $x\nport: 1", "password:\n  $x\nport: 1", "password:\n\n  $x", "password: \"$x\n  more$x\"\nport: 1", "db: {user: root, password: $x, port: 1}", "- password: $x", "\"password\": $x", "? password\n: $x", "password: &a $x", "password: !!str $x",
    "users:\n  - name: a\n    password: $x", "db-password : $x", "Password : $x", "database.password: $x", "mySQLPassword: $x", "password: true$x", "passphrase: $x with blanks $x", "auth-token: $x", "pw: $x", "db_pw=$x", "credentials: $x",
    // JSON
    "{\"password\":\"$x\"}", "{\"password\": \"a\\\"$x\"}", "{\n  \"token\":\n    \"$x\"\n}", "{\"tokens\":[\"$x\",\"$x\"],\"port\":1}", "{\n \"tokens\": [\n  \"$x\"\n ]\n}", "{\"name\":\"password\",\"value\":\"$x\"}", "{\n\"key\": \"token\",\n\"value\": \"$x\"\n}", '{\"password\":\"'.$x.'\"}', "{'password':'$x'}", "{\"password\":[\"$x\"]}",
    "{\"botToken\" : \"$x\"}", "{\"apiKey\":\"$x\"}", "{\"key\":\"$x\"}", "{\"clientSecret\":\"$x", "{&quot;password&quot;:&quot;$x&quot;}",
    // XML
    "<password>$x</password>", "<password>\n  $x\n</password>", "<db:password type=\"a\">$x</db:password>", "<entry key=\"password\">$x</entry>", "<property name=\"password\" value=\"$x\"/>", "<property value=\"$x\" name=\"password\"/>", "<add key='ApiToken' value='$x' />", "<user password=\"$x\"/>", "<password><![CDATA[$x]]></password>", "<property name=\"password\">\n  <value>$x</value>\n</property>",
    // properties, ini, toml, env, lua
    "rcon.password=$x", "rcon.password = $x y$x", "rcon.password:$x", "rcon.password $x", "password=\\\n   $x", "ENCRYPTION_KEY=$x", "MY_KEY='$x'", "export API_KEY=\"$x\"", "signing-key = \"$x\"", "encryptionKey: $x", "private_key=$x", "forwarding-secret = \"$x\"", "forwarding.secret=$x", "forwarding.secret $x", "forwarding.secret: $x", "Authorization=$x", "webhook: https://discord.com/api/webhooks/123/$x",
    "password => '$x'", "password := $x", "password == $x", "password -> $x", "password | $x", "password%3D$x", "password = \"\"\"\n$x\n\"\"\"\nport = 1", "password = '''$x'''", "rcon_password \"$x\"", "sv_password $x", "set password $x", "password: 123456", "pin: 482913",
    "db.url=jdbc:mysql://host/x?user=root&password=$x", "url=mysql://root:$x@db/x", "url=redis://:$x@db", "\$SHA\$1234\$$x", "\$2y\$10\$$x$x", "\$argon2id\$v=19\$$x",
    // a bare one
    $x, "$x\n", "\n$x\n",
    // commands
    "/login $x", "Steve issued server command: /login $x", "[12:00:00] Steve issued server command: /register $x $x", "Steve issued server command: /authme:login $x", "/changepassword old$x $x", "/reg $x", "/l $x", "authme register Steve $x", "/authme changepassword Steve $x", "nlogin register Steve $x",
    "steamcmd +login somebody $x 482913 +quit", "steamcmd +login somebody $x", "mysql -u root -p$x db", "mysql -uroot -p'$x' db", "mysqldump --password=$x db", "mysql --password $x db", "mariadb -h h -p$x", "sshpass -p $x ssh a@b", "redis-cli -a $x", "curl -u me:$x https://a.example", "curl -H 'X-Api-Key: $x' https://a.example", "java -Dpassword=$x -jar a.jar", "java -Drcon.password=$x -jar a.jar", "./start -rconpassword $x", "./start +rcon.password $x +x 1", "./start -adminpassword=$x", "?ServerAdminPassword=$x?Port=1",
    // the web
    "GET /x?key=$x HTTP/1.1", "https://a.example/?a=1&key=$x", "https://a.example/?token=$x&b=1", "https://a.example/?sig=$x", "https://a.example/?access_token=$x", "https://a.example/#key=$x", "https://a.example/?api-key=$x", "Authorization: Token $x", "Authorization: $x", "authorization: Bearer $x", "\"Authorization\": \"Token $x\"", "Authorization: Digest username=\"a\", response=\"$x\"", "Proxy-Authorization: Basic $x", "Cookie: a=$x; b=$x", "Set-Cookie: sid=$x; Path=/", "X-Auth-Token: $x", "session id is $x", "Using token $x", "password is $x", "The password is: $x", "with password \"$x\"", "logged in with password $x",
    // keys
    "-----BEGIN RSA PRIVATE KEY-----\n$b\n$b\nAb==\n-----END RSA PRIVATE KEY-----\nport=1", "$b\n$b\n$x==\n-----END PRIVATE KEY-----", "-----BEGIN PRIVATE KEY-----\n$b\n$b", "$b\n$b\n$b", "key: |\n  -----BEGIN OPENSSH PRIVATE KEY-----\n  $b\n  -----END OPENSSH PRIVATE KEY-----", "\"-----BEGIN PRIVATE KEY-----\\n$b\\n-----END PRIVATE KEY-----\\n\"", "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\n$b\n-----END PGP PRIVATE KEY BLOCK-----", "PuTTY-User-Key-File-3: ssh-ed25519\nPrivate-Lines: 1\n$b", "ssh-rsa $b me", "$x$x$x$x\r\n$x\r\n-----END PRIVATE KEY-----\r\n",
    'eyJhbGciOi.eyJzdWIiOi'.$x.'.'.$x, 'ghp_'.str_repeat('a', 24).$x, "token:$x:abcdefgh",
    "\e[33mpassword: \e[0m$x", "\u{A7}cpassword: \u{A7}f$x", "password\t=\t$x", "password=\r$x\r\nx=1", "пароль: $x", "كلمة المرور: $x", "密码：$x", "Passwort: $x", "mot de passe : $x", "contraseña: $x",
];
foreach ($cover as $text) {
    $clean = (new Cleaner)->clean($text);
    $is('covered: '.json_encode($text, JSON_UNESCAPED_UNICODE), false, str_contains($clean, $x) || str_contains($clean, '482913') || str_contains($clean, '123456') || str_contains($clean, substr($b, 0, 16)));
    $is('lines: '.json_encode($text, JSON_UNESCAPED_UNICODE), substr_count($text, "\n"), substr_count($clean, "\n"));
    $is('twice: '.json_encode($text, JSON_UNESCAPED_UNICODE), $clean, (new Cleaner)->clean($clean));
}
// Addresses, also inside other words
foreach (['203.0.113.9', 'Steve[/203.0.113.9:5555]', 'Steve203.0.113.9', '_203.0.113.9_', 'ip203.0.113.9x', 'a@203.0.113.9', 'x-203.0.113.9-y', 'ban-203.0.113.9.txt', 'ec2-203-0-113-9.compute.example', '::ffff:203.0.113.9', '203.0.113.9.', 'v=203.0.113.9', '203.0.113.9:25565', 'http://203.0.113.9/x', '203.0.113.9,203.0.113.9'] as $text) {
    $is("address: $text", false, preg_match('~203[.-]0[.-]113[.-]9~', (new Cleaner)->clean($text)) === 1);
}
foreach (['2001:db8::7f3a', '[2001:db8::7f3a]:25565', 'Steve2001:db8::7f3a', '/2001:db8::7f3a:', '_2001:db8::7f3a_', '2001:db8:1:2:3:4:5:7f3a%eth0', 'x2001:db8:1:2:3:4:5:7f3ax'] as $text) {
    $is("address: $text", false, str_contains((new Cleaner)->clean($text), '7f3a'));
}
// Written so that programs do not see them, in links, with other digits, and in front of what else looks like a version.
foreach (['203[.]0[.]113[.]9', '203.0.113[.]9', '203(.)0(.)113(.)9', '203[dot]0[dot]113[dot]9', '203 dot 0 dot 113 dot 9', '203 . 0 . 113 . 9', '203. 0. 113. 9', '203_0_113_9', '203|0|113|9', '203%2E0%2E113%2E9', '203&#46;0&#46;113&#46;9', '203\\.0\\.113\\.9', "203.\u{200B}0.113.9", '２０３.０.１１３.９', '٢٠٣.٠.١١٣.٩', '203。0。113。9',
    '203.000.113.009', 'version 203.0.113.9', 'ip version: 203.0.113.9', 'v203.0.113.9', '203.0.113.9.25565', '203.0.113.9.jar', 'ban 203.0.113.*', '203.0.113.x', '0xcb.0x00.0x71.0x09', 'http://3405803785/', 'ip=3405803785', 'ip: 0xCB007109', 'ip = [203, 0, 113, 9]', 'address 0313.0.0161.011', '2001-db8--7f3a.ipv6-literal.net', '2001%3Adb8%3A%3A7f3a', '64:ff9b::cb00:7109'] as $text) {
    $clean = (new Cleaner)->clean($text);
    $is("disguised: $text", [1, 0], [substr_count($clean, '[address 1]'), preg_match('~113|7f3a|7109|3405|0161|１１３~u', $clean)]);
}
foreach (['1. 2. 3. 4. steps', '1_20_1_4', 'v5.1.1.0', '1.20.1.x', '0xC0000005', 'rgba(203, 0, 113, 9)', 'teleport 203 64 113 9', 'netmask 255.255.255.0', 'ip: 127.0.0.1', 'libssl.so.1.1.1.2', '05%3A10%3A20', 'password reset to continue', 'password set to expire', 'login attempt failed badly', 'token, value', 'Password for admin: '] as $text) {
    $is("stays: $text", $text, (new Cleaner)->clean($text));
}
foreach (["password (rcon): $x", "Rcon password set to $x", "Temporary password for admin: $x", "admin password generated: $x", "smtp_pass,$x", "\"password\",\"$x\"", "mcrcon -H 1 -p $x list", "login somebody $x"] as $text) {
    $is("said: $text", false, str_contains((new Cleaner)->clean($text), $x));
}
foreach (['me@example.org', 'xme@example.orgx', '<me@example.org>', 'mailto:me@example.org?x'] as $text) {
    $is("mail: $text", false, str_contains((new Cleaner)->clean($text), 'me@example'));
}
// What helps to find a fault must stay.
$stay = [
    'motd=Hello', 'server-port=25565', 'online-mode=false', 'enforce-password=true', 'max-players=20', 'difficulty: hard', '[12:00:00] [Server thread/INFO]: Done (3.2s)! For help, type "help"', 'java.lang.NoClassDefFoundError: org/bukkit/Bukkit', "\tat com.example.Plugin.onEnable(Plugin.java:42)", 'You need to agree to the EULA', 'eula=false',
    'FAILED TO BIND TO PORT', 'Perhaps a server is already running on that port?', 'bound to 0.0.0.0:25565', 'listening on 127.0.0.1', 'Unexpected token } in JSON at position 5', 'invalid token: <', 'level-seed=123456789', 'compass: true', 'bypass: false', 'passengers: 3', 'keyboard: de', 'version 1.20.1.4', 'paper-1.21.4.3.jar', 'std::chrono::seconds', 'String::add2', '12:34:56', 'monkey: 5', 'hotkeys: true',
    'Primary key: chunk_section_12', 'cache key: chunk-12-7', "\tat org.example.security.PasswordEncoder.encode(PasswordEncoder.java:41) ~[?:?]", 'File "token.py:12"', "SyntaxError: Unexpected token 'export'", '"Bob<2><[U:1:1234]><Red>" connected',
    'max-password-length: 30', 'password=', 'password: ""', 'token: null', 'Loading libraries, please wait...', 'spawn-protection=16', 'https://papermc.io/downloads', 'sha256: '.str_repeat('0a1b2c3d', 8), 'material: minecraft:tripwire_hook', 'crate-key: minecraft:stone', '/plugins/LuckPerms/libs', '- WorldEdit', 'world-settings:', 'allow-nether=true', 'authentication servers are down', 'java -Xms128M -Xmx1024M -jar server.jar', 'com.mysql.cj.jdbc.exceptions.CommunicationsException: Communications link failure', 'Caused by: java.net.ConnectException: Connection refused', 'Failed to verify username!', 'incorrect password', 'password is wrong', 'The password was not set',
];
foreach ($stay as $text) {
    $is("stays: $text", $text, (new Cleaner)->clean($text));
}
$is('after a block the rest stays', "a: 1\nb: 2", implode("\n", array_slice(explode("\n", (new Cleaner)->clean("tokens:\n  x: $x\n  - $x\na: 1\nb: 2")), 3)));
$is('an empty password leaves the next line', "password:\nport: 1", (new Cleaner)->clean("password:\nport: 1"));
// What the panel knows, in the ways it is written
foreach (['Aa1!bcde', 'Survival', 'ab1', 'pa ss"wo/rd'] as $known) {
    $cleaner = fn (): Cleaner => new Cleaner([$known]);
    foreach (['plain' => "x=$known", 'address' => 'https://a.example/'.rawurlencode($known), 'json' => 'v:'.json_encode($known), 'inside' => strlen($known) >= 6 ? 'v '.base64_encode("user:$known:x") : "x=$known"] as $way => $text) {
        $clean = $cleaner()->clean($text);
        $is("known $known, $way", false, str_contains($clean, $known) || str_contains($clean, rawurlencode($known)) || ($way === 'inside' && strlen($known) >= 6 && str_contains($clean, substr(base64_encode("user:$known:x"), 8, 6))));
    }
}
// Long lines and many lines
foreach (['one long line' => str_repeat('"a":"b","password_":"c", key ', 20000), 'no blanks' => str_repeat('a', 500000), 'signs' => str_repeat(':=', 200000), 'dots' => str_repeat('1.', 200000), 'colons' => str_repeat('a:', 200000), 'quotes' => str_repeat('password="', 20000), 'names' => str_repeat('password ', 40000), 'lines' => str_repeat("[12:00:00] [Server thread/INFO]: Steve joined the game\n", 9000), 'at' => str_repeat('a@', 200000), 'login' => str_repeat('mysql ', 50000)] as $name => $text) {
    $start = microtime(true);
    try {
        (new Cleaner)->clean($text);
    } catch (Helper\Trouble) {
    }
    $took = microtime(true) - $start;
    $is("in time: $name", true, $took < 3 ?: round($took, 1));
}
