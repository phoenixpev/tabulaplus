<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\DnsResolver;
use Tabula\Enums\PaginationMode;
use Tabula\Events\HttpApiDataSourceFallbackUsed;
use Tabula\Events\HttpApiDataSourceRequested;
use Tabula\Exceptions\HttpApiDataSourceException;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Security\ActorResolver;
use Tabula\Security\Outbound\NativeDnsResolver;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\Outbound\OutboundUrlPolicy;
use Tabula\Security\Outbound\ValidatedOutboundUrl;
use Tabula\Sorting\SortClause;
use Tabula\TabulaManager;
use Throwable;
use WeakMap;

/**
 * External REST and GraphQL HTTP API DataSource with mandatory SSRF protection,
 * hop-by-hop redirect validation, IP pinning, byte caps, bounded retries, caching,
 * stale-if-error fallback, strict allowlists, and Octane-safe WeakMap memoization.
 *
 * @template TRow of mixed = array<string, mixed>
 *
 * @implements DataSource<TRow>
 */
class HttpApiDataSource implements DataSource
{
    /** @var list<string> */
    private const SUPPORTED_STRATEGIES = ['page', 'offset', 'cursor', 'none'];

    /** @var list<string> */
    private const SUPPORTED_SORT_FORMATS = ['comma_prefix', 'colon', 'separate_params'];

    /** @var list<string> */
    private const FALLBACK_ELIGIBLE_REASONS = [
        HttpApiDataSourceException::REASON_REQUEST_FAILED,
        HttpApiDataSourceException::REASON_HTTP_ERROR,
        HttpApiDataSourceException::REASON_GRAPHQL_ERROR,
        HttpApiDataSourceException::REASON_RESPONSE_TOO_LARGE,
        HttpApiDataSourceException::REASON_INVALID_JSON,
        HttpApiDataSourceException::REASON_INVALID_RESPONSE,
    ];

    protected string $endpointPath = '';

    protected string $httpMethod = 'GET';

    protected ?string $graphqlQuery = null;

    protected ?string $graphqlOperationName = null;

    protected ?Closure $graphqlVariablesUsing = null;

    protected bool $strictGraphqlErrors = true;

    /** @var array<string, string> tableKey => upstreamParam */
    protected array $filterableMap = [];

    protected ?Closure $filterMapperCallback = null;

    /** @var array<string, string> tableColumn => upstreamField */
    protected array $sortableMap = [];

    protected string|Closure $sortFormatSpec = 'comma_prefix';

    protected string $sortParamName = 'sort';

    protected string $sortDirectionParamName = 'direction';

    protected string|false $searchParamName = false;

    protected string $paginationStrategy = 'page';

    /** @var array<string, string> */
    protected array $paginationParams = [
        'page' => 'page',
        'per_page' => 'per_page',
    ];

    /** @var array<string, mixed>|Closure */
    protected array|Closure $baseQueryParams = [];

    protected ?Closure $requestBuilderCallback = null;

    protected string $dataPath = 'data';

    protected ?string $totalPath = 'meta.total';

    protected ?string $nextCursorPath = 'meta.next_cursor';

    protected ?string $prevCursorPath = 'meta.prev_cursor';

    protected ?string $hasMorePath = 'meta.has_more';

    protected string $keyColumn = 'id';

    protected ?Closure $rowMapperCallback = null;

    protected ?Closure $responseExtractorCallback = null;

    protected string|Closure|null $findRowResolver = null;

    protected int $maxCursorPages = 50;

    protected int $maxCursorRows = 10000;

    protected string|Closure|null $bearerTokenValue = null;

    /** @var array<string, array{value: string|Closure, secret: bool}> */
    protected array $configuredHeaders = [];

    protected ?string $basicAuthUsername = null;

    protected ?string $basicAuthPassword = null;

    protected ?Closure $authenticateCallback = null;

    protected ?int $timeoutSeconds = null;

    protected ?int $connectTimeoutSeconds = null;

    protected int $retryTimes = 2;

    protected int $retrySleepMs = 200;

    protected ?Closure $retryWhenCallback = null;

    protected ?int $maxResponseBytes = null;

    protected int $cacheTtlSeconds = 0;

    protected ?string $cacheStore = null;

    protected bool $cacheVaryByUser = true;

    protected ?int $cacheStaleTtlSeconds = null;

    /** @var list<string> */
    protected array $allowedHosts = [];

    /** @var list<int>|null */
    protected ?array $allowedPorts = null;

    protected bool $allowInsecureHttp = false;

    protected ?int $maxRedirects = null;

    protected ?Closure $summarizeCallback = null;

    protected ?Closure $groupCountsCallback = null;

    protected ?Closure $tabCountsCallback = null;

    protected ?Closure $chartSeriesCallback = null;

    protected ?Closure $distinctOptionsCallback = null;

    protected ?OutboundUrlGuard $urlGuardInstance = null;

    /** @var WeakMap<Request, array<string, mixed>> */
    private WeakMap $requestMemo;

    private readonly string $memoKey;

    public function __construct(
        protected readonly string $baseUrl,
        ?OutboundUrlGuard $urlGuard = null,
    ) {
        $trimmed = trim($baseUrl);
        if ($trimmed === '') {
            throw new InvalidArgumentException('HttpApiDataSource base URL cannot be empty.');
        }

        $this->urlGuardInstance = $urlGuard;
        $this->requestMemo = new WeakMap;
        $this->memoKey = bin2hex(random_bytes(16));
    }

    public static function make(string $baseUrl, ?OutboundUrlGuard $urlGuard = null): static
    {
        return new static($baseUrl, $urlGuard);
    }

    public function endpoint(string $path): static
    {
        $this->assertSafePath($path, 'endpoint');
        $this->endpointPath = $path;

        return $this;
    }

    public function method(string $method): static
    {
        $normalized = strtoupper(trim($method));
        if (! in_array($normalized, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported HTTP method [%s]. Allowed methods: GET, POST.', $method));
        }

        $this->httpMethod = $normalized;

        return $this;
    }

    public function graphql(string $query, ?string $operationName = null, ?Closure $variablesUsing = null): static
    {
        if (trim($query) === '') {
            throw new InvalidArgumentException('GraphQL query cannot be empty.');
        }

        $this->httpMethod = 'POST';
        $this->graphqlQuery = $query;
        $this->graphqlOperationName = $operationName;
        $this->graphqlVariablesUsing = $variablesUsing;

        return $this;
    }

    public function strictGraphqlErrors(bool $strict = true): static
    {
        $this->strictGraphqlErrors = $strict;

        return $this;
    }

    /**
     * @param  list<string>|array<string, string>  $columns
     */
    public function filterable(array $columns): static
    {
        $this->filterableMap = $this->normalizeAliasMap($columns);

        return $this;
    }

    public function filterMapper(Closure $mapper): static
    {
        $this->filterMapperCallback = $mapper;

        return $this;
    }

    /**
     * @param  list<string>|array<string, string>  $columns
     */
    public function sortable(array $columns): static
    {
        $this->sortableMap = $this->normalizeAliasMap($columns);

        return $this;
    }

    public function sortFormat(string|Closure $format, string $param = 'sort', string $dirParam = 'direction'): static
    {
        if (is_string($format) && ! in_array($format, self::SUPPORTED_SORT_FORMATS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported sort format [%s]. Allowed formats: %s.',
                $format,
                implode(', ', self::SUPPORTED_SORT_FORMATS),
            ));
        }

        $this->sortFormatSpec = $format;
        $this->sortParamName = trim($param) !== '' ? trim($param) : 'sort';
        $this->sortDirectionParamName = trim($dirParam) !== '' ? trim($dirParam) : 'direction';

        return $this;
    }

    public function searchable(bool|string $param = 'search'): static
    {
        if ($param === false) {
            $this->searchParamName = false;

            return $this;
        }

        if ($param === true) {
            $this->searchParamName = 'search';

            return $this;
        }

        $trimmed = trim($param);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Search parameter name cannot be empty.');
        }

        $this->searchParamName = $trimmed;

