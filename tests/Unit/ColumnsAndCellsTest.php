<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\RowComponent;
use Tabula\Enums\Alignment;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PinPosition;
use Tabula\Enums\WrapMode;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

final class ColumnsAndCellsTest extends TestCase
{
    public function test_column_fluent_modifiers_and_schema_serialization(): void
    {
        $request = Request::create('/orders');

        $column = TextColumn::make('order_number', 'Order #')
            ->attribute('code')
            ->select(['code', 'id'])
            ->with('customer')
            ->sortable()
            ->nulls(NullsPosition::Last)
            ->coalesce('N/A')
            ->defaultSort('desc', 1)
            ->searchable()
            ->description('Merchant order code')
            ->unit('#')
            ->dynamic()
            ->alignCenter()
            ->toggleable(false)
            ->hiddenByDefault()
            ->pinnable()
            ->defaultPin(PinPosition::Left)
            ->resizable(false)
            ->wrap(WrapMode::Wrap)
            ->width('160px', '120px', '240px')
            ->monospace()
            ->copyable()
            ->emptyText('None')
            ->meta(['category' => 'identity']);

        $schema = $column->toSchema($request);

        $this->assertSame('order_number', $schema['key']);
        $this->assertSame('Order #', $schema['label']);
        $this->assertSame('code', $column->getAttribute());
        $this->assertSame(['code', 'id'], $column->getSelectColumns());
        $this->assertSame(['customer'], $column->getEagerLoads());
        $this->assertTrue($column->hasCoalesce());
        $this->assertSame('N/A', $column->getCoalesceValue());
        $this->assertTrue($column->hasDefaultSort());
        $this->assertSame('desc', $column->getDefaultSortDirection());
        $this->assertSame(1, $column->getDefaultSortPriority());
        $this->assertSame('Merchant order code', $schema['description']);
        $this->assertSame('#', $schema['unit']);
        $this->assertTrue($schema['dynamic']);
        $this->assertSame('center', $schema['align']);
        $this->assertTrue($schema['sortable']);
        $this->assertSame('last', $schema['nulls']);
        $this->assertTrue($schema['searchable']);
        $this->assertFalse($schema['toggleable']);
        $this->assertTrue($schema['hidden_by_default']);
        $this->assertTrue($schema['pinnable']);
        $this->assertSame('left', $schema['default_pin']);
        $this->assertFalse($schema['resizable']);
        $this->assertSame('wrap', $schema['wrap']);
        $this->assertSame('160px', $schema['width']);
        $this->assertSame('120px', $schema['min_width']);
        $this->assertSame('240px', $schema['max_width']);
        $this->assertSame(['category' => 'identity'], $schema['meta']);
        $this->assertSame([
            'name' => 'tabula:text',
            'props' => [
                'monospace' => true,
                'copyable' => true,
                'empty_text' => 'None',
            ],
            'interactions' => [],
        ], $schema['component']);
    }

