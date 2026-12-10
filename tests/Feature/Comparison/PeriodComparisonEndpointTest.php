<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Comparison;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Comparison\PeriodComparisonConfig;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Summaries\Average;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\SavedViewData;

final class PeriodComparisonEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Cache::flush();
        config()->set('tabula.routing.export_throttle', null);
    }

    public function test_unconfigured_and_off_and_unauthorized_tables_emit_zero_comparison_overhead(): void
    {
        Order::create([
            'order_number' => 'ORD-1',
            'status' => 'completed',
            'amount_cents' => 10000,
            'ordered_at' => '2026-03-10 12:00:00',
        ]);

        Route::table('/cmp-disabled', DisabledComparisonOrdersTable::class)->name('cmp.disabled');
        Route::table('/cmp-off-default', DefaultOffComparisonOrdersTable::class)->name('cmp.off');
        Route::table('/cmp-unauth', UnauthorizedComparisonOrdersTable::class)->name('cmp.unauth');

        // 1. Unconfigured table: query count & payload identical whether ?compare=mom is sent or omitted.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $baselineRes = $this->getJson('/cmp-disabled');
        $baselineQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        $ignoredRes = $this->getJson('/cmp-disabled?compare=mom');
        $ignoredQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $baselineRes->assertOk()
            ->assertJsonPath('schema.capabilities.period_comparison', false)
            ->assertJsonPath('schema.period_comparison', null);
        $this->assertArrayNotHasKey('comparison', $baselineRes->json('meta'));
        $this->assertArrayNotHasKey('comparison', $baselineRes->json('summaries.amount_cents.0'));
        $this->assertArrayNotHasKey('comparison', $baselineRes->json('schema.columns.1'));

        $ignoredRes->assertOk()
            ->assertJsonPath('schema.capabilities.period_comparison', false)
            ->assertJsonPath('schema.period_comparison', null);
        $this->assertArrayNotHasKey('comparison', $ignoredRes->json('meta'));
        $this->assertSame($baselineQueries, $ignoredQueries);

        // 2. Enabled with defaultMode=Off: 0 comparison queries until explicitly toggled.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $offRes = $this->getJson('/cmp-off-default?filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31');
        $offQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $offRes->assertOk()
            ->assertJsonPath('schema.capabilities.period_comparison', true)
            ->assertJsonPath('schema.period_comparison.default_mode', 'off');
        $this->assertArrayNotHasKey('comparison', $offRes->json('meta'));
        $this->assertCount(3, $offQueries); // rows count, rows fetch, current summary batch

        // 3. Unauthorized actor: capabilities=false, schema=null, column comparison stripped, ?compare=yoy ignored.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $unauthRes = $this->getJson('/cmp-unauth?filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=yoy');
        $unauthQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $unauthRes->assertOk()
            ->assertJsonPath('schema.capabilities.period_comparison', false)
            ->assertJsonPath('schema.period_comparison', null);
        $this->assertArrayNotHasKey('comparison', $unauthRes->json('meta'));
        $this->assertArrayNotHasKey('comparison', $unauthRes->json('schema.columns.1'));
        $this->assertCount(3, $unauthQueries);
    }

    public function test_validation_default_mode_default_window_url_prefix_and_inactive_states(): void
    {
        CarbonImmutable::setTestNow('2026-03-20 12:00:00');

        try {
            Order::create([
                'order_number' => 'ORD-MAR',
                'status' => 'completed',
                'amount_cents' => 25000,
                'ordered_at' => '2026-03-10 12:00:00',
            ]);
            Order::create([
                'order_number' => 'ORD-FEB',
                'status' => 'completed',
                'amount_cents' => 20000,
                'ordered_at' => '2026-02-10 12:00:00',
            ]);

            Route::table('/cmp-default-win', DefaultWindowComparisonOrdersTable::class)->name('cmp.defwin');
            Route::table('/cmp-prefixed', PrefixedComparisonOrdersTable::class)->name('cmp.prefixed');

            // Invalid mode returns 422 on strict API JSON.
            $this->getJson('/cmp-default-win?compare=invalid_mode')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['compare']);

            // Custom range exceeding maxWindowDays (30) returns 422 on compare_end.
            $this->getJson('/cmp-default-win?compare=custom&compare_start=2025-01-01&compare_end=2025-06-01')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['compare_end']);

            // compare_end < compare_start returns 422.
            $this->getJson('/cmp-default-win?compare=custom&compare_start=2026-02-20&compare_end=2026-02-01')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['compare_end']);

            // defaultMode=MoM + defaultWindow=ThisMonth auto-applies matching this_month filter & computes MoM.
            $defaultActive = $this->getJson('/cmp-default-win');
            $defaultActive->assertOk()
                ->assertJsonPath('state.compare', 'mom')
                ->assertJsonPath('state.filters.ordered_at.preset', 'this_month')
                ->assertJsonPath('meta.comparison.active', true)
                ->assertJsonPath('meta.comparison.mode', 'mom')
                ->assertJsonPath('meta.comparison.current_start', '2026-03-01')
                ->assertJsonPath('meta.comparison.compare_start', '2026-02-01')
                ->assertJsonPath('summaries.amount_cents.0.value', 25000)
                ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 20000)
                ->assertJsonPath('summaries.amount_cents.0.comparison.delta', 5000)
                ->assertJsonPath('summaries.amount_cents.0.comparison.delta_percent', 25);

            // Explicit compare=off overrides non-off defaultMode cleanly with zero comparison payload.
            $explicitOff = $this->getJson('/cmp-default-win?compare=off');
            $explicitOff->assertOk()
                ->assertJsonPath('state.compare', 'off');
            $this->assertArrayNotHasKey('comparison', $explicitOff->json('meta'));

            // Prefixed multi-table params + no_active_date_range / open_ended_date_range / unsupported_datasource.
            $prefixed = $this->getJson('/cmp-prefixed?pref[compare]=mom&pref[filters][ordered_at][from]=2026-03-01&pref[filters][ordered_at][to]=2026-03-31');
            $prefixed->assertOk()
                ->assertJsonPath('state.compare', 'mom')
                ->assertJsonPath('meta.comparison.active', true)
                ->assertJsonPath('meta.comparison.current_label', 'March 2026')
                ->assertJsonPath('meta.comparison.compare_label', 'February 2026');

            // No active date range -> active=false, inactive_reason=no_active_date_range
            $noRange = $this->getJson('/cmp-prefixed?pref[compare]=mom');
            $noRange->assertOk()
                ->assertJsonPath('meta.comparison.active', false)
                ->assertJsonPath('meta.comparison.mode', 'mom')
                ->assertJsonPath('meta.comparison.inactive_reason', 'no_active_date_range')
                ->assertJsonPath('meta.comparison.source', null);

            // Open-ended range ({from only}) -> active=false, inactive_reason=open_ended_date_range
            $openEnded = $this->getJson('/cmp-prefixed?pref[compare]=mom&pref[filters][ordered_at][from]=2026-03-01');
            $openEnded->assertOk()
                ->assertJsonPath('meta.comparison.active', false)
                ->assertJsonPath('meta.comparison.inactive_reason', 'open_ended_date_range');

            // Web fallback mode strips failed compare key cleanly instead of failing.
            $request = Request::create('/cmp-default-win?compare=invalid_mode', 'GET');
            $table = new DefaultWindowComparisonOrdersTable;
            $config = $table->resolveConfig($request);
            $webState = (new TableRequestValidator)->validate($table, $config, $request, isWebPageVisit: true);
            $this->assertSame('mom', $webState->compare);

            // Unknown custom DataSource returns unsupported_datasource cleanly without crashing.
            Route::table('/cmp-unknown-ds', UnknownCustomDsOrdersTable::class)->name('cmp.unknownds');
            $this->getJson('/cmp-unknown-ds?compare=mom&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31')
                ->assertOk()
                ->assertJsonPath('meta.comparison.active', false)
                ->assertJsonPath('meta.comparison.inactive_reason', 'unsupported_datasource');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_date_paginated_calendar_mode_works_without_date_range_filter(): void
    {
        Order::create([
            'order_number' => 'ORD-CAL-MAR',
            'status' => 'completed',
            'amount_cents' => 30000,
            'ordered_at' => '2026-03-15 10:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-CAL-FEB',
            'status' => 'completed',
            'amount_cents' => 20000,
            'ordered_at' => '2026-02-15 10:00:00',
        ]);

        Route::table('/cmp-calendar', CalendarComparisonOrdersTable::class)->name('cmp.calendar');

        $res = $this->getJson('/cmp-calendar?mode=calendar&date_start=2026-03-01&date_period=month&compare=mom');
        $res->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('meta.comparison.source', 'date_window')
            ->assertJsonPath('meta.comparison.current_start', '2026-03-01')
            ->assertJsonPath('meta.comparison.compare_start', '2026-02-01')
            ->assertJsonPath('summaries.amount_cents.0.value', 30000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 20000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.delta_percent', 50);
    }

    public function test_tenant_scope_tab_search_non_date_filters_multi_currency_and_page_scope_isolation(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        // Team A (tenant under test)
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-USD-MAR', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 18000, 'ordered_at' => '2026-03-10 12:00:00', 'internal_secret' => 'SEC-A']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-EUR-MAR', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 6000, 'ordered_at' => '2026-03-12 12:00:00', 'internal_secret' => 'SEC-B']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-GBP-MAR', 'status' => 'completed', 'currency' => 'GBP', 'amount_cents' => 2500, 'ordered_at' => '2026-03-15 12:00:00', 'internal_secret' => 'SEC-C']);
        // Excluded by non-date filter status=completed
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-PEND-FEB', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 99999, 'ordered_at' => '2026-02-10 12:00:00']);
        // Prior period matching Team A + status=completed
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-USD-FEB', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 15000, 'ordered_at' => '2026-02-11 12:00:00']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ALPHA-CAD-FEB', 'status' => 'completed', 'currency' => 'CAD', 'amount_cents' => 5000, 'ordered_at' => '2026-02-14 12:00:00']);
        // Team B (different tenant — MUST NEVER leak into current or prior comparisons!)
        Order::create(['team_id' => $teamB->id, 'order_number' => 'BETA-USD-FEB', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 500000, 'ordered_at' => '2026-02-12 12:00:00']);

        Route::table('/cmp-multicurr', MultiCurrencyTenantOrdersTable::class)->name('cmp.multicurr');

        $res = $this->getJson('/cmp-multicurr?tenant_id='.$teamA->id.'&tab=completed_tab&filters[status]=completed&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom');
        $res->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.scope', 'filtered')
            ->assertJsonPath('summaries.amount_cents.0.comparison.sparkline_omitted_reason', 'multi_currency')
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.current', 18000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.prior', 15000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.delta', 3000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.delta_percent', 20)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.GBP.current', 2500)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.GBP.prior', 0)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.GBP.status', 'new')
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.CAD.current', 0)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.CAD.prior', 5000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.CAD.delta', -5000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.CAD.delta_percent', -100);

        // SummaryScope::Page entry MUST NOT receive .comparison.
        $this->assertSame('page', $res->json('summaries.amount_cents.1.scope'));
        $this->assertArrayNotHasKey('comparison', $res->json('summaries.amount_cents.1'));

        // Sensitive column is omitted from comparison summaries.
        $this->assertArrayNotHasKey('comparison', $res->json('summaries.internal_secret.0') ?? []);
    }

    public function test_grouped_subtotals_date_bucket_skip_entity_row_matcher_and_sparklines_run_in_bounded_queries(): void
    {
        // March 2026 orders (6 spread buckets) + Feb 2026 orders
        Order::create(['order_number' => 'SKU-A', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 1000, 'is_priority' => 10, 'ordered_at' => '2026-03-02 10:00:00']);
        Order::create(['order_number' => 'SKU-A', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 2000, 'is_priority' => 20, 'ordered_at' => '2026-03-25 10:00:00']);
        Order::create(['order_number' => 'SKU-B', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 5000, 'is_priority' => 5, 'ordered_at' => '2026-03-18 10:00:00']);
        // Prior period (February 2026) — SKU-B has EUR (currency_mismatch test!), SKU-A has USD 1500
        Order::create(['order_number' => 'SKU-A', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 1500, 'is_priority' => 12, 'ordered_at' => '2026-02-05 10:00:00']);
        Order::create(['order_number' => 'SKU-B', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 4000, 'is_priority' => 4, 'ordered_at' => '2026-02-10 10:00:00']);

        Route::table('/cmp-entity-spark', EntitySparklineOrdersTable::class)->name('cmp.entityspark');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $res = $this->getJson('/cmp-entity-spark?group_by=status&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom');
        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk()
            ->assertJsonPath('meta.comparison.active', true);

        // Verify strict O(1) bounded queries independent of dataset row count
        $initialQueryCount = count($queryLog);
        $this->assertLessThanOrEqual(14, $initialQueryCount);

        // Multi-currency prior (USD + EUR) cleanly triggers multi_currency sparkline omission on amount_cents
        $this->assertSame('multi_currency', $res->json('summaries.amount_cents.0.comparison.sparkline_omitted_reason'));

        // Verify 6-bucket sparklines on single-currency numeric column use canonical "values" key (never "points")
        $sparkline = $res->json('summaries.units.0.comparison.sparkline');
        $this->assertIsArray($sparkline);
        $this->assertSame(6, $sparkline['buckets']);
        $this->assertCount(6, $sparkline['values']);
        $this->assertArrayNotHasKey('points', $sparkline);
        $this->assertSame(0, $sparkline['values'][1]); // empty SUM bucket zero-filled

        // Verify AVG sparkline preserves null gaps instead of false 0 drops
        $avgSpark = $res->json('summaries.units.1.comparison.sparkline');
        $this->assertSame(6, $avgSpark['buckets']);
        $this->assertNull($avgSpark['values'][1]);

        // Verify grouped subtotals comparison
        $groups = collect($res->json('groups'))->keyBy('key');
        $this->assertSame(2, $groups['completed']['comparison']['count']['current']);
        $this->assertSame(1, $groups['completed']['comparison']['count']['prior']);
        $this->assertSame(100, $groups['completed']['comparison']['count']['delta_percent']);

        // Verify DateBucket on the same date column (`ordered_at`) safely skips group comparison
        $bucketRes = $this->getJson('/cmp-entity-spark?group_by=ordered_day&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom');
        $bucketRes->assertOk();
        $this->assertArrayNotHasKey('comparison', $bucketRes->json('groups.0'));

        // Verify entity row comparison (`rowKeyMatcher`) + currency_mismatch on SKU-B + entity sparkline on units
        $rows = collect($res->json('data'));
        $skuARows = $rows->filter(fn (array $r): bool => $r['cells']['order_number'] === 'SKU-A')->values();
        $skuBRow = $rows->first(fn (array $r): bool => $r['cells']['order_number'] === 'SKU-B');
        $this->assertCount(2, $skuARows);
        $this->assertSame(1500, $skuARows[0]['_cell_meta']['amount_cents']['comparison']['prior']);
        $this->assertSame(-500, $skuARows[0]['_cell_meta']['amount_cents']['comparison']['delta']); // first Mar row (1000) vs prior 1500
        $this->assertSame(500, $skuARows[1]['_cell_meta']['amount_cents']['comparison']['delta']); // second Mar row (2000) vs prior 1500
        $this->assertSame('currency_mismatch', $skuBRow['_cell_meta']['amount_cents']['comparison']['status']);
        $this->assertSame(12, $skuARows[0]['_cell_meta']['units']['comparison']['prior']);
        $this->assertCount(6, $skuARows[0]['_cell_meta']['units']['comparison']['sparkline']['values']);

        // Add 20 more rows across March & February and verify query count remains strictly constant O(1)
        for ($i = 1; $i <= 10; $i++) {
            Order::create(['order_number' => "SKU-EXTRA-{$i}", 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 100 * $i, 'is_priority' => $i, 'ordered_at' => '2026-03-14 10:00:00']);
            Order::create(['order_number' => "SKU-EXTRA-{$i}", 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 80 * $i, 'is_priority' => $i, 'ordered_at' => '2026-02-14 10:00:00']);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/cmp-entity-spark?group_by=status&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom')->assertOk();
        $scaledQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($initialQueryCount, $scaledQueryCount);

        // Verify DateRangeFilter::whereDate() & HTTP /export comparison integration (includes extra rows seeded above: +5500 Mar, +4400 Feb)
        Route::table('/cmp-wheredate', WhereDateComparisonOrdersTable::class)->name('cmp.wheredate');
        $this->getJson('/cmp-wheredate?filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom')
            ->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 13500)
            ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 9900);

        // Verify HTTP /export endpoint passes query[compare] and streams CSV with Prior / Δ / Δ% columns
        Route::table('/cmp-export-http', ExportComparisonOrdersTable::class)->name('cmp.exporthttp');
        $expRes = $this->post('/cmp-export-http/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [
                'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
                'compare' => 'mom',
            ],
        ]);
        $expRes->assertOk();
        $csvText = $expRes->streamedContent();
        $this->assertStringContainsString('Comparison Period', $csvText);
        $this->assertStringContainsString('Amount (Prior)', $csvText);
        $this->assertStringContainsString('1500', $csvText);
    }

    public function test_masked_cell_guards_embed_stripping_saved_views_cache_and_datasources(): void
    {
        // 1. MaskedTextCell rejection guards
        $this->expectException(InvalidArgumentException::class);
        Column::make('ssn')->component(MaskedTextCell::make())->comparable();
    }

    public function test_masked_cell_component_assignment_after_comparable_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Column::make('ssn')->comparable()->component(MaskedTextCell::make());
    }

    public function test_embed_stripping_saved_views_response_cache_and_non_eloquent_datasources(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'completed', 'amount_cents' => 4000, 'ordered_at' => '2026-03-10 12:00:00', 'internal_secret' => 'SECRET']);
        Order::create(['order_number' => 'ORD-1', 'status' => 'completed', 'amount_cents' => 2000, 'ordered_at' => '2026-02-10 12:00:00', 'internal_secret' => 'SECRET']);

        $table = new DefaultOffComparisonOrdersTable;
        $request = Request::create('/cmp-off-default?filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom', 'GET');
        $config = $table->resolveConfig($request);
        $state = (new TableRequestValidator)->validate($table, $config, $request);
        $execution = (new TableQueryEngine)->execute($table, $config, $state, $request);
        $serializer = app(TablePayloadSerializer::class);
        $payload = $serializer->serialize($table, $config, $state, $execution, $request);

        $this->assertTrue($payload['meta']['comparison']['active']);
        $stripped = $serializer->stripPayloadForEmbed($payload, $table, $config, $request);
        $this->assertFalse($stripped['schema']['capabilities']['period_comparison']);
        $this->assertNull($stripped['schema']['period_comparison']);
        $this->assertArrayNotHasKey('comparison', $stripped['meta']);
        $this->assertArrayNotHasKey('comparison', $stripped['summaries']['amount_cents'][0]);

        // allowInEmbeds(true) retains comparison for non-sensitive columns while stripping sensitive columns
        $embedAllowedConfig = (clone $config)->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->allowInEmbeds(true),
        );
        $allowedStripped = $serializer->stripPayloadForEmbed($payload, $table, $embedAllowedConfig, $request);
        $this->assertTrue($allowedStripped['schema']['capabilities']['period_comparison']);
        $this->assertTrue($allowedStripped['meta']['comparison']['active']);

        // SavedViewData::sanitizeState retains allowed modes & prunes disallowed/invalid ones
        $builder = TableBuilder::resolve($table, $config, $request);
        $visCols = array_values(array_filter($builder->columns(), static fn (Column $c): bool => $c->isVisible($request)));
        $visFilters = array_values(array_filter($builder->filters(), static fn ($f): bool => $f->isVisible($request)));

        $savedValid = SavedViewData::sanitizeState([
            'compare' => 'custom',
            'compare_start' => '2026-01-01',
            'compare_end' => '2026-01-31',
        ], $config, $visCols, $visFilters, $table, $request, $builder);
        $this->assertSame('custom', $savedValid['compare']);
        $this->assertSame('2026-01-01', $savedValid['compare_start']);

        $savedBad = SavedViewData::sanitizeState([
            'compare' => 'custom',
            'compare_start' => '2024-01-01',
            'compare_end' => '2026-06-01', // > 366 days
        ], $config, $visCols, $visFilters, $table, $request, $builder);
        $this->assertArrayNotHasKey('compare_start', $savedBad);

        // TableResponseCache isolates keys by compare mode
        Route::table('/cmp-cached', CachedComparisonOrdersTable::class)->name('cmp.cached');
        $cachedOff = $this->getJson('/cmp-cached?filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31');
        $cachedMom = $this->getJson('/cmp-cached?filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom');
        $this->assertArrayNotHasKey('comparison', $cachedOff->json('meta'));
        $this->assertTrue($cachedMom->json('meta.comparison.active'));

        // QueryBuilderDataSource & CollectionDataSource parity
        Route::table('/cmp-qb', QueryBuilderComparisonOrdersTable::class)->name('cmp.qb');
        $this->getJson('/cmp-qb?group_by=status&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom')
            ->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 4000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 2000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.delta_percent', 100)
            ->assertJsonPath('groups.0.comparison.count.prior', 1);

        Route::table('/cmp-coll', CollectionComparisonOrdersTable::class)->name('cmp.coll');
        $this->getJson('/cmp-coll?group_by=status&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom')
            ->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.value', 4000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 2000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.delta', 2000)
            ->assertJsonPath('groups.0.comparison.count.prior', 1)
            ->assertJsonPath('data.0._cell_meta.amount_cents.comparison.prior', 2000);
    }

    public function test_export_runner_appends_prior_delta_delta_percent_and_metadata_with_dlp_and_formula_safety(): void
    {
        Order::create(['order_number' => 'SKU-EXP-1', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 3000, 'ordered_at' => '2026-03-10 12:00:00', 'internal_secret' => 'TOP-SECRET']);
        Order::create(['order_number' => 'SKU-EXP-1', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 2000, 'ordered_at' => '2026-02-10 12:00:00', 'internal_secret' => 'TOP-SECRET']);

        $table = new ExportComparisonOrdersTable;
        $request = Request::create('/cmp-export', 'POST');
        $config = $table->resolveConfig($request);
        $exportConfig = $table->export();
        $builder = TableBuilder::resolve($table, $config, $request);
        $state = (new TableRequestValidator)->validateQueryStateArray($table, $config, [
            'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
            'compare' => 'mom',
        ], $request);

        $visibleCols = array_values(array_filter($builder->columns(), static fn (Column $c): bool => $c->isVisible($request)));
        $visibleFilters = array_values(array_filter($builder->filters(), static fn ($f): bool => $f->isVisible($request)));
        $queryContext = new TableQueryContext($table, $config, $state, $request, $visibleCols, $visibleFilters, endpoint: 'export');
        $engine = new TableQueryEngine;
        $query = ExportRunner::buildEloquentExportQuery($table, $config, $queryContext, $engine, $visibleCols, 'filtered');

        // Mark discount_pct column as masked under DLP redaction so its comparison columns are suppressed!
        $redactionPlan = new ExportRedactionPlan(
            profileName: 'restricted',
            profileLabel: 'Restricted',
            columnStrategies: [
                'order_number' => RedactionStrategy::Allow->value,
                'amount_cents' => RedactionStrategy::Allow->value,
                'discount_pct' => RedactionStrategy::Mask->value,
            ],
            resolvedRuleKeys: [],
        );

        $prepared = ExportRunner::prepareWorkbookExport(
            table: $table,
            config: $config,
            exportConfig: $exportConfig,
            queryContext: $queryContext,
            exportColumns: $visibleCols,
            request: $request,
            format: 'csv',
            scope: 'filtered',
            rawIds: [],
            excludedIds: [],
            query: $query,
            preloadedPageModels: null,
            chunkSize: 100,
            metadataHeader: [['Report', 'Export Comparison']],
            sanitizeFormulas: true,
            redactionPlan: $redactionPlan,
            builder: $builder,
        );

        $this->assertContains('Amount (Prior)', $prepared['headers']);
        $this->assertContains("Amount (\u{0394})", $prepared['headers']);
        $this->assertContains("Amount (\u{0394}%)", $prepared['headers']);
        $this->assertNotContains('Discount Pct (Prior)', $prepared['headers']);

        $this->assertSame(['Comparison Period', 'February 2026 (Previous month (MoM))'], $prepared['driver_options']['metadata_header'][1]);

        $driver = app(ExportManager::class)->driver('csv', $prepared['driver_options']);
        $tmpCsv = tempnam(sys_get_temp_dir(), 'tabula_cmp_').'.csv';

        try {
            $driver->writeToFile($tmpCsv, $prepared['headers'], $prepared['rows']);
            $contents = (string) file_get_contents($tmpCsv);
            $this->assertStringContainsString('Comparison Period', $contents);
            $this->assertStringContainsString('February 2026 (Previous month (MoM))', $contents);
            $this->assertStringContainsString('2000', $contents);
            $this->assertStringContainsString('1000', $contents);
            // Leading '+' on '+50.0%' MUST be formula-sanitized with leading quote in CSV
            $this->assertStringContainsString("'+50.0%", $contents);
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function test_http_save_view_round_trip_and_signed_public_embed_stripping(): void
    {
        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Order::create(['order_number' => 'ORD-V1', 'status' => 'completed', 'amount_cents' => 3000, 'ordered_at' => '2026-03-10 12:00:00']);
        Order::create(['order_number' => 'ORD-V1', 'status' => 'completed', 'amount_cents' => 1500, 'ordered_at' => '2026-02-10 12:00:00']);

        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        $user = new class extends User {};
        $user->id = 42;
        $user->exists = true;

        Route::table('/cmp-saved', SavedEmbedComparisonOrdersTable::class)->name('cmp.saved');

        $saveRes = $this->actingAs($user)->postJson('/cmp-saved/set', [
            'operation' => 'save_view',
            'name' => 'MoM March View',
            'state' => [
                'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
                'compare' => 'mom',
            ],
        ], ['Idempotency-Key' => 'cmp-save-view-1']);

        $saveRes->assertCreated();
        $viewId = (string) $saveRes->json('view.id');
        $this->assertNotSame('', $viewId);

        $this->actingAs($user)->getJson('/cmp-saved?view='.$viewId)
            ->assertOk()
            ->assertJsonPath('state.compare', 'mom')
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.comparison.prior', 1500);

        // Signed public embed route strips period comparison payload by default (allowInEmbeds = false)
        $signedUrl = SavedEmbedComparisonOrdersTable::signedEmbedUrl(ttlMinutes: 10);
        $embedRes = $this->getJson($signedUrl)->assertOk();
        $embedRes->assertJsonPath('schema.capabilities.period_comparison', false)
            ->assertJsonPath('schema.period_comparison', null);
        $this->assertArrayNotHasKey('comparison', $embedRes->json('meta'));
        $this->assertArrayNotHasKey('comparison', $embedRes->json('summaries.amount_cents.0'));
    }

    public function test_default_window_without_linked_visible_date_filter_returns_inactive_instead_of_mismatched_totals(): void
    {
        CarbonImmutable::setTestNow('2026-03-20 12:00:00');

        try {
            Order::create(['order_number' => 'ORD-MAR', 'status' => 'completed', 'amount_cents' => 25000, 'ordered_at' => '2026-03-10 12:00:00']);
            Order::create(['order_number' => 'ORD-FEB', 'status' => 'completed', 'amount_cents' => 20000, 'ordered_at' => '2026-02-10 12:00:00']);
            Order::create(['order_number' => 'ORD-JAN', 'status' => 'completed', 'amount_cents' => 10000, 'ordered_at' => '2026-01-10 12:00:00']);

            Route::table('/cmp-defwin-nofilter', DefaultWindowNoFilterComparisonOrdersTable::class)->name('cmp.defwin.nofilter');
            Route::table('/cmp-defwin-ambiguous', DefaultWindowAmbiguousFiltersComparisonOrdersTable::class)->name('cmp.defwin.ambiguous');
            Route::table('/cmp-defwin-hidden', DefaultWindowHiddenFilterComparisonOrdersTable::class)->name('cmp.defwin.hidden');

            foreach (['/cmp-defwin-nofilter?group_by=status', '/cmp-defwin-ambiguous?group_by=status', '/cmp-defwin-hidden?group_by=status'] as $uri) {
                $res = $this->getJson($uri);
                $res->assertOk()
                    ->assertJsonPath('state.compare', 'mom')
                    ->assertJsonPath('meta.comparison.active', false)
                    ->assertJsonPath('meta.comparison.mode', 'mom')
                    ->assertJsonPath('meta.comparison.inactive_reason', 'no_active_date_range')
                    ->assertJsonPath('meta.comparison.source', null)
                    ->assertJsonPath('summaries.amount_cents.0.value', 55000);

                $this->assertArrayNotHasKey('comparison', $res->json('summaries.amount_cents.0'));
                $this->assertArrayNotHasKey('comparison', $res->json('groups.0'));
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_collection_datasource_multi_currency_column_without_group_by_currency_segregates_summaries_and_suppresses_cross_currency_sparklines(): void
    {
        Order::create(['order_number' => 'COL-USD-MAR', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 18000, 'ordered_at' => '2026-03-10 12:00:00']);
        Order::create(['order_number' => 'COL-EUR-MAR', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 6000, 'ordered_at' => '2026-03-15 12:00:00']);
        Order::create(['order_number' => 'COL-USD-FEB', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 15000, 'ordered_at' => '2026-02-10 12:00:00']);
        Order::create(['order_number' => 'COL-CAD-FEB', 'status' => 'completed', 'currency' => 'CAD', 'amount_cents' => 5000, 'ordered_at' => '2026-02-14 12:00:00']);

        Order::create(['order_number' => 'COL-USD-P-MAR', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 7000, 'ordered_at' => '2026-03-12 12:00:00']);
        Order::create(['order_number' => 'COL-USD-P-FEB', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 3500, 'ordered_at' => '2026-02-12 12:00:00']);

        Route::table('/cmp-coll-multicurr', CollectionMultiCurrencyWithoutGroupByCurrencyTable::class)->name('cmp.coll.multicurr');

        // 1. Mixed currencies without ->groupByCurrency() must segregate footer & group comparisons and omit cross-currency sparklines.
        $res = $this->getJson('/cmp-coll-multicurr?group_by=status&filters[status]=completed&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom');
        $res->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('summaries.amount_cents.0.comparison.sparkline_omitted_reason', 'multi_currency')
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.current', 18000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.prior', 15000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.delta', 3000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.delta_percent', 20)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.EUR.current', 6000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.EUR.prior', 0)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.CAD.current', 0)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.CAD.prior', 5000)
            ->assertJsonPath('groups.0.summaries.amount_cents.0.comparison.by_currency.USD.current', 18000)
            ->assertJsonPath('groups.0.summaries.amount_cents.0.comparison.by_currency.USD.prior', 15000)
            ->assertJsonPath('groups.0.summaries.amount_cents.0.comparison.by_currency.EUR.current', 6000)
            ->assertJsonPath('groups.0.summaries.amount_cents.0.comparison.by_currency.CAD.prior', 5000);

        $this->assertArrayNotHasKey('sparkline', $res->json('summaries.amount_cents.0.comparison'));

        // 2. Single-currency slice with currencyColumn() attaches single-currency sparkline cleanly.
        $singleRes = $this->getJson('/cmp-coll-multicurr?filters[status]=pending&filters[ordered_at][from]=2026-03-01&filters[ordered_at][to]=2026-03-31&compare=mom');
        $singleRes->assertOk()
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.current', 7000)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.prior', 3500)
            ->assertJsonPath('summaries.amount_cents.0.comparison.by_currency.USD.delta_percent', 100);
        $this->assertCount(6, $singleRes->json('summaries.amount_cents.0.comparison.by_currency.USD.sparkline.values'));
    }

    public function test_execution_context_serialization_and_queued_exports_preserve_period_comparison(): void
    {
        Order::create([
            'order_number' => 'SKU-Q-1',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 3000,
            'ordered_at' => '2026-03-10 12:00:00',
        ]);
        Order::create([
            'order_number' => 'SKU-Q-1',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 2000,
            'ordered_at' => '2026-02-10 12:00:00',
        ]);
        Order::create([
            'order_number' => 'SKU-Q-1',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 1500,
            'ordered_at' => '2026-01-10 12:00:00',
        ]);

        $actor = new GenericUser(['id' => 1]);
        $table = new ExportComparisonOrdersTable;
        $request = Request::create('/cmp-export-queued', 'POST');
        $request->setUserResolver(static fn (): GenericUser => $actor);
        $config = $table->resolveConfig($request);
        $validator = new TableRequestValidator;

        // 1. TableExecutionContext::capture() -> serialize()/unserialize() -> rehydrate() preserves mom, off, and custom.
        $momState = $validator->validateQueryStateArray($table, $config, [
            'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
            'compare' => ' MOM ',
        ], $request);
        $momContext = unserialize(serialize(TableExecutionContext::capture($table, $config, $momState, $request, 'user:1')));
        $this->assertInstanceOf(TableExecutionContext::class, $momContext);
        $momRehydrated = $momContext->rehydrate();
        $this->assertSame('mom', $momRehydrated['state']->compare);
        $this->assertNull($momRehydrated['state']->compareStart);
        $this->assertNull($momRehydrated['state']->compareEnd);

        $defaultMomTable = new DefaultWindowComparisonOrdersTable;
        $defaultMomConfig = $defaultMomTable->resolveConfig($request);
        $offState = $validator->validateQueryStateArray($defaultMomTable, $defaultMomConfig, [
            'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
            'compare' => 'off',
        ], $request);
        $offContext = unserialize(serialize(TableExecutionContext::capture($defaultMomTable, $defaultMomConfig, $offState, $request, 'user:1')));
        $this->assertInstanceOf(TableExecutionContext::class, $offContext);
        $offRehydrated = $offContext->rehydrate();
        $this->assertSame('off', $offRehydrated['state']->compare);
        $this->assertNull($offRehydrated['state']->compareStart);
        $this->assertNull($offRehydrated['state']->compareEnd);

        $customState = $validator->validateQueryStateArray($table, $config, [
            'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
            'compare' => 'custom',
            'compare_start' => '2026-01-01',
            'compare_end' => '2026-01-31',
        ], $request);
        $customCaptured = TableExecutionContext::capture($table, $config, $customState, $request, 'user:1');
        $customContext = unserialize(serialize($customCaptured));
        $this->assertInstanceOf(TableExecutionContext::class, $customContext);
        $customRehydrated = $customContext->rehydrate();
        $this->assertSame('custom', $customRehydrated['state']->compare);
        $this->assertSame('2026-01-01', $customRehydrated['state']->compareStart);
        $this->assertSame('2026-01-31', $customRehydrated['state']->compareEnd);

        // 2. End-to-end queued HTTP export (MoM) preserves comparison metadata & columns.
        Storage::fake('local');
        Route::table('/cmp-export-queued', ExportComparisonOrdersTable::class)->name('cmp.exportqueued');

        $previousExportMode = config('tabula.exports.mode');
        config()->set('tabula.exports.mode', 'queued');

        try {
            $queuedInit = $this->actingAs($actor)->postJson('/cmp-export-queued/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'amount_cents'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [
                    'filters' => ['ordered_at' => ['from' => '2026-03-01', 'to' => '2026-03-31']],
                    'compare' => 'mom',
                ],
            ])->assertStatus(202)
                ->assertJsonPath('mode', 'queued');

            $statusRes = $this->actingAs($actor)->getJson((string) $queuedInit->json('status_url'))
                ->assertOk()
                ->assertJsonPath('status', 'completed');

            $csv = $this->actingAs($actor)->get((string) $statusRes->json('download_url'))
                ->assertOk()
                ->streamedContent();

            $this->assertStringContainsString('Comparison Period', $csv);
            $this->assertStringContainsString('February 2026 (Previous month (MoM))', $csv);
            $this->assertStringContainsString('Amount (Prior)', $csv);
            $this->assertStringContainsString("Amount (\u{0394})", $csv);
            $this->assertStringContainsString("Amount (\u{0394}%)", $csv);
            $this->assertStringContainsString('2000', $csv);
            $this->assertStringContainsString('1000', $csv);
            $this->assertStringContainsString("'+50.0%", $csv);

            // 3. Serialized GenerateTableExportJob with custom compare window preserves custom comparison state.
            $customExportId = 'cmp-custom-job-1';
            $job = unserialize(serialize(new GenerateTableExportJob(
                exportId: $customExportId,
                executionContext: $customCaptured,
                format: 'csv',
                scope: 'filtered',
                columnKeys: ['order_number', 'amount_cents'],
                filename: 'custom-comparison-export',
                sanitizeFormulas: true,
            )));
            $this->assertInstanceOf(GenerateTableExportJob::class, $job);

            app()->call([$job, 'handle']);

            $customStatus = app(ExportStatusManager::class)->get($customExportId);
            $this->assertIsArray($customStatus);
            $this->assertSame('completed', $customStatus['status']);

            $customCsv = Storage::disk((string) $customStatus['disk'])->get((string) $customStatus['path']);
            $this->assertIsString($customCsv);
            $this->assertStringContainsString('Comparison Period', $customCsv);
            $this->assertStringContainsString('(Custom range)', $customCsv);
            $this->assertStringContainsString('Amount (Prior)', $customCsv);
            $this->assertStringContainsString("Amount (\u{0394})", $customCsv);
            $this->assertStringContainsString("Amount (\u{0394}%)", $customCsv);
            $this->assertStringContainsString('1500', $customCsv);
            $this->assertStringContainsString("'+100.0%", $customCsv);
        } finally {
            config()->set('tabula.exports.mode', $previousExportMode);
        }
    }
}

