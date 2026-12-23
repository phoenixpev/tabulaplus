<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ChartCrossFilterFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_default_chart_series_without_opt_in_emits_no_cross_filter_meta(): void
    {
        Order::create(['order_number' => 'CF-1', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 3000]);
        Order::create(['order_number' => 'CF-2', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1500]);

        Route::table('/chart-cf-plain', ChartCfHttpPlainTable::class)->name('chart.cf.plain');

        $res = $this->getJson('/chart-cf-plain?include[]=schema&include[]=charts')->assertOk();
        $res->assertJsonPath('schema.capabilities.chart_cross_filter', false);

        $chart = $res->json('charts.by_status');
        $this->assertArrayNotHasKey('cross_filter', $chart['meta']);
        $this->assertSame('completed', $chart['points'][0]['key']);
        $this->assertSame('pending', $chart['points'][1]['key']);
        $this->assertArrayNotHasKey('filter_value', $chart['points'][0]);
    }

    public function test_opt_in_cross_filterable_and_filter_by_emit_metadata_for_all_allowlisted_filter_types(): void
    {
        Order::create([
            'order_number' => 'CF-A1',
            'status' => 'completed',
            'currency' => 'USD',
            'is_priority' => true,
            'amount_cents' => 5000,
            'ordered_at' => '2026-10-12 09:00:00',
        ]);
        Order::create([
            'order_number' => 'CF-A2',
            'status' => 'pending',
            'currency' => 'EUR',
            'is_priority' => false,
            'amount_cents' => 2000,
            'ordered_at' => '2026-11-05 09:00:00',
        ]);

        Route::table('/chart-cf-optin', ChartCfHttpOptInTable::class)->name('chart.cf.optin');

        $res = $this->getJson('/chart-cf-optin?include[]=schema&include[]=charts')->assertOk();
        $res->assertJsonPath('schema.capabilities.chart_cross_filter', true);

        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status',
            'filter_type' => 'select',
        ], $res->json('charts.by_status.meta.cross_filter'));

        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'currency',
            'filter_type' => 'multi_select',
            'multi' => true,
        ], $res->json('charts.by_currency.meta.cross_filter'));

        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'is_priority',
            'filter_type' => 'boolean',
        ], $res->json('charts.by_priority.meta.cross_filter'));

        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'ordered_at',
            'filter_type' => 'date_range',
            'date_bucket' => 'month',
        ], $res->json('charts.by_month.meta.cross_filter'));

        // Explicit filterBy() with transform closure emits filter_value on every point.
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status',
            'filter_type' => 'select',
            'has_transform' => true,
        ], $res->json('charts.by_status_transformed.meta.cross_filter'));

        foreach ($res->json('charts.by_status_transformed.points') as $point) {
            $this->assertIsString($point['key']);
            $this->assertSame('mapped:'.$point['key'], $point['filter_value']);
        }

        // Every point across every chart carries a string key.
        foreach (['by_status', 'by_currency', 'by_priority', 'by_month'] as $seriesKey) {
            $points = $res->json("charts.{$seriesKey}.points");
            $this->assertNotEmpty($points);
            foreach ($points as $pt) {
                $this->assertArrayHasKey('key', $pt);
                $this->assertIsString($pt['key']);
            }
        }
    }

    public function test_fail_closed_on_ambiguity_unsupported_filters_and_hidden_explicit_targets(): void
    {
        Order::create([
            'order_number' => 'CF-F1',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 3000,
            'ordered_at' => '2026-10-12 09:00:00',
            'notes' => 'alpha',
        ]);

        Route::table('/chart-cf-failclosed', ChartCfHttpFailClosedTable::class)->name('chart.cf.failclosed');

        $res = $this->getJson('/chart-cf-failclosed?include[]=schema&include[]=charts')->assertOk();
        $res->assertJsonPath('schema.capabilities.chart_cross_filter', false);

        foreach (['ambiguous_status', 'unsupported_notes', 'plain_date', 'hidden_explicit'] as $chartKey) {
            $this->assertArrayNotHasKey('cross_filter', $res->json("charts.{$chartKey}.meta"), "Expected fail-closed cross_filter omission for {$chartKey}");
        }
    }

    public function test_chart_point_key_on_rollup_and_multi_series_charts(): void
    {
        Order::create(['order_number' => 'CF-R1', 'status' => 's1', 'currency' => 'USD', 'amount_cents' => 500]);
        Order::create(['order_number' => 'CF-R2', 'status' => 's2', 'currency' => 'USD', 'amount_cents' => 400]);
        Order::create(['order_number' => 'CF-R3', 'status' => 's3', 'currency' => 'EUR', 'amount_cents' => 300]);
        Order::create(['order_number' => 'CF-R4', 'status' => 's4', 'currency' => 'EUR', 'amount_cents' => 200]);

        $resolver = new ChartDataResolver;
        $request = Request::create('/chart-cf-optin', 'GET');
        $visibleFilters = [
            SelectFilter::make('status')->options(['s1' => 'S1', 's2' => 'S2', 's3' => 'S3', 's4' => 'S4']),
            MultiSelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];

        $rollupSeries = ChartSeries::make('rollup_status', 'Top Status')
            ->type(ChartType::Bar)
            ->groupBy('status')
            ->aggregate(Aggregate::Sum, 'amount_cents')
            ->maxBuckets(2)
            ->filterBy('status', static fn (mixed $key): string => strtoupper((string) $key));

        $rollup = $resolver->resolveWithRollup(
            query: Order::query(),
            series: $rollupSeries,
            includeOther: true,
            visibleFilters: $visibleFilters,
            request: $request,
        );

        $keys = array_column($rollup['points'], 'key');
        $this->assertSame(['s1', 's2', '__tabula_other__'], $keys);
        $this->assertSame('S1', $rollup['points'][0]['filter_value']);
        $this->assertSame('S2', $rollup['points'][1]['filter_value']);
        $this->assertArrayNotHasKey('filter_value', $rollup['points'][2]);

        $multiSeries = ChartSeries::make('by_status_currency', 'Amount')
            ->type(ChartType::Bar)
            ->groupBy('status')
            ->aggregate(Aggregate::Sum, 'amount_cents')
            ->crossFilterable();

        $multi = $resolver->resolveMultiSeries(
            query: Order::query(),
            series: $multiSeries,
            seriesColumn: 'currency',
            visibleFilters: $visibleFilters,
            request: $request,
        );

        $this->assertNotEmpty($multi['multi_series']);
        foreach ($multi['multi_series'] as $entry) {
            $this->assertSame('status', $entry['meta']['cross_filter']['filter_key']);
            $this->assertSame('currency', $entry['meta']['series_cross_filter']['filter_key']);
            $this->assertSame('multi_select', $entry['meta']['series_cross_filter']['filter_type']);
            foreach ($entry['points'] as $point) {
                $this->assertArrayHasKey('key', $point);
                $this->assertIsString($point['key']);
            }
        }
    }

    public function test_embed_strips_cross_filter_meta_and_filter_value_for_sensitive_targets(): void
    {
        Order::create([
            'order_number' => 'CF-E1',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 3000,
            'internal_secret' => 'SECRET-VALUE',
        ]);

        Route::table('/chart-cf-embed', ChartCfHttpEmbedTable::class)->name('chart.cf.embed');

        $url = ChartCfHttpEmbedTable::signedEmbedUrl(params: ['include' => ['charts']], ttlMinutes: 10);
        $res = $this->getJson($url)->assertOk();
        $res->assertJsonPath('schema.capabilities.chart_cross_filter', true);

        // Safe public target retains cross_filter meta.
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status',
            'filter_type' => 'select',
        ], $res->json('charts.safe_status.meta.cross_filter'));

        // Benign filter key targeting sensitive column has BOTH cross_filter and point.filter_value stripped.
        $this->assertArrayNotHasKey('cross_filter', $res->json('charts.secret_alias.meta'));
        foreach ($res->json('charts.secret_alias.points') as $point) {
            $this->assertArrayNotHasKey('filter_value', $point);
        }

        // Hidden target filter has cross_filter omitted.
        $this->assertArrayNotHasKey('cross_filter', $res->json('charts.hidden_target.meta'));

        // Direct stripPayloadForEmbed() strips series_cross_filter & flips capability false when no embed-safe cross-filter remains.
        $table = new ChartCfHttpEmbedTable;
        $config = $table->resolveConfig();
        $request = Request::create('/chart-cf-embed?include[]=charts', 'GET');
        $state = $this->app->make(TableRequestValidator::class)->validate($table, $config, $request);
        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $request);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $payload = $serializer->serialize($table, $config, $state, $execution, $request, includeSchema: true);

        unset($payload['charts']['safe_status']);
        $payload['charts']['secret_alias']['meta']['series_cross_filter'] = [
            'enabled' => true,
            'filter_key' => 'alias_secret',
            'filter_type' => 'select',
            'series_value' => 'SECRET-VALUE',
        ];
        $payload['charts']['secret_alias']['points'][0]['filter_value'] = 'leak:completed';

        $stripped = $serializer->stripPayloadForEmbed($payload, $table, $config, $request);
        $this->assertFalse($stripped['schema']['capabilities']['chart_cross_filter']);
        $this->assertArrayNotHasKey('cross_filter', $stripped['charts']['secret_alias']['meta']);
        $this->assertArrayNotHasKey('series_cross_filter', $stripped['charts']['secret_alias']['meta']);
        $this->assertArrayNotHasKey('filter_value', $stripped['charts']['secret_alias']['points'][0]);
    }
}

