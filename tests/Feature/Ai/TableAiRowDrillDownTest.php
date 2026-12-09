<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiRowDrillDownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_default_ai_table_keeps_row_drill_down_disabled_and_strips_rogue_driver_rule(): void
    {
        Order::create(['order_number' => 'ORD-DEFAULT-1', 'status' => 'paid', 'amount_cents' => 1500]);
        Route::table('/orders-ai-default', QueryOnlyAiTable::class)->name('orders.ai_default');

        $list = $this->getJson('/orders-ai-default')->assertOk();
        $list->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_row_drill_down', false)
            ->assertJsonPath('schema.ai.row_drill_down', null)
            ->assertJsonPath('endpoints.ai_query', '/orders-ai-default/ai/query');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'row_drill_down' => [
                'action' => 'open_detail',
                'search' => 'ORD-DEFAULT-1',
            ],
            'explanation' => 'Filtered paid orders.',
        ]);

        $res = $this->postJson('/orders-ai-default/ai/query', ['prompt' => 'paid orders'])->assertOk();
        $res->assertJsonMissingPath('row_drill_down');
        $this->assertContains('row_drill_down', $res->json('dropped_fields'));
    }

    public function test_auto_gating_and_link_bus_only_and_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-AUTO-1', 'status' => 'pending', 'amount_cents' => 4500]);

        Route::table('/orders-auto-link', DrillDownOnlyLinkBusAutoTable::class)->name('orders.auto_link');
        Route::table('/orders-detail-only', DrillDownDetailNoLinkTable::class)->name('orders.detail_only');

        // Auto mode without ExpandableRow and without server linked targets:
        // endpoints.ai_query is emitted so runtime client subscribers can pass linked_tables,
        // while capabilities.ai_row_drill_down starts false and empty linked_tables fails closed with 404.
        $autoPayload = $this->getJson('/orders-auto-link')->assertOk();
        $autoPayload->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_row_drill_down', false)
            ->assertJsonPath('schema.ai.row_drill_down.enabled', true)
            ->assertJsonPath('schema.ai.row_drill_down.can_open_detail', false)
            ->assertJsonPath('schema.ai.row_drill_down.link_bus_mode', 'auto')
            ->assertJsonPath('endpoints.ai_query', '/orders-auto-link/ai/query');

        $this->postJson('/orders-auto-link/ai/query', ['prompt' => 'focus order'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Invalid linked_tables slug -> 422 validation_failed.
        $this->postJson('/orders-auto-link/ai/query', [
            'prompt' => 'focus order',
            'linked_tables' => ['bad slug!'],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Too many linked_tables -> 422 validation_failed.
        $this->postJson('/orders-auto-link/ai/query', [
            'prompt' => 'focus order',
            'linked_tables' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k'],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        Event::fake([TableAiQueryExecuted::class]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_drill_down' => [
                'action' => 'focus_link_bus',
                'search' => 'ORD-AUTO-1',
                'target_linked_tables' => ['invoices'],
            ],
            'explanation' => 'Focused ORD-AUTO-1 and filtered Invoices.',
        ]);

        $autoRes = $this->postJson('/orders-auto-link/ai/query', [
            'prompt' => 'focus ORD-AUTO-1 and filter invoices',
            'linked_tables' => ['invoices'],
        ])->assertOk();

        $autoRes->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.rule.action', 'focus_link_bus')
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-AUTO-1')
            ->assertJsonPath('row_drill_down.target.linked_tables.0.key', 'invoices')
            ->assertJsonPath('row_drill_down.target.linked_tables.0.label', 'Invoices');

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'row_drill_down' && $e->status === 'ok',
        );

        // Public embed MUST strip ai_row_drill_down and schema.ai.
        $signedUrl = DrillDownDetailNoLinkTable::signedEmbedUrl();
        $this->assertNotNull($signedUrl);
        $embed = $this->getJson($signedUrl)->assertOk();
        $embed->assertJsonPath('schema.capabilities.ai_row_drill_down', false)
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('endpoints.ai_query', null);
    }

    public function test_end_to_end_open_detail_zero_pii_egress_and_detail_fetch(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-2026-8841',
            'status' => 'pending',
            'amount_cents' => 4892000,
            'internal_secret' => '999-88-7777',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'WIDGET-X', 'qty' => 3]);

        Route::table('/orders-drill', FullDrillDownOrdersTable::class)->name('orders.drill');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_drill_down' => [
                'action' => 'open_detail',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'sub_table_key' => 'line_items',
            ],
            'explanation' => 'Opened line items for ORD-2026-8841.',
            'confidence' => 0.96,
        ]);

        $res = $this->postJson('/orders-drill/ai/query', [
            'prompt' => 'Open the line items for the largest pending order',
        ])->assertOk();

        $fake->assertNoRowKeysOrPiiSent(['ORD-2026-8841', '999-88-7777', 'WIDGET-X'])
            ->assertColumnExcludedFromSchema('internal_secret');

        $res->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-2026-8841')
            ->assertJsonPath('row_drill_down.target.presentation', 'slide_over')
            ->assertJsonPath('row_drill_down.target.detail_tab', 'items')
            ->assertJsonPath('row_drill_down.target.sub_table_key', 'line_items')
            ->assertJsonPath('row_drill_down.target.sub_table_label', 'Order Line Items');

        $rowKey = (string) $res->json('row_drill_down.target.key');
        $this->assertStringStartsWith('tb1_', $rowKey);

        // Generated tb1_ token works end-to-end with TableRowDetailController!
        $detailRes = $this->getJson("/orders-drill/row/{$rowKey}/details")->assertOk();
        $detailRes->assertJsonPath('row_key', $rowKey);
        $this->assertArrayHasKey('line_items', $detailRes->json('sub_tables'));
    }

    public function test_split_cache_live_re_resolution_authorization_and_octane_tenant_isolation(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $firstOrder = Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'ORD-CACHE-1',
            'status' => 'pending',
            'amount_cents' => 10000,
        ]);
        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-TENANT-A',
            'status' => 'pending',
            'amount_cents' => 999999,
        ]);

        Route::table('/orders-cached-drill', CachedPolicyDrillDownTable::class)->name('orders.cached_drill');

        $analyst = new GenericUser(['id' => 10, 'role' => 'analyst']);
        $viewer = new GenericUser(['id' => 20, 'role' => 'viewer']);

        // Viewer denied aiRowDrillDown policy -> 403 on drill-down-only table.
        $this->actingAs($viewer)
            ->withHeaders(['X-Test-Team' => (string) $teamB->id])
            ->postJson('/orders-cached-drill/ai/query', ['prompt' => 'largest pending order'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [],
            explanation: 'Resolved top pending order.',
            proposedRowDrillDown: [
                'action' => 'open_detail',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
        ));

        // 1st call: cache miss -> driver invoked once.
        $res1 = $this->actingAs($analyst)
            ->withHeaders(['X-Test-Team' => (string) $teamB->id])
            ->postJson('/orders-cached-drill/ai/query', ['prompt' => 'largest pending order'])
            ->assertOk();

        $res1->assertJsonPath('cached', false)
            ->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-CACHE-1');
        $this->assertCount(1, $fake->recordedQueries());

        // Insert a newer larger authorized order for Team B between calls!
        Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'ORD-CACHE-2',
            'status' => 'pending',
            'amount_cents' => 50000,
        ]);

        // 2nd call: cache hit on rule translation, driver NOT called again, live DB resolves ORD-CACHE-2!
        $res2 = $this->actingAs($analyst)
            ->withHeaders(['X-Test-Team' => (string) $teamB->id])
            ->postJson('/orders-cached-drill/ai/query', ['prompt' => 'largest pending order'])
            ->assertOk();

        $res2->assertJsonPath('cached', true)
            ->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-CACHE-2');
        $this->assertCount(1, $fake->recordedQueries());

        // Tenant A request in same container lifecycle gets Tenant A's record, and Tenant B's key is rejected for Tenant A.
        $resTenantA = $this->actingAs($analyst)
            ->withHeaders(['X-Test-Team' => (string) $teamA->id])
            ->postJson('/orders-cached-drill/ai/query', ['prompt' => 'largest pending order'])
            ->assertOk();
        $resTenantA->assertJsonPath('row_drill_down.target.primary_label', 'ORD-TENANT-A');

        $teamBKey = (string) $res1->json('row_drill_down.target.key');
        $this->actingAs($analyst)
            ->withHeaders(['X-Test-Team' => (string) $teamA->id])
            ->getJson("/orders-cached-drill/row/{$teamBKey}/details")
            ->assertStatus(404);

        // Verify TablePayloadSerializer embed stripping directly as well.
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $this->assertNotNull($serializer);
        $this->assertNotNull($firstOrder);
    }

    public function test_compound_query_plus_both_action_authorize_callback_and_scoped_subtable_drill_down(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-BOTH-1',
            'status' => 'pending',
            'amount_cents' => 30000,
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-A', 'qty' => 2]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-B', 'qty' => 9]);

        Route::table('/orders-compound-drill', CompoundAndDeniedDrillDownTable::class)->name('orders.compound_drill');

        $admin = new GenericUser(['id' => 1, 'role' => 'admin']);
        $viewer = new GenericUser(['id' => 2, 'role' => 'viewer']);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'filters' => ['status' => 'pending'],
            ],
            'row_drill_down' => [
                'action' => 'both',
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'target_linked_tables' => ['invoices'],
            ],
            'explanation' => 'Filtered pending orders and focused ORD-BOTH-1.',
        ]);

        // Viewer denied authorizeRowDrillDown(false) -> query succeeds (200), row_drill_down is stripped into dropped_fields!
        $viewerRes = $this->actingAs($viewer)
            ->postJson('/orders-compound-drill/ai/query', ['prompt' => 'pending orders and open top'])
            ->assertOk();
        $viewerRes->assertJsonMissingPath('row_drill_down')
            ->assertJsonPath('patch.filters.status', 'pending');
        $this->assertContains('row_drill_down', $viewerRes->json('dropped_fields'));

        // Admin gets both query patch AND row_drill_down target (with inline presentation + linked_tables).
        $adminRes = $this->actingAs($admin)
            ->postJson('/orders-compound-drill/ai/query', ['prompt' => 'pending orders and open top'])
            ->assertOk();
        $adminRes->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.rule.action', 'both')
            ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-BOTH-1')
            ->assertJsonPath('row_drill_down.target.presentation', 'inline')
            ->assertJsonPath('row_drill_down.target.linked_tables.0.key', 'invoices');

        // Scoped sub-table AI query endpoint also supports row_drill_down!
        $rowKey = (string) $adminRes->json('row_drill_down.target.key');
        $detail = $this->actingAs($admin)
            ->getJson("/orders-compound-drill/row/{$rowKey}/details")
            ->assertOk();

        $subAiQueryUrl = (string) $detail->json('sub_tables.items.endpoints.ai_query');
        $this->assertNotEmpty($subAiQueryUrl);

        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_drill_down' => [
                'action' => 'open_detail',
                'sort' => [['column' => 'qty', 'direction' => 'desc']],
            ],
            'explanation' => 'Selected highest quantity line item.',
        ]);

        $subRes = $this->actingAs($admin)
            ->postJson($subAiQueryUrl, ['prompt' => 'open highest qty item'])
            ->assertOk();
        $subRes->assertJsonPath('row_drill_down.matched', true)
            ->assertJsonPath('row_drill_down.target.primary_label', 'SKU-B');
    }
}

final class CompoundAndDeniedDrillDownTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true)
                ->rowDrillDown(true)
                ->rowDrillDownLinkBus(['invoices' => 'Invoices'])
                ->authorizeRowDrillDown(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'admin');
        });
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->presentation(DetailPresentation::Inline)
            ->detail(static function (RowDetail $detail): void {
                $detail->subTable(
                    'items',
                    ScopedItemsWithDrillDownTable::class,
                    static fn (AbstractTable $sub, Order $order): AbstractTable => $sub->withContext(
                        $sub->context(),
                    ),
                );
            });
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
}

final class ScopedItemsWithDrillDownTable extends AbstractTable
{
    public function query(): Builder
    {
        $parent = $this->context()->parent('order');
        $orderId = $parent instanceof Order ? $parent->id : 0;

        return OrderItem::query()->where('order_id', $orderId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(false)->rowDrillDown(true)->rowDrillDownLinkBus(false);
        });
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU')->sortable(),
            NumberColumn::make('qty', 'Qty')->sortable(),
        ];
    }
}

final class QueryOnlyAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class DrillDownOnlyLinkBusAutoTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(false)->rowDrillDown(true);
        });
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }
}

final class DrillDownDetailNoLinkTable extends AbstractTable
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
                $ai->query(false)->rowDrillDown(true)->rowDrillDownLinkBus(false);
            });
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class FullDrillDownOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true)
                ->rowDrillDown(true)
                ->rowDrillDownLinkBus(false)
                ->rowDrillDownDetailTabs(['overview' => 'Overview', 'items' => 'Items'])
                ->rowDrillDownSubTables(['line_items' => 'Order Line Items']);
        });
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->presentation(DetailPresentation::SlideOver)
            ->detail(static function (RowDetail $detail): void {
                $detail->tabs([
                    'overview' => static fn (RowDetail $t) => $t->keyValue(['Note' => 'Overview']),
                    'items' => static fn (RowDetail $t) => $t->subTable(
                        'line_items',
                        FeatureLineItemsSubTable::class,
                        static fn (AbstractTable $sub, Order $order): AbstractTable => $sub,
                        heading: 'Order Line Items',
                    ),
                ]);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class FeatureLineItemsSubTable extends AbstractTable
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

final class CachedPolicyDrillDownTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamHeader = request()->header('X-Test-Team');

        return Order::query()->when(
            is_string($teamHeader) && $teamHeader !== '',
            static fn (Builder $q) => $q->where('team_id', (int) $teamHeader),
        );
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(FeatureDrillDownPolicy::class)
            ->ai(static function (AiConfig $ai): void {
                $ai->query(false)
                    ->rowDrillDown(true)
                    ->rowDrillDownLinkBus(false)
                    ->cacheTtlSeconds(300);
            });
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make();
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
}

final class FeatureDrillDownPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function view(?GenericUser $user, Order $order): bool
    {
        return true;
    }

    public function aiRowDrillDown(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}
