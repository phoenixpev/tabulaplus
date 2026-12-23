<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Query\TableQueryContext;
use Tabula\Sorting\SortClause;

/**
 * Translates validated read-only SQL templates, allowlisted filters/sorts/search,
 * pagination, and JSON responses for HTTP-accessible analytical warehouses.
 */
interface WarehouseDialect
{
    public function name(): string;

    /**
     * Endpoint path appended to the warehouse base URL.
     */
    public function endpoint(): string;

    /**
     * Quote a pre-validated SQL column identifier using dialect-specific rules.
     */
    public function quoteIdentifier(string $identifier): string;

    /**
     * Format a named parameter placeholder inside generated SQL.
     */
    public function parameterPlaceholder(string $name): string;

    /**
     * Build a parameterized HTTP request specification for a warehouse query.
     *
     * Implementations must NEVER interpolate raw user-supplied filter or search values into SQL.
     *
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     * @param  list<SortClause>  $sorts
     * @param  list<string>  $searchColumns
     * @param  array<string, mixed>  $staticBindings
     * @return array{
     *     query: array<string, mixed>,
     *     headers: array<string, string>,
     *     secret_headers: list<string>,
     *     body: array<string, mixed>|null,
     *     sql: string,
     *     bindings: array<string, mixed>,
     * }
     */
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
    ): array;

    /**
     * Extract normalized associative rows and optional total count from a decoded JSON response.
     *
     * @param  array<string, mixed>  $json
     * @return array{rows: list<array<string, mixed>>, total: int|null}
     */
    public function parseResponse(array $json): array;
}