final class ChartCfHttpPlainTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('by_status', 'By Status')
                ->type(ChartType::Bar)
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
    }
}

final class ChartCfHttpOptInTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            MultiSelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            BooleanFilter::make('is_priority'),
            DateRangeFilter::make('ordered_at'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('by_status', 'By Status')
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->crossFilterable(),
            ChartSeries::make('by_currency', 'By Currency')
                ->groupBy('currency')
                ->aggregate(Aggregate::Count)
                ->crossFilterable(),
            ChartSeries::make('by_priority', 'By Priority')
                ->groupBy('is_priority')
                ->aggregate(Aggregate::Count)
                ->crossFilterable(),
            ChartSeries::make('by_month', 'By Month')
                ->groupByDate('ordered_at', DateBucket::Month)
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->crossFilterable(),
            ChartSeries::make('by_status_transformed', 'Transformed Status')
                ->groupBy('status')
                ->aggregate(Aggregate::Count)
                ->filterBy('status', static fn (mixed $key): string => 'mapped:'.(string) $key),
        ];
    }
}

final class ChartCfHttpFailClosedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('notes'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            MultiSelectFilter::make('status_alt')->column('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            SelectFilter::make('hidden_status')->column('status')->options(['completed' => 'Completed'])->visible(false),
            CallbackFilter::make('notes')->query(static fn (Builder $q): Builder => $q),
            QueryBuilderFilter::make('rules')->fields([RuleField::text('notes', 'Notes')]),
            DateRangeFilter::make('ordered_at'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('ambiguous_status')->groupBy('status')->crossFilterable(),
            ChartSeries::make('unsupported_notes')->groupBy('notes')->crossFilterable(),
            ChartSeries::make('plain_date')->groupBy('ordered_at')->crossFilterable(),
            ChartSeries::make('hidden_explicit')->groupBy('status')->filterBy('hidden_status'),
        ];
    }
}

final class ChartCfHttpEmbedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('internal_secret')->sensitive(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            SelectFilter::make('alias_secret')->column('internal_secret')->options(['SECRET-VALUE' => 'Secret']),
            SelectFilter::make('status_hidden')->column('status')->options(['completed' => 'Completed'])->visible(false),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('safe_status')
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->crossFilterable(),
            ChartSeries::make('secret_alias')
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->filterBy('alias_secret', static fn (mixed $key): string => 'leak:'.(string) $key),
            ChartSeries::make('hidden_target')
                ->groupBy('status')
                ->aggregate(Aggregate::Count)
                ->filterBy('status_hidden'),
        ];
    }
}
