<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\LazyCollection;
use Tabula\AbstractTable;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Events\TableQueryExecuted;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Invoice;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Payment;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class EloquentQueryExecutionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_eloquent_data_source_capabilities_aggregates_cursor_summarize_find_row_and_distinct_options(): void
    {
        $alice = Customer::create(['name' => 'Alice', 'email' => 'alice@example.com', 'country' => 'US']);
        $bob = Customer::create(['name' => 'Bob', 'email' => 'bob@example.com', 'country' => 'CA']);

        $o1 = Order::create(['customer_id' => $alice->id, 'order_number' => 'ORD-10', 'status' => 'pending', 'amount_cents' => 1500]);
        $o2 = Order::create(['customer_id' => $bob->id, 'order_number' => 'ORD-20', 'status' => 'completed', 'amount_cents' => 3500]);
        $o3 = Order::create(['customer_id' => $alice->id, 'order_number' => 'ORD-30', 'status' => 'pending', 'amount_cents' => 2000]);

        OrderItem::create(['order_id' => $o1->id, 'sku' => 'S1', 'qty' => 1]);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'S2', 'qty' => 2]);
        Payment::create(['order_id' => $o1->id, 'amount_cents' => 1200]);
        Payment::create(['order_id' => $o1->id, 'amount_cents' => 300]);
        Invoice::create(['order_id' => $o1->id, 'invoice_number' => 'INV-1']);

        $table = new OrdersShowcaseTable;
        $this->assertSame('orders_showcase', $table->name());

        $dataSource = new EloquentDataSource($table, $this->app->make(TableQueryEngine::class));
        $caps = $dataSource->capabilities();
        $this->assertEquals(DataSourceCapabilities::all(), $caps);

        $request = Request::create('/orders');
        $config = $table->resolveConfig();
        $state = new TableQueryState(sort: [new SortClause('order_number', 'asc')]);
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $table->columns(),
            visibleFilters: $table->filters(),
        );

        // Execute preserves selective columns + withCount/withSum/withExists!
        $result = $dataSource->execute($context);
        $this->assertCount(3, $result->rows);
        $first = $result->rows->firstOrFail();
        $this->assertSame(2, (int) $first->items_count);
        $this->assertSame(1500, (int) $first->paid_cents);
        $this->assertTrue((bool) $first->has_invoice);
        $this->assertTrue($first->relationLoaded('customer'));

        // findRow resolves through scoped table query.
        $found = $dataSource->findRow((string) $o2->id, $context);
        $this->assertNotNull($found);
        $this->assertSame('ORD-20', $found->order_number);

        // cursor() returns LazyCollection preserving eager loads and ORDER BY.
        $cursor = $dataSource->cursor($context);
        $this->assertInstanceOf(LazyCollection::class, $cursor);
        $cursorIds = $cursor->pluck('id')->all();
        $this->assertSame([$o1->id, $o2->id, $o3->id], $cursorIds);

        // summarize() runs batched aggregates ignoring limit/offset/orders.
        $summaries = $dataSource->summarize($context, [
            'total_amount' => ['column' => 'amount_cents', 'aggregate' => 'sum'],
            'avg_amount' => ['column' => 'amount_cents', 'aggregate' => 'avg'],
            'order_count' => ['column' => '*', 'aggregate' => 'count'],
        ]);
        $this->assertSame(7000, $summaries['total_amount']);
        $this->assertSame(3, $summaries['order_count']);
        $this->assertEqualsWithDelta(2333.33, (float) $summaries['avg_amount'], 0.5);

        // distinctOptions() queries distinct non-null values with search.
        $options = $dataSource->distinctOptions($context, 'status', 'pend', 10);
        $this->assertSame([['value' => 'pending', 'label' => 'pending']], $options);

        // M1 stubbed methods return [].
        $this->assertSame([], $dataSource->groupCounts($context, new \stdClass, []));
        $this->assertSame([], $dataSource->tabCounts($context, []));
        $this->assertSame([], $dataSource->chartSeries($context, []));
    }

    public function test_dispatches_table_query_executed_event_and_executes_lifecycle_hooks(): void
    {
        Event::fake([TableQueryExecuted::class]);

        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'completed', 'amount_cents' => 2000]);

        $table = new OrdersShowcaseTable;
        $request = Request::create('/orders');

        $payload = $table->toInertiaProp($request);
        $this->assertCount(1, $payload['data']); // beforeQuery filters status = 'pending' when X-Only-Pending? No, verify hook directly:
        $this->assertSame('ORD-1', $payload['data'][0]['cells']['order_number']);
        $this->assertSame('hooked', $payload['data'][0]['meta']['lifecycle']);

        Event::assertDispatched(TableQueryExecuted::class, static function (TableQueryExecuted $event): bool {
            return $event->tableClass === OrdersShowcaseTable::class
                && $event->tableName === 'orders_showcase'
                && $event->endpoint === 'inertia'
                && $event->rowCount === 1
                && $event->queryCount >= 1;
        });

        // Respects observability.events = false.
        Event::fake([TableQueryExecuted::class]);
        config()->set('tabula.observability.events', false);
        $table->toInertiaProp($request);
        Event::assertNotDispatched(TableQueryExecuted::class);
    }
}

final class OrdersShowcaseTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->select(['id', 'customer_id', 'order_number', 'status', 'amount_cents', 'updated_at']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->select(['notes'])->with('customer')->sortable(),
            CountColumn::make('items_count')->relation('items'),
            SumColumn::make('paid_cents')->relation('payments', 'amount_cents')->money(),
            ExistsColumn::make('has_invoice')->relation('invoice'),
        ];
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        if ($context->endpoint === 'inertia') {
            $query->where('status', 'pending');
        }
    }

    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        return ['lifecycle' => 'hooked'];
    }

    public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
    {
        $serializedRow['meta']['lifecycle'] = $context->pageData('lifecycle');

        return $serializedRow;
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([10, 25]);
    }
}
