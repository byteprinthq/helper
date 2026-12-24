<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Counts questions and what the service said it used, and stops at the owner's limits. Days are days of the panel's clock. */
final class Count
{
    /**
     * @param  int|null  $here  questions a day for this server, where a plan sets fewer than the panel
     * @return string|null the limit that is reached
     */
    public static function reached(int $user, int $server, ?int $here = null): ?string
    {
        $today = DB::table('helpx_use')->where('day', now()->toDateString());

        return match (true) {
            (int) (clone $today)->where('user_id', $user)->sum('questions') >= Rules::number('per_person') => 'limit_person',
            (int) (clone $today)->where('server_id', $server)->sum('questions') >= ($here ?? Rules::number('per_server')) => 'limit_server',
            (int) $today->sum('questions') >= Rules::number('per_day') => 'limit_day',
            (int) DB::table('helpx_use')->where('day', '>=', now()->startOfMonth()->toDateString())->sum('questions') >= Rules::number('per_month') => 'limit_month',
            default => null,
        };
    }

    /** The sentence about the limit that is reached. */
    public static function said(int $user, int $server, ?int $here = null): ?string
    {
        $limit = self::reached($user, $server, $here);

        return $limit === null ? null : self::sentence($limit, $here);
    }

    /** Where the limit of the server comes from a plan, the sentence names the number. */
    private static function sentence(string $limit, ?int $here): string
    {
        return $limit === 'limit_server' && $here !== null && $here < Rules::number('per_server') ? Rules::say('limit_plan', ['most' => $here]) : Rules::say($limit);
    }

    /** Looks and counts in one go, so that two questions at the same moment cannot share the last place. */
    public static function take(int $user, int $server, ?int $here = null): void
    {
        Cache::lock('helper:count', 10)->block(8, function () use ($user, $server, $here): void {
            if (($limit = self::reached($user, $server, $here)) !== null) {
                throw $limit === 'limit_server' && $here !== null && $here < Rules::number('per_server') ? new Trouble('limit_plan', 429, ['most' => $here]) : new Trouble($limit, 429);
            }
            self::add($user, $server, 1);
        });
    }

    public static function add(int $user, int $server, int $questions, int $in = 0, int $out = 0, ?string $day = null): void
    {
        $row = ['day' => $day ?? now()->toDateString(), 'user_id' => $user, 'server_id' => $server];
        DB::table('helpx_use')->insertOrIgnore($row + ['questions' => 0, 'tokens_in' => 0, 'tokens_out' => 0]);
        $query = DB::table('helpx_use')->where($row);
        $questions < 0 ? $query->where('questions', '>', 0)->decrement('questions') : $query->incrementEach(['questions' => $questions, 'tokens_in' => $in, 'tokens_out' => $out]);
    }

    /** A question the service never answered does not count, but only three times a day: the panel has worked and asked for each of them. */
    public static function back(int $user, int $server): void
    {
        $key = "helper:back:$user:".now()->toDateString();
        Cache::add($key, 0, now()->addDay());
        if (Cache::increment($key) <= 3) {
            self::add($user, $server, -1);
        }
    }

    /**
     * Rows of people and servers that are gone lose the name of who or what it was. The numbers stay under nobody (0), because
     * the limits of the whole panel and the bill at the service do not get smaller when a server is deleted.
     */
    public static function forget(): void
    {
        foreach (['user_id' => 'users', 'server_id' => 'servers'] as $column => $table) {
            $gone = fn () => DB::table('helpx_use')->where($column, '!=', 0)->whereNotExists(fn ($query) => $query->from($table)->whereColumn("$table.id", "helpx_use.$column"));
            DB::transaction(function () use ($gone, $column): void {
                foreach ($gone()->lockForUpdate()->get() as $row) {
                    DB::table('helpx_use')->where('id', $row->id)->delete();
                    self::add($column === 'user_id' ? 0 : (int) $row->user_id, $column === 'server_id' ? 0 : (int) $row->server_id, (int) $row->questions, (int) $row->tokens_in, (int) $row->tokens_out, (string) $row->day);
                }
            });
        }
    }

    public static function left(int $user, int $server, ?int $here = null): int
    {
        $today = DB::table('helpx_use')->where('day', now()->toDateString());
        $month = DB::table('helpx_use')->where('day', '>=', now()->startOfMonth()->toDateString());

        return max(0, min(
            Rules::number('per_person') - (int) (clone $today)->where('user_id', $user)->sum('questions'),
            ($here ?? Rules::number('per_server')) - (int) (clone $today)->where('server_id', $server)->sum('questions'),
            Rules::number('per_day') - (int) $today->sum('questions'),
            Rules::number('per_month') - (int) $month->sum('questions'),
        ));
    }

    /** Questions asked about this server today. */
    public static function ofServer(int $server): int
    {
        return (int) DB::table('helpx_use')->where('day', now()->toDateString())->where('server_id', $server)->sum('questions');
    }

    /** @return array{questions: int, in: int, out: int} */
    public static function since(string $day): array
    {
        $sum = DB::table('helpx_use')->where('day', '>=', $day)->selectRaw('coalesce(sum(questions), 0) q, coalesce(sum(tokens_in), 0) i, coalesce(sum(tokens_out), 0) o')->first();

        return ['questions' => (int) $sum->q, 'in' => (int) $sum->i, 'out' => (int) $sum->o];
    }
}
