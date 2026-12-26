<?php

declare(strict_types=1);

namespace Helper;

use Helper\Services\Service;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What the owner of the panel decided, and what a person may do. */
final class Rules
{
    public const string RIGHT = 'ext.helper.ask';

    public const array SERVICES = ['anthropic', 'openai', 'ollama'];

    /** Off, and without any service, until the owner chooses one. */
    public const array DEFAULTS = [
        'on' => false, 'service' => '', 'address' => '', 'own' => false, 'model' => '', 'tokens' => 8000, 'context' => 16384,
        'extra' => '', 'own_language' => true, 'who' => 'right', 'servers' => [],
        'console' => true, 'files' => true, 'startup' => true, 'changes' => true,
        'patterns' => ['*.properties', '*.yml', '*.yaml', '*.json', '*.json5', '*.toml', '*.cfg', '*.conf', '*.config', '*.ini', '*.xml', '*.txt', '*.log'],
        'per_person' => 30, 'per_server' => 60, 'per_day' => 300, 'per_month' => 3000, 'at_once' => 2, 'keep_days' => 30,
        // What the service asks for a million tokens. We know no prices: the owner enters them. 0: no such limit.
        'price_in' => '0', 'price_out' => '0', 'currency' => 'USD', 'tokens_person' => 0, 'cost_person' => '0',
    ];

    public static function get(string $key): mixed
    {
        return Extensions::settings('helper')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    public static function number(string $key): int
    {
        return max(1, (int) self::get($key));
    }

    /** A price or a sum of money, never below nothing. */
    public static function money(string $key): float
    {
        return max(0.0, (float) self::get($key));
    }

    public static function key(): string
    {
        return (string) (Extensions::settings('helper')->get('key') ?? '');
    }

    public static function service(): Service
    {
        return Service::of((string) self::get('service'), (string) self::get('address'), self::key(), (string) self::get('model'), self::number('tokens'), self::number('context'), (bool) self::get('own'));
    }

    /** Whether everything is there that a question needs. */
    public static function ready(): bool
    {
        return in_array(self::get('service'), self::SERVICES, true) && self::get('address') !== '' && self::get('model') !== '' && (self::get('service') !== 'anthropic' || self::key() !== '');
    }

    /** Why this person cannot ask about this server, or null. The right itself is checked before. */
    public static function closed(User $user, Server $server): ?string
    {
        $servers = (array) self::get('servers');

        return match (true) {
            ! self::get('on') || ! self::ready() => 'off',
            $servers !== [] && ! in_array($server->uuid, $servers, true) => 'not_here',
            $user->root_admin => null,
            self::get('who') === 'admins', self::get('who') === 'owners' && $server->owner_id !== $user->id => 'not_you',
            default => null,
        };
    }

    public static function need(User $user, Server $server, string ...$rights): void
    {
        if (! array_all($rights, fn (string $right): bool => $user->can($right, $server))) {
            throw new Trouble('not_allowed', 403);
        }
    }

    /** Questions about one server a day: the stricter of the panel's setting and the plan. */
    public static function perServer(Server $server): int
    {
        $plan = self::planned($server);

        return $plan > 0 ? min($plan, self::number('per_server')) : self::number('per_server');
    }

    /** The questions a day the plan of the server sets. 0: it sets none. */
    public static function planned(Server $server): int
    {
        return max(0, (int) Allowed::limit($server, 'questions', 0));
    }

    /** Whether repairs may be offered and pressed here. */
    public static function changes(Server $server): bool
    {
        return self::get('changes') && Allowed::limit($server, 'repairs', true);
    }

    /** What may be looked at: allowed by the owner, and seen by this person anyway. */
    public static function looks(User $user, Server $server): array
    {
        $can = fn (string ...$rights): bool => array_all($rights, fn (string $right): bool => $user->can($right, $server));

        return array_keys(array_filter([
            'console' => self::get('console') && $can('websocket.connect'),
            'files' => self::get('files') && $can('file.read', 'file.read-content'),
            'startup' => self::get('startup') && $can('startup.read'),
        ]));
    }

    /**
     * The person and the server as they are at this moment, or a no when one of them may no longer ask: everything is read again.
     *
     * @return array{User, Server}
     */
    public static function now(User $user, Server $server): array
    {
        Extensions::settings('helper')->all();
        $user = User::query()->find($user->id) ?? throw new Trouble('not_allowed', 403);
        $server = Server::query()->find($server->id) ?? throw new Trouble('gone', 404);
        if ($server->isSuspended() || $server->node->isUnderMaintenance()) {
            throw new Trouble('closed_not_here', 403);
        }
        self::need($user, $server, self::RIGHT);
        if (($closed = self::closed($user, $server)) !== null) {
            throw new Trouble("closed_$closed", 403);
        }

        return [$user, $server];
    }

    /** @param array<string, string|int> $values */
    public static function say(string $key, array $values = []): string
    {
        return (string) trans("ext-helper::server.$key", $values);
    }
}
