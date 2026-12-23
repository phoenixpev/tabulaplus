<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Closure;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use SensitiveParameter;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\DnsResolver;
use Tabula\Contracts\WarehouseDialect;
use Tabula\DataSources\Dialects\BigQueryDialect;
use Tabula\DataSources\Dialects\ClickHouseDialect;
use Tabula\DataSources\Dialects\DuckDbHttpDialect;
use Tabula\DataSources\Dialects\SnowflakeDialect;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TableQueryContext;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Sorting\SortClause;

/**
 * Analytical HTTP warehouse DataSource supporting ClickHouse, BigQuery, Snowflake, and DuckDB HTTP.
 *
 * Enforces read-only SQL template validation (rejecting DDL/DML, multi-statement semicolons, and
 * SQL comments), strict identifier allowlists, and parameterized bindings with zero raw user SQL
 * interpolation. Delegates all HTTP transport, SSRF guards, redirects, retries, byte caps, and
 * caching to an internal HttpApiDataSource without mutating shared state across requests.
 *
 * @template TRow of mixed = array<string, mixed>
 *
 * @implements DataSource<TRow>
 */
class WarehouseHttpDataSource implements DataSource
{
    /** @var list<string> */
    private const ALLOWED_OPERATORS = [
        '=', '!=', '<>', '<', '<=', '>', '>=',
        'in', 'not_in', 'like', 'ilike', 'between',
        'is_null', 'is_not_null',
    ];

    /** @var list<string> */
    private const DEFAULT_OPERATORS = [
        '=', '!=', 'in', 'not_in', '<', '<=', '>', '>=', 'between',
    ];

    /** @var list<string> */
    private const FORBIDDEN_SQL_KEYWORDS = [
        'INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'TRUNCATE', 'CREATE',
        'GRANT', 'REVOKE', 'MERGE', 'CALL', 'EXEC', 'EXECUTE', 'COPY',
        'ATTACH', 'DETACH', 'OPTIMIZE', 'PRAGMA', 'SYSTEM', 'KILL',
        'INTO', 'OUTFILE', 'DUMPFILE',
    ];

    protected readonly string $validatedSqlTemplate;

    protected readonly HttpApiDataSource $http;

    /** @var array<string, array{column: string, type: string, operators: list<string>}> */
    protected array $filterAllowlist = [];

    /** @var array<string, string> */
    protected array $sortAllowlist = [];

    /** @var list<string> */
    protected array $searchableColumnsList = [];

    /** @var array<string, mixed>|Closure */
    protected array|Closure $staticBindingsValue = [];

    protected string $keyColumn = 'id';

    protected string $keyColumnType = 'string';

    protected ?Closure $rowMapperCallback = null;

    protected ?Closure $findRowCallback = null;

    protected int $maxCursorPages = 50;

    protected int $maxCursorRows = 10000;

    protected ?Closure $summarizeCallback = null;

    protected ?Closure $groupCountsCallback = null;

    protected ?Closure $tabCountsCallback = null;

    protected ?Closure $chartSeriesCallback = null;

    protected ?Closure $distinctOptionsCallback = null;

    public function __construct(
        string $baseUrl,
        protected readonly WarehouseDialect $dialect,
        string $sqlTemplate,
        ?OutboundUrlGuard $urlGuard = null,
    ) {
        $this->validatedSqlTemplate = self::validateSqlTemplate($sqlTemplate);
        $this->http = HttpApiDataSource::make($baseUrl, $urlGuard);
    }

    public static function make(
        string $baseUrl,
        WarehouseDialect $dialect,
        string $sqlTemplate,
        ?OutboundUrlGuard $urlGuard = null,
    ): static {
        return new static($baseUrl, $dialect, $sqlTemplate, $urlGuard);
    }

    public static function clickHouse(
        string $baseUrl,
        string $sqlTemplate,
        ?string $database = null,
        ?OutboundUrlGuard $urlGuard = null,
    ): static {
        return new static($baseUrl, new ClickHouseDialect($database), $sqlTemplate, $urlGuard);
    }

    public static function bigQuery(
        string $projectId,
        string $sqlTemplate,
        ?string $location = null,
        ?OutboundUrlGuard $urlGuard = null,
    ): static {
        return new static(
            'https://bigquery.googleapis.com',
            new BigQueryDialect($projectId, $location),
            $sqlTemplate,
            $urlGuard,
        );
    }

    public static function snowflake(
        string $accountUrl,
        string $sqlTemplate,
        string $warehouse,
        string $database,
        string $schema,
        ?OutboundUrlGuard $urlGuard = null,
    ): static {
        return new static(
            $accountUrl,
            new SnowflakeDialect($warehouse, $database, $schema),
            $sqlTemplate,
            $urlGuard,
        );
    }