        return $this;
    }

    /**
     * @param  array<string, string>  $params
     */
    public function pagination(string $strategy = 'page', array $params = []): static
    {
        $normalized = strtolower(trim($strategy));
        if (! in_array($normalized, self::SUPPORTED_STRATEGIES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported pagination strategy [%s]. Allowed strategies: %s.',
                $strategy,
                implode(', ', self::SUPPORTED_STRATEGIES),
            ));
        }

        $defaults = match ($normalized) {
            'page' => ['page' => 'page', 'per_page' => 'per_page'],
            'offset' => ['offset' => 'offset', 'limit' => 'limit'],
            'cursor' => ['cursor' => 'cursor', 'limit' => 'limit', 'prev_cursor' => 'prev_cursor'],
            'none' => [],
        };

        $this->paginationStrategy = $normalized;
        $this->paginationParams = array_merge($defaults, $params);

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure(TableQueryContext): array<string, mixed>  $params
     */
    public function queryParams(array|Closure $params): static
    {
        $this->baseQueryParams = $params;

        return $this;
    }

    /**
     * @param  Closure(TableQueryContext, HttpApiRequestSpec): HttpApiRequestSpec  $builder
     */
    public function buildRequestUsing(Closure $builder): static
    {
        $this->requestBuilderCallback = $builder;

        return $this;
    }

    public function dataPath(string $dotPath = 'data'): static
    {
        $this->dataPath = trim($dotPath);

        return $this;
    }

    public function totalPath(?string $dotPath = 'meta.total'): static
    {
        $this->totalPath = $dotPath !== null ? trim($dotPath) : null;

        return $this;
    }

    public function nextCursorPath(?string $dotPath = 'meta.next_cursor'): static
    {
        $this->nextCursorPath = $dotPath !== null ? trim($dotPath) : null;

        return $this;
    }

    public function prevCursorPath(?string $dotPath = 'meta.prev_cursor'): static
    {
        $this->prevCursorPath = $dotPath !== null ? trim($dotPath) : null;

        return $this;
    }

    public function hasMorePath(?string $dotPath = 'meta.has_more'): static
    {
        $this->hasMorePath = $dotPath !== null ? trim($dotPath) : null;

        return $this;
    }

    public function keyColumn(string $column = 'id'): static
    {
        $this->keyColumn = $column;

        return $this;
    }

    /**
     * @param  Closure(array<string, mixed>, TableQueryContext): TRow  $mapper
     */
    public function mapRowUsing(Closure $mapper): static
    {
        $this->rowMapperCallback = $mapper;

        return $this;
    }

    /**
     * @param  Closure(array<string, mixed>, Response, TableQueryContext): HttpApiExtractedPage  $extractor
     */
    public function extractResponseUsing(Closure $extractor): static
    {
        $this->responseExtractorCallback = $extractor;

        return $this;
    }

    public function findRowUsing(string|Closure $resolver): static
    {
        if (is_string($resolver)) {
            $this->assertSafePath($resolver, 'findRowUsing');
        }

        $this->findRowResolver = $resolver;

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
        $this->bearerTokenValue = $token;

        return $this;
    }

    public function header(string $name, #[SensitiveParameter] string|Closure $value, bool $secret = false): static
    {
        $trimmedName = trim($name);
        if ($trimmedName === '' || preg_match('/[\r\n\0]/', $trimmedName) === 1) {
            throw new InvalidArgumentException('HTTP header name is invalid.');
        }

        $this->configuredHeaders[$trimmedName] = [
            'value' => $value,
            'secret' => $secret || HttpApiRequestSpec::isSensitiveHeaderName($trimmedName),
        ];

        return $this;
    }

    public function basicAuth(string $username, #[SensitiveParameter] string $password): static
    {
        $this->basicAuthUsername = $username;
        $this->basicAuthPassword = $password;

        return $this;
    }

    /**
     * @param  Closure(PendingRequest, TableQueryContext): PendingRequest  $callback
     */
    public function authenticateUsing(Closure $callback): static
    {
        $this->authenticateCallback = $callback;

        return $this;
    }

    public function timeout(int $seconds = 10, int $connectSeconds = 5): static
    {
        $hardMax = $this->hardMaxTimeoutSeconds();
        $this->timeoutSeconds = max(1, min($seconds, $hardMax));
        $this->connectTimeoutSeconds = max(1, min($connectSeconds, $this->timeoutSeconds));

        return $this;
    }

    public function retry(int $times = 2, int $sleepMs = 200, ?Closure $when = null): static
    {
        $this->retryTimes = max(0, min($times, 5));
        $this->retrySleepMs = max(0, min($sleepMs, 5000));
        $this->retryWhenCallback = $when;

        return $this;
    }

    public function maxResponseBytes(int $bytes = 5_242_880): static
    {
        $hardMax = $this->hardMaxResponseBytes();
        $this->maxResponseBytes = max(1, min($bytes, $hardMax));

        return $this;
    }

    public function cache(int $ttlSeconds = 60, ?string $store = null, bool $varyByUser = true, ?int $staleTtlSeconds = null): static
    {
        $this->cacheTtlSeconds = max(0, $ttlSeconds);
        $this->cacheStore = $store;
        $this->cacheVaryByUser = $varyByUser;
        $this->cacheStaleTtlSeconds = $staleTtlSeconds !== null ? max(0, $staleTtlSeconds) : null;

        return $this;
    }

    /**
     * @param  list<string>  $hosts
     */
    public function allowHosts(array $hosts): static
    {
        $normalized = [];
        foreach ($hosts as $host) {
            $trimmed = rtrim(strtolower(trim($host)), '.');
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        $this->allowedHosts = array_values(array_unique($normalized));

        return $this;
    }

    /**
     * @param  list<int>  $ports
     */
    public function allowPorts(array $ports): static
    {
        $normalized = [];
        foreach ($ports as $port) {
            if ($port >= 1 && $port <= 65535) {
                $normalized[] = $port;
            }
        }

        $this->allowedPorts = array_values(array_unique($normalized));

        return $this;
    }

    public function allowInsecureHttp(bool $allow = true): static
    {
        $this->allowInsecureHttp = $allow;

        return $this;
    }

    public function maxRedirects(int $max = 0): static
    {
        $this->maxRedirects = max(0, min($max, 5));

        return $this;
    }

    public function urlGuard(OutboundUrlGuard $guard): static
    {
        $this->urlGuardInstance = $guard;

        return $this;
    }

    public function dnsResolver(DnsResolver $resolver): static
    {
        $this->urlGuardInstance = new OutboundUrlGuard($resolver);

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

    public function capabilities(): DataSourceCapabilities
    {
        return new DataSourceCapabilities(
            offsetPagination: $this->paginationStrategy !== 'cursor',
            simplePagination: $this->paginationStrategy !== 'cursor',
            cursorPagination: $this->paginationStrategy === 'cursor',
            grouping: $this->groupCountsCallback !== null,
            summaries: $this->summarizeCallback !== null,
            tabCounts: $this->tabCountsCallback !== null,
            charts: $this->chartSeriesCallback !== null,
            distinctOptions: $this->distinctOptionsCallback !== null,
            jsonPaths: false,
            fullTextSearch: $this->searchParamName !== false,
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
        $spec = $this->buildRequestSpec($queryContext);
        $responsePayload = $this->executeWithCacheAndMemo($spec, $queryContext, 'execute');

        $extracted = $responsePayload['extracted'] ?? $this->extractPage($responsePayload['json'], $responsePayload['response'], $queryContext);

        return $this->buildDataSourceResult($extracted, $queryContext);
    }

    /**
     * @return TRow|null
     */
    public function findRow(string $rowKey, object $context): mixed
    {
        $queryContext = $this->assertQueryContext($context);

        if ($this->findRowResolver === null) {
            return null;
        }

        if ($this->findRowResolver instanceof Closure) {
            return ($this->findRowResolver)($rowKey, $queryContext);
        }

        $safeKey = $this->encodePathSegmentStrict($rowKey);
        $path = str_replace(['{id}', '{key}'], $safeKey, $this->findRowResolver);
        $this->assertSafePath($path, 'findRow');

        $baseParts = $this->splitBaseUrl();
        $url = $this->joinUrlPath($baseParts['origin'], $baseParts['path'], $path);
        $headers = $this->resolveConfiguredHeaders($queryContext);
        $spec = new HttpApiRequestSpec(
            method: 'GET',
            url: $url,
            query: $this->resolveBaseQueryParams($baseParts['query'], $queryContext),
            headers: $headers['headers'],
            jsonBody: null,
            secretHeaderNames: $headers['secret_names'],
        );

        if ($this->requestBuilderCallback !== null) {
            $spec = ($this->requestBuilderCallback)($queryContext, $spec);
        }

        try {
            $payload = $this->executeWithCacheAndMemo($spec, $queryContext, 'find_row');
        } catch (HttpApiDataSourceException $e) {
            if ($e->statusCode === 404) {
                return null;
            }

            throw $e;
        }

        $json = $payload['json'];
        $rawRow = $this->dataPath !== '' && Arr::has($json, $this->dataPath)
            ? data_get($json, $this->dataPath)
            : $json;

        if (! is_array($rawRow) || $rawRow === []) {
            return null;
        }

        // If dataPath pointed to a list of rows, take the first matching row.
        if (array_is_list($rawRow)) {
            $first = $rawRow[0] ?? null;

            return is_array($first) ? $this->mapSingleRow($first, $queryContext) : $first;
        }

        return $this->mapSingleRow($rawRow, $queryContext);
    }

    /**
     * @return iterable<int, TRow>
     */
    public function cursor(object $context): iterable
    {
        $queryContext = $this->assertQueryContext($context);
        $state = $queryContext->state;
        $perPage = max(1, min($state->perPage, $this->maxCursorRows));
        $yielded = 0;

        if ($this->paginationStrategy === 'none') {
            $result = $this->execute($queryContext);
            foreach ($result->rows as $row) {
                yield $row;
                $yielded++;
                if ($yielded >= $this->maxCursorRows) {
                    return;
                }
            }

            return;
        }

        if ($this->paginationStrategy === 'cursor') {
            $cursor = $state->cursor;
            $seenCursors = [];

            for ($pageIndex = 0; $pageIndex < $this->maxCursorPages; $pageIndex++) {
                if ($cursor !== null && $cursor !== '') {
                    if (isset($seenCursors[$cursor])) {
                        return;
                    }
                    $seenCursors[$cursor] = true;
                }

                $iterState = $this->cloneState($state, page: $pageIndex + 1, perPage: $perPage, cursor: $cursor);
                $iterContext = $queryContext->withState($iterState);
                $spec = $this->buildRequestSpec($iterContext);
                $payload = $this->executeWithCacheAndMemo($spec, $iterContext, 'cursor');
                $extracted = $payload['extracted'] ?? $this->extractPage($payload['json'], $payload['response'], $iterContext);

                if ($extracted->rows === []) {
                    return;
                }

                foreach ($extracted->rows as $row) {
                    yield $this->mapRowIfArray($row, $iterContext);
                    $yielded++;
                    if ($yielded >= $this->maxCursorRows) {
                        return;
                    }
                }

                $nextCursor = $extracted->nextCursor;
                $hasMore = $extracted->hasMore ?? ($nextCursor !== null && $nextCursor !== '');
                if (! $hasMore || $nextCursor === null || $nextCursor === '') {
                    return;
                }

                $cursor = $nextCursor;
            }

            return;
        }

        // 'page' or 'offset' strategy
        for ($pageNumber = 1; $pageNumber <= $this->maxCursorPages; $pageNumber++) {
            $iterState = $this->cloneState($state, page: $pageNumber, perPage: $perPage, cursor: null);
            $iterContext = $queryContext->withState($iterState);
            $spec = $this->buildRequestSpec($iterContext);
            $payload = $this->executeWithCacheAndMemo($spec, $iterContext, 'cursor');
            $extracted = $payload['extracted'] ?? $this->extractPage($payload['json'], $payload['response'], $iterContext);

            $rowCount = count($extracted->rows);
            if ($rowCount === 0) {
                return;
            }

            foreach ($extracted->rows as $row) {
                yield $this->mapRowIfArray($row, $iterContext);
                $yielded++;
                if ($yielded >= $this->maxCursorRows) {
                    return;
                }
            }

            if ($extracted->total !== null && $yielded >= $extracted->total) {
                return;
            }

            if ($extracted->hasMore === false) {
                return;
            }

            if ($extracted->hasMore === null && $rowCount < $perPage) {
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
     * Execute a pre-built request specification through this DataSource's SSRF guard,
     * redirect loop, IP pinning, byte cap, retries, caching, stale fallback, and WeakMap memo.
     *
     * @internal Used by WarehouseHttpDataSource to avoid mutating shared instance state.
     *
     * @return array{json: array<string, mixed>, status: int, bytes: int, cache_hit: bool}
     */
    public function sendPrepared(
        HttpApiRequestSpec $spec,
        TableQueryContext $context,
        string $operation = 'execute',
    ): array {
        $this->assertSafePath($spec->url, 'endpoint');
        $baseParts = $this->splitBaseUrl();
        $url = $this->joinUrlPath($baseParts['origin'], $baseParts['path'], $spec->url);
        $configuredHeaders = $this->resolveConfiguredHeaders($context);

        $mergedHeaders = array_merge($configuredHeaders['headers'], $spec->headers);
        $mergedSecrets = array_values(array_unique(array_merge(
            $configuredHeaders['secret_names'],
            $spec->secretHeaderNames,
        )));

        $fullSpec = new HttpApiRequestSpec(
            method: $spec->method,
            url: $url,
            query: array_merge($baseParts['query'], $spec->query),
            headers: $mergedHeaders,
            jsonBody: $spec->jsonBody,
            secretHeaderNames: $mergedSecrets,
        );

        if ($this->requestBuilderCallback !== null) {
            $fullSpec = ($this->requestBuilderCallback)($context, $fullSpec);
        }

        $payload = $this->executeWithCacheAndMemo($fullSpec, $context, $operation);

        return [
            'json' => $payload['json'],
            'status' => $payload['status'],
            'bytes' => $payload['bytes'],
            'cache_hit' => $payload['cache_hit'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $maskedHeaders = [];
        foreach ($this->configuredHeaders as $name => $entry) {
            $maskedHeaders[$name] = $entry['secret'] || HttpApiRequestSpec::isSensitiveHeaderName($name)
                ? '[REDACTED]'
                : ($entry['value'] instanceof Closure ? '[Closure]' : $entry['value']);
        }

        $maskedParams = [];
        if ($this->baseQueryParams instanceof Closure) {
            $maskedParams = '[Closure]';
        } else {
            foreach ($this->baseQueryParams as $key => $value) {
                $maskedParams[$key] = HttpApiRequestSpec::isSensitiveQueryKey((string) $key) ? '[REDACTED]' : $value;
            }
        }

        return [
            'baseUrl' => HttpApiRequestSpec::sanitizeUrlForDebug($this->baseUrl),
            'endpointPath' => $this->endpointPath,
            'httpMethod' => $this->httpMethod,
            'graphql' => $this->graphqlQuery !== null,
            'paginationStrategy' => $this->paginationStrategy,
            'filterableMap' => $this->filterableMap,
            'sortableMap' => $this->sortableMap,
            'searchParamName' => $this->searchParamName,
            'bearerToken' => $this->bearerTokenValue !== null ? '[REDACTED]' : null,
            'basicAuthUsername' => $this->basicAuthUsername,
            'basicAuthPassword' => $this->basicAuthPassword !== null ? '[REDACTED]' : null,
            'headers' => $maskedHeaders,
            'authenticateCallback' => $this->authenticateCallback !== null ? '[Closure]' : null,
            'queryParams' => $maskedParams,
            'allowedHosts' => $this->allowedHosts,
            'allowedPorts' => $this->allowedPorts,
            'allowInsecureHttp' => $this->allowInsecureHttp,
            'maxRedirects' => $this->maxRedirects,
            'cacheTtlSeconds' => $this->cacheTtlSeconds,
            'cacheStaleTtlSeconds' => $this->cacheStaleTtlSeconds,
        ];
    }

    /**
     * Build the outbound request specification for execute() and cursor().
     */
    protected function buildRequestSpec(TableQueryContext $context): HttpApiRequestSpec
    {
        $baseParts = $this->splitBaseUrl();
        $url = $this->joinUrlPath($baseParts['origin'], $baseParts['path'], $this->endpointPath);
        $baseQuery = $this->resolveBaseQueryParams($baseParts['query'], $context);
        $dynamicParams = $this->buildAllowlistedParams($context);
        $headers = $this->resolveConfiguredHeaders($context);

        if ($this->graphqlQuery !== null) {
            $variables = $this->graphqlVariablesUsing !== null
                ? ($this->graphqlVariablesUsing)($context, $dynamicParams)
                : $dynamicParams;

            if (! is_array($variables)) {
                throw new InvalidArgumentException('GraphQL variables callback must return an array.');
            }

            $body = [
                'query' => $this->graphqlQuery,
                'variables' => $variables,
            ];

            if ($this->graphqlOperationName !== null && $this->graphqlOperationName !== '') {
                $body['operationName'] = $this->graphqlOperationName;
            }

            $spec = new HttpApiRequestSpec(
                method: 'POST',
                url: $url,
                query: $baseQuery,
                headers: $headers['headers'],
                jsonBody: $body,
                secretHeaderNames: $headers['secret_names'],
            );
        } elseif ($this->httpMethod === 'POST') {
            $spec = new HttpApiRequestSpec(
                method: 'POST',
                url: $url,
                query: $baseQuery,
                headers: $headers['headers'],
                jsonBody: $dynamicParams,
                secretHeaderNames: $headers['secret_names'],
            );
        } else {
            $spec = new HttpApiRequestSpec(
                method: 'GET',
                url: $url,
                query: array_merge($baseQuery, $dynamicParams),
                headers: $headers['headers'],
                jsonBody: null,
                secretHeaderNames: $headers['secret_names'],
            );
        }

        if ($this->requestBuilderCallback !== null) {
            $spec = ($this->requestBuilderCallback)($context, $spec);
        }

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildAllowlistedParams(TableQueryContext $context): array
    {
        $state = $context->state;
        $params = [];

        // Allowlisted filters only; unlisted keys are dropped.
        $allowlistedFilters = [];
        foreach ($state->filters as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (! array_key_exists($key, $this->filterableMap)) {
                continue;
            }

            $allowlistedFilters[$this->filterableMap[$key]] = $value;
        }

        if ($allowlistedFilters !== []) {
            if ($this->filterMapperCallback !== null) {
                $mapped = ($this->filterMapperCallback)($allowlistedFilters, $context);
                if (is_array($mapped)) {
                    $params = array_merge($params, $mapped);
                }
            } else {
                $params = array_merge($params, $allowlistedFilters);
            }
        }

        // Allowlisted sorts only; unlisted columns are dropped.
        $allowlistedSorts = [];
        foreach ($state->sort as $clause) {
            if (! array_key_exists($clause->column, $this->sortableMap)) {
                continue;
            }

            $allowlistedSorts[] = new SortClause($this->sortableMap[$clause->column], $clause->direction);
        }

        if ($allowlistedSorts !== []) {
            $params = array_merge($params, $this->formatSortParams($allowlistedSorts, $context));
        }

        // Opt-in search parameter.
        $search = trim($state->search);
        if ($this->searchParamName !== false && $search !== '') {
            $params[$this->searchParamName] = $search;
        }

        // Pagination parameters per configured strategy.
        $perPage = max(1, $state->perPage);
        $page = max(1, $state->page);

        if ($this->paginationStrategy === 'page') {
            $params[$this->paginationParams['page'] ?? 'page'] = $page;
            $params[$this->paginationParams['per_page'] ?? 'per_page'] = $perPage;
        } elseif ($this->paginationStrategy === 'offset') {
            if ($context->config->getPaginationMode() === PaginationMode::None && $context->config->isVirtualized()) {
                $offset = max(0, $state->rangeOffset ?? 0);
                $limit = max(1, $state->rangeLimit ?? $context->config->getVirtualChunkSize());
            } else {
                $offset = ($page - 1) * $perPage;
                $limit = $perPage;
            }

            $params[$this->paginationParams['offset'] ?? 'offset'] = $offset;
            $params[$this->paginationParams['limit'] ?? 'limit'] = $limit;
        } elseif ($this->paginationStrategy === 'cursor') {
            $params[$this->paginationParams['limit'] ?? 'limit'] = $perPage;
            if ($state->cursor !== null && $state->cursor !== '') {
                $params[$this->paginationParams['cursor'] ?? 'cursor'] = $state->cursor;
            }
        }

        return $params;
    }

    /**
     * @param  list<SortClause>  $sorts
     * @return array<string, mixed>
     */
    protected function formatSortParams(array $sorts, TableQueryContext $context): array
    {
        if ($this->sortFormatSpec instanceof Closure) {
            $result = ($this->sortFormatSpec)($sorts, $this->sortableMap, $context);

            return is_array($result) ? $result : [];
        }

        if ($this->sortFormatSpec === 'colon') {
            $parts = array_map(
                static fn (SortClause $s): string => "{$s->column}:{$s->direction}",
                $sorts,
            );

            return [$this->sortParamName => implode(',', $parts)];
        }

        if ($this->sortFormatSpec === 'separate_params') {
            $first = $sorts[0];

            return [
                $this->sortParamName => $first->column,
                $this->sortDirectionParamName => $first->direction,
            ];
        }

        // 'comma_prefix' (default): -created_at,name
        $parts = array_map(
            static fn (SortClause $s): string => ($s->direction === 'desc' ? '-' : '').$s->column,
            $sorts,
        );

        return [$this->sortParamName => implode(',', $parts)];
    }

    /**
     * @return array{json: array<string, mixed>, response: Response|null, status: int, bytes: int, cache_hit: bool, extracted: HttpApiExtractedPage|null}
     */
    protected function executeWithCacheAndMemo(
        HttpApiRequestSpec $spec,
        TableQueryContext $context,
        string $operation,
    ): array {
        $memoBucket = $this->requestMemo[$context->request] ?? [];
        $memoId = $this->computeMemoKey($spec, $operation);

        if (array_key_exists($memoId, $memoBucket)) {
            /** @var array{json: array<string, mixed>, response: Response|null, status: int, bytes: int, cache_hit: bool, extracted: HttpApiExtractedPage|null} $cached */
            $cached = $memoBucket[$memoId];

            return $cached;
        }

        $hasExtractor = $this->responseExtractorCallback !== null && $operation !== 'find_row';
        $sanitizedUrl = HttpApiRequestSpec::sanitizeUrlForDebug($spec->url);
        $tableName = $context->table->name();
        $cacheKeys = $this->cacheTtlSeconds > 0 ? $this->buildCacheKeys($spec, $context, $operation) : null;
        $cacheRepo = $cacheKeys !== null ? $this->resolveCacheRepository() : null;

        if ($cacheKeys !== null && $cacheRepo !== null) {
            $hit = $cacheRepo->get($cacheKeys['fresh']);
            if (is_array($hit) && isset($hit['json']) && is_array($hit['json'])) {
                $hitExtracted = $hasExtractor ? $this->deserializeExtractedPage($hit['extracted'] ?? null) : null;

                if (! $hasExtractor || $hitExtracted !== null) {
                    $result = [
                        'json' => $hit['json'],
                        'response' => null,
                        'status' => isset($hit['status']) && is_int($hit['status']) ? $hit['status'] : 200,
                        'bytes' => isset($hit['bytes']) && is_int($hit['bytes']) ? $hit['bytes'] : 0,
                        'cache_hit' => true,
                        'extracted' => $hitExtracted,
                    ];

                    $memoBucket[$memoId] = $result;
                    $this->requestMemo[$context->request] = $memoBucket;

                    $this->dispatchObservabilityEvent(new HttpApiDataSourceRequested(
                        tableName: $tableName,
                        method: $spec->method,
                        url: $sanitizedUrl,
                        operation: $operation,
                        statusCode: $result['status'],
                        durationMs: 0.0,
                        cacheHit: true,
                        responseBytes: $result['bytes'],
                        redirectCount: 0,
                        errorReason: null,
                    ));

                    return $result;
                }
            }
        }

        $startedAt = hrtime(true);
        $secretValues = $this->collectSecretValues($spec);
        /** @var array{redirect_count: int, response_bytes: int, attempts: int, retry_count: int} $metrics */
        $metrics = [
            'redirect_count' => 0,
            'response_bytes' => 0,
            'attempts' => 0,
            'retry_count' => 0,
        ];

        try {
            $live = $this->sendWithRedirectsAndRetries($spec, $context, $operation, $secretValues, $metrics);
        } catch (UnsafeOutboundUrlException $e) {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->dispatchObservabilityEvent(new HttpApiDataSourceRequested(
                tableName: $tableName,
                method: $spec->method,
                url: $sanitizedUrl,
                operation: $operation,
                statusCode: null,
                durationMs: $durationMs,
                cacheHit: false,
                responseBytes: $metrics['response_bytes'],
                redirectCount: $metrics['redirect_count'],
                errorReason: $e->reason,
            ));

            // Never fall back to stale cache or retry on SSRF violations.
            throw $e;
        } catch (HttpApiDataSourceException $e) {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->dispatchObservabilityEvent(new HttpApiDataSourceRequested(
                tableName: $tableName,
                method: $spec->method,
                url: $sanitizedUrl,
                operation: $operation,
                statusCode: $e->statusCode,
                durationMs: $durationMs,
                cacheHit: false,
                responseBytes: $metrics['response_bytes'],
                redirectCount: $metrics['redirect_count'],
                errorReason: $e->reason,
            ));

            if (
                $cacheKeys !== null
                && $cacheRepo !== null
                && $this->cacheStaleTtlSeconds !== null
                && $this->cacheStaleTtlSeconds > 0
                && in_array($e->reason, self::FALLBACK_ELIGIBLE_REASONS, true)
            ) {
                $stale = $cacheRepo->get($cacheKeys['stale']);
                if (is_array($stale) && isset($stale['json']) && is_array($stale['json'])) {
                    $staleExtracted = $hasExtractor ? $this->deserializeExtractedPage($stale['extracted'] ?? null) : null;

                    if (! $hasExtractor || $staleExtracted !== null) {
                        $storedAt = isset($stale['stored_at']) && is_int($stale['stored_at']) ? $stale['stored_at'] : null;
                        $staleAge = $storedAt !== null ? max(0, time() - $storedAt) : null;

                        $this->dispatchObservabilityEvent(new HttpApiDataSourceFallbackUsed(
                            tableName: $tableName,
                            method: $spec->method,
                            url: $sanitizedUrl,
                            reason: $e->reason,
                            statusCode: $e->statusCode,
                            staleAgeSeconds: $staleAge,
                        ));

                        $this->logFallbackWarning(
                            tableName: $tableName,
                            method: $spec->method,
                            sanitizedUrl: $sanitizedUrl,
                            operation: $operation,
                            reason: $e->reason,
                            statusCode: $e->statusCode,
                            staleAgeSeconds: $staleAge,
                            metrics: $metrics,
                        );

                        $fallback = [
                            'json' => $stale['json'],
                            'response' => null,
                            'status' => isset($stale['status']) && is_int($stale['status']) ? $stale['status'] : 200,
                            'bytes' => isset($stale['bytes']) && is_int($stale['bytes']) ? $stale['bytes'] : 0,
                            'cache_hit' => true,
                            'extracted' => $staleExtracted,
                        ];

                        $memoBucket[$memoId] = $fallback;
                        $this->requestMemo[$context->request] = $memoBucket;

                        return $fallback;
                    }
                }
            }

            throw $e;
        }

        $durationMs = (hrtime(true) - $startedAt) / 1_000_000;

        $this->dispatchObservabilityEvent(new HttpApiDataSourceRequested(
            tableName: $tableName,
            method: $spec->method,
            url: $sanitizedUrl,
            operation: $operation,
            statusCode: $live['status'],
            durationMs: $durationMs,
            cacheHit: false,
            responseBytes: $live['bytes'],
            redirectCount: $live['redirects'],
            errorReason: null,
        ));

        $extracted = $hasExtractor ? $this->extractPage($live['json'], $live['response'], $context) : null;

        if ($cacheKeys !== null && $cacheRepo !== null) {
            $storedPayload = [
                'json' => $live['json'],
                'status' => $live['status'],
                'bytes' => $live['bytes'],
                'stored_at' => time(),
            ];

            if ($extracted !== null) {
                $storedPayload['extracted'] = $this->serializeExtractedPage($extracted);
            }

            $cacheRepo->put($cacheKeys['fresh'], $storedPayload, $this->cacheTtlSeconds);

            if ($this->cacheStaleTtlSeconds !== null && $this->cacheStaleTtlSeconds > 0) {
                $cacheRepo->put($cacheKeys['stale'], $storedPayload, $this->cacheTtlSeconds + $this->cacheStaleTtlSeconds);
            }
        }

        $result = [
            'json' => $live['json'],
            'response' => $live['response'],
            'status' => $live['status'],
            'bytes' => $live['bytes'],
            'cache_hit' => false,
            'extracted' => $extracted,
        ];

        $memoBucket[$memoId] = $result;
        $this->requestMemo[$context->request] = $memoBucket;

        return $result;
    }

    /**
     * @param  list<string>  $secretValues
     * @param  array{redirect_count: int, response_bytes: int, attempts: int, retry_count: int}  $metrics
     * @return array{json: array<string, mixed>, response: Response, status: int, bytes: int, redirects: int}
     */
    protected function sendWithRedirectsAndRetries(
        HttpApiRequestSpec $spec,
        TableQueryContext $context,
        string $operation,
        array $secretValues,
        array &$metrics = [
            'redirect_count' => 0,
            'response_bytes' => 0,
            'attempts' => 0,
            'retry_count' => 0,
        ],
    ): array {
        $guard = $this->resolveUrlGuard();
        $policy = $this->buildOutboundPolicy();
        $maxBytes = $this->effectiveMaxResponseBytes();
        $configAllowedHosts = $this->configAllowedHosts();

        $current = $this->validateOutboundUrl($guard, $spec->url, $policy, $configAllowedHosts);
        $currentMethod = $spec->method;
        $currentQuery = $spec->query;
        $currentHeaders = $spec->headers;
        $currentSecretHeaders = $spec->secretHeaderNames;
        $currentJsonBody = $spec->jsonBody;
        $redirectCount = 0;
        $authStripped = false;

        while (true) {
            $response = $this->executeHopWithRetries(
                validatedUrl: $current,
                method: $currentMethod,
                query: $currentQuery,
                headers: $currentHeaders,
                jsonBody: $currentJsonBody,
                context: $context,
                maxBytes: $maxBytes,
                secretValues: $secretValues,
                stripAuth: $authStripped,
                metrics: $metrics,
            );

            $status = $response->status();

            if ($this->isRedirectStatus($status)) {
                $location = $response->header('Location');
                if ($location !== '') {
                    $next = $guard->validateRedirect($current, $location, $policy, $redirectCount);
                    if ($configAllowedHosts !== []) {
                        $guard->validate($next->url, $this->buildGlobalHostConstraintPolicy($policy, $configAllowedHosts));
                    }

                    $redirectCount++;
                    $metrics['redirect_count'] = $redirectCount;

                    if (! $current->isSameOrigin($next)) {
                        $authStripped = true;
                        $currentHeaders = $this->stripSecretHeaders($currentHeaders, $currentSecretHeaders);
                    }

                    if ($status === 303 || (in_array($status, [301, 302], true) && $currentMethod === 'POST')) {
                        $currentMethod = 'GET';
                        $currentJsonBody = null;
                    }

                    $currentQuery = [];
                    $current = $next;

                    continue;
                }
            }

            break;
        }

        $status = $response->status();
        if (! $response->successful()) {
            $rawErrorBody = $response->body();
            $errorContentLength = trim($response->header('Content-Length'));
            $metrics['response_bytes'] = $rawErrorBody !== ''
                ? strlen($rawErrorBody)
                : ($errorContentLength !== '' && ctype_digit($errorContentLength) ? (int) $errorContentLength : 0);

            throw new HttpApiDataSourceException(
                sprintf(
                    'Upstream HTTP request to [%s] failed with status %d.',
                    HttpApiRequestSpec::sanitizeUrlForDebug($current->url),
                    $status,
                ),
                HttpApiDataSourceException::REASON_HTTP_ERROR,
                $status,
            );
        }

        $contentLength = trim($response->header('Content-Length'));
        if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
            $metrics['response_bytes'] = (int) $contentLength;

            throw new HttpApiDataSourceException(
                sprintf('Upstream HTTP response exceeded the maximum allowed size of %d bytes.', $maxBytes),
                HttpApiDataSourceException::REASON_RESPONSE_TOO_LARGE,
                $status,
            );
        }

        $rawBody = $response->body();
        $byteLength = strlen($rawBody);
        $metrics['response_bytes'] = $byteLength;
        if ($byteLength > $maxBytes) {
            throw new HttpApiDataSourceException(
                sprintf('Upstream HTTP response exceeded the maximum allowed size of %d bytes.', $maxBytes),
                HttpApiDataSourceException::REASON_RESPONSE_TOO_LARGE,
                $status,
            );
        }

        if ($rawBody === '') {
            throw new HttpApiDataSourceException(
                'Upstream HTTP response body was empty.',
                HttpApiDataSourceException::REASON_INVALID_JSON,
                $status,
            );
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new HttpApiDataSourceException(
                'Upstream HTTP response did not contain valid JSON.',
                HttpApiDataSourceException::REASON_INVALID_JSON,
                $status,
                0,
                null,
            );
        }

        if (! is_array($decoded)) {
            throw new HttpApiDataSourceException(
                'Upstream HTTP response JSON payload must be an object or array.',
                HttpApiDataSourceException::REASON_INVALID_RESPONSE,
                $status,
            );
        }

        if ($this->graphqlQuery !== null && $this->strictGraphqlErrors && $operation !== 'find_row') {
            $errors = $decoded['errors'] ?? null;
            if (is_array($errors) && $errors !== []) {
                $firstMessage = is_array($errors[0] ?? null) && is_string($errors[0]['message'] ?? null)
                    ? $this->redactSecrets($errors[0]['message'], $secretValues)
                    : 'GraphQL upstream returned errors.';
                $safeMessage = mb_substr($firstMessage, 0, 200);

                throw new HttpApiDataSourceException(
                    sprintf('GraphQL request failed: %s', $safeMessage),
                    HttpApiDataSourceException::REASON_GRAPHQL_ERROR,
                    $status,
                );
            }
        }

        return [
            'json' => $decoded,
            'response' => $response,
            'status' => $status,
            'bytes' => $byteLength,
            'redirects' => $redirectCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $jsonBody
     * @param  list<string>  $secretValues
     * @param  array{redirect_count: int, response_bytes: int, attempts: int, retry_count: int}  $metrics
     */
    protected function executeHopWithRetries(
        ValidatedOutboundUrl $validatedUrl,
        string $method,
        array $query,
        array $headers,
        ?array $jsonBody,
        TableQueryContext $context,
        int $maxBytes,
        array $secretValues,
        bool $stripAuth,
        array &$metrics = [
            'redirect_count' => 0,
            'response_bytes' => 0,
            'attempts' => 0,
            'retry_count' => 0,
        ],
    ): Response {
        $timeout = $this->effectiveTimeoutSeconds();
        $connectTimeout = min($this->effectiveConnectTimeoutSeconds(), $timeout);
        $maxAttempts = 1 + $this->retryTimes;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $metrics['attempts']++;
            if ($attempt > 1) {
                $metrics['retry_count']++;
            }

            $options = array_merge($validatedUrl->httpClientOptions(), [
                'on_headers' => static function (ResponseInterface $psrResponse) use ($maxBytes, &$metrics): void {
                    $length = trim($psrResponse->getHeaderLine('Content-Length'));
                    if ($length !== '' && ctype_digit($length) && (int) $length > $maxBytes) {
                        $metrics['response_bytes'] = (int) $length;

                        throw new HttpApiDataSourceException(
                            sprintf('Upstream HTTP response exceeded the maximum allowed size of %d bytes.', $maxBytes),
                            HttpApiDataSourceException::REASON_RESPONSE_TOO_LARGE,
                        );
                    }
                },
                'progress' => static function (int|float $downloadTotal, int|float $downloadedBytes) use ($maxBytes, &$metrics): void {
                    if ($downloadTotal > $maxBytes || $downloadedBytes > $maxBytes) {
                        $observed = (int) max($downloadTotal, $downloadedBytes);
                        if ($observed > $metrics['response_bytes']) {
                            $metrics['response_bytes'] = $observed;
                        }

                        throw new HttpApiDataSourceException(
                            sprintf('Upstream HTTP response exceeded the maximum allowed size of %d bytes.', $maxBytes),
                            HttpApiDataSourceException::REASON_RESPONSE_TOO_LARGE,
                        );
                    }
                },
            ]);

            $pending = Http::timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->withHeaders($headers)
                ->withOptions($options);

            if (! $stripAuth && $this->authenticateCallback !== null) {
                $configured = ($this->authenticateCallback)($pending, $context);
                if ($configured instanceof PendingRequest) {
                    $pending = $configured;
                }
            }

            try {
                if ($method === 'POST') {
                    if ($query !== []) {
                        $pending = $pending->withQueryParameters($query);
                    }

                    $response = $jsonBody !== null
                        ? $pending->asJson()->post($validatedUrl->url, $jsonBody)
                        : $pending->post($validatedUrl->url);
                } else {
                    $response = $query !== []
                        ? $pending->get($validatedUrl->url, $query)
                        : $pending->get($validatedUrl->url);
                }
            } catch (UnsafeOutboundUrlException $e) {
                throw $e;
            } catch (HttpApiDataSourceException $e) {
                throw $e;
            } catch (ConnectionException|RequestException|Throwable $e) {
                $inner = $this->findPreviousException($e, HttpApiDataSourceException::class);
                if ($inner !== null) {
                    throw $inner;
                }

                $innerSsrf = $this->findPreviousException($e, UnsafeOutboundUrlException::class);
                if ($innerSsrf !== null) {
                    throw $innerSsrf;
                }

                $shouldRetry = $attempt < $maxAttempts && $this->shouldRetryOutcome($e, $attempt);
                if ($shouldRetry) {
                    $this->backoffSleep($attempt, $e instanceof RequestException ? $e->response : null);

                    continue;
                }

                $safeMsg = $this->redactSecrets($e->getMessage(), $secretValues);
                $safeMsg = str_replace($validatedUrl->url, HttpApiRequestSpec::sanitizeUrlForDebug($validatedUrl->url), $safeMsg);

                throw new HttpApiDataSourceException(
                    sprintf(
                        'Upstream HTTP request to [%s] failed: %s',
                        HttpApiRequestSpec::sanitizeUrlForDebug($validatedUrl->url),
                        mb_substr($safeMsg, 0, 200),
                    ),
                    HttpApiDataSourceException::REASON_REQUEST_FAILED,
                );
            }

            if ($attempt < $maxAttempts && $this->shouldRetryOutcome($response, $attempt)) {
                $this->backoffSleep($attempt, $response);

                continue;
            }

            return $response;
        }

        throw new HttpApiDataSourceException(
            'Upstream HTTP request exhausted retries.',
            HttpApiDataSourceException::REASON_REQUEST_FAILED,
        );
    }

    protected function shouldRetryOutcome(Throwable|Response $outcome, int $attempt): bool
    {
        if ($outcome instanceof UnsafeOutboundUrlException) {
            return false;
        }

        if ($outcome instanceof HttpApiDataSourceException) {
            return false;
        }

        if ($this->retryWhenCallback !== null) {
            return (bool) ($this->retryWhenCallback)($outcome, $attempt);
        }

        if ($outcome instanceof ConnectionException) {
            return true;
        }

        if ($outcome instanceof Response) {
            $status = $outcome->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    protected function backoffSleep(int $attempt, ?Response $response = null): void
    {
        if ($response !== null) {
            $retryAfterMs = $this->parseRetryAfterMs($response);
            if ($retryAfterMs !== null) {
                if ($retryAfterMs > 0) {
                    usleep($retryAfterMs * 1000);
                }

                return;
            }
        }

        if ($this->retrySleepMs <= 0) {
            return;
        }

        $baseMs = min($this->retrySleepMs * (2 ** max(0, $attempt - 1)), 10_000);
        $halfMs = intdiv($baseMs, 2);
        $delayMs = $halfMs + random_int(0, $baseMs - $halfMs);

        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    protected function parseRetryAfterMs(Response $response): ?int
    {
        if (! in_array($response->status(), [429, 503], true)) {
            return null;
        }

        $header = trim($response->header('Retry-After'));
        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            $trimmedDigits = ltrim($header, '0');
            if ($trimmedDigits === '') {
                return 0;
            }

            if (strlen($trimmedDigits) > 1 || (int) $trimmedDigits >= 5) {
                return 5_000;
            }

            return ((int) $trimmedDigits) * 1000;
        }

        $timestamp = strtotime($header);
        if ($timestamp === false) {
            return null;
        }

        $deltaSeconds = $timestamp - time();
        if ($deltaSeconds <= 0) {
            return 0;
        }

        return $deltaSeconds >= 5 ? 5_000 : $deltaSeconds * 1000;
    }

    /**
     * @return array{
     *     rows: list<mixed>,
     *     total: int|null,
     *     next_cursor: string|null,
     *     prev_cursor: string|null,
     *     has_more: bool|null,
     *     has_previous: bool|null,
     *     total_is_estimate: bool,
     *     total_capped: bool,
     * }
     */
    protected function serializeExtractedPage(HttpApiExtractedPage $page): array
    {
        return [
            'rows' => array_values($page->rows),
            'total' => $page->total,
            'next_cursor' => $page->nextCursor,
            'prev_cursor' => $page->prevCursor,
            'has_more' => $page->hasMore,
            'has_previous' => $page->hasPrevious,
            'total_is_estimate' => $page->totalIsEstimate,
            'total_capped' => $page->totalCapped,
        ];
    }

    protected function deserializeExtractedPage(mixed $data): ?HttpApiExtractedPage
    {
        if (! is_array($data) || ! isset($data['rows']) || ! is_array($data['rows'])) {
            return null;
        }

        return new HttpApiExtractedPage(
            rows: array_values($data['rows']),
            total: isset($data['total']) && is_int($data['total']) ? $data['total'] : null,
            nextCursor: isset($data['next_cursor']) && is_string($data['next_cursor']) ? $data['next_cursor'] : null,
            prevCursor: isset($data['prev_cursor']) && is_string($data['prev_cursor']) ? $data['prev_cursor'] : null,
            hasMore: isset($data['has_more']) && is_bool($data['has_more']) ? $data['has_more'] : null,
            hasPrevious: isset($data['has_previous']) && is_bool($data['has_previous']) ? $data['has_previous'] : null,
            totalIsEstimate: isset($data['total_is_estimate']) && is_bool($data['total_is_estimate']) ? $data['total_is_estimate'] : false,
            totalCapped: isset($data['total_capped']) && is_bool($data['total_capped']) ? $data['total_capped'] : false,
        );
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractPage(array $json, ?Response $response, TableQueryContext $context): HttpApiExtractedPage
    {
        if ($this->responseExtractorCallback !== null && $response !== null) {
            $extracted = ($this->responseExtractorCallback)($json, $response, $context);
            if (! $extracted instanceof HttpApiExtractedPage) {
                throw new InvalidArgumentException(sprintf(
                    'extractResponseUsing callback must return an instance of %s.',
                    HttpApiExtractedPage::class,
                ));
            }

            return $extracted;
        }

        $rawRows = $this->dataPath === '' ? $json : data_get($json, $this->dataPath);
        if (! is_array($rawRows)) {
            $rows = [];
        } elseif (array_is_list($rawRows)) {
            $rows = $rawRows;
        } else {
            $rows = array_values($rawRows);
        }

        $totalRaw = $this->totalPath !== null && $this->totalPath !== '' ? data_get($json, $this->totalPath) : null;
        $total = is_numeric($totalRaw) ? max(0, (int) $totalRaw) : null;

        $nextCursorRaw = $this->nextCursorPath !== null && $this->nextCursorPath !== '' ? data_get($json, $this->nextCursorPath) : null;
        $nextCursor = is_string($nextCursorRaw) && $nextCursorRaw !== '' ? $nextCursorRaw : null;

        $prevCursorRaw = $this->prevCursorPath !== null && $this->prevCursorPath !== '' ? data_get($json, $this->prevCursorPath) : null;
        $prevCursor = is_string($prevCursorRaw) && $prevCursorRaw !== '' ? $prevCursorRaw : null;

        $hasMoreRaw = $this->hasMorePath !== null && $this->hasMorePath !== '' ? data_get($json, $this->hasMorePath) : null;
        $hasMore = is_bool($hasMoreRaw) ? $hasMoreRaw : null;

        return new HttpApiExtractedPage(
            rows: $rows,
            total: $total,
            nextCursor: $nextCursor,
            prevCursor: $prevCursor,
            hasMore: $hasMore,
        );
    }

    /**
     * @return DataSourceResult<TRow>
     */
    protected function buildDataSourceResult(HttpApiExtractedPage $extracted, TableQueryContext $context): DataSourceResult
    {
        /** @var list<TRow> $mapped */
        $mapped = [];
        foreach ($extracted->rows as $row) {
            $mapped[] = $this->mapRowIfArray($row, $context);
        }

        $collection = new Collection($mapped);
        $configuredMode = $context->config->getPaginationMode();
        $perPage = max(1, $context->state->perPage);
        $page = max(1, $context->state->page);

        if ($this->paginationStrategy === 'cursor') {
            $mode = $configuredMode === PaginationMode::LoadMore ? PaginationMode::LoadMore : PaginationMode::Cursor;
            $hasMore = $extracted->hasMore ?? ($extracted->nextCursor !== null && $extracted->nextCursor !== '');
            $hasPrevious = $extracted->hasPrevious ?? (($extracted->prevCursor !== null && $extracted->prevCursor !== '') || ($context->state->cursor !== null && $context->state->cursor !== ''));

            return new DataSourceResult(
                rows: $collection,
                mode: $mode,
                currentPage: null,
                perPage: $perPage,
                total: $extracted->total,
                totalIsEstimate: $extracted->totalIsEstimate,
                totalCapped: $extracted->totalCapped,
                lastPage: null,
                from: null,
                to: null,
                nextCursor: $extracted->nextCursor,
                prevCursor: $extracted->prevCursor,
                hasMore: $hasMore,
                hasPrevious: $hasPrevious,
            );
        }

        if ($this->paginationStrategy === 'none') {
            if ($configuredMode === PaginationMode::None) {
                if ($context->config->isVirtualized()) {
                    $offset = max(0, $context->state->rangeOffset ?? 0);
                    $limit = max(1, $context->state->rangeLimit ?? $context->config->getVirtualChunkSize());
                    $total = $collection->count();
                    /** @var Collection<int, TRow> $slice */
                    $slice = $offset < $total ? $collection->slice($offset, $limit)->values() : new Collection;

                    return DataSourceResult::virtualRange($slice, $offset, $limit, $total);
                }

                $count = $collection->count();

                return new DataSourceResult(
                    rows: $collection,
                    mode: PaginationMode::None,
                    currentPage: 1,
                    perPage: $count,
                    total: $extracted->total ?? $count,
                    totalIsEstimate: $extracted->totalIsEstimate,
                    totalCapped: $extracted->totalCapped,
                    lastPage: 1,
                    from: $count > 0 ? 1 : null,
                    to: $count > 0 ? $count : null,
                    hasMore: false,
                    hasPrevious: false,
                );
            }

            $total = $collection->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $effectivePage = $configuredMode === PaginationMode::Simple ? $page : ($context->config->shouldClampOutOfRangePage() && $page > $lastPage ? $lastPage : $page);
            $offset = ($effectivePage - 1) * $perPage;
            /** @var Collection<int, TRow> $slice */
            $slice = $collection->slice($offset, $perPage)->values();
            $count = $slice->count();
            $from = $count > 0 ? $offset + 1 : null;
            $to = $count > 0 ? ($from + $count - 1) : null;

            return new DataSourceResult(
                rows: $slice,
                mode: $configuredMode === PaginationMode::Simple ? PaginationMode::Simple : PaginationMode::Offset,
                currentPage: $effectivePage,
                perPage: $perPage,
                total: $configuredMode === PaginationMode::Simple ? null : $total,
                totalIsEstimate: $extracted->totalIsEstimate,
                totalCapped: $extracted->totalCapped,
                lastPage: $configuredMode === PaginationMode::Simple ? null : $lastPage,
                from: $from,
                to: $to,
                hasMore: $effectivePage < $lastPage,
                hasPrevious: $effectivePage > 1,
            );
        }

        // 'page' or 'offset' strategy
        if ($configuredMode === PaginationMode::None && $context->config->isVirtualized()) {
            $offset = max(0, $context->state->rangeOffset ?? 0);
            $limit = max(1, $context->state->rangeLimit ?? $context->config->getVirtualChunkSize());
            $total = $extracted->total ?? ($offset + $collection->count());

            return DataSourceResult::virtualRange($collection, $offset, $limit, $total);
        }

        $count = $collection->count();
        $mode = $configuredMode === PaginationMode::Simple ? PaginationMode::Simple : PaginationMode::Offset;
        $total = $mode === PaginationMode::Simple ? null : $extracted->total;
        $lastPage = $total !== null ? max(1, (int) ceil($total / $perPage)) : null;
        $from = $count > 0 ? (($page - 1) * $perPage) + 1 : null;
        $to = $count > 0 ? ($from + $count - 1) : null;
        $hasMore = $extracted->hasMore ?? ($lastPage !== null ? $page < $lastPage : $count >= $perPage);
        $hasPrevious = $extracted->hasPrevious ?? ($page > 1);

        return new DataSourceResult(
            rows: $collection,
            mode: $mode,
            currentPage: $page,
            perPage: $perPage,
            total: $total,
            totalIsEstimate: $extracted->totalIsEstimate,
            totalCapped: $extracted->totalCapped,
            lastPage: $lastPage,
            from: $from,
            to: $to,
            hasMore: $hasMore,
            hasPrevious: $hasPrevious,
        );
    }

    /**
     * @return TRow
     */
    protected function mapRowIfArray(mixed $row, TableQueryContext $context): mixed
    {
        if (is_array($row)) {
            return $this->mapSingleRow($row, $context);
        }

        /** @var TRow $row */
        return $row;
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

    /**
     * @return array{headers: array<string, string>, secret_names: list<string>}
     */
    protected function resolveConfiguredHeaders(TableQueryContext $context): array
    {
        $headers = [];
        $secretNames = [];

        foreach ($this->configuredHeaders as $name => $entry) {
            $value = $entry['value'] instanceof Closure ? ($entry['value'])($context) : $entry['value'];
            $headers[$name] = (string) $value;
            if ($entry['secret'] || HttpApiRequestSpec::isSensitiveHeaderName($name)) {
                $secretNames[] = strtolower($name);
            }
        }

        if ($this->bearerTokenValue !== null) {
            $token = $this->bearerTokenValue instanceof Closure
                ? (string) ($this->bearerTokenValue)($context)
                : $this->bearerTokenValue;

            if ($token !== '') {
                $headers['Authorization'] = "Bearer {$token}";
                $secretNames[] = 'authorization';
            }
        } elseif ($this->basicAuthUsername !== null && $this->basicAuthPassword !== null) {
            $encoded = base64_encode("{$this->basicAuthUsername}:{$this->basicAuthPassword}");
            $headers['Authorization'] = "Basic {$encoded}";
            $secretNames[] = 'authorization';
        }

        return [
            'headers' => $headers,
            'secret_names' => array_values(array_unique($secretNames)),
        ];
    }

    /**
     * @param  array<string, mixed>  $urlQuery
     * @return array<string, mixed>
     */
    protected function resolveBaseQueryParams(array $urlQuery, TableQueryContext $context): array
    {
        $params = $this->baseQueryParams instanceof Closure
            ? ($this->baseQueryParams)($context)
            : $this->baseQueryParams;

        return is_array($params) ? array_merge($urlQuery, $params) : $urlQuery;
    }

    /**
     * @return array{origin: string, path: string, query: array<string, mixed>}
     */
    protected function splitBaseUrl(): array
    {
        $parts = parse_url(trim($this->baseUrl));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeOutboundUrlException('HttpApiDataSource base URL is malformed.', 'invalid_url');
        }

        $scheme = $parts['scheme'];
        $authority = '';
        if (isset($parts['user'])) {
            $authority .= $parts['user'];
            if (isset($parts['pass'])) {
                $authority .= ':'.$parts['pass'];
            }
            $authority .= '@';
        }
        $authority .= $parts['host'];
        if (isset($parts['port'])) {
            $authority .= ':'.$parts['port'];
        }

        $query = [];
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $query);
        }

        return [
            'origin' => "{$scheme}://{$authority}",
            'path' => isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '',
            'query' => $query,
        ];
    }

    protected function joinUrlPath(string $origin, string $basePath, string $endpointPath): string
    {
        $cleanBase = rtrim($basePath, '/');
        $cleanEndpoint = ltrim($endpointPath, '/');

        if ($cleanEndpoint === '') {
            return $endpointPath === '/' && $cleanBase === ''
                ? "{$origin}/"
                : $origin.$cleanBase;
        }

        return "{$origin}{$cleanBase}/{$cleanEndpoint}";
    }

    protected function assertSafePath(string $path, string $label): void
    {
        if ($path === '') {
            return;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new InvalidArgumentException(sprintf('HttpApiDataSource %s contains control characters.', $label));
        }

        if (str_contains($path, '\\') || str_contains($path, '@')) {
            throw new InvalidArgumentException(sprintf('HttpApiDataSource %s contains disallowed characters.', $label));
        }

        if (str_starts_with($path, '//') || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $path) === 1) {
            throw new InvalidArgumentException(sprintf('HttpApiDataSource %s cannot override scheme or host.', $label));
        }

        $pathOnly = explode('?', explode('#', $path, 2)[0], 2)[0];
        foreach ([$pathOnly, rawurldecode($pathOnly)] as $candidate) {
            foreach (explode('/', $candidate) as $segment) {
                if ($segment === '..') {
                    throw new InvalidArgumentException(sprintf('HttpApiDataSource %s cannot contain parent path traversal segments.', $label));
                }
            }
        }
    }

    protected function encodePathSegmentStrict(string $value): string
    {
        if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new HttpApiDataSourceException(
                'Row identifier cannot be empty or contain control characters.',
                HttpApiDataSourceException::REASON_UNSAFE_PATH,
            );
        }

        $candidate = $value;
        for ($round = 0; $round < 3; $round++) {
            if (
                $candidate === '.'
                || $candidate === '..'
                || str_contains($candidate, '/')
                || str_contains($candidate, '\\')
                || str_contains($candidate, '?')
                || str_contains($candidate, '#')
                || str_contains($candidate, "\0")
            ) {
                throw new HttpApiDataSourceException(
                    'Row identifier contains disallowed path traversal characters.',
                    HttpApiDataSourceException::REASON_UNSAFE_PATH,
                );
            }

            $decoded = rawurldecode($candidate);
            if ($decoded === $candidate) {
                break;
            }
            $candidate = $decoded;
        }

        return rawurlencode($value);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $secretHeaderNames
     * @return array<string, string>
     */
    protected function stripSecretHeaders(array $headers, array $secretHeaderNames): array
    {
        $filtered = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if (in_array($lower, $secretHeaderNames, true) || HttpApiRequestSpec::isSensitiveHeaderName($lower)) {
                continue;
            }

            $filtered[$name] = $value;
        }

        return $filtered;
    }

    protected function isRedirectStatus(int $status): bool
    {
        return in_array($status, [301, 302, 303, 307, 308], true);
    }

    protected function resolveUrlGuard(): OutboundUrlGuard
    {
        if ($this->urlGuardInstance !== null) {
            return $this->urlGuardInstance;
        }

        if (function_exists('app')) {
            if (app()->bound(OutboundUrlGuard::class)) {
                return app(OutboundUrlGuard::class);
            }

            if (app()->bound(DnsResolver::class)) {
                return new OutboundUrlGuard(app(DnsResolver::class));
            }
        }

        return new OutboundUrlGuard(new NativeDnsResolver);
    }

    protected function buildOutboundPolicy(): OutboundUrlPolicy
    {
        $ssrfProtection = (bool) $this->configGet('tabula.datasources.http.ssrf_protection', true);
        $configAllowHttp = (bool) $this->configGet('tabula.datasources.http.allow_insecure_http', false);
        $requireHttps = ! ($this->allowInsecureHttp && $configAllowHttp);

        $configPortsRaw = $this->configGet('tabula.datasources.http.allowed_ports', [443]);
        $configPorts = [];
        if (is_array($configPortsRaw)) {
            foreach ($configPortsRaw as $port) {
                if (is_int($port) && $port >= 1 && $port <= 65535) {
                    $configPorts[] = $port;
                }
            }
        }

        if (! $requireHttps && $configPorts === [443]) {
            $configPorts = [443, 80];
        }

        if ($this->allowedPorts !== null) {
            $allowedPorts = $configPorts !== []
                ? array_values(array_intersect($configPorts, $this->allowedPorts))
                : $this->allowedPorts;
        } else {
            $allowedPorts = $configPorts !== [] ? $configPorts : ($requireHttps ? [443] : [443, 80]);
        }

        $configMaxRedirects = (int) $this->configGet('tabula.datasources.http.max_redirects', 0);
        $effectiveMaxRedirects = max(0, min($this->maxRedirects ?? $configMaxRedirects, 5));

        return new OutboundUrlPolicy(
            requireHttps: $requireHttps,
            allowedSchemes: $requireHttps ? ['https'] : ['http', 'https'],
            allowedPorts: $allowedPorts,
            allowedHosts: $this->allowedHosts,
            allowPrivateNetworks: ! $ssrfProtection,
            allowRedirects: $effectiveMaxRedirects > 0,
            maxRedirects: $effectiveMaxRedirects,
        );
    }

    /**
     * @return list<string>
     */
    protected function configAllowedHosts(): array
    {
        $raw = $this->configGet('tabula.datasources.http.allowed_hosts');
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $hosts = [];
        foreach ($raw as $host) {
            if (is_string($host) && trim($host) !== '') {
                $hosts[] = rtrim(strtolower(trim($host)), '.');
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * @param  list<string>  $configAllowedHosts
     */
    protected function validateOutboundUrl(
        OutboundUrlGuard $guard,
        string $url,
        OutboundUrlPolicy $policy,
        array $configAllowedHosts,
    ): ValidatedOutboundUrl {
        $validated = $guard->validate($url, $policy);

        if ($configAllowedHosts !== []) {
            $guard->validate($validated->url, $this->buildGlobalHostConstraintPolicy($policy, $configAllowedHosts));
        }

        return $validated;
    }

    /**
     * @param  list<string>  $configAllowedHosts
     */
    protected function buildGlobalHostConstraintPolicy(OutboundUrlPolicy $base, array $configAllowedHosts): OutboundUrlPolicy
    {
        return new OutboundUrlPolicy(
            requireHttps: $base->requireHttps,
            allowedSchemes: $base->allowedSchemes,
            allowedPorts: $base->allowedPorts,
            allowedHosts: $configAllowedHosts,
            allowPrivateNetworks: $base->allowPrivateNetworks,
            allowRedirects: $base->allowRedirects,
            maxRedirects: $base->maxRedirects,
            blockedHosts: $base->blockedHosts,
        );
    }

    protected function effectiveTimeoutSeconds(): int
    {
        $hardMax = $this->hardMaxTimeoutSeconds();
        $default = (int) $this->configGet('tabula.datasources.http.default_timeout_seconds', 10);

        return max(1, min($this->timeoutSeconds ?? $default, $hardMax));
    }

    protected function effectiveConnectTimeoutSeconds(): int
    {
        $hardMax = $this->hardMaxTimeoutSeconds();
        $default = (int) $this->configGet('tabula.datasources.http.default_connect_timeout_seconds', 5);

        return max(1, min($this->connectTimeoutSeconds ?? $default, $hardMax));
    }

    protected function hardMaxTimeoutSeconds(): int
    {
        return max(1, (int) $this->configGet('tabula.datasources.http.hard_max_timeout_seconds', 60));
    }

    protected function effectiveMaxResponseBytes(): int
    {
        $hardMax = $this->hardMaxResponseBytes();
        $default = (int) $this->configGet('tabula.datasources.http.max_response_bytes', 5_242_880);

        return max(1, min($this->maxResponseBytes ?? $default, $hardMax));
    }

    protected function hardMaxResponseBytes(): int
    {
        return max(1, (int) $this->configGet('tabula.datasources.http.hard_max_response_bytes', 20_971_520));
    }

    /**
     * @return array{fresh: string, stale: string}
     */
    protected function buildCacheKeys(HttpApiRequestSpec $spec, TableQueryContext $context, string $operation): array
    {
        $actorPart = 'shared';
        if ($this->cacheVaryByUser) {
            $actorPart = $this->resolveActorCacheIdentity($context->request);
        }

        $tenantScope = $this->resolveTenantCacheIdentity($context->request);

        $portalScope = $context->request->attributes->get('tabula.portal_scope');
        if (is_string($portalScope) && $portalScope !== '') {
            $actorPart .= '|portal:'.$portalScope;
        }

        $nonSecretQuery = $this->stripSensitiveArrayKeys($spec->query);
        $this->recursiveKeySort($nonSecretQuery);

        $body = $spec->jsonBody;
        if (is_array($body)) {
            $this->recursiveKeySort($body);
        }

        $payload = json_encode([
            'table' => $context->table->name(),
            'operation' => $operation,
            'method' => $spec->method,
            'url' => HttpApiRequestSpec::sanitizeUrlForDebug($spec->url),
            'query' => $nonSecretQuery,
            'body' => $body,
            'actor' => $actorPart,
            'tenant' => $tenantScope,
            'has_extractor' => $this->responseExtractorCallback !== null && $operation !== 'find_row',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $hash = hash('sha256', is_string($payload) ? $payload : $spec->method.'|'.$operation);

        return [
            'fresh' => "tabula:http_ds:v1:{$hash}",
            'stale' => "tabula:http_ds:v1:stale:{$hash}",
        ];
    }

    protected function resolveTenantCacheIdentity(Request $request): ?string
    {
        $managerResolver = function_exists('app') && app()->bound(TabulaManager::class)
            ? app(TabulaManager::class)->tenantResolver()
            : null;

        if ($managerResolver !== null) {
            $tenant = OwnerAuthorizationGuard::resolveTenantScope($request, $managerResolver);
            if ($tenant !== null && $tenant !== '') {
                return $tenant;
            }
        }

        return OwnerAuthorizationGuard::resolveTenantScope($request);
    }

    protected function resolveActorCacheIdentity(Request $request): string
    {
        if ($request->attributes->get('tabula.portal_grant') !== null) {
            $portalActor = $request->attributes->get('tabula.actor_id');

            return is_string($portalActor) && $portalActor !== '' ? $portalActor : 'portal';
        }

        if (function_exists('app') && app()->bound(ActorResolver::class)) {
            $resolved = app(ActorResolver::class)->resolve($request);
            if ($resolved !== null && $resolved !== '') {
                return (string) $resolved;
            }
        }

        $user = $request->user();
        if ($user !== null && method_exists($user, 'getAuthIdentifier')) {
            return 'user:'.(string) $user->getAuthIdentifier();
        }

        return 'anon';
    }

    protected function resolveCacheRepository(): ?CacheRepository
    {
        if (! function_exists('app') || ! app()->bound('cache')) {
            return null;
        }

        $store = $this->cacheStore
            ?? $this->configGet('tabula.datasources.http.cache_store')
            ?? $this->configGet('tabula.cache.store');

        return is_string($store) && $store !== '' ? Cache::store($store) : Cache::store();
    }

    protected function computeMemoKey(HttpApiRequestSpec $spec, string $operation): string
    {
        $query = $spec->query;
        $this->recursiveKeySort($query);

        $headers = $spec->headers;
        ksort($headers);

        $body = $spec->jsonBody;
        if (is_array($body)) {
            $this->recursiveKeySort($body);
        }

        $encoded = json_encode([
            'op' => $operation,
            'method' => $spec->method,
            'url' => $spec->url,
            'query' => $query,
            'headers' => $headers,
            'body' => $body,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', is_string($encoded) ? $encoded : $operation, $this->memoKey);
    }

    /**
     * @return list<string>
     */
    protected function collectSecretValues(HttpApiRequestSpec $spec): array
    {
        $secrets = [];

        foreach ($spec->headers as $name => $value) {
            $lower = strtolower($name);
            if (in_array($lower, $spec->secretHeaderNames, true) || HttpApiRequestSpec::isSensitiveHeaderName($lower)) {
                if (strlen($value) >= 4) {
                    $secrets[] = $value;
                }

                if (preg_match('/^(?:Bearer|Basic)\s+(.+)$/i', $value, $matches) === 1 && strlen($matches[1]) >= 4) {
                    $secrets[] = $matches[1];
                }
            }
        }

        $this->collectSensitiveQuerySecrets($spec->query, $secrets);

        $urlQuery = parse_url($spec->url, PHP_URL_QUERY);
        if (is_string($urlQuery) && $urlQuery !== '') {
            $parsedQuery = [];
            parse_str($urlQuery, $parsedQuery);
            $this->collectSensitiveQuerySecrets($parsedQuery, $secrets);
        }

        if ($this->basicAuthPassword !== null && strlen($this->basicAuthPassword) >= 4) {
            $secrets[] = $this->basicAuthPassword;
        }

        return array_values(array_unique($secrets));
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<string>  $secrets
     */
    private function collectSensitiveQuerySecrets(array $values, array &$secrets, bool $parentSensitive = false): void
    {
        foreach ($values as $key => $value) {
            $isSensitive = $parentSensitive || (is_string($key) && HttpApiRequestSpec::isSensitiveQueryKey($key));

            if (is_array($value)) {
                $this->collectSensitiveQuerySecrets($value, $secrets, $isSensitive);

                continue;
            }

            if (! $isSensitive || is_bool($value) || ! is_scalar($value)) {
                continue;
            }

            $stringValue = (string) $value;
            if (strlen($stringValue) >= 4) {
                $secrets[] = $stringValue;

                $encoded = rawurlencode($stringValue);
                if ($encoded !== $stringValue) {
                    $secrets[] = $encoded;
                }

                $formEncoded = urlencode($stringValue);
                if ($formEncoded !== $stringValue && $formEncoded !== $encoded) {
                    $secrets[] = $formEncoded;
                }
            }
        }
    }

    /**
     * @param  list<string>  $secretValues
     */
    protected function redactSecrets(string $message, array $secretValues): string
    {
        $redacted = $message;
        $sortedSecrets = $secretValues;
        usort($sortedSecrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($sortedSecrets as $secret) {
            if ($secret !== '') {
                $redacted = str_replace($secret, '[REDACTED]', $redacted);
            }
        }

        $redacted = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 [REDACTED]', $redacted) ?? $redacted;
        $redacted = preg_replace_callback(
            '/([?&])([^=&\s]+)=([^&\s#\'")\]]*)/',
            static fn (array $matches): string => HttpApiRequestSpec::isSensitiveQueryKey(urldecode($matches[2]))
                ? $matches[1].$matches[2].'=[REDACTED]'
                : $matches[0],
            $redacted,
        ) ?? $redacted;

        return $redacted;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function stripSensitiveArrayKeys(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && HttpApiRequestSpec::isSensitiveQueryKey($key)) {
                continue;
            }

            $result[$key] = is_array($value) ? $this->stripSensitiveArrayKeys($value) : $value;
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $array
     */
    protected function recursiveKeySort(array &$array): void
    {
        if (! array_is_list($array)) {
            ksort($array);
        }

        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->recursiveKeySort($value);
            }
        }
        unset($value);
    }

    /**
     * @param  list<string>|array<string, string>  $columns
     * @return array<string, string>
     */
    protected function normalizeAliasMap(array $columns): array
    {
        $map = [];
        foreach ($columns as $key => $value) {
            if (is_int($key)) {
                $col = trim((string) $value);
                if ($col !== '') {
                    $map[$col] = $col;
                }
            } else {
                $tableKey = trim($key);
                $upstream = trim((string) $value);
                if ($tableKey !== '' && $upstream !== '') {
                    $map[$tableKey] = $upstream;
                }
            }
        }

        return $map;
    }

    protected function cloneState(TableQueryState $state, int $page, int $perPage, ?string $cursor): TableQueryState
    {
        return new TableQueryState(
            page: $page,
            cursor: $cursor,
            perPage: $perPage,
            sort: $state->sort,
            search: $state->search,
            filters: $state->filters,
            tab: $state->tab,
            filterPresets: $state->filterPresets,
            groupBy: $state->groupBy,
            view: $state->view,
            mode: $state->mode,
            now: $state->now,
            timezone: $state->timezone,
            dateStart: $state->dateStart,
            dateEnd: $state->dateEnd,
            datePeriod: $state->datePeriod,
            rangeOffset: $state->rangeOffset,
            rangeLimit: $state->rangeLimit,
            viewOptions: $state->viewOptions,
            compare: $state->compare,
            compareStart: $state->compareStart,
            compareEnd: $state->compareEnd,
        );
    }

    /**
     * @template TException of Throwable
     *
     * @param  class-string<TException>  $class
     * @return TException|null
     */
    protected function findPreviousException(Throwable $exception, string $class): ?Throwable
    {
        $current = $exception;
        while ($current !== null) {
            if ($current instanceof $class) {
                return $current;
            }
            $current = $current->getPrevious();
        }

        return null;
    }

    protected function dispatchObservabilityEvent(object $event): void
    {
        if (! function_exists('app') || ! app()->bound('events')) {
            return;
        }

        if ($this->configGet('tabula.observability.events', true) !== true) {
            return;
        }

        app('events')->dispatch($event);
    }

    /**
     * @param  array{redirect_count: int, response_bytes: int, attempts: int, retry_count: int}  $metrics
     */
    protected function logFallbackWarning(
        string $tableName,
        string $method,
        string $sanitizedUrl,
        string $operation,
        string $reason,
        ?int $statusCode,
        ?int $staleAgeSeconds,
        array $metrics,
    ): void {
        if (! function_exists('app') || ! app()->bound('log')) {
            return;
        }

        $message = sprintf(
            'HttpApiDataSource served stale fallback for table [%s] (%s %s).',
            $tableName,
            $method,
            $sanitizedUrl,
        );
        $context = [
            'table' => $tableName,
            'method' => $method,
            'url' => $sanitizedUrl,
            'operation' => $operation,
            'reason' => $reason,
            'status_code' => $statusCode,
            'stale_age_seconds' => $staleAgeSeconds,
            'redirect_count' => $metrics['redirect_count'],
            'response_bytes' => $metrics['response_bytes'],
            'attempts' => $metrics['attempts'],
            'retry_count' => $metrics['retry_count'],
        ];

        $channel = $this->configGet('tabula.observability.log_channel');
        if (is_string($channel) && $channel !== '') {
            Log::channel($channel)->warning($message, $context);

            return;
        }

        Log::warning($message, $context);
    }

    protected function configGet(string $key, mixed $default = null): mixed
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return $default;
        }

        return config($key, $default);
    }

    protected function assertQueryContext(object $context): TableQueryContext
    {
        if (! $context instanceof TableQueryContext) {
            throw new InvalidArgumentException(sprintf(
                'HttpApiDataSource expects a %s context, %s given.',
                TableQueryContext::class,
                $context::class,
            ));
        }

        return $context;
    }
}
