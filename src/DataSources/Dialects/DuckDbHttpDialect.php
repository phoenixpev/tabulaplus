<?php

declare(strict_types=1);

namespace Tabula\DataSources\Dialects;

use Tabula\Contracts\WarehouseDialect;
use Tabula\DataSources\WarehouseHttpDataSource;
use Tabula\Query\TableQueryContext;

/**
 * DuckDB HTTP proxy dialect using double-quote identifiers and $named parameter bindings.
 */
final readonly class DuckDbHttpDialect implements WarehouseDialect
{
    public function __construct(
        public string $endpointPath = '/query',
    ) {}

    public function name(): string
    {
        return 'duckdb_http';
    }

    public function endpoint(): string
    {
        return $this->endpointPath;
    }

    public function quoteIdentifier(string $identifier): string
    {
        $segments = explode('.', WarehouseHttpDataSource::assertValidIdentifier($identifier));

        return implode('.', array_map(
            static fn (string $segment): string => '"'.str_replace('"', '""', $segment).'"',
            $segments,
        ));
    }

    public function parameterPlaceholder(string $name): string
    {
        return '$'.$name;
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
            placeholder: fn (string $name, string $type): string => $this->parameterPlaceholder($name),
            countOnly: $countOnly,
        );

        $plainBindings = [];
        foreach ($built['bindings'] as $name => $entry) {
            $plainBindings[$name] = $entry['value'];
        }

        return [
            'query' => [],
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'secret_headers' => [],
            'body' => [
                'sql' => $built['sql'],
                'params' => $plainBindings,
            ],
            'sql' => $built['sql'],
            'bindings' => $plainBindings,
        ];
    }

    public function parseResponse(array $json): array
    {
        $rawRows = $json['rows'] ?? $json['data'] ?? [];
        $columns = isset($json['columns']) && is_array($json['columns']) ? array_values($json['columns']) : [];
        $rows = [];

        if (is_array($rawRows)) {
            foreach ($rawRows as $rawRow) {
                if (! is_array($rawRow)) {
                    continue;
                }

                if (array_is_list($rawRow) && $columns !== []) {
                    $assoc = [];
                    foreach ($columns as $index => $colName) {
                        $assoc[(string) $colName] = $rawRow[$index] ?? null;
                    }
                    $rows[] = $assoc;

                    continue;
                }

                $rows[] = $rawRow;
            }
        }

        $totalRaw = $json['total'] ?? null;
        $total = is_numeric($totalRaw) ? max(0, (int) $totalRaw) : null;

        return [
            'rows' => $rows,
            'total' => $total,
        ];
    }
}
