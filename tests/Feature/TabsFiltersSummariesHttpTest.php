<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\SummaryScope;
use Tabula\Filters\SelectFilter;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TabsFiltersSummariesHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_tabs_async_cascading_filters_summaries_json_path_and_load_more_over_http(): void
    {
        $acme = Team::create(['name' => 'Acme Team', 'slug' => 'acme']);
        $beta = Team::create(['name' => 'Beta Team', 'slug' => 'beta']);

        $alice = Customer::create(['name' => 'Alice Smith', 'email' => 'alice@acme.test', 'country' => 'US']);
        $arthur = Customer::create(['name' => 'Arthur Dent', 'email' => 'arthur@acme.test', 'country' => 'US']);
        $bob = Customer::create(['name' => 'Bob Jones', 'email' => 'bob@beta.test', 'country' => 'UK']);

        $o1 = Order::create([
            'team_id' => $acme->id,
            'customer_id' => $alice->id,
            'order_number' => 'ORD-T1',
            'status' => 'pending',
            'amount_cents' => 1000,
            'currency' => 'USD',
            'metadata' => ['tier' => 'gold'],
        ]);
        Order::create([
            'team_id' => $acme->id,
            'customer_id' => $arthur->id,
            'order_number' => 'ORD-T2',
            'status' => 'completed',
            'amount_cents' => 2000,
            'currency' => 'EUR',
            'metadata' => ['tier' => 'silver'],
        ]);
        Order::create([
            'team_id' => $beta->id,
            'customer_id' => $bob->id,
            'order_number' => 'ORD-T3',
            'status' => 'pending',
            'amount_cents' => 5000,
            'currency' => 'USD',
            'metadata' => ['tier' => 'gold'],
        ]);

        Route::table('/orders-m4', RichM4OrdersTable::class)->name('orders.m4');

        // 1. Initial GET applies default tab ('pending'), returns tabs + grouped counts + summaries + column_groups.
        $res = $this->getJson('/orders-m4');
        $res->assertOk()
            ->assertJsonPath('state.tab', 'pending')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('dynamic.tab_counts.pending', 2)
            ->assertJsonPath('dynamic.tab_counts.completed', 1)
            ->assertJsonPath('schema.column_groups.0.key', 'core')
            ->assertJsonPath('summaries.amount_cents.0.value', 6000)
            ->assertJsonPath('meta.mode', 'load_more');

        // Explicit sort overrides tab-bound sort.
        $this->getJson('/orders-m4?sort=order_number&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ORD-T3');

        // include[]=counts skips schema & summaries.
        $countsOnly = $this->getJson('/orders-m4?include[]=counts');
        $countsOnly->assertOk()
            ->assertJsonPath('schema', null)
            ->assertJsonPath('dynamic.tab_counts.pending', 2)
            ->assertJsonPath('summaries', []);

        // 2. Async & cascading filter options endpoint.
        $this->getJson('/orders-m4/filters/team_id/options?q=Acme')
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.label', 'Acme Team')
            ->assertJsonPath('has_more', false);

        // disabledWhenParentEmpty returns empty options when depends[team_id] missing.
        $this->getJson('/orders-m4/filters/customer_id/options')
            ->assertOk()
            ->assertJsonCount(0, 'options');

        // With depends[team_id], returns only scoped customers matching search.
        $this->getJson("/orders-m4/filters/customer_id/options?depends[team_id]={$acme->id}&q=Ali")
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.value', (string) $alice->id)
            ->assertJsonPath('options.0.label', 'Alice Smith');

        // Selected async filter value on GET resolves selected option safely; cross-tenant/invalid value fails 422.
        $filtered = $this->getJson("/orders-m4?filters[team_id]={$acme->id}&filters[customer_id]={$alice->id}");
        $filtered->assertOk()->assertJsonCount(1, 'data');
        $filtersSchema = collect($filtered->json('schema.filters'))->keyBy('key');
        $this->assertSame([['value' => (string) $alice->id, 'label' => 'Alice Smith']], $filtersSchema['customer_id']['options']);

        // Submitting customer without required parent fails 422.
        $this->getJson("/orders-m4?filters[customer_id]={$bob->id}")
            ->assertStatus(422);

        // Submitting invalid team_id fails 422.
        $this->getJson('/orders-m4?filters[team_id]=999999')
            ->assertStatus(422);

        // optionsFromQuery works on JSON path filter.
        $this->getJson('/orders-m4/filters/tier/options?q=sil')
            ->assertOk()
            ->assertJsonPath('options.0.value', 'silver');

        // 3. Default editable JSON path persistence works via POST /set.
        $rowKey = (string) $res->json('data.0._key');
        $this->postJson('/orders-m4/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'tier',
            'interaction' => 'update',
            'payload' => ['value' => 'platinum'],
        ])->assertOk()->assertJsonPath('row.cells.tier', 'platinum');

        $this->assertSame('platinum', $o1->fresh()->metadata['tier']);
    }

    public function test_filter_options_endpoint_enforces_throttle_and_visibility(): void
    {
        config()->set('tabula.routing.filter_options_throttle', '3,1');
        Route::table('/throttled-orders', RichM4OrdersTable::class)->name('throttled.orders');

        // Unknown filter returns 404 before rate limit exhausted.
        $this->getJson('/throttled-orders/filters/missing/options')->assertStatus(404);

        $this->getJson('/throttled-orders/filters/team_id/options')->assertOk();
        $this->getJson('/throttled-orders/filters/team_id/options')->assertOk();
        $this->getJson('/throttled-orders/filters/team_id/options')->assertStatus(429);
    }
}

final class RichM4OrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            ColumnGroup::make('core', 'Core', [
                TextColumn::make('order_number')->sortable(),
                MoneyColumn::make('amount_cents')
                    ->currencyColumn('currency')
                    ->summarize([
                        Sum::make('total')->scope(SummaryScope::Filtered),
                        Sum::make('by_currency')->groupByCurrency()->scope(SummaryScope::Filtered),
                    ]),
            ]),
            TextColumn::make('tier')
                ->jsonPath('metadata->tier')
                ->component(EditableTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('team_id', 'Team')
                ->searchable()
                ->asyncOptions(
                    baseQuery: static fn (): Builder => Team::query(),
                    searchUsing: static fn (Builder $q, string $term): Builder => $q->where('name', 'like', "%{$term}%"),
                    valueKey: 'id',
                    labelKey: 'name',
                ),
            SelectFilter::make('customer_id', 'Customer')
                ->searchable()
                ->dependsOn('team_id', static function (Builder $q, mixed $teamId): void {
                    $q->whereHas('orders', static fn (Builder $oq) => $oq->where('team_id', $teamId));
                })
                ->disabledWhenParentEmpty()
                ->asyncOptions(
                    baseQuery: static fn (): Builder => Customer::query(),
                    searchUsing: static fn (Builder $q, string $term): Builder => $q->where('name', 'like', "%{$term}%"),
                    valueKey: 'id',
                    labelKey: 'name',
                ),
            SelectFilter::make('tier', 'Tier')
                ->jsonPath('metadata->tier')
                ->optionsFromQuery()
                ->searchable(),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('pending', 'Pending')
                ->default()
                ->matchesValue('status', 'pending')
                ->sort('order_number', 'asc'),
            TableTab::make('completed', 'Completed')
                ->matchesValue('status', 'completed')
                ->badgeTone('success'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->paginationMode(PaginationMode::LoadMore)
            ->perPageOptions([2, 10])
            ->defaultPerPage(2);
    }
}
