<?php

declare(strict_types=1);

namespace Tabula\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;

/**
 * Translates strictly allowlisted PHP JSON paths (e.g. "metadata->priority_tier") into driver-aware SQL expressions.
 */
final class JsonPathSql
{
    public static function isJsonPath(string $path): bool
    {
        return str_contains($path, '->');
    }

    public static function validate(string $path): void
    {
        self::parse($path);
    }

    /**
     * Validate and parse a JSON path into base column name and ordered JSON object key segments.
     *
     * @return array{0: string, 1: non-empty-list<string>}
     */
    public static function parse(string $path): array
    {
        $normalized = str_contains($path, '->') ? $path : str_replace('.', '->', $path);
        $parts = explode('->', $normalized);

        if (count($parts) < 2) {
            throw new InvalidArgumentException("Invalid JSON path [{$path}]. Expected format like 'metadata->key'.");
        }

        $column = array_shift($parts);

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
            throw new InvalidArgumentException("Unsafe JSON base column [{$column}] in path [{$path}].");
        }

        $segments = [];

        foreach ($parts as $segment) {
            if (preg_match('/^[A-Za-z0-9_]+$/', $segment) !== 1) {
                throw new InvalidArgumentException("Unsafe JSON path segment [{$segment}] in path [{$path}].");
            }

            $segments[] = $segment;
        }

        return [$column, $segments];
    }

    /**
     * Generate a driver-aware SQL expression extracting the JSON path as scalar text, numeric, boolean, or timestamp value.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function extract(EloquentBuilder|QueryBuilder $query, string $path, ?string $cast = null): string
    {
        [$column] = self::parse($path);
        $driver = $query->getConnection()->getDriverName();

        if ($query instanceof EloquentBuilder) {
            $grammar = $query->getQuery()->getGrammar();
            $qualified = $query->getModel()->qualifyColumn($column);
        } else {
            $grammar = $query->getGrammar();
            $qualified = self::qualifyColumnForQueryBuilder($query, $column);
        }

        $wrapped = $grammar->wrap($qualified);

        return self::compileForDriver($driver, $wrapped, $path, $cast);
    }

    /**
     * Compile a driver-specific JSON path extraction SQL expression for an already-wrapped column.
     */
    public static function compileForDriver(string $driver, string $wrappedColumn, string $path, ?string $cast = null): string
    {
        [, $segments] = self::parse($path);

        if ($driver === 'pgsql') {
            $expr = count($segments) === 1
                ? "({$wrappedColumn}->>'{$segments[0]}')"
                : "({$wrappedColumn}#>>'{".implode(',', $segments)."}')";

            if ($cast === 'numeric') {
                return "({$expr})::numeric";
            }

            if ($cast === 'boolean') {
                return "({$expr})::boolean";
            }

            if ($cast === 'timestamp') {
                return "({$expr})::timestamp";
            }

            return $expr;
        }

        $jsonPointer = '$.'.implode('.', $segments);

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $expr = "JSON_UNQUOTE(JSON_EXTRACT({$wrappedColumn}, '{$jsonPointer}'))";

            if ($cast === 'numeric') {
                return "CAST({$expr} AS DECIMAL(20,6))";
            }

            if ($cast === 'boolean') {
                return "CASE WHEN LOWER({$expr}) IN ('true', '1') THEN 1 WHEN LOWER({$expr}) IN ('false', '0') THEN 0 ELSE NULL END";
            }

            return $expr;
        }

        $expr = "json_extract({$wrappedColumn}, '{$jsonPointer}')";

        if ($cast === 'numeric') {
            return "CAST({$expr} AS REAL)";
        }

        if ($cast === 'boolean') {
            return "json_extract({$wrappedColumn}, '{$jsonPointer}')";
        }

        return $expr;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function expression(EloquentBuilder|QueryBuilder $query, string $path, ?string $cast = null): Expression
    {
        return new Expression(self::extract($query, $path, $cast));
    }

    private static function qualifyColumnForQueryBuilder(QueryBuilder $query, string $column): string
    {
        $from = $query->from;

        if (! is_string($from)) {
            return $column;
        }

        $trimmed = trim($from);

        if ($trimmed === '') {
            return $column;
        }

        if (preg_match('/\s+as\s+([A-Za-z_][A-Za-z0-9_]*)\s*$/i', $trimmed, $matches) === 1) {
            return "{$matches[1]}.{$column}";
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*\s+([A-Za-z_][A-Za-z0-9_]*)$/', $trimmed, $matches) === 1) {
            return "{$matches[1]}.{$column}";
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $trimmed) === 1) {
            return "{$trimmed}.{$column}";
        }

        return $column;
    }

    /**
     * Normalize a PHP JSON path into Laravel's dot/arrow attribute string used by Eloquent fillJsonAttribute.
     */
    public static function toEloquentAttribute(string $path): string
    {
        [$column, $segments] = self::parse($path);

        return $column.'->'.implode('->', $segments);
    }
}
