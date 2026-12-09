<?php

declare(strict_types=1);

namespace Tabula\Console\Generator;

use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tabula\Console\Generator\Data\IncomingForeignKey;
use Tabula\Console\Generator\Data\IntrospectedColumn;
use Tabula\Console\Generator\Data\IntrospectedForeignKey;
use Tabula\Console\Generator\Data\TableSchemaSnapshot;

/**
 * Cross-driver native Laravel Schema introspector (SQLite, MySQL/MariaDB, PostgreSQL) with zero Doctrine DBAL.
 *
 * @internal
 */
final class TableSchemaIntrospector
{
    private const int MAX_INCOMING_FK_TABLES = 100;

    private const string IDENTIFIER_REGEX = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/';

    public function introspect(string $table, ?string $connection = null, bool $includeIncomingFks = false): TableSchemaSnapshot
    {
        $connName = $this->validateConnection($connection);
        $conn = DB::connection($connName);
        $schema = $conn->getSchemaBuilder();
        $driver = (string) $conn->getDriverName();
        $prefix = (string) $conn->getTablePrefix();

        $validatedTable = $this->validateTableIdentifier($table);
        $resolvedTable = $this->resolveUnprefixedTableName($schema, $validatedTable, $prefix);

        if (! $schema->hasTable($resolvedTable)) {
            $connectionLabel = $connName ?? (string) config('database.default', 'default');

            throw new InvalidArgumentException("Table [{$validatedTable}] does not exist on connection [{$connectionLabel}].");
        }

        $displayTable = $this->stripPublicSchema($resolvedTable, $driver);

        /** @var list<array<string, mixed>> $rawColumns */
        $rawColumns = $schema->getColumns($resolvedTable);
        /** @var list<array<string, mixed>> $rawIndexes */
        $rawIndexes = $schema->getIndexes($resolvedTable);
        /** @var list<array<string, mixed>> $rawForeignKeys */
        $rawForeignKeys = $schema->getForeignKeys($resolvedTable);

        $leadingIndexedCols = [];
        $uniqueCols = [];
        $primaryKeyColumns = [];

        foreach ($rawIndexes as $index) {
            if (! is_array($index)) {
                continue;
            }

            $cols = array_values(array_map('strval', (array) ($index['columns'] ?? [])));

            if ($cols === []) {
                continue;
            }

            $leadingIndexedCols[$cols[0]] = true;

            $isPrimary = (bool) ($index['primary'] ?? false);
            $isUnique = (bool) ($index['unique'] ?? false);

            if ($isPrimary && $primaryKeyColumns === []) {
                $primaryKeyColumns = $cols;
            }

            if (count($cols) === 1 && ($isPrimary || $isUnique)) {
                $uniqueCols[$cols[0]] = true;
            }
        }

        if ($primaryKeyColumns === []) {
            foreach ($rawColumns as $col) {
                if (is_array($col) && (bool) ($col['auto_increment'] ?? false) && isset($col['name'])) {
                    $primaryKeyColumns[] = (string) $col['name'];
                }
            }
        }

        if ($primaryKeyColumns === []) {
            foreach ($rawColumns as $col) {
                if (is_array($col) && ($col['name'] ?? null) === 'id') {
                    $primaryKeyColumns = ['id'];

                    break;
                }
            }
        }

        if (count($primaryKeyColumns) === 1) {
            $leadingIndexedCols[$primaryKeyColumns[0]] = true;
            $uniqueCols[$primaryKeyColumns[0]] = true;
        }

        $columns = [];

        foreach ($rawColumns as $rawColumn) {
            if (! is_array($rawColumn) || ! isset($rawColumn['name'])) {
                continue;
            }

            $colName = (string) $rawColumn['name'];
            $columns[] = $this->normalizeColumn(
                $rawColumn,
                isset($leadingIndexedCols[$colName]),
                isset($uniqueCols[$colName]),
            );
        }

        $foreignKeys = [];

        foreach ($rawForeignKeys as $rawFk) {
            if (! is_array($rawFk)) {
                continue;
            }

            $fkCols = array_values(array_map('strval', (array) ($rawFk['columns'] ?? [])));
            $foreignCols = array_values(array_map('strval', (array) ($rawFk['foreign_columns'] ?? [])));
            $rawForeignTable = (string) ($rawFk['foreign_table'] ?? '');
            $foreignSchema = isset($rawFk['foreign_schema']) && is_string($rawFk['foreign_schema'])
                ? $rawFk['foreign_schema']
                : null;

            $foreignTable = $this->normalizeCatalogTableName($rawForeignTable, $foreignSchema, $prefix, $driver);

            $foreignKeys[] = new IntrospectedForeignKey(
                name: isset($rawFk['name']) && is_string($rawFk['name']) ? $rawFk['name'] : null,
                columns: $fkCols,
                foreignTable: $foreignTable,
                foreignColumns: $foreignCols,
                isSimpleSingleColumn: count($fkCols) === 1 && count($foreignCols) === 1,
            );
        }

        $incomingForeignKeys = $includeIncomingFks
            ? $this->scanIncomingForeignKeys($schema, $resolvedTable, $prefix, $driver)
            : [];

        return new TableSchemaSnapshot(
            connection: $connName,
            driver: $driver,
            table: $resolvedTable,
            displayTable: $displayTable,
            primaryKeyColumns: $primaryKeyColumns,
            columns: $columns,
            foreignKeys: $foreignKeys,
            incomingForeignKeys: $incomingForeignKeys,
        );
    }

