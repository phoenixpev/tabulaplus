<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable resolved row-comparison bounds and defaults derived from CompareRowsAction or TableConfig.
 */
final readonly class AiCompareRowsSettings
{
    /**
     * @param  list<string>|null  $compareColumns
     * @param  'action'|'config'  $source
     */
    public function __construct(
        public int $minRows,
        public int $maxRows,
        public ?array $compareColumns,
        public bool $defaultHighlightDifferencesOnly,
        public string $source,
        public ?string $actionKey = null,
    ) {}
}
