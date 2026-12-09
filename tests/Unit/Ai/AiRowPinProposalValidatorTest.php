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
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiRowPinProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function makeTable(bool $allowRowPinning = true, bool $query = true, bool $pinRows = true, int $maxRows = 10): AbstractTable
    {
        return new class($allowRowPinning, $query, $pinRows, $maxRows) extends AbstractTable
        {
            public function __construct(
                private readonly bool $allowRowPinning,
                private readonly bool $query,
                private readonly bool $pinRows,
                private readonly int $maxRows,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowRowPinning($this->allowRowPinning)
                    ->perPageOptions([10, 25, 50])
                    ->guardrails(static fn ($g) => $g->maxFilterCount(2)->maxSearchTerms(3))
                    ->ai(
                        AiConfig::make()
                            ->query($this->query)
                            ->pinRows($this->pinRows, maxRows: $this->maxRows)
                            ->excludeFilters(['excluded_filter']),
                    );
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
                    NumberRangeFilter::make('amount_cents')->min(0)->max(1000000),
                    SelectFilter::make('hidden_filter')->options(['x' => 'X'])->visible(false),
                    SelectFilter::make('excluded_filter')->options(['y' => 'Y']),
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
                    RowGroup::make('status', 'Status')->default(),
                ];
            }
        };
    }

    public function test_drops_row_pinning_when_disabled_on_table_or_ai_config(): void
    {
        $request = Request::create('/orders/ai/query', 'POST');
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);
        $sanitizer = new AiSchemaSanitizer;

        foreach ([
            $this->makeTable(allowRowPinning: false, query: true, pinRows: true),
            $this->makeTable(allowRowPinning: true, query: true, pinRows: false),
        ] as $table) {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();
            $this->assertNotNull($aiConfig);
            $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);

            // Survives when proposed_state is valid, stripping rogue row_pinning.
            $proposal = $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: ['filters' => ['status' => 'paid']],
                    explanation: 'Paid orders.',
                    proposedRowPinning: [
                        'position' => 'top',
                        'limit' => 5,
                        'filter_state' => ['status' => 'paid'],
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );

            $this->assertNull($proposal->rowPinRule);
            $this->assertContains('row_pinning', $proposal->droppedFields);

            // Throws emptyProposal when no proposed_state survives either.
            try {
                $validator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    response: new AiQueryDriverResponse(
                        proposedState: [],
                        explanation: 'Only pinning.',
                        proposedRowPinning: [
                            'position' => 'top',
                            'limit' => 5,
                            'filter_state' => ['status' => 'paid'],
                        ],
                    ),
                    currentState: [],
                    mergeMode: 'merge',
                    request: $request,
                );
                $this->fail('Expected AiProposalException::emptyProposal().');
            } catch (AiProposalException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertSame('ai_proposal_empty', $e->errorCode);
                $this->assertContains('row_pinning', $e->droppedFields);
            }
        }
    }

    public function test_enforces_hard_max_pin_rows_clamps_limit_and_works_with_non_per_page_option_limits(): void
    {
        $clampedConfig = AiConfig::make()->pinRows(true, maxRows: 100);
        $this->assertSame(AiConfig::HARD_MAX_PIN_ROWS, $clampedConfig->getMaxPinRows());
        $this->assertSame(25, AiConfig::HARD_MAX_PIN_ROWS);

        $table = $this->makeTable(allowRowPinning: true, query: true, pinRows: true, maxRows: 10);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Limit 500 > maxRows 10 -> clamped to 10 with ambiguity.
        $capped = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Pin top 500 paid orders.',
                proposedRowPinning: [
                    'unpin' => false,
                    'position' => 'BOTTOM',
                    'limit' => 500,
                    'filter_state' => ['status' => 'paid'],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertNotNull($capped->rowPinRule);
        $this->assertFalse($capped->rowPinRule->unpin);
        $this->assertSame('bottom', $capped->rowPinRule->position);
        $this->assertSame(10, $capped->rowPinRule->limit);
        $this->assertSame(500, $capped->rowPinRule->requestedLimit);
        $this->assertTrue($capped->rowPinRule->clamped);
        $this->assertNull($capped->rowPinRule->validatedQueryState->groupBy);
        $this->assertContains('Row limit was capped from 500 to the table maximum of 10.', $capped->ambiguities);

        $cachedArray = $capped->toCacheArray();
        $this->assertArrayHasKey('row_pin_rule', $cachedArray);
        $this->assertArrayNotHasKey('row_pinning', $cachedArray);
        $this->assertArrayNotHasKey('rows', $cachedArray);

        // Limit 5 (not in perPageOptions [10, 25, 50]) validates cleanly without failing TableRequestValidator!
        $limitFive = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Pin top 5 unpaid orders.',
                proposedRowPinning: [
                    'position' => 'top',
                    'limit' => 5,
                    'filter_state' => ['status' => 'pending'],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertNotNull($limitFive->rowPinRule);
        $this->assertSame(5, $limitFive->rowPinRule->limit);
        $this->assertSame(5, $limitFive->rowPinRule->validatedQueryState->perPage);
        $this->assertFalse($limitFive->rowPinRule->clamped);
        $chipIds = array_map(
            static fn (array $chip): string => "{$chip['type']}:{$chip['key']}",
            $limitFive->rowPinRule->ruleChips,
        );
        $this->assertSame(['filter:status', 'sort:amount_cents', 'limit:limit'], $chipIds);
    }

    public function test_strips_prototype_pollution_and_invalid_criteria_via_table_request_validator(): void
    {
        $table = $this->makeTable(allowRowPinning: true, query: true, pinRows: true, maxRows: 10);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Prototype pollution inside row_pinning rejects row_pinning completely.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Malicious payload',
                    proposedRowPinning: [
                        'position' => 'top',
                        'limit' => 3,
                        'filter_state' => [
                            'status' => 'paid',
                            '__proto__' => ['polluted' => true],
                        ],
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException for prototype pollution inside row_pinning.');
        } catch (AiProposalException $e) {
            $this->assertContains('row_pinning', $e->droppedFields);
        }

        // Invalid filters/sorts/unknown keys are stripped individually while valid siblings survive.
        $partial = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Pin partial valid rule.',
                proposedRowPinning: [
                    'position' => 'sideways',
                    'limit' => 4,
                    'unknown_key' => 'evil',
                    'filter_state' => [
                        'status' => 'paid',
                        'currency' => 'INVALID_OPTION',
                        'hidden_filter' => 'x',
                        'excluded_filter' => 'y',
                        'internal_secret' => 's',
                        'amount_cents' => ['min' => 100, 'max' => 5000],
                        'is_priority' => true,
                    ],
                    'sort' => [
                        ['column' => 'amount_cents', 'direction' => 'desc'],
                        ['column' => 'notes', 'direction' => 'asc'],
                        ['column' => 'internal_secret', 'direction' => 'asc'],
                    ],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertNotNull($partial->rowPinRule);
        $this->assertSame('top', $partial->rowPinRule->position);
        $this->assertContains('row_pinning.position', $partial->droppedFields);
        $this->assertContains('row_pinning.unknown_key', $partial->droppedFields);
        $this->assertContains('row_pinning.filter_state.currency', $partial->droppedFields);
        $this->assertContains('row_pinning.filter_state.hidden_filter', $partial->droppedFields);
        $this->assertContains('row_pinning.filter_state.excluded_filter', $partial->droppedFields);
        $this->assertContains('row_pinning.filter_state.internal_secret', $partial->droppedFields);
        $this->assertContains('row_pinning.sort.notes', $partial->droppedFields);
        $this->assertContains('row_pinning.sort.internal_secret', $partial->droppedFields);

        // maxFilterCount = 2 -> 3rd valid filter (is_priority) is dropped while status + amount_cents survive.
        $this->assertContains('row_pinning.filter_state.is_priority', $partial->droppedFields);
        $this->assertSame([
            'status' => 'paid',
            'amount_cents' => ['min' => 100, 'max' => 5000],
        ], $partial->rowPinRule->rulePatch['filter_state']);
    }

    public function test_unpin_rules_and_pin_only_query_disabled_behavior(): void
    {
        $table = $this->makeTable(allowRowPinning: true, query: false, pinRows: true, maxRows: 5);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Pin-only table drops proposed_state changes and keeps valid row_pinning.
        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid'], 'search' => 'ORD-1'],
                explanation: 'Unpin bottom pinned rows.',
                proposedRowPinning: [
                    'unpin' => true,
                    'position' => 'bottom',
                ],
            ),
            currentState: ['filters' => ['currency' => 'USD']],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->patch);
        $this->assertSame([], $proposal->appliedChips);
        $this->assertContains('filters', $proposal->droppedFields);
        $this->assertContains('search', $proposal->droppedFields);
        $this->assertSame('USD', $proposal->validatedState->filters['currency']);
        $this->assertNotNull($proposal->rowPinRule);
        $this->assertTrue($proposal->rowPinRule->unpin);
        $this->assertTrue($proposal->rowPinRule->unpinAll);
        $this->assertSame('bottom', $proposal->rowPinRule->position);

        // Empty criteria on unpin: false drops row_pinning -> 422 emptyProposal.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Empty pin rule.',
                    proposedRowPinning: [
                        'unpin' => false,
                        'position' => 'top',
                        'limit' => 5,
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException when pin rule has zero criteria.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('row_pinning', $e->droppedFields);
        }

        // Unpin with unpin_all: false whose ONLY criterion was rejected drops row_pinning rather than widening to unpin_all.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Unpin secret col.',
                    proposedRowPinning: [
                        'unpin' => true,
                        'unpin_all' => false,
                        'filter_state' => ['internal_secret' => 'abc'],
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException when filtered unpin has zero valid criteria.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('row_pinning', $e->droppedFields);
        }
    }
}
