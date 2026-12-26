<?php

declare(strict_types=1);

namespace Helper;

use Closure;
use Helper\Services\Anthropic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** The page of the owner. The key goes in and never comes out again. */
final class AdminController
{
    public function state(): JsonResponse
    {
        $all = [];
        foreach (array_keys(Rules::DEFAULTS) as $key) {
            $all[$key] = Rules::get($key);
        }
        $names = Server::query()->whereIn('uuid', (array) $all['servers'])->pluck('name', 'uuid');
        $all['servers'] = collect((array) $all['servers'])->filter(fn (mixed $uuid): bool => isset($names[$uuid]))->map(fn (string $uuid): array => ['id' => $uuid, 'name' => $names[$uuid]])->values();

        return new JsonResponse(['settings' => $all, 'key' => Rules::key() !== '', 'ready' => Rules::ready(),
            'people' => Count::people(), 'use' => ['today' => Count::since(now()->toDateString()), 'month' => Count::since(now()->startOfMonth()->toDateString())]]);
    }

    public function save(Request $request): JsonResponse
    {
        $kind = $request->input('service');
        $own = $request->boolean('own') && $kind !== 'anthropic';
        $limit = ['required', 'integer', 'min:1', 'max:1000000'];
        // The panel would name these fields after their keys.
        $between = [];
        foreach (['tokens' => [500, 64000], 'context' => [4096, 1000000], 'at_once' => [1, 4], 'keep_days' => [1, 365]] + array_fill_keys(['per_person', 'per_server', 'per_day', 'per_month'], [1, 1000000]) as $field => [$min, $max]) {
            foreach (['required', 'integer', 'min', 'max'] as $rule) {
                $between["$field.$rule"] = Rules::say('between', ['min' => (string) $min, 'max' => (string) $max]);
            }
        }
        $given = $request->validate([
            'on' => ['required', 'boolean'],
            // A decimal with a point. Left out by an older page: then it stays as it is.
            'price_in' => ['sometimes', 'required', 'regex:/^\d{1,6}(\.\d{1,6})?$/D'], 'price_out' => ['sometimes', 'required', 'regex:/^\d{1,6}(\.\d{1,6})?$/D'],
            'cost_person' => ['sometimes', 'required', 'regex:/^\d{1,6}(\.\d{1,6})?$/D'], 'currency' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'tokens_person' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000000'],
            'service' => ['present', 'nullable', Rule::in(Rules::SERVICES)],
            'address' => ['present', 'nullable', 'string', 'max:300'],
            'own' => ['required', 'boolean'],
            'model' => ['present', 'nullable', 'string', 'max:200', 'regex:/^[\x21-\x7E]+$/D'],
            'key' => ['nullable', 'string', 'max:500', 'regex:/^[\x21-\x7E]+$/D'],
            'forget' => ['boolean'],
            'tokens' => ['required', 'integer', 'min:500', 'max:64000'],
            'context' => ['required', 'integer', 'min:4096', 'max:1000000'],
            'extra' => ['present', 'nullable', 'string', 'max:4000'],
            'own_language' => ['required', 'boolean'],
            'who' => ['required', Rule::in(['right', 'owners', 'admins'])],
            'servers' => ['present', 'array', 'max:500'],
            'servers.*' => ['string', 'uuid'],
            'console' => ['required', 'boolean'], 'files' => ['required', 'boolean'], 'startup' => ['required', 'boolean'], 'changes' => ['required', 'boolean'],
            'patterns' => ['present', 'array', 'max:60'],
            'patterns.*' => ['string', 'max:200', function (string $field, mixed $value, Closure $fail): void {
                // An ending is needed, so that nobody opens every file by accident.
                if (preg_match('~^[^\p{C}\\\\]*\.[\w*?-]*\w[\w*?-]*$~u', (string) $value) !== 1 || str_contains((string) $value, '..')) {
                    $fail(Rules::say('pattern', ['line' => (string) $value]));
                }
            }],
            'per_person' => $limit, 'per_server' => $limit, 'per_day' => $limit, 'per_month' => $limit,
            'at_once' => ['required', 'integer', 'min:1', 'max:4'], 'keep_days' => ['required', 'integer', 'min:1', 'max:365'],
        ], $between);
        $kind = (string) ($given['service'] ?? '');
        $address = rtrim(trim((string) ($given['address'] ?? '')), '/');
        if ($kind === 'anthropic') {
            $address = $address ?: Anthropic::ADDRESS;
        }
        if ($address !== '') {
            $host = Reach::parts($address, $own)['host'];
            // A name is looked up for every question; a number can be told at once.
            if (! $own && filter_var($host, FILTER_VALIDATE_IP) !== false) {
                Reach::address($host, false);
            }
        }
        $settings = Extensions::settings('helper');
        $key = (string) ($given['key'] ?? '');
        // A key goes only to the place it was given for.
        $moved = $kind !== Rules::get('service') || $this->origin($address) !== $this->origin((string) Rules::get('address'));
        $keeps = $key !== '' || (Rules::key() !== '' && ! $moved && ! $request->boolean('forget'));
        if ($given['on'] && ($kind === '' || $address === '' || ($given['model'] ?? '') === '' || ($kind === 'anthropic' && ! $keeps))) {
            throw new Trouble(match (true) {
                $kind === '' => 'no_service',
                $address === '' => 'no_address',
                ($given['model'] ?? '') === '' => 'no_model_name',
                default => 'key_missing',
            });
        }
        if (! $keeps) {
            $settings->forget('key');
        }
        $settings->setMany(['service' => $kind, 'address' => $address, 'own' => $own, 'model' => (string) ($given['model'] ?? ''), 'extra' => (string) ($given['extra'] ?? ''),
            'patterns' => array_values(array_unique($given['patterns'])), 'servers' => array_values(array_unique($given['servers']))]
            + array_intersect_key($given, array_flip(['on', 'own_language', 'who', 'console', 'files', 'startup', 'changes', 'tokens', 'context', 'per_person', 'per_server', 'per_day', 'per_month', 'at_once', 'keep_days', 'price_in', 'price_out', 'currency', 'tokens_person', 'cost_person'])));
        if ($key !== '') {
            $settings->setSecret('key', $key);
        }

        return $this->state();
    }

