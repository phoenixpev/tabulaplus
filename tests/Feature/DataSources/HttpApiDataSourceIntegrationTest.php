<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\DataSources;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\RowAction;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DnsResolver;
use Tabula\DataSources\DataSourceManager;
use Tabula\DataSources\HttpApiDataSource;
use Tabula\DataSources\WarehouseHttpDataSource;
use Tabula\Details\RowDetail;
use Tabula\Events\HttpApiDataSourceFallbackUsed;
use Tabula\Exceptions\HttpApiDataSourceException;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class HttpApiDataSourceIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
        config()->set('tabula.datasources.http.ssrf_protection', true);
        config()->set('tabula.datasources.http.allow_insecure_http', false);
        config()->set('tabula.datasources.http.allowed_hosts', null);
        config()->set('tabula.routing.get_throttle', null);
        config()->set('tabula.routing.set_throttle', null);
        config()->set('tabula.routing.action_throttle', null);
        Cache::store('array')->flush();

        $this->bindFakeDns([
            'api.example.test' => ['93.184.216.34'],
            'ch.example.test' => ['93.184.216.35'],
        ]);

        HttpApiIntegrationOrdersTable::$calls = 0;
        HttpApiIntegrationOrdersTable::$upstreamMode = 'ok';
        HttpApiStaleOrdersTable::$calls = 0;
        HttpApiStaleOrdersTable::$failUpstream = false;
        HttpApiHardenedTable::$actionHits = [];
    }

    protected function tearDown(): void
    {
        $this->app->forgetInstance(OutboundUrlGuard::class);
        $this->travelBack();

        parent::tearDown();
    }

    public function test_route_table_backed_by_http_api_datasource_lists_filters_sorts_searches_paginates_and_handles_empty_results(): void
    {
        Http::fake(function (HttpClientRequest $request): PromiseInterface {
            $parsed = parse_url($request->url());
            parse_str($parsed['query'] ?? '', $query);

            if (($query['q'] ?? null) === 'empty-match') {
                return Http::response([
                    'data' => [],
                    'meta' => ['total' => 0],
                ], 200);
            }

            return Http::response([
                'data' => [
                    ['id' => 'ord-21', 'order_number' => 'API-21', 'status' => 'open', 'amount_cents' => 4500, 'currency' => 'USD'],
                    ['id' => 'ord-22', 'order_number' => 'API-22', 'status' => 'open', 'amount_cents' => 1200, 'currency' => 'USD'],
                ],
                'meta' => ['total' => 12],
            ], 200);
        });

        Route::table('/ext-api-orders', HttpApiIntegrationOrdersTable::class)->name('ext.api.orders');

        $response = $this->getJson('/ext-api-orders?page=2&per_page=2&sort=amount_cents&direction=desc&filters[status]=open&search=acme')
            ->assertOk();

        $response->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 12)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 6)
            ->assertJsonPath('data.0.cells.order_number', 'API-21')
            ->assertJsonPath('data.1.cells.order_number', 'API-22');

        $this->assertStringStartsWith('tb1_', (string) $response->json('data.0._key'));
        $this->assertStringNotContainsString('integration-secret-token', json_encode($response->json(), JSON_THROW_ON_ERROR));

        Http::assertSent(static function (HttpClientRequest $request): bool {
            $parsed = parse_url($request->url());
            parse_str($parsed['query'] ?? '', $query);

            return $request->hasHeader('Authorization', 'Bearer integration-secret-token')
                && ($query['order_status'] ?? null) === 'open'
                && ($query['sort'] ?? null) === '-amount_cents'
                && ($query['q'] ?? null) === 'acme'
                && ($query['page'] ?? null) === '2'
                && ($query['per_page'] ?? null) === '2';
        });

        // Empty upstream response renders cleanly with zero rows.
        $this->getJson('/ext-api-orders?search=empty-match')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // Named custom extension resolves through Tabula::extendDataSource() / DataSourceManager.
        Tabula::extendDataSource('integration_custom_http', static function ($app, array $options): DataSource {
            return HttpApiDataSource::make((string) ($options['base_url'] ?? 'https://api.example.test'))
                ->endpoint('/v1/orders');
        });

        $resolved = $this->app->make(DataSourceManager::class)->driver('integration_custom_http', [
            'base_url' => 'https://api.example.test',
        ]);
        $this->assertInstanceOf(HttpApiDataSource::class, $resolved);
    }

    public function test_route_table_backed_by_warehouse_http_datasource_parameterizes_filters_sorts_and_search(): void
    {
        Http::fake([
            'https://ch.example.test/*' => Http::response([
                'data' => [
                    ['id' => 101, 'order_number' => 'WH-101', 'status' => 'paid', 'amount_cents' => 8900, 'currency' => 'USD', 'customer' => 'Acme'],
                ],
                'rows_before_limit_at_least' => 1,
            ], 200),
        ]);

        Route::table('/ext-wh-orders', WarehouseIntegrationOrdersTable::class)->name('ext.wh.orders');

        $sqli = "paid' OR 1=1 --";
        $response = $this->getJson('/ext-wh-orders?'.http_build_query([
            'filters' => ['status' => $sqli],
            'sort' => 'amount_cents',
            'direction' => 'desc',
            'search' => 'acme',
            'page' => 1,
            'per_page' => 10,
        ]))->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.cells.order_number', 'WH-101');

        Http::assertSent(static function (HttpClientRequest $request) use ($sqli): bool {
            $parsed = parse_url($request->url());
            parse_str($parsed['query'] ?? '', $query);
            $sql = (string) ($query['query'] ?? '');

            return ($query['database'] ?? null) === 'analytics'
                && ($query['default_format'] ?? null) === 'JSON'
                && ($query['param_tenant_id'] ?? null) === '7'
                && ! str_contains($sql, $sqli)
                && ! str_contains($sql, 'OR 1=1')
                && str_contains($sql, '`status` = {tabula_p0:String}')
                && str_contains($sql, 'LOWER(`customer`) LIKE {tabula_p1:String}')
                && str_contains($sql, 'ORDER BY `amount_cents` DESC')
                && ($query['param_tabula_p0'] ?? null) === $sqli
                && ($query['param_tabula_p1'] ?? null) === '%acme%';
        });
    }

    public function test_non_eloquent_controllers_harden_detail_action_history_attachment_reveal_selection_summary_and_quick_create(): void
    {
        Tabula::fakeAttachments();
        $user = new GenericUser(['id' => 42, 'name' => 'Ops User']);

        Http::fake([
            'https://api.example.test/v1/orders/ord-1' => Http::response([
                'data' => [
                    'id' => 'ord-1',
                    'order_number' => 'EXT-001',
                    'status' => 'open',
                    'amount_cents' => 2500,
                    'currency' => 'USD',
                    'notes' => 'External note',
                    'internal_secret' => 'API-SSN-7890',
                    'docs' => [],
                ],
            ], 200),
            'https://api.example.test/v1/orders/missing-id' => Http::response([], 404),
            'https://api.example.test/v1/orders*' => Http::response([
                'data' => [
                    [
                        'id' => 'ord-1',
                        'order_number' => 'EXT-001',
                        'status' => 'open',
                        'amount_cents' => 2500,
                        'currency' => 'USD',
                        'notes' => 'External note',
                        'internal_secret' => 'API-SSN-7890',
                        'docs' => [],
                    ],
                ],
                'meta' => ['total' => 1],
            ], 200),
        ]);

        Route::table('/ext-hardened', HttpApiHardenedTable::class)->name('ext.hardened');
        Route::table('/ext-hardened-qc', HttpApiQuickCreateWithClosureTable::class)->name('ext.hardened.qc');

        $list = $this->actingAs($user)->getJson('/ext-hardened')->assertOk();
        $rowKey = (string) $list->json('data.0._key');
        $this->assertStringStartsWith('tb1_', $rowKey);
        $this->assertStringNotContainsString('API-SSN-7890', json_encode($list->json(), JSON_THROW_ON_ERROR));

        // 1. Row detail resolves via findRow() instead of calling $table->query().
        $this->actingAs($user)->getJson("/ext-hardened/row/{$rowKey}/details")
            ->assertOk()
            ->assertJsonPath('row_key', $rowKey)
            ->assertJsonPath('heading', 'Order EXT-001');

        // 2. Action modal and single-row function action resolve via findRow().
        $this->actingAs($user)->getJson("/ext-hardened/action/ping_modal/modal?row_key={$rowKey}")
            ->assertOk()
            ->assertJsonPath('order_number', 'EXT-001');

        $this->actingAs($user)->postJson('/ext-hardened/action', [
            'scope' => 'row',
            'action' => 'ping_order',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(['ord-1'], HttpApiHardenedTable::$actionHits);

        // Bulk select_all_matching on non-Eloquent returns clean 422 unsupported_datasource_operation.
        $this->actingAs($user)->postJson('/ext-hardened/action', [
            'scope' => 'bulk',
            'action' => 'bulk_noop',
            'select_all_matching' => true,
            'keys' => [],
            'input' => [],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        // 3. Change-history timeline, snapshot, and revert return clean 422 (zero BadMethodCallException).
        $this->actingAs($user)->getJson("/ext-hardened/row/{$rowKey}/history")
            ->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        $this->actingAs($user)->getJson("/ext-hardened/row/{$rowKey}/history/snapshot?entry_id=ent-1")
            ->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        $this->actingAs($user)->postJson("/ext-hardened/row/{$rowKey}/history/revert", [
            'entry_id' => 'ent-1',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        // 4. Attachment listing resolves row via findRow() cleanly.
        $this->actingAs($user)->getJson("/ext-hardened/attachments/{$rowKey}/docs")
            ->assertOk()
            ->assertJsonPath('items', []);

        // 5. Break-glass PII reveal resolves row via findRow() cleanly and sends no-store headers.
        $reveal = $this->actingAs($user)->postJson('/ext-hardened/reveal', [
            'row_key' => $rowKey,
            'column' => 'internal_secret',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Verifying external customer order.',
        ])->assertOk();

        $reveal->assertJsonPath('value', 'API-SSN-7890');
        $this->assertStringContainsString('no-store', (string) $reveal->headers->get('Cache-Control'));

        // 6. selection_summary returns clean 422 unsupported_datasource_operation.
        $this->actingAs($user)->postJson('/ext-hardened/set', [
            'operation' => 'selection_summary',
            'keys' => [$rowKey],
            'select_all_matching' => false,
            'query' => [],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        // 7. component_interaction on mutations: false datasource returns clean 422 unsupported_datasource_operation.
        $this->actingAs($user)->postJson('/ext-hardened/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Attempt'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        // 8. quick_create WITHOUT createUsing() returns 422 unsupported_datasource_operation.
        $this->actingAs($user)->postJson('/ext-hardened/set', [
            'operation' => 'create_row',
            'values' => ['order_number' => 'NEW-1'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'unsupported_datasource_operation');

        // 9. quick_create WITH createUsing() succeeds cleanly on a non-Eloquent datasource.
        $this->actingAs($user)->postJson('/ext-hardened-qc/set', [
            'operation' => 'create_row',
            'values' => ['order_number' => 'NEW-2'],
        ])->assertCreated()
            ->assertJsonPath('ok', true);
    }

    public function test_ssrf_blocks_redirect_to_imds_metadata_endpoint_and_never_requests_it(): void
    {
        Http::fake([
            'https://api.example.test/v1/orders*' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
            ]),
            'http://169.254.169.254/*' => Http::response('SECRET-IAM-CREDS', 200),
        ]);

        Route::table('/ext-ssrf-redirect', HttpApiRedirectOrdersTable::class)->name('ext.ssrf.redirect');

        $this->withoutExceptionHandling();

        try {
            $this->getJson('/ext-ssrf-redirect');
            $this->fail('Expected SSRF redirect to 169.254.169.254 to throw UnsafeOutboundUrlException.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertContains($e->reason, ['disallowed_scheme', 'blocked_ip']);
        } finally {
            $this->withExceptionHandling();
        }

        Http::assertNotSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), '169.254.169.254'));
    }

    public function test_stale_if_error_fallback_serves_cached_rows_and_dispatches_event_when_upstream_returns_503(): void
    {
        Event::fake([HttpApiDataSourceFallbackUsed::class]);

        Http::fake(static function (): PromiseInterface {
            HttpApiStaleOrdersTable::$calls++;

            if (HttpApiStaleOrdersTable::$failUpstream) {
                return Http::response(['error' => 'upstream unavailable'], 503);
            }

            return Http::response([
                'data' => [
                    ['id' => 'stale-1', 'order_number' => 'STALE-100', 'status' => 'open', 'amount_cents' => 3000, 'currency' => 'USD'],
                ],
                'meta' => ['total' => 1],
            ], 200);
        });

        Route::table('/ext-stale-orders', HttpApiStaleOrdersTable::class)->name('ext.stale.orders');

        // 1. Prime fresh cache.
        $this->getJson('/ext-stale-orders')
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'STALE-100');
        $this->assertSame(1, HttpApiStaleOrdersTable::$calls);

        // 2. Travel past fresh TTL (60s) but within stale TTL (600s) and fail upstream with 503.
        HttpApiStaleOrdersTable::$failUpstream = true;
        $this->travel(120)->seconds();

        $this->getJson('/ext-stale-orders')
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'STALE-100');
        $this->assertSame(2, HttpApiStaleOrdersTable::$calls);

        Event::assertDispatched(
            HttpApiDataSourceFallbackUsed::class,
            static fn (HttpApiDataSourceFallbackUsed $event): bool => $event->reason === HttpApiDataSourceException::REASON_HTTP_ERROR
                && $event->statusCode === 503
                && str_contains($event->url, 'api.example.test'),
        );

        // 3. Past stale TTL, upstream 503 fails closed instead of serving stale forever.
        $this->travel(600)->seconds();
        $this->withoutExceptionHandling();

        try {
            $this->getJson('/ext-stale-orders');
            $this->fail('Expected expired stale cache with 503 upstream to throw HttpApiDataSourceException.');
        } catch (HttpApiDataSourceException $e) {
            $this->assertSame(503, $e->statusCode);
        } finally {
            $this->withExceptionHandling();
        }
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private function bindFakeDns(array $map): void
    {
        $this->app->instance(DnsResolver::class, new class($map) implements DnsResolver
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            public function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        });
        $this->app->forgetInstance(OutboundUrlGuard::class);
    }
}

final class HttpApiIntegrationOrdersTable extends AbstractTable
{
    public static int $calls = 0;

    public static string $upstreamMode = 'ok';

    public function dataSource(): ?DataSource
    {
        return HttpApiDataSource::make('https://api.example.test')
            ->endpoint('/v1/orders')
            ->bearerToken('integration-secret-token')
            ->filterable(['status' => 'order_status'])
            ->sortable(['amount_cents'])
            ->sortFormat('comma_prefix')
            ->searchable('q')
            ->pagination('page');
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'open' => 'Open',
                'paid' => 'Paid',
            ]),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number']);
    }
}

final class WarehouseIntegrationOrdersTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return WarehouseHttpDataSource::clickHouse(
            'https://ch.example.test',
            'SELECT id, order_number, status, amount_cents, currency, customer FROM orders WHERE tenant_id = {tenant_id:Int64}',
            database: 'analytics',
        )
            ->allowFilters([
                'status' => ['column' => 'status', 'type' => 'string', 'operators' => ['=']],
            ])
            ->allowSorts(['amount_cents'])
            ->searchableColumns(['customer'])
            ->staticBindings(['tenant_id' => 7]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('customer', 'Customer'),
        ];
    }

    public function filters(): array
    {
        return [
            CallbackFilter::make('status', 'Status')->rules(['nullable', 'string']),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['customer']);
    }
}

