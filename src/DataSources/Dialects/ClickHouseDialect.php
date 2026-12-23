<?php

declare(strict_types=1);

namespace Tabula\DataSources\Dialects;

use Tabula\Contracts\WarehouseDialect;
use Tabula\DataSources\WarehouseHttpDataSource;
use Tabula\Query\TableQueryContext;

/**
 * ClickHouse HTTP interface dialect using backtick quoting and {name:Type} / param_{name} bindings.
 */
final readonly class ClickHouseDialect implements WarehouseDialect
{
    public function __construct(
        public ?string $database = null,
    ) {}

    public function name(): string
    {
        return 'clickhouse';
    }

    public function endpoint(): string
    {
        return '/';
    }

    public function quoteIdentifier(string $identifier): string
    {
        $segments = explode('.', WarehouseHttpDataSource::assertValidIdentifier($identifier));

        return implode('.', array_map(
            static fn (string $segment): string => '`'.str_replace('`', '``', $segment).'`',
            $segments,
        ));
    }

    public function parameterPlaceholder(string $name, string $type = 'String'): string
    {
        return sprintf('{%s:%s}', $name, $this->mapClickHouseType($type));
    }

    public function buildRequest(
        string $baseSql,
        array $filters,
        array $sorts,
        ?string $searchTerm,
        array $searchColumns,
        ?int $limit,
        ?int $offset,
        array $staticBindings,
        TableQueryContext $context,
        bool $countOnly = false,
    ): array {
        $built = WarehouseHttpDataSource::buildParameterizedQuery(
            baseSql: $baseSql,
            filters: $filters,
            sorts: $sorts,
            searchTerm: $searchTerm,
            searchColumns: $searchColumns,
            limit: $limit,
            offset: $offset,
            staticBindings: $staticBindings,
            quoteIdentifier: fn (string $id): string => $this->quoteIdentifier($id),
            placeholder: fn (string $name, string $type): string => $this->parameterPlaceholder($name, $type),
            countOnly: $countOnly,
        );

        $sql = $built['sql'];
        if (preg_match('/\bFORMAT\s+[A-Za-z0-9_]+\s*$/i', $sql) !== 1) {
            $sql .= ' FORMAT JSON';
        }

        $query = [
            'default_format' => 'JSON',
            'query' => $sql,
        ];

        if ($this->database !== null && trim($this->database) !== '') {
            $query['database'] = trim($this->database);
        }

        $plainBindings = [];
        foreach ($built['bindings'] as $name => $entry) {
            $value = $entry['value'];
            $serialized = match (true) {
                is_bool($value) => $value ? '1' : '0',
                default => (string) $value,
            };
            $query["param_{$name}"] = $serialized;
            $plainBindings[$name] = $value;
        }

        return [
            'query' => $query,
            'headers' => ['Accept' => 'application/json'],
            'secret_headers' => [],
            'body' => null,
            'sql' => $sql,
            'bindings' => $plainBindings,
        ];
    }

    public function parseResponse(array $json): array
    {
        $rawRows = $json['data'] ?? [];
        $rows = [];

        if (is_array($rawRows)) {
            foreach ($rawRows as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        }

        $totalRaw = $json['rows_before_limit_at_least'] ?? null;
        $total = is_numeric($totalRaw) ? max(0, (int) $totalRaw) : null;

        return [
            'rows' => $rows,
            'total' => $total,
        ];
    }

    private function mapClickHouseType(string $type): string
    {
        return match (strtolower($type)) {
            'int', 'integer', 'int64' => 'Int64',
            'float', 'double', 'real', 'float64', 'number', 'numeric' => 'Float64',
            'bool', 'boolean' => 'Bool',
            default => 'String',
        };
    }
}
