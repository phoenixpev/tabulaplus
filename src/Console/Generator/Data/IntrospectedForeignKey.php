<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

/**
 * Outgoing foreign key constraint metadata extracted from a database table.
 *
 * @internal
 */
final readonly class IntrospectedForeignKey
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $foreignColumns
     */
    public function __construct(
        public ?string $name,
        public array $columns,
        public string $foreignTable,
        public array $foreignColumns,
        public bool $isSimpleSingleColumn,
    ) {}
}
