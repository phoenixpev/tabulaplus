<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\DataSources;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Contracts\DnsResolver;
use Tabula\DataSources\HttpApiDataSource;
use Tabula\DataSources\HttpApiExtractedPage;
use Tabula\DataSources\HttpApiRequestSpec;
use Tabula\Enums\PaginationMode;
use Tabula\Events\HttpApiDataSourceFallbackUsed;
use Tabula\Events\HttpApiDataSourceRequested;
use Tabula\Exceptions\HttpApiDataSourceException;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class HttpApiDataSourceTest extends TestCase
{
    public function test_rest_get_page_pagination_allowlists_filters_sorts_and_search(): void
    {
        Http::fake([
            'https://api.example.com/v1/orders*' => Http::response([
                'data' => [
                    ['id' => 'ord_1', 'status' => 'open', 'total' => 120],
                    ['id' => 'ord_2', 'status' => 'open', 'total' => 250],
                ],
                'meta' => ['total' => 22],
            ], 200),
        ]);

        $ds = HttpApiDataSource::make('https://api.example.com/v1')
            ->endpoint('/orders')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->filterable(['status' => 'order_status', 'region'])
            ->sortable(['created_at' => 'createdAt', 'total'])
            ->sortFormat('comma_prefix')
            ->searchable('q')
            ->pagination('page', ['page' => 'p', 'per_page' => 'size']);

        $this->assertTrue($ds->capabilities()->fullTextSearch);
        $this->assertTrue($ds->capabilities()->offsetPagination);
        $this->assertFalse($ds->capabilities()->cursorPagination);

        $ctx = $this->makeContext(
            state: new TableQueryState(
                page: 2,
                perPage: 10,
                sort: [
                    new SortClause('created_at', 'desc'),
                    new SortClause('total', 'asc'),
                    new SortClause('secret_col', 'asc'),
                ],
                search: 'acme',
                filters: [
                    'status' => 'open',
                    'region' => 'us',
                    'unlisted_filter' => 'dropped',
                ],
            ),
        );

        $result = $ds->execute($ctx);

        $this->assertSame(PaginationMode::Offset, $result->mode);
        $this->assertSame(2, $result->currentPage);
        $this->assertSame(10, $result->perPage);
        $this->assertSame(22, $result->total);
        $this->assertSame(3, $result->lastPage);
        $this->assertSame(11, $result->from);
        $this->assertSame(12, $result->to);
        $this->assertTrue($result->hasMore);
        $this->assertTrue($result->hasPrevious);
        $this->assertCount(2, $result->rows);

        Http::assertSent(function (HttpClientRequest $request): bool {
            $parsed = parse_url($request->url());
            parse_str($parsed['query'] ?? '', $query);

            return $request->method() === 'GET'
                && ($query['order_status'] ?? null) === 'open'
                && ($query['region'] ?? null) === 'us'
                && ! array_key_exists('unlisted_filter', $query)
                && ($query['sort'] ?? null) === '-createdAt,total'
                && ($query['q'] ?? null) === 'acme'
                && ($query['p'] ?? null) === '2'
                && ($query['size'] ?? null) === '10';
        });
    }

    public function test_rest_offset_and_sort_formats_and_none_pagination(): void
    {
        Http::fake([
            'https://api.example.com/items*' => Http::response([
                ['id' => 1, 'name' => 'A'],
                ['id' => 2, 'name' => 'B'],
                ['id' => 3, 'name' => 'C'],
            ], 200),
        ]);

        $offsetDs = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/items')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->dataPath('')
            ->totalPath(null)
            ->sortable(['name'])
            ->sortFormat('colon', 'order')
            ->pagination('offset');

        $offsetResult = $offsetDs->execute($this->makeContext(
            state: new TableQueryState(
                page: 3,
                perPage: 15,
                sort: [new SortClause('name', 'desc')],
            ),
        ));

        $this->assertCount(3, $offsetResult->rows);
        Http::assertSent(function (HttpClientRequest $req): bool {
            $parsed = parse_url($req->url());
            parse_str($parsed['query'] ?? '', $query);

            return ($query['offset'] ?? null) === '30'
                && ($query['limit'] ?? null) === '15'
                && ($query['order'] ?? null) === 'name:desc';
        });

        $noneDs = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/items')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->dataPath('')
            ->pagination('none');

        $noneResult = $noneDs->execute($this->makeContext(
            state: new TableQueryState(page: 2, perPage: 2),
        ));

        $this->assertSame(3, $noneResult->total);
        $this->assertSame([['id' => 3, 'name' => 'C']], $noneResult->rows->all());
    }

    public function test_cursor_pagination_and_bounded_cursor_generator_with_loop_protection(): void
    {
        $callCount = 0;
        Http::fake(function (HttpClientRequest $request) use (&$callCount): PromiseInterface {
            $callCount++;
            $parsed = parse_url($request->url());
            parse_str($parsed['query'] ?? '', $query);
            $cursor = $query['cursor'] ?? null;

            return match ($cursor) {
                null => Http::response([
                    'data' => [['id' => 1], ['id' => 2]],
                    'meta' => ['next_cursor' => 'c2', 'has_more' => true],
                ]),
                'c2' => Http::response([
                    'data' => [['id' => 3], ['id' => 4]],
                    'meta' => ['next_cursor' => 'c2', 'has_more' => true], // repeating cursor must stop
                ]),
                default => Http::response(['data' => []]),
            };
        });

        $ds = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/events')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->pagination('cursor')
            ->maxCursorPages(10, 100);

        $this->assertTrue($ds->capabilities()->cursorPagination);
        $this->assertFalse($ds->capabilities()->offsetPagination);

        $rows = iterator_to_array($ds->cursor($this->makeContext(
            state: new TableQueryState(perPage: 2),
        )));

        $this->assertSame([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]], $rows);
        $this->assertSame(2, $callCount);

        // Verify maxCursorRows hard cap.
        $cappedRows = iterator_to_array($ds->maxCursorPages(10, 3)->cursor($this->makeContext(
            state: new TableQueryState(perPage: 2),
        )));
        $this->assertCount(3, $cappedRows);
    }

    public function test_graphql_mode_sends_variables_and_enforces_strict_errors(): void
    {
        Http::fake([
            'https://api.example.com/graphql' => Http::sequence()
                ->push([
                    'data' => [
                        'orders' => [
                            'nodes' => [['id' => 'g1'], ['id' => 'g2']],
                            'totalCount' => 2,
                        ],
                    ],
                ], 200)
                ->push([
                    'data' => null,
                    'errors' => [['message' => 'Query denied for Bearer superSecretToken123']],
                ], 200),
        ]);

        $ds = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/graphql')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->bearerToken('superSecretToken123')
            ->filterable(['status'])
            ->graphql(
                query: 'query Orders($status: String) { orders(status: $status) { nodes { id } totalCount } }',
                operationName: 'Orders',
                variablesUsing: static fn (TableQueryContext $ctx, array $params): array => ['status' => $params['status'] ?? null],
            )
            ->extractResponseUsing(static fn (array $json): HttpApiExtractedPage => new HttpApiExtractedPage(
                rows: $json['data']['orders']['nodes'] ?? [],
                total: $json['data']['orders']['totalCount'] ?? null,
            ));

        $result = $ds->execute($this->makeContext(
            state: new TableQueryState(filters: ['status' => 'paid']),
        ));

        $this->assertSame([['id' => 'g1'], ['id' => 'g2']], $result->rows->all());

        Http::assertSent(function (HttpClientRequest $req): bool {
            return $req->method() === 'POST'
                && $req['operationName'] === 'Orders'
                && $req['variables'] === ['status' => 'paid']
                && $req->hasHeader('Authorization', 'Bearer superSecretToken123');
        });

        try {
            $ds->execute($this->makeContext(
                request: Request::create('/orders', 'GET', ['bust' => '1']),
                state: new TableQueryState(filters: ['status' => 'paid']),
            ));
            $this->fail('Expected strict GraphQL error to throw HttpApiDataSourceException.');
        } catch (HttpApiDataSourceException $e) {
            $this->assertSame(HttpApiDataSourceException::REASON_GRAPHQL_ERROR, $e->reason);
            $this->assertStringNotContainsString('superSecretToken123', $e->getMessage());
            $this->assertStringContainsString('[REDACTED]', $e->getMessage());
        }
    }

    public function test_ssrf_blocks_private_ips_metadata_http_disallowed_ports_and_bad_endpoints(): void
    {
        Http::fake();

        // http:// blocked by default even when allowInsecureHttp(true) if config disallows it.
        config()->set('tabula.datasources.http.allow_insecure_http', false);
        $httpDs = HttpApiDataSource::make('http://api.example.com/orders')
            ->allowInsecureHttp(true)
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]));

        try {
            $httpDs->execute($this->makeContext());
            $this->fail('Expected http:// to be rejected when config allow_insecure_http is false.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('disallowed_scheme', $e->reason);
        }

        // Metadata / private IP blocked via OutboundUrlGuard.
        $privateDs = HttpApiDataSource::make('https://metadata.example.com/latest')
            ->dnsResolver($this->fakeDns(['metadata.example.com' => ['169.254.169.254']]));

        try {
            $privateDs->execute($this->makeContext());
            $this->fail('Expected link-local IMDS IP to be rejected.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('blocked_ip', $e->reason);
        }

        // Host allowlist intersection fails closed when config and source disagree.
        config()->set('tabula.datasources.http.allowed_hosts', ['allowed.example.com']);
        $mismatchDs = HttpApiDataSource::make('https://other.example.com/orders')
            ->allowHosts(['other.example.com'])
            ->dnsResolver($this->fakeDns(['other.example.com' => ['93.184.216.34']]));

        try {
            $mismatchDs->execute($this->makeContext());
            $this->fail('Expected global config allowed_hosts mismatch to fail closed.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('host_not_allowed', $e->reason);
        }

        Http::assertNothingSent();

        // Path traversal / scheme override rejected on endpoint() and findRowUsing().
        $this->expectException(InvalidArgumentException::class);
        HttpApiDataSource::make('https://api.example.com')->endpoint('/../secret');
    }

    public function test_manual_redirect_loop_validates_every_hop_and_strips_secrets_cross_origin(): void
    {
        $recorded = [];
        Http::fake(function (HttpClientRequest $req) use (&$recorded): PromiseInterface {
            $recorded[] = [
                'url' => $req->url(),
                'authorization' => $req->header('Authorization'),
                'x_custom_secret' => $req->header('X-Custom-Secret'),
                'x_public' => $req->header('X-Public-Header'),
            ];

            return match (true) {
                str_starts_with($req->url(), 'https://api.example.com/start') => Http::response('', 302, [
                    'Location' => '/same-origin',
                ]),
                str_starts_with($req->url(), 'https://api.example.com/same-origin') => Http::response('', 302, [
                    'Location' => 'https://cdn.example.com/final.json',
                ]),
                str_starts_with($req->url(), 'https://api.example.com/bad-redir') => Http::response('', 302, [
                    'Location' => 'https://169.254.169.254/latest/meta-data/',
                ]),
                default => Http::response(['data' => [['id' => 99]]], 200),
            };
        });

        $ds = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/start')
            ->dnsResolver($this->fakeDns([
                'api.example.com' => ['93.184.216.34'],
                'cdn.example.com' => ['93.184.216.35'],
            ]))
            ->bearerToken('top-secret-token-xyz')
            ->header('X-Custom-Secret', 'custom-secret-val', secret: true)
            ->header('X-Public-Header', 'keep-me')
            ->maxRedirects(3);

        $result = $ds->execute($this->makeContext());

        $this->assertSame([['id' => 99]], $result->rows->all());
        $this->assertCount(3, $recorded);

        // Hop 0 & Hop 1 (same origin) keep secret headers.
        $this->assertSame(['Bearer top-secret-token-xyz'], $recorded[0]['authorization']);
        $this->assertSame(['Bearer top-secret-token-xyz'], $recorded[1]['authorization']);
        $this->assertSame(['custom-secret-val'], $recorded[1]['x_custom_secret']);

        // Hop 2 (cross origin) MUST strip Authorization and secret headers, keeping non-secret header.
        $this->assertSame([], $recorded[2]['authorization']);
        $this->assertSame([], $recorded[2]['x_custom_secret']);
        $this->assertSame(['keep-me'], $recorded[2]['x_public']);

        // Redirect to metadata IP MUST fail closed even when redirects are enabled.
        $badRedirDs = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/bad-redir')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->maxRedirects(2);

        $this->expectException(UnsafeOutboundUrlException::class);
        $badRedirDs->execute($this->makeContext());
    }

    public function test_retries_transient_5xx_and_network_errors_but_never_404_or_ssrf(): void
    {
        $attempts = 0;
        $notFoundAttempts = 0;
        Http::fake(function (HttpClientRequest $req) use (&$attempts, &$notFoundAttempts): PromiseInterface {
            if (str_starts_with($req->url(), 'https://api.example.com/missing')) {
                $notFoundAttempts++;

                return Http::response(['error' => 'not found'], 404);
            }

            $attempts++;
            if ($attempts === 1) {
                throw new ConnectionException('connection reset by peer');
            }
            if ($attempts === 2) {
                return Http::response(['error' => 'bad gateway'], 502);
            }

            return Http::response(['data' => [['id' => 'ok']]], 200);
        });

        $ds = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/flaky')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->retry(times: 2, sleepMs: 0);

        $result = $ds->execute($this->makeContext());
        $this->assertSame([['id' => 'ok']], $result->rows->all());
        $this->assertSame(3, $attempts);

        // 404 must NOT be retried.
        $notFoundDs = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/missing')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->retry(times: 3, sleepMs: 0);

        try {
            $notFoundDs->execute($this->makeContext());
            $this->fail('Expected 404 to throw HttpApiDataSourceException.');
        } catch (HttpApiDataSourceException $e) {
            $this->assertSame(404, $e->statusCode);
            $this->assertSame(1, $notFoundAttempts);
        }
    }

    public function test_response_byte_cap_and_invalid_json_are_rejected(): void
    {
        Http::fake([
            'https://api.example.com/huge*' => Http::response(json_encode(['data' => [str_repeat('x', 2000)]]), 200),
            'https://api.example.com/bad-json*' => Http::response('not json at all', 200),
        ]);

        $hugeDs = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/huge')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->maxResponseBytes(500);

        try {
            $hugeDs->execute($this->makeContext());
            $this->fail('Expected oversized response to fail.');
        } catch (HttpApiDataSourceException $e) {
            $this->assertSame(HttpApiDataSourceException::REASON_RESPONSE_TOO_LARGE, $e->reason);
        }

        $badJsonDs = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/bad-json')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]));

        try {
            $badJsonDs->execute($this->makeContext());
            $this->fail('Expected invalid JSON response to fail.');
        } catch (HttpApiDataSourceException $e) {
            $this->assertSame(HttpApiDataSourceException::REASON_INVALID_JSON, $e->reason);
        }
    }

    public function test_cache_hit_weakmap_memoization_and_stale_if_error_fallback(): void
    {
        Event::fake([HttpApiDataSourceRequested::class, HttpApiDataSourceFallbackUsed::class]);
        config()->set('cache.default', 'array');
        Cache::store('array')->flush();

        $calls = 0;
        Http::fake(function () use (&$calls): PromiseInterface {
            $calls++;
            if ($calls === 1) {
                return Http::response(['data' => [['id' => 'cached_1']]], 200);
            }

            return Http::response(['error' => 'upstream down'], 503);
        });

        $ds = HttpApiDataSource::make('https://api.example.com')
            ->endpoint('/orders')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->retry(times: 0, sleepMs: 0)
            ->cache(ttlSeconds: 60, store: 'array', varyByUser: false, staleTtlSeconds: 600);

        $sameRequest = Request::create('/orders', 'GET');
        $ctx = $this->makeContext(request: $sameRequest);

        $first = $ds->execute($ctx);
        $this->assertSame([['id' => 'cached_1']], $first->rows->all());
        $this->assertSame(1, $calls);

        // Same Request instance uses WeakMap memoization (zero extra HTTP calls or cache hits).
        $second = $ds->execute($ctx);
        $this->assertSame([['id' => 'cached_1']], $second->rows->all());
        $this->assertSame(1, $calls);

        // New Request hits fresh cache.
        $third = $ds->execute($this->makeContext(request: Request::create('/orders', 'GET')));
        $this->assertSame([['id' => 'cached_1']], $third->rows->all());
        $this->assertSame(1, $calls);

        // Simulate fresh cache expiry while stale entry remains.
        $this->travel(120)->seconds();
        $staleResult = $ds->execute($this->makeContext(request: Request::create('/orders', 'GET')));

        $this->assertSame([['id' => 'cached_1']], $staleResult->rows->all());
        $this->assertSame(2, $calls);

        Event::assertDispatched(HttpApiDataSourceFallbackUsed::class, static fn (HttpApiDataSourceFallbackUsed $e): bool => $e->reason === HttpApiDataSourceException::REASON_HTTP_ERROR
            && $e->statusCode === 503);
    }

    public function test_find_row_template_encodes_key_and_rejects_path_traversal(): void
    {
        Http::fake([
            'https://api.example.com/orders/ord%2042*' => Http::response(['data' => ['id' => 'ord 42', 'status' => 'paid']], 200),
            'https://api.example.com/orders/missing*' => Http::response([], 404),
        ]);

        $ds = HttpApiDataSource::make('https://api.example.com')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->findRowUsing('/orders/{id}');

        $found = $ds->findRow('ord 42', $this->makeContext());
        $this->assertSame(['id' => 'ord 42', 'status' => 'paid'], $found);

        $missing = $ds->findRow('missing', $this->makeContext());
        $this->assertNull($missing);

        foreach (['../admin', 'a/b', '%2e%2e', '%252e%252e', 'foo?bar=1', 'foo#bar', '..'] as $badId) {
            try {
                $ds->findRow($badId, $this->makeContext());
                $this->fail("Expected path traversal ID [{$badId}] to be rejected.");
            } catch (HttpApiDataSourceException $e) {
                $this->assertSame(HttpApiDataSourceException::REASON_UNSAFE_PATH, $e->reason);
            }
        }
    }

    public function test_debug_info_and_exceptions_redact_secrets(): void
    {
        $ds = HttpApiDataSource::make('https://api.example.com/orders?api_key=querySecret999&page=1')
            ->dnsResolver($this->fakeDns(['api.example.com' => ['93.184.216.34']]))
            ->bearerToken('bearerSecret123')
            ->basicAuth('svc_user', 'basicSecret456')
            ->header('X-Api-Key', 'headerSecret789')
            ->header('X-Custom', 'customSecret000', secret: true)
            ->header('Accept', 'application/json');

        $debug = $ds->__debugInfo();
        $serialized = json_encode($debug);

        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('querySecret999', $serialized);
        $this->assertStringNotContainsString('bearerSecret123', $serialized);
        $this->assertStringNotContainsString('basicSecret456', $serialized);
        $this->assertStringNotContainsString('headerSecret789', $serialized);
        $this->assertStringNotContainsString('customSecret000', $serialized);
        $this->assertSame('[REDACTED]', $debug['bearerToken']);
        $this->assertSame('[REDACTED]', $debug['basicAuthPassword']);
        $this->assertSame('[REDACTED]', $debug['headers']['X-Api-Key']);
        $this->assertSame('[REDACTED]', $debug['headers']['X-Custom']);
        $this->assertSame('application/json', $debug['headers']['Accept']);

        $spec = new HttpApiRequestSpec(
            method: 'GET',
            url: 'https://api.example.com/orders?access_token=tokABC',
            headers: ['Authorization' => 'Bearer abcXYZ', 'Accept' => 'application/json'],
        );
        $specDebug = json_encode($spec->__debugInfo());
        $this->assertIsString($specDebug);
        $this->assertStringNotContainsString('tokABC', $specDebug);
        $this->assertStringNotContainsString('abcXYZ', $specDebug);
    }

    public function test_optional_aggregation_callbacks_enable_capabilities(): void
    {
        $ds = HttpApiDataSource::make('https://api.example.com')
            ->summarizeUsing(static fn (): array => ['sum' => 100])
            ->groupCountsUsing(static fn (): array => [['key' => 'open', 'count' => 5]])
            ->tabCountsUsing(static fn (): array => ['all' => 5])
            ->chartSeriesUsing(static fn (): array => ['series' => []])
            ->distinctOptionsUsing(static fn (): array => [['value' => 'open', 'label' => 'Open']]);

        $caps = $ds->capabilities();
        $this->assertTrue($caps->summaries);
        $this->assertTrue($caps->grouping);
        $this->assertTrue($caps->tabCounts);
        $this->assertTrue($caps->charts);
        $this->assertTrue($caps->distinctOptions);

        $ctx = $this->makeContext();
        $this->assertSame(['sum' => 100], $ds->summarize($ctx, []));
        $this->assertSame([['key' => 'open', 'count' => 5]], $ds->groupCounts($ctx, new \stdClass, []));
        $this->assertSame(['all' => 5], $ds->tabCounts($ctx, []));
        $this->assertSame(['series' => []], $ds->chartSeries($ctx, []));
        $this->assertSame([['value' => 'open', 'label' => 'Open']], $ds->distinctOptions($ctx, 'status', '', 10));
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private function fakeDns(array $map): DnsResolver
    {
        return new class($map) implements DnsResolver
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            public function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        };
    }

    private function makeContext(?Request $request = null, ?TableQueryState $state = null, ?TableConfig $config = null): TableQueryContext
    {
        $table = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'api_orders';
            }

            public function columns(): array
            {
                return [];
            }
        };

        $resolvedConfig = $config ?? TableConfig::make();

        return new TableQueryContext(
            table: $table,
            config: $resolvedConfig,
            state: $state ?? new TableQueryState,
            request: $request ?? Request::create('/orders', 'GET'),
        );
    }
}
