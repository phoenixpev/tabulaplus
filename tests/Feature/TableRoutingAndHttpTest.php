<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Exceptions\AmbiguousTableRouteException;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableRoutingAndHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_mode_a_backing_route_serves_json_with_contract_auth_validation_and_schema_headers(): void
    {
        Order::create(['order_number' => 'ORD-100', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-200', 'status' => 'completed', 'amount_cents' => 2000]);

        Route::table('/orders', HttpOrdersTable::class)->name('orders');

        $response = $this->getJson('/orders?filters[status]=pending', [
            'X-Tabula-Contract' => '1',
        ]);

        $response->assertOk()
            ->assertJsonPath('contract_version', 1)
            ->assertJsonPath('schema.name', 'http_orders')
            ->assertJsonPath('endpoints.get', '/orders')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-100');

        $schemaHash = (string) $response->json('schema_hash');

        // If-None-Match-Schema returns schema: null.
        $this->getJson('/orders', [
            'If-None-Match-Schema' => $schemaHash,
        ])->assertOk()->assertJsonPath('schema', null);

        // include[]=counts omits schema.
        $this->getJson('/orders?include[]=counts')
            ->assertOk()
            ->assertJsonPath('schema', null);

        // X-Tabula-Contract mismatch returns 409 contract_mismatch.
        $this->getJson('/orders', [
            'X-Tabula-Contract' => '99',
        ])->assertStatus(409)->assertJsonPath('code', 'contract_mismatch');

        // Invalid API query returns 422.
        $this->getJson('/orders?per_page=999')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // Forbidden table returns 403.
        $this->getJson('/orders?deny=1')
            ->assertStatus(403);
    }

    public function test_mode_b_with_page_registers_page_and_data_routes_and_inertia_history_encryption(): void
    {
        Order::create(['order_number' => 'ORD-PAGE', 'status' => 'pending', 'amount_cents' => 500]);

        Route::table('/orders-page', HttpOrdersTable::class)
            ->name('orders_page')
            ->withPage('Orders/Index', static fn (Request $req): array => [
                'pageTitle' => 'Orders Directory',
                'path' => $req->path(),
            ], propKey: 'ordersData');

        // Inertia visit to GET /orders-page (invalid query falls back cleanly in web mode).
        $pageResponse = $this->get('/orders-page?per_page=999', [
            'X-Inertia' => 'true',
        ]);

        $pageResponse->assertOk()
            ->assertJsonPath('component', 'Orders/Index')
            ->assertJsonPath('encryptHistory', true)
            ->assertJsonPath('props.pageTitle', 'Orders Directory')
            ->assertJsonPath('props.ordersData.contract_version', 1)
            ->assertJsonPath('props.ordersData.endpoints.page', '/orders-page')
            ->assertJsonPath('props.ordersData.endpoints.get', '/orders-page/data')
            ->assertJsonCount(1, 'props.ordersData.data');

        // JSON fetch to GET /orders-page/data.
        $this->getJson('/orders-page/data')
            ->assertOk()
            ->assertJsonPath('endpoints.page', '/orders-page')
            ->assertJsonPath('endpoints.get', '/orders-page/data');
    }

    public function test_scoped_route_parameters_implicit_model_binding_and_multi_mount_ambiguity(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        Order::create(['team_id' => $acme->id, 'order_number' => 'ACME-1', 'status' => 'pending']);
        Order::create(['team_id' => $beta->id, 'order_number' => 'BETA-1', 'status' => 'pending']);

        Route::model('team', Team::class);

        Route::prefix('admin')->name('admin.')->group(function (): void {
            Route::table('/teams/{team}/orders', ScopedTeamOrdersTable::class)
                ->name('teams.orders')
                ->scopeBindings();
        });

        Route::prefix('portal')->name('portal.')->group(function (): void {
            Route::table('/teams/{team}/orders', ScopedTeamOrdersTable::class)
                ->name('teams.orders')
                ->scopeBindings();
        });

        $acmeResponse = $this->getJson('/admin/teams/acme/orders');
        $acmeResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ACME-1')
            ->assertJsonPath('endpoints.get', '/admin/teams/acme/orders');

        $betaResponse = $this->getJson('/portal/teams/beta/orders');
        $betaResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'BETA-1')
            ->assertJsonPath('endpoints.get', '/portal/teams/beta/orders');

        // Embedding ScopedTeamOrdersTable without forRoutePrefix() throws AmbiguousTableRouteException.
        $table = $this->app->make(ScopedTeamOrdersTable::class)->withRouteParams(['team' => $acme]);

        try {
            $table->toInertiaProp(Request::create('/dashboard'));
            $this->fail('Expected AmbiguousTableRouteException.');
        } catch (AmbiguousTableRouteException $e) {
            $this->assertSame(ScopedTeamOrdersTable::class, $e->tableClass);
            $this->assertSame(['admin.teams.orders', 'portal.teams.orders'], $e->routePrefixes);
        }

        // Disambiguating with forRoutePrefix() succeeds and generates scoped endpoints!
        $payload = $table->forRoutePrefix('admin.teams.orders')->toInertiaProp(Request::create('/dashboard'));
        $this->assertSame('/admin/teams/acme/orders', $payload['endpoints']['get']);
        $this->assertCount(1, $payload['data']);
    }

    public function test_route_group_modifiers_only_except_and_endpoint_middleware(): void
    {
        Order::create(['order_number' => 'ORD-MOD', 'status' => 'pending']);

        $pending = Route::table('/restricted-orders', HttpOrdersTable::class)
            ->name('restricted')
            ->withPage('Orders/Index')
            ->only(['get'])
            ->where('unused', '[0-9]+')
            ->endpointMiddleware('get', SampleEndpointHeaderMiddleware::class);
        $pending->register();

        $this->get('/restricted-orders')->assertNotFound();
        $this->getJson('/restricted-orders/data')
            ->assertOk()
            ->assertHeader('X-Endpoint-Middleware', 'applied');

        // Default route name prefix (tables.{table->name()}), deferred registration outside group, and withoutSet/withoutActions/withoutExports.
        $deferred = null;
        Route::prefix('deferred')->name('deferred.')->group(static function () use (&$deferred): void {
            $deferred = Route::table('/orders', HttpOrdersTable::class)
                ->withoutSet()
                ->withoutActions()
                ->withoutExports();
        });
        $deferred?->register();

        $this->getJson('/deferred/orders')
            ->assertOk()
            ->assertJsonPath('endpoints.get', '/deferred/orders');

        $this->assertTrue(Route::has('deferred.tables.http_orders.get'));

        // Multi-table url_param_prefix namespacing over HTTP.
        Route::table('/multi-orders', PrefixedHttpOrdersTable::class)->name('multi.orders');
        $this->getJson('/multi-orders?orders[filters][status]=pending&siblings[page]=99')
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonPath('state.page', 1);

        // InvalidRowKeyException returns clean 403 JSON on both data and page endpoints.
        Route::table('/broken-key-orders', InvalidRowKeyTable::class)->name('broken_key.orders');
        $this->getJson('/broken-key-orders')
            ->assertStatus(403)
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to view this table.');

        Route::table('/broken-key-orders-page', InvalidRowKeyTable::class)
            ->name('broken_key.orders_page')
            ->withPage('Orders/Index');
        $this->get('/broken-key-orders-page', ['X-Inertia' => 'true'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to view this table.');
    }
}

final class HttpOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->query('deny') !== '1';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([10, 25])->encryptInertiaHistory(true);
    }
}

final class ScopedTeamOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
        ];
    }
}

final class SampleEndpointHeaderMiddleware
{
    public function handle(Request $request, \Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Endpoint-Middleware', 'applied');

        return $response;
    }
}

final class PrefixedHttpOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->urlParamPrefix('orders');
    }
}

final class InvalidRowKeyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->select(['order_number']);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}
