<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Telemetry event dispatched when a user discards an AI proposal via POST .../ai/feedback.
 */
final class TableAiProposalRejected
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  'applied'|'undone'|'discarded'  $outcome
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $capability,
        public readonly string $driver,
        public readonly ?string $model,
        public readonly ?string $modelTier,
        public readonly string $actorId,
        public readonly ?string $tenantId,
        public readonly string $promptHash,
        public readonly string $proposalId,
        public readonly string $outcome,
        public readonly float $latencyMs,
        public readonly mixed $user = null,
    ) {}
}
