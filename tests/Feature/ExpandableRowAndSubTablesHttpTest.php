<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\ModalAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\TableModalAction;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Payment;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExpandableRowAndSubTablesHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_row_details_and_scoped_sub_tables_support_full_endpoint_dispatch_depth_limits_and_security(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $orderA = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'ORD-EXP-1',
            'status' => 'pending',
            'amount_cents' => 2500,
        ]);
        $orderLocked = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'ORD-EXP-LOCK',
            'status' => 'locked',
            'amount_cents' => 1000,
        ]);
        $orderBeta = Order::create([
            'team_id' => $beta->id,
            'order_number' => 'ORD-BETA',
            'status' => 'pending',
            'amount_cents' => 3000,
        ]);

        $item1 = OrderItem::create(['order_id' => $orderA->id, 'sku' => 'WIDGET-1', 'qty' => 2]);
        $item2 = OrderItem::create(['order_id' => $orderA->id, 'sku' => 'GADGET-2', 'qty' => 4]);
        OrderItem::create(['order_id' => $orderBeta->id, 'sku' => 'OTHER-9', 'qty' => 1]);
        Payment::create(['order_id' => $orderA->id, 'amount_cents' => 2500, 'status' => 'paid']);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', ExpandableParentOrdersTable::class)->name('team.orders');

        $list = $this->getJson('/teams/acme/orders');
        $list->assertOk()
            ->assertJsonPath('schema.capabilities.row_expanding', true)
            ->assertJsonPath('endpoints.row_details', '/teams/acme/orders/row/{rowKey}/details')
            ->assertJsonPath('endpoints.scoped', '/teams/acme/orders/scoped/{scope}');

        $rows = $list->json('data');
        $keyA = $rows[0]['cells']['order_number'] === 'ORD-EXP-1' ? $rows[0]['_key'] : $rows[1]['_key'];
        $keyLocked = $rows[0]['cells']['order_number'] === 'ORD-EXP-LOCK' ? $rows[0]['_key'] : $rows[1]['_key'];

        $this->assertTrue($rows[0]['cells']['order_number'] === 'ORD-EXP-1' ? $rows[0]['_expandable'] : $rows[1]['_expandable']);
        $this->assertFalse($rows[0]['cells']['order_number'] === 'ORD-EXP-LOCK' ? $rows[0]['_expandable'] : $rows[1]['_expandable']);

        // Locked row fails ExpandableRow::authorize -> 403.
        $this->getJson("/teams/acme/orders/row/{$keyLocked}/details")
            ->assertStatus(403);

        // Authorized row returns complete RowDetail + child sub_table InitialPayload with scoped endpoints.
        $details = $this->getJson("/teams/acme/orders/row/{$keyA}/details");
        $details->assertOk()
            ->assertJsonPath('row_key', $keyA)
            ->assertJsonPath('heading', 'Order ORD-EXP-1')
            ->assertJsonPath('sections.0.type', 'fields')
            ->assertJsonPath('sections.1.type', 'stats')
            ->assertJsonPath('sections.2.type', 'sub_table')
            ->assertJsonPath('actions.0.key', 'mark_reviewed')
            ->assertJsonPath('sub_tables.items.schema.name', 'scoped_order_items')
            ->assertJsonPath('sub_tables.items.endpoints.page', null)
            ->assertJsonCount(2, 'sub_tables.items.data');

        $scopedGetUrl = (string) $details->json('sub_tables.items.endpoints.get');
        $scopedSetUrl = (string) $details->json('sub_tables.items.endpoints.set');
        $scopedActionUrl = (string) $details->json('sub_tables.items.endpoints.action');
        $scopedExportUrl = (string) $details->json('sub_tables.items.endpoints.export');
        $scopedFilterOptsUrl = (string) $details->json('sub_tables.items.endpoints.filter_options');
        $scopedRowDetailsTemplate = (string) $details->json('sub_tables.items.endpoints.row_details');

        $this->assertStringContainsString('/teams/acme/orders/scoped/tb_sc_', $scopedGetUrl);

        // 1. Scoped GET supports sort/filter/search strictly within parent order items.
        $this->getJson($scopedGetUrl.'?sort=sku&direction=desc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.cells.sku', 'WIDGET-1')
            ->assertJsonPath('data.1.cells.sku', 'GADGET-2');

        // 2. Scoped SET supports inline editing of child OrderItem.
        $childRows = $details->json('sub_tables.items.data');
        $item1Key = $childRows[0]['cells']['sku'] === 'WIDGET-1' ? $childRows[0]['_key'] : $childRows[1]['_key'];

        $this->postJson($scopedSetUrl, [
            'operation' => 'component_interaction',
            'row_key' => $item1Key,
            'column' => 'qty',
            'interaction' => 'update',
            'payload' => ['value' => 9],
        ])->assertOk()->assertJsonPath('row.cells.qty', 9);
        $this->assertSame(9, $item1->fresh()->qty);

        // 3. Scoped ACTION supports child row action.
        $this->postJson($scopedActionUrl, [
            'scope' => 'row',
            'action' => 'double_qty',
            'row_key' => $item1Key,
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(18, $item1->fresh()->qty);

        // 4. Scoped EXPORT streams CSV cleanly.
        $this->post($scopedExportUrl, [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['sku', 'qty'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        // 5. Scoped FILTER.OPTIONS resolves parent-scoped values only.
        $optsUrl = str_replace('{filter}', 'sku', $scopedFilterOptsUrl);
        $this->getJson($optsUrl)
            ->assertOk()
            ->assertJsonCount(2, 'options')
            ->assertJsonMissing(['value' => 'OTHER-9']);

        // 6. Detail panel action (scope: "detail") succeeds on expandable row, denied on non-expandable row.
        $this->postJson('/teams/acme/orders/action', [
            'scope' => 'detail',
            'action' => 'mark_reviewed',
            'row_key' => $keyA,
            'input' => [],
        ])->assertOk()->assertJsonPath('message', 'Reviewed ORD-EXP-1');
        $this->assertSame('reviewed', $orderA->fresh()->status);

        $this->postJson('/teams/acme/orders/action', [
            'scope' => 'detail',
            'action' => 'mark_reviewed',
            'row_key' => $keyLocked,
            'input' => [],
        ])->assertStatus(403);

        // 7. TableModalAction returns scoped child table endpoints as well.
        $modalRes = $this->getJson("/teams/acme/orders/action/payments_modal/modal?row_key={$keyA}");
        $modalRes->assertOk()
            ->assertJsonPath('schema.name', 'scoped_order_payments')
            ->assertJsonCount(1, 'data');
        $modalScopedGet = (string) $modalRes->json('endpoints.get');
        $this->getJson($modalScopedGet)->assertOk()->assertJsonCount(1, 'data');

        // 8. Level-2 nesting works when max_nesting_depth = 2, and depth 3 is rejected.
        $lvl2DetailsUrl = str_replace('{rowKey}', $item1Key, $scopedRowDetailsTemplate);
        $lvl2Details = $this->getJson($lvl2DetailsUrl);
        $lvl2Details->assertOk()
            ->assertJsonPath('sub_tables.payments.schema.name', 'scoped_order_payments')
            ->assertJsonCount(1, 'sub_tables.payments.data');
        $lvl2ScopedGet = (string) $lvl2Details->json('sub_tables.payments.endpoints.get');
        $this->getJson($lvl2ScopedGet)->assertOk()->assertJsonCount(1, 'data');

        // Depth 3 manually minted token exceeds max_nesting_depth=2 -> 403.
        $scopeTokenHelper = $this->app->make(SubTableScopeToken::class);
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $rootTable = $this->app->make(ExpandableParentOrdersTable::class)->withRouteParams(['team' => $acme]);
        $depth3Token = $scopeTokenHelper->encode([
            ['type' => 'sub_table', 'key' => 'items', 'row_key' => $keyA],
            ['type' => 'sub_table', 'key' => 'payments', 'row_key' => $item1Key],
            ['type' => 'sub_table', 'key' => 'payments', 'row_key' => (string) $item2->id],
        ], $encoders->tableScope($rootTable), $encoders->routeScope($rootTable), maxDepth: 3);

        $this->getJson("/teams/acme/orders/scoped/{$depth3Token}")
            ->assertStatus(403);

        // 9. Tampered scope token -> 403; cross-team replay -> 403; undeclared sub_table key -> 404.
        $this->getJson('/teams/acme/orders/scoped/tb_sc_invalid_token_here')
            ->assertStatus(403);

        $tokenOnly = basename($scopedGetUrl);
        $this->getJson("/teams/beta/orders/scoped/{$tokenOnly}")
            ->assertStatus(403);

        $undeclaredToken = $scopeTokenHelper->encode([
            ['type' => 'sub_table', 'key' => 'non_existent_sub', 'row_key' => $keyA],
        ], $encoders->tableScope($rootTable), $encoders->routeScope($rootTable));
        $this->getJson("/teams/acme/orders/scoped/{$undeclaredToken}")
            ->assertStatus(404);
    }

    public function test_previous_app_key_rotation_verifies_existing_scope_token(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $order = Order::create(['team_id' => $acme->id, 'order_number' => 'ORD-ROT', 'status' => 'pending']);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'ROT-1', 'qty' => 1]);

        Route::model('team', Team::class);
        Route::table('/rot/teams/{team}/orders', ExpandableParentOrdersTable::class)->name('rot.team.orders');

        $oldKey = 'base64:'.base64_encode(random_bytes(32));
        config()->set('app.key', $oldKey);

        $list = $this->getJson('/rot/teams/acme/orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');
        $details = $this->getJson("/rot/teams/acme/orders/row/{$rowKey}/details")->assertOk();
        $scopedGet = (string) $details->json('sub_tables.items.endpoints.get');

        // Rotate APP_KEY while preserving previous_keys.
        $newKey = 'base64:'.base64_encode(random_bytes(32));
        config()->set('app.key', $newKey);
        config()->set('app.previous_keys', [$oldKey]);

        $this->getJson($scopedGet)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_detail_modals_and_scoped_table_modal_enforce_row_key_and_intermediate_chain_auth(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $order = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'ORD-SEC-1',
            'status' => 'pending',
            'amount_cents' => 1500,
        ]);
        $item = OrderItem::create(['order_id' => $order->id, 'sku' => 'SEC-ITEM-1', 'qty' => 2]);
        Payment::create(['order_id' => $order->id, 'amount_cents' => 1500, 'status' => 'paid']);

        Route::model('team', Team::class);
        Route::table('/sec/teams/{team}/orders', ExpandableParentOrdersTable::class)->name('sec.team.orders');

        $list = $this->getJson('/sec/teams/acme/orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        // 1. Detail modal requires row_key -> 404 without row_key, 200 with row_key.
        $this->getJson('/sec/teams/acme/orders/action/detail_modal/modal')
            ->assertStatus(404);
        $this->getJson("/sec/teams/acme/orders/action/detail_modal/modal?row_key={$rowKey}")
            ->assertOk()
            ->assertJsonPath('order_number', 'ORD-SEC-1');

        // Soft-deleted row respects includesTrashed on detail modal.
        $order->delete();
        $this->getJson("/sec/teams/acme/orders/action/detail_modal/modal?row_key={$rowKey}")
            ->assertStatus(404);
        $this->getJson("/sec/teams/acme/orders/action/trashed_detail_modal/modal?row_key={$rowKey}")
            ->assertOk()
            ->assertJsonPath('order_number', 'ORD-SEC-1');
        $order->restore();

        // 2. Header TableModalAction works without row_key and via scoped endpoint with row_key=''.
        $headerModal = $this->getJson('/sec/teams/acme/orders/action/header_payments_modal/modal')->assertOk();
        $headerScopedGet = (string) $headerModal->json('endpoints.get');
        $this->getJson($headerScopedGet)->assertOk()->assertJsonCount(1, 'data');

        // Header TableModalAction is NOT matched when row_key is supplied.
        $this->getJson("/sec/teams/acme/orders/action/header_payments_modal/modal?row_key={$rowKey}")
            ->assertStatus(404);

        // 3. Minted tb_sc_... table_modal tokens enforce strict header-vs-row scope and reject bulkActions().
        $scopeTokenHelper = $this->app->make(SubTableScopeToken::class);
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $rootTable = $this->app->make(ExpandableParentOrdersTable::class)->withRouteParams(['team' => $acme]);
        $tableScope = $encoders->tableScope($rootTable);
        $routeScope = $encoders->routeScope($rootTable);

        // Row modal with empty row_key -> 404.
        $rowModalEmptyKeyToken = $scopeTokenHelper->encode([
            ['type' => 'table_modal', 'key' => 'payments_modal', 'row_key' => ''],
        ], $tableScope, $routeScope);
        $this->getJson("/sec/teams/acme/orders/scoped/{$rowModalEmptyKeyToken}")
            ->assertStatus(404);

        // Header modal with non-empty row_key -> 404.
        $headerModalWithRowKeyToken = $scopeTokenHelper->encode([
            ['type' => 'table_modal', 'key' => 'header_payments_modal', 'row_key' => $rowKey],
        ], $tableScope, $routeScope);
        $this->getJson("/sec/teams/acme/orders/scoped/{$headerModalWithRowKeyToken}")
            ->assertStatus(404);

        // Bulk modal with or without row_key -> 404.
        $bulkModalNoKeyToken = $scopeTokenHelper->encode([
            ['type' => 'table_modal', 'key' => 'bulk_payments_modal', 'row_key' => ''],
        ], $tableScope, $routeScope);
        $this->getJson("/sec/teams/acme/orders/scoped/{$bulkModalNoKeyToken}")
            ->assertStatus(404);

        $bulkModalWithKeyToken = $scopeTokenHelper->encode([
            ['type' => 'table_modal', 'key' => 'bulk_payments_modal', 'row_key' => $rowKey],
        ], $tableScope, $routeScope);
        $this->getJson("/sec/teams/acme/orders/scoped/{$bulkModalWithKeyToken}")
            ->assertStatus(404);

        // 4. Intermediate table authorization in depth-2 chain denies access -> 403!
        Route::table('/chain-deny/orders', IntermediateDenyRootTable::class)->name('chain.deny.orders');
        $chainList = $this->getJson('/chain-deny/orders')->assertOk();
        $chainRowKey = (string) $chainList->json('data.0._key');
        $chainRoot = $this->app->make(IntermediateDenyRootTable::class);
        $itemTable = $this->app->make(IntermediateDeniedItemsTable::class);
        $itemRowKey = $encoders->encoder($itemTable->resolveConfig()->getRowKeyEncoder())->encode(
            $item->id,
            $encoders->tableScope($itemTable),
            $encoders->routeScope($itemTable),
            $encoders->actorScope(Request::create('/')),
        );

        $depth2BlockedToken = $scopeTokenHelper->encode([
            ['type' => 'sub_table', 'key' => 'items', 'row_key' => $chainRowKey],
            ['type' => 'sub_table', 'key' => 'payments', 'row_key' => $itemRowKey],
        ], $encoders->tableScope($chainRoot), $encoders->routeScope($chainRoot));

        $this->getJson("/chain-deny/orders/scoped/{$depth2BlockedToken}")
            ->assertStatus(403);
    }
}

final class ExpandableParentOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return Order::query()->when($team instanceof Team, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
        ];
    }

    public function headerActions(): array
    {
        return [
            TableModalAction::make('header_payments_modal', 'All Payments')
                ->table(ScopedOrderPaymentsTable::class),
        ];
    }

    public function rowActions(): array
    {
        return [
            TableModalAction::make('payments_modal', 'Payments')
                ->table(ScopedOrderPaymentsTable::class, static function (ScopedOrderPaymentsTable $sub, Order $order): void {
                    $sub->forOrderId($order->id);
                }, DetailPresentation::SlideOver, 'xl'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            TableModalAction::make('bulk_payments_modal', 'Bulk Payments')
                ->table(ScopedOrderPaymentsTable::class),
        ];
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()
            ->presentation(DetailPresentation::SlideOver)
            ->drawerWidth('xl')
            ->authorize(static fn (Order $order): bool => $order->status !== 'locked')
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail
                    ->heading("Order {$order->order_number}")
                    ->keyValue(['Status' => $order->status])
                    ->stats([DetailStat::make('Amount', $order->amount_cents)])
                    ->actions([
                        RowAction::make('mark_reviewed', 'Mark Reviewed')
                            ->handle(static function (Order $row): ActionResult {
                                $row->update(['status' => 'reviewed']);

                                return ActionResult::success("Reviewed {$row->order_number}")->refreshRow($row);
                            }),
                        ModalAction::make('detail_modal', 'Detail Modal')
                            ->modal('app:detail-modal', DetailPresentation::Modal, [], lazyProps: static fn (Order $row): array => [
                                'order_number' => $row->order_number,
                            ]),
                        TrashedModalAction::make('trashed_detail_modal', 'Trashed Detail Modal')
                            ->modal('app:detail-modal', DetailPresentation::Modal, [], lazyProps: static fn (Order $row): array => [
                                'order_number' => $row->order_number,
                            ]),
                    ])
                    ->subTable('items', ScopedOrderItemsTable::class, static function (ScopedOrderItemsTable $sub, Order $parent): void {
                        $sub->forOrderId($parent->id);
                    }, heading: 'Line Items');
            });
    }
}

