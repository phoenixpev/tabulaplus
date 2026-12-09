<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

/**
 * Immutable snapshot of an introspected database table's columns, keys, and relations.
 *
 * @internal
 */
final readonly class TableSchemaSnapshot
{
    /**
     * @param  list<string>  $primaryKeyColumns
     * @param  list<IntrospectedColumn>  $columns
     * @param  list<IntrospectedForeignKey>  $foreignKeys
     * @param  list<IncomingForeignKey>  $incomingForeignKeys
     */
    public function __construct(
        public ?string $connection,
        public string $driver,
        public string $table,
        public string $displayTable,
        public array $primaryKeyColumns,
        public array $columns,
        public array $foreignKeys,
        public array $incomingForeignKeys,
    ) {}

    public function findColumn(string $name): ?IntrospectedColumn
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }
}
