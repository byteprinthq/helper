<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A no that is expected: said in the language of the person, not written into the panel's own log. */
final class Trouble extends RuntimeException implements ShouldntReport
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $reason, public readonly int $status = 422, array $values = [], public readonly string $detail = '')
    {
        parent::__construct(Rules::say($reason, $values));
    }

    /** The field of the owner's page this is about, named as the panel names it for its own checks. */
    private function field(): ?string
    {
        return match ($this->reason) {
            'address_shape', 'address_https', 'address_private', 'address_unknown', 'no_address' => 'address',
            'no_service' => 'service',
            'no_model_name' => 'model',
            'key_missing' => 'key',
            default => null,
        };
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['errors' => [['code' => "helper.$this->reason", 'status' => (string) $this->status, 'detail' => $this->getMessage()] + ($this->field() === null ? [] : ['meta' => ['source_field' => $this->field()]])]], $this->status);
    }
}
