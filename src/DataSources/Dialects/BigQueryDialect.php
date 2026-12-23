<?php

declare(strict_types=1);

namespace Tabula\DataSources\Dialects;

use InvalidArgumentException;
use Tabula\Contracts\WarehouseDialect;
use Tabula\DataSources\WarehouseHttpDataSource;
use Tabula\Query\TableQueryContext;

/**
 * Google BigQuery REST v2 dialect using backtick quoting and @named queryParameters.
 */
final readonly class BigQueryDialect implements WarehouseDialect
{
    public string $projectId;

    public function __construct(
        string $projectId,
        public ?string $location = null,
    ) {
        $trimmed = trim($projectId);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', $trimmed) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid BigQuery project ID [%s].', $projectId));
        }

        $this->projectId = $trimmed;
    }

    public function name(): string
    {
        return 'bigquery';
    }

    public function endpoint(): string
    {
        return sprintf('/bigquery/v2/projects/%s/queries', rawurlencode($this->projectId));
    }

    public function quoteIdentifier(string $identifier): string
    {
        $segments = explode('.', WarehouseHttpDataSource::assertValidIdentifier($identifier));

        return implode('.', array_map(
            static fn (string $segment): string => '`'.str_replace('`', '``', $segment).'`',
            $segments,
        ));
    }

    public function parameterPlaceholder(string $name): string
    {
        return '@'.$name;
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
            likeEscape: false,
        );

        $queryParameters = [];
        $plainBindings = [];

        foreach ($built['bindings'] as $name => $entry) {
            $value = $entry['value'];
            $bqType = $this->mapBigQueryType($entry['type']);
            $serialized = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => null,
                default => (string) $value,
            };

            $queryParameters[] = [
                'name' => $name,
                'parameterType' => ['type' => $bqType],
                'parameterValue' => ['value' => $serialized],
            ];
            $plainBindings[$name] = $value;
        }

        $body = [
            'query' => $built['sql'],
            'useLegacySql' => false,
            'parameterMode' => 'NAMED',
            'queryParameters' => $queryParameters,
        ];

        if ($this->location !== null && trim($this->location) !== '') {
            $body['location'] = trim($this->location);
        }

        return [
            'query' => [],
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'secret_headers' => [],
            'body' => $body,
            'sql' => $built['sql'],
            'bindings' => $plainBindings,
        ];
    }

    public function parseResponse(array $json): array
    {
        $fields = $json['schema']['fields'] ?? [];
        $rawRows = $json['rows'] ?? [];
        $rows = [];

        if (is_array($fields) && is_array($rawRows)) {
            foreach ($rawRows as $rawRow) {
                $cells = is_array($rawRow) ? ($rawRow['f'] ?? null) : null;
                if (! is_array($cells)) {
                    continue;
                }

                $assoc = [];
                foreach ($fields as $index => $field) {
                    if (! is_array($field) || ! isset($field['name'])) {
                        continue;
                    }
                    $fieldName = (string) $field['name'];
                    $fieldType = strtoupper((string) ($field['type'] ?? 'STRING'));
                    $cellValue = is_array($cells[$index] ?? null) ? ($cells[$index]['v'] ?? null) : null;
                    $assoc[$fieldName] = $this->coerceCellValue($cellValue, $fieldType);
                }

                $rows[] = $assoc;
            }
        }

        // BigQuery jobs.query totalRows reflects the query result size (bounded by LIMIT),
        // not the full dataset count. Only surface a total for countOnly (_tabula_total) queries.
        $total = null;
        if (
            count($rows) === 1
            && count($rows[0]) === 1
            && array_key_exists('_tabula_total', $rows[0])
            && is_numeric($rows[0]['_tabula_total'])
        ) {
            $total = max(0, (int) $rows[0]['_tabula_total']);
        }

        return [
            'rows' => $rows,
            'total' => $total,
        ];
    }

    private function mapBigQueryType(string $type): string
    {
        return match (strtolower($type)) {
            'int', 'integer', 'int64' => 'INT64',
            'float', 'double', 'real', 'float64', 'number', 'numeric' => 'FLOAT64',
            'bool', 'boolean' => 'BOOL',
            default => 'STRING',
        };
    }

    private function coerceCellValue(mixed $value, string $fieldType): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($fieldType) {
            'INTEGER', 'INT64' => is_numeric($value) ? (int) $value : $value,
            'FLOAT', 'FLOAT64', 'NUMERIC', 'BIGNUMERIC' => is_numeric($value) ? (float) $value : $value,
            'BOOLEAN', 'BOOL' => is_bool($value) ? $value : strtolower((string) $value) === 'true',
            default => $value,
        };
    }
}
