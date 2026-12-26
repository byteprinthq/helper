<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Contracts\Cache\LockTimeoutException;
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
            self::spent($user) => 'limit_cost',
            (int) (clone $today)->where('server_id', $server)->sum('questions') >= ($here ?? Rules::number('per_server')) => 'limit_server',
            (int) $today->sum('questions') >= Rules::number('per_day') => 'limit_day',
            (int) DB::table('helpx_use')->where('day', '>=', now()->startOfMonth()->toDateString())->sum('questions') >= Rules::number('per_month') => 'limit_month',
            default => null,
        };
    }

    /** Whether a person has used up the tokens or the money of a day. `$in` and `$out` are of the answer that is just written. */
    public static function spent(int $user, int $in = 0, int $out = 0): bool
    {
        $tokens = (int) Rules::get('tokens_person');
        $money = Rules::money('cost_person');
        if ($tokens < 1 && $money <= 0) {
            return false;
        }
        $used = DB::table('helpx_use')->where('day', now()->toDateString())->where('user_id', $user)->selectRaw('coalesce(sum(tokens_in), 0) i, coalesce(sum(tokens_out), 0) o')->first();
        [$in, $out] = [$in + (int) $used->i, $out + (int) $used->o];

        return ($tokens > 0 && $in + $out >= $tokens) || ($money > 0 && self::cost($in, $out) >= $money);
    }

    /** By the prices the owner entered. Without prices it is 0, and the page shows no money. */
    public static function cost(int $in, int $out): float
    {
        return ($in * Rules::money('price_in') + $out * Rules::money('price_out')) / 1_000_000;
    }

    /**
     * Who used how much this month and today, the most first. Only for the owner of the panel, and only numbers.
     *
     * @return list<array<string, mixed>>
     */
    public static function people(int $most = 50): array
    {
        $today = now()->toDateString();
        $rows = DB::table('helpx_use')->leftJoin('users', 'users.id', '=', 'helpx_use.user_id')->where('day', '>=', now()->startOfMonth()->toDateString())
            ->groupBy('helpx_use.user_id', 'users.username')
            ->selectRaw('users.username n, sum(questions) q, sum(tokens_in) i, sum(tokens_out) o, sum(case when day = ? then questions else 0 end) tq, sum(case when day = ? then tokens_in else 0 end) ti, sum(case when day = ? then tokens_out else 0 end) t_o', [$today, $today, $today])
            ->orderByRaw('sum(tokens_in) + sum(tokens_out) desc')->limit($most)->get();

        return $rows->map(fn (object $row): array => ['name' => $row->n,
            'today' => ['questions' => (int) $row->tq, 'in' => (int) $row->ti, 'out' => (int) $row->t_o, 'cost' => self::cost((int) $row->ti, (int) $row->t_o)],
            'month' => ['questions' => (int) $row->q, 'in' => (int) $row->i, 'out' => (int) $row->o, 'cost' => self::cost((int) $row->i, (int) $row->o)]])->all();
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
        $count = function () use ($user, $server, $here): void {
            if (($limit = self::reached($user, $server, $here)) !== null) {
                throw $limit === 'limit_server' && $here !== null && $here < Rules::number('per_server') ? new Trouble('limit_plan', 429, ['most' => $here]) : new Trouble($limit, 429);
            }
            self::add($user, $server, 1);
        };
        try {
            Cache::lock('helper:count', 10)->block(8, $count);
        } catch (LockTimeoutException) {
            throw new Trouble('busy', 429);
        }
    }

    public static function add(int $user, int $server, int $questions, int $in = 0, int $out = 0, ?string $day = null): void
    {
        $row = ['day' => $day ?? now()->toDateString(), 'user_id' => $user, 'server_id' => $server];
        DB::table('helpx_use')->insertOrIgnore($row + ['questions' => 0, 'tokens_in' => 0, 'tokens_out' => 0]);
        $query = DB::table('helpx_use')->where($row);
        $questions < 0 ? $query->where('questions', '>', 0)->decrement('questions') : $query->incrementEach(['questions' => $questions, 'tokens_in' => $in, 'tokens_out' => $out]);
    }

    /** A question the service never answered does not count, but only three times a day: the panel has worked and asked for each of them. */
    public static function back(int $user, int $server, ?string $day = null): void
    {
        $day ??= now()->toDateString();
        $key = "helper:back:$user:$day";
        Cache::add($key, 0, now()->addDay());
        if (Cache::increment($key) <= 3) {
            self::add($user, $server, -1, day: $day);
        }
    }

    /**
     * Rows of people and servers that are gone lose the name of who or what it was. The numbers stay under nobody (0), because
     * the limits of the whole panel and the bill at the service do not get smaller when a server is deleted.
     */
    /** Whether something is counted about somebody who is gone. */
    public static function orphans(): bool
    {
        return array_any(['user_id' => 'users', 'server_id' => 'servers'], fn (string $table, string $column): bool => self::gone($column, $table)->exists());
    }

    private static function gone(string $column, string $table): \Illuminate\Database\Query\Builder
    {
        return DB::table('helpx_use')->where($column, '!=', 0)->whereNotExists(fn ($query) => $query->from($table)->whereColumn("$table.id", "helpx_use.$column"));
    }

    public static function forget(int $most = PHP_INT_MAX): void
    {
        foreach (['user_id' => 'users', 'server_id' => 'servers'] as $column => $table) {
            DB::transaction(function () use ($table, $column, $most): void {
                foreach (self::gone($column, $table)->limit($most)->lockForUpdate()->get() as $row) {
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

        if (self::spent($user)) {
            return 0;
        }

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

    /** @return array{questions: int, in: int, out: int, cost: float} */
    public static function since(string $day): array
    {
        $sum = DB::table('helpx_use')->where('day', '>=', $day)->selectRaw('coalesce(sum(questions), 0) q, coalesce(sum(tokens_in), 0) i, coalesce(sum(tokens_out), 0) o')->first();

        return ['questions' => (int) $sum->q, 'in' => (int) $sum->i, 'out' => (int) $sum->o, 'cost' => self::cost((int) $sum->i, (int) $sum->o)];
    }
}