final class HttpApiHardenedTable extends AbstractTable
{
    /** @var list<string> */
    public static array $actionHits = [];

    public function dataSource(): ?DataSource
    {
        return HttpApiDataSource::make('https://api.example.test')
            ->endpoint('/v1/orders')
            ->findRowUsing('/v1/orders/{id}');
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowSelection(true)
            ->selectionSummaries([Sum::make('amount_cents')->label('Selected Total')])
            ->changeHistory();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('notes', 'Notes')->component(
                EditableTextCell::make()->saveUsing(static fn (mixed $row, string $value): mixed => $row),
            ),
            AttachmentColumn::make('docs', 'Docs')->arrayProvider(),
            TextColumn::make('internal_secret', 'Secret')->component(
                MaskedTextCell::make()
                    ->revealable(true)
                    ->breakGlassReveal(static fn (BreakGlassRevealConfig $cfg): BreakGlassRevealConfig => $cfg
                        ->authorize(true)
                        ->reasonRequired(false)),
            ),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, mixed $row): void {
            $detail->heading('Order '.(is_array($row) ? ($row['order_number'] ?? '') : ''));
        });
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('ping_modal', 'Ping Modal')
                ->modal(
                    component: 'test:ping-modal',
                    lazyProps: static fn (mixed $row): array => [
                        'order_number' => is_array($row) ? ($row['order_number'] ?? null) : null,
                    ],
                ),
            RowAction::make('ping_order', 'Ping')
                ->handle(static function (mixed $row): ActionResult {
                    if (is_array($row) && isset($row['id'])) {
                        self::$actionHits[] = (string) $row['id'];
                    }

                    return ActionResult::success('Pinged');
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_noop', 'Bulk No-Op')
                ->handle(static fn (): ActionResult => ActionResult::success('Done')),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->triggerLabel('New Order')
            ->fields([
                ActionField::text('order_number', 'Order #')->rules(['required', 'string']),
            ]);
    }
}

final class HttpApiQuickCreateWithClosureTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return HttpApiDataSource::make('https://api.example.test')
            ->endpoint('/v1/orders');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->triggerLabel('New Order')
            ->fields([
                ActionField::text('order_number', 'Order #')->rules(['required', 'string']),
            ])
            ->createUsing(static fn (array $values, Request $request): array => [
                'id' => 'created-99',
                'order_number' => $values['order_number'],
            ]);
    }
}

final class HttpApiRedirectOrdersTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return HttpApiDataSource::make('https://api.example.test')
            ->endpoint('/v1/orders')
            ->maxRedirects(2);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class HttpApiStaleOrdersTable extends AbstractTable
{
    public static int $calls = 0;

    public static bool $failUpstream = false;

    public function dataSource(): ?DataSource
    {
        return HttpApiDataSource::make('https://api.example.test')
            ->endpoint('/v1/orders')
            ->retry(times: 0, sleepMs: 0)
            ->cache(ttlSeconds: 60, store: 'array', varyByUser: false, staleTtlSeconds: 600);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}