final class DisabledComparisonOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }
}

final class DefaultOffComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->defaultMode(ComparisonMode::Off),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->comparable()
                ->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}

final class UnauthorizedComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->authorize(static fn (Request $r): bool => false),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->comparable()->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}

final class DefaultWindowComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->allowedModes([ComparisonMode::MonthOverMonth, ComparisonMode::Custom])
                ->defaultMode(ComparisonMode::MonthOverMonth)
                ->defaultWindow(DatePreset::ThisMonth)
                ->maxWindowDays(30),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}

final class PrefixedComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->urlParamPrefix('pref')
            ->periodComparison(
                PeriodComparisonConfig::make()
                    ->dateColumn('ordered_at')
                    ->dateFilterKey('ordered_at'),
            );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}

final class UnknownCustomDsOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at'),
        );
    }

    public function dataSource(): ?DataSource
    {
        return new class implements DataSource
        {
            public function capabilities(): DataSourceCapabilities
            {
                return new DataSourceCapabilities;
            }

            public function execute(object $context): DataSourceResult
            {
                return new DataSourceResult(new Collection, PaginationMode::Offset);
            }

            public function findRow(string $key, object $context): mixed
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
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [DateRangeFilter::make('ordered_at', 'Order Date')];
    }
}

final class CalendarComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->allowedModes([ComparisonMode::MonthOverMonth, ComparisonMode::PreviousPeriod]),
        );
    }

    public function viewModes(): array
    {
        return [
            TableView::make(),
            CalendarView::make()->dateColumn('ordered_at')->titleColumn('order_number'),
        ];
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }
}

