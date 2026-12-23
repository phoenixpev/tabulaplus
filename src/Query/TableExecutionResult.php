<?php

declare(strict_types=1);

namespace Tabula\Query;

use Tabula\Contracts\DataSourceResult;
use Tabula\Fx\FxExecutionContext;
use Tabula\Tree\TreeExecutionState;

/**
 * Typed result returned by TableQueryEngine::execute().
 */
final readonly class TableExecutionResult
{
    /**
     * @param  DataSourceResult<mixed>  $result
     * @param  array<string, mixed>  $summaries
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, mixed>  $charts
     * @param  array<string, mixed>|null  $debug
     * @param  array<string, int>  $tabCounts
     * @param  array<string, mixed>|null  $comparisonMeta
     * @param  array<string, array<string, array<string, mixed>>>  $rowComparisons
     * @param  array<string, mixed>|null  $pivot
     * @param  array<string, mixed>|null  $fxMeta
     */
    public function __construct(
        public DataSourceResult $result,
        public TableQueryContext $context,
        public array $summaries = [],
        public array $groups = [],
        public array $charts = [],
        public ?array $debug = null,
        public array $tabCounts = [],
        public ?TreeExecutionState $treeState = null,
        public ?array $comparisonMeta = null,
        public array $rowComparisons = [],
        public ?array $pivot = null,
        public ?array $fxMeta = null,
        public bool $groupsTruncated = false,
        public ?FxExecutionContext $fxContext = null,
    ) {}
}
