<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Drivers\State\SessionStateStore;
use Tabula\Filters\SelectFilter;
use Tabula\Plugins\SoftDeletesPlugin;
use Tabula\Plugins\TimestampsPlugin;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;

final class ViewsLockedTeamsAndPrecedenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }

    public function test_preset_personal_locked_and_shared_views_with_role_user_team_targeting(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);
        config()->set('tabula.preferences.max_views_per_user_per_table', 3);

        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'completed', 'amount_cents' => 2000]);

        Route::table('/views-orders', ViewsOrdersTable::class)->name('views.orders');

        $admin = $this->makeUser(1, role: 'admin', teamId: 10);
        $financeUser = $this->makeUser(2, role: 'finance', teamId: 10);
        $salesUser = $this->makeUser(3, role: 'sales', teamId: 20);

        // Guest request falls back preference_driver to 'client', disables shared_views, and blocks DB writes with 403.
        $this->getJson('/views-orders')
            ->assertOk()
            ->assertJsonPath('schema.preference_driver', 'client')
            ->assertJsonPath('schema.capabilities.shared_views', false);

        $this->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'Guest Attempt',
            'state' => ['search' => 'foo'],
        ])->assertStatus(403);

        // Non-admin cannot create a locked view (403).
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'Illegal Lock',
            'is_shared' => true,
            'is_locked' => true,
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertStatus(403);

        // Admin creates a locked team view targeted to role 'finance' or team 10 (with Idempotency-Key).
        $createRes = $this->actingAs($admin)->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'Finance Locked Queue',
            'group' => 'Finance',
            'is_shared' => true,
            'is_locked' => true,
            'visible_to_roles' => ['finance'],
            'shared_with_teams' => [10],
            'state' => [
                'filters' => ['status' => 'pending', 'secret_filter' => 'bad'],
                'columns' => ['visible' => ['order_number', 'status', 'secret_col']],
            ],
        ], ['Idempotency-Key' => 'save-locked-1']);

        $createRes->assertStatus(201)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('view.name', 'Finance Locked Queue')
            ->assertJsonPath('view.group', 'Finance')
            ->assertJsonPath('view.is_shared', true)
            ->assertJsonPath('view.is_locked', true)
            ->assertJsonPath('view.can_edit', true)
            ->assertJsonPath('view.state.columns.visible', ['order_number', 'status']);

        $lockedId = (string) $createRes->json('view.id');

        // Idempotent replay returns exact same response without creating a second view.
        $this->actingAs($admin)->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'Finance Locked Queue',
            'group' => 'Finance',
            'is_shared' => true,
            'is_locked' => true,
            'visible_to_roles' => ['finance'],
            'shared_with_teams' => [10],
            'state' => [
                'filters' => ['status' => 'pending', 'secret_filter' => 'bad'],
                'columns' => ['visible' => ['order_number', 'status', 'secret_col']],
            ],
        ], ['Idempotency-Key' => 'save-locked-1'])
            ->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('view.id', $lockedId);

        // Finance user sees locked view with can_edit = false; Sales user (team 20, role sales) does NOT see it.
        $financeList = $this->actingAs($financeUser)->getJson('/views-orders')->assertOk();
        $financeViews = $financeList->json('dynamic.views');
        $this->assertCount(2, $financeViews); // 1 preset + 1 shared locked view
        $this->assertTrue($financeViews[0]['is_preset']);
        $this->assertSame($lockedId, $financeViews[1]['id']);
        $this->assertFalse($financeViews[1]['can_edit']);

        $salesList = $this->actingAs($salesUser)->getJson('/views-orders')->assertOk();
        $this->assertCount(1, $salesList->json('dynamic.views')); // Only preset

        // Finance user gets 403 trying to update or delete locked view or preset view.
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'update_view',
            'view_id' => $lockedId,
            'name' => 'Hijacked',
        ])->assertStatus(403);

        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'delete_view',
            'view_id' => $lockedId,
        ])->assertStatus(403);

        $this->actingAs($admin)->postJson('/views-orders/set', [
            'operation' => 'update_view',
            'view_id' => 'preset:pending_orders',
            'name' => 'Hacked Preset',
        ])->assertStatus(403);

        // Finance user duplicates the locked view into an editable personal copy (201).
        $dupRes = $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'duplicate_view',
            'view_id' => $lockedId,
            'name' => 'My Personal Copy',
        ], ['Idempotency-Key' => 'dup-1']);

        $dupRes->assertStatus(201)
            ->assertJsonPath('view.name', 'My Personal Copy')
            ->assertJsonPath('view.is_shared', false)
            ->assertJsonPath('view.is_locked', false)
            ->assertJsonPath('view.can_edit', true);

        $dupId = (string) $dupRes->json('view.id');

        // Finance user updates and sets their duplicated view as default, then saves preferences.
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'update_view',
            'view_id' => $dupId,
            'is_default' => true,
        ])->assertOk()->assertJsonPath('view.is_default', true);

        // Enforce max_views_per_user_per_table = 3 for financeUser (has 1, add 2 more -> 4th fails 422).
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'V2',
            'state' => ['search' => '2'],
        ])->assertStatus(201);
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'V3',
            'state' => ['search' => '3'],
        ])->assertStatus(201);
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'save_view',
            'name' => 'V4-Overflow',
            'state' => ['search' => '4'],
        ])->assertStatus(422);

        // Save and reset preferences.
        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'save_preferences',
            'columns' => [
                'visible' => ['order_number', 'secret_col'],
                'order' => ['status', 'order_number'],
                'pinned' => ['left' => ['order_number'], 'right' => []],
                'widths' => ['order_number' => 220],
            ],
            'density' => 'compact',
            'per_page' => 25,
        ])->assertOk()
            ->assertJsonPath('columns.visible', ['order_number'])
            ->assertJsonPath('density', 'compact')
            ->assertJsonPath('per_page', 25);

        $this->actingAs($financeUser)->postJson('/views-orders/set', [
            'operation' => 'reset_preferences',
        ])->assertOk()->assertJsonPath('columns.widths', []);

        // Admin can update and delete the locked view.
        $this->actingAs($admin)->postJson('/views-orders/set', [
            'operation' => 'update_view',
            'view_id' => $lockedId,
            'name' => 'Finance Locked Queue v2',
        ])->assertOk()->assertJsonPath('view.name', 'Finance Locked Queue v2');

        $this->actingAs($admin)->postJson('/views-orders/set', [
            'operation' => 'delete_view',
            'view_id' => $lockedId,
        ])->assertOk()->assertJsonPath('deleted_id', $lockedId);
    }

    public function test_six_tier_read_state_precedence_and_plugins_over_http(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.state.driver', 'session');
        config()->set('tabula.state.drivers.session.persist_page', false);

        $pending = Order::create(['order_number' => 'ORD-PEND', 'status' => 'pending', 'amount_cents' => 500]);
        $completed = Order::create(['order_number' => 'ORD-COMP', 'status' => 'completed', 'amount_cents' => 900]);
        $trashed = Order::create(['order_number' => 'ORD-DEL', 'status' => 'pending', 'amount_cents' => 700]);
        $trashed->delete();

        Route::table('/prec-orders', PrecedenceOrdersTable::class)
            ->name('prec.orders')
            ->withPage('Orders/Index');

        $financeUser = $this->makeUser(11, role: 'finance');
        $otherUser = $this->makeUser(12, role: 'other');

        // Tier 5: AbstractTable::defaultView() applies for finance role when no URL/StateStore/personal default exists.
        $this->actingAs($financeUser)->getJson('/prec-orders/data')
            ->assertOk()
            ->assertJsonPath('state.view', 'preset:pending_high')
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-PEND');

        // Tier 6: Other user with no defaultView() gets PHP defaults (all 2 non-trashed orders).
        $this->actingAs($otherUser)->getJson('/prec-orders/data')
            ->assertOk()
            ->assertJsonPath('state.view', null)
            ->assertJsonCount(2, 'data');

        // Tier 4: Personal default saved view overrides Tier 5 defaultView().
        $this->actingAs($financeUser)->postJson('/prec-orders/set', [
            'operation' => 'save_view',
            'name' => 'Completed Only',
            'is_default' => true,
            'state' => ['filters' => ['status' => 'completed']],
        ])->assertStatus(201);

        $this->actingAs($financeUser)->getJson('/prec-orders/data')
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'completed')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-COMP');

        // Tier 3: Session StateStore overrides personal default view when URL has no table params (respects persist_page=false).
        $this->actingAs($financeUser)->postJson('/prec-orders/set', [
            'operation' => 'persist_state',
            'state' => ['page' => 9, 'search' => 'ORD-PEND', 'filters' => []],
        ])->assertOk();

        // Non-table param ?include[]=counts should still trigger Tier 3 StateStore!
        $this->actingAs($financeUser)->getJson('/prec-orders/data?include[]=counts')
            ->assertOk()
            ->assertJsonPath('state.page', 1) // persist_page=false ignored stale page 9
            ->assertJsonPath('state.search', 'ORD-PEND')
            ->assertJsonCount(1, 'data');

        // Tier 2: Explicit ?view= overrides StateStore (and Inertia page mode uses the same precedence!).
        $this->actingAs($financeUser)->get('/prec-orders?view=preset:pending_high', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.precedence_ordersTable.state.view', 'preset:pending_high')
            ->assertJsonPath('props.precedence_ordersTable.state.filters.status', 'pending');

        // Tier 1: Explicit URL params win over ?view= and StateStore.
        $this->actingAs($financeUser)->getJson('/prec-orders/data?view=preset:pending_high&filters[status]=completed')
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'completed')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-COMP');

        // Reset state clears session StateStore back to Tier 4 personal default.
        $this->actingAs($financeUser)->postJson('/prec-orders/set', [
            'operation' => 'reset_state',
        ])->assertOk();

        $this->actingAs($financeUser)->getJson('/prec-orders/data')
            ->assertOk()
            ->assertJsonPath('state.search', '')
            ->assertJsonPath('state.filters.status', 'completed');

        // SoftDeletesPlugin TrashedFilter + RestoreAction work over HTTP!
        $trashedPayload = $this->actingAs($otherUser)
            ->getJson('/prec-orders/data?filters[trashed]=only')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-DEL');

        $trashedKey = (string) $trashedPayload->json('data.0._key');
        $this->actingAs($otherUser)->postJson('/prec-orders/action', [
            'scope' => 'row',
            'action' => 'restore',
            'row_key' => $trashedKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertFalse($trashed->fresh()->trashed());
        unset($pending, $completed, $this->app[SessionStateStore::class]);
    }

    public function test_unlocked_shared_views_block_non_owner_edits_and_deletes_and_tenant_scope_does_not_leak_to_teams(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): string => '10');

        Route::table('/views-idor-orders', ViewsOrdersTable::class)->name('views.idor.orders');

        $owner = $this->makeUser(1, role: 'member', teamId: 10);
        $teammate = $this->makeUser(2, role: 'member', teamId: 10);
        $adminOtherTeam = $this->makeUser(3, role: 'admin', teamId: 20);

        $publicRes = $this->actingAs($owner)->postJson('/views-idor-orders/set', [
            'operation' => 'save_view',
            'name' => 'Public Shared Unlocked',
            'is_shared' => true,
            'is_locked' => false,
            'state' => ['search' => 'pub'],
        ])->assertStatus(201);

        $publicId = (string) $publicRes->json('view.id');

        $teamRes = $this->actingAs($owner)->postJson('/views-idor-orders/set', [
            'operation' => 'save_view',
            'name' => 'Team 10 Shared Unlocked',
            'is_shared' => true,
            'is_locked' => false,
            'shared_with_teams' => [10],
            'state' => ['search' => 'team10'],
        ])->assertStatus(201);

        $teamId = (string) $teamRes->json('view.id');

        // Teammate sees both shared unlocked views, both with can_edit = false.
        $teammateViews = $this->actingAs($teammate)->getJson('/views-idor-orders')->assertOk()->json('dynamic.views');
        $this->assertCount(3, $teammateViews); // 1 preset + 2 shared
        $this->assertFalse($teammateViews[1]['can_edit']);
        $this->assertFalse($teammateViews[2]['can_edit']);

        // Teammate gets 403 updating or deleting unlocked shared view.
        $this->actingAs($teammate)->postJson('/views-idor-orders/set', [
            'operation' => 'update_view',
            'view_id' => $publicId,
            'name' => 'Hijacked',
        ])->assertStatus(403);

        $this->actingAs($teammate)->postJson('/views-idor-orders/set', [
            'operation' => 'delete_view',
            'view_id' => $publicId,
        ])->assertStatus(403);

        // Non-owner admin (team 20) in same tenant '10' does NOT see team 10 view AND cannot edit/delete unlocked shared view!
        $adminViews = $this->actingAs($adminOtherTeam)->getJson('/views-idor-orders')->assertOk()->json('dynamic.views');
        $this->assertCount(2, $adminViews); // preset + public shared only (not team 10!)
        $this->assertSame($publicId, $adminViews[1]['id']);
        $this->assertFalse($adminViews[1]['can_edit']);
        $this->assertNotContains($teamId, array_column($adminViews, 'id'));

        $this->actingAs($adminOtherTeam)->postJson('/views-idor-orders/set', [
            'operation' => 'update_view',
            'view_id' => $publicId,
            'name' => 'Admin Hijacked Unlocked',
        ])->assertStatus(403);

        $this->actingAs($adminOtherTeam)->postJson('/views-idor-orders/set', [
            'operation' => 'delete_view',
            'view_id' => $publicId,
        ])->assertStatus(403);
    }

    public function test_update_view_migrates_stale_state_when_omitted_and_preserves_creator_is_default_for_admin_updates(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);

        Route::table('/migrating-views', MigratingLockedViewsTable::class)->name('views.migrating');

        $creator = $this->makeUser(101, role: 'member');
        $admin = $this->makeUser(102, role: 'admin');

        // Creator's personal non-default view and Admin's personal default view.
        $creatorSecondId = (string) $this->actingAs($creator)->postJson('/migrating-views/set', [
            'operation' => 'save_view',
            'name' => 'Creator Second',
            'is_default' => false,
            'state' => ['search' => 'second'],
        ])->assertStatus(201)->json('view.id');

        $adminDefaultId = (string) $this->actingAs($admin)->postJson('/migrating-views/set', [
            'operation' => 'save_view',
            'name' => 'Admin Default',
            'is_default' => true,
            'state' => ['search' => 'admin-def'],
        ])->assertStatus(201)->json('view.id');

        // Insert a stale schema_version = 1 locked shared default view owned by Creator directly in DB.
        $lockedId = (string) Str::ulid();
        $now = now();
        DB::table('tabula_saved_views')->insert([
            'id' => $lockedId,
            'table_name' => 'migrating_locked_views',
            'owner_type' => $creator::class,
            'owner_id' => '101',
            'tenant_scope' => null,
            'schema_version' => 1,
            'name' => 'Stale Creator Locked Default',
            'group' => null,
            'is_shared' => true,
            'is_locked' => true,
            'visible_to_roles' => null,
            'shared_with_users' => null,
            'shared_with_teams' => null,
            'is_default' => true,
            'state' => json_encode([
                'columns' => ['visible' => ['legacy_order_number', 'secret_col']],
                'filters' => ['legacy_status' => 'pending', 'secret_filter' => 'x'],
            ], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Non-owner admin updates name (omits state, even tries is_default: true).
        $adminUpdate = $this->actingAs($admin)->postJson('/migrating-views/set', [
            'operation' => 'update_view',
            'view_id' => $lockedId,
            'name' => 'Admin Renamed Locked',
            'is_default' => true,
        ])->assertOk();

        $adminUpdate->assertJsonPath('view.name', 'Admin Renamed Locked')
            ->assertJsonPath('view.is_default', false)
            ->assertJsonPath('view.state.columns.visible', ['order_number'])
            ->assertJsonPath('view.state.filters', ['status' => 'pending']);

        // Creator's is_default remains true in DB, schema_version upgraded to 2 with migrated state, and Admin's default was NOT cleared!
        $lockedRow = DB::table('tabula_saved_views')->where('id', $lockedId)->first();
        $this->assertNotNull($lockedRow);
        $this->assertSame(2, (int) $lockedRow->schema_version);
        $this->assertTrue((bool) $lockedRow->is_default);
        $decodedState = json_decode((string) $lockedRow->state, true);
        $this->assertSame(['order_number'], $decodedState['columns']['visible']);
        $this->assertSame(['status' => 'pending'], $decodedState['filters']);

        $adminRow = DB::table('tabula_saved_views')->where('id', $adminDefaultId)->first();
        $this->assertNotNull($adminRow);
        $this->assertTrue((bool) $adminRow->is_default);

        // When creator sets their second view as default, ONLY creator's previous default is cleared (admin's stays intact).
        $this->actingAs($creator)->postJson('/migrating-views/set', [
            'operation' => 'update_view',
            'view_id' => $creatorSecondId,
            'is_default' => true,
        ])->assertOk()->assertJsonPath('view.is_default', true);

        $this->assertFalse((bool) DB::table('tabula_saved_views')->where('id', $lockedId)->value('is_default'));
        $this->assertTrue((bool) DB::table('tabula_saved_views')->where('id', $creatorSecondId)->value('is_default'));
        $this->assertTrue((bool) DB::table('tabula_saved_views')->where('id', $adminDefaultId)->value('is_default'));
    }

    private function makeUser(int $id, string $role = 'member', ?int $teamId = null): User
    {
        $user = new class extends User
        {
            protected $table = 'users';

            protected $guarded = [];

            public string $role = 'member';

            public ?int $team_id = null;
        };
        $user->id = $id;
        $user->role = $role;
        $user->team_id = $teamId;
        $user->exists = true;

        return $user;
    }
}

final class ViewsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('secret_col')->visible(false),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('pending_orders', 'Pending Orders')
                ->filters(['status' => 'pending'])
                ->visibleColumns(['order_number', 'status'])
                ->pinned(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->perPageOptions([10, 25])
            ->allowSavedViews(true, true)
            ->manageLockedViews(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'admin');
    }
}