    public function test_typed_columns_and_base_cells_serialize_props_and_values(): void
    {
        $request = Request::create('/orders');

        $number = NumberColumn::make('items_count')->decimals(2)->prefix('~')->suffix(' items')->locale('en-US');
        $this->assertSame(Alignment::Right, $number->getAlign());
        $this->assertSame(WrapMode::Nowrap, $number->getWrap());
        $this->assertSame(42, $number->getComponent()->serializeValue('42', []));
        $this->assertSame(42.5, $number->getComponent()->serializeValue('42.50', []));
        $this->assertNull($number->getComponent()->serializeValue(null, []));
        $this->assertSame([
            'decimals' => 2,
            'prefix' => '~',
            'suffix' => ' items',
            'locale' => 'en-US',
        ], $number->getComponent()->schemaProps($request));

        $money = MoneyColumn::make('amount_cents')->currency('EUR')->currencyColumn('currency')->inCents(true)->locale('de-DE');
        $this->assertSame([
            'decimals' => 0,
            'prefix' => null,
            'suffix' => null,
            'locale' => 'de-DE',
            'currency' => 'EUR',
            'currency_column' => 'currency',
            'in_cents' => true,
        ], $money->getComponent()->schemaProps($request));
        $this->assertSame(['currency' => 'JPY'], $money->getComponent()->rowProps(['currency' => 'JPY'], 1200, $request));
        $this->assertSame([], $money->getComponent()->rowProps(['currency' => null], 1200, $request));

        $date = DateColumn::make('ordered_at')->format('datetime')->timezone('America/New_York')->tooltipFormat('full');
        $dt = CarbonImmutable::parse('2026-12-04 13:00:00', 'America/New_York');
        $this->assertSame('2026-12-04T18:00:00+00:00', $date->getComponent()->serializeValue($dt, []));
        $this->assertNull($date->getComponent()->serializeValue(null, []));
        $this->assertSame([
            'format' => 'datetime',
            'timezone' => 'America/New_York',
            'tooltip_format' => 'full',
        ], $date->getComponent()->schemaProps($request));

        $bool = BooleanColumn::make('is_priority')->trueLabel('Urgent')->falseLabel('Standard');
        $this->assertSame(Alignment::Center, $bool->getAlign());
        $this->assertTrue($bool->getComponent()->serializeValue(1, []));
        $this->assertFalse($bool->getComponent()->serializeValue('false', []));
        $this->assertNull($bool->getComponent()->serializeValue(null, []));
        $this->assertSame(['true_label' => 'Urgent', 'false_label' => 'Standard'], $bool->getComponent()->schemaProps($request));

        $badge = BadgeColumn::make('tier')->colors(['vip' => 'success'])->labels(['vip' => 'VIP'])->defaultTone('info');
        $this->assertSame([
            'colors' => ['vip' => 'success'],
            'labels' => ['vip' => 'VIP'],
            'default_tone' => 'info',
        ], $badge->getComponent()->schemaProps($request));

        $enum = EnumColumn::make('status')
            ->enum(SampleOrderStatus::class)
            ->labels(['pending' => 'Awaiting Payment'])
            ->colors(['completed' => 'primary']);
        $enumProps = $enum->getComponent()->schemaProps($request);
        $this->assertSame('tabula:badge', $enum->getComponent()->component());
        $this->assertSame('Awaiting Payment', $enumProps['labels']['pending']);
        $this->assertSame('Finished', $enumProps['labels']['completed']);
        $this->assertSame('warning', $enumProps['colors']['pending']);
        $this->assertSame('primary', $enumProps['colors']['completed']);
        $this->assertSame('pending', $enum->getComponent()->serializeValue(SampleOrderStatus::Pending, []));

        // Plain BackedEnum without label()/tone() falls back to Str::headline() + color() if present.
        $plainEnum = EnumColumn::make('priority')->enum(SamplePriorityEnum::class);
        $plainProps = $plainEnum->getComponent()->schemaProps($request);
        $this->assertSame(['high_priority' => 'High Priority', 'normal' => 'Normal'], $plainProps['labels']);
        $this->assertSame(['high_priority' => 'danger'], $plainProps['colors']);
    }

