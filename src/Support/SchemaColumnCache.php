<?php

declare(strict_types=1);

namespace Tabula\Support;

use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Process-level cache of per-(connection, table) column nullability maps from schema introspection.
 *
 * @internal
 */
final class SchemaColumnCache
{
    /** @var array<string, array<string, array<string, bool>>> */
    private static array $cache = [];

    public static function isColumnNullable(ConnectionInterface $connection, string $table, string $column): bool
    {
        return self::nullable($connection, $table, $column) === true;
    }

    public static function nullable(ConnectionInterface $connection, string $table, string $column): ?bool
    {
        $columnName = self::normalizeColumnName($column);

        if ($columnName === '') {
            return null;
        }

        $columns = self::getNullableColumns($connection, $table);

        return array_key_exists($columnName, $columns) ? $columns[$columnName] : null;
    }

    /**
     * @return array<string, bool>
     */
    public static function getNullableColumns(ConnectionInterface $connection, string $table): array
    {
        $tableRef = self::normalizeTableName($table);

        if ($tableRef === '') {
            return [];
        }

        $connectionKey = self::connectionKey($connection);

        if (isset(self::$cache[$connectionKey][$tableRef])) {
            return self::$cache[$connectionKey][$tableRef];
        }

        if (! method_exists($connection, 'getSchemaBuilder')) {
            return [];
        }

        try {
            $columns = $connection->getSchemaBuilder()->getColumns($tableRef);
        } catch (Throwable) {
            return [];
        }

        if (! is_array($columns) || $columns === []) {
            return [];
        }

        /** @var array<string, bool> $columnMap */
        $columnMap = [];

        foreach ($columns as $col) {
            if (! is_array($col)) {
                continue;
            }

            $name = $col['name'] ?? null;

            if (is_string($name) && $name !== '') {
                $columnMap[strtolower($name)] = (bool) ($col['nullable'] ?? false);
            }
        }

        if ($columnMap === []) {
            return [];
        }

        self::$cache[$connectionKey][$tableRef] = $columnMap;

        return $columnMap;
    }

    public static function clear(): void
    {
        self::$cache = [];
    }

    private static function normalizeTableName(string $table): string
    {
        $clean = str_replace(['"', '`', '[', ']'], '', $table);
        $parts = array_values(array_filter(
            array_map('trim', explode('.', $clean)),
            static fn (string $part): bool => $part !== '',
        ));

        if ($parts === []) {
            return '';
        }

        if (count($parts) > 2) {
            $parts = array_slice($parts, -2);
        }

        return implode('.', $parts);
    }

    private static function normalizeColumnName(string $column): string
    {
        $clean = str_replace(['"', '`', '[', ']'], '', $column);
        $parts = array_values(array_filter(
            array_map('trim', explode('.', $clean)),
            static fn (string $part): bool => $part !== '',
        ));

        if ($parts === []) {
            return '';
        }

        return strtolower((string) end($parts));
    }

    private static function connectionKey(ConnectionInterface $connection): string
    {
        return implode('|', [
            (string) spl_object_id($connection),
            method_exists($connection, 'getName') ? (string) ($connection->getName() ?? '') : '',
            method_exists($connection, 'getDriverName') ? (string) $connection->getDriverName() : '',
            method_exists($connection, 'getDatabaseName') ? (string) $connection->getDatabaseName() : '',
            method_exists($connection, 'getTablePrefix') ? (string) $connection->getTablePrefix() : '',
        ]);
    }
}
