<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Carbon\CarbonImmutable;
use Tabula\AbstractTable;

/**
 * Immutable audit record matching the optional tabula_trigger_runs database schema.
 */
final readonly class RowTriggerRunRecord
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<array<string, mixed>>  $actionsExecuted
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $tableClass,
        public string $triggerKey,
        public ?string $tenantScope,
        public string $rowId,
        public string $event,
        public ?string $dedupHash,
        public string $outcome,
        public int $depth,
        public array $actionsExecuted,
        public ?string $error,
        public CarbonImmutable $executedAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toWireArray(): array
    {
        return [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'trigger_key' => $this->triggerKey,
            'tenant_scope' => $this->tenantScope,
            'row_id' => $this->rowId,
            'event' => $this->event,
            'outcome' => $this->outcome,
            'depth' => $this->depth,
            'actions_executed' => $this->actionsExecuted,
            'error' => $this->error,
            'executed_at' => $this->executedAt->utc()->toIso8601String(),
        ];
    }
}