    public static function duckDbHttp(
        string $baseUrl,
        string $sqlTemplate,
        ?OutboundUrlGuard $urlGuard = null,
    ): static {
        return new static($baseUrl, new DuckDbHttpDialect, $sqlTemplate, $urlGuard);
    }

    /**
     * Validate that a server-declared SQL template is a single read-only SELECT/WITH statement
     * containing no SQL comments, no multi-statement semicolons, and no DDL/DML keywords.
     */
    public static function validateSqlTemplate(string $sql): string
    {
        if (str_contains($sql, "\0")) {
            throw new InvalidArgumentException('Warehouse SQL template cannot contain null bytes.');
        }

        $trimmed = trim($sql);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Warehouse SQL template cannot be empty.');
        }

        $length = strlen($trimmed);
        $unquoted = '';
        $i = 0;

        while ($i < $length) {
            $ch = $trimmed[$i];
            $next = $i + 1 < $length ? $trimmed[$i + 1] : '';

            // Single-quoted string literal (handles '' and \' escapes).
            if ($ch === "'") {
                $i++;
                $closed = false;
                while ($i < $length) {
                    if ($trimmed[$i] === '\\' && $i + 1 < $length) {
                        $i += 2;

                        continue;
                    }
                    if ($trimmed[$i] === "'") {
                        if ($i + 1 < $length && $trimmed[$i + 1] === "'") {
                            $i += 2;

                            continue;
                        }
                        $closed = true;
                        $i++;
                        break;
                    }
                    $i++;
                }

                if (! $closed) {
                    throw new InvalidArgumentException('Warehouse SQL template contains an unterminated string literal.');
                }

                $unquoted .= ' ';

                continue;
            }

            // Double-quoted or backtick-quoted identifier.
            if ($ch === '"' || $ch === '`') {
                $quote = $ch;
                $i++;
                $closed = false;
                while ($i < $length) {
                    if ($trimmed[$i] === $quote) {
                        if ($i + 1 < $length && $trimmed[$i + 1] === $quote) {
                            $i += 2;

                            continue;
                        }
                        $closed = true;
                        $i++;
                        break;
                    }
                    $i++;
                }

                if (! $closed) {
                    throw new InvalidArgumentException('Warehouse SQL template contains an unterminated quoted identifier.');
                }

                $unquoted .= ' ';

                continue;
            }

            // Reject SQL comments outright (--, /*, */, #).
            if (($ch === '-' && $next === '-') || ($ch === '/' && $next === '*') || ($ch === '*' && $next === '/') || $ch === '#') {
                throw new InvalidArgumentException('Warehouse SQL template cannot contain SQL comments.');
            }

            // Reject statement separators outright (single statement only).
            if ($ch === ';') {
                throw new InvalidArgumentException('Warehouse SQL template cannot contain multiple statements or semicolons.');
            }

            $unquoted .= $ch;
            $i++;
        }

        $normalized = trim($unquoted);
        if (preg_match('/^(?:SELECT|WITH)\b/i', $normalized) !== 1) {
            throw new InvalidArgumentException('Warehouse SQL template must start with SELECT or WITH.');
        }

        $keywordPattern = '/\b(?:'.implode('|', self::FORBIDDEN_SQL_KEYWORDS).')\b/i';
        if (preg_match($keywordPattern, $normalized, $matches) === 1) {
            throw new InvalidArgumentException(sprintf(
                'Warehouse SQL template contains disallowed SQL keyword [%s].',
                strtoupper($matches[0]),
            ));
        }

