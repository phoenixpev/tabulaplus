<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiQueryProposalValidatorTest extends TestCase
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
                $config
                    ->allowMultiSort(true, maxColumns: 2)
                    ->perPageOptions([10, 25, 50])
                    ->guardrails(static fn ($g) => $g->maxFilterCount(2)->maxSearchTerms(3));
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number'])->maxLength(80);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make())->sortable(),
                    TextColumn::make('notes'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                    BooleanFilter::make('is_priority'),
                    SelectFilter::make('hidden_filter')->options(['x' => 'X'])->visible(false),
                    SelectFilter::make('excluded_filter')->options(['y' => 'Y']),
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

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                ];
            }
        };
    }

    public function test_validates_partial_proposal_drops_injected_and_invalid_fields_and_builds_frozen_chips(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->excludeFilters(['excluded_filter']);
        $request = Request::create('/orders/ai/query', 'POST');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $driverResponse = new AiQueryDriverResponse(
            proposedState: [
                'search' => 'ORD-100',
                'sql' => 'DROP TABLE orders;',
                '__proto__' => ['polluted' => true],
                'filters' => [
                    'status' => 'paid',
                    '__proto__' => 'bad',
                    'hidden_filter' => 'x',
                    'excluded_filter' => 'y',
                    'nonexistent' => 'foo',
                    'currency' => 'INVALID_CURRENCY',
                    'qb' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'internal_secret', 'operator' => 'equals', 'value' => '123'],
                        ],
                    ],
                ],
                'sort' => [
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                    ['column' => 'notes', 'direction' => 'asc'],
                    ['column' => 'internal_secret', 'direction' => 'asc'],
                ],
                'tab' => 'paid',
                'group_by' => 'status',
            ],
            explanation: 'Filtered paid orders matching ORD-100.',
            confidence: 1.5,
            ambiguities: ['Currency was unclear'],
        );

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: $driverResponse,
            currentState: ['filters' => ['is_priority' => true]],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame(1.0, $proposal->confidence);
        $this->assertSame('ORD-100', $proposal->validatedState->search);
        $activeFilters = array_filter(
            $proposal->validatedState->filters,
            static fn (mixed $v): bool => $v !== null && $v !== [],
        );
        $this->assertSame(['status' => 'paid', 'is_priority' => true], $activeFilters);
        $this->assertNull($proposal->validatedState->filters['currency']);
        $this->assertSame('paid', $proposal->validatedState->tab);
        $this->assertSame('status', $proposal->validatedState->groupBy);
        $this->assertCount(1, $proposal->validatedState->sort);
        $this->assertSame('amount_cents', $proposal->validatedState->sort[0]->column);
        $this->assertSame('desc', $proposal->validatedState->sort[0]->direction);

        foreach (['sql', '__proto__', 'filters.__proto__', 'filters.hidden_filter', 'filters.excluded_filter', 'filters.nonexistent', 'filters.currency', 'filters.qb', 'sort.notes', 'sort.internal_secret'] as $dropped) {
            $this->assertContains($dropped, $proposal->droppedFields);
        }

        $chipIds = array_map(
            static fn (array $chip): string => "{$chip['type']}:{$chip['key']}",
            $proposal->appliedChips,
        );
        $this->assertSame(['search:search', 'filter:status', 'sort:amount_cents', 'tab:paid', 'group_by:status'], $chipIds);
    }

    public function test_enforces_guardrails_and_throws_empty_proposal_when_zero_valid_changes_remain(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // maxFilterCount = 2 -> 3rd filter is dropped cleanly while 2 survive.
        $capped = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [
                    'filters' => [
                        'status' => 'paid',
                        'currency' => 'USD',
                        'is_priority' => true,
                    ],
                ],
                explanation: 'Three filters',
            ),
            currentState: [],
            mergeMode: 'replace',
            request: $request,
        );

        $activeCapped = array_filter(
            $capped->validatedState->filters,
            static fn (mixed $v): bool => $v !== null && $v !== [],
        );
        $this->assertSame(['status' => 'paid', 'currency' => 'USD'], $activeCapped);
        $this->assertNull($capped->validatedState->filters['is_priority']);
        $this->assertContains('filters.is_priority', $capped->droppedFields);

        // maxSearchTerms = 3 -> 4 words fails guardrail and leaves 0 valid changes -> 422 AiProposalException.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [
                        'search' => 'one two three four',
                        'tab' => 'forbidden_tab',
                    ],
                    explanation: 'Too many terms',
                    ambiguities: ['Ambiguous query'],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException::emptyProposal().');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertSame(['Ambiguous query'], $e->ambiguities);
            $this->assertContains('tab', $e->droppedFields);
            $this->assertContains('search', $e->droppedFields);
        }
    }

    public function test_replace_mode_resets_unspecified_filters_while_merge_preserves_them(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $response = new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Only paid',
        );

        $replaced = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: $response,
            currentState: ['search' => 'old-search', 'filters' => ['currency' => 'USD']],
            mergeMode: 'replace',
            request: $request,
        );

        $this->assertSame('', $replaced->validatedState->search);
        $activeReplaced = array_filter(
            $replaced->validatedState->filters,
            static fn (mixed $v): bool => $v !== null && $v !== [],
        );
        $this->assertSame(['status' => 'paid'], $activeReplaced);
        $this->assertNull($replaced->validatedState->filters['currency']);

        // Date window patch fields validate and emit frozen date_window:date_window chip key.
        $dateProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [
                    'date_start' => '2026-01-01',
                    'date_end' => '2026-01-31',
                    'date_period' => 'MONTH',
                ],
                explanation: 'January 2026',
            ),
            currentState: [],
            mergeMode: 'replace',
            request: $request,
        );

        $this->assertSame('2026-01-01', $dateProposal->validatedState->dateStart);
        $this->assertSame('2026-01-31', $dateProposal->validatedState->dateEnd);
        $this->assertSame('month', $dateProposal->validatedState->datePeriod);
        $dateChipIds = array_map(
            static fn (array $chip): string => "{$chip['type']}:{$chip['key']}",
            $dateProposal->appliedChips,
        );
        $this->assertSame(['date_window:date_window'], $dateChipIds);
    }

    public function test_compound_query_and_row_pinning_survive_when_query_patch_collapses_or_combines(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowRowPinning()
                    ->perPageOptions([10, 25, 50])
                    ->ai(AiConfig::make()->query(true)->pinRows(true, maxRows: 5));
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // If proposed_state has only a failing date_start while row_pinning is valid, row_pinning survives!
        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['date_start' => 'not-a-valid-date'],
                explanation: 'Pin pending orders.',
                proposedRowPinning: [
                    'position' => 'top',
                    'limit' => 3,
                    'filter_state' => ['status' => 'pending'],
                ],
            ),
            currentState: ['filters' => ['status' => 'paid']],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->patch);
        $this->assertContains('date_start', $proposal->droppedFields);
        $this->assertNotNull($proposal->rowPinRule);
        $this->assertSame(3, $proposal->rowPinRule->limit);
    }
}
