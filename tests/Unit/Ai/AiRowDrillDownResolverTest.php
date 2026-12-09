<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiRowDrillDownProposalValidator;
use Tabula\Ai\AiRowDrillDownResolver;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\TableView;

final class AiRowDrillDownResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_resolves_bounded_limit_query_with_zero_count_and_zero_subtable_sql(): void
    {
        $customer = Customer::create(['name' => 'Acme Corp', 'email' => 'acme@example.com', 'country' => 'US']);

        for ($i = 1; $i <= 15; $i++) {
            $order = Order::create([
                'customer_id' => $customer->id,
                'order_number' => sprintf('ORD-%03d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 1000,
                'internal_secret' => 'SECRET-'.$i,
            ]);
            OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-'.$i, 'qty' => $i]);
        }

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                // Intentionally configure Offset + Exact + default Calendar/Group to verify resolver overrides cleanly.
                $config
                    ->paginationMode(PaginationMode::Offset)
                    ->countStrategy(CountStrategy::Exact);
            }

            public function viewModes(): array
            {
                return [
                    CalendarView::make()->default()->dateColumn('ordered_at')->titleColumn('order_number'),
                    TableView::make(),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status')->default(),
                ];
            }

            public function rowComponent(): ?ExpandableRow
            {
                return ExpandableRow::make()
                    ->presentation(DetailPresentation::SlideOver)
                    ->detail(static function (RowDetail $detail): void {
                        $detail->tabs([
                            'overview' => static fn (RowDetail $t) => $t->keyValue(['Status' => 'Pending']),
                            [
                                'key' => 'items',
                                'label' => 'Items',
                                'detail' => static fn (RowDetail $t) => $t->subTable(
                                    'line_items',
                                    AllowedItemsSubTable::class,
                                    static fn (AbstractTable $sub, Order $order): AbstractTable => $sub,
                                    heading: 'Order Line Items',
                                ),
                            ],
                        ]);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    TextColumn::make('customer_name', 'Customer')->attribute('customer.name')->with('customer'),
                    TextColumn::make('status', 'Status')->component(BadgeCell::make()->labels(['pending' => 'Pending'])),
                    MoneyColumn::make('amount_cents', 'Total')->sortable(),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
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
        $aiConfig = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownCandidateLimit(5)
            ->excludeColumns(['hidden_col']);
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
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'sub_table_key' => 'line_items',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($rule);

        /** @var AiRowDrillDownResolver $resolver */
        $resolver = $this->app->make(AiRowDrillDownResolver::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $proposal = $resolver->resolve($table, $config, $aiConfig, $schema, $rule, $request);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sqlList = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), $queries);

        foreach ($sqlList as $sql) {
            $this->assertStringNotContainsString('count(*)', $sql, 'Resolver must never run COUNT(*)');
            $this->assertStringNotContainsString('order_items', $sql, 'Resolver preview must never execute sub-table SQL');
        }

        // Only orders + eager-loaded customer query should run.
        $this->assertLessThanOrEqual(2, count($sqlList));
        $this->assertStringContainsString('limit 6', $sqlList[0]);

        $this->assertTrue($proposal->matched);
        $this->assertTrue($proposal->hasMoreMatches);
        $this->assertNotNull($proposal->target);
        $this->assertStringStartsWith('tb1_', $proposal->target->key);
        $this->assertSame('ORD-015', $proposal->target->primaryLabel);
        $this->assertSame('slide_over', $proposal->target->presentation);
        $this->assertSame('items', $proposal->target->detailTab);
        $this->assertSame('Items', $proposal->target->detailTabLabel);
        $this->assertSame('line_items', $proposal->target->subTableKey);
        $this->assertSame('Order Line Items', $proposal->target->subTableLabel);

        // Masked & hidden columns excluded from summary_cells.
        $summaryKeys = array_map(static fn (array $c): string => $c['key'], $proposal->target->summaryCells);
        $this->assertSame(['customer_name', 'status', 'amount_cents'], $summaryKeys);
        $this->assertNotContains('internal_secret', $summaryKeys);
        $this->assertNotContains('hidden_col', $summaryKeys);

        // Serialized TableRow masks MaskedTextCell when actor cannot reveal.
        $this->assertNotSame('SECRET-15', $proposal->target->row['cells']['internal_secret']);
    }

    public function test_enforces_view_policy_zero_existence_oracle_and_out_of_tenant_isolation(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        // Team A has larger order ($50,000), Team B has two pending orders ($20,000 forbidden, $10,000 allowed).
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-A-TOP', 'status' => 'pending', 'amount_cents' => 5000000, 'notes' => 'open']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-B-SEALED', 'status' => 'pending', 'amount_cents' => 2000000, 'notes' => 'sealed']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-B-OPEN', 'status' => 'pending', 'amount_cents' => 1000000, 'notes' => 'open']);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                $teamId = request()->attributes->get('team_id');

                return Order::query()->when($teamId !== null, static fn (Builder $q) => $q->where('team_id', $teamId));
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(ResolverOrderPolicy::class);
            }

            public function rowComponent(): ?ExpandableRow
            {
                return ExpandableRow::make();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Total')->sortable(),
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
        $aiConfig = AiConfig::make()->rowDrillDown(true)->rowDrillDownLinkBus(['invoices' => 'Invoices']);

        $reqB = Request::create('/orders/ai/query', 'POST');
        $reqB->attributes->set('team_id', $teamB->id);
        $reqB->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'viewer']));
        $this->app->instance('request', $reqB);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $reqB);
        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        $dropped = [];
        $ambiguities = [];
        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'both',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            request: $reqB,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($rule);

        /** @var AiRowDrillDownResolver $resolver */
        $resolver = $this->app->make(AiRowDrillDownResolver::class);

        // Team B cannot see Team A's $50,000 order; policy denies ORD-B-SEALED, so resolver picks ORD-B-OPEN!
        $proposal = $resolver->resolve($table, $config, $aiConfig, $schema, $rule, $reqB);
        $this->assertTrue($proposal->matched);
        $this->assertFalse($proposal->hasMoreMatches);
        $this->assertNotNull($proposal->target);
        $this->assertSame('ORD-B-OPEN', $proposal->target->primaryLabel);

        // If Team B has ONLY sealed rows, returns matched: false with zero existence oracle.
        Order::where('order_number', 'ORD-B-OPEN')->delete();
        $zeroOracleProposal = $resolver->resolve($table, $config, $aiConfig, $schema, $rule, $reqB);
        $this->assertFalse($zeroOracleProposal->matched);
        $this->assertFalse($zeroOracleProposal->hasMoreMatches);
        $this->assertNull($zeroOracleProposal->target);
    }

    public function test_drops_unauthorized_sub_table_and_redacts_misconfigured_summary_columns_and_falls_back_safely(): void
    {
        $order = Order::create([
            'order_number' => '',
            'status' => 'pending',
            'amount_cents' => 1200,
            'internal_secret' => '999-88-7777',
            'notes' => null,
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number']);
            }

            public function rowComponent(): ?ExpandableRow
            {
                return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
                    $detail->subTable('internal_audit', DeniedAuditSubTable::class);
                });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('internal_secret', 'SSN')->component(MaskedTextCell::make()),
                    TextColumn::make('notes', 'Notes'),
                ];
            }
        };

        $config = $table->resolveConfig();
        // Developer mistakenly passes MaskedTextCell key into rowDrillDownSummaryColumns.
        $aiConfig = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownSummaryColumns(['internal_secret', 'notes']);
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
                'search' => '',
                'filter_state' => [],
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        // Empty filter_state + empty search gets rejected by validator; pass a valid filter/search to reach resolver.
        $this->assertNull($rule);

        $dropped = [];
        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'search' => 'anything',
                'sub_table_key' => 'internal_audit',
                'detail_tab' => 'nonexistent_tab',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        // Since search uses order_number which is '', use a filter or non-search table test; let's resolve via resolver directly for empty-col fallback:
        $this->assertNotNull($rule);

        // Update order_number so search matches while safe visible columns (`notes`) remain null and `internal_secret` is masked!
        $order->update(['order_number' => 'MATCH-ME']);

        /** @var AiRowDrillDownResolver $resolver */
        $resolver = $this->app->make(AiRowDrillDownResolver::class);
        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'search' => 'MATCH-ME',
                'sub_table_key' => 'internal_audit',
                'detail_tab' => 'nonexistent_tab',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($rule);

        $proposal = $resolver->resolve($table, $config, $aiConfig, $schema, $rule, $request);

        $this->assertTrue($proposal->matched);
        $this->assertNotNull($proposal->target);
        $this->assertNull($proposal->target->subTableKey);
        $this->assertNull($proposal->target->detailTab);
        $this->assertContains('row_drill_down.sub_table_key', $proposal->droppedFields);
        $this->assertContains('row_drill_down.detail_tab', $proposal->droppedFields);

        // Never falls back to raw DB ID (1) or masked SSN; uses localized fallback label!
        $this->assertSame('Matched record', $proposal->target->primaryLabel);
        $this->assertSame([], $proposal->target->summaryCells);
    }

    public function test_expandable_row_authorize_blocks_open_detail_while_focus_link_bus_respects_view_policy(): void
    {
        Order::create(['order_number' => 'ORD-SEALED', 'status' => 'pending', 'amount_cents' => 9000, 'notes' => 'no-expand']);
        Order::create(['order_number' => 'ORD-EXPANDABLE', 'status' => 'pending', 'amount_cents' => 5000, 'notes' => 'ok']);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(ResolverOrderPolicy::class);
            }

            public function rowComponent(): ?ExpandableRow
            {
                return ExpandableRow::make()->authorize(static fn (Order $row): bool => $row->notes !== 'no-expand');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Total')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending']),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->rowDrillDown(true)->rowDrillDownLinkBus(['invoices' => 'Invoices']);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        /** @var AiRowDrillDownResolver $resolver */
        $resolver = $this->app->make(AiRowDrillDownResolver::class);

        $dropped = [];
        $ambiguities = [];
        $openRule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($openRule);

        // open_detail skips ORD-SEALED because ExpandableRow::authorize denies it.
        $openProposal = $resolver->resolve($table, $config, $aiConfig, $schema, $openRule, $request);
        $this->assertTrue($openProposal->matched);
        $this->assertSame('ORD-EXPANDABLE', $openProposal->target?->primaryLabel);

        $focusRule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'focus_link_bus',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($focusRule);

        // focus_link_bus resolves ORD-SEALED since view policy permits it (only ExpandableRow detail was restricted).
        $focusProposal = $resolver->resolve($table, $config, $aiConfig, $schema, $focusRule, $request);
        $this->assertTrue($focusProposal->matched);
        $this->assertSame('ORD-SEALED', $focusProposal->target?->primaryLabel);
    }

    public function test_skips_eager_detail_serialization_during_preview_resolution(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-EAGER-1',
            'status' => 'pending',
            'amount_cents' => 4200,
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'EAGER-SKU-1', 'qty' => 2]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function rowComponent(): ?ExpandableRow
            {
                return ExpandableRow::make()
                    ->mode(ExpandMode::Eager)
                    ->detail(static function (RowDetail $detail): void {
                        $detail->subTable(
                            'line_items',
                            AllowedItemsSubTable::class,
                            static fn (AbstractTable $sub, Order $row): AbstractTable => $sub,
                            heading: 'Order Line Items',
                        );
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Total')->sortable(),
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
        $aiConfig = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownLinkBus(['invoices' => 'Invoices']);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        /** @var AiRowDrillDownResolver $resolver */
        $resolver = $this->app->make(AiRowDrillDownResolver::class);

        $dropped = [];
        $ambiguities = [];
        $openRule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'filter_state' => ['status' => 'pending'],
                'sub_table_key' => 'line_items',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($openRule);

        $focusRule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'focus_link_bus',
                'filter_state' => ['status' => 'pending'],
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($focusRule);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $openProposal = $resolver->resolve($table, $config, $aiConfig, $schema, $openRule, $request);
        $focusProposal = $resolver->resolve($table, $config, $aiConfig, $schema, $focusRule, $request);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sqlList = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), $queries);

        foreach ($sqlList as $sql) {
            $this->assertStringNotContainsString('count(*)', $sql, 'Eager ExpandableRow preview must never run COUNT(*)');
            $this->assertStringNotContainsString('order_items', $sql, 'Eager ExpandableRow preview must never execute sub-table SQL');
        }

        $this->assertTrue($openProposal->matched);
        $this->assertTrue($openProposal->target?->row['_expandable'] ?? false);
        $this->assertArrayNotHasKey('detail', $openProposal->target?->row['_component_props']['_row'] ?? []);

        $this->assertTrue($focusProposal->matched);
        $this->assertArrayNotHasKey('detail', $focusProposal->target?->row['_component_props']['_row'] ?? []);
    }

    public function test_date_paginated_default_view_mode_uses_bounded_simple_pagination_and_accurate_has_more(): void
    {
        // Out-of-window order must be excluded by DateWindowResolver even if ordered first.
        Order::create([
            'order_number' => 'ORD-APRIL-OUT',
            'status' => 'pending',
            'amount_cents' => 99999,
            'ordered_at' => '2026-04-15 10:00:00',
            'notes' => 'open',
        ]);

        // First 3 in-window candidates are denied by policy; 4th sits at the candidateLimit boundary (4),
        // and 5th+6th exist beyond the window so hasMore MUST be true.
        for ($i = 1; $i <= 6; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-MAY-%02d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 1000,
                'ordered_at' => sprintf('2026-05-%02d 10:00:00', $i),
                'notes' => $i <= 3 ? 'sealed' : 'open',
            ]);
        }

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(ResolverOrderPolicy::class);
            }

            public function viewModes(): array
            {
                return [
                    CalendarView::make()->default()->dateColumn('ordered_at')->titleColumn('order_number'),
                    TableView::make(),
                ];
            }

            public function rowComponent(): ?ExpandableRow
            {
                return ExpandableRow::make();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Total')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending']),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->rowDrillDown(true)
            ->rowDrillDownCandidateLimit(4);
        $request = Request::create('/orders/ai/query', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'viewer']));
        $this->app->instance('request', $request);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiRowDrillDownProposalValidator $validator */
        $validator = $this->app->make(AiRowDrillDownProposalValidator::class);
        /** @var AiRowDrillDownResolver $resolver */
        $resolver = $this->app->make(AiRowDrillDownResolver::class);

        $dropped = [];
        $ambiguities = [];
        $rule = $validator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: [
                'action' => 'open_detail',
                'date_start' => '2026-05-01',
                'date_end' => '2026-05-31',
            ],
            request: $request,
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );
        $this->assertNotNull($rule);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $proposal = $resolver->resolve($table, $config, $aiConfig, $schema, $rule, $request);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sqlList = array_map(static fn (array $q): string => strtolower((string) ($q['query'] ?? '')), $queries);

        $this->assertCount(1, $sqlList);
        $this->assertStringNotContainsString('count(*)', $sqlList[0]);
        $this->assertStringContainsString('limit 5', $sqlList[0]);
        $this->assertStringNotContainsString('limit 501', $sqlList[0]);

        $this->assertTrue($proposal->matched);
        $this->assertSame('ORD-MAY-04', $proposal->target?->primaryLabel);
        $this->assertTrue($proposal->hasMoreMatches);
    }
}

final class AllowedItemsSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return OrderItem::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
        ];
    }
}

final class DeniedAuditSubTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return false;
    }

    public function query(): Builder
    {
        return OrderItem::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
        ];
    }
}

final class ResolverOrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function view(?GenericUser $user, Order $order): bool
    {
        return $order->notes !== 'sealed';
    }

    public function aiRowDrillDown(?GenericUser $user): bool
    {
        return true;
    }
}
