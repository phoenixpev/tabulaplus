<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiChartProposalValidator;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiChartProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function makeTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->guardrails(static fn ($g) => $g->maxSearchTerms(2));
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status'),
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                    DateColumn::make('ordered_at', 'Ordered At'),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('excluded_col'),
                    TextColumn::make('hidden_col')->visible(false),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                ];
            }
        };
    }

    public function test_validates_chart_only_proposal_pie_normalization_and_deterministic_key(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->chartComposer(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Pie chart of revenue by status.',
                chartProposal: [
                    'chart_type' => 'PIE',
                    'title' => "Revenue\x00 by Status",
                    'x_column' => 'status',
                    'aggregate' => 'sum',
                    'metric_column' => 'amount_cents',
                    'series_column' => 'currency', // ignored on donut
                    'limit' => 999,
                ],
            ),
            currentState: ['filters' => ['status' => 'paid']],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertNotNull($proposal->chartProposal);
        $this->assertSame([], $proposal->patch);
        $this->assertSame(['status' => 'paid'], $proposal->validatedState->filters);

        $cp = $proposal->chartProposal;
        $this->assertStringStartsWith('ai_chart_', $cp->key);
        $this->assertSame(ChartType::Donut, $cp->chartType);
        $this->assertTrue($cp->pieStyle);
        $this->assertSame('Revenue by Status', $cp->title);
        $this->assertSame('status', $cp->xColumn);
        $this->assertNull($cp->dateBucket);
        $this->assertSame(Aggregate::Sum, $cp->aggregate);
        $this->assertSame('amount_cents', $cp->metricColumn);
        $this->assertNull($cp->seriesColumn);
        $this->assertSame(25, $cp->limit);
        $this->assertTrue($cp->includeOther);
        $this->assertSame('desc', $cp->sortDirection);
        $this->assertSame('status', $cp->matchedRowGroupKey);

        $this->assertContains('chart_proposal.series_column', $proposal->droppedFields);
        $this->assertSame('chart', $proposal->appliedChips[0]['type']);
        $this->assertSame($cp->key, $proposal->appliedChips[0]['key']);
        $this->assertSame('Pie — Sum of Revenue by Status', $proposal->appliedChips[0]['value_label']);
    }

    public function test_enforces_date_bucket_non_numeric_rejection_include_other_guards_and_prototype_pollution(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->query(true)
            ->chartComposer(true)
            ->chartTypes([ChartType::Bar, ChartType::Line])
            ->maxChartBuckets(10)
            ->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $chartValidator = new AiChartProposalValidator;

        // 1. Disallowed chart type ('donut' when only bar/line enabled) -> rejected.
        $dropped = [];
        $ambiguities = [];
        $this->assertNull($chartValidator->validate($schema, [
            'chart_type' => 'donut',
            'x_column' => 'status',
            'aggregate' => 'count',
        ], $dropped, $ambiguities));
        $this->assertContains('chart_proposal.chart_type', $dropped);

        // 2. Non-count aggregate with null or non-numeric metric -> rejected without downgrading to count.
        foreach ([null, 'status', 'internal_secret', 'excluded_col', 'hidden_col'] as $badMetric) {
            $dropped = [];
            $ambiguities = [];
            $this->assertNull($chartValidator->validate($schema, [
                'chart_type' => 'bar',
                'x_column' => 'status',
                'aggregate' => 'avg',
                'metric_column' => $badMetric,
            ], $dropped, $ambiguities));
            $this->assertContains('chart_proposal.metric_column', $dropped);
        }

        // 3. Date dimension without date_bucket defaults to Month + forces asc + include_other=false.
        $dropped = [];
        $ambiguities = [];
        $dateChart = $chartValidator->validate($schema, [
            'chart_type' => 'line',
            'title' => '',
            'x_column' => 'ordered_at',
            'aggregate' => 'count',
            'include_other' => true,
            'sort_direction' => 'desc',
            '__proto__' => ['polluted' => true],
            'constructor' => 'bad',
            'raw_sql' => 'SELECT 1',
        ], $dropped, $ambiguities);

        $this->assertNotNull($dateChart);
        $this->assertSame(DateBucket::Month, $dateChart->dateBucket);
        $this->assertSame('asc', $dateChart->sortDirection);
        $this->assertFalse($dateChart->includeOther);
        $this->assertSame('Count by Ordered At', $dateChart->title);
        $this->assertContains('chart_proposal.__proto__', $dropped);
        $this->assertContains('chart_proposal.constructor', $dropped);
        $this->assertContains('chart_proposal.raw_sql', $dropped);
        $this->assertNotEmpty($ambiguities);

        // 4. Categorical AVG forces include_other = false; series_column === x_column degrades to 1D.
        $dropped = [];
        $ambiguities = [];
        $avgChart = $chartValidator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'status',
            'date_bucket' => 'month', // stripped for non-date
            'aggregate' => 'avg',
            'metric_column' => 'amount_cents',
            'series_column' => 'status', // same as x_column -> stripped
            'include_other' => true,
            'limit' => 50,
        ], $dropped, $ambiguities);

        $this->assertNotNull($avgChart);
        $this->assertNull($avgChart->dateBucket);
        $this->assertNull($avgChart->seriesColumn);
        $this->assertFalse($avgChart->includeOther);
        $this->assertSame(10, $avgChart->limit);
        $this->assertContains('chart_proposal.date_bucket', $dropped);
        $this->assertContains('chart_proposal.series_column', $dropped);

        // 5. Valid 2D series chart forces include_other = false.
        $dropped = [];
        $ambiguities = [];
        $seriesChart = $chartValidator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'status',
            'aggregate' => 'sum',
            'metric_column' => 'amount_cents',
            'series_column' => 'currency',
            'include_other' => true,
        ], $dropped, $ambiguities);

        $this->assertNotNull($seriesChart);
        $this->assertSame('currency', $seriesChart->seriesColumn);
        $this->assertFalse($seriesChart->includeOther);
    }

    public function test_combined_proposal_degrades_gracefully_when_patch_fails_and_strips_when_disabled(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $request = Request::create('/orders/ai/query', 'POST');

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Enabled: failing search patch drops search but keeps valid chart_proposal.
        $enabledAi = AiConfig::make()->query(true)->chartComposer(true);
        $enabledSchema = (new AiSchemaSanitizer)->buildSchema($table, $config, $enabledAi, $request);

        $degraded = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $enabledAi,
            schema: $enabledSchema,
            response: new AiQueryDriverResponse(
                proposedState: ['search' => 'one two three'], // exceeds maxSearchTerms=2
                explanation: 'Chart with invalid search',
                chartProposal: [
                    'chart_type' => 'bar',
                    'title' => 'Orders by Status',
                    'x_column' => 'status',
                    'aggregate' => 'count',
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $degraded->patch);
        $this->assertNotNull($degraded->chartProposal);
        $this->assertContains('search', $degraded->droppedFields);

        // Disabled: driver emitting chart_proposal with empty patch throws 422 emptyProposal with 'chart_proposal' in droppedFields.
        $disabledAi = AiConfig::make()->query(true)->chartComposer(false);
        $disabledSchema = (new AiSchemaSanitizer)->buildSchema($table, $config, $disabledAi, $request);

        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $disabledAi,
                schema: $disabledSchema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Unexpected chart',
                    chartProposal: [
                        'chart_type' => 'bar',
                        'title' => 'Orders by Status',
                        'x_column' => 'status',
                        'aggregate' => 'count',
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException::emptyProposal when chartComposer is disabled.');
        } catch (AiProposalException $e) {
            $this->assertContains('chart_proposal', $e->droppedFields);
        }
    }
}
