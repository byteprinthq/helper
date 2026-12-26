<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CleanCommand extends Command
{
    protected $signature = 'helper:clean';

    protected $description = 'Delete talks with the helper whose time is over';

    /** It runs inside the panel's planner and holds up the work of others, so it does a piece and goes on an hour later. */
    private const int PIECE = 50;

    private const float SECONDS = 3;

    /** Asked before every run: where nothing is over, nothing runs. */
    public static function waits(): bool
    {
        return rescue(fn (): bool => self::talks()->exists() || self::used()->exists() || Count::orphans(), false, false);
    }

    /** @return Builder<Talk> */
    private static function talks(): Builder
    {
        return Talk::query()->where('updated_at', '<', now()->subDays(Rules::number('keep_days')));
    }

    private static function used(): \Illuminate\Database\Query\Builder
    {
        return DB::table('helpx_use')->where('day', '<', now()->subDays(400)->toDateString());
    }

    public static function tidy(): void
    {
        $until = microtime(true) + self::SECONDS;
        while (self::talks()->limit(self::PIECE)->delete() === self::PIECE && microtime(true) < $until);
        Count::forget(200);
        self::used()->limit(1000)->delete();
    }

    public function handle(): int
    {
        self::tidy();

        return self::SUCCESS;
    }
}
