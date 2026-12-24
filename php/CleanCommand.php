<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CleanCommand extends Command
{
    protected $signature = 'helper:clean';

    protected $description = 'Delete talks with the helper whose time is over';

    public function handle(): int
    {
        Talk::query()->where('updated_at', '<', now()->subDays(Rules::number('keep_days')))->delete();
        Count::forget();
        DB::table('helpx_use')->where('day', '<', now()->subDays(400)->toDateString())->delete();

        return self::SUCCESS;
    }
}
