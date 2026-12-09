<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalAction;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalChain;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalFilter;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalManager;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStage;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalSupport;
use Tabula\Tests\Fixtures\Approvals\FakePendingApprovalTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiRowDrillDownAndApprovalTriageCoexistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'));
        TestSchema::migrate();
        FakeApprovalSupport::migrateApprovalTables();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        CoexistenceFixtures::reset();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        CoexistenceFixtures::reset();

        parent::tearDown();
    }

    public function test_single_table_supports_both_row_drill_down_and_approval_triage_and_strips_both_in_embed(): void
    {
        $actor = new GenericUser(['id' => 301]);
        $order = Order::create([
            'order_number' => 'ORD-COEX-1',
            'status' => 'pending',
            'amount_cents' => 1200000,
            'currency' => 'USD',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'COEX-SKU-1', 'qty' => 4]);

        CoexistenceFixtures::$chain = FakeApprovalChain::make('coex_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        FakeApprovalSupport::seedPendingDbRequest($order, 'coex_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(4)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(
            new FakeApprovalManager,
            static fn ($t, $c, $ai, $req, $action): bool => $action->isAiCallable(),
        );

        Event::fake([TableAiQueryExecuted::class]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'filters' => ['status' => 'pending'],
            ],
            'row_drill_down' => [
                'action' => 'both',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'detail_tab' => 'overview',
                'sub_table_key' => 'items',
                'target_linked_tables' => ['invoices'],
            ],
            'explanation' => 'Filtered pending orders and focused ORD-COEX-1.',
        ]);
        $fake->respondWithApprovalTriage([
            'headline' => '1 overdue approval awaiting your Finance review.',
            'bullets' => ['ORD-COEX-1 is 4h overdue ($12,000 USD).'],
            'priority_callouts' => [
                [
                    'id' => 'callout_sla',
                    'category' => 'sla_breach',
                    'severity' => 'critical',
                    'title' => 'Overdue SLA',
                    'detail' => '1 item breached SLA.',
                    'metric' => '$12,000 USD',
                    'filter_chip_id' => 'driver_status_chip',
                ],
            ],
            'filter_chips' => [
                [
                    'id' => 'driver_status_chip',
                    'label' => 'Pending Status',
                    'description' => 'Filter status to pending',
                    'tone' => 'warning',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ]);

        Route::table('/coex-full', CoexistenceFullOrdersTable::class)->name('coex.full');

        // 1. Wire schema exposes BOTH row_drill_down AND approval_triage capabilities, schemas, and endpoints.
        $payload = $this->actingAs($actor)->getJson('/coex-full')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_row_drill_down', true)
            ->assertJsonPath('schema.capabilities.ai_approval_triage', true)
            ->assertJsonPath('schema.ai.query', true)
            ->assertJsonPath('schema.ai.row_drill_down.enabled', true)
            ->assertJsonPath('schema.ai.row_drill_down.can_open_detail', true)
            ->assertJsonPath('schema.ai.row_drill_down.detail_tabs.0.key', 'overview')
            ->assertJsonPath('schema.ai.row_drill_down.sub_tables.0.key', 'items')
            ->assertJsonPath('schema.ai.row_drill_down.linked_tables.0.key', 'invoices')
            ->assertJsonPath('schema.ai.approval_triage', true)
            ->assertJsonPath('schema.ai.approval_triage_chain_key', 'coex_chain')
            ->assertJsonPath('schema.ai.approval_triage_handoff_mode', 'feat14_confirm_modal')
            ->assertJsonPath('schema.ai.approval_triage_example_prompts.0', 'Summarize overdue approvals')
            ->assertJsonPath('endpoints.ai_query', '/coex-full/ai/query')
            ->assertJsonPath('endpoints.ai_approval_triage', '/coex-full/ai/approval-triage');

        // 2. Query + row_drill_down works cleanly.
        $queryRes = $this->actingAs($actor)->postJson('/coex-full/ai/query', [
            'prompt' => 'Open top pending order and focus invoices',
            'linked_tables' => ['invoices'],
        ])->assertOk();
        $queryRes->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.rule.action', 'both')
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-COEX-1')
            ->assertJsonPath('row_drill_down.target.detail_tab', 'overview')
            ->assertJsonPath('row_drill_down.target.sub_table_key', 'items')
            ->assertJsonPath('row_drill_down.target.linked_tables.0.key', 'invoices');

        // 3. Approval triage works cleanly on the same table.
        $triageRes = $this->actingAs($actor)->postJson('/coex-full/ai/approval-triage', [
            'prompt' => 'Summarize overdue approvals',
            'state' => [],
        ])->assertOk();
        $triageRes->assertJsonPath('chain_key', 'coex_chain')
            ->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('handoff.mode', 'feat14_confirm_modal')
            ->assertJsonPath('handoff.action_key', 'review_approval')
            ->assertJsonPath('handoff.eligible_count_estimate', 1);

        $this->assertNotNull($triageRes->json('handoff.triage_handoff_token'));
        $chipIds = array_column($triageRes->json('filter_chips'), 'id');
        $this->assertContains('driver_status_chip', $chipIds);
        $this->assertContains('chip_overdue_mine', $chipIds);

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'approval_triage' && $e->status === 'ok',
        );

        // 4. Public embed strips BOTH capabilities, schema.ai, and endpoints.
        $embedUrl = CoexistenceFullOrdersTable::signedEmbedUrl();
        $this->assertNotNull($embedUrl);
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_row_drill_down', false)
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_query', null)
            ->assertJsonPath('endpoints.ai_approval_triage', null);
    }

    public function test_query_disabled_table_dispatches_row_drill_down_and_approval_triage_events_and_validates_triage_chips(): void
    {
        $actor = new GenericUser(['id' => 302]);
        $order = Order::create([
            'order_number' => 'ORD-NQ-1',
            'status' => 'pending',
            'amount_cents' => 800000,
            'currency' => 'USD',
        ]);

        CoexistenceFixtures::$chain = FakeApprovalChain::make('coex_nq_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        FakeApprovalSupport::seedPendingDbRequest($order, 'coex_nq_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(6)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(
            new FakeApprovalManager,
            static fn ($t, $c, $ai, $req, $action): bool => $action->isAiCallable(),
        );

        Event::fake([TableAiQueryExecuted::class]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_drill_down' => [
                'action' => 'focus_link_bus',
                'filter_state' => ['status' => 'pending'],
                'target_linked_tables' => ['invoices'],
            ],
            'explanation' => 'Focused ORD-NQ-1 on link bus.',
        ]);
        $fake->respondWithApprovalTriage([
            'headline' => '1 overdue approval with query(false) enabled.',
            'bullets' => ['Overdue SLA item in Finance.'],
            'priority_callouts' => [
                [
                    'id' => 'callout_nq_1',
                    'category' => 'sla_breach',
                    'severity' => 'critical',
                    'title' => 'Overdue',
                    'detail' => 'Review pending order.',
                    'metric' => '1 item',
                    'filter_chip_id' => 'driver_pending_chip',
                ],
            ],
            'filter_chips' => [
                [
                    'id' => 'driver_pending_chip',
                    'label' => 'Pending Orders',
                    'description' => 'Filter to pending status',
                    'tone' => 'info',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ]);

        Route::table('/coex-nq', CoexistenceNoQueryAiTable::class)->name('coex.nq');

        $payload = $this->actingAs($actor)->getJson('/coex-nq')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_row_drill_down', true)
            ->assertJsonPath('schema.capabilities.ai_approval_triage', true)
            ->assertJsonPath('schema.ai.query', false)
            ->assertJsonPath('schema.ai.row_drill_down.enabled', true)
            ->assertJsonPath('schema.ai.approval_triage', true)
            ->assertJsonPath('schema.ai.approval_triage_chain_key', 'coex_nq_chain')
            ->assertJsonPath('endpoints.ai_query', '/coex-nq/ai/query')
            ->assertJsonPath('endpoints.ai_approval_triage', '/coex-nq/ai/approval-triage');

        // 1. Row drill-down executes when query(false) and dispatches 'row_drill_down' event.
        $drillRes = $this->actingAs($actor)->postJson('/coex-nq/ai/query', [
            'prompt' => 'focus ORD-NQ-1 on invoices',
            'linked_tables' => ['invoices'],
        ])->assertOk();
        $drillRes->assertJsonPath('patch', [])
            ->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-NQ-1');

        // 2. Approval triage with query(false) STILL validates BOTH driver and baseline filter_chips!
        $triageRes = $this->actingAs($actor)->postJson('/coex-nq/ai/approval-triage', [
            'prompt' => 'Summarize overdue approvals',
            'state' => [],
        ])->assertOk();

        $triageRes->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('priority_callouts.0.filter_chip_id', 'driver_pending_chip')
            ->assertJsonPath('handoff.mode', 'feat14_confirm_modal')
            ->assertJsonPath('handoff.target_query.filters.approval_status', 'overdue');

        $chipIds = array_column($triageRes->json('filter_chips'), 'id');
        $this->assertContains('driver_pending_chip', $chipIds);
        $this->assertContains('chip_overdue_mine', $chipIds);
        $this->assertContains('chip_pending_mine', $chipIds);
        $this->assertContains('chip_stage_finance', $chipIds);

        // Unmodified $schema is preserved for driver egress (queryEnabled remains false).
        $triageRequest = $fake->lastApprovalTriageRequest();
        $this->assertNotNull($triageRequest);
        $this->assertFalse($triageRequest->schema->queryEnabled);

        $copiedSchema = $triageRequest->schema->withQueryEnabled(true);
        $this->assertFalse($triageRequest->schema->queryEnabled);
        $this->assertTrue($copiedSchema->queryEnabled);
        $this->assertSame($triageRequest->schema->tableName, $copiedSchema->tableName);
        $this->assertSame($triageRequest->schema->schemaHash, $copiedSchema->schemaHash);
        $this->assertSame($triageRequest->schema->linkedTables, $copiedSchema->linkedTables);

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'row_drill_down' && $e->status === 'ok',
        );
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'approval_triage' && $e->status === 'ok',
        );

        // 3. Public embed strips BOTH capabilities, schema.ai, and endpoints.
        $embedUrl = CoexistenceNoQueryAiTable::signedEmbedUrl();
        $this->assertNotNull($embedUrl);
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_row_drill_down', false)
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_query', null)
            ->assertJsonPath('endpoints.ai_approval_triage', null);
    }
}

