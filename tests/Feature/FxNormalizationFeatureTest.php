<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertEvaluator;
use Tabula\Alerts\AlertManager;
use Tabula\Alerts\AlertMetric;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comparison\PeriodComparisonConfig;
use Tabula\Contracts\FxRateProvider;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Filters\DateRangeFilter;
use Tabula\Fx\FxConfig;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxRateQuote;
use Tabula\Grouping\RowGroup;
use Tabula\Pivot\PivotDimension;
use Tabula\Pivot\PivotMeasure;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Summaries\Average;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\Modes\TableView;

final class FxNormalizationFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Cache::flush();
        Tabula::clearFakeFx();
        config()->set('tabula.routing.export_throttle', null);
    }

    protected function tearDown(): void
    {
        Tabula::clearFakeFx();
        $this->travelBack();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_fx_normalizes_cell_meta_summaries_multi_level_groups_charts_and_pivot_preserving_native_cells(): void
    {
        Tabula::fakeFx([
            'EUR:USD' => '1.0845',
            'GBP:USD' => '1.25',
        ]);

        Order::create(['order_number' => 'FX-USD', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 10:00:00']);
        Order::create(['order_number' => 'FX-EUR', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000, 'ordered_at' => '2026-10-02 10:00:00']);
        Order::create(['order_number' => 'FX-GBP', 'status' => 'completed', 'currency' => 'GBP', 'amount_cents' => 2000, 'ordered_at' => '2026-10-03 10:00:00']);

        Route::table('/fx-all', FxHttpAllFeaturesTable::class)->name('fx.all');

        $res = $this->getJson('/fx-all?currency=USD&group_by=status,currency&include=schema,counts,summaries,groups,charts,rows')->assertOk();
        $res->assertJsonPath('state.currency', 'USD')
            ->assertJsonPath('schema.capabilities.fx_normalization', true)
            ->assertJsonPath('schema.fx.enabled', true)
            ->assertJsonPath('schema.fx.allowed_currencies', ['USD', 'EUR', 'GBP', 'XYZ'])
            ->assertJsonPath('meta.fx.active', true)
            ->assertJsonPath('meta.fx.reporting_currency', 'USD')
            ->assertJsonPath('meta.fx.stale', false)
            ->assertJsonPath('meta.fx.unconvertible_count', 0)
            ->assertJsonPath('meta.fx.missing_rates', []);

        $this->assertNotEmpty($res->json('meta.fx.rates_used'));

        // Native raw row.cells remain untouched; converted display metadata travels in row._cell_meta[col]['fx'].
        $rows = collect($res->json('data'))->keyBy(static fn (array $r): string => (string) $r['cells']['order_number']);
        $this->assertSame(1000, $rows['FX-EUR']['cells']['amount_cents']);
        $this->assertSame(2000, $rows['FX-GBP']['cells']['amount_cents']);
        $this->assertSame(1000, $rows['FX-USD']['cells']['amount_cents']);

        $eurFx = $rows['FX-EUR']['_cell_meta']['amount_cents']['fx'];
        $this->assertSame(1085, $eurFx['converted']); // 1000 * 1.0845 = 1084.5 -> half-up 1085
        $this->assertSame('USD', $eurFx['currency']);
        $this->assertTrue($eurFx['in_cents']);
        $this->assertSame(1000, $eurFx['native_amount']);
        $this->assertSame('EUR', $eurFx['native_currency']);
        $this->assertSame('1.0845', $eurFx['rate']);
        $this->assertSame('fake', $eurFx['source']);
        $this->assertFalse($eurFx['stale']);
        $this->assertFalse($eurFx['unconvertible']);
        $this->assertNotEmpty($eurFx['as_of']);

        $usdFx = $rows['FX-USD']['_cell_meta']['amount_cents']['fx'];
        $this->assertSame(1000, $usdFx['converted']);
        $this->assertSame('1', $usdFx['rate']);
        $this->assertSame('identity', $usdFx['source']);
        $this->assertFalse($usdFx['unconvertible']);

        // Footer summaries consolidate into USD: 1000 + 1085 + 2500 = 4585 (rounded from 4584.5).
        $res->assertJsonPath('summaries.amount_cents.0.value', 4585)
            ->assertJsonPath('summaries.amount_cents.0.currency', 'USD')
            ->assertJsonPath('summaries.amount_cents.0.fx_normalized', true);

        // Multi-level groups consolidate into USD.
        $pendingGroup = collect($res->json('groups'))->firstWhere('key', 'pending');
        $this->assertSame(2085, $pendingGroup['summaries']['amount_cents'][0]['value']);
        $this->assertSame('USD', $pendingGroup['summaries']['amount_cents'][0]['currency']);
        $this->assertTrue($pendingGroup['summaries']['amount_cents'][0]['fx_normalized']);

        // Charts consolidate into USD.
        $res->assertJsonPath('charts.by_status.meta.currency', 'USD')
            ->assertJsonPath('charts.by_status.meta.fx_normalized', true);
        $chartPoints = collect($res->json('charts.by_status.points'))->keyBy('key');
        $this->assertEquals(2085, $chartPoints['pending']['value']);
        $this->assertEquals(2500, $chartPoints['completed']['value']);

        // Pivot view consolidates into USD.
        $pivotRes = $this->getJson('/fx-all?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'currency' => 'USD',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['currency'],
                'measures' => ['revenue'],
                'calc' => 'pct_row',
            ],
        ]))->assertOk();

        $pivotRes->assertJsonPath('pivot.grand_total.revenue.value', 4585)
            ->assertJsonPath('pivot.measures.0.currency', 'USD');
        $pivotRows = collect($pivotRes->json('pivot.rows'))->keyBy('key');
        $this->assertSame(2085, $pivotRows['pending']['totals']['revenue']['value']);
        $this->assertSame(2500, $pivotRows['completed']['totals']['revenue']['value']);
    }

    public function test_fx_selection_summary_via_post_set_and_fail_mode_422(): void
    {
        Tabula::fakeFx([
            'EUR:USD' => '1.1',
            'GBP:USD' => '1.25',
        ]);

        Order::create(['order_number' => 'SEL-EUR', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'SEL-GBP', 'status' => 'pending', 'currency' => 'GBP', 'amount_cents' => 2000]);
        Order::create(['order_number' => 'SEL-USD', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 500]);

        Route::table('/fx-sel', FxHttpAllFeaturesTable::class)->name('fx.sel');

        $listRes = $this->getJson('/fx-sel')->assertOk();
        $keysByOrder = collect($listRes->json('data'))->mapWithKeys(
            static fn (array $r): array => [(string) $r['cells']['order_number'] => (string) $r['_key']],
        )->all();

        $selRes = $this->postJson('/fx-sel/set', [
            'operation' => 'selection_summary',
            'keys' => [$keysByOrder['SEL-EUR'], $keysByOrder['SEL-GBP']],
            'excluded_keys' => [],
            'query' => ['currency' => 'USD'],
        ])->assertOk();

        $selRes->assertJsonPath('ok', true)
            ->assertJsonPath('count', 2)
            ->assertJsonPath('summaries.amount_cents.0.value', 3600)
            ->assertJsonPath('summaries.amount_cents.0.currency', 'USD')
            ->assertJsonPath('summaries.amount_cents.0.fx_normalized', true);

        // Missing rate under Fail fallback returns 422 fx_rate_unavailable on selection_summary.
        Order::create(['order_number' => 'SEL-XYZ', 'status' => 'pending', 'currency' => 'XYZ', 'amount_cents' => 500]);
        Route::table('/fx-sel-fail', FxHttpFailFallbackTable::class)->name('fx.sel.fail');
        $failList = $this->getJson('/fx-sel-fail?currency=native')->assertOk();
        $xyzKey = collect($failList->json('data'))
            ->firstWhere('cells.order_number', 'SEL-XYZ')['_key'];

        $this->postJson('/fx-sel-fail/set', [
            'operation' => 'selection_summary',
            'keys' => [$xyzKey],
            'excluded_keys' => [],
            'query' => ['currency' => 'USD'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'fx_rate_unavailable')
            ->assertJsonPath('missing_pairs', ['XYZ->USD']);
    }

    public function test_fx_period_comparison_unlocks_consolidated_sparklines(): void
    {
        Tabula::fakeFx([
            'EUR:USD' => '1.1',
            'GBP:USD' => '1.25',
        ]);

        // March 2026: EUR 1000 (1100 USD) + USD 900 = 2000 USD.
        Order::create(['order_number' => 'CMP-1', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 1000, 'ordered_at' => '2026-03-10 12:00:00']);
        Order::create(['order_number' => 'CMP-2', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 900, 'ordered_at' => '2026-03-20 12:00:00']);
        // February 2026: GBP 800 (1000 USD).
        Order::create(['order_number' => 'CMP-3', 'status' => 'completed', 'currency' => 'GBP', 'amount_cents' => 800, 'ordered_at' => '2026-02-10 12:00:00']);

        Route::table('/fx-cmp', FxHttpComparisonTable::class)->name('fx.cmp');

        $res = $this->getJson('/fx-cmp?currency=USD&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom')->assertOk();
        $res->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 2000)
            ->assertJsonPath('summaries.amount_cents.0.currency', 'USD')
            ->assertJsonPath('summaries.amount_cents.0.fx_normalized', true)
            ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 1000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.delta', 1000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.delta_percent', 100);

        $sparkline = $res->json('summaries.amount_cents.0.comparison.sparkline');
        $this->assertIsArray($sparkline);
        $this->assertCount(6, $sparkline['values']);
    }

    public function test_fx_alerts_test_alert_evaluate_record_and_missing_rate_exception(): void
    {
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamps();
        });

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_table_alerts_table.php.stub',
            'create_tabula_alert_runs_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        Mail::fake();
        config()->set('tabula.alerts.driver', 'database');
        config()->set('tabula.preferences.driver', 'database');

        Tabula::fakeFx([
            'EUR:USD' => '1.2',
        ]);

        $user = FxHttpAlertUser::create(['name' => 'FX Owner', 'email' => 'fx-owner@example.com']);

        // Native sum would be 2000; FX-normalized USD sum is 1000 + 1200 = 2200 (> threshold 2100).
        Order::create(['order_number' => 'AL-USD', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'AL-EUR', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000]);

        Route::table('/fx-alerts', FxHttpAlertTable::class)->name('fx.alerts');
        RateLimiter::clear('tabula:automations:throttle:test_alert:fx_http_alert:user:'.$user->id);

        $this->actingAs($user)
            ->postJson('/fx-alerts/set', [
                'operation' => 'test_alert',
                'state' => ['currency' => 'USD'],
                'condition' => [
                    'metric' => 'sum:amount_cents',
                    'operator' => 'gt',
                    'threshold' => 2100,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('current_value', 2200)
            ->assertJsonPath('would_trigger', true);

        $createRes = $this->actingAs($user)
            ->postJson('/fx-alerts/set', [
                'operation' => 'create_alert',
                'name' => 'FX Consolidated Revenue',
                'state' => ['currency' => 'USD'],
                'condition' => [
                    'metric' => 'sum:amount_cents',
                    'operator' => 'gt',
                    'threshold' => 2100,
                    'only_on_state_change' => true,
                    'cooldown_minutes' => 30,
                ],
                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'mail',
            ], ['Idempotency-Key' => 'fx-alert-create-1'])
            ->assertCreated();

        $alertId = (string) $createRes->json('alert.id');
        $record = $this->app->make(AlertManager::class)->driver()->findById($alertId);
        $this->assertNotNull($record);
        $this->assertSame('USD', $record->state['currency']);

        $this->app->make(AlertEvaluator::class)->evaluateRecord($record);
        $run = DB::table('tabula_alert_runs')->where('alert_id', $alertId)->first();
        $this->assertNotNull($run);
        $this->assertSame('triggered', $run->outcome);
        $this->assertEquals(2200, $run->value);

        // Missing rate in KeepNative or Fail mode throws FxRateUnavailableException in AlertEvaluator.
        Order::create(['order_number' => 'AL-XYZ', 'status' => 'pending', 'currency' => 'XYZ', 'amount_cents' => 300]);
        $failTable = new FxHttpFailFallbackTable;
        $failConfig = $failTable->resolveConfig();
        $req = Request::create('/fx-alerts', 'GET');
        $state = $this->app->make(TableRequestValidator::class)->validateQueryStateArray($failTable, $failConfig, ['currency' => 'USD'], $req);

        $this->expectException(FxRateUnavailableException::class);
        $this->app->make(AlertEvaluator::class)->evaluateMetricValue(
            table: $failTable,
            config: $failConfig,
            state: $state,
            request: $req,
            metric: AlertMetric::sum('amount_cents', 'Amount'),
        );
    }

    public function test_fx_exports_support_both_converted_only_and_native_only_and_fail_422(): void
    {
        Tabula::fakeFx([
            'EUR:USD' => '1.1',
        ]);

        Order::create(['order_number' => 'EXP-EUR', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 1000]);

        Route::table('/fx-export-both', FxHttpExportBothTable::class)->name('fx.export.both');
        Route::table('/fx-export-conv', FxHttpExportConvertedOnlyTable::class)->name('fx.export.conv');
        Route::table('/fx-export-native', FxHttpExportNativeOnlyTable::class)->name('fx.export.native');
        Route::table('/fx-export-fail', FxHttpExportFailTable::class)->name('fx.export.fail');

        $body = [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['currency' => 'USD'],
        ];

        // 1. both mode appends converted + rate + source columns and FX metadata header.
        $bothRes = $this->post('/fx-export-both/export', $body)->assertOk();
        $bothCsv = $bothRes->streamedContent();
        $this->assertStringContainsString('Reporting Currency', $bothCsv);
        $this->assertStringContainsString('FX Rate Mode', $bothCsv);
        $this->assertStringContainsString('FX Source', $bothCsv);
        $this->assertStringContainsString('FX Unconvertible Rows', $bothCsv);
        $this->assertStringContainsString('Amount (USD)', $bothCsv);
        $this->assertStringContainsString('Amount (FX Rate)', $bothCsv);
        $this->assertStringContainsString('Amount (FX Source)', $bothCsv);
        $this->assertStringContainsString('1000', $bothCsv);
        $this->assertStringContainsString('1100', $bothCsv);
        $this->assertStringContainsString('1.1', $bothCsv);
        $this->assertStringContainsString('fake', $bothCsv);

        // 2. converted_only mode replaces native column header and value.
        $convRes = $this->post('/fx-export-conv/export', $body)->assertOk();
        $convCsv = $convRes->streamedContent();
        $this->assertStringContainsString('Amount (USD)', $convCsv);
        $this->assertStringNotContainsString('Amount (FX Rate)', $convCsv);
        $this->assertStringNotContainsString('Amount (FX Source)', $convCsv);
        $this->assertStringContainsString('1100', $convCsv);
        $this->assertStringNotContainsString('1000', $convCsv);

        // 3. native_only mode leaves headers & values native with no FX metadata rows.
        $nativeRes = $this->post('/fx-export-native/export', $body)->assertOk();
        $nativeCsv = $nativeRes->streamedContent();
        $this->assertStringNotContainsString('Reporting Currency', $nativeCsv);
        $this->assertStringNotContainsString('Amount (USD)', $nativeCsv);
        $this->assertStringNotContainsString('Amount (FX Rate)', $nativeCsv);
        $this->assertStringContainsString('1000', $nativeCsv);
        $this->assertStringNotContainsString('1100', $nativeCsv);

        // 4. XLSX preparation under both mode includes FX metadata and extra FX columns.
        $table = new FxHttpExportBothTable;
        $req = Request::create('/fx-export-both/export', 'POST');
        $config = $table->resolveConfig($req);
        $builder = TableBuilder::resolve($table, $config, $req);
        $state = $this->app->make(TableRequestValidator::class)->validateQueryStateArray($table, $config, ['currency' => 'USD'], $req);
        $qCtx = ExportRunner::buildQueryContext($table, $config, $state, $req, $builder);
        $cols = ExportRunner::resolveColumns($builder, $config, $req, ['order_number', 'amount_cents'], $table->export());
        $query = ExportRunner::buildEloquentExportQuery($table, $config, $qCtx, $this->app->make(TableQueryEngine::class), $cols, 'filtered');

        $prepared = ExportRunner::prepareWorkbookExport(
            table: $table,
            config: $config,
            exportConfig: $table->export(),
            queryContext: $qCtx,
            exportColumns: $cols,
            request: $req,
            format: 'xlsx',
            scope: 'filtered',
            rawIds: [],
            excludedIds: [],
            query: $query,
            preloadedPageModels: null,
            chunkSize: 100,
            metadataHeader: [],
            sanitizeFormulas: true,
            redactionPlan: null,
            builder: $builder,
        );
        $this->assertContains('Amount (USD)', $prepared['headers']);
        $this->assertContains('Amount (FX Rate)', $prepared['headers']);
        $this->assertContains('Amount (FX Source)', $prepared['headers']);
        $metaLabels = array_column($prepared['driver_options']['metadata_header'] ?? [], 0);
        $this->assertContains('Reporting Currency', $metaLabels);

        // 5. Missing rate in Fail mode returns 422 JSON fx_rate_unavailable.
        Order::create(['order_number' => 'EXP-XYZ', 'status' => 'completed', 'currency' => 'XYZ', 'amount_cents' => 500]);
        $this->postJson('/fx-export-fail/export', $body)
            ->assertStatus(422)
            ->assertJsonPath('code', 'fx_rate_unavailable')
            ->assertJsonPath('missing_pairs', ['XYZ->USD']);
    }

    public function test_all_three_fx_fallback_behaviors_omit_keep_native_and_fail_422(): void
    {
        Tabula::fakeFx([
            'EUR:USD' => '2',
        ]);

        Order::create(['order_number' => 'FB-USD', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'FB-EUR', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'FB-XYZ', 'status' => 'pending', 'currency' => 'XYZ', 'amount_cents' => 500]);

        Route::table('/fx-omit', FxHttpOmitFallbackTable::class)->name('fx.omit');
        Route::table('/fx-keep', FxHttpKeepNativeFallbackTable::class)->name('fx.keep');
        Route::table('/fx-fail', FxHttpFailFallbackTable::class)->name('fx.fail');

        // 1. omit_unconvertible excludes XYZ, reports unconvertible_count & missing_rates.
        $omit = $this->getJson('/fx-omit?currency=USD')->assertOk();
        $omit->assertJsonPath('summaries.amount_cents.0.value', 3000)
            ->assertJsonPath('summaries.amount_cents.0.currency', 'USD')
            ->assertJsonPath('summaries.amount_cents.0.fx_normalized', true)
            ->assertJsonPath('meta.fx.unconvertible_count', 1)
            ->assertJsonPath('meta.fx.missing_rates', ['XYZ->USD']);
        $xyzRow = collect($omit->json('data'))->firstWhere('cells.order_number', 'FB-XYZ');
        $this->assertSame(500, $xyzRow['cells']['amount_cents']);
        $this->assertTrue($xyzRow['_cell_meta']['amount_cents']['fx']['unconvertible']);
        $this->assertNull($xyzRow['_cell_meta']['amount_cents']['fx']['converted']);
        $this->assertNull($xyzRow['_cell_meta']['amount_cents']['fx']['rate']);

        // 2. keep_native segregates converted USD and native XYZ without mixing.
        $keep = $this->getJson('/fx-keep?currency=USD')->assertOk();
        $keep->assertJsonPath('summaries.amount_cents.0.value', ['USD' => 3000, 'XYZ' => 500])
            ->assertJsonPath('summaries.amount_cents.0.fx_normalized', false)
            ->assertJsonPath('meta.fx.missing_rates', ['XYZ->USD']);

        // 3. fail returns HTTP 422 with fx_rate_unavailable code and missing_pairs.
        $this->getJson('/fx-fail?currency=USD')
            ->assertStatus(422)
            ->assertJsonPath('code', 'fx_rate_unavailable')
            ->assertJsonPath('missing_pairs', ['XYZ->USD']);
    }

    public function test_table_response_cache_isolates_currency_keys_and_clamps_stale_fx_ttl(): void
    {
        config()->set('tabula.fx.cache.enabled', true);
        config()->set('tabula.fx.cache.ttl_seconds', 3600);
        config()->set('tabula.fx.cache.stale_while_error', true);
        config()->set('tabula.fx.cache.stale_ttl_seconds', 86400);

        $state = (object) ['rate' => '1.2', 'shouldThrow' => false, 'executions' => 0];
        $this->app->instance('fx.flaky_state', $state);

        Tabula::extendFxRateProvider('flaky_fx', static function () use ($state): FxRateProvider {
            return new class($state) implements FxRateProvider
            {
                public function __construct(private readonly object $state) {}

                public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote
                {
                    return $this->rates([['from' => $from, 'to' => $to, 'as_of' => $asOf]])[FxRateKey::make($from, $to, $asOf)] ?? null;
                }

                public function rates(array $requests): array
                {
                    if ($this->state->shouldThrow) {
                        throw new RuntimeException('Upstream FX offline.');
                    }

                    $out = [];
                    foreach ($requests as $req) {
                        $key = FxRateKey::make($req['from'], $req['to'], $req['as_of'] ?? null);
                        $out[$key] = new FxRateQuote(
                            from: FxRateKey::normalizeCurrency($req['from']),
                            to: FxRateKey::normalizeCurrency($req['to']),
                            rate: $req['from'] === 'EUR' && $req['to'] === 'USD' ? (string) $this->state->rate : '0.5',
                            source: 'flaky_fx',
                            asOf: CarbonImmutable::now('UTC'),
                        );
                    }

                    return $out;
                }
            };
        });

        Order::create(['order_number' => 'CACHE-1', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000]);

        Route::table('/fx-cached', FxHttpCachedTable::class)->name('fx.cached');

        // Key isolation between USD and EUR.
        $usdRes = $this->getJson('/fx-cached?currency=USD')->assertOk();
        $afterUsd = $state->executions;
        $this->assertGreaterThan(0, $afterUsd);

        $eurRes = $this->getJson('/fx-cached?currency=EUR')->assertOk();
        $afterEur = $state->executions;
        $this->assertGreaterThan($afterUsd, $afterEur);

        $usdRes->assertJsonPath('meta.fx.reporting_currency', 'USD')
            ->assertJsonPath('summaries.amount_cents.0.value', 1200);
        $eurRes->assertJsonPath('meta.fx.reporting_currency', 'EUR')
            ->assertJsonPath('summaries.amount_cents.0.value', 1000);

        // Repeated USD hit is served from TableResponseCache.
        $this->getJson('/fx-cached?currency=USD')
            ->assertOk()
            ->assertJsonPath('summaries.amount_cents.0.value', 1200);
        $this->assertSame($afterEur, $state->executions);

        // Advance past fresh FX TTL (3600s) and response cache TTL (300s) while inside stale TTL (86400s).
        $this->travel(3601)->seconds();
        $state->shouldThrow = true;

        $staleRes = $this->getJson('/fx-cached?currency=USD')->assertOk();
        $afterStale = $state->executions;
        $staleRes->assertJsonPath('meta.fx.stale', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 1200);
        $this->assertGreaterThan($afterEur, $afterStale);

        // Upstream recovers; within 30s clamped stale TTL, cached stale payload is still returned.
        $state->shouldThrow = false;
        $state->rate = '1.5';
        $this->travel(10)->seconds();
        $this->getJson('/fx-cached?currency=USD')
            ->assertOk()
            ->assertJsonPath('meta.fx.stale', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 1200);
        $this->assertSame($afterStale, $state->executions);

        // After 31s total (> 30s stale clamp, far below 300s table cache TTL), cache expires and fetches fresh 1.5 rate.
        $this->travel(21)->seconds();
        $freshRes = $this->getJson('/fx-cached?currency=USD')->assertOk();
        $freshRes->assertJsonPath('meta.fx.stale', false)
            ->assertJsonPath('summaries.amount_cents.0.value', 1500);
        $this->assertGreaterThan($afterStale, $state->executions);
    }

    public function test_resolve_schema_and_hash_changes_on_currency_toggle_and_authz_and_toggle_controls(): void
    {
        Tabula::fakeFx(['EUR:USD' => '1.1', 'USD:EUR' => '0.9']);

        Order::create(['order_number' => 'SH-1', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000]);

        Route::table('/fx-schema', FxHttpAllFeaturesTable::class)->name('fx.schema');
        Route::table('/fx-unauth', FxHttpUnauthorizedTable::class)->name('fx.unauth');
        Route::table('/fx-locked', FxHttpLockedToggleTable::class)->name('fx.locked');

        // Unauthorized FX config hides schema and rejects ?currency=USD.
        $unauthRes = $this->getJson('/fx-unauth')->assertOk();
        $unauthRes->assertJsonPath('schema.capabilities.fx_normalization', false)
            ->assertJsonPath('schema.fx', null);
        $this->getJson('/fx-unauth?currency=USD')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);

        // allowUserToggle(false) allows reporting currency and rejects override.
        $this->getJson('/fx-locked?currency=USD')->assertOk();
        $this->getJson('/fx-locked?currency=EUR')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);

        // schema_hash changes when FX authorization differs.
        $authRes = $this->getJson('/fx-schema?currency=USD')->assertOk();
        $this->assertNotSame($unauthRes->json('schema_hash'), $authRes->json('schema_hash'));

        // Spec §7: schema_hash varies when active currency toggles.
        $usdRes = $this->getJson('/fx-schema?currency=USD')->assertOk();
        $eurRes = $this->getJson('/fx-schema?currency=EUR')->assertOk();
        $this->assertNotSame($usdRes->json('schema_hash'), $eurRes->json('schema_hash'));

        // Direct TablePayloadSerializer check on same Request instance does not leak stale WeakMap entry.
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $table = new FxHttpAllFeaturesTable;
        $config = $table->resolveConfig();
        $req = Request::create('/fx-schema', 'GET');
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $usdState = $validator->validateQueryStateArray($table, $config, ['currency' => 'USD'], $req);
        $eurState = $validator->validateQueryStateArray($table, $config, ['currency' => 'EUR'], $req);
        $usdPayload = $serializer->serialize($table, $config, $usdState, $engine->execute($table, $config, $usdState, $req), $req);
        $eurPayload = $serializer->serialize($table, $config, $eurState, $engine->execute($table, $config, $eurState, $req), $req);
        $this->assertNotSame($usdPayload['schema_hash'], $eurPayload['schema_hash']);
    }

    public function test_fx_embed_default_disallowed_vs_allowed_and_sensitive_fx_column_rejection(): void
    {
        Tabula::fakeFx(['EUR:USD' => '1.1']);

        Order::create([
            'order_number' => 'FX-EMB1',
            'status' => 'pending',
            'currency' => 'EUR',
            'amount_cents' => 1000,
            'internal_secret' => 'EUR',
        ]);

        // Default allowInEmbeds() = false -> strips FX metadata & rejects ?currency=USD.
        Route::table('/fx-embed-denied', FxHttpEmbedDeniedTable::class)->name('fx.embed.denied');
        $deniedDefault = $this->getJson(FxHttpEmbedDeniedTable::signedEmbedUrl(ttlMinutes: 10))->assertOk();
        $deniedDefault->assertJsonPath('schema.capabilities.fx_normalization', false)
            ->assertJsonPath('schema.fx', null);
        $this->assertArrayNotHasKey('fx', $deniedDefault->json('meta'));
        $this->assertArrayNotHasKey('fx', $deniedDefault->json('data.0._cell_meta.amount_cents') ?? []);
        $this->assertArrayNotHasKey('fx_normalized', $deniedDefault->json('summaries.amount_cents.0'));

        $this->getJson(FxHttpEmbedDeniedTable::signedEmbedUrl(params: ['currency' => 'USD'], ttlMinutes: 10))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);

        // allowInEmbeds(true) with non-sensitive currency column allows FX in embeds.
        Route::table('/fx-embed-allowed', FxHttpEmbedAllowedTable::class)->name('fx.embed.allowed');
        $allowedRes = $this->getJson(FxHttpEmbedAllowedTable::signedEmbedUrl(params: ['currency' => 'USD'], ttlMinutes: 10))->assertOk();
        $allowedRes->assertJsonPath('schema.capabilities.fx_normalization', true)
            ->assertJsonPath('meta.fx.active', true)
            ->assertJsonPath('summaries.amount_cents.0.fx_normalized', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 1100);

        // allowInEmbeds(true) targeting sensitive fxColumn rejects ?currency=USD with 422.
        Route::table('/fx-embed-sensitive', FxHttpEmbedSensitiveFxColTable::class)->name('fx.embed.sensitive');
        $this->getJson(FxHttpEmbedSensitiveFxColTable::signedEmbedUrl(params: ['currency' => 'USD'], ttlMinutes: 10))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);
    }
}