final class PrecedenceOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('pending_high', 'Pending High')
                ->filters(['status' => 'pending'])
                ->sort([['column' => 'amount_cents', 'direction' => 'desc']]),
        ];
    }

    public function defaultView(Request $request): ?string
    {
        return ($request->user()?->role ?? null) === 'finance' ? 'preset:pending_high' : null;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->use(new SoftDeletesPlugin, new TimestampsPlugin)
            ->allowSavedViews(true, true);
    }
}

final class MigratingLockedViewsTable extends AbstractTable
{
    public function schemaVersion(): int
    {
        return 2;
    }

    public function migrateSavedState(array $state, int $fromVersion): array
    {
        if ($fromVersion < 2) {
            if (isset($state['columns']['visible']) && is_array($state['columns']['visible'])) {
                $state['columns']['visible'] = array_map(
                    static fn (string $c): string => $c === 'legacy_order_number' ? 'order_number' : $c,
                    $state['columns']['visible'],
                );
            }

            if (isset($state['filters']['legacy_status'])) {
                $state['filters']['status'] = $state['filters']['legacy_status'];
                unset($state['filters']['legacy_status']);
            }
        }

        return $state;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('secret_col')->visible(false),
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
        $config
            ->allowSavedViews(true, true)
            ->manageLockedViews(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'admin');
    }
}
