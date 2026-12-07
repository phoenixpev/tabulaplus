<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TablePrefill;
use Tabula\Query\TableRequestValidator;
use Tabula\Snapshots\SnapshotManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\TableViewMode;

final class UnlimitedPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $migration = require __DIR__.'/../../database/migrations/create_tabula_shareable_snapshots_table.php.stub';
        $migration->up();
    }

    public function test_default_null_max_page_allows_high_page_numbers_on_json_and_inertia_page_endpoints(): void
    {
        Order::create(['order_number' => 'ORD-UNLIM-1', 'status' => 'pending', 'amount_cents' => 100]);

        Route::table('/unlimited-orders', UnlimitedPageOrdersTable::class)->name('unlimited.orders');
        Route::table('/unlimited-orders-page', UnlimitedPageOrdersTable::class)
            ->name('unlimited.orders.page')
            ->withPage('Orders/Index');

        foreach ([68600, 1000000] as $page) {
            $this->getJson('/unlimited-orders?page='.$page)
                ->assertOk()
                ->assertJsonPath('state.page', $page)
                ->assertJsonPath('meta.current_page', $page);

            $this->get('/unlimited-orders-page?page='.$page, ['X-Inertia' => 'true'])
                ->assertOk()
                ->assertJsonPath('component', 'Orders/Index')
                ->assertJsonPath('props.unlimited_ordersTable.state.page', $page)
                ->assertJsonPath('props.unlimited_ordersTable.meta.current_page', $page);
        }

        $this->getJson('/unlimited-orders?page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page']);
    }

    public function test_snapshot_and_persisted_state_preserve_high_page_without_clamping_when_max_page_is_null(): void
    {
        Order::create(['order_number' => 'ORD-STATE-1', 'status' => 'pending', 'amount_cents' => 250]);

        config()->set('tabula.state.driver', 'session');
        config()->set('tabula.state.drivers.session.persist_page', true);

        Route::table('/unlimited-state-orders', UnlimitedPageOrdersTable::class)->name('unlimited.state.orders');
        Route::table('/capped-state-orders', CappedPageOrdersTable::class)->name('capped.state.orders');

        $snapshotResponse = $this->postJson('/unlimited-state-orders/set', [
            'operation' => 'create_snapshot',
            'state' => ['page' => 75000],
        ])->assertStatus(201)->assertJsonPath('ok', true);

        $snapshotUrl = (string) $snapshotResponse->json('url');
        $this->assertNotSame('', $snapshotUrl);

        $this->getJson($snapshotUrl)
            ->assertOk()
            ->assertJsonPath('state.page', 75000)
            ->assertJsonPath('meta.current_page', 75000);

        $this->postJson('/unlimited-state-orders/set', [
            'operation' => 'persist_state',
            'state' => ['page' => 75000],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->getJson('/unlimited-state-orders')
            ->assertOk()
            ->assertJsonPath('state.page', 75000)
            ->assertJsonPath('meta.current_page', 75000);

        $cappedSnapshotResponse = $this->postJson('/capped-state-orders/set', [
            'operation' => 'create_snapshot',
            'state' => ['page' => 75000],
        ])->assertStatus(201)->assertJsonPath('ok', true);

        $this->getJson((string) $cappedSnapshotResponse->json('url'))
            ->assertOk()
            ->assertJsonPath('state.page', 500)
            ->assertJsonPath('meta.current_page', 500);
    }

    public function test_explicit_max_page_cap_still_enforces_upper_limit_on_validation(): void
    {
        Order::create(['order_number' => 'ORD-CAP-1', 'status' => 'pending', 'amount_cents' => 300]);

        Route::table('/capped-orders', CappedPageOrdersTable::class)->name('capped.orders');

        $this->getJson('/capped-orders?page=500')
            ->assertOk()
            ->assertJsonPath('state.page', 500)
            ->assertJsonPath('meta.current_page', 500);

        $this->getJson('/capped-orders?page=501')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page']);
    }

    public function test_prefill_page_respects_nullable_and_capped_max_page(): void
    {
        Order::create(['order_number' => 'ORD-PREFILL-1', 'status' => 'pending', 'amount_cents' => 400]);

        Route::table('/unlimited-prefill-orders', UnlimitedPageOrdersTable::class)
            ->name('unlimited.prefill.orders')
            ->withPage('Orders/Index')
            ->prefill(static fn (): TablePrefill => TablePrefill::make()->withPage(75000));

        Route::table('/capped-prefill-orders', CappedPageOrdersTable::class)
            ->name('capped.prefill.orders')
            ->withPage('Orders/Index')
            ->prefill(static fn (): TablePrefill => TablePrefill::make()->withPage(75000));

        $this->get('/unlimited-prefill-orders', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.unlimited_ordersTable.state.page', 75000)
            ->assertJsonPath('props.unlimited_ordersTable.meta.current_page', 75000);

        $this->get('/capped-prefill-orders', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.capped_ordersTable.state.page', 1)
            ->assertJsonPath('props.capped_ordersTable.meta.current_page', 1);
    }

    public function test_overflowing_page_returns_422_never_500_across_offset_simple_and_capped_count_strategies(): void
    {
        Order::create(['order_number' => 'ORD-OVF-1', 'status' => 'pending', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-OVF-2', 'status' => 'pending', 'amount_cents' => 200]);

        Route::table('/overflow-offset', UnlimitedPageOrdersTable::class)->name('overflow.offset');
        Route::table('/overflow-simple', SimpleUnlimitedPageOrdersTable::class)->name('overflow.simple');
        Route::table('/overflow-capped', CappedCountUnlimitedPageOrdersTable::class)->name('overflow.capped');

        foreach (['/overflow-offset', '/overflow-simple', '/overflow-capped'] as $endpoint) {
            foreach (['9223372036854775807', '1000000000000000000', '99999999999999999999', '1e20', '1.5'] as $badPage) {
                $this->getJson($endpoint.'?page='.$badPage)
                    ->assertStatus(422)
                    ->assertJsonValidationErrors(['page']);
            }

            foreach ([68600, 1000000] as $safePage) {
                $this->getJson($endpoint.'?page='.$safePage)
                    ->assertOk()
                    ->assertJsonPath('state.page', $safePage)
                    ->assertJsonPath('meta.current_page', $safePage);
            }
        }

        // Safe ceiling depends on effective per_page: intdiv(PHP_INT_MAX, 10) fails when per_page=50.
        $maxForTen = intdiv(PHP_INT_MAX, 10);

        $this->getJson('/overflow-offset?page='.$maxForTen.'&per_page=10')
            ->assertOk()
            ->assertJsonPath('state.page', $maxForTen);

        $this->getJson('/overflow-offset?page='.$maxForTen.'&per_page=50')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page']);
    }

    public function test_web_page_visit_strips_overflowing_page_and_sanitizes_prefill_page(): void
    {
        Order::create(['order_number' => 'ORD-WEB-OVF-1', 'status' => 'pending', 'amount_cents' => 150]);

        Route::table('/web-overflow-orders', UnlimitedPageOrdersTable::class)
            ->name('web.overflow.orders')
            ->withPage('Orders/Index');

        foreach (['9223372036854775807', '1000000000000000000', '99999999999999999999', '1e20'] as $badPage) {
            $this->get('/web-overflow-orders?page='.$badPage, ['X-Inertia' => 'true'])
                ->assertOk()
                ->assertJsonPath('props.unlimited_ordersTable.state.page', 1)
                ->assertJsonPath('props.unlimited_ordersTable.meta.current_page', 1);
        }

        config()->set('tabula.defaults.invalid_web_query_behavior', 'redirect');
        $this->get('/web-overflow-orders?page=9223372036854775807&search=ORD', ['X-Inertia' => 'true'])
            ->assertRedirect('/web-overflow-orders?search=ORD');
        config()->set('tabula.defaults.invalid_web_query_behavior', 'fallback');

        $maxForTen = intdiv(PHP_INT_MAX, 10);

        Route::table('/prefill-overflow-orders', UnlimitedPageOrdersTable::class)
            ->name('prefill.overflow.orders')
            ->withPage('Orders/Index')
            ->prefill(static fn (): TablePrefill => TablePrefill::make()->withPerPage(50)->withPage($maxForTen));

        $this->get('/prefill-overflow-orders', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.unlimited_ordersTable.state.per_page', 50)
            ->assertJsonPath('props.unlimited_ordersTable.state.page', 1);

        $table = new UnlimitedPageOrdersTable;
        $config = $table->resolveConfig();
        $request = Request::create('/prefill-overflow-orders', 'GET');
        $builder = TableBuilder::resolve($table, $config, $request);
        $modeConfig = TableViewMode::resolveModeConfig($builder, $request);
        $validator = $this->app->make(TableRequestValidator::class);
        $method = new ReflectionMethod($validator, 'sanitizePrefillState');

        foreach ([12.5, '12.5', '1e20', true, false, '99999999999999999999', PHP_INT_MAX] as $rejectedPage) {
            $sanitized = $method->invoke(
                $validator,
                ['page' => $rejectedPage, 'per_page' => 50],
                $table,
                $config,
                $request,
                $builder->columns(),
                $builder->filters(),
                $builder->tabs(),
                $modeConfig,
                [],
                [],
                [],
            );

            $this->assertArrayNotHasKey('page', $sanitized);
        }
    }

    public function test_snapshot_creation_rejects_non_integer_and_clamps_overflowing_page(): void
    {
        Order::create(['order_number' => 'ORD-SNAP-OVF-1', 'status' => 'pending', 'amount_cents' => 300]);

        Route::table('/snap-unlimited-ovf', UnlimitedPageOrdersTable::class)->name('snap.unlimited.ovf');
        Route::table('/snap-capped-ovf', CappedPageOrdersTable::class)->name('snap.capped.ovf');

        $snapshotManager = $this->app->make(SnapshotManager::class);
        $table = new UnlimitedPageOrdersTable;

        foreach (['1e20', '99999999999999999999', 12.5, '12.5', true] as $invalidPage) {
            $res = $this->postJson('/snap-unlimited-ovf/set', [
                'operation' => 'create_snapshot',
                'state' => ['page' => $invalidPage, 'search' => 'ORD-SNAP'],
            ])->assertStatus(201)->assertJsonPath('ok', true);

            $snapshotId = (string) $res->json('snapshot_id');
            $stored = $snapshotManager->resolve($snapshotId, $table, Request::create('/snap-unlimited-ovf'));
            $this->assertIsArray($stored);
            $this->assertArrayNotHasKey('page', $stored);

            $this->getJson((string) $res->json('url'))
                ->assertOk()
                ->assertJsonPath('state.page', 1)
                ->assertJsonPath('state.search', 'ORD-SNAP');
        }

        $expectedSafeMax = intdiv(PHP_INT_MAX, 50);

        $clampedUnlimited = $this->postJson('/snap-unlimited-ovf/set', [
            'operation' => 'create_snapshot',
            'state' => ['page' => '9223372036854775807'],
        ])->assertStatus(201)->assertJsonPath('ok', true);

        $this->getJson((string) $clampedUnlimited->json('url'))
            ->assertOk()
            ->assertJsonPath('state.page', $expectedSafeMax)
            ->assertJsonPath('meta.current_page', $expectedSafeMax);

        $clampedCapped = $this->postJson('/snap-capped-ovf/set', [
            'operation' => 'create_snapshot',
            'state' => ['page' => 9223372036854775807],
        ])->assertStatus(201)->assertJsonPath('ok', true);

        $this->getJson((string) $clampedCapped->json('url'))
            ->assertOk()
            ->assertJsonPath('state.page', 500)
            ->assertJsonPath('meta.current_page', 500);
    }
}

final class SimpleUnlimitedPageOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'simple_unlimited_orders';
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
        $config->paginationMode(PaginationMode::Simple);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
        ];
    }
}

final class CappedCountUnlimitedPageOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'capped_count_unlimited_orders';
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
        $config->countStrategy(CountStrategy::Capped, 1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
        ];
    }
}

final class UnlimitedPageOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'unlimited_orders';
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
        $config->shareableSnapshots();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
        ];
    }
}

final class CappedPageOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'capped_orders';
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
        $config->maxPage(500)->shareableSnapshots();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
        ];
    }
}