final class MultiCurrencyTenantOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->sparklineBuckets(6),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $tenantId = $context->request->query('tenant_id');

        if ($tenantId !== null) {
            $query->where('team_id', (int) $tenantId);
        }
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([
                    Sum::make('Total Revenue')
                        ->groupByCurrency()
                        ->comparison(polarity: ComparisonPolarity::HigherIsBetter, zeroBaseline: ZeroBaselineBehavior::New, sparkline: true),
                    Sum::make('Page Revenue')->scope(SummaryScope::Page),
                ]),
            TextColumn::make('internal_secret')
                ->sensitive()
                ->summarize([Sum::make('Secret')]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('completed_tab', 'Completed')->matchesValue('status', 'completed'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}

final class EntitySparklineOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->sparklineBuckets(6)
                ->rowKeyMatcher(
                    column: 'order_number',
                    rowKeyResolver: static fn (Order $order): string => (string) $order->order_number,
                ),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->comparable(polarity: ComparisonPolarity::HigherIsBetter, format: ComparisonFormat::DeltaAndPercent, aggregate: 'sum')
                ->summarize([
                    Sum::make('Total')->comparison(sparkline: true),
                    Average::make('Avg')->comparison(polarity: ComparisonPolarity::LowerIsBetter, sparkline: true),
                ]),
            NumberColumn::make('units', 'Units')
                ->attribute('is_priority')
                ->comparable(polarity: ComparisonPolarity::HigherIsBetter, sparkline: true, aggregate: 'sum')
                ->summarize([
                    Sum::make('Total Units')->comparison(sparkline: true),
                    Average::make('Avg Units')->comparison(polarity: ComparisonPolarity::LowerIsBetter, sparkline: true),
                ]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::date('ordered_at', 'Order Day', DateBucket::Day)->key('ordered_day'),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}

final class CachedComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->cache(ttlSeconds: 60)
            ->periodComparison(
                PeriodComparisonConfig::make()
                    ->dateColumn('ordered_at')
                    ->dateFilterKey('ordered_at'),
            );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [DateRangeFilter::make('ordered_at', 'Order Date')];
    }
}

