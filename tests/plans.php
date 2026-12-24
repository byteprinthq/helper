<?php

// With Plans: questions about a server a day, repairs.
// docker cp . <panel>:/tmp/wire-helper && docker exec <panel> php /tmp/wire-helper/tests/plans.php
declare(strict_types=1);

use Helper\Count;
use Helper\Rules;
use Illuminate\Support\Facades\DB;

require __DIR__.'/stand.php';
$admin = Rules::number('per_server');
$repairs = (bool) Rules::get('changes');
// A person and a server that do not exist: nothing of anybody is counted here.
[$person, $place] = [999999901, 999999902];
$mine = fn () => DB::table('helpx_use')->where('server_id', $place);

$is('without: the number of the panel', $admin, Rules::perServer($server));
$is('without: repairs as the panel says', $repairs, Rules::changes($server));
$plans();
$is('defaults change nothing', [$admin, $repairs, 0], [Rules::perServer($server), Rules::changes($server), Rules::planned($server)]);
$limit(['repairs' => false]);
$is('no repairs', false, Rules::changes($server));
$limit([], false);
$is('closed', false, Helper\Allowed::open($server));
$limit(['questions' => 2]);
$is('the plan number', min(2, $admin), Rules::perServer($server));

$begin();
$here = fn (): int => Rules::perServer($server);
Count::take($person, $place, $here());
$is('one left', 1, Count::left($person, $place, $here()));
Count::take($person, $place, $here());
$is('the third is refused with the number', true, str_contains($no(fn () => Count::take($person, $place, $here())), '2'));
$is('the page is told', true, str_contains((string) Count::said($person, $place, $here()), '2'));
$limit(['questions' => 1]);
$is('lowered: what was asked stays counted', 2, Count::ofServer($place));
$is('lowered: refused', true, $no(fn () => Count::take($person, $place, $here())) !== '');
DB::rollBack();

$limit(['questions' => 1]);
$answers = $twice(fn () => Count::take($person, $place, 1));
$asked1 = Count::ofServer($place);
$mine()->delete();
$is('two at once: one gets it', [false, true], $answers);
$is('two at once: one counted', 1, $asked1);
$end();