    public function test_aggregate_columns_and_component_extensibility(): void
    {
        $count = CountColumn::make('items_count', 'Items')->relation('items')->sortable();
        $sum = SumColumn::make('paid_cents', 'Paid')->relation('payments', 'amount_cents')->money('USD', true)->sortable();
        $exists = ExistsColumn::make('has_invoice', 'Invoiced')->relation('invoice');

        $this->assertTrue($count->isSubqueryAlias());
        $this->assertTrue($sum->isSubqueryAlias());
        $this->assertTrue($exists->isSubqueryAlias());
        $this->assertInstanceOf(MoneyCell::class, $sum->getComponent());
        $this->assertInstanceOf(BooleanCell::class, $exists->getComponent());
        $this->assertInstanceOf(NumberCell::class, $count->getComponent());
        $this->assertInstanceOf(TextCell::class, Column::make('raw')->getComponent());
        $this->assertInstanceOf(DateCell::class, DateColumn::make('d')->getComponent());
        $this->assertInstanceOf(BadgeCell::class, BadgeColumn::make('b')->getComponent());
        $this->assertInstanceOf(EnumCell::class, EnumColumn::make('e')->getComponent());

        $visible = Column::make('secret')->visible(static fn (Request $r): bool => $r->query('admin') === '1');
        $this->assertFalse($visible->isVisible(Request::create('/')));
        $this->assertTrue($visible->isVisible(Request::create('/?admin=1')));

        $customRow = new class extends RowComponent
        {
            public function component(): string
            {
                return 'app:custom-row';
            }
        };
        $this->assertSame('app:custom-row', $customRow->component());
        $this->assertSame([], $customRow->schemaProps(Request::create('/')));

        $customCell = new class extends CellComponent
        {
            public function component(): string
            {
                return 'app:custom-cell';
            }
        };
        $this->assertSame('val', $customCell->serializeValue('val', []));
    }

    public function test_column_json_path_carbon_highlight_and_safe_relation_reflection_cache(): void
    {
        $col = DateColumn::make('shipped_at')
            ->jsonPath('meta->dates->shipped_at')
            ->highlightWhenPast('danger', 'Late');

        $row = ['meta' => ['dates' => ['shipped_at' => '2026-12-01T10:00:00Z']]];
        $extracted = $col->extractValue($row);
        $this->assertSame('2026-12-01T10:00:00Z', $extracted);

        $isoMeta = $col->resolveCellMeta($row, $extracted, 'America/New_York', '2026-12-08T12:00:00Z');
        $carbonUtc = CarbonImmutable::parse('2026-12-08T12:00:00Z')->setTimezone('UTC');
        $carbonNy = $carbonUtc->setTimezone('America/New_York');

        $this->assertSame($isoMeta, $col->resolveCellMeta($row, $extracted, 'America/New_York', $carbonUtc));
        $this->assertSame($isoMeta, $col->resolveCellMeta($row, $extracted, 'America/New_York', $carbonNy));
        $this->assertSame(['tone' => 'danger', 'tooltip' => 'Late'], $isoMeta);

        $order = new Order;
        $this->assertTrue(Column::isSafeRelationMethod($order, 'customer'));
        $this->assertTrue(Column::isSafeRelationMethod($order, 'items'));
        $this->assertFalse(Column::isSafeRelationMethod($order, 'delete'));
        $this->assertFalse(Column::isSafeRelationMethod($order, 'restore'));
        $this->assertFalse(Column::isSafeRelationMethod($order, 'forceDelete'));
        $this->assertFalse(Column::isSafeRelationMethod($order, 'save'));
        $this->assertFalse(Column::isSafeRelationMethod($order, 'lateDynamicCustomer'));

        Order::resolveRelationUsing('lateDynamicCustomer', static fn (Order $m) => $m->belongsTo(Customer::class, 'customer_id'));
        $this->assertTrue(Column::isSafeRelationMethod($order, 'lateDynamicCustomer'));

        // AbstractTable::name() memoizes named subclasses while skipping anonymous classes.
        $named = new NamedSampleOrdersTable;
        $this->assertSame('named_sample_orders', $named->name());
        $this->assertSame('named_sample_orders', (new NamedSampleOrdersTable)->name());
    }
}

final class NamedSampleOrdersTable extends AbstractTable
{
    public function columns(): array
    {
        return [];
    }
}

enum SampleOrderStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending Review',
            self::Completed => 'Finished',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Completed => 'success',
        };
    }
}

enum SamplePriorityEnum: string
{
    case HighPriority = 'high_priority';
    case Normal = 'normal';

    public function color(): ?string
    {
        return $this === self::HighPriority ? 'danger' : null;
    }
}
