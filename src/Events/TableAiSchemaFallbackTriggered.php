<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Telemetry event dispatched when an AI driver degrades from constrained JSON schema decoding to plain JSON mode.
 */
final class TableAiSchemaFallbackTriggered
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $capability,
        public readonly string $driver,
        public readonly ?string $model,
        public readonly string $actorId,
        public readonly ?string $tenantId,
        public readonly string $promptHash,
        public readonly float $durationMs,
        public readonly string $fallbackReason,
        public readonly mixed $user = null,
    ) {}
}