final class CoexistenceFixtures
{
    public static ?FakeApprovalChain $chain = null;

    public static function reset(): void
    {
        self::$chain = null;
    }
}

final class CoexistenceFullOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(static function (AiConfig $ai): void {
                $ai->query(true)
                    ->rowDrillDown(true)
                    ->rowDrillDownLinkBus(['invoices' => 'Invoices'])
                    ->rowDrillDownDetailTabs(['overview' => 'Overview'])
                    ->rowDrillDownSubTables(['items' => 'Line Items'])
                    ->approvalTriage(true, CoexistenceFixtures::$chain)
                    ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                    ->approvalTriageExamplePrompts(['Summarize overdue approvals']);
            });
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->presentation(DetailPresentation::SlideOver)
            ->detail(static function (RowDetail $detail): void {
                $detail->tabs([
                    'overview' => static fn (RowDetail $t) => $t->keyValue(['Status' => 'Pending']),
                    'items' => static fn (RowDetail $t) => $t->subTable(
                        'items',
                        CoexistenceOrderItemsSubTable::class,
                        static fn (AbstractTable $sub, Order $order): AbstractTable => $sub,
                        heading: 'Line Items',
                    ),
                ]);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency')->sortable(),
        ];
    }

    public function filters(): array
    {
        $filters = [
            SelectFilter::make('status', 'Status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];

        if (CoexistenceFixtures::$chain !== null) {
            $filters[] = FakeApprovalFilter::make('approval_status')->chain(CoexistenceFixtures::$chain);
        }

        return $filters;
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(true);

        if (CoexistenceFixtures::$chain !== null) {
            $action->chain(CoexistenceFixtures::$chain);
        }

        return [$action];
    }
}

final class CoexistenceNoQueryAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(static function (AiConfig $ai): void {
                $ai->query(false)
                    ->rowDrillDown(true)
                    ->rowDrillDownLinkBus(['invoices' => 'Invoices'])
                    ->approvalTriage(true, CoexistenceFixtures::$chain)
                    ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD');
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency')->sortable(),
        ];
    }

    public function filters(): array
    {
        $filters = [
            SelectFilter::make('status', 'Status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];

        if (CoexistenceFixtures::$chain !== null) {
            $filters[] = FakeApprovalFilter::make('approval_status')->chain(CoexistenceFixtures::$chain);
        }

        return $filters;
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(true);

        if (CoexistenceFixtures::$chain !== null) {
            $action->chain(CoexistenceFixtures::$chain);
        }

        return [$action];
    }
}

final class CoexistenceOrderItemsSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return OrderItem::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU'),
        ];
    }
}
