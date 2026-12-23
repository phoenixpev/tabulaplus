<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertCondition;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertEvaluator;
use Tabula\Alerts\AlertManager;
use Tabula\Alerts\AlertMetric;
use Tabula\Alerts\TableAlertRecord;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduleCadence;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\AlertOperator;
use Tabula\Enums\AutomationStatus;
use Tabula\Enums\DateBucket;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PivotCalculation;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Fx\FxConfig;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\Pivot\PivotDimension;
use Tabula\Pivot\PivotMeasure;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\SavedViewData;

final class PivotQueryResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_validator_coerces_array_and_csv_view_options_and_rejects_overlapping_axes(): void
    {
        $table = new PivotOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);

        $csvState = $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'view_options' => [
                'rows' => 'status,team_id',
                'cols' => 'currency',
                'measures' => 'revenue,avg_order',
                'calc' => 'pct_row',
                'sort_by' => 'total:revenue',
                'sort_dir' => 'desc',
            ],
        ]));
        $this->assertSame(['status', 'team_id'], $csvState->viewOptions['rows']);
        $this->assertSame(['currency'], $csvState->viewOptions['cols']);
        $this->assertSame(['revenue', 'avg_order'], $csvState->viewOptions['measures']);
        $this->assertSame('pct_row', $csvState->viewOptions['calc']);

        $arrayState = $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['currency'],
                'measures' => ['revenue'],
            ],
        ]));
        $this->assertSame(['status'], $arrayState->viewOptions['rows']);
        $this->assertSame(['currency'], $arrayState->viewOptions['cols']);

        // SavedViewData preserves pivot view_options and currency.
        $reqSaved = Request::create('/orders', 'GET');
        $builder = TableBuilder::resolve($table, $config, $reqSaved);
        $sanitized = SavedViewData::sanitizeState([
            'mode' => 'pivot',
            'currency' => 'usd',
            'view_options' => [
                'rows' => 'status',
                'cols' => ['currency'],
                'measures' => ['revenue'],
                'calc' => 'pct_grand_total',
            ],
        ], $config, $builder->columns(), $builder->filters(), $table, $reqSaved, $builder);
        $this->assertSame(['status'], $sanitized['view_options']['rows']);
        $this->assertSame(['currency'], $sanitized['view_options']['cols']);
        $this->assertSame('pct_grand_total', $sanitized['view_options']['calc']);
        $this->assertSame('USD', $sanitized['currency']);

        // Overlapping rows & cols rejected with 422.
        $this->expectException(ValidationException::class);
        $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['status'],
            ],
        ]));
    }

    public function test_pivot_executes_bounded_queries_skips_listing_and_matches_across_datasources(): void
    {
        $seed = [
            ['order_number' => 'O-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 10:00:00'],
            ['order_number' => 'O-2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-02 10:00:00'],
            ['order_number' => 'O-3', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-03 10:00:00'],
            ['order_number' => 'O-4', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-04 10:00:00'],
            ['order_number' => 'O-5', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 5000, 'ordered_at' => '2026-10-05 10:00:00'],
        ];

        foreach ($seed as $row) {
            Order::create($row);
        }

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $eloquentTable = new PivotOrdersTable;
        $req = Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['currency'],
                'measures' => ['revenue', 'avg_order'],
                'sort_by' => 'label',
                'sort_dir' => 'asc',
            ],
        ]);
        $state = $validator->validate($eloquentTable, $eloquentTable->resolveConfig(), $req);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $exec = $engine->execute($eloquentTable, $eloquentTable->resolveConfig(), $state, $req);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Skips paginated row listing query; executes <= 3 pivot SQL queries.
        $this->assertCount(0, $exec->result->rows);
        $this->assertSame(5, $exec->result->total);
        $this->assertLessThanOrEqual(3, count($queries), 'Expected <= 3 SQL queries in pivot mode, got: '.count($queries));

        $pivot = $exec->pivot;
        $this->assertNotNull($pivot);
        $this->assertSame(5, $pivot['matched_rows']);
        $this->assertFalse($pivot['truncated_rows']);
        $this->assertFalse($pivot['truncated_columns']);
        $this->assertFalse($pivot['truncated_cells']);
        $this->assertCount(2, $pivot['leaf_columns']);
        $this->assertCount(2, $pivot['column_headers']);
        $this->assertSame(1, $pivot['column_headers'][0]['col_span']);

        // Native mixed-currency segregation in cells, row totals, and grand totals when FX is inactive.
        $pending = collect($pivot['rows'])->firstWhere('key', 'pending');
        $this->assertNotNull($pending);
        $this->assertSame(['USD' => 1000], $pending['cells']['USD']['revenue']['value']);
        $this->assertSame(['EUR' => 9000], $pending['cells']['EUR']['revenue']['value']);
        $this->assertSame(['EUR' => 9000, 'USD' => 1000], $pending['totals']['revenue']['value']);
        $this->assertSame(['EUR' => 3000, 'USD' => 1000], $pending['totals']['avg_order']['value']);

        // Parity across QueryBuilderDataSource and CollectionDataSource.
        foreach ([
            'query_builder' => new PivotQueryBuilderTable,
            'collection' => new PivotCollectionTable(collect($seed)),
        ] as $label => $table) {
            $tExec = $engine->execute($table, $table->resolveConfig(), $validator->validate($table, $table->resolveConfig(), $req), $req);
            $this->assertSame(0, $tExec->result->rows->count(), $label);
            $this->assertSame(5, $tExec->pivot['matched_rows'], $label);
            $tPending = collect($tExec->pivot['rows'])->firstWhere('key', 'pending');
            $this->assertSame(['EUR' => 9000], $tPending['cells']['EUR']['revenue']['value'], $label);
        }

        // Unsupported custom DataSource returns explicit unsupported_reason flag.
        $unsupportedTable = new PivotUnsupportedDataSourceTable;
        $uExec = $engine->execute($unsupportedTable, $unsupportedTable->resolveConfig(), $validator->validate($unsupportedTable, $unsupportedTable->resolveConfig(), $req), $req);
        $this->assertSame('unsupported_datasource', $uExec->pivot['unsupported_reason'] ?? null);

        // include=summaries without pivot skips pivot computation.
        $noPivotReq = Request::create('/orders', 'GET', ['mode' => 'pivot', 'include' => 'summaries']);
        $noPivotExec = $engine->execute($eloquentTable, $eloquentTable->resolveConfig(), $validator->validate($eloquentTable, $eloquentTable->resolveConfig(), $noPivotReq), $noPivotReq);
        $this->assertNull($noPivotExec->pivot);

        // PivotView::allowInEmbeds() defaults to false (fail-closed in embed endpoint).
        $embedExec = $engine->execute($eloquentTable, $eloquentTable->resolveConfig(), $state, $req, ['endpoint' => 'embed']);
        $this->assertSame('embed_not_allowed', $embedExec->pivot['unsupported_reason'] ?? null);
        $this->assertCount(0, $embedExec->result->rows);
    }

    public function test_calculations_empty_axes_sorting_and_truncation_flags(): void
    {
        Order::create(['order_number' => 'O-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 2500]);
        Order::create(['order_number' => 'O-2', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 7500]);
        Order::create(['order_number' => 'O-3', 'status' => 'zero', 'currency' => 'USD', 'amount_cents' => 0]);

        $table = new PivotOrdersTable(maxRows: 2, maxCols: 1, maxCells: 2);
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        // All 4 calculations including div-by-zero returning display_value: null.
        $baseTable = new PivotOrdersTable;
        $baseConfig = $baseTable->resolveConfig();

        foreach ([PivotCalculation::Value, PivotCalculation::PercentOfRow, PivotCalculation::PercentOfColumn, PivotCalculation::PercentOfGrandTotal] as $calc) {
            $req = Request::create('/orders', 'GET', [
                'mode' => 'pivot',
                'include' => 'pivot',
                'currency' => 'USD',
                'view_options' => [
                    'rows' => ['status'],
                    'cols' => ['currency'],
                    'measures' => ['revenue'],
                    'calc' => $calc->value,
                    'sort_by' => 'total:revenue',
                    'sort_dir' => 'desc',
                ],
            ]);
            $exec = $engine->execute($baseTable, $baseConfig, $validator->validate($baseTable, $baseConfig, $req), $req);
            $pivot = $exec->pivot;
            $this->assertSame($calc->value, $pivot['calculation']);
            $this->assertSame('completed', $pivot['rows'][0]['key']);

            $completedCell = $pivot['rows'][0]['cells']['USD']['revenue'];
            $zeroCell = collect($pivot['rows'])->firstWhere('key', 'zero')['cells']['USD']['revenue'];

            if ($calc === PivotCalculation::Value) {
                $this->assertSame(7500, $completedCell['display_value']);
            } elseif ($calc === PivotCalculation::PercentOfRow) {
                $this->assertEquals(100.0, $completedCell['display_value']);
                $this->assertNull($zeroCell['display_value']);
            } elseif ($calc === PivotCalculation::PercentOfColumn || $calc === PivotCalculation::PercentOfGrandTotal) {
                $this->assertEquals(75.0, $completedCell['display_value']);
            }
        }

        // Empty rows, empty cols, and both empty.
        foreach ([
            ['rows' => [], 'cols' => ['currency']],
            ['rows' => ['status'], 'cols' => []],
            ['rows' => [], 'cols' => []],
        ] as $opts) {
            $req = Request::create('/orders', 'GET', [
                'mode' => 'pivot',
                'include' => 'pivot',
                'view_options' => array_merge($opts, ['measures' => ['revenue']]),
            ]);
            $exec = $engine->execute($baseTable, $baseConfig, $validator->validate($baseTable, $baseConfig, $req), $req);
            $this->assertSame(3, $exec->pivot['matched_rows']);
            $this->assertNotEmpty($exec->pivot['rows']);
        }

        // Truncation flags triggered cleanly.
        Order::create(['order_number' => 'O-4', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 500]);
        $truncReq = Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => ['rows' => ['status'], 'cols' => ['currency'], 'measures' => ['revenue']],
        ]);
        $truncExec = $engine->execute($table, $config, $validator->validate($table, $config, $truncReq), $truncReq);
        $this->assertTrue($truncExec->pivot['truncated_rows']);
        $this->assertTrue($truncExec->pivot['truncated_columns']);
        $this->assertSame(1, count($truncExec->pivot['leaf_columns']));
        $this->assertLessThanOrEqual(2, count($truncExec->pivot['rows']));
    }

    public function test_pivot_fx_spot_and_transaction_date_chunked_fallback(): void
    {
        config()->set('tabula.fx.sql_case_pair_threshold', 2);

        $rates = [
            'EUR/USD@2026-10-01' => '1.1',
            'EUR/USD@2026-10-02' => '1.2',
            'EUR/USD@2026-10-03' => '1.3',
        ];
        Order::create(['order_number' => 'O-1', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 10:00:00']);
        Order::create(['order_number' => 'O-2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000, 'ordered_at' => '2026-10-02 10:00:00']);
        Order::create(['order_number' => 'O-3', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000, 'ordered_at' => '2026-10-03 10:00:00']);
        Order::create(['order_number' => 'O-4', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 400, 'ordered_at' => '2026-10-03 10:00:00']);

        $table = new PivotFxOrdersTable(
            FxRateMode::TransactionDate,
            new StaticFxRateProvider($rates),
        );
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $req = Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'include' => 'pivot',
            'currency' => 'USD',
            'view_options' => ['rows' => ['status'], 'cols' => ['currency'], 'measures' => ['revenue']],
        ]);
        $exec = $engine->execute($table, $config, $validator->validate($table, $config, $req), $req);

        $this->assertNotNull($exec->fxContext);
        $this->assertTrue($exec->fxContext->usesChunkedFallback());
        $this->assertSame('USD', $exec->fxMeta['reporting_currency']);

        // 1100 + 1200 + 1300 + 400 = 4000 USD cents.
        $this->assertSame(4000, $exec->pivot['grand_total']['revenue']['value']);
        $this->assertSame('USD', $exec->pivot['measures'][0]['currency']);
    }

    public function test_partner_portal_scope_hook_fails_closed_and_enforces_immutable_scope(): void
    {
        Order::create(['order_number' => 'T1-1', 'team_id' => 1, 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'T2-1', 'team_id' => 2, 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 200]);

        $grant = new PartnerPortalGrantRecord(
            id: 'grant_1',
            tableName: 'orders',
            tableClass: PivotOrdersTable::class,
            routeNamePrefix: 'portal.orders',
            routeParams: [],
            tenantScope: null,
            label: 'Team 1',
            recipientEmail: 'partner@example.com',
            tokenHash: hash('sha256', 'tb_pt_secret'),
            tokenPrefix: 'tb_pt_sec',
            scopeValues: ['team_id' => 1],
            allowedColumns: ['order_number', 'status', 'amount_cents'],
            allowedEditableColumns: [],
            allowedActions: [],
            allowAttachmentsView: false,
            allowAttachmentsUpload: false,
            allowAttachmentsDelete: false,
            allowCommentsView: false,
            allowCommentsCreate: false,
            allowExports: false,
            allowedExportFormats: [],
            requireOtp: false,
            maxUses: null,
            useCount: 0,
            rateLimitPerMinute: null,
            createdByActorId: null,
            expiresAt: CarbonImmutable::now()->addDay(),
            revokedAt: null,
            lastAccessedAt: null,
            metadata: [],
            createdAt: CarbonImmutable::now(),
            updatedAt: CarbonImmutable::now(),
        );

        $portalConfig = PartnerPortalConfig::make()
            ->scopeColumns(['team_id' => 'team_id'])
            ->allowedColumns(['order_number', 'status', 'amount_cents']);

        $engine = $this->app->make(TableQueryEngine::class);

        // Missing portal config fails closed with 403.
        $noCfgTable = new PivotOrdersTable;
        $noCfgReq = Request::create('/orders', 'GET');
        PartnerPortalContext::attach($noCfgReq, $grant, null, null);
        try {
            $engine->execute($noCfgTable, $noCfgTable->resolveConfig(), new TableQueryState, $noCfgReq);
            $this->fail('Expected 403 HttpException when PartnerPortalConfig is missing.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Valid portal request scopes rows strictly to team_id = 1.
        $portalTable = new PortalScopedOrdersTable($portalConfig);
        $portalReq = Request::create('/orders', 'GET');
        PartnerPortalContext::attach($portalReq, $grant, null, $portalConfig);
        $exec = $engine->execute($portalTable, $portalTable->resolveConfig(), new TableQueryState, $portalReq);
        $this->assertSame(['T1-1'], $exec->result->rows->pluck('order_number')->all());

        // Tampered query_builder filter targeting team_id fails with 422.
        $tamperedState = new TableQueryState(filters: [
            'qb' => ['combinator' => 'and', 'rules' => [['field' => 'team_id', 'operator' => '=', 'value' => 2]]],
        ]);
        try {
            $engine->execute($portalTable, $portalTable->resolveConfig(), $tamperedState, $portalReq);
            $this->fail('Expected 422 HttpException on tampered portal scope filter.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_alert_evaluator_uses_policy_aware_delivery_channel_count_and_response_cache_clamps_fx_ttl(): void
    {
        $fakeChannel = new FakePolicyAwareAlertChannel;
        $this->app->make(TabulaManager::class)->extendDeliveryChannel('fake_policy', static fn (): DeliveryChannelDriver => $fakeChannel);

        $evaluator = new AlertEvaluator(
            alertManager: $this->app->make(AlertManager::class),
            channelManager: $this->app->make(DeliveryChannelManager::class),
            engine: $this->app->make(TableQueryEngine::class),
            validator: $this->app->make(TableRequestValidator::class),
        );

        $record = new TableAlertRecord(
            id: 'alert_1',
            tableName: 'orders',
            tableClass: PivotOrdersTable::class,
            ownerType: 'App\\Models\\User',
            ownerId: '1',
            tenantScope: null,
            savedViewId: null,
            schemaVersion: 1,
            name: 'High Revenue',
            state: [],
            executionMeta: [],
            condition: new AlertCondition('revenue', AlertOperator::Gt, 100.0),
            cadence: new ScheduleCadence(ScheduleCadencePreset::Hourly, null, 0),
            cronExpression: '0 * * * *',
            timezone: 'UTC',
            channel: 'fake_policy',
            recipients: ['a@example.com', 'b@example.com'],
            isEnabled: true,
            status: AutomationStatus::Active,
        );

        $owner = new class implements Authenticatable
        {
            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return 1;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): string
            {
                return '';
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            public function setRememberToken($value): void {}

            public function getRememberTokenName(): string
            {
                return 'remember_token';
            }
        };

        $method = new ReflectionMethod($evaluator, 'deliverNotification');
        $count = $method->invoke(
            $evaluator,
            $record,
            AlertMetric::sum('amount_cents', 'Revenue'),
            new PivotOrdersTable,
            $owner,
            Request::create('/orders', 'GET'),
            AlertConfig::make()->channels(['fake_policy']),
            500,
            100,
            false,
            CarbonImmutable::now(),
        );

        $this->assertSame(7, $count);
        $this->assertTrue($fakeChannel->delivered);

        // Response cache clamps stale FX TTL to <= 30s and isolates cache key by currency.
        config()->set('tabula.fx.cache.enabled', true);
        config()->set('tabula.fx.cache.ttl_seconds', 60);
        Cache::flush();

        $cache = $this->app->make(TableResponseCache::class);
        $table = new PivotFxOrdersTable(FxRateMode::Spot, new StaticFxRateProvider(['EUR/USD' => '1.1']));
        $config = $table->resolveConfig()->cache(300);
        $req = Request::create('/orders', 'GET', ['currency' => 'USD']);

        $calls = 0;
        $payload = $cache->rememberPayload(
            $table,
            $config,
            new TableQueryState(currency: 'USD'),
            $req,
            'schema1',
            false,
            static function () use (&$calls): array {
                $calls++;

                return ['rows' => [], 'meta' => ['fx' => ['active' => true, 'stale' => true]]];
            },
        );
        $this->assertSame(1, $calls);
        $this->assertTrue($payload['meta']['fx']['stale']);

        $cache->rememberPayload(
            $table,
            $config,
            new TableQueryState(currency: 'USD'),
            $req,
            'schema1',
            false,
            static function () use (&$calls): array {
                $calls++;

                return ['rows' => []];
            },
        );
        $this->assertSame(1, $calls);
    }

    public function test_string_dimension_with_both_null_and_empty_string_does_not_double_count(): void
    {
        Order::create(['order_number' => 'P-NULL', 'status' => 'open', 'notes' => null, 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'P-EMPTY', 'status' => 'open', 'notes' => '', 'currency' => 'USD', 'amount_cents' => 250]);
        Order::create(['order_number' => 'P-ALPHA', 'status' => 'open', 'notes' => 'Alpha', 'currency' => 'USD', 'amount_cents' => 500]);

        $table = new PivotNullableStringDimensionTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $req = Request::create('/orders', 'GET', [
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => [
                'rows' => ['notes'],
                'cols' => ['currency'],
                'measures' => ['revenue', 'row_total_count'],
                'sort_by' => 'label',
                'sort_dir' => 'asc',
            ],
        ]);

        $exec = $engine->execute($table, $config, $validator->validate($table, $config, $req), $req);
        $pivot = $exec->pivot;

        $this->assertNotNull($pivot);
        $this->assertSame(3, $pivot['matched_rows']);
        $this->assertCount(2, $pivot['rows']);

        $blank = collect($pivot['rows'])->firstWhere('key', '');
        $this->assertNotNull($blank);
        $this->assertSame(2, $blank['row_count']);
        $this->assertSame(350, $blank['cells']['USD']['revenue']['value']);
        $this->assertSame(2, $blank['cells']['USD']['row_total_count']['value']);
        $this->assertSame(2, $blank['cells']['USD']['row_total_count']['count']);
        $this->assertSame(350, $blank['totals']['revenue']['value']);
        $this->assertSame(2, $blank['totals']['row_total_count']['value']);

        $alpha = collect($pivot['rows'])->firstWhere('key', 'Alpha');
        $this->assertNotNull($alpha);
        $this->assertSame(1, $alpha['row_count']);
        $this->assertSame(500, $alpha['cells']['USD']['revenue']['value']);
        $this->assertSame(500, $alpha['totals']['revenue']['value']);

        $this->assertSame(850, $pivot['column_totals']['USD']['revenue']['value']);
        $this->assertSame(3, $pivot['column_totals']['USD']['row_total_count']['value']);
        $this->assertSame(850, $pivot['grand_total']['revenue']['value']);
        $this->assertSame(3, $pivot['grand_total']['row_total_count']['value']);
    }
}

final class PivotNullableStringDimensionTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')->currency('USD'),
        ];
    }

    public function viewModes(): array
    {
        return [
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('notes', 'Notes'),
                    PivotDimension::make('currency', 'Currency'),
                ])
                ->measures([
                    PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')->format('money')->currency('USD')->inCents(true),
                    PivotMeasure::count('row_total_count', null, 'Row Count'),
                ])
                ->defaultRows(['notes'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue', 'row_total_count']),
        ];
    }
}

final class PivotOrdersTable extends AbstractTable
{
    public function __construct(
        private readonly int $maxRows = 100,
        private readonly int $maxCols = 50,
        private readonly int $maxCells = 5000,
    ) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(FxConfig::make()->allowedCurrencies(['USD', 'EUR']));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function viewModes(): array
    {
        return [
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('team_id', 'Team'),
                    PivotDimension::make('currency', 'Currency'),
                    PivotDimension::date('ordered_month', 'Order Month', DateBucket::Month, 'ordered_at'),
                ])
                ->measures([
                    PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')->format('money')->currencyColumn('currency')->inCents(true),
                    PivotMeasure::avg('avg_order', 'amount_cents', 'Avg Order')->format('money')->currencyColumn('currency')->inCents(true),
                ])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue'])
                ->maxRows($this->maxRows)
                ->maxColumns($this->maxCols)
                ->maxCells($this->maxCells),
        ];
    }
}

final class PivotQueryBuilderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(fn () => DB::table('orders'), 'id');
    }

    public function columns(): array
    {
        return (new PivotOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotOrdersTable)->viewModes();
    }
}