final class QueryBuilderComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at'),
        );
    }

    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(fn () => DB::table('orders'));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }

    public function filters(): array
    {
        return [DateRangeFilter::make('ordered_at', 'Order Date')];
    }
}

final class CollectionComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->rowKeyMatcher(
                    column: 'order_number',
                    rowKeyResolver: static fn (array $row): string => (string) $row['order_number'],
                ),
        );
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(fn (): Collection => Order::query()->get()->map->toArray());
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->comparable(aggregate: 'sum')->summarize([Sum::make('Total')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }

    public function filters(): array
    {
        return [DateRangeFilter::make('ordered_at', 'Order Date')];
    }
}

final class ExportComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->rowKeyMatcher(
                    column: 'order_number',
                    rowKeyResolver: static fn (Order $o): string => (string) $o->order_number,
                ),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->comparable(aggregate: 'sum'),
            NumberColumn::make('discount_pct', 'Discount Pct')->attribute('is_priority')->comparable(aggregate: 'sum'),
        ];
    }

    public function filters(): array
    {
        return [DateRangeFilter::make('ordered_at', 'Order Date')];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->withMetadataHeader(true)
            ->includePeriodComparison(true)
            ->sanitizeFormulas(true)
            ->governance(ExportGovernanceConfig::make());
    }
}

