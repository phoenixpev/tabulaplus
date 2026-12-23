<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Closure;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DnsResolver;
use Tabula\Contracts\WarehouseDialect;
use Tabula\DataSources\Dialects\BigQueryDialect;
use Tabula\DataSources\Dialects\ClickHouseDialect;
use Tabula\DataSources\Dialects\DuckDbHttpDialect;
use Tabula\DataSources\Dialects\SnowflakeDialect;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;

/**
 * Resolves custom DataSource extensions and named tabula.datasources.connections.* adapters.
 *
 * Holds zero per-request mutable or static state so it is safe under Laravel Octane.
 */
final class DataSourceManager extends AbstractDriverManager
{
    /**
     * @param  array<string, mixed>  $options
     * @return DataSource<mixed>
     */
    public function driver(string $name, array $options = []): DataSource
    {
        $rawName = trim($name);

        if ($rawName === '') {
            throw new InvalidArgumentException('DataSource driver name cannot be empty.');
        }

        $driverName = strtolower($rawName);
        $connectionConfig = $this->resolveConnectionConfig($rawName, $driverName);
        $mergedConfig = $options !== [] ? array_replace($connectionConfig, $options) : $connectionConfig;
        $extensions = $this->resolveTabulaManager()->dataSourceExtensions();

        $custom = $this->resolveCustomExtension(
            $extensions,
            $driverName,
            DataSource::class,
            'data source',
            $mergedConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        if ($mergedConfig === []) {
            $directClass = ContainerConfig::nullableString("tabula.datasources.connections.{$rawName}")
                ?? ($driverName !== $rawName ? ContainerConfig::nullableString("tabula.datasources.connections.{$driverName}") : null);

            if ($directClass !== null) {
                return $this->resolveClassDriver($directClass, $rawName);
            }
        }

        $rawDriver = is_string($mergedConfig['driver'] ?? null) ? trim($mergedConfig['driver']) : '';

        if ($rawDriver === '') {
            if ($driverName === 'http_api' || $driverName === 'warehouse_http') {
                $rawDriver = $driverName;
            } elseif ($mergedConfig !== []) {
                throw new InvalidArgumentException("DataSource connection [{$rawName}] must specify a driver.");
            } else {
                $rawDriver = $rawName;
            }
        }

        $driverKey = strtolower($rawDriver);

        if ($driverKey === 'http_api') {
            return $this->createHttpApiDataSource($rawName, $mergedConfig);
        }

        if ($driverKey === 'warehouse_http') {
            return $this->createWarehouseHttpDataSource($rawName, $mergedConfig);
        }

        if ($driverKey !== $driverName) {
            $aliasedCustom = $this->resolveCustomExtension(
                $extensions,
                $driverKey,
                DataSource::class,
                'data source',
                $mergedConfig,
            );

            if ($aliasedCustom !== null) {
                return $aliasedCustom;
            }
        }

        return $this->resolveClassDriver($rawDriver, $rawName);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveConnectionConfig(string $rawName, string $driverName): array
    {
        $config = $this->driverConfig('tabula.datasources.connections', $rawName);

        if ($config === [] && $driverName !== $rawName) {
            $config = $this->driverConfig('tabula.datasources.connections', $driverName);
        }

        return $config;
    }

    /**
     * @return DataSource<mixed>
     */
    private function resolveClassDriver(string $driverClass, string $connectionName): DataSource
    {
        $container = Container::getInstance();

        if (! class_exists($driverClass) && ! $container->bound($driverClass)) {
            throw new InvalidArgumentException("Unsupported data source driver [{$driverClass}] for connection [{$connectionName}].");
        }

        $instance = $container->make($driverClass);

        if (! $instance instanceof DataSource) {
            throw new InvalidArgumentException(sprintf(
                'Configured data source driver [%s] must implement %s.',
                $driverClass,
                DataSource::class,
            ));
        }

        return $instance;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return HttpApiDataSource<array<string, mixed>>
     */
    private function createHttpApiDataSource(string $connectionName, array $config): HttpApiDataSource
    {
        $baseUrl = $this->requireString($config, 'base_url', $connectionName);
        $urlGuard = ($config['url_guard'] ?? null) instanceof OutboundUrlGuard ? $config['url_guard'] : null;

        $source = HttpApiDataSource::make($baseUrl, $urlGuard);

        if (is_string($config['endpoint'] ?? null) && $config['endpoint'] !== '') {
            $source->endpoint($config['endpoint']);
        }

        if (is_string($config['method'] ?? null) && trim($config['method']) !== '') {
            $source->method($config['method']);
        }

        if (is_string($config['graphql'] ?? null) && trim($config['graphql']) !== '') {
            $source->graphql($config['graphql']);
        } elseif (is_array($config['graphql'] ?? null) && is_string($config['graphql']['query'] ?? null)) {
            $operationName = is_string($config['graphql']['operation_name'] ?? null)
                ? $config['graphql']['operation_name']
                : null;
            $variablesUsing = ($config['graphql']['variables_using'] ?? null) instanceof Closure
                ? $config['graphql']['variables_using']
                : null;
            $source->graphql($config['graphql']['query'], $operationName, $variablesUsing);
        }

        if (array_key_exists('strict_graphql_errors', $config)) {
            $source->strictGraphqlErrors((bool) $config['strict_graphql_errors']);
        }

        if (is_string($config['data_path'] ?? null)) {
            $source->dataPath($config['data_path']);
        }

        if (array_key_exists('total_path', $config) && ($config['total_path'] === null || is_string($config['total_path']))) {
            $source->totalPath($config['total_path']);
        }

        if (array_key_exists('next_cursor_path', $config) && ($config['next_cursor_path'] === null || is_string($config['next_cursor_path']))) {
            $source->nextCursorPath($config['next_cursor_path']);
        }

        if (array_key_exists('prev_cursor_path', $config) && ($config['prev_cursor_path'] === null || is_string($config['prev_cursor_path']))) {
            $source->prevCursorPath($config['prev_cursor_path']);
        }

        if (array_key_exists('has_more_path', $config) && ($config['has_more_path'] === null || is_string($config['has_more_path']))) {
            $source->hasMorePath($config['has_more_path']);
        }

        if (is_string($config['pagination'] ?? null) && trim($config['pagination']) !== '') {
            $source->pagination($config['pagination']);
        } elseif (is_array($config['pagination'] ?? null) && is_string($config['pagination']['strategy'] ?? null)) {
            /** @var array<string, string> $params */
            $params = is_array($config['pagination']['params'] ?? null) ? $config['pagination']['params'] : [];
            $source->pagination($config['pagination']['strategy'], $params);
        }

        if (is_array($config['filterable'] ?? null)) {
            /** @var list<string>|array<string, string> $filterable */
            $filterable = $config['filterable'];
            $source->filterable($filterable);
        }

        if (is_array($config['sortable'] ?? null)) {
            /** @var list<string>|array<string, string> $sortable */
            $sortable = $config['sortable'];
            $source->sortable($sortable);
        }

        if (array_key_exists('searchable', $config) && (is_bool($config['searchable']) || is_string($config['searchable']))) {
            $source->searchable($config['searchable']);
        }

        if (is_array($config['query_params'] ?? null) || ($config['query_params'] ?? null) instanceof Closure) {
            /** @var array<string, mixed>|Closure $queryParams */
            $queryParams = $config['query_params'];
            $source->queryParams($queryParams);
        }

        $this->applySharedHttpConfig($source, $config);

        return $source;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return WarehouseHttpDataSource<array<string, mixed>>
     */
    private function createWarehouseHttpDataSource(string $connectionName, array $config): WarehouseHttpDataSource
    {
        $dialect = $this->resolveWarehouseDialect($connectionName, $config);
        $rawBaseUrl = is_string($config['base_url'] ?? null) ? trim($config['base_url']) : '';

        if ($rawBaseUrl === '' && $dialect instanceof BigQueryDialect) {
            $rawBaseUrl = 'https://bigquery.googleapis.com';
        }

        if ($rawBaseUrl === '') {
            throw new InvalidArgumentException("DataSource connection [{$connectionName}] requires a non-empty [base_url].");
        }

        $sqlTemplate = $this->requireString($config, 'sql_template', $connectionName);
        $urlGuard = ($config['url_guard'] ?? null) instanceof OutboundUrlGuard ? $config['url_guard'] : null;

        $source = new WarehouseHttpDataSource($rawBaseUrl, $dialect, $sqlTemplate, $urlGuard);

        if (is_array($config['allow_filters'] ?? null)) {
            /** @var array<string, string|array{column?: string, type?: string, operators?: list<string>}> $allowFilters */
            $allowFilters = $config['allow_filters'];
            $source->allowFilters($allowFilters);
        }

        if (is_array($config['allow_sorts'] ?? null)) {
            /** @var list<string>|array<string, string> $allowSorts */
            $allowSorts = $config['allow_sorts'];
            $source->allowSorts($allowSorts);
        }

        if (is_array($config['searchable_columns'] ?? null)) {
            $searchableColumns = array_values(array_filter($config['searchable_columns'], 'is_string'));
            $source->searchableColumns($searchableColumns);
        }

        if (is_array($config['static_bindings'] ?? null) || ($config['static_bindings'] ?? null) instanceof Closure) {
            /** @var array<string, mixed>|Closure $staticBindings */
            $staticBindings = $config['static_bindings'];
            $source->staticBindings($staticBindings);
        }

        $this->applySharedHttpConfig($source, $config);

        return $source;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function resolveWarehouseDialect(string $connectionName, array $config): WarehouseDialect
    {
        $dialect = $config['dialect'] ?? null;

        if ($dialect instanceof WarehouseDialect) {
            return $dialect;
        }

        if (! is_string($dialect) || trim($dialect) === '') {
            throw new InvalidArgumentException("DataSource connection [{$connectionName}] requires a [dialect].");
        }

        $rawDialect = trim($dialect);
        $dialectKey = strtolower($rawDialect);

        return match ($dialectKey) {
            'clickhouse' => new ClickHouseDialect(
                database: $this->nullableString($config['database'] ?? null),
            ),
            'bigquery' => new BigQueryDialect(
                projectId: $this->requireString($config, 'project_id', $connectionName),
                location: $this->nullableString($config['location'] ?? null),
            ),
            'snowflake' => new SnowflakeDialect(
                warehouse: $this->requireString($config, 'warehouse', $connectionName),
                database: $this->requireString($config, 'database', $connectionName),
                schema: $this->requireString($config, 'schema', $connectionName),
            ),
            'duckdb_http' => new DuckDbHttpDialect(
                endpointPath: $this->nullableString($config['endpoint'] ?? null) ?? '/query',
            ),
            default => $this->resolveClassDialect($rawDialect, $connectionName),
        };
    }

    private function resolveClassDialect(string $dialectClass, string $connectionName): WarehouseDialect
    {
        $container = Container::getInstance();

        if (! class_exists($dialectClass) && ! $container->bound($dialectClass)) {
            throw new InvalidArgumentException("Unsupported warehouse dialect [{$dialectClass}] for connection [{$connectionName}].");
        }

        $instance = $container->make($dialectClass);

        if (! $instance instanceof WarehouseDialect) {
            throw new InvalidArgumentException(sprintf(
                'Configured warehouse dialect [%s] for connection [%s] must implement %s.',
                $dialectClass,
                $connectionName,
                WarehouseDialect::class,
            ));
        }

        return $instance;
    }

    /**
     * @param  HttpApiDataSource<array<string, mixed>>|WarehouseHttpDataSource<array<string, mixed>>  $source
     * @param  array<string, mixed>  $config
     */
    private function applySharedHttpConfig(HttpApiDataSource|WarehouseHttpDataSource $source, array $config): void
    {
        if (is_string($config['key_column'] ?? null) && trim($config['key_column']) !== '') {
            $source->keyColumn($config['key_column']);
        }

        if ((is_string($config['bearer_token'] ?? null) && $config['bearer_token'] !== '') || ($config['bearer_token'] ?? null) instanceof Closure) {
            $source->bearerToken($config['bearer_token']);
        }

        if (is_array($config['basic_auth'] ?? null)) {
            $username = $config['basic_auth']['username'] ?? null;
            $password = $config['basic_auth']['password'] ?? null;

            if (is_string($username) && is_string($password)) {
                $source->basicAuth($username, $password);
            }
        }

        if (is_array($config['headers'] ?? null)) {
            foreach ($config['headers'] as $headerName => $headerValue) {
                if (is_string($headerName) && (is_string($headerValue) || $headerValue instanceof Closure)) {
                    $source->header($headerName, $headerValue);
                }
            }
        }

        if (array_key_exists('timeout_seconds', $config) || array_key_exists('connect_timeout_seconds', $config)) {
            $timeout = $this->optionalInt($config['timeout_seconds'] ?? null)
                ?? ContainerConfig::int('tabula.datasources.http.default_timeout_seconds', 10, 1);
            $connectTimeout = $this->optionalInt($config['connect_timeout_seconds'] ?? null)
                ?? ContainerConfig::int('tabula.datasources.http.default_connect_timeout_seconds', 5, 1);
            $source->timeout($timeout, $connectTimeout);
        }

        if (is_int($config['retry'] ?? null)) {
            $source->retry($config['retry']);
        } elseif (is_array($config['retry'] ?? null)) {
            $times = $this->optionalInt($config['retry']['times'] ?? null) ?? 2;
            $sleepMs = $this->optionalInt($config['retry']['sleep_ms'] ?? null) ?? 200;
            $when = ($config['retry']['when'] ?? null) instanceof Closure ? $config['retry']['when'] : null;
            $source->retry($times, $sleepMs, $when);
        }

        if (($maxBytes = $this->optionalInt($config['max_response_bytes'] ?? null)) !== null) {
            $source->maxResponseBytes($maxBytes);
        }

        if (is_int($config['cache'] ?? null)) {
            $source->cache($config['cache']);
        } elseif (is_array($config['cache'] ?? null)) {
            $ttlSeconds = $this->optionalInt($config['cache']['ttl_seconds'] ?? null) ?? 60;
            $store = $this->nullableString($config['cache']['store'] ?? null);
            $varyByUser = array_key_exists('vary_by_user', $config['cache']) ? (bool) $config['cache']['vary_by_user'] : true;
            $staleTtl = $this->optionalInt($config['cache']['stale_ttl_seconds'] ?? null);
            $source->cache($ttlSeconds, $store, $varyByUser, $staleTtl);
        }

        if (is_array($config['allowed_hosts'] ?? null)) {
            $hosts = array_values(array_filter($config['allowed_hosts'], 'is_string'));
            $source->allowHosts($hosts);
        }

        if (is_array($config['allowed_ports'] ?? null)) {
            $ports = array_values(array_filter($config['allowed_ports'], 'is_int'));
            $source->allowPorts($ports);
        }

        if (array_key_exists('allow_insecure_http', $config)) {
            $source->allowInsecureHttp((bool) $config['allow_insecure_http']);
        }

        if (($maxRedirects = $this->optionalInt($config['max_redirects'] ?? null)) !== null) {
            $source->maxRedirects($maxRedirects);
        }

        if (array_key_exists('max_cursor_pages', $config) || array_key_exists('max_cursor_rows', $config)) {
            $pages = $this->optionalInt($config['max_cursor_pages'] ?? null) ?? 50;
            $rows = $this->optionalInt($config['max_cursor_rows'] ?? null) ?? 10000;
            $source->maxCursorPages($pages, $rows);
        }

        if (($config['dns_resolver'] ?? null) instanceof DnsResolver) {
            $source->dnsResolver($config['dns_resolver']);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function requireString(array $config, string $key, string $connectionName): string
    {
        $value = $this->nullableString($config[$key] ?? null);

        if ($value === null) {
            throw new InvalidArgumentException("DataSource connection [{$connectionName}] requires a non-empty [{$key}].");
        }

        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function optionalInt(mixed $value): ?int
    {
        return is_int($value) || is_numeric($value) ? (int) $value : null;
    }
}
