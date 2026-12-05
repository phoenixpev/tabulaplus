<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\TextColumn;
use Tabula\Enums\QuickCreatePosition;
use Tabula\Filters\SelectFilter;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class QuickCreateAndSelectionSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_selection_summary_computes_aggregates_for_explicit_keys_and_select_all_matching(): void
    {
        $o1 = Order::create(['order_number' => 'S-1', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'USD']);
        $o2 = Order::create(['order_number' => 'S-2', 'status' => 'pending', 'amount_cents' => 3000, 'currency' => 'USD']);
        $o3 = Order::create(['order_number' => 'S-3', 'status' => 'pending', 'amount_cents' => 5000, 'currency' => 'USD']);
        Order::create(['order_number' => 'S-4', 'status' => 'cancelled', 'amount_cents' => 9999, 'currency' => 'USD']);

        Route::table('/summary-orders', SummaryAndQuickCreateOrdersTable::class)->name('summary.orders');

        $rows = $this->getJson('/summary-orders')->assertOk()->json('data');
        $k1 = $rows[0]['_key'];
        $k2 = $rows[1]['_key'];
        $k3 = $rows[2]['_key'];

        // Explicit keys summary.
        $this->postJson('/summary-orders/set', [
            'operation' => 'selection_summary',
            'select_all_matching' => false,
            'keys' => [$k1, $k2],
            'excluded_keys' => [],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 2)
            ->assertJsonPath('summaries.amount_cents.0.value', 4000)
            ->assertJsonPath('summaries.amount_cents.1.value', 2000)
            ->assertJsonPath('summaries.amount_cents.2.value', 1000)
            ->assertJsonPath('summaries.amount_cents.3.value', 3000)
            ->assertJsonPath('summaries.amount_cents.4.value', 2)
            ->assertJsonPath('summaries.amount_cents.5.value', 8000);

        // Select all matching + excluded_keys + selectableWhen filtering out cancelled row.
        $this->postJson('/summary-orders/set', [
            'operation' => 'selection_summary',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [$k3],
            'cohort' => ['currency' => 'USD'],
            'query' => [
                'search' => '',
                'filters' => [],
            ],
        ])->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('summaries.amount_cents.0.value', 4000);

        $this->assertNotNull($o1);
        $this->assertNotNull($o2);
        $this->assertNotNull($o3);
    }

    public function test_create_row_validates_supports_precognition_and_idempotency_and_uses_immutable_context(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', SummaryAndQuickCreateOrdersTable::class)
            ->name('teams.orders')
            ->scopeBindings();

        // Unauthorized quickCreate -> 403.
        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'create_row',
            'values' => ['order_number' => 'QC-1', 'amount_cents' => 500],
        ])->assertStatus(403);

        // Validation error -> 422.
        $this->postJson('/teams/acme/orders/set?can_create=1', [
            'operation' => 'create_row',
            'values' => ['order_number' => '', 'amount_cents' => -5],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['order_number', 'amount_cents']);

        // Start guest session and carry session cookie with credentials across JSON requests to test session:{id} idempotency fallback.
        $this->startSession();
        $sessionCookieName = (string) config('session.cookie');
        $sessionId = (string) session()->getId();

        // Precognition -> 204 without creating DB row.
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/teams/acme/orders/set?can_create=1', [
                'operation' => 'create_row',
                'values' => ['order_number' => 'QC-1', 'amount_cents' => 500],
            ], [
                'Precognition' => 'true',
                'Idempotency-Key' => 'qc-key-1',
            ])->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');

        $this->assertSame(0, Order::count());

        // Create row -> 201 Created with serialized row & team binding via $this->context().
        $created = $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/teams/acme/orders/set?can_create=1', [
                'operation' => 'create_row',
                'values' => ['order_number' => 'QC-1', 'amount_cents' => 500],
            ], [
                'Idempotency-Key' => 'qc-key-1',
            ]);

        $created->assertStatus(201)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('refresh', 'row')
            ->assertJsonPath('message', 'Line item created.')
            ->assertJsonPath('row.cells.order_number', 'QC-1');

        $this->assertSame(1, Order::where('team_id', $acme->id)->count());

        // Idempotency replay returns cached 201 without creating a duplicate row.
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/teams/acme/orders/set?can_create=1', [
                'operation' => 'create_row',
                'values' => ['order_number' => 'QC-1', 'amount_cents' => 500],
            ], [
                'Idempotency-Key' => 'qc-key-1',
            ])->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame(1, Order::count());
    }
}

final class SummaryAndQuickCreateOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $query = Order::query()->orderBy('id');

        if ($team instanceof Team) {
            $query->where('team_id', $team->id);
        }

        return $query;
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('amount_cents'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'cancelled' => 'Cancelled']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->selection(static function (SelectionConfig $selection): void {
                $selection
                    ->selectableWhen(static fn (Order $o): bool => $o->status !== 'cancelled')
                    ->matchSelectedBy(['currency']);
            })
            ->selectionSummaries([
                'amount_cents' => [
                    Sum::make(),
                    Average::make(),
                    Min::make(),
                    Max::make(),
                    Count::make(),
                    CustomSummary::make('double_sum', 'Double', static fn (Builder $q): int => (int) $q->sum('amount_cents') * 2),
                ],
            ]);
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->position(QuickCreatePosition::Bottom)
            ->triggerLabel('Add order')
            ->refresh('row')
            ->message('Line item created.')
            ->authorize(static fn (Request $req): bool => $req->query('can_create') === '1')
            ->fields([
                QuickCreateField::text('order_number')->required()->rules(['string', 'max:40']),
                QuickCreateField::money('amount_cents')->required()->rules(['integer', 'min:0']),
            ])
            ->createUsing(function (array $validated): Order {
                $team = $this->context()->route('team');

                return Order::create([
                    ...$validated,
                    'team_id' => $team instanceof Team ? $team->id : null,
                ]);
            });
    }
}