final class ScopedOrderItemsTable extends AbstractTable
{
    private ?int $orderId = null;

    public function forOrderId(int $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function query(): Builder
    {
        /** @var Order|null $parent */
        $parent = $this->context()->parent('order');
        $orderId = $parent?->id ?? $this->orderId;

        return OrderItem::query()->when($orderId !== null, static fn (Builder $q) => $q->where('order_id', $orderId));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->sortable(),
            NumberColumn::make('qty')->sortable()->component(EditableNumberCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('sku')->optionsFromQuery()->searchable(),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('double_qty', 'Double Qty')
                ->handle(static function (OrderItem $item): ActionResult {
                    $item->update(['qty' => $item->qty * 2]);

                    return ActionResult::success('Doubled')->refreshRow($item);
                }),
        ];
    }

    public function export(): ExportConfig
    {
        return ExportConfig::make();
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, OrderItem $item): void {
            $detail
                ->heading("Item {$item->sku}")
                ->subTable('payments', ScopedOrderPaymentsTable::class, static function (ScopedOrderPaymentsTable $sub) use ($item): void {
                    $sub->forOrderId($item->order_id);
                });
        });
    }
}

final class ScopedOrderPaymentsTable extends AbstractTable
{
    private ?int $orderId = null;

    public function forOrderId(int $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function query(): Builder
    {
        /** @var Order|null $order */
        $order = $this->context()->parent('order');
        /** @var OrderItem|null $item */
        $item = $this->context()->parent('order_item');
        $id = $item?->order_id ?? $order?->id ?? $this->orderId;

        return Payment::query()->when($id !== null, static fn (Builder $q) => $q->where('order_id', $id));
    }

    public function columns(): array
    {
        return [
            NumberColumn::make('amount_cents')->sortable(),
            TextColumn::make('status')->sortable(),
        ];
    }
}

final class IntermediateDenyRootTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', IntermediateDeniedItemsTable::class);
        });
    }
}

final class IntermediateDeniedItemsTable extends AbstractTable
{
    public function query(): Builder
    {
        return OrderItem::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('sku')];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(DenyAllPolicy::class);
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('payments', IntermediateAllowedPaymentsTable::class);
        });
    }
}

final class IntermediateAllowedPaymentsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Payment::query();
    }

    public function columns(): array
    {
        return [NumberColumn::make('amount_cents')];
    }
}

final class DenyAllPolicy
{
    public function viewAny(mixed $user = null): bool
    {
        return false;
    }
}

final class TrashedModalAction extends ModalAction
{
    public function includesTrashed(): bool
    {
        return true;
    }
}
