<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Enums\PaginationMode;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableLayoutOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_default_layout_options_are_serialized_in_schema_and_config_defaults_apply(): void
    {
        Order::create(['order_number' => 'ORD-LAY-1', 'status' => 'pending', 'amount_cents' => 100]);

        Route::table('/default-layout-orders', DefaultLayoutOrdersTable::class)->name('default.layout.orders');

        $response = $this->getJson('/default-layout-orders')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'offset')
            ->assertJsonPath('schema.auto_load_on_scroll', false)
            ->assertJsonPath('schema.top_scrollbar', false)
            ->assertJsonPath('schema.max_height', null);

        $schemaKeys = array_keys((array) $response->json('schema'));
        $paginationIndex = array_search('pagination_mode', $schemaKeys, true);
        $this->assertIsInt($paginationIndex);
        $this->assertSame('auto_load_on_scroll', $schemaKeys[$paginationIndex + 1] ?? null);
        $this->assertSame('top_scrollbar', $schemaKeys[$paginationIndex + 2] ?? null);
        $this->assertSame('max_height', $schemaKeys[$paginationIndex + 3] ?? null);

        config()->set('tabula.defaults.top_scrollbar', true);
        config()->set('tabula.defaults.max_height', 480);

        $configured = TableConfig::make();
        $this->assertTrue($configured->hasTopScrollbar());
        $this->assertSame('480px', $configured->getMaxHeight());

        config()->set('tabula.defaults.max_height', ' 65dvh ');
        $this->assertSame('65dvh', TableConfig::make()->getMaxHeight());

        foreach ([0, -10, '480px; background:red', 'calc(100vh)', false, ['480px']] as $malformedDefault) {
            config()->set('tabula.defaults.max_height', $malformedDefault);
            $this->assertNull(TableConfig::make()->getMaxHeight());
        }
    }

    public function test_configured_layout_options_serialize_into_json_and_inertia_schema(): void
    {
        Order::create(['order_number' => 'ORD-LAY-2', 'status' => 'completed', 'amount_cents' => 200]);

        Route::table('/custom-layout-orders', CustomLayoutOrdersTable::class)
            ->name('custom.layout.orders')
            ->withPage('Orders/Index');

        $this->getJson('/custom-layout-orders/data')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'load_more')
            ->assertJsonPath('schema.auto_load_on_scroll', true)
            ->assertJsonPath('schema.top_scrollbar', true)
            ->assertJsonPath('schema.max_height', '480px');

        $this->get('/custom-layout-orders', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.custom_layout_ordersTable.schema.auto_load_on_scroll', true)
            ->assertJsonPath('props.custom_layout_ordersTable.schema.top_scrollbar', true)
            ->assertJsonPath('props.custom_layout_ordersTable.schema.max_height', '480px');
    }

    public function test_max_height_normalizes_valid_inputs_and_rejects_invalid_values(): void
    {
        $config = TableConfig::make();

        $this->assertSame('480px', $config->maxHeight(480)->getMaxHeight());
        $this->assertSame('420px', $config->maxHeight('420px')->getMaxHeight());
        $this->assertSame('30.5rem', $config->maxHeight(' 30.5rem ')->getMaxHeight());
        $this->assertSame('25em', $config->maxHeight('25em')->getMaxHeight());
        $this->assertSame('70vh', $config->maxHeight('70vh')->getMaxHeight());
        $this->assertSame('80dvh', $config->maxHeight('80dvh')->getMaxHeight());
        $this->assertSame('90svh', $config->maxHeight('90svh')->getMaxHeight());
        $this->assertSame('100lvh', $config->maxHeight('100lvh')->getMaxHeight());
        $this->assertSame('85%', $config->maxHeight('85%')->getMaxHeight());
        $this->assertSame('40ch', $config->maxHeight('40ch')->getMaxHeight());
        $this->assertNull($config->maxHeight('')->getMaxHeight());
        $this->assertNull($config->maxHeight('   ')->getMaxHeight());
        $this->assertNull($config->maxHeight(null)->getMaxHeight());

        $this->assertFalse($config->topScrollbar(false)->hasTopScrollbar());
        $this->assertTrue($config->topScrollbar()->hasTopScrollbar());

        foreach ([
            0,
            -1,
            -480,
            '480',
            '-480px',
            'auto',
            '100vw',
            'calc(100vh - 80px)',
            '480px; color: red',
            'expression(alert(1))',
            'px',
        ] as $invalidHeight) {
            try {
                TableConfig::make()->maxHeight($invalidHeight);
                $this->fail('Expected InvalidArgumentException for maxHeight: '.var_export($invalidHeight, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

final class DefaultLayoutOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'default_layout_orders';
    }

    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
        ];
    }
}

final class CustomLayoutOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'custom_layout_orders';
    }

    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::LoadMore)
            ->autoLoadOnScroll()
            ->topScrollbar()
            ->maxHeight(480);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
        ];
    }
}