    /** One small question that holds nothing of any server. It also finds out whether the model can use tools. */
    public function test(Request $request): JsonResponse
    {
        if (! Rules::ready()) {
            throw new Trouble('not_ready');
        }
        $start = microtime(true);
        $tool = ['name' => 'ready', 'description' => 'Say that you are ready.', 'schema' => ['type' => 'object', 'properties' => new \stdClass, 'required' => []]];
        $ask = fn (array $tools): Services\Turn => Rules::service()->ask('This is a test of the connection.', [['who' => 'person', 'text' => 'Call the tool "ready" once. If there is no such tool, write the word ready.']], $tools, 60, static function (): void {}, static fn (): bool => true);
        try {
            try {
                $turn = $ask([$tool]);
            } catch (Trouble $no) {
                if ($no->reason !== 'no_tools') {
                    throw $no;
                }
                $turn = $ask([]);
            }
        } catch (Trouble $no) {
            return new JsonResponse(['fine' => false, 'text' => $no->getMessage(), 'detail' => $no->detail]);
        }
        Count::add($request->user()->id, 0, 0, $turn->in, $turn->out);
        $tools = $turn->calls !== [];
        Cache::forget('helper:toolless:'.md5(Rules::get('address').'|'.Rules::get('model')));

        return new JsonResponse(['fine' => true, 'tools' => $tools, 'text' => Rules::say($tools ? 'test_fine' : 'test_no_tools', ['seconds' => (string) max(1, (int) round(microtime(true) - $start))]), 'detail' => '']);
    }

    public function servers(Request $request): JsonResponse
    {
        $search = $request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? '';

        return new JsonResponse(Server::query()->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))->orderBy('name')->limit(50)->get(['uuid', 'name'])
            ->map(fn (Server $server): array => ['id' => $server->uuid, 'name' => $server->name]));
    }

    private function origin(string $address): string
    {
        $parts = parse_url($address) ?: [];

        return strtolower(($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').':'.($parts['port'] ?? ''));
    }
}
