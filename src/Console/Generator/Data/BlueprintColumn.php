<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

use BackedEnum;

/**
 * Planned Tabula Column entry ready for code emission and CLI inspection rendering.
 *
 * @internal
 */
final readonly class BlueprintColumn
{
    /**
     * @param  list<string>  $eagerLoads
     * @param  class-string<BackedEnum>|null  $enumClass
     * @param  array{relation: string, column: string}|null  $sortByRelation
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $columnClass,
        public string $attribute,
        public array $eagerLoads = [],
        public ?string $cellComponent = null,
        public ?int $cellMaxLength = null,
        public ?string $format = null,
        public ?int $decimals = null,
        public bool $inCents = false,
        public ?string $currencyColumn = null,
        public ?string $enumClass = null,
        public bool $monospace = false,
        public bool $sortable = false,
        public ?array $sortByRelation = null,
        public ?string $defaultSort = null,
        public bool $nullsLast = false,
        public bool $searchable = false,
        public bool $hiddenByDefault = false,
        public bool $exportable = true,
        public ?string $relationAggregate = null,
        public string $source = '',
        public string $sortableReason = 'no',
        public string $notes = '',
        public ?string $comment = null,
    ) {}
}