final class PivotCollectionTable extends AbstractTable
{
    /** @param Collection<int, array<string, mixed>> $rows */
    public function __construct(private readonly Collection $rows) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return CollectionDataSource::make(fn () => $this->rows, 'order_number');
    }

    public function columns(): array
    {
        return (new PivotOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotOrdersTable)->viewModes();
    }
}

final class PivotUnsupportedDataSourceTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return new class implements DataSource
        {
            public function capabilities(): DataSourceCapabilities
            {
                return new DataSourceCapabilities;
            }

            public function execute(object $context): DataSourceResult
            {
                return new DataSourceResult(collect(), PaginationMode::None, 1, 0, 0, false, false, 1, null, null, null, null, false, false);
            }

            public function findRow(string $rowKey, object $context): mixed
            {
                return null;
            }

            public function cursor(object $context): iterable
            {
                return [];
            }

            public function summarize(object $context, array $summaries): array
            {
                return [];
            }

            public function groupCounts(object $context, object $group, array $summaries): array
            {
                return [];
            }

            public function tabCounts(object $context, array $tabs): array
            {
                return [];
            }

            public function chartSeries(object $context, array $charts): array
            {
                return [];
            }

            public function distinctOptions(object $context, string $column, string $search, int $limit): array
            {
                return [];
            }
        };
    }

    public function columns(): array
    {
        return (new PivotOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotOrdersTable)->viewModes();
    }
}

