<?php

declare(strict_types=1);

namespace Helper;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** What the extension Logs found by its rules, where it is installed. Logs looks for this class before it offers the way here. */
final class Finding
{
    /**
     * Only from places this person and the owner of the panel let the helper look at.
     *
     * @return list<array{id: string, level: string, title: string, do: string, path: string, line: string}>
     */
    public static function of(Server $server, User $user, Look $look): array
    {
        if (! Extensions::isAvailable('logs') || ! class_exists(\Logs\Findings::class) || (! $look->may('files') && ! $look->may('console'))) {
            return [];
        }
        try {
            $found = \Logs\Findings::of($server, $user);
        } catch (Throwable $problem) {
            report($problem);   // the question is worth an answer all the same

            return [];
        }

        return array_values(array_filter($found, function (array $one) use ($look): bool {
            if (($one['path'] ?? '') === 'console') {
                return $look->may('console');
            }
            try {
                return $look->may('files') && $look->readable((string) ($one['path'] ?? '')) >= 0;
            } catch (NoLook) {
                return false;
            }
        }));
    }

    /**
     * For the model. The words of the rules are ours, but names and lines come out of the log, so all of it is material.
     *
     * @param  list<array<string, mixed>>  $found
     */
    public static function text(array $found, ?string $asked): string
    {
        $lines = ['Found by fixed rules in the newest log, without a model. A rule can be wrong.'];
        foreach ($found as $one) {
            $lines[] = '- '.($one['id'] === $asked ? 'THE PERSON ASKS ABOUT THIS ONE: ' : '').$one['title'].' ('.$one['level'].')'
                ."\n  advice of the rule: ".$one['do']."\n  line in ".$one['path'].': '.mb_strcut((string) $one['line'], 0, 600);
        }

        return implode("\n", $lines);
    }
}
