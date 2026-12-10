<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiTokenUsage;

/**
 * Audit and observability event dispatched for AI capability executions when config('tabula.observability.events') is enabled.
 */
final class TableAiQueryExecuted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  'query'|'summarize'|'import_assist'|'pin_rows'|'compare_rows'|'action_propose'|'batch_edits'|'conditional_formatting'|'formula_columns'|'saved_views'|'quick_create'|'outlier_investigation'|'what_if_simulation'|'row_drill_down'|'approval_triage'|'diagnostics'|'intent_routing'  $capability
     * @param  'ok'|'empty'|'rejected'|'error'|'rate_limited'|'budget_exceeded'  $status
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $capability,
        public readonly string $driver,
        public readonly string $actorId,
        public readonly string $promptHash,
        public readonly bool $cacheHit,
        public readonly float $durationMs,
        public readonly array $droppedFields,
        public readonly ?AiTokenUsage $usage,
        public readonly string $status,
        public readonly mixed $user = null,
        public readonly int $historyTurnCount = 0,
        public readonly ?string $prefillKind = null,
        public readonly ?string $promptTemplateId = null,
    ) {}
}