final class FxHttpAlertUser extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];
}

final class FxHttpAllFeaturesTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(2)
            ->selectionSummaries([
                'amount_cents' => [Sum::make()->label('Selected Total')],
            ])
            ->fx(
                FxConfig::make()
                    ->allowedCurrencies(['USD', 'EUR', 'GBP', 'XYZ'])
                    ->fxColumn('currency')
                    ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([
                    Sum::make()->label('Total'),
                    Average::make()->label('Avg'),
                ]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('by_status', 'Amount by Status')
                ->type(ChartType::Bar)
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('currency', 'Currency'),
                ])
                ->measures([
                    PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')->format('money')->currencyColumn('currency')->inCents(true),
                ])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue']),
        ];
    }
}

final class FxHttpComparisonTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->defaultMode(ComparisonMode::Off)
                ->sparklineBuckets(6),
        )->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR', 'GBP'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at'),
        ];
    }
}

final class FxHttpAlertTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR', 'XYZ'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->metrics([AlertMetric::sum('amount_cents', 'Total Revenue')])
            ->channels(['mail']);
    }
}

final class FxHttpExportBothTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR', 'XYZ'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->withMetadataHeader(true)
            ->fxExportMode('both');
    }
}

final class FxHttpExportConvertedOnlyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->withMetadataHeader(true)
            ->fxExportMode('converted_only');
    }
}

final class FxHttpExportNativeOnlyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->withMetadataHeader(true)
            ->fxExportMode('native_only');
    }
}

final class FxHttpExportFailTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR', 'XYZ'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::Fail),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->withMetadataHeader(true)
            ->fxExportMode('both');
    }
}

final class FxHttpOmitFallbackTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR', 'XYZ'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }
}

final class FxHttpKeepNativeFallbackTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR', 'XYZ'])
                ->fxColumn('currency')
                ->fallbackBehavior(FxFallbackBehavior::KeepNative),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }
}

final class FxHttpFailFallbackTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->selectionSummaries(['amount_cents' => [Sum::make()->label('Selected Total')]])
            ->fx(
                FxConfig::make()
                    ->allowedCurrencies(['USD', 'EUR', 'XYZ'])
                    ->fxColumn('currency')
                    ->fallbackBehavior(FxFallbackBehavior::Fail),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }
}

final class FxHttpCachedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        if (app()->bound('fx.flaky_state')) {
            app('fx.flaky_state')->executions++;
        }
    }

    public function configure(TableConfig $config): void
    {
        $config->cache(ttlSeconds: 300, varyByUser: false)
            ->fx(
                FxConfig::make()
                    ->allowedCurrencies(['USD', 'EUR'])
                    ->fxColumn('currency')
                    ->provider('flaky_fx')
                    ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }
}

final class FxHttpUnauthorizedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->fx(
            FxConfig::make()
                ->allowedCurrencies(['USD', 'EUR'])
                ->fxColumn('currency')
                ->authorize(false),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class FxHttpLockedToggleTable extends AbstractTable
{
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
                ->allowUserToggle(false)
                ->fxColumn('currency'),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class FxHttpEmbedDeniedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true)
            ->fx(
                FxConfig::make()
                    ->reportingCurrency('USD')
                    ->allowedCurrencies(['USD', 'EUR'])
                    ->fxColumn('currency'),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }
}

final class FxHttpEmbedAllowedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true)
            ->fx(
                FxConfig::make()
                    ->reportingCurrency('USD')
                    ->allowedCurrencies(['USD', 'EUR'])
                    ->fxColumn('currency')
                    ->allowInEmbeds(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total')]),
        ];
    }
}

final class FxHttpEmbedSensitiveFxColTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true)
            ->fx(
                FxConfig::make()
                    ->reportingCurrency('USD')
                    ->allowedCurrencies(['USD', 'EUR'])
                    ->fxColumn('internal_secret')
                    ->allowInEmbeds(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('internal_secret')->sensitive(),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('internal_secret'),
        ];
    }
}