    public function tableExists(string $table, ?string $connection = null): bool
    {
        $connName = $this->validateConnection($connection);
        $validatedTable = $this->validateTableIdentifier($table);
        $conn = DB::connection($connName);
        $schema = $conn->getSchemaBuilder();
        $prefix = (string) $conn->getTablePrefix();
        $resolved = $this->resolveUnprefixedTableName($schema, $validatedTable, $prefix);

        return $schema->hasTable($resolved);
    }

    /**
     * @return list<string>
     */
    public function listTableNames(?string $connection = null): array
    {
        $connName = $this->validateConnection($connection);
        $conn = DB::connection($connName);
        $schema = $conn->getSchemaBuilder();
        $driver = (string) $conn->getDriverName();
        $prefix = (string) $conn->getTablePrefix();

        $names = [];

        foreach ($schema->getTables() as $entry) {
            if (! is_array($entry) || ! isset($entry['name'])) {
                continue;
            }

            $tableName = (string) $entry['name'];
            $tableSchema = isset($entry['schema']) && is_string($entry['schema']) ? $entry['schema'] : null;
            $names[] = $this->normalizeCatalogTableName($tableName, $tableSchema, $prefix, $driver);
        }

        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    public function exceedsRowThreshold(string $table, int $threshold, ?string $connection = null): bool
    {
        $connName = $this->validateConnection($connection);
        $validatedTable = $this->validateTableIdentifier($table);
        $conn = DB::connection($connName);
        $prefix = (string) $conn->getTablePrefix();
        $resolvedTable = $this->resolveUnprefixedTableName($conn->getSchemaBuilder(), $validatedTable, $prefix);
        $safeThreshold = max(0, $threshold);

        return $conn->table($resolvedTable)
            ->selectRaw('1')
            ->limit($safeThreshold + 1)
            ->get()
            ->count() > $safeThreshold;
    }

    /**
     * @param  array<string, mixed>  $rawColumn
     */
    public function normalizeColumn(array $rawColumn, bool $isLeadingIndexed = false, bool $isUnique = false): IntrospectedColumn
    {
        $name = (string) ($rawColumn['name'] ?? '');
        $rawType = trim((string) ($rawColumn['type'] ?? $rawColumn['type_name'] ?? ''));
        $rawTypeName = strtolower(trim((string) ($rawColumn['type_name'] ?? '')));
        $rawTypeLower = strtolower($rawType);

        $decimalScale = $this->parseDecimalScale($rawType);
        $sqlEnumValues = ($rawTypeName === 'enum' || str_starts_with($rawTypeLower, 'enum('))
            ? $this->parseSqlEnumValues($rawType)
            : [];

        $typeName = $this->normalizeBaseType($rawTypeLower, $rawTypeName);

        return new IntrospectedColumn(
            name: $name,
            rawType: $rawType,
            typeName: $typeName,
            nullable: (bool) ($rawColumn['nullable'] ?? false),
            autoIncrement: (bool) ($rawColumn['auto_increment'] ?? false),
            default: $rawColumn['default'] ?? null,
            decimalScale: $decimalScale,
            sqlEnumValues: $sqlEnumValues,
            isLeadingIndexed: $isLeadingIndexed,
            isUnique: $isUnique,
        );
    }

    public function validateConnection(?string $connection): ?string
    {
        if ($connection === null || trim($connection) === '') {
            return null;
        }

        $trimmed = trim($connection);
        $configured = array_keys((array) config('database.connections', []));

        if (! in_array($trimmed, $configured, true)) {
            throw new InvalidArgumentException("Database connection [{$trimmed}] is not configured.");
        }

        return $trimmed;
    }

    public function validateTableIdentifier(string $table): string
    {
        $trimmed = trim($table);

        if ($trimmed === '' || preg_match(self::IDENTIFIER_REGEX, $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid SQL table identifier [{$table}].");
        }

        return $trimmed;
    }

    private function resolveUnprefixedTableName(SchemaBuilder $schema, string $table, string $prefix): string
    {
        if ($schema->hasTable($table)) {
            return $table;
        }

        if ($prefix === '') {
            return $table;
        }

        $segments = explode('.', $table, 2);

        if (count($segments) === 2 && str_starts_with($segments[1], $prefix)) {
            $candidate = $segments[0].'.'.substr($segments[1], strlen($prefix));

            if ($schema->hasTable($candidate)) {
                return $candidate;
            }
        } elseif (count($segments) === 1 && str_starts_with($segments[0], $prefix)) {
            $candidate = substr($segments[0], strlen($prefix));

            if ($schema->hasTable($candidate)) {
                return $candidate;
            }
        }

        return $table;
    }

    private function stripPublicSchema(string $table, string $driver): string
    {
        if ($driver === 'pgsql' && str_starts_with(strtolower($table), 'public.')) {
            return substr($table, 7);
        }

        return $table;
    }

    private function normalizeCatalogTableName(
        string $rawName,
        ?string $schemaName,
        string $prefix,
        string $driver,
    ): string {
        $unprefixed = ($prefix !== '' && str_starts_with($rawName, $prefix))
            ? substr($rawName, strlen($prefix))
            : $rawName;

        if ($driver === 'pgsql' && $schemaName !== null && $schemaName !== '' && strtolower($schemaName) !== 'public') {
            return "{$schemaName}.{$unprefixed}";
        }

        return $unprefixed;
    }

    /**
     * @return list<IncomingForeignKey>
     */
    private function scanIncomingForeignKeys(
        SchemaBuilder $schema,
        string $targetTable,
        string $prefix,
        string $driver,
    ): array {
        $tables = array_slice($schema->getTables(), 0, self::MAX_INCOMING_FK_TABLES);
        $targetComparable = $this->stripPublicSchema($targetTable, $driver);
        $incoming = [];

        foreach ($tables as $entry) {
            if (! is_array($entry) || ! isset($entry['name'])) {
                continue;
            }

            $entrySchema = isset($entry['schema']) && is_string($entry['schema']) ? $entry['schema'] : null;
            $candidateTable = $this->normalizeCatalogTableName((string) $entry['name'], $entrySchema, $prefix, $driver);

            foreach ($schema->getForeignKeys($candidateTable) as $fk) {
                if (! is_array($fk)) {
                    continue;
                }

                $fkCols = array_values(array_map('strval', (array) ($fk['columns'] ?? [])));
                $foreignCols = array_values(array_map('strval', (array) ($fk['foreign_columns'] ?? [])));

                if (count($fkCols) !== 1 || count($foreignCols) !== 1) {
                    continue;
                }

                $foreignSchema = isset($fk['foreign_schema']) && is_string($fk['foreign_schema'])
                    ? $fk['foreign_schema']
                    : null;
                $foreignTable = $this->normalizeCatalogTableName(
                    (string) ($fk['foreign_table'] ?? ''),
                    $foreignSchema,
                    $prefix,
                    $driver,
                );

                if ($foreignTable === $targetTable || $this->stripPublicSchema($foreignTable, $driver) === $targetComparable) {
                    $incoming[] = new IncomingForeignKey(
                        name: isset($fk['name']) && is_string($fk['name']) ? $fk['name'] : null,
                        localTable: $candidateTable,
                        localColumn: $fkCols[0],
                        foreignColumn: $foreignCols[0],
                    );
                }
            }
        }

        return $incoming;
    }

    private function parseDecimalScale(string $rawType): ?int
    {
        if (preg_match('/^(?:decimal|numeric|dec|fixed)\s*\(\s*\d+\s*,\s*(\d+)\s*\)/i', $rawType, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseSqlEnumValues(string $rawType): array
    {
        if (preg_match('/^enum\s*\((.*)\)\s*$/is', $rawType, $outer) !== 1) {
            return [];
        }

        if (preg_match_all("/'((?:[^'\\\\]|\\\\.|'')*)'/", $outer[1], $matches) === false) {
            return [];
        }

        $values = [];

        foreach ($matches[1] as $raw) {
            $values[] = str_replace(["''", "\\'", '\\\\'], ["'", "'", '\\'], $raw);
        }

        return array_values($values);
    }

    private function normalizeBaseType(string $rawTypeLower, string $rawTypeName): string
    {
        if ($rawTypeLower === 'tinyint(1)' || $rawTypeLower === 'bit(1)' || in_array($rawTypeName, ['boolean', 'bool'], true)) {
            return 'boolean';
        }

        if ($rawTypeName === 'enum' || str_starts_with($rawTypeLower, 'enum(')) {
            return 'enum';
        }

        if ($rawTypeName === 'jsonb') {
            return 'jsonb';
        }

        if ($rawTypeName === 'json') {
            return 'json';
        }

        if (in_array($rawTypeName, ['blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea', 'binary', 'varbinary'], true)) {
            return 'blob';
        }

        if ($rawTypeName === 'date') {
            return 'date';
        }

        if (in_array($rawTypeName, [
            'datetime',
            'datetimetz',
            'timestamp',
            'timestamptz',
            'timestamp with time zone',
            'timestamp without time zone',
        ], true) || str_starts_with($rawTypeLower, 'timestamp') || str_starts_with($rawTypeLower, 'datetime')) {
            return 'datetime';
        }

        if (in_array($rawTypeName, ['decimal', 'numeric', 'dec', 'fixed', 'float', 'double', 'real', 'float4', 'float8', 'money'], true)
            || preg_match('/^(?:decimal|numeric|dec|fixed)\b/', $rawTypeLower) === 1) {
            return 'decimal';
        }

        if (in_array($rawTypeName, [
            'integer',
            'int',
            'int2',
            'int4',
            'int8',
            'bigint',
            'smallint',
            'mediumint',
            'tinyint',
            'serial',
            'bigserial',
            'smallserial',
        ], true)) {
            return 'integer';
        }

        if ($rawTypeName === 'uuid') {
            return 'uuid';
        }

        if ($rawTypeName === 'ulid') {
            return 'ulid';
        }

        if (in_array($rawTypeName, ['text', 'mediumtext', 'longtext', 'tinytext', 'clob'], true)) {
            return 'text';
        }

        return 'varchar';
    }
}