final class WhereDateComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at'),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date')->whereDate(true),
        ];
    }
}

final class SavedEmbedComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true, defaultTtlMinutes: 15, stripSensitiveColumns: true)
            ->periodComparison(
                PeriodComparisonConfig::make()
                    ->dateColumn('ordered_at')
                    ->dateFilterKey('ordered_at')
                    ->allowInEmbeds(false),
            );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function filters(): array
    {
        return [DateRangeFilter::make('ordered_at', 'Order Date')];
    }
}

final class DefaultWindowNoFilterComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->defaultMode(ComparisonMode::MonthOverMonth)
                ->defaultWindow(DatePreset::ThisMonth)
                ->sparklineBuckets(6),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')->comparison(sparkline: true)]),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }
}

final class DefaultWindowAmbiguousFiltersComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->defaultMode(ComparisonMode::MonthOverMonth)
                ->defaultWindow(DatePreset::ThisMonth),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date'),
            DateRangeFilter::make('created_at', 'Created Date'),
        ];
    }
}

final class DefaultWindowHiddenFilterComparisonOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->defaultMode(ComparisonMode::MonthOverMonth)
                ->defaultWindow(DatePreset::ThisMonth),
        );
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('Total')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('ordered_at', 'Order Date')->visible(false),
        ];
    }
}

final class CollectionMultiCurrencyWithoutGroupByCurrencyTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->periodComparison(
            PeriodComparisonConfig::make()
                ->dateColumn('ordered_at')
                ->dateFilterKey('ordered_at')
                ->sparklineBuckets(6),
        );
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(fn (): Collection => Order::query()->get()->map->toArray());
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make('Total')->comparison(sparkline: true)]),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            DateRangeFilter::make('ordered_at', 'Order Date'),
        ];
    }
}
