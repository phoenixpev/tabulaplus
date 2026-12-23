<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Charts\ChartCrossFilterResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DateBucket;
use Tabula\Enums\PivotCalculation;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Pivot\PivotDimension;
use Tabula\Pivot\PivotMeasure;
use Tabula\TableBuilder;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\PivotView;

enum PivotTestStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending Review',
            self::Paid => 'Paid In Full',
        };
    }
}

final class ChartCrossFilterResolverTest extends TestCase
{
    public function test_chart_series_is_not_cross_filterable_by_default_and_supports_opt_in_and_reset(): void
    {
        $series = ChartSeries::make('by_status')->groupBy('status');

        $this->assertFalse($series->isCrossFilterable());
        $this->assertNull($series->getFilterKey());
        $this->assertNull($series->getFilterTransform());
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($series, [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]));

        // buildMeta() remains backwards-compatible and does not include cross_filter keys.
        $this->assertSame([
            'aggregate' => 'count',
            'aggregate_column' => null,
            'group_by' => 'status',
            'bucket' => null,
        ], $series->buildMeta());

        $series->crossFilterable();
        $this->assertTrue($series->isCrossFilterable());

        $series->crossFilterable(false);
        $this->assertFalse($series->isCrossFilterable());

        $transform = static fn (mixed $key): string => strtoupper((string) $key);
        $series->filterBy('status_filter', $transform);
        $this->assertTrue($series->isCrossFilterable());
        $this->assertSame('status_filter', $series->getFilterKey());
        $this->assertSame($transform, $series->getFilterTransform());

