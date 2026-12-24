<?php

// Presses "stop" for the answer that is being written on this server, 1.2 seconds after it began.
use Helper\Answer;
use Helper\Message;
use Helper\Talk;
use Illuminate\Support\Facades\Cache;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
for ($n = 0; $n < 200; $n++) {
    if ($found = Message::query()->where('state', 'writing')->whereIn('talk_id', Talk::query()->where('server_id', (int) $argv[1])->select('id'))->first()) {
        usleep(1_200_000);
        Cache::put(Answer::stopKey($found->id), true, 300);
        exit;
    }
    usleep(50_000);
}
