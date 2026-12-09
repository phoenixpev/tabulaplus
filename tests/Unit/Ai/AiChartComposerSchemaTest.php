<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Components\CustomCell;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\ScoutDataSource;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum ComposerOrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}

final class AiChartComposerSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_disabled_by_default_and_byte_for_byte_identical_to_feat_09(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status'),
                    MoneyColumn::make('amount_cents')->currencyColumn('currency'),
                    DateColumn::make('ordered_at'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiDefault = AiConfig::make()->query(true);
        $aiExplicitOff = AiConfig::make()->query(true)->chartComposer(false);
        $request = Request::create('/orders');

        $this->assertFalse($aiDefault->allowsChartComposer());
        $this->assertFalse($aiDefault->isCapabilityEnabled('chart_composer'));
        $this->assertFalse(AiChartCapabilityGate::isEnabled($table, $config, $aiDefault, $request));

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiDefault, $request);
        $schemaOff = $sanitizer->buildSchema($table, $config, $aiExplicitOff, $request);

        $this->assertFalse($schema->chartComposerEnabled);
        $this->assertSame($schema->schemaHash, $schemaOff->schemaHash);

        $arr = $schema->toArray();
        $this->assertArrayNotHasKey('chart_composer_enabled', $arr);
        $this->assertArrayNotHasKey('chart_dimensions', $arr);
        $this->assertArrayNotHasKey('chart_metrics', $arr);
        $this->assertArrayNotHasKey('allowed_chart_types', $arr);

        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], array_keys($jsonSchema['properties']));
    }

    public function test_ai_config_validation_and_normalization(): void
    {
        $ai = AiConfig::make()
            ->chartComposer(true)
            ->chartTypes([ChartType::Bar, 'pie', 'LINE', 'invalid_ignored'])
            ->maxChartBuckets(100)
            ->allowSeriesBreakdown(false)
            ->multiCurrencyChartPolicy('require_filter')
            ->requireDeclaredChartsOrGroups(true)
            ->excludeChartColumns(['notes', 'notes', '']);

        $this->assertTrue($ai->allowsChartComposer());
        $this->assertSame([ChartType::Bar, ChartType::Donut, ChartType::Line], $ai->getChartTypes());
        $this->assertSame(60, $ai->getMaxChartBuckets());
        $this->assertFalse($ai->allowsSeriesBreakdown());
        $this->assertSame('require_filter', $ai->getMultiCurrencyChartPolicy());
        $this->assertTrue($ai->requiresDeclaredChartsOrGroups());
        $this->assertSame(['notes'], $ai->getExcludedChartColumns());

        $ai->maxChartBuckets(1);
        $this->assertSame(2, $ai->getMaxChartBuckets());

        $this->expectException(InvalidArgumentException::class);
        AiConfig::make()->chartTypes(['not_a_chart']);
    }

    public function test_ai_config_rejects_invalid_multi_currency_policy(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AiConfig::make()->multiCurrencyChartPolicy('ignore');
    }

    public function test_auto_gating_for_scout_declared_charts_or_groups_and_authorization(): void
    {
        $scoutTable = new class extends AbstractTable
        {
            public function dataSource(): ScoutDataSource
            {
                return ScoutDataSource::make(Order::class);
            }

            public function columns(): array
            {
                return [TextColumn::make('status')];
            }
        };

        $aiEnabled = AiConfig::make()->query(true)->chartComposer(true);
        $request = Request::create('/orders');

        $this->assertFalse(AiChartCapabilityGate::isEnabled($scoutTable, $scoutTable->resolveConfig(), $aiEnabled, $request));

        $undeclaredTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('status')];
            }
        };

        $requireDeclaredAi = AiConfig::make()->query(true)->chartComposer(true)->requireDeclaredChartsOrGroups(true);
        $this->assertFalse(AiChartCapabilityGate::isEnabled($undeclaredTable, $undeclaredTable->resolveConfig(), $requireDeclaredAi, $request));

        $declaredGroupTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('status')];
            }

            public function groupByOptions(): array
            {
                return [RowGroup::make('status', 'Status')];
            }
        };

        $this->assertTrue(AiChartCapabilityGate::isEnabled($declaredGroupTable, $declaredGroupTable->resolveConfig(), $requireDeclaredAi, $request));

        $authAi = AiConfig::make()
            ->query(true)
            ->chartComposer(true)
            ->authorizeChartComposer(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'analyst');

        $guestReq = Request::create('/orders');
        $analystReq = Request::create('/orders');
        $analystReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'analyst']));

        $this->assertFalse(AiChartCapabilityGate::isEnabled($undeclaredTable, $undeclaredTable->resolveConfig(), $authAi, $guestReq));
        $this->assertTrue(AiChartCapabilityGate::isEnabled($undeclaredTable, $undeclaredTable->resolveConfig(), $authAi, $analystReq));
    }

    public function test_schema_sanitizer_classifies_dimensions_and_metrics_and_strips_unsafe_or_sensitive_columns(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    EnumColumn::make('status', 'Status')->enum(ComposerOrderStatus::class),
                    BooleanColumn::make('is_priority', 'Priority'),
                    DateColumn::make('ordered_at', 'Ordered At'),
                    TextColumn::make('currency', 'Currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                    NumberColumn::make('quantity', 'Qty')->unit('units'),
                    ComputedColumn::make('net_cents', 'Net')->selectRaw('amount_cents - 100 as net_cents'),
                    ComputedColumn::make('php_only', 'PHP Only')->value(static fn (): int => 42),
                    CountColumn::make('items_count', 'Items Count')->relation('items'),
                    SumColumn::make('items_qty', 'Items Qty')->relation('items', 'qty'),
                    TextColumn::make('customer_name', 'Customer')->attribute('customer.name'),
                    TextColumn::make('meta_region', 'Region')->jsonPath('metadata->region'),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('excluded_global', 'Excluded Global'),
                    TextColumn::make('excluded_chart', 'Excluded Chart'),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('notes', 'Notes')->component(TruncatedTextCell::make()),
                    Column::make('tags', 'Tags')->component(TagListCell::make()),
                    Column::make('avatar', 'Avatar')->component(AvatarCell::make()),
                    Column::make('actions', 'Actions')->component(ActionButtonCell::make()),
                    Column::make('custom', 'Custom')->component(CustomCell::for('custom')),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('currency_filter')->column('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                    RowGroup::date('shipped_at', 'Shipped Month', DateBucket::Month, 'shipped_month'),
                ];
            }

            public function charts(): array
            {
                return [
                    ChartSeries::make('orders_by_status')->groupBy('status'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->query(true)
            ->chartComposer(true)
            ->chartTypes([ChartType::Bar, ChartType::Line])
            ->maxChartBuckets(15)
            ->excludeColumns(['excluded_global'])
            ->excludeChartColumns(['excluded_chart']);

        $request = Request::create('/orders');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $this->assertTrue($schema->chartComposerEnabled);
        $this->assertSame(['bar', 'line'], $schema->allowedChartTypes);
        $this->assertSame(15, $schema->maxChartBuckets);

        $dimsByKey = [];
        foreach ($schema->chartDimensions as $dim) {
            $dimsByKey[$dim['key']] = $dim;
        }

        $this->assertArrayHasKey('status', $dimsByKey);
        $this->assertSame('enum', $dimsByKey['status']['kind']);
        $this->assertTrue($dimsByKey['status']['supports_series']);
        $this->assertFalse($dimsByKey['status']['supports_date_bucket']);
        $this->assertSame('status', $dimsByKey['status']['matching_row_group_key']);

        $this->assertArrayHasKey('is_priority', $dimsByKey);
        $this->assertSame('boolean', $dimsByKey['is_priority']['kind']);

        $this->assertArrayHasKey('ordered_at', $dimsByKey);
        $this->assertSame('date', $dimsByKey['ordered_at']['kind']);
        $this->assertTrue($dimsByKey['ordered_at']['supports_date_bucket']);
        $this->assertFalse($dimsByKey['ordered_at']['supports_series']);

        $this->assertArrayHasKey('meta_region', $dimsByKey);
        $this->assertSame('category', $dimsByKey['meta_region']['kind']);

        $this->assertArrayHasKey('shipped_month', $dimsByKey);
        $this->assertSame('date', $dimsByKey['shipped_month']['kind']);
        $this->assertSame('shipped_month', $dimsByKey['shipped_month']['matching_row_group_key']);

        foreach (['php_only', 'items_count', 'items_qty', 'customer_name', 'internal_secret', 'excluded_global', 'excluded_chart', 'hidden_col', 'notes', 'tags', 'avatar', 'actions', 'custom'] as $blocked) {
            $this->assertArrayNotHasKey($blocked, $dimsByKey, "Dimension [$blocked] must not be exposed.");
        }

        $metricsByKey = [];
        foreach ($schema->chartMetrics as $metric) {
            $metricsByKey[$metric['key']] = $metric;
        }

        $this->assertArrayHasKey('amount_cents', $metricsByKey);
        $this->assertSame('money', $metricsByKey['amount_cents']['type']);
        $this->assertNull($metricsByKey['amount_cents']['currency']);
        $this->assertSame('currency', $metricsByKey['amount_cents']['currency_column']);
        $this->assertTrue($metricsByKey['amount_cents']['multi_currency']);
        $this->assertSame('currency_filter', $metricsByKey['amount_cents']['currency_filter_key']);

        $this->assertArrayHasKey('quantity', $metricsByKey);
        $this->assertSame('number', $metricsByKey['quantity']['type']);
        $this->assertSame('units', $metricsByKey['quantity']['unit']);

        $this->assertArrayHasKey('net_cents', $metricsByKey);
        $this->assertSame('number', $metricsByKey['net_cents']['type']);

        foreach (['php_only', 'items_count', 'items_qty', 'internal_secret', 'excluded_global', 'excluded_chart', 'hidden_col'] as $blockedMetric) {
            $this->assertArrayNotHasKey($blockedMetric, $metricsByKey);
        }

        // Draft 2020-12 JSON Schema verification.
        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertArrayHasKey('chart_proposal', $jsonSchema['properties']);
        $cpProps = $jsonSchema['properties']['chart_proposal']['properties'];
        $this->assertSame(['bar', 'line'], $cpProps['chart_type']['enum']);
        $this->assertArrayNotHasKey('pie', array_flip($cpProps['chart_type']['enum']));
        $this->assertSame(15, $cpProps['limit']['maximum']);
        $this->assertArrayHasKey('date_bucket', $cpProps);
        $this->assertArrayHasKey('series_column', $cpProps);
        $this->assertSame(['amount_cents', 'quantity', 'net_cents', null], $cpProps['metric_column']['enum']);
    }

    public function test_omits_money_column_when_currency_column_is_sensitive_or_excluded_and_tightens_count_only_schema(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status'),
                    TextColumn::make('currency')->component(MaskedTextCell::make()),
                    MoneyColumn::make('amount_cents')->currencyColumn('currency'),
                ];
            }
        };

        $ai = AiConfig::make()
            ->query(true)
            ->chartComposer(true)
            ->allowSeriesBreakdown(false);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $ai, Request::create('/orders'));

        // Sensitive currency column forces MoneyColumn omission from chart_metrics.
        $this->assertSame([], $schema->chartMetrics);

        $jsonSchema = $schema->toOutputJsonSchema();
        $cpProps = $jsonSchema['properties']['chart_proposal']['properties'];

        // 0 metrics -> aggregate narrowed to ['count'], metric_column narrowed to type 'null'.
        $this->assertSame(['count'], $cpProps['aggregate']['enum']);
        $this->assertSame('null', $cpProps['metric_column']['type']);

        // 0 date dimensions -> date_bucket omitted; allowSeriesBreakdown(false) -> series_column omitted.
        $this->assertArrayNotHasKey('date_bucket', $cpProps);
        $this->assertArrayNotHasKey('series_column', $cpProps);

        // 'donut' is enabled by default -> 'pie' is included in chart_type.enum.
        $this->assertContains('pie', $cpProps['chart_type']['enum']);
    }

    public function test_collection_data_source_allows_dot_path_dimensions_while_respecting_exclusions(): void
    {
        $table = new class extends AbstractTable
        {
            public function dataSource(): CollectionDataSource
            {
                return CollectionDataSource::make([
                    ['id' => 1, 'customer' => ['country' => 'US'], 'amount' => 100],
                ]);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('customer_country', 'Country')->attribute('customer.country'),
                    NumberColumn::make('amount', 'Amount'),
                ];
            }
        };

        $ai = AiConfig::make()->query(true)->chartComposer(true);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $ai, Request::create('/orders'));

        $this->assertSame(['customer_country'], array_column($schema->chartDimensions, 'key'));
        $this->assertSame(['amount'], array_column($schema->chartMetrics, 'key'));
    }

    public function test_unrepresented_non_date_row_group_resolves_enum_and_category_without_throwing(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status')->visible(false),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status_group', 'Status Group', 'status')->enum(ComposerOrderStatus::class),
                    RowGroup::make('meta_tier', 'Meta Tier')->jsonPath('metadata->tier'),
                    RowGroup::make('bad_relation', 'Bad Relation', 'customer.country'),
                ];
            }
        };

        $ai = AiConfig::make()->query(true)->chartComposer(true);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $ai, Request::create('/orders'));

        $dimsByKey = [];
        foreach ($schema->chartDimensions as $dim) {
            $dimsByKey[$dim['key']] = $dim;
        }

        $this->assertArrayHasKey('status_group', $dimsByKey);
        $this->assertSame('enum', $dimsByKey['status_group']['kind']);
        $this->assertTrue($dimsByKey['status_group']['supports_series']);
        $this->assertSame('status_group', $dimsByKey['status_group']['matching_row_group_key']);

        $this->assertArrayHasKey('meta_tier', $dimsByKey);
        $this->assertSame('category', $dimsByKey['meta_tier']['kind']);
        $this->assertSame('meta_tier', $dimsByKey['meta_tier']['matching_row_group_key']);

        $this->assertArrayNotHasKey('bad_relation', $dimsByKey);
    }
}