        // Passing null clears key, transform, and enabled flag.
        $series->filterBy(null);
        $this->assertFalse($series->isCrossFilterable());
        $this->assertNull($series->getFilterKey());
        $this->assertNull($series->getFilterTransform());
    }

    public function test_auto_matches_unique_allowlisted_filter_types(): void
    {
        $selectSeries = ChartSeries::make('by_status')->groupBy('status')->crossFilterable();
        $selectMeta = ChartCrossFilterResolver::resolveMeta($selectSeries, [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status',
            'filter_type' => 'select',
        ], $selectMeta);

        $multiSeries = ChartSeries::make('by_region')->groupBy('region')->crossFilterable();
        $multiMeta = ChartCrossFilterResolver::resolveMeta($multiSeries, [
            MultiSelectFilter::make('region')->options(['us' => 'US', 'eu' => 'EU']),
        ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'region',
            'filter_type' => 'multi_select',
            'multi' => true,
        ], $multiMeta);

        $selectMultipleMeta = ChartCrossFilterResolver::resolveMeta($multiSeries, [
            SelectFilter::make('region_multi')->column('region')->multiple()->options(['us' => 'US']),
        ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'region_multi',
            'filter_type' => 'multi_select',
            'multi' => true,
        ], $selectMultipleMeta);

        $boolSeries = ChartSeries::make('by_active')->groupBy('is_active')->crossFilterable();
        $boolMeta = ChartCrossFilterResolver::resolveMeta($boolSeries, [
            BooleanFilter::make('is_active'),
        ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'is_active',
            'filter_type' => 'boolean',
        ], $boolMeta);

        $dateSeries = ChartSeries::make('by_month')
            ->groupByDate('ordered_at', DateBucket::Month)
            ->crossFilterable();
        $dateMeta = ChartCrossFilterResolver::resolveMeta($dateSeries, [
            DateRangeFilter::make('ordered_at'),
        ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'ordered_at',
            'filter_type' => 'date_range',
            'date_bucket' => 'month',
        ], $dateMeta);

        // JSON path arrow vs dot notation matches cleanly.
        $jsonSeries = ChartSeries::make('by_tier')->jsonPath('meta->priority_tier')->crossFilterable();
        $jsonMeta = ChartCrossFilterResolver::resolveMeta($jsonSeries, [
            SelectFilter::make('tier')->jsonPath('meta.priority_tier')->options(['gold' => 'Gold']),
        ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'tier',
            'filter_type' => 'select',
        ], $jsonMeta);
    }

    public function test_auto_match_fails_closed_on_ambiguity_mismatches_and_unsupported_filter_types(): void
    {
        $statusSeries = ChartSeries::make('by_status')->groupBy('status')->crossFilterable();

        // Zero matching filters.
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($statusSeries, []));

        // Ambiguous: two allowlisted filters target the same column.
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($statusSeries, [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
            MultiSelectFilter::make('status_multi')->column('status')->options(['paid' => 'Paid']),
        ]));

        // Unsupported filter types only.
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($statusSeries, [
            CallbackFilter::make('status')->query(static fn (Builder $q): Builder => $q),
            NumberRangeFilter::make('status_num')->column('status'),
            QueryBuilderFilter::make('rules')->fields([RuleField::text('status')]),
        ]));

        // Unsupported filter alongside a single unique allowlisted filter does not cause false ambiguity.
        $meta = ChartCrossFilterResolver::resolveMeta($statusSeries, [
            CallbackFilter::make('status_cb')->column('status')->query(static fn (Builder $q): Builder => $q),
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]);
        $this->assertSame('status', $meta['filter_key'] ?? null);

        // Filter key matches column name, but filter targets a different column -> fail closed.
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($statusSeries, [
            SelectFilter::make('status')->column('other_column')->options(['paid' => 'Paid']),
        ]));

        // Non-date-bucketed series must not auto-match DateRangeFilter.
        $plainDateSeries = ChartSeries::make('raw_date')->groupBy('ordered_at')->crossFilterable();
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($plainDateSeries, [
            DateRangeFilter::make('ordered_at'),
        ]));

        // Date-bucketed series must not auto-match SelectFilter.
        $bucketSeries = ChartSeries::make('month_date')->groupByDate('ordered_at', DateBucket::Month)->crossFilterable();
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($bucketSeries, [
            SelectFilter::make('ordered_at')->options(['2026-01' => 'Jan']),
        ]));

        // Series with jsonPath must not match non-JSON filter on same base string, and vice versa.
        $jsonSeries = ChartSeries::make('by_json')->jsonPath('meta->status')->crossFilterable();
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($jsonSeries, [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]));
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($statusSeries, [
            SelectFilter::make('status_json')->jsonPath('meta->status')->options(['paid' => 'Paid']),
        ]));

        // Missing group column fails closed.
        $emptySeries = ChartSeries::make('empty')->crossFilterable();
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($emptySeries, [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]));
    }

    public function test_explicit_filter_by_validates_visibility_type_and_transform_rules(): void
    {
        $request = Request::create('/orders', 'GET');

        // Explicit filterBy works even when series column differs from filter column.
        $mappedSeries = ChartSeries::make('bucket')
            ->groupBy('computed_bucket')
            ->filterBy('status_filter');
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status_filter',
            'filter_type' => 'select',
        ], ChartCrossFilterResolver::resolveMeta($mappedSeries, [
            SelectFilter::make('status_filter')->column('status')->options(['paid' => 'Paid']),
        ]));

        // Hidden / missing filter fails closed.
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($mappedSeries, [
            SelectFilter::make('other')->options(['a' => 'A']),
        ]));

        // Unsupported filter type fails closed even with explicit filterBy.
        $cbSeries = ChartSeries::make('cb')->groupBy('status')->filterBy('custom_cb');
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($cbSeries, [
            CallbackFilter::make('custom_cb')->query(static fn (Builder $q): Builder => $q),
        ]));

        // DateRangeFilter without dateBucket AND without transform fails closed.
        $dateNoBucket = ChartSeries::make('d')->groupBy('ordered_at')->filterBy('ordered_range');
        $this->assertNull(ChartCrossFilterResolver::resolveMeta($dateNoBucket, [
            DateRangeFilter::make('ordered_range')->column('ordered_at'),
        ]));

        // DateRangeFilter without dateBucket IS allowed when transform closure is provided.
        $dateWithTransform = ChartSeries::make('d')
            ->groupBy('ordered_at')
            ->filterBy('ordered_range', static fn (mixed $rawKey, Request $req): array => [
                'from' => (string) $rawKey,
                'to' => (string) $rawKey,
            ]);
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'ordered_range',
            'filter_type' => 'date_range',
            'has_transform' => true,
        ], ChartCrossFilterResolver::resolveMeta($dateWithTransform, [
            DateRangeFilter::make('ordered_range')->column('ordered_at'),
        ]));

        // resolvePointFilterValue returns null without transform, executes transform with ($rawKey, $request) otherwise.
        $this->assertNull(ChartCrossFilterResolver::resolvePointFilterValue($mappedSeries, 'paid', $request));
        $this->assertSame(
            ['from' => '2026-05-01', 'to' => '2026-05-01'],
            ChartCrossFilterResolver::resolvePointFilterValue($dateWithTransform, '2026-05-01', $request),
        );
    }

    public function test_embed_stripping_blocks_sensitive_series_and_filter_targets(): void
    {
        $sensitiveAttributes = [
            'secret_note' => true,
            'meta->secret' => true,
        ];

        $seriesOnSensitive = ChartSeries::make('s')->groupBy('secret_note')->crossFilterable();
        $this->assertNull(ChartCrossFilterResolver::resolveMeta(
            $seriesOnSensitive,
            [SelectFilter::make('secret_note')->options(['a' => 'A'])],
            stripSensitiveForEmbed: true,
            sensitiveAttributes: $sensitiveAttributes,
        ));

        // Explicit filterBy with benign key pointing to sensitive column is stripped.
        $seriesWithSensitiveFilterCol = ChartSeries::make('safe')
            ->groupBy('status')
            ->filterBy('benign_key');
        $this->assertNull(ChartCrossFilterResolver::resolveMeta(
            $seriesWithSensitiveFilterCol,
            [SelectFilter::make('benign_key')->column('secret_note')->options(['a' => 'A'])],
            stripSensitiveForEmbed: true,
            sensitiveAttributes: $sensitiveAttributes,
        ));

        // Dot vs arrow JSON sensitivity target is stripped.
        $seriesOnSensitiveJson = ChartSeries::make('sj')->jsonPath('meta.secret')->crossFilterable();
        $this->assertNull(ChartCrossFilterResolver::resolveMeta(
            $seriesOnSensitiveJson,
            [SelectFilter::make('sj_filter')->jsonPath('meta->secret')->options(['a' => 'A'])],
            stripSensitiveForEmbed: true,
            sensitiveAttributes: $sensitiveAttributes,
        ));

        // Non-sensitive target passes in embed mode.
        $safeSeries = ChartSeries::make('safe_status')->groupBy('status')->crossFilterable();
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status',
            'filter_type' => 'select',
        ], ChartCrossFilterResolver::resolveMeta(
            $safeSeries,
            [SelectFilter::make('status')->options(['paid' => 'Paid'])],
            stripSensitiveForEmbed: true,
            sensitiveAttributes: $sensitiveAttributes,
        ));
    }

    public function test_resolve_series_meta_matches_select_multi_boolean_and_fails_closed(): void
    {
        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'status',
            'filter_type' => 'select',
            'series_value' => 'paid',
        ], ChartCrossFilterResolver::resolveSeriesMeta('status', null, 'paid', [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]));

        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'region',
            'filter_type' => 'multi_select',
            'series_value' => 'us',
        ], ChartCrossFilterResolver::resolveSeriesMeta('region', null, 'us', [
            MultiSelectFilter::make('region')->options(['us' => 'US']),
        ]));

        $this->assertSame([
            'enabled' => true,
            'filter_key' => 'is_active',
            'filter_type' => 'boolean',
            'series_value' => '1',
        ], ChartCrossFilterResolver::resolveSeriesMeta('is_active', null, '1', [
            BooleanFilter::make('is_active'),
        ]));

        // DateRangeFilter is excluded from series cross-filtering.
        $this->assertNull(ChartCrossFilterResolver::resolveSeriesMeta('ordered_at', null, '2026-01', [
            DateRangeFilter::make('ordered_at'),
        ]));

        // Empty series value or empty target fails closed.
        $this->assertNull(ChartCrossFilterResolver::resolveSeriesMeta('status', null, '', [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]));
        $this->assertNull(ChartCrossFilterResolver::resolveSeriesMeta('', null, 'paid', [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
        ]));

        // Ambiguity fails closed.
        $this->assertNull(ChartCrossFilterResolver::resolveSeriesMeta('status', null, 'paid', [
            SelectFilter::make('status')->options(['paid' => 'Paid']),
            SelectFilter::make('status_alt')->column('status')->options(['paid' => 'Paid']),
        ]));

        // Embed sensitive stripping.
        $this->assertNull(ChartCrossFilterResolver::resolveSeriesMeta(
            'secret_note',
            null,
            'confidential',
            [SelectFilter::make('secret_note')->options(['confidential' => 'Conf'])],
            stripSensitiveForEmbed: true,
            sensitiveAttributes: ['secret_note' => true],
        ));
    }

    public function test_row_group_rejects_commas_in_keys(): void
    {
        $valid = RowGroup::make('region', 'Region');
        $this->assertSame('region', $valid->getKey());

        foreach ([
            static fn () => RowGroup::make('region,status'),
            static fn () => RowGroup::date('ordered_at', 'Month', DateBucket::Month, 'a,b'),
            static fn () => RowGroup::make('region')->key('a,b'),
        ] as $factory) {
            try {
                $factory();
                $this->fail('Expected InvalidArgumentException for comma in RowGroup key.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('comma', strtolower($e->getMessage()));
            }
        }
    }

    public function test_pivot_calculation_dimension_and_measure_dsl(): void
    {
        $this->assertSame('value', PivotCalculation::Value->value);
        $this->assertFalse(PivotCalculation::Value->isPercentage());
        $this->assertTrue(PivotCalculation::PercentOfRow->isPercentage());
        $this->assertTrue(PivotCalculation::PercentOfColumn->isPercentage());
        $this->assertTrue(PivotCalculation::PercentOfGrandTotal->isPercentage());
        $this->assertSame('% of grand total', PivotCalculation::PercentOfGrandTotal->label());

        $rowGroup = RowGroup::make('status', 'Order Status')
            ->enum(PivotTestStatus::class)
            ->direction('desc')
            ->authorize(false);

        $fromGroup = PivotDimension::fromRowGroup($rowGroup);
        $this->assertSame('status', $fromGroup->getKey());
        $this->assertSame('Order Status', $fromGroup->getLabel());
        $this->assertSame('desc', $fromGroup->getDirection());
        $this->assertSame('Paid In Full', $fromGroup->formatValueLabel('paid'));
        $this->assertSame('Unassigned', $fromGroup->formatValueLabel(null));
        $this->assertFalse($fromGroup->isAuthorized(Request::create('/')));

        $dateDim = PivotDimension::date('ordered_at', 'Quarter', DateBucket::Quarter, 'ordered_quarter')
            ->filterKey('ordered_at');
        $this->assertSame('ordered_quarter', $dateDim->getKey());
        $this->assertSame('Q2 2026', $dateDim->formatValueLabel('2026-Q2'));
        $this->assertSame('ordered_at', $dateDim->getFilterKey());

        $jsonDim = PivotDimension::make('tier')->jsonPath('meta.priority_tier');
        $this->assertSame('meta->priority_tier', $jsonDim->getJsonPath());
        $this->assertSame('meta->priority_tier', $jsonDim->getColumn());

        $this->assertSame([
            'key' => 'ordered_quarter',
            'label' => 'Quarter',
            'axes' => ['col'],
            'date_bucket' => 'quarter',
            'drill_through' => ['filter_key' => 'ordered_at', 'filter_type' => 'date_range', 'date_bucket' => 'quarter'],
        ], $dateDim->toSchema(['col'], ['filter_key' => 'ordered_at', 'filter_type' => 'date_range', 'date_bucket' => 'quarter']));

        $measure = PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')
            ->format('money')
            ->currency('usd')
            ->currencyColumn('currency')
            ->inCents(true)
            ->decimals(2);
        $this->assertSame(Aggregate::Sum, $measure->getAggregate());
        $this->assertSame('USD', $measure->getCurrency());
        $this->assertSame('currency', $measure->getCurrencyColumn());
        $this->assertSame([
            'key' => 'revenue',
            'label' => 'Revenue',
            'aggregate' => 'sum',
            'format' => 'money',
            'currency' => 'EUR',
            'in_cents' => true,
            'decimals' => 2,
        ], $measure->toSchema('EUR'));

        $this->assertSame(Aggregate::Avg, PivotMeasure::avg('a', 'x')->getAggregate());
        $this->assertSame(Aggregate::Min, PivotMeasure::min('mn', 'x')->getAggregate());
        $this->assertSame(Aggregate::Max, PivotMeasure::max('mx', 'x')->getAggregate());
        $this->assertSame(Aggregate::Count, PivotMeasure::count()->getAggregate());

        // Comma/empty keys & invalid formats throw.
        $this->expectException(InvalidArgumentException::class);
        PivotMeasure::make('bad,key');
    }

    public function test_pivot_dimension_rejects_comma_and_measure_rejects_invalid_format(): void
    {
        try {
            PivotDimension::make('a,b');
            $this->fail('Expected InvalidArgumentException for comma in PivotDimension key.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        PivotMeasure::make('m')->format('currency');
    }

    public function test_pivot_view_schema_caps_validation_and_ai_metadata(): void
    {
        $view = PivotView::make()
            ->dimensions([
                PivotDimension::make('region', 'Region'),
                PivotDimension::make('status', 'Status'),
                PivotDimension::make('secret_note', 'Secret'),
                PivotDimension::make('masked_ssn', 'SSN'),
                PivotDimension::make('admin_dim', 'Admin Dim')->authorize(false),
            ])
            ->columnDimensions([
                PivotDimension::date('ordered_at', 'Month', DateBucket::Month, 'ordered_month'),
            ])
            ->defaultRows(['region', 'admin_dim'])
            ->defaultColumns(['ordered_month', 'region'])
            ->measures([
                PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')->format('money')->currency('USD'),
                PivotMeasure::count('orders', null, 'Orders'),
                PivotMeasure::sum('secret_total', 'secret_amount', 'Secret Total'),
                PivotMeasure::sum('tainted_formula', 'risk_score', 'Risk'),
            ])
            ->defaultMeasures(['revenue'])
            ->allowCalculations([PivotCalculation::Value, PivotCalculation::PercentOfRow])
            ->defaultCalculation(PivotCalculation::PercentOfGrandTotal)
            ->maxRowDimensions(99)
            ->maxColumnDimensions(99)
            ->maxMeasures(99)
            ->maxRows(99999)
            ->maxColumns(99999)
            ->maxCells(999999);

        $this->assertSame('pivot', $view->key());
        $this->assertSame('Pivot', $view->label());
        $this->assertSame('tabula:view-pivot', $view->component());
        $this->assertSame('pivot', $view->icon());
        $this->assertSame('pivot', $view->viewType());
        $this->assertFalse($view->allowsInEmbeds());

        // Caps clamp against config/tabula.php hard ceilings.
        $this->assertSame(3, $view->getEffectiveMaxRowDimensions());
        $this->assertSame(2, $view->getEffectiveMaxColumnDimensions());
        $this->assertSame(6, $view->getEffectiveMaxMeasures());
        $this->assertSame(500, $view->getEffectiveMaxRows());
        $this->assertSame(100, $view->getEffectiveMaxColumns());
        $this->assertSame(25000, $view->getEffectiveMaxCells());

        // Default calculation not in allowedCalculations falls back cleanly.
        $this->assertSame(PivotCalculation::Value, $view->getDefaultCalculation());

        $table = new PivotUnitTestTable;
        $config = $table->resolveConfig();
        $request = Request::create('/orders', 'GET');
        $builder = TableBuilder::resolve($table, $config, $request);

        // Non-embed strips MaskedTextCell + unauthorized dims, keeps regular sensitive-flagged columns.
        $normalProps = $view->schemaProps($request, $table, $config, 'get', $builder);
        $normalDimKeys = array_column($normalProps['dimensions'], 'key');
        $this->assertContains('region', $normalDimKeys);
        $this->assertContains('status', $normalDimKeys);
        $this->assertContains('ordered_month', $normalDimKeys);
        $this->assertContains('secret_note', $normalDimKeys);
        $this->assertNotContains('masked_ssn', $normalDimKeys);
        $this->assertNotContains('admin_dim', $normalDimKeys);

        // Region appears in default_rows so it is stripped from default_cols to preserve disjointness.
        $this->assertSame(['region'], $normalProps['default_rows']);
        $this->assertSame(['ordered_month'], $normalProps['default_cols']);
        $this->assertSame(['revenue'], $normalProps['default_measures']);
        $this->assertSame(['value', 'pct_row'], $normalProps['allowed_calculations']);

        // Drill-through binding resolved for status (SelectFilter) & ordered_month (DateRangeFilter).
        $dimsByKey = array_column($normalProps['dimensions'], null, 'key');
        $this->assertSame(['filter_key' => 'status', 'filter_type' => 'select'], $dimsByKey['status']['drill_through']);
        $this->assertSame(['filter_key' => 'ordered_at', 'filter_type' => 'date_range', 'date_bucket' => 'month'], $dimsByKey['ordered_month']['drill_through']);
        $this->assertNull($dimsByKey['region']['drill_through']);

        // Embed mode additionally strips sensitive-flagged columns and transitively tainted FormulaColumns.
        $embedProps = $view->schemaProps($request, $table, $config, 'embed', $builder);
        $embedDimKeys = array_column($embedProps['dimensions'], 'key');
        $embedMeasureKeys = array_column($embedProps['measures'], 'key');
        $this->assertNotContains('secret_note', $embedDimKeys);
        $this->assertNotContains('masked_ssn', $embedDimKeys);
        $this->assertNotContains('secret_total', $embedMeasureKeys);
        $this->assertNotContains('tainted_formula', $embedMeasureKeys);
        $this->assertContains('revenue', $embedMeasureKeys);
        $this->assertContains('orders', $embedMeasureKeys);

        // Validation rules: valid payload passes.
        $rules = $view->viewOptionValidationRules($builder, $request);
        $this->assertTrue(Validator::make([
            'rows' => ['region', 'status'],
            'cols' => ['ordered_month'],
            'measures' => ['revenue', 'orders'],
            'calc' => 'pct_row',
            'sort_by' => 'col:2026-01:revenue',
            'sort_dir' => 'desc',
        ], $rules)->passes());

        // Overlapping rows and cols fails via DataAwareRule even when request has no query params.
        $overlapValidator = Validator::make([
            'rows' => ['region'],
            'cols' => ['region'],
        ], $rules);
        $this->assertTrue($overlapValidator->fails());
        $this->assertArrayHasKey('cols', $overlapValidator->errors()->toArray());

        // Nested view_options structure also catches overlap cleanly.
        $prefixedRules = [];
        foreach ($rules as $k => $r) {
            $prefixedRules["view_options.{$k}"] = $r;
        }
        $this->assertTrue(Validator::make([
            'view_options' => [
                'rows' => ['region'],
                'cols' => ['region'],
            ],
        ], $prefixedRules)->fails());

        // Explicit empty rows in data overrides overlapping rows on request.
        $overlapOnReq = Request::create('/orders', 'GET', ['view_options' => ['rows' => ['region']]]);
        $overrideValidator = Validator::make([
            'rows' => [],
            'cols' => ['region'],
        ], $view->viewOptionValidationRules($builder, $overlapOnReq));
        $this->assertTrue($overrideValidator->passes());

        // Invalid calc, empty measures, invalid sort_by, and duplicate dimensions fail.
        $this->assertTrue(Validator::make(['calc' => 'pct_grand_total'], $rules)->fails());
        $this->assertTrue(Validator::make(['measures' => []], $rules)->fails());
        $this->assertTrue(Validator::make(['rows' => ['region', 'region']], $rules)->fails());
        $this->assertTrue(Validator::make(['sort_by' => 'total:unknown'], $rules)->fails());
        $this->assertTrue(Validator::make(['sort_by' => "col:bad\npath:revenue"], $rules)->fails());
        $this->assertTrue(Validator::make(['sort_by' => 'col::revenue'], $rules)->fails());
        $this->assertTrue(Validator::make(['sort_dir' => 'sideways'], $rules)->fails());
        $this->assertTrue(PivotView::isValidSortBy('label', ['revenue']));
        $this->assertTrue(PivotView::isValidSortBy('total:revenue', ['revenue']));
        $this->assertTrue(PivotView::isValidSortBy('col:a:b:revenue', ['revenue']));
        $this->assertFalse(PivotView::isValidSortBy('col:a:unknown', ['revenue']));

        // AI metadata and option schema exclude sensitive/hidden entries.
        $sensitivity = [
            'sensitive_keys' => ['secret_note' => true, 'masked_ssn' => true],
            'sensitive_attributes' => ['secret_note' => true, 'secret_amount' => true],
            'excluded_columns' => ['tainted_formula' => true],
            'hidden_columns' => [],
            'visible_columns' => ['region' => 'region', 'status' => 'status', 'revenue' => 'amount_cents'],
        ];
        $aiMeta = $view->aiViewMetadata($request, $sensitivity);
        $this->assertNotContains('secret_note', array_column($aiMeta['dimensions'], 'key'));
        $this->assertNotContains('secret_total', array_column($aiMeta['measures'], 'key'));
        $this->assertNotContains('tainted_formula', array_column($aiMeta['measures'], 'key'));

        $aiOptSchema = $view->aiViewOptionSchema($builder, $request, $sensitivity);
        $this->assertNotContains('secret_note', $aiOptSchema['rows']['items']['enum']);
        $this->assertNotContains('secret_total', $aiOptSchema['measures']['items']['enum']);
        $this->assertSame(['value', 'pct_row', null], $aiOptSchema['calc']['enum']);

        // allowInEmbeds opts in explicitly.
        $view->allowInEmbeds(true);
        $this->assertTrue($view->allowsInEmbeds());

        // allowCalculations rejects empty list.
        $this->expectException(InvalidArgumentException::class);
        $view->allowCalculations([]);
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class PivotUnitTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('region'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('secret_note')->sensitive(),
            TextColumn::make('masked_ssn', 'SSN')->component(MaskedTextCell::make()),
            TextColumn::make('secret_amount')->sensitive(),
            FormulaColumn::make('risk_score', 'Risk')->expression('secret_amount * 2'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            DateRangeFilter::make('ordered_at'),
        ];
    }
}
