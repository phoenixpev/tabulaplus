<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Actions\RowAction;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExpandableRowAndScopeTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_expandable_row_and_row_detail_builders(): void
    {
        $expandable = ExpandableRow::make()
            ->mode(ExpandMode::Eager)
            ->allowMultiple()
            ->presentation(DetailPresentation::SlideOver)
            ->drawerWidth('xl')
            ->detailComponent('app:order-drawer');

        $this->assertSame('tabula:expandable-row', $expandable->component());
        $this->assertSame(ExpandMode::Eager, $expandable->getMode());
        $this->assertTrue($expandable->allowsMultiple());
        $this->assertSame(DetailPresentation::SlideOver, $expandable->getPresentation());
        $this->assertSame('xl', $expandable->getDrawerWidth());
        $this->assertSame('app:order-drawer', $expandable->getDetailComponent());

        $props = $expandable->schemaProps(Request::create('/'));
        $this->assertSame([
            'mode' => 'eager',
            'allow_multiple' => true,
            'presentation' => 'slide_over',
            'drawer_width' => 'xl',
            'detail_component' => 'app:order-drawer',
        ], $props);

        $detail = RowDetail::make()
            ->heading('Order Summary')
            ->keyValue(['Reference' => 'ORD-100', 'Status' => 'pending'])
            ->stats([
                DetailStat::make('Total', '$42.00')->tone('success'),
            ], heading: 'Metrics')
            ->component('app:timeline', ['compact' => true])
            ->tabs([
                'items' => fn (RowDetail $tab): RowDetail => $tab->subTable(
                    'items',
                    UnitChildItemsTable::class,
                    heading: 'Line Items',
                ),
            ])
            ->actions([
                RowAction::make('reprint', 'Reprint'),
            ]);

        $this->assertSame('Order Summary', $detail->getHeading());
        $sections = $detail->toSectionsArray();
        $this->assertCount(4, $sections);
        $this->assertSame('fields', $sections[0]['type']);
        $this->assertArrayNotHasKey('title', $sections[0]);
        $this->assertSame('stats', $sections[1]['type']);
        $this->assertSame('Metrics', $sections[1]['title']);
        $this->assertSame('component', $sections[2]['type']);
        $this->assertSame('tabs', $sections[3]['type']);
        $this->assertNotNull($detail->getSubTable('items'));
        $this->assertNotNull($detail->findAction('reprint'));

        $this->expectException(InvalidArgumentException::class);
        ExpandableRow::make()->drawerWidth('huge');
    }

    public function test_scope_token_is_deterministic_bound_supports_key_rotation_and_enforces_depth(): void
    {
        $keyOne = 'base64:'.base64_encode(random_bytes(32));
        $keyTwo = 'base64:'.base64_encode(random_bytes(32));

        $encoderOne = new SubTableScopeToken($keyOne);
        $chain = [
            ['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_order_10'],
            ['type' => 'table_modal', 'key' => 'audit_modal', 'row_key' => 'tb1_item_99'],
        ];

        $tokenA = $encoderOne->encode($chain, 'orders', '{"team":"acme"}', maxDepth: 2);
        $tokenB = $encoderOne->encode($chain, 'orders', '{"team":"acme"}', maxDepth: 2);

        $this->assertStringStartsWith('tb_sc_', $tokenA);
        $this->assertSame($tokenA, $tokenB);
        $this->assertSame($chain, $encoderOne->decode($tokenA, 'orders', '{"team":"acme"}', maxDepth: 2));

        // Rotation fallback via previous_keys succeeds after primary APP_KEY changes.
        $encoderRotated = new SubTableScopeToken($keyTwo, [$keyOne]);
        $this->assertSame($chain, $encoderRotated->decode($tokenA, 'orders', '{"team":"acme"}', maxDepth: 2));

        // Cross-table replay is rejected.
        try {
            $encoderOne->decode($tokenA, 'invoices', '{"team":"acme"}', maxDepth: 2);
            $this->fail('Expected cross-table scope token to be rejected.');
        } catch (InvalidScopeTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
        }

        // Cross-route-scope replay is rejected.
        try {
            $encoderOne->decode($tokenA, 'orders', '{"team":"beta"}', maxDepth: 2);
            $this->fail('Expected cross-route-scope token to be rejected.');
        } catch (InvalidScopeTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
        }

        // Tampering is rejected.
        $tampered = substr($tokenA, 0, -2).'ZZ';

        try {
            $encoderOne->decode($tampered, 'orders', '{"team":"acme"}', maxDepth: 2);
            $this->fail('Expected tampered token to be rejected.');
        } catch (InvalidScopeTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
        }

        // Max nesting depth exceeded throws InvalidScopeTokenException.
        $this->expectException(InvalidScopeTokenException::class);
        $encoderOne->encode(
            [
                ['type' => 'sub_table', 'key' => 'a', 'row_key' => 'r1'],
                ['type' => 'sub_table', 'key' => 'b', 'row_key' => 'r2'],
                ['type' => 'sub_table', 'key' => 'c', 'row_key' => 'r3'],
            ],
            'orders',
            '',
            maxDepth: 2,
        );
    }

    public function test_eager_expandable_row_serializes_row_detail_and_isolates_child_sub_table_from_parent_query(): void
    {
        $orderA = Order::create(['order_number' => 'ORD-EAGER-1', 'status' => 'pending', 'amount_cents' => 100]);
        $orderB = Order::create(['order_number' => 'ORD-EAGER-2', 'status' => 'completed', 'amount_cents' => 200]);

        OrderItem::create(['order_id' => $orderA->id, 'sku' => 'SKU-A1', 'qty' => 2]);
        OrderItem::create(['order_id' => $orderB->id, 'sku' => 'SKU-B1', 'qty' => 5]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                ];
            }

            public function rowComponent(): ExpandableRow
            {
                return ExpandableRow::make()
                    ->mode(ExpandMode::Eager)
                    ->authorize(static fn (Order $order): bool => $order->status === 'pending')
                    ->detail(static function (RowDetail $detail, Order $order): void {
                        $detail
                            ->heading("Order {$order->order_number}")
                            ->subTable('items', UnitChildItemsTable::class, static function (UnitChildItemsTable $sub, Order $parent): void {
                                $sub->forOrder($parent->id);
                            });
                    });
            }
        };

        $request = Request::create('/orders', 'GET', [
            'sort' => 'order_number',
            'direction' => 'desc',
        ]);

        $payload = $table->toInertiaProp($request);

        $this->assertTrue($payload['schema']['capabilities']['row_expanding']);
        $this->assertCount(2, $payload['data']);

        // Sorted desc: ORD-EAGER-2 is row 0 (not expandable), ORD-EAGER-1 is row 1 (expandable).
        $rowZero = $payload['data'][0];
        $rowOne = $payload['data'][1];

        $this->assertFalse($rowZero['_expandable']);
        $this->assertArrayNotHasKey('detail', $rowZero['_component_props']['_row'] ?? []);

        $this->assertTrue($rowOne['_expandable']);
        $detail = $rowOne['_component_props']['_row']['detail'] ?? null;
        $this->assertIsArray($detail);
        $this->assertSame('Order ORD-EAGER-1', $detail['heading']);
        $this->assertArrayHasKey('items', $detail['sub_tables']);
        $this->assertCount(1, $detail['sub_tables']['items']['data']);
        $this->assertSame('SKU-A1', $detail['sub_tables']['items']['data'][0]['cells']['sku']);
    }

    public function test_scope_token_emits_byte_for_byte_baseline_vectors_and_handles_mid_process_key_rotation(): void
    {
        $key = 'base64:'.base64_encode(str_repeat('K', 32));
        $scopeToken = new SubTableScopeToken($key);

        $this->assertSame(
            'tb_sc_6E9aAcKWHyR_oJT89xl5qbSKUhz-MsMN47MrQ9vqZdFoRsp5oCNeEA5jJ1Q-VWP5wnfmci2aMJvZOgtJwB6wUvwkZCgWv2ma',
            $scopeToken->encode([['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_abc']], 'orders', '{"team":"acme"}', 2),
        );
        $this->assertSame(
            'tb_sc_zaaVz6w2T7gn--WCtrQLLDygz7qWrxpVVOHnEGIA1b8fOUm4U7cUKQlEDgZBmGYDBURdYtkVKTdxOyJYdUTt7AJToffKX29hdffnqjeslCHlNXtPiejhTKemOYXCFq6U5VKUCqo8urc5sQcCMITTZ2_hgcFp2veByBM',
            $scopeToken->encode([
                ['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_abc'],
                ['type' => 'table_modal', 'key' => 'audit', 'row_key' => ''],
            ], 'orders', '', 2),
        );

        $oldKey = 'base64:'.base64_encode(str_repeat('a', 32));
        $newKey = 'base64:'.base64_encode(str_repeat('b', 32));
        config()->set('app.key', $oldKey);
        config()->set('app.previous_keys', []);

        $live = new SubTableScopeToken;
        $chain = [['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_1']];
        $oldToken = $live->encode($chain, 'orders');

        config()->set('app.key', $newKey);
        config()->set('app.previous_keys', [$oldKey]);
        $newToken = $live->encode($chain, 'orders');

        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($chain, $live->decode($oldToken, 'orders'));
        $this->assertSame($chain, $live->decode($newToken, 'orders'));
    }
}

final class UnitChildItemsTable extends AbstractTable
{
    private ?int $orderId = null;

    public function forOrder(int $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function query(): Builder
    {
        $parent = $this->context()->parent('order');
        $id = $parent?->id ?? $this->orderId;

        return OrderItem::query()->when($id !== null, static fn (Builder $q) => $q->where('order_id', $id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->sortable(),
            NumberColumn::make('qty')->sortable(),
        ];
    }
}
