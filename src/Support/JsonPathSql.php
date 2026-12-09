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
     * Qualify and wrap a base column name using the query builder's SQL grammar without requiring an Eloquent model.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function wrapColumn(EloquentBuilder|QueryBuilder $query, string $column): string
    {
        if ($query instanceof EloquentBuilder) {
            $grammar = $query->getQuery()->getGrammar();
            $qualified = $query->getModel()->qualifyColumn($column);
        } else {
            $grammar = $query->getGrammar();
            $qualified = self::qualifyColumnForQueryBuilder($query, $column);
        }

        return $grammar->wrap($qualified);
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
        $wrapped = self::wrapColumn($query, $column);

        return self::compileForDriver($driver, $wrapped, $path, $cast);
    }

    /**
     * Apply a driver-portable case-insensitive JSON text substring filter without requiring an Eloquent model.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function applyTextLike(EloquentBuilder|QueryBuilder $query, string $jsonPath, string $needle): void
    {
        if ($needle === '') {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle);
        $expr = self::extract($query, $jsonPath);
        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $query->whereRaw("{$expr} ILIKE ? ESCAPE '\\'", ["%{$escaped}%"]);

            return;
        }

        $query->whereRaw(
            "LOWER({$expr}) LIKE ? ESCAPE '\\'",
            ['%'.mb_strtolower($escaped, 'UTF-8').'%'],
        );
    }

    /**
     * Apply a driver-aware JSON array containment filter without requiring an Eloquent model.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array<int|string, mixed>  $values
     */
    public static function applyArrayContainment(EloquentBuilder|QueryBuilder $query, string $jsonPath, array $values): void
    {
        $normalized = array_values(array_filter(
            array_map(static fn (mixed $item): ?string => ScalarNormalizer::toNullableString($item), $values),
            static fn (?string $item): bool => $item !== null && $item !== '',
        ));

        if ($normalized === []) {
            return;
        }

        [$baseCol, $segments] = self::parse($jsonPath);
        $driver = $query->getConnection()->getDriverName();
        $wrappedCol = self::wrapColumn($query, $baseCol);

        if ($driver === 'pgsql') {
            $pathSql = count($segments) === 1
                ? "({$wrappedCol}::jsonb -> '{$segments[0]}')"
                : "({$wrappedCol}::jsonb #> '{".implode(',', $segments)."}')";
            $placeholders = implode(', ', array_fill(0, count($normalized), '?'));

            $query->whereRaw(
                "CASE WHEN jsonb_typeof({$pathSql}) = 'array' THEN EXISTS (SELECT 1 FROM jsonb_array_elements_text({$pathSql}) AS _tabula_elem(val) WHERE _tabula_elem.val IN ({$placeholders})) ELSE FALSE END",
                $normalized,
            );

            return;
        }

        $pointer = '$.'.implode('.', $segments);

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $query->where(static function (EloquentBuilder|QueryBuilder $nested) use ($wrappedCol, $pointer, $normalized): void {
                foreach ($normalized as $idx => $val) {
                    $method = $idx === 0 ? 'whereRaw' : 'orWhereRaw';
                    $nested->{$method}(
                        "CASE WHEN JSON_VALID({$wrappedCol}) = 1 AND JSON_TYPE(JSON_EXTRACT({$wrappedCol}, '{$pointer}')) = 'ARRAY' THEN JSON_CONTAINS(JSON_EXTRACT({$wrappedCol}, '{$pointer}'), JSON_QUOTE(?)) ELSE 0 END = 1",
                        [$val],
                    );
                }
            });

            return;
        }

        $placeholders = implode(', ', array_fill(0, count($normalized), '?'));
        $query->whereRaw(
            "CASE WHEN json_valid({$wrappedCol}) = 1 AND json_type({$wrappedCol}, '{$pointer}') = 'array' THEN EXISTS (SELECT 1 FROM json_each({$wrappedCol}, '{$pointer}') WHERE value IN ({$placeholders})) ELSE 0 END = 1",
            $normalized,
        );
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
