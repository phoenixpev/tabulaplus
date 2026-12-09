<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Tabula\Columns\Column;
use Tabula\Query\TableQueryContext;

/**
 * Immutable result of evaluating scheduled export governance, resolving redaction/columns, and reserving quota.
 *
 * @internal
 */
final readonly class ScheduledExportGovernanceResult
{
    /**
     * @param  list<Column<mixed>>  $resolvedColumns
     * @param  list<string>  $columnKeys
     * @param  EloquentBuilder<Model>|null  $query
     */
    public function __construct(
        public ?ExportGovernanceConfig $governance,
        public ?ExportRedactionPlan $redactionPlan,
        public array $resolvedColumns,
        public array $columnKeys,
        public ?ExportAuditContext $auditContext = null,
        public bool $quotaReserved = false,
        public ?int $rowCount = null,
        public ?string $routeScope = null,
        public ?string $parentScope = null,
        public ?string $tenantScope = null,
        public ?TableQueryContext $queryContext = null,
        public ?EloquentBuilder $query = null,
    ) {}
}
