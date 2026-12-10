<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiTokenUsage;

/**
 * Telemetry event dispatched on successful AI driver calls when config('tabula.ai.telemetry.enabled') is true.
 */
final class TableAiProposalGenerated
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  'routing'|'fast'|'reasoning'|'custom'|null  $modelTier
     * @param  list<string>  $droppedFields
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
        public readonly bool $cacheHit,
        public readonly float $durationMs,
        public readonly ?AiTokenUsage $usage,
        public readonly array $droppedFields,
        public readonly bool $schemaFallback,
        public readonly mixed $user = null,
        public readonly int $historyTurnCount = 0,
        public readonly ?string $promptTemplateId = null,
    ) {}
}
