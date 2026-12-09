<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

/**
 * Complete resolved generation plan consumed by TableCodeGenerator and CLI summary output.
 *
 * @internal
 */
final readonly class TableBlueprint
{
    /**
     * @param  list<string>  $eagerLoads
     * @param  list<string>  $searchColumns
     * @param  list<int>  $perPageOptions
     * @param  array{created: bool, updated: bool, sortable: bool}|null  $timestampsPlugin
     * @param  list<string>  $tenantColumns
     * @param  list<BlueprintColumn>  $columns
     * @param  list<BlueprintFilter>  $filters
     * @param  list<array{actionClass: class-string, undoable: bool}>  $rowActions
     * @param  list<array{actionClass: class-string, undoable: bool}>  $bulkActions
     * @param  list<array{name: string, reason: string, hint: ?string}>  $skippedColumns
     * @param  list<string>  $notices
     * @param  list<string>  $warnings
     * @param  list<array{name: string, afterKey: ?string}>  $jsonCommentHints
     */
    public function __construct(
        public string $namespace,
        public string $className,
        public string $targetPath,
        public string $table,
        public ?string $connection,
        public string $driver,
        public string $primaryKey,
        public bool $hasCompositePrimaryKey,
        public ?DiscoveredModel $model,
        public bool $usesQueryBuilder,
        public array $eagerLoads,
        public array $searchColumns,
        public string $searchPlaceholder,
        public array $perPageOptions,
        public int $defaultPerPage,
        public ?array $timestampsPlugin,
        public bool $softDeletesPlugin,
        public bool $usePolicyHint,
        public array $tenantColumns,
        public array $columns,
        public array $filters,
        public array $rowActions,
        public array $bulkActions,
        public array $skippedColumns,
        public array $notices,
        public array $warnings,
        public string $displayTable = '',
        public array $jsonCommentHints = [],
    ) {}
}