final class PivotFxOrdersTable extends AbstractTable
{
    public function __construct(
        private readonly FxRateMode $rateMode,
        private readonly StaticFxRateProvider $provider,
    ) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->reportingCurrency('USD')
                ->allowedCurrencies(['USD', 'EUR'])
                ->fxColumn('currency')
                ->dateColumn('ordered_at')
                ->rateMode($this->rateMode)
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible)
                ->provider($this->provider),
        );
    }

    public function columns(): array
    {
        return (new PivotOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotOrdersTable)->viewModes();
    }
}

final class PortalScopedOrdersTable extends AbstractTable
{
    public function __construct(private readonly PartnerPortalConfig $portalConfig) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->partnerPortal($this->portalConfig);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }
}

final class FakePolicyAwareAlertChannel implements DeliveryChannelDriver, PolicyAwareDeliveryChannel
{
    public bool $delivered = false;

    public function key(): string
    {
        return 'fake_policy';
    }

    public function label(): string
    {
        return 'Fake Policy';
    }

    public function supportsSchedules(): bool
    {
        return false;
    }

    public function supportsAlerts(): bool
    {
        return true;
    }

    public function targetSchema(Request $request): array
    {
        return ['mode' => 'emails'];
    }

    public function validateRecipients(array $recipients, Request $request, RecipientPolicy $policy): array
    {
        return $recipients;
    }

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void {}

    public function deliverAlert(AlertDeliveryPayload $payload): void
    {
        $this->delivered = true;
    }

    public function targetSchemaForPolicy(Request $request, RecipientPolicy $policy): array
    {
        return ['mode' => 'emails'];
    }

    public function countResolvedTargets(array $recipients, Authenticatable $owner, Request $request, RecipientPolicy $policy): int
    {
        return 7;
    }
}
