<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Carbon\CarbonImmutable;

/**
 * Immutable audit record of a single threshold or delta alert evaluation run.
 */
final readonly class AlertRunRecord
{
    public function __construct(
        public string $id,
        public string $alertId,
        public string $tableName,
        public ?string $tenantScope,
        public string $outcome,
        public int|float|null $value,
        public int|float|null $previousValue,
        public ?string $error,
        public CarbonImmutable $evaluatedAt,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     outcome: string,
     *     value: int|float|null,
     *     previous_value: int|float|null,
     *     error: string|null,
     *     evaluated_at: string,
     * }
     */
    public function toWireArray(): array
    {
        return [
            'id' => $this->id,
            'outcome' => $this->outcome,
            'value' => $this->value,
            'previous_value' => $this->previousValue,
            'error' => $this->error,
            'evaluated_at' => $this->evaluatedAt->utc()->toIso8601String(),
        ];
    }
}
