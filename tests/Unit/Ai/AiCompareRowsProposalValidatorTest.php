<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\CompareRowsAction;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\DatePreset;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiCompareRowsProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function makeTable(bool $withSearch = true): AbstractTable
    {
        return new class($withSearch) extends AbstractTable
        {
            public function __construct(private readonly bool $withSearch) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowMultiSort(true, maxColumns: 2)
                    ->guardrails(static fn ($g) => $g->maxFilterCount(2)->maxSearchTerms(3));
            }

            public function search(): ?SearchConfig
            {
                return $this->withSearch
                    ? SearchConfig::make()->columns(['order_number', 'notes'])->maxLength(60)
                    : null;
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
                    TextColumn::make('status', 'Status')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make())->sortable(),
                    TextColumn::make('hidden_col')->visible(false)->sortable(),
                    TextColumn::make('excluded_col'),
                    TextColumn::make('notes'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                    DateRangeFilter::make('ordered_at')->withPresets([DatePreset::Last30Days]),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
                        RuleField::text('internal_secret'),
                    ]),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid'),
                    TableTab::make('forbidden_tab', 'Forbidden')->authorize(false),
                ];
            }

            public function filterPresets(): array
            {
                return [
                    FilterPreset::make('high_value', 'High Value', ['status' => 'paid']),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    CompareRowsAction::make()
                        ->minRows(2)
                        ->maxRows(4)
                        ->columns(['order_number', 'status', 'amount_cents', 'internal_secret', 'hidden_col', 'excluded_col']),
                ];
            }
        };
    }

    public function test_drops_compare_rows_when_capability_is_disabled(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->compareRows(false);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request, queryEnabled: true, compareSettings: null);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Paid orders.',
                proposedCompareRows: ['filter_state' => ['status' => 'paid'], 'limit' => 3],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            compareSettings: null,
        );

        $this->assertNull($proposal->compareRowsRule);
        $this->assertContains('compare_rows', $proposal->droppedFields);
    }

    public function test_sanitizes_prototype_pollution_masked_focus_columns_and_clamps_limit(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->compareRows(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');

        $settings = (new AiCompareRowsSettingsResolver)->resolve($table, $config, $request);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request, queryEnabled: true, compareSettings: $settings);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Compare the largest paid orders.',
                proposedCompareRows: [
                    '__proto__' => ['polluted' => true],
                    'constructor' => 'bad',
                    'prototype' => 'bad',
                    'sql' => 'SELECT * FROM orders',
                    'filter_state' => [
                        'status' => 'paid',
                        '__proto__' => 'bad',
                        'qb' => [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'internal_secret', 'operator' => 'equals', 'value' => 'secret'],
                            ],
                        ],
                    ],
                    'sort' => [
                        ['column' => 'amount_cents', 'direction' => 'desc'],
                        ['column' => 'internal_secret', 'direction' => 'asc'],
                    ],
                    'tab' => 'paid',
                    'filter_presets' => ['high_value', 'missing_preset'],
                    'date_period' => 'invalid_period',
                    'limit' => 20,
                    'highlight_differences_only' => true,
                    'focus_columns' => ['amount_cents', 'internal_secret', 'hidden_col', 'excluded_col', 'notes'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            compareSettings: $settings,
        );

        $rule = $proposal->compareRowsRule;
        $this->assertNotNull($rule);
        $this->assertSame(['status' => 'paid'], $rule->filterState);
        $this->assertSame([['column' => 'amount_cents', 'direction' => 'desc']], $rule->sort);
        $this->assertSame('paid', $rule->tab);
        $this->assertSame(['high_value'], $rule->filterPresets);
        $this->assertSame(4, $rule->limit);
        $this->assertSame(20, $rule->requestedLimit);
        $this->assertTrue($rule->clamped);
        $this->assertTrue($rule->highlightDifferencesOnly);
        $this->assertSame(['amount_cents'], $rule->focusColumns);

        foreach ([
            'compare_rows.__proto__',
            'compare_rows.constructor',
            'compare_rows.prototype',
            'compare_rows.sql',
            'compare_rows.filter_state.__proto__',
            'compare_rows.filter_state.qb',
            'compare_rows.sort.internal_secret',
            'compare_rows.filter_presets.missing_preset',
            'compare_rows.date_period',
            'compare_rows.focus_columns.internal_secret',
            'compare_rows.focus_columns.hidden_col',
            'compare_rows.focus_columns.excluded_col',
            'compare_rows.focus_columns.notes',
        ] as $expectedDrop) {
            $this->assertContains($expectedDrop, $proposal->droppedFields);
        }

        $this->assertNotEmpty($proposal->ambiguities);
    }

    public function test_enforces_min_clamp_search_terms_dedup_promotion_and_compare_only_gate(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(false)->compareRows(true);
        $request = Request::create('/orders/ai/query', 'POST');

        $settings = (new AiCompareRowsSettingsResolver)->resolve($table, $config, $request);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request, queryEnabled: false, compareSettings: $settings);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Multi-term named comparison: deduplicates case-insensitively, truncates > maxRows (4), strips control bytes,
        // clamps limit=1 up to 2, and drops proposed_state changes when queryEnabled=false.
        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Compare specified orders.',
                proposedCompareRows: [
                    'search_terms' => ["ORD-1\x00", 'ord-1', 'ORD-2', 'ORD-3', 'ORD-4', 'ORD-5'],
                    'limit' => 1,
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            compareSettings: $settings,
        );

        $this->assertSame([], $proposal->patch);
        $this->assertContains('proposed_state', $proposal->droppedFields);
        $this->assertNotNull($proposal->compareRowsRule);
        $this->assertSame(['ORD-1', 'ORD-2', 'ORD-3', 'ORD-4'], $proposal->compareRowsRule->searchTerms);
        $this->assertSame(2, $proposal->compareRowsRule->limit);
        $this->assertTrue($proposal->compareRowsRule->clamped);
        $this->assertContains('compare_rows.search_terms', $proposal->droppedFields);

        // Single-item search_terms promotes cleanly into regular `search`.
        $promoted = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Compare top matches for ORD-1.',
                proposedCompareRows: [
                    'search_terms' => ['ORD-1', 'ord-1'],
                    'limit' => 2,
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            compareSettings: $settings,
        );

        $this->assertSame([], $promoted->compareRowsRule?->searchTerms);
        $this->assertSame('ORD-1', $promoted->compareRowsRule?->search);

        // Unfiltered prompt (e.g. "Compare first 3 rows") with zero criteria succeeds and emits limit chip.
        $unfiltered = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Compare 3 rows.',
                proposedCompareRows: ['limit' => 3],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            compareSettings: $settings,
        );

        $this->assertSame('limit', $unfiltered->compareRowsRule?->ruleChips[0]['type']);
        $this->assertSame('3', $unfiltered->compareRowsRule?->ruleChips[0]['value_label']);
    }

    public function test_drops_search_when_search_disabled_and_throws_empty_when_all_criteria_invalid(): void
    {
        $table = $this->makeTable(withSearch: false);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(false)->compareRows(true);
        $request = Request::create('/orders/ai/query', 'POST');

        $settings = (new AiCompareRowsSettingsResolver)->resolve($table, $config, $request);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request, queryEnabled: false, compareSettings: $settings);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $this->expectException(AiProposalException::class);

        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Invalid compare.',
                    proposedCompareRows: [
                        'search_terms' => ['ORD-1', 'ORD-2'],
                        'tab' => 'forbidden_tab',
                        'filter_state' => ['status' => 'bogus'],
                        'limit' => 2,
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
                compareSettings: $settings,
            );
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('compare_rows.search_terms', $e->droppedFields);
            $this->assertContains('compare_rows.tab', $e->droppedFields);
            $this->assertContains('compare_rows.filter_state.status', $e->droppedFields);

            throw $e;
        }
    }
}