        return $trimmed;
    }

    public static function assertValidIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Warehouse SQL identifier cannot be empty.');
        }

        foreach (explode('.', $trimmed) as $segment) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid warehouse SQL identifier [%s].',
                    $identifier,
                ));
            }
        }

        return $trimmed;
    }

    public static function escapeLikePattern(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Build a wrapped, parameterized read-only SQL query and binding metadata.
     *
     * Shared across built-in warehouse dialects so filtering, searching, sorting, and pagination
     * enforce identical parameterization and identifier-quoting invariants.
     *
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     * @param  list<SortClause>  $sorts
     * @param  list<string>  $searchColumns
     * @param  array<string, mixed>  $staticBindings
     * @param  Closure(string): string  $quoteIdentifier
     * @param  Closure(string, string): string  $placeholder
     * @return array{sql: string, bindings: array<string, array{value: mixed, type: string}>}
     */
    public static function buildParameterizedQuery(
        string $baseSql,
        array $filters,
        array $sorts,
        ?string $searchTerm,
        array $searchColumns,
        ?int $limit,
        ?int $offset,
        array $staticBindings,
        Closure $quoteIdentifier,
        Closure $placeholder,
        bool $countOnly = false,
        string|false|null $likeEscape = null,
    ): array {
        /** @var array<string, array{value: mixed, type: string}> $bindings */
        $bindings = [];
        foreach ($staticBindings as $name => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid warehouse binding name [%s].', $name));
            }
            $bindings[$name] = [
                'value' => $value,
                'type' => self::inferBindingType($value),
            ];
        }

        $paramCounter = 0;
        $nextParam = static function (mixed $value, string $type) use (&$bindings, &$paramCounter, $placeholder): string {
            do {
                $name = 'tabula_p'.$paramCounter++;
            } while (array_key_exists($name, $bindings));

            $bindings[$name] = [
                'value' => $value,
                'type' => $type,
            ];

            return $placeholder($name, $type);
        };

        $whereClauses = [];

        foreach ($filters as $filter) {
            $column = self::assertValidIdentifier($filter['column']);
            $quoted = $quoteIdentifier($column);
            $operator = strtolower($filter['operator']);
            $type = $filter['type'];
            $value = $filter['value'];

            switch ($operator) {
                case 'is_null':
                    $whereClauses[] = "{$quoted} IS NULL";
                    break;

                case 'is_not_null':
                    $whereClauses[] = "{$quoted} IS NOT NULL";
                    break;

                case 'in':
                case 'not_in':
                    if (! is_array($value) || $value === []) {
                        $whereClauses[] = $operator === 'in' ? '1 = 0' : '1 = 1';
                        break;
                    }
                    $placeholders = [];
                    foreach ($value as $item) {
                        $placeholders[] = $nextParam(
                            self::coerceBindingValue($item, $type),
                            $type,
                        );
                    }
                    $sqlOp = $operator === 'in' ? 'IN' : 'NOT IN';
                    $whereClauses[] = sprintf('%s %s (%s)', $quoted, $sqlOp, implode(', ', $placeholders));
                    break;

                case 'between':
                    if (is_array($value)) {
                        $min = $value['min'] ?? $value['from'] ?? $value['start'] ?? ($value[0] ?? null);
                        $max = $value['max'] ?? $value['to'] ?? $value['end'] ?? ($value[1] ?? null);
                        if ($min !== null && $min !== '') {
                            $pMin = $nextParam(self::coerceBindingValue($min, $type), $type);
                            $whereClauses[] = "{$quoted} >= {$pMin}";
                        }
                        if ($max !== null && $max !== '') {
                            $pMax = $nextParam(self::coerceBindingValue($max, $type), $type);
                            $whereClauses[] = "{$quoted} <= {$pMax}";
                        }
                    }
                    break;

                case 'like':
                    $pattern = '%'.self::escapeLikePattern(is_scalar($value) ? (string) $value : '').'%';
                    $pLike = $nextParam($pattern, 'string');
                    $whereClauses[] = "{$quoted} LIKE {$pLike}".self::resolveLikeEscapeClause($pLike, $likeEscape);
                    break;

                case 'ilike':
                    $pattern = '%'.self::escapeLikePattern(mb_strtolower(is_scalar($value) ? (string) $value : '')).'%';
                    $pIlike = $nextParam($pattern, 'string');
                    $whereClauses[] = "LOWER({$quoted}) LIKE {$pIlike}".self::resolveLikeEscapeClause($pIlike, $likeEscape);
                    break;

                case '=':
                case '!=':
                case '<>':
                case '<':
                case '<=':
                case '>':
                case '>=':
                    $pVal = $nextParam(self::coerceBindingValue($value, $type), $type);
                    $whereClauses[] = "{$quoted} {$operator} {$pVal}";
                    break;

                default:
                    throw new InvalidArgumentException(sprintf('Unsupported warehouse filter operator [%s].', $operator));
            }
        }

        $trimmedSearch = $searchTerm !== null ? trim($searchTerm) : '';
        if ($trimmedSearch !== '' && $searchColumns !== []) {
            $pattern = '%'.self::escapeLikePattern(mb_strtolower($trimmedSearch)).'%';
            $searchParts = [];
            foreach ($searchColumns as $searchColumn) {
                $quoted = $quoteIdentifier(self::assertValidIdentifier($searchColumn));
                $pSearch = $nextParam($pattern, 'string');
                $searchParts[] = "LOWER({$quoted}) LIKE {$pSearch}".self::resolveLikeEscapeClause($pSearch, $likeEscape);
            }
            $whereClauses[] = '('.implode(' OR ', $searchParts).')';
        }

        $select = $countOnly ? 'SELECT COUNT(*) AS _tabula_total' : 'SELECT *';
        $sql = "{$select} FROM ({$baseSql}) AS _tabula_src";

        if ($whereClauses !== []) {
            $sql .= ' WHERE '.implode(' AND ', $whereClauses);
        }

        if (! $countOnly) {
            if ($sorts !== []) {
                $orderParts = [];
                foreach ($sorts as $clause) {
                    $quoted = $quoteIdentifier(self::assertValidIdentifier($clause->column));
                    $direction = strtolower($clause->direction) === 'desc' ? 'DESC' : 'ASC';
                    $orderParts[] = "{$quoted} {$direction}";
                }
                $sql .= ' ORDER BY '.implode(', ', $orderParts);
            }

            if ($limit !== null) {
                $safeLimit = max(0, $limit);
                $sql .= " LIMIT {$safeLimit}";
                if ($offset !== null && $offset > 0) {
                    $sql .= ' OFFSET '.$offset;
                }
            }
        }

        return [
            'sql' => $sql,
            'bindings' => $bindings,
        ];
    }

    /**
     * @param  array<string, string|array{column?: string, type?: string, operators?: list<string>}>  $map
     */
    public function allowFilters(array $map): static
    {
        $normalized = [];

        foreach ($map as $filterKey => $spec) {
            $key = trim((string) $filterKey);
            if ($key === '') {
                continue;
            }

            if (is_string($spec)) {
                $normalized[$key] = [
                    'column' => self::assertValidIdentifier($spec),
                    'type' => 'string',
                    'operators' => self::DEFAULT_OPERATORS,
                ];

                continue;
            }

            $column = isset($spec['column']) && is_string($spec['column']) ? $spec['column'] : $key;
            $type = isset($spec['type']) && is_string($spec['type']) ? strtolower(trim($spec['type'])) : 'string';
            $rawOps = isset($spec['operators']) && is_array($spec['operators']) ? $spec['operators'] : self::DEFAULT_OPERATORS;
            $ops = [];

            foreach ($rawOps as $op) {
                $opLower = strtolower(trim((string) $op));
                if (! in_array($opLower, self::ALLOWED_OPERATORS, true)) {
                    throw new InvalidArgumentException(sprintf('Unsupported warehouse filter operator [%s].', (string) $op));
                }
                $ops[] = $opLower;
            }

            $normalized[$key] = [
                'column' => self::assertValidIdentifier($column),
                'type' => $type,
                'operators' => array_values(array_unique($ops)),
            ];
        }

        $this->filterAllowlist = $normalized;

        return $this;
    }

    /**
     * @param  list<string>|array<string, string>  $map
     */
    public function allowSorts(array $map): static
    {
        $normalized = [];
        foreach ($map as $key => $value) {
            if (is_int($key)) {
                $col = self::assertValidIdentifier((string) $value);
                $normalized[$col] = $col;
            } else {
                $tableKey = trim($key);
                if ($tableKey !== '') {
                    $normalized[$tableKey] = self::assertValidIdentifier((string) $value);
                }
            }
        }

        $this->sortAllowlist = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function searchableColumns(array $columns): static
    {
        $normalized = [];
        foreach ($columns as $column) {
            $normalized[] = self::assertValidIdentifier($column);
        }

        $this->searchableColumnsList = array_values(array_unique($normalized));

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure(TableQueryContext): array<string, mixed>  $bindings
     */
    public function staticBindings(array|Closure $bindings): static
    {
        if (is_array($bindings)) {
            foreach (array_keys($bindings) as $name) {
                if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                    throw new InvalidArgumentException(sprintf('Invalid warehouse binding name [%s].', (string) $name));
                }
            }
        }

        $this->staticBindingsValue = $bindings;

        return $this;
    }

    public function keyColumn(string $column = 'id', string $type = 'string'): static
    {
        $this->keyColumn = self::assertValidIdentifier($column);
        $normalizedType = strtolower(trim($type));
        $this->keyColumnType = $normalizedType !== '' ? $normalizedType : 'string';
        $this->http->keyColumn($this->keyColumn);

        return $this;
    }

    public function mapRowUsing(Closure $mapper): static
    {
        $this->rowMapperCallback = $mapper;

        return $this;
    }

    public function findRowUsing(Closure $resolver): static
    {
        $this->findRowCallback = $resolver;

        return $this;
    }

    public function maxCursorPages(int $pages = 50, int $maxRows = 10000): static
    {
        $this->maxCursorPages = max(1, $pages);
        $this->maxCursorRows = max(1, $maxRows);

        return $this;
    }

    public function bearerToken(#[SensitiveParameter] string|Closure $token): static
    {
        $this->http->bearerToken($token);

        return $this;
    }

    public function header(string $name, #[SensitiveParameter] string|Closure $value, bool $secret = false): static
    {
        $this->http->header($name, $value, $secret);

        return $this;
    }

    public function basicAuth(string $username, #[SensitiveParameter] string $password): static
    {
        $this->http->basicAuth($username, $password);

        return $this;
    }

    public function authenticateUsing(Closure $callback): static
    {
        $this->http->authenticateUsing($callback);

        return $this;
    }

    public function timeout(int $seconds = 10, int $connectSeconds = 5): static
    {
        $this->http->timeout($seconds, $connectSeconds);

        return $this;
    }

    public function retry(int $times = 2, int $sleepMs = 200, ?Closure $when = null): static
    {
        $this->http->retry($times, $sleepMs, $when);

        return $this;
    }

    public function maxResponseBytes(int $bytes = 5_242_880): static
    {
        $this->http->maxResponseBytes($bytes);

        return $this;
    }

    public function cache(int $ttlSeconds = 60, ?string $store = null, bool $varyByUser = true, ?int $staleTtlSeconds = null): static
    {
        $this->http->cache($ttlSeconds, $store, $varyByUser, $staleTtlSeconds);

        return $this;
    }

    /**
     * @param  list<string>  $hosts
     */
    public function allowHosts(array $hosts): static
    {
        $this->http->allowHosts($hosts);

        return $this;
    }

    /**
     * @param  list<int>  $ports
     */
    public function allowPorts(array $ports): static
    {
        $this->http->allowPorts($ports);

        return $this;
    }

    public function allowInsecureHttp(bool $allow = true): static
    {
        $this->http->allowInsecureHttp($allow);

        return $this;
    }

    public function maxRedirects(int $max = 0): static
    {
        $this->http->maxRedirects($max);

        return $this;
    }

    public function urlGuard(OutboundUrlGuard $guard): static
    {
        $this->http->urlGuard($guard);

        return $this;
    }

    public function dnsResolver(DnsResolver $resolver): static
    {
        $this->http->dnsResolver($resolver);

        return $this;
    }

    public function summarizeUsing(Closure $callback): static
    {
        $this->summarizeCallback = $callback;

        return $this;
    }

    public function groupCountsUsing(Closure $callback): static
    {
        $this->groupCountsCallback = $callback;

        return $this;
    }

    public function tabCountsUsing(Closure $callback): static
    {
        $this->tabCountsCallback = $callback;

        return $this;
    }

    public function chartSeriesUsing(Closure $callback): static
    {
        $this->chartSeriesCallback = $callback;

        return $this;
    }

    public function distinctOptionsUsing(Closure $callback): static
    {
        $this->distinctOptionsCallback = $callback;

        return $this;
    }

    public function dialect(): WarehouseDialect
    {
        return $this->dialect;
    }

    public function capabilities(): DataSourceCapabilities
    {
        return new DataSourceCapabilities(
            offsetPagination: true,
            simplePagination: true,
            cursorPagination: false,
            grouping: $this->groupCountsCallback !== null,
            summaries: $this->summarizeCallback !== null,
            tabCounts: $this->tabCountsCallback !== null,
            charts: $this->chartSeriesCallback !== null,
            distinctOptions: $this->distinctOptionsCallback !== null,
            jsonPaths: false,
            fullTextSearch: $this->searchableColumnsList !== [],
            mutations: false,
            relations: false,
        );
    }

    /**
     * @return DataSourceResult<TRow>
     */
    public function execute(object $context): DataSourceResult
    {
        $queryContext = $this->assertQueryContext($context);
        $filters = $this->resolveAllowlistedFilters($queryContext);
        $sorts = $this->resolveAllowlistedSorts($queryContext);
        $searchTerm = $this->searchableColumnsList !== [] ? trim($queryContext->state->search) : null;
        $staticBindings = $this->resolveStaticBindings($queryContext);
        $configuredMode = $queryContext->config->getPaginationMode();
        $perPage = max(1, $queryContext->state->perPage);
        $page = max(1, $queryContext->state->page);

        if ($configuredMode === PaginationMode::None && ! $queryContext->config->isVirtualized()) {
            $parsed = $this->runDialectQuery(
                filters: $filters,
                sorts: $sorts,
                searchTerm: $searchTerm,
                limit: null,
                offset: null,
                staticBindings: $staticBindings,
                context: $queryContext,
                operation: 'execute',
            );

            $rows = $this->mapRows($parsed['rows'], $queryContext);
            $count = $rows->count();

            return new DataSourceResult(
                rows: $rows,
                mode: PaginationMode::None,
                currentPage: 1,
                perPage: $count,
                total: $parsed['total'] ?? $count,
                lastPage: 1,
                from: $count > 0 ? 1 : null,
                to: $count > 0 ? $count : null,
                hasMore: false,
                hasPrevious: false,
            );
        }

        if ($configuredMode === PaginationMode::None && $queryContext->config->isVirtualized()) {
            $offset = max(0, $queryContext->state->rangeOffset ?? 0);
            $limit = max(1, $queryContext->state->rangeLimit ?? $queryContext->config->getVirtualChunkSize());
            $parsed = $this->runDialectQuery(
                filters: $filters,
                sorts: $sorts,
                searchTerm: $searchTerm,
                limit: $limit,
                offset: $offset,
                staticBindings: $staticBindings,
                context: $queryContext,
                operation: 'execute',
            );

            $rows = $this->mapRows($parsed['rows'], $queryContext);
            $total = $parsed['total'] ?? ($offset + $rows->count());

            return DataSourceResult::virtualRange($rows, $offset, $limit, $total);
        }

        $offset = ($page - 1) * $perPage;
        $requestLimit = $configuredMode === PaginationMode::Simple ? $perPage + 1 : $perPage;

        $parsed = $this->runDialectQuery(
            filters: $filters,
            sorts: $sorts,
            searchTerm: $searchTerm,
            limit: $requestLimit,
            offset: $offset,
            staticBindings: $staticBindings,
            context: $queryContext,
            operation: 'execute',
        );

        $rawRows = $parsed['rows'];

        if ($configuredMode === PaginationMode::Simple) {
            $hasMore = count($rawRows) > $perPage;
            $slice = array_slice($rawRows, 0, $perPage);
            $rows = $this->mapRows($slice, $queryContext);
            $count = $rows->count();
            $from = $count > 0 ? $offset + 1 : null;
            $to = $count > 0 ? ($from + $count - 1) : null;

            return new DataSourceResult(
                rows: $rows,
                mode: PaginationMode::Simple,
                currentPage: $page,
                perPage: $perPage,
                from: $from,
                to: $to,
                hasMore: $hasMore,
                hasPrevious: $page > 1,
            );
        }

        $rows = $this->mapRows($rawRows, $queryContext);
        $count = $rows->count();
        $total = $parsed['total'];
        $lastPage = $total !== null ? max(1, (int) ceil($total / $perPage)) : null;
        $from = $count > 0 ? $offset + 1 : null;
        $to = $count > 0 ? ($from + $count - 1) : null;
        $hasMore = $lastPage !== null ? $page < $lastPage : $count >= $perPage;

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::Offset,
            currentPage: $page,
            perPage: $perPage,
            total: $total,
            lastPage: $lastPage,
            from: $from,
            to: $to,
            hasMore: $hasMore,
            hasPrevious: $page > 1,
        );
    }

    /**
     * @return TRow|null
     */
    public function findRow(string $rowKey, object $context): mixed
    {
        $queryContext = $this->assertQueryContext($context);

        if ($this->findRowCallback !== null) {
            return ($this->findRowCallback)($rowKey, $queryContext);
        }

        $staticBindings = $this->resolveStaticBindings($queryContext);
        $parsed = $this->runDialectQuery(
            filters: [[
                'column' => $this->keyColumn,
                'operator' => '=',
                'value' => $rowKey,
                'type' => $this->keyColumnType,
            ]],
            sorts: [],
            searchTerm: null,
            limit: 1,
            offset: 0,
            staticBindings: $staticBindings,
            context: $queryContext,
            operation: 'find_row',
        );

        $first = $parsed['rows'][0] ?? null;
        if ($first === null) {
            return null;
        }

        return $this->mapSingleRow($first, $queryContext);
    }

    /**
     * @return iterable<int, TRow>
     */
    public function cursor(object $context): iterable
    {
        $queryContext = $this->assertQueryContext($context);
        $filters = $this->resolveAllowlistedFilters($queryContext);
        $sorts = $this->resolveAllowlistedSorts($queryContext);
        $searchTerm = $this->searchableColumnsList !== [] ? trim($queryContext->state->search) : null;
        $staticBindings = $this->resolveStaticBindings($queryContext);
        $perPage = max(1, min($queryContext->state->perPage, $this->maxCursorRows));
        $yielded = 0;

        for ($pageIndex = 0; $pageIndex < $this->maxCursorPages; $pageIndex++) {
            $offset = $pageIndex * $perPage;
            $parsed = $this->runDialectQuery(
                filters: $filters,
                sorts: $sorts,
                searchTerm: $searchTerm,
                limit: $perPage,
                offset: $offset,
                staticBindings: $staticBindings,
                context: $queryContext,
                operation: 'cursor',
            );

            $rowCount = count($parsed['rows']);
            if ($rowCount === 0) {
                return;
            }

            foreach ($parsed['rows'] as $row) {
                yield $this->mapSingleRow($row, $queryContext);
                $yielded++;
                if ($yielded >= $this->maxCursorRows) {
                    return;
                }
            }

            if ($rowCount < $perPage || ($parsed['total'] !== null && $yielded >= $parsed['total'])) {
                return;
            }
        }
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return array<string, mixed>
     */
    public function summarize(object $context, array $summaries): array
    {
        $queryContext = $this->assertQueryContext($context);
        if ($this->summarizeCallback === null) {
            return [];
        }

        /** @var array<string, mixed> $result */
        $result = ($this->summarizeCallback)($queryContext, $summaries);

        return $result;
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return list<array<string, mixed>>
     */
    public function groupCounts(object $context, object $group, array $summaries): array
    {
        $queryContext = $this->assertQueryContext($context);
        if ($this->groupCountsCallback === null) {
            return [];
        }

        /** @var list<array<string, mixed>> $result */
        $result = ($this->groupCountsCallback)($queryContext, $group, $summaries);

        return $result;
    }

    /**
     * @param  list<mixed>  $tabs
     * @return array<string, int>
     */
    public function tabCounts(object $context, array $tabs): array
    {
        $queryContext = $this->assertQueryContext($context);
        if ($this->tabCountsCallback === null) {
            return [];
        }

        /** @var array<string, int> $result */
        $result = ($this->tabCountsCallback)($queryContext, $tabs);

        return $result;
    }

    /**
     * @param  list<mixed>  $charts
     * @return array<string, mixed>
     */
    public function chartSeries(object $context, array $charts): array
    {
        $queryContext = $this->assertQueryContext($context);
        if ($this->chartSeriesCallback === null) {
            return [];
        }

        /** @var array<string, mixed> $result */
        $result = ($this->chartSeriesCallback)($queryContext, $charts);

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array
    {
        $queryContext = $this->assertQueryContext($context);
        if ($this->distinctOptionsCallback === null) {
            return [];
        }

        /** @var list<array<string, mixed>> $result */
        $result = ($this->distinctOptionsCallback)($queryContext, $column, $search, $limit);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'dialect' => $this->dialect->name(),
            'filterAllowlist' => array_keys($this->filterAllowlist),
            'sortAllowlist' => array_keys($this->sortAllowlist),
            'searchableColumns' => $this->searchableColumnsList,
            'keyColumn' => $this->keyColumn,
            'keyColumnType' => $this->keyColumnType,
            'staticBindings' => $this->staticBindingsValue instanceof Closure ? '[Closure]' : array_keys($this->staticBindingsValue),
            'http' => $this->http->__debugInfo(),
        ];
    }

    /**
     * @param  list<array{column: string, operator: string, value: mixed, type: string}>  $filters
     * @param  list<SortClause>  $sorts
     * @param  array<string, mixed>  $staticBindings
     * @return array{rows: list<array<string, mixed>>, total: int|null}
     */
    protected function runDialectQuery(
        array $filters,
        array $sorts,
        ?string $searchTerm,
        ?int $limit,
        ?int $offset,
        array $staticBindings,
        TableQueryContext $context,
        string $operation,
        bool $countOnly = false,
    ): array {
        $built = $this->dialect->buildRequest(
            baseSql: $this->validatedSqlTemplate,
            filters: $filters,
            sorts: $sorts,
            searchTerm: $searchTerm,
            searchColumns: $this->searchableColumnsList,
            limit: $limit,
            offset: $offset,
            staticBindings: $staticBindings,
            context: $context,
            countOnly: $countOnly,
        );

        $spec = new HttpApiRequestSpec(
            method: 'POST',
            url: $this->dialect->endpoint(),
            query: $built['query'],
            headers: $built['headers'],
            jsonBody: $built['body'],
            secretHeaderNames: $built['secret_headers'],
        );

        $response = $this->http->sendPrepared($spec, $context, $operation);
        $parsed = $this->dialect->parseResponse($response['json']);

        if ($countOnly && $parsed['total'] === null) {
            $first = $parsed['rows'][0] ?? null;

            if (is_array($first)) {
                $lowered = array_change_key_case($first, CASE_LOWER);

                if (array_key_exists('_tabula_total', $lowered) && is_numeric($lowered['_tabula_total'])) {
                    $parsed['total'] = max(0, (int) $lowered['_tabula_total']);
                }
            }
        }

        return $parsed;
    }

    /**
     * @return list<array{column: string, operator: string, value: mixed, type: string}>
     */
    protected function resolveAllowlistedFilters(TableQueryContext $context): array
    {
        $resolved = [];

        foreach ($context->state->filters as $key => $rawValue) {
            if ($rawValue === null || $rawValue === '' || $rawValue === []) {
                continue;
            }

            if (! array_key_exists($key, $this->filterAllowlist)) {
                continue;
            }

            $spec = $this->filterAllowlist[$key];
            $allowedOps = $spec['operators'];
            $operator = '=';
            $value = $rawValue;

            if (is_array($rawValue)) {
                if (array_key_exists('operator', $rawValue) && is_string($rawValue['operator'])) {
                    $operator = strtolower(trim($rawValue['operator']));
                    $value = $rawValue['value'] ?? null;
                } elseif (
                    array_key_exists('min', $rawValue)
                    || array_key_exists('max', $rawValue)
                    || array_key_exists('from', $rawValue)
                    || array_key_exists('to', $rawValue)
                    || array_key_exists('start', $rawValue)
                    || array_key_exists('end', $rawValue)
                ) {
                    $operator = 'between';
                } elseif (array_is_list($rawValue)) {
                    $operator = 'in';
                } else {
                    continue;
                }
            }

            if (! in_array($operator, $allowedOps, true)) {
                continue;
            }

            $resolved[] = [
                'column' => $spec['column'],
                'operator' => $operator,
                'value' => $value,
                'type' => $spec['type'],
            ];
        }

        return $resolved;
    }

    /**
     * @return list<SortClause>
     */
    protected function resolveAllowlistedSorts(TableQueryContext $context): array
    {
        $sorts = [];

        foreach ($context->state->sort as $clause) {
            if (! array_key_exists($clause->column, $this->sortAllowlist)) {
                continue;
            }

            $sorts[] = new SortClause($this->sortAllowlist[$clause->column], $clause->direction);
        }

        return $sorts;
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveStaticBindings(TableQueryContext $context): array
    {
        $bindings = $this->staticBindingsValue instanceof Closure
            ? ($this->staticBindingsValue)($context)
            : $this->staticBindingsValue;

        if (! is_array($bindings)) {
            return [];
        }

        foreach (array_keys($bindings) as $name) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid warehouse binding name [%s].', (string) $name));
            }
        }

        return $bindings;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, TRow>
     */
    protected function mapRows(array $rows, TableQueryContext $context): Collection
    {
        $mapped = [];
        foreach ($rows as $row) {
            $mapped[] = $this->mapSingleRow($row, $context);
        }

        return new Collection($mapped);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return TRow
     */
    protected function mapSingleRow(array $row, TableQueryContext $context): mixed
    {
        if ($this->rowMapperCallback !== null) {
            /** @var TRow $mapped */
            $mapped = ($this->rowMapperCallback)($row, $context);

            return $mapped;
        }

        /** @var TRow $row */
        return $row;
    }

    private static function resolveLikeEscapeClause(string $placeholderSql, string|false|null $likeEscape): string
    {
        if ($likeEscape === false) {
            return '';
        }

        if (is_string($likeEscape)) {
            return $likeEscape !== ''
                ? " ESCAPE '".str_replace("'", "''", $likeEscape)."'"
                : '';
        }

        // Snowflake (:param) interprets backslash escapes in single-quoted string literals;
        // DuckDB ($param) uses standard SQL string literals; ClickHouse ({param:Type}) and
        // BigQuery (@param) treat '\' as the default LIKE escape and reject ESCAPE clauses.
        if (preg_match('/^:[A-Za-z_][A-Za-z0-9_]*$/', $placeholderSql) === 1) {
            return " ESCAPE '\\\\'";
        }

        if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $placeholderSql) === 1) {
            return " ESCAPE '\\'";
        }

        return '';
    }

    private static function inferBindingType(mixed $value): string
    {
        return match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_bool($value) => 'bool',
            default => 'string',
        };
    }

    private static function coerceBindingValue(mixed $value, string $type): mixed
    {
        return match ($type) {
            'int', 'integer', 'int64' => is_numeric($value) ? (int) $value : $value,
            'float', 'double', 'real', 'float64', 'number', 'numeric' => is_numeric($value) ? (float) $value : $value,
            'bool', 'boolean' => is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value,
            default => is_scalar($value) ? (string) $value : $value,
        };
    }

    private function assertQueryContext(object $context): TableQueryContext
    {
        if (! $context instanceof TableQueryContext) {
            throw new InvalidArgumentException(sprintf(
                'WarehouseHttpDataSource expects a %s context, %s given.',
                TableQueryContext::class,
                $context::class,
            ));
        }

        return $context;
    }
}
