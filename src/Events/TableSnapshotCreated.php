<?php

declare(strict_types=1);

namespace Tabula\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Audit event dispatched when a shareable table snapshot (?snapshot=<ulid>) is created.
 */
final class TableSnapshotCreated
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable<mixed>>  $tableClass
     * @param  'views_bar'|'ai_brief'  $source
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $snapshotId,
        public readonly string $actorId,
        public readonly ?string $tenantScope,
        public readonly string $source,
        public readonly CarbonImmutable $expiresAt,
        public readonly mixed $user = null,
    ) {}
}
