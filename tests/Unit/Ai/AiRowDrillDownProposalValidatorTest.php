<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiRowDrillDownProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiRowDrillDownProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function makeTable(bool $withExpandable = true): AbstractTable
    {
        return new class($withExpandable) extends AbstractTable
        {
            public function __construct(private readonly bool $withExpandable) {}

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
                return SearchConfig::make()->columns(['order_number'])->maxLength(80);
            }

            public function rowComponent(): ?ExpandableRow
            {
                return $this->withExpandable ? ExpandableRow::make() : null;
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make())->sortable(),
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
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid'),
                ];
            }
        };
    }

    public function test_drops_row_drill_down_when_capability_disabled(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->rowDrillDown(false);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        $dropped = [];
        $ambiguities = [];

        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'search' => 'ORD-100',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );

        $this->assertNull($rule);
        $this->assertContains('row_drill_down', $dropped);
    }

    public function test_strips_prototype_pollution_unknown_keys_and_enforces_action_auto_gating(): void
    {
        $table = $this->makeTable(withExpandable: true);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownLinkBus(false)
            ->rowDrillDownDetailTabs(['overview' => 'Overview', 'billing' => 'Billing & Payment'])
            ->rowDrillDownSubTables(['line_items' => 'Order Line Items'])
            ->excludeFilters(['excluded_filter']);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        $dropped = [];
        $ambiguities = [];

        // action: 'both' downgrades cleanly to 'open_detail' when link bus is disabled.
        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'both',
                '__proto__' => ['polluted' => true],
                'constructor' => 'evil',
                'prototype' => 'evil',
                'unknown_key' => 'abc',
                'detail_tab' => 'Billing & Payment', // matches label case-insensitively
                'sub_table_key' => 'line_items',
                'target_linked_tables' => ['invoices'],
                'filter_state' => [
                    'status' => 'pending',
                    '__proto__' => 'bad',
                    'hidden_filter' => 'x',
                    'excluded_filter' => 'y',
                    'currency' => 'INVALID',
                ],
                'sort' => [
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                    ['column' => 'internal_secret', 'direction' => 'asc'],
                ],
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );

        $this->assertNotNull($rule);
        $this->assertSame('open_detail', $rule->action);
        $this->assertSame('billing', $rule->detailTab);
        $this->assertSame('line_items', $rule->subTableKey);
        $this->assertSame([], $rule->targetLinkedTables);
        $this->assertSame(['status' => 'pending'], $rule->rulePatch['filters']);
        $this->assertSame([['column' => 'amount_cents', 'direction' => 'desc']], $rule->rulePatch['sort']);
        $this->assertNotEmpty($ambiguities);

        foreach ([
            'row_drill_down.__proto__',
            'row_drill_down.constructor',
            'row_drill_down.prototype',
            'row_drill_down.unknown_key',
            'row_drill_down.action_downgraded',
            'row_drill_down.target_linked_tables',
            'row_drill_down.filter_state.__proto__',
            'row_drill_down.filter_state.hidden_filter',
            'row_drill_down.filter_state.excluded_filter',
            'row_drill_down.filter_state.currency',
            'row_drill_down.sort.internal_secret',
        ] as $expectedDrop) {
            $this->assertContains($expectedDrop, $dropped);
        }

        $chipIds = array_map(
            static fn (array $chip): string => "{$chip['type']}:{$chip['key']}:{$chip['value_label']}",
            $rule->ruleChips,
        );
        $this->assertSame([
            'filter:status:Pending',
            'sort:amount_cents:Desc',
        ], $chipIds);

        // focus_link_bus is rejected when link bus is disabled.
        $dropped2 = [];
        $ambiguities2 = [];
        $rejected = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'focus_link_bus',
                'search' => 'ORD-100',
            ],
            request: $request,
            droppedFields: $dropped2,
            ambiguities: $ambiguities2,
        );

        $this->assertNull($rejected);
        $this->assertContains('row_drill_down.action', $dropped2);
    }

    public function test_enforces_link_bus_only_table_allowlists_and_non_empty_target_guard(): void
    {
        $table = $this->makeTable(withExpandable: false);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownLinkBus(['invoices' => 'Invoices', 'payments' => 'Payments']);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);

        $dropped = [];
        $ambiguities = [];
        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'both', // downgrades to focus_link_bus
                'detail_tab' => 'overview', // dropped because open_detail not enabled
                'sub_table_key' => 'line_items', // dropped because open_detail not enabled
                'target_linked_tables' => ['invoices', 'unauthorized_table'],
                'search' => 'Acme',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );

        $this->assertNotNull($rule);
        $this->assertSame('focus_link_bus', $rule->action);
        $this->assertNull($rule->detailTab);
        $this->assertNull($rule->subTableKey);
        $this->assertSame(['invoices'], $rule->targetLinkedTables);
        $this->assertContains('row_drill_down.detail_tab', $dropped);
        $this->assertContains('row_drill_down.sub_table_key', $dropped);
        $this->assertContains('row_drill_down.target_linked_tables.unauthorized_table', $dropped);

        // Non-empty target guard: search exceeding maxSearchTerms (3) fails validation -> rule dropped!
        $droppedEmpty = [];
        $ambiguitiesEmpty = [];
        $emptyRule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'focus_link_bus',
                'search' => 'one two three four',
            ],
            request: $request,
            droppedFields: $droppedEmpty,
            ambiguities: $ambiguitiesEmpty,
        );

        $this->assertNull($emptyRule);
        $this->assertContains('row_drill_down.search', $droppedEmpty);
        $this->assertContains('row_drill_down', $droppedEmpty);
    }

    public function test_unlisted_detail_tab_and_sub_table_key_enforce_safe_slug_regex(): void
    {
        $table = $this->makeTable(withExpandable: true);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->rowDrillDown(true); // no explicit detailTabs/subTables allowlist
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        $dropped = [];
        $ambiguities = [];

        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'detail_tab' => '<script>alert(1)</script>',
                'sub_table_key' => 'line_items',
                'search' => 'ORD-100',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );

        $this->assertNotNull($rule);
        $this->assertNull($rule->detailTab);
        $this->assertSame('line_items', $rule->subTableKey);
        $this->assertContains('row_drill_down.detail_tab', $dropped);
    }

    public function test_query_disabled_mode_drops_proposed_state_and_requires_drill_down_rule(): void
    {
        $table = $this->makeTable(withExpandable: true);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(false)->rowDrillDown(true);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $this->assertFalse($schema->queryEnabled);
        $this->assertTrue($schema->rowDrillDownEnabled);
        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertContains('row_drill_down', $jsonSchema['required']);
        $this->assertSame('object', $jsonSchema['properties']['row_drill_down']['type']);

        /** @var AiQueryProposalValidator $queryValidator */
        $queryValidator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $queryValidator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Open top paid order.',
                proposedRowDrillDown: [
                    'action' => 'open_detail',
                    'filter_state' => ['status' => 'paid'],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->patch);
        $this->assertContains('filters', $proposal->droppedFields);
        $this->assertNotNull($proposal->rowDrillDownRule);

        // When query is disabled and row_drill_down is missing/null -> 422 emptyProposal.
        $this->expectException(AiProposalException::class);
        $queryValidator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Filter only',
                proposedRowDrillDown: null,
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );
    }

    public function test_default_ai_table_schema_keeps_exact_feat09_output_json_schema(): void
    {
        $schema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'abc',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25],
        );

        $this->assertArrayNotHasKey('row_drill_down', $schema->toArray());
        $output = $schema->toOutputJsonSchema();
        $this->assertArrayNotHasKey('row_drill_down', $output['properties']);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $output['required']);
    }

    public function test_ai_config_normalizes_clamps_and_sanitizes_drill_down_options(): void
    {
        $ai = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownLinkBus(['invoices', 'payments' => "Customer\nPayments\x00", 'bad slug!' => 'Ignored'])
            ->rowDrillDownDetailTabs(['overview', 'billing' => 'Billing & Tax', 'bad/tab' => 'Ignored'])
            ->rowDrillDownSubTables(['line_items' => 'Line Items'])
            ->rowDrillDownSummaryColumns(['order_number', 'customer_name', 'order_number', 'status', 'amount_cents', 'extra'])
            ->rowDrillDownCandidateLimit(999);

        $this->assertTrue($ai->allowsRowDrillDown());
        $this->assertSame('enabled', $ai->getRowDrillDownLinkBusMode());
        $this->assertSame(['invoices' => 'Invoices', 'payments' => 'Customer Payments'], $ai->getRowDrillDownLinkedTables());
        $this->assertSame(['overview' => 'Overview', 'billing' => 'Billing & Tax'], $ai->getRowDrillDownDetailTabs());
        $this->assertSame(['line_items' => 'Line Items'], $ai->getRowDrillDownSubTables());
        $this->assertSame(['order_number', 'customer_name', 'status', 'amount_cents'], $ai->getRowDrillDownSummaryColumns());
        $this->assertSame(AiConfig::HARD_MAX_DRILL_DOWN_CANDIDATES, $ai->getRowDrillDownCandidateLimit());

        $ai->rowDrillDownCandidateLimit(0)->rowDrillDownLinkBus(false)->rowDrillDownSummaryColumns(null);
        $this->assertSame(1, $ai->getRowDrillDownCandidateLimit());
        $this->assertSame('disabled', $ai->getRowDrillDownLinkBusMode());
        $this->assertSame([], $ai->getRowDrillDownLinkedTables());
        $this->assertNull($ai->getRowDrillDownSummaryColumns());
    }

    public function test_gemini_driver_includes_drill_down_instructions_and_forwards_row_drill_down(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'explanation' => 'Opening line items for top pending order.',
                                        'proposed_state' => new stdClass,
                                        'row_drill_down' => [
                                            'action' => 'open_detail',
                                            'filter_state' => ['status' => 'pending'],
                                            'sub_table_key' => 'line_items',
                                        ],
                                        'confidence' => 0.95,
                                        'ambiguities' => [],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'modelVersion' => 'gemini-3.5-flash-lite-001',
            ], 200),
        ]);

        $table = $this->makeTable(withExpandable: true);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->query(false)
            ->rowDrillDown(true)
            ->rowDrillDownSubTables(['line_items' => 'Line Items']);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $driver = new GeminiAiDriver(apiKey: 'test-gemini-key-123');
        $driverResponse = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Open line items for pending order',
            schema: $schema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        $this->assertSame([
            'action' => 'open_detail',
            'filter_state' => ['status' => 'pending'],
            'sub_table_key' => 'line_items',
        ], $driverResponse->proposedRowDrillDown);
        $this->assertArrayHasKey('row_drill_down', $driverResponse->toArray());

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);
        $data = $recorded[0][0]->data();
        $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
        $sentSchema = json_decode(json_encode($data['generationConfig']['responseJsonSchema'] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('Row drill-down & cross-table focus', $systemText);
        $this->assertStringContainsString('Grid-level query patching is disabled', $systemText);
        $this->assertSame(['type' => 'object'], $sentSchema['properties']['row_drill_down']['properties']['filter_state'] ?? null);
        $this->assertSame(['type' => 'array'], $sentSchema['properties']['row_drill_down']['properties']['sort'] ?? null);
        $this->assertSame(['line_items', null], $sentSchema['properties']['row_drill_down']['properties']['sub_table_key']['enum'] ?? null);

        $stack = [$sentSchema];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (! is_array($node)) {
                continue;
            }
            if (array_is_list($node)) {
                foreach ($node as $item) {
                    $stack[] = $item;
                }

                continue;
            }
            foreach (['maxLength', 'maxItems', 'minimum', 'maximum', 'format'] as $prunedKey) {
                $this->assertArrayNotHasKey($prunedKey, $node);
            }
            foreach ($node as $key => $value) {
                if ($key === 'properties' && is_array($value)) {
                    foreach ($value as $propSchema) {
                        $stack[] = $propSchema;
                    }
                } else {
                    $stack[] = $value;
                }
            }
        }
    }
}
