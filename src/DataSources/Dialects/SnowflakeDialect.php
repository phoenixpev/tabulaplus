<?php

declare(strict_types=1);

namespace Tabula\DataSources\Dialects;

use stdClass;
use Tabula\Contracts\WarehouseDialect;
use Tabula\DataSources\WarehouseHttpDataSource;
use Tabula\Query\TableQueryContext;

/**
 * Snowflake SQL REST API v2 dialect using double-quote identifiers and positional :1..:N bindings.
 */
final readonly class SnowflakeDialect implements WarehouseDialect
{
    public function __construct(
        public string $warehouse,
        public string $database,
        public string $schema,
    ) {}

    public function name(): string
    {
        return 'snowflake';
    }

    public function endpoint(): string
    {
        return '/api/v2/statements';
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
        return ':'.$name;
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

        [$rewrittenSql, $snowflakeBindings, $plainBindings] = $this->rewriteNamedBindingsToPositional(
            $built['sql'],
            $built['bindings'],
        );

        $body = [
            'statement' => $rewrittenSql,
            'warehouse' => $this->warehouse,
            'database' => $this->database,
            'schema' => $this->schema,
            'bindings' => $snowflakeBindings !== [] ? $snowflakeBindings : new stdClass,
        ];

        return [
            'query' => [],
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'secret_headers' => [],
            'body' => $body,
            'sql' => $rewrittenSql,
            'bindings' => $plainBindings,
        ];
    }

    public function parseResponse(array $json): array
    {
        $rowType = $json['resultSetMetaData']['rowType'] ?? [];
        $rawData = $json['data'] ?? [];
        $rows = [];

        if (is_array($rawData)) {
            foreach ($rawData as $rawRow) {
                if (! is_array($rawRow)) {
                    continue;
                }

                if (! array_is_list($rawRow)) {
                    $rows[] = $rawRow;

                    continue;
                }

                $assoc = [];
                if (is_array($rowType)) {
                    foreach ($rowType as $index => $meta) {
                        if (! is_array($meta) || ! isset($meta['name'])) {
                            continue;
                        }
                        $colName = (string) $meta['name'];
                        $colType = strtolower((string) ($meta['type'] ?? 'text'));
                        $assoc[$colName] = $this->coerceCellValue($rawRow[$index] ?? null, $colType);
                    }
                }

                $rows[] = $assoc;
            }
        }

        return [
            'rows' => $rows,
            'total' => null,
        ];
    }

    /**
     * Rewrite named :param placeholders (outside quoted strings/identifiers) to Snowflake SQL API v2
     * positional :1, :2, ... bindings.
     *
     * @param  array<string, array{value: mixed, type: string}>  $bindings
     * @return array{0: string, 1: array<string, array{type: string, value: string|null}>, 2: array<string, mixed>}
     */
    private function rewriteNamedBindingsToPositional(string $sql, array $bindings): array
    {
        $positional = [];
        $plain = [];
        $position = 1;
        $length = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $length) {
            $ch = $sql[$i];

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $out .= $ch;
                $i++;
                while ($i < $length) {
                    $cur = $sql[$i];
                    $out .= $cur;
                    if ($quote === "'" && $cur === '\\' && $i + 1 < $length) {
                        $out .= $sql[$i + 1];
                        $i += 2;

                        continue;
                    }
                    if ($cur === $quote) {
                        if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                            $out .= $sql[$i + 1];
                            $i += 2;

                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }

                continue;
            }

            if ($ch === ':' && $i + 1 < $length && preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($sql, $i + 1), $matches) === 1) {
                $name = $matches[0];
                $prev = $i > 0 ? $sql[$i - 1] : '';

                // Ignore Postgres-style cast "::type" and unknown names.
                if ($prev !== ':' && array_key_exists($name, $bindings)) {
                    $entry = $bindings[$name];
                    $posKey = (string) $position++;
                    $value = $entry['value'];
                    $positional[$posKey] = [
                        'type' => $this->mapSnowflakeType($entry['type']),
                        'value' => match (true) {
                            is_bool($value) => $value ? 'true' : 'false',
                            $value === null => null,
                            default => (string) $value,
                        },
                    ];
                    $plain[$posKey] = $value;
                    $out .= ':'.$posKey;
                    $i += 1 + strlen($name);

                    continue;
                }
            }

            $out .= $ch;
            $i++;
        }

        return [$out, $positional, $plain];
    }

    private function mapSnowflakeType(string $type): string
    {
        return match (strtolower($type)) {
            'int', 'integer', 'int64' => 'FIXED',
            'float', 'double', 'real', 'float64', 'number', 'numeric' => 'REAL',
            'bool', 'boolean' => 'BOOLEAN',
            default => 'TEXT',
        };
    }

    private function coerceCellValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'fixed' => is_numeric($value) && ! str_contains((string) $value, '.') ? (int) $value : $value,
            'real' => is_numeric($value) ? (float) $value : $value,
            'boolean' => is_bool($value) ? $value : strtolower((string) $value) === 'true',
            default => $value,
        };
    }
}
