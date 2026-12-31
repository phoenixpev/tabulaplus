<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\PreferenceStore;
use Tabula\Contracts\StateStore;
use Tabula\Drivers\Preferences\ClientPreferenceStore;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Drivers\Preferences\NullPreferenceStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\Preferences\SessionPreferenceStore;
use Tabula\Drivers\State\DatabaseStateStore;
use Tabula\Drivers\State\SessionStateStore;
use Tabula\Drivers\State\StateManager;
use Tabula\Drivers\State\UrlStateStore;
use Tabula\Enums\PinPosition;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;

final class PreferencesAndStateDriversTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->migrateTabulaTables();
    }

    public function test_publishable_migration_stubs_create_expected_tables_and_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('tabula_user_preferences', [
            'id', 'table_name', 'owner_type', 'owner_id', 'tenant_scope', 'schema_version', 'preferences', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('tabula_saved_views', [
            'id', 'table_name', 'owner_type', 'owner_id', 'tenant_scope', 'schema_version', 'name', 'group',
            'is_shared', 'is_locked', 'visible_to_roles', 'shared_with_users', 'shared_with_teams', 'is_default', 'state', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('tabula_user_states', [
            'id', 'table_name', 'owner_type', 'owner_id', 'tenant_scope', 'state', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('tabula_shareable_snapshots', [
            'id', 'table_name', 'owner_type', 'owner_id', 'tenant_scope', 'state', 'expires_at', 'created_at', 'updated_at',
        ]));

        $publishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $this->assertCount(4, $publishes);
        $targets = array_values($publishes);
        $this->assertStringContainsString('create_tabula_user_preferences_table.php', $targets[0]);
        $this->assertStringContainsString('create_tabula_saved_views_table.php', $targets[1]);
        $this->assertStringContainsString('create_tabula_user_states_table.php', $targets[2]);
        $this->assertStringContainsString('create_tabula_shareable_snapshots_table.php', $targets[3]);
    }

    public function test_null_and_client_preference_stores_are_non_server_backed_and_safe(): void
    {
        $manager = $this->app->make(PreferenceManager::class);

        $nullStore = $manager->driver('null');
        $clientStore = $manager->driver('client');

        $this->assertInstanceOf(NullPreferenceStore::class, $nullStore);
        $this->assertInstanceOf(ClientPreferenceStore::class, $clientStore);
        $this->assertFalse($nullStore->isServerBacked());
        $this->assertFalse($clientStore->isServerBacked());
        $this->assertSame('tabula', $clientStore->storagePrefix());

        $request = Request::create('/orders');
        $prefs = new ColumnPreferences(visible: ['order_number']);
        $view = new SavedViewData(id: 'v1', name: 'Test');

        $nullStore->savePreferences($request, 'orders', $prefs);
        $this->assertNull($nullStore->getPreferences($request, 'orders'));
        $nullStore->resetPreferences($request, 'orders');
        $this->assertSame([], $nullStore->listViews($request, 'orders'));
        $this->assertSame($view, $nullStore->createView($request, 'orders', $view));

        $clientStore->savePreferences($request, 'orders', $prefs);
        $this->assertNull($clientStore->getPreferences($request, 'orders'));
        $this->assertSame([], $clientStore->listViews($request, 'orders'));
    }

    public function test_session_preference_and_state_stores_handle_sessions_and_stateless_requests(): void
    {
        $prefStore = new SessionPreferenceStore('test.prefs');
        $this->assertTrue($prefStore->isServerBacked());

        // Stateless request without session does not throw.
        $stateless = Request::create('/orders');
        $this->assertNull($prefStore->getPreferences($stateless, 'orders'));
        $this->assertSame([], $prefStore->listViews($stateless, 'orders'));
        $prefStore->savePreferences($stateless, 'orders', new ColumnPreferences(visible: ['order_number']));

        // Request with session persists prefs and views.
        $session = $this->app->make('session.store');
        $request = Request::create('/orders');
        $request->setLaravelSession($session);

        $prefs = new ColumnPreferences(schemaVersion: 2, density: 'compact', perPage: 25, visible: ['order_number']);
        $prefStore->savePreferences($request, 'orders', $prefs);
        $loaded = $prefStore->getPreferences($request, 'orders');
        $this->assertNotNull($loaded);
        $this->assertSame('compact', $loaded->density);
        $this->assertSame(25, $loaded->perPage);
        $this->assertSame(2, $loaded->schemaVersion);

        $v1 = $prefStore->createView($request, 'orders', new SavedViewData(id: '', name: 'First', isDefault: true, state: ['search' => 'abc']));
        $v2 = $prefStore->createView($request, 'orders', new SavedViewData(id: '', name: 'Second', isDefault: true, state: ['search' => 'xyz']));
        $list = $prefStore->listViews($request, 'orders');
        $this->assertCount(2, $list);
        $this->assertFalse($list[0]->isDefault);
        $this->assertTrue($list[1]->isDefault);

        $updated = $prefStore->updateView($request, 'orders', $v1->id, new SavedViewData(id: $v1->id, name: 'First Updated', isDefault: true, state: ['search' => 'updated']));
        $this->assertSame('First Updated', $updated->name);
        $prefStore->deleteView($request, 'orders', $v2->id);
        $this->assertCount(1, $prefStore->listViews($request, 'orders'));

        $prefStore->resetPreferences($request, 'orders');
        $this->assertNull($prefStore->getPreferences($request, 'orders'));

        // SessionStateStore respects persist_page = false vs true.
        $stateNoPage = new SessionStateStore('test.state', persistPage: false);
        $this->assertNull($stateNoPage->get($stateless, 'orders'));
        $stateNoPage->put($request, 'orders', ['page' => 4, 'cursor' => 'cur1', 'search' => 'alice', 'now' => '2026-01-01T00:00:00Z']);
        $restored = $stateNoPage->get($request, 'orders');
        $this->assertSame(['search' => 'alice'], $restored);

        $stateWithPage = new SessionStateStore('test.state.page', persistPage: true);
        $stateWithPage->put($request, 'orders', ['page' => 4, 'search' => 'alice']);
        $this->assertSame(['page' => 4, 'search' => 'alice'], $stateWithPage->get($request, 'orders'));
        $stateWithPage->forget($request, 'orders');
        $this->assertNull($stateWithPage->get($request, 'orders'));

        // UrlStateStore is a clean no-op.
        $urlStore = new UrlStateStore;
        $urlStore->put($request, 'orders', ['page' => 2]);
        $this->assertNull($urlStore->get($request, 'orders'));
        $urlStore->forget($request, 'orders');
    }

    public function test_database_preference_and_state_stores_isolate_tenants_prevent_null_duplicates_and_disable_for_guests(): void
    {
        $userA = $this->makeUser(101);
        $userB = $this->makeUser(202);

        $tenant = 'acme';
        $store = new DatabasePreferenceStore(
            scopeResolver: static function () use (&$tenant): ?string {
                return $tenant;
            },
        );
        $stateStore = new DatabaseStateStore(
            preferences: new PreferenceManager,
        );

        // Guest safety: all methods return null / [] / no-op without throwing.
        $guestReq = Request::create('/orders');
        $this->assertNull($store->getPreferences($guestReq, 'orders'));
        $this->assertSame([], $store->listViews($guestReq, 'orders'));
        $store->savePreferences($guestReq, 'orders', new ColumnPreferences(visible: ['order_number']));
        $store->resetPreferences($guestReq, 'orders');
        $this->assertNull($stateStore->get($guestReq, 'orders'));
        $stateStore->put($guestReq, 'orders', ['search' => 'guest']);
        $stateStore->forget($guestReq, 'orders');

        // Nullable tenant_scope must NOT create duplicate rows on repeated saves (SQLite NULL != NULL guard).
        $nullTenantStore = new DatabasePreferenceStore(scopeResolver: null);
        $reqUserA = Request::create('/orders');
        $reqUserA->setUserResolver(static fn () => $userA);

        $nullTenantStore->savePreferences($reqUserA, 'orders', new ColumnPreferences(visible: ['a']));
        $nullTenantStore->savePreferences($reqUserA, 'orders', new ColumnPreferences(visible: ['b']));
        $this->assertSame(1, $this->app['db']->table('tabula_user_preferences')->count());
        $this->assertSame(['b'], $nullTenantStore->getPreferences($reqUserA, 'orders')?->visible);

        // Tenant-scoped preferences and state isolation.
        $tenant = 'acme';
        $store->savePreferences($reqUserA, 'orders', new ColumnPreferences(visible: ['order_number'], density: 'compact'));
        $tenant = 'beta';
        $store->savePreferences($reqUserA, 'orders', new ColumnPreferences(visible: ['status'], density: 'spacious'));

        $tenant = 'acme';
        $this->assertSame(['order_number'], $store->getPreferences($reqUserA, 'orders')?->visible);
        $tenant = 'beta';
        $this->assertSame(['status'], $store->getPreferences($reqUserA, 'orders')?->visible);

        // DatabaseStateStore with tenant isolation & null tenant upsert safety.
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$tenant): ?string {
            return $tenant;
        });

        $tenant = null;
        $stateStore->put($reqUserA, 'orders', ['search' => 'first']);
        $stateStore->put($reqUserA, 'orders', ['search' => 'second']);
        $this->assertSame(1, $this->app['db']->table('tabula_user_states')->whereNull('tenant_scope')->count());
        $this->assertSame(['search' => 'second'], $stateStore->get($reqUserA, 'orders'));

        $tenant = 'acme';
        $stateStore->put($reqUserA, 'orders', ['search' => 'acme-only']);
        $reqUserB = Request::create('/orders');
        $reqUserB->setUserResolver(static fn () => $userB);
        $this->assertNull($stateStore->get($reqUserB, 'orders'));
        $this->assertSame(['search' => 'acme-only'], $stateStore->get($reqUserA, 'orders'));
    }

    public function test_custom_preference_and_state_drivers_and_guest_serializer_fallback(): void
    {
        $customPref = new class implements PreferenceStore
        {
            public function isServerBacked(): bool
            {
                return true;
            }

            public function getPreferences(Request $request, string $tableName): ?ColumnPreferences
            {
                return new ColumnPreferences(visible: ['order_number']);
            }

            public function savePreferences(Request $request, string $tableName, ColumnPreferences $preferences): void {}

            public function resetPreferences(Request $request, string $tableName): void {}

            public function listViews(Request $request, string $tableName): array
            {
                return [];
            }

            public function createView(Request $request, string $tableName, SavedViewData $view): SavedViewData
            {
                return $view;
            }

            public function updateView(Request $request, string $tableName, string $viewId, SavedViewData $view): SavedViewData
            {
                return $view;
            }

            public function deleteView(Request $request, string $tableName, string $viewId): void {}
        };

        $customState = new class implements StateStore
        {
            public function get(Request $request, string $tableName): ?array
            {
                return ['search' => 'custom'];
            }

            public function put(Request $request, string $tableName, array $state): void {}

            public function forget(Request $request, string $tableName): void {}
        };

        Tabula::extendPreferenceDriver('redis_custom', static fn () => $customPref);
        Tabula::extendStateDriver('cookie_custom', static fn () => $customState);

        $this->assertSame($customPref, $this->app->make(PreferenceManager::class)->driver('redis_custom'));
        $this->assertSame($customState, $this->app->make(StateManager::class)->driver('cookie_custom'));

        // Guest fallback on configured 'database' preference_driver emits 'client' and shared_views = false.
        Order::create(['order_number' => 'ORD-G1']);
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_shared_views', true);
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): string => 'tenant-xyz');

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $guestReq = Request::create('/orders');

        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $guestReq);
        $payload = $this->app->make(TablePayloadSerializer::class)->serialize($table, $config, $state, $execution, $guestReq);

        $this->assertSame('client', $payload['schema']['preference_driver']);
        $this->assertFalse($payload['schema']['capabilities']['shared_views']);
        $this->assertStringStartsWith('t_', $payload['dynamic']['client_storage_scope']);
        $this->assertStringEndsWith(':guest', $payload['dynamic']['client_storage_scope']);

        // Invalid custom driver interface throws InvalidArgumentException.
        Tabula::extendPreferenceDriver('broken', static fn (): string => 'not-a-store');
        $this->expectException(InvalidArgumentException::class);
        $this->app->make(PreferenceManager::class)->driver('broken');
    }

    public function test_schema_version_migration_upgrades_stale_preferences_and_reconciles_columns(): void
    {
        $table = new class extends AbstractTable
        {
            public function schemaVersion(): int
            {
                return 2;
            }

            public function migrateSavedState(array $state, int $fromVersion): array
            {
                if ($fromVersion < 2) {
                    $map = static fn (string $c): string => $c === 'customer_name' ? 'client_name' : $c;
                    $state['columns']['visible'] = array_map($map, $state['columns']['visible'] ?? []);
                    $state['columns']['order'] = array_map($map, $state['columns']['order'] ?? []);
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
                    TextColumn::make('order_number')->toggleable(false)->defaultPin(PinPosition::Left),
                    TextColumn::make('client_name'),
                    TextColumn::make('new_col'),
                    TextColumn::make('new_hidden_col')->hiddenByDefault(),
                ];
            }
        };

        $stale = new ColumnPreferences(
            schemaVersion: 1,
            density: 'compact',
            perPage: 25,
            visible: ['customer_name'], // order_number was non-toggleable, removed_col should be pruned
            order: ['order_number', 'customer_name', 'removed_col'],
            pinned: ['left' => ['order_number', 'removed_col'], 'right' => []],
            widths: ['removed_col' => 120, 'customer_name' => 200],
        );

        $config = $table->resolveConfig();
        $reconciled = $stale->reconcile($table->columns(), $table, $config);

        $this->assertSame(2, $reconciled->schemaVersion);
        $this->assertSame('compact', $reconciled->density);
        $this->assertSame(25, $reconciled->perPage);
        $this->assertSame(['client_name', 'order_number', 'new_col'], $reconciled->visible);
        $this->assertSame(['order_number', 'client_name', 'new_col', 'new_hidden_col'], $reconciled->order);
        $this->assertSame(['left' => ['order_number'], 'right' => []], $reconciled->pinned);
        $this->assertSame([], $reconciled->widths);
    }

    public function test_preference_manager_enforces_explicit_ownership_and_no_unlocked_shared_edit_bypass(): void
    {
        $manager = $this->app->make(PreferenceManager::class);
        $owner = $this->makeUser(1);
        $otherUser = $this->makeUser(2);
        $admin = $this->makeUser(3);

        $config = TableConfig::make()
            ->allowSavedViews(true, true)
            ->manageLockedViews(static fn (Request $req): bool => $req->user()?->getAuthIdentifier() === 3);

        $ownerReq = Request::create('/orders');
        $ownerReq->setUserResolver(static fn () => $owner);

        $otherReq = Request::create('/orders');
        $otherReq->setUserResolver(static fn () => $otherUser);

        $adminReq = Request::create('/orders');
        $adminReq->setUserResolver(static fn () => $admin);

        // Null/empty ownerType or ownerId MUST NEVER count as owned.
        $unownedShared = new SavedViewData(id: 'v-null', name: 'Unowned', isShared: true, ownerType: null, ownerId: null);
        $emptyOwner = new SavedViewData(id: 'v-empty', name: 'Empty', isShared: true, ownerType: '', ownerId: '');
        $preset = new SavedViewData(id: 'preset:all', name: 'Preset', isPreset: true, ownerType: $owner::class, ownerId: '1');

        $this->assertFalse($manager->isViewOwner($unownedShared, $ownerReq));
        $this->assertFalse($manager->canEditView($unownedShared, $ownerReq, $config));
        $this->assertFalse($manager->isViewOwner($emptyOwner, $ownerReq));
        $this->assertFalse($manager->canEditView($emptyOwner, $ownerReq, $config));
        $this->assertFalse($manager->isViewOwner($preset, $ownerReq));
        $this->assertFalse($manager->canEditView($preset, $ownerReq, $config));

        // Unlocked shared view: owner can edit, other user AND admin (non-owner) CANNOT edit.
        $unlockedShared = new SavedViewData(
            id: 'v-shared',
            name: 'Shared Unlocked',
            isShared: true,
            isLocked: false,
            ownerType: $owner::class,
            ownerId: '1',
        );

        $this->assertTrue($manager->isViewOwner($unlockedShared, $ownerReq));
        $this->assertTrue($manager->canEditView($unlockedShared, $ownerReq, $config));
        $this->assertFalse($manager->isViewOwner($unlockedShared, $otherReq));
        $this->assertFalse($manager->canEditView($unlockedShared, $otherReq, $config));
        $this->assertFalse($manager->canEditView($unlockedShared, $adminReq, $config));

        // Locked view: owner OR manageLockedViews admin can edit; regular non-owner cannot.
        $lockedView = new SavedViewData(
            id: 'v-locked',
            name: 'Locked',
            isShared: true,
            isLocked: true,
            ownerType: $owner::class,
            ownerId: '1',
        );

        $this->assertTrue($manager->canEditView($lockedView, $ownerReq, $config));
        $this->assertFalse($manager->canEditView($lockedView, $otherReq, $config));
        $this->assertTrue($manager->canEditView($lockedView, $adminReq, $config));

        // SessionPreferenceStore populates ownerType & ownerId for both session guests and authenticated users.
        $prefStore = new SessionPreferenceStore('test.owner');
        $session = $this->app->make('session.store');
        $guestReq = Request::create('/orders');
        $guestReq->setLaravelSession($session);

        $guestCreated = $prefStore->createView($guestReq, 'orders', new SavedViewData(id: '', name: 'Guest View', isDefault: true));
        $this->assertSame('session', $guestCreated->ownerType);
        $this->assertSame($session->getId(), $guestCreated->ownerId);
        $this->assertTrue($manager->isViewOwner($guestCreated, $guestReq));
        $this->assertTrue($manager->canEditView($guestCreated, $guestReq, $config));

        $otherSession = clone $session;
        $otherSession->setId(Str::random(40));
        $otherGuestReq = Request::create('/orders');
        $otherGuestReq->setLaravelSession($otherSession);
        $this->assertFalse($manager->isViewOwner($guestCreated, $otherGuestReq));
        $this->assertFalse($manager->canEditView($guestCreated, $otherGuestReq, $config));

        $statelessGuest = Request::create('/orders');
        $this->assertFalse($manager->isViewOwner($guestCreated, $statelessGuest));

        $authSessionReq = Request::create('/orders');
        $authSessionReq->setLaravelSession($session);
        $authSessionReq->setUserResolver(static fn () => $owner);

        $authCreated = $prefStore->createView($authSessionReq, 'orders', new SavedViewData(id: '', name: 'Auth Session View'));
        $this->assertSame($owner::class, $authCreated->ownerType);
        $this->assertSame('1', $authCreated->ownerId);
        $this->assertTrue($manager->isViewOwner($authCreated, $authSessionReq));

        $authUpdated = $prefStore->updateView($authSessionReq, 'orders', $authCreated->id, new SavedViewData(id: $authCreated->id, name: 'Updated Auth'));
        $this->assertSame($owner::class, $authUpdated->ownerType);
        $this->assertSame('1', $authUpdated->ownerId);
        $this->assertSame($owner::class, $prefStore->listViews($authSessionReq, 'orders')[0]->ownerType);
    }

    public function test_database_preference_store_hydrate_can_edit_and_team_visibility_do_not_leak_tenant_scope(): void
    {
        $owner = $this->makeUser(10);
        $wrongTeamUser = $this->makeUser(20);
        $wrongTeamUser->team_id = 99;
        $rightTeamUser = $this->makeUser(30);
        $rightTeamUser->team_id = 10;

        $store = new DatabasePreferenceStore(scopeResolver: static fn (): string => '10');

        $ownerReq = Request::create('/orders');
        $ownerReq->setUserResolver(static fn () => $owner);

        $wrongTeamReq = Request::create('/orders');
        $wrongTeamReq->setUserResolver(static fn () => $wrongTeamUser);

        $rightTeamReq = Request::create('/orders');
        $rightTeamReq->setUserResolver(static fn () => $rightTeamUser);

        $store->createView($ownerReq, 'orders', new SavedViewData(
            id: '',
            name: 'Team 10 Shared',
            isShared: true,
            isLocked: false,
            sharedWithTeams: [10],
        ));
        $store->createView($ownerReq, 'orders', new SavedViewData(
            id: '',
            name: 'Public Unlocked Shared',
            isShared: true,
            isLocked: false,
        ));

        // User on team 99 inside tenant '10' MUST NOT match shared_with_teams = [10] via tenant_scope leakage.
        $wrongTeamViews = $store->listViews($wrongTeamReq, 'orders');
        $this->assertCount(1, $wrongTeamViews);
        $this->assertSame('Public Unlocked Shared', $wrongTeamViews[0]->name);
        $this->assertFalse($wrongTeamViews[0]->canEdit);

        // User on team 10 sees both views, with canEdit = false on both unlocked shared views.
        $rightTeamViews = $store->listViews($rightTeamReq, 'orders');
        $this->assertCount(2, $rightTeamViews);
        $this->assertFalse($rightTeamViews[0]->canEdit);
        $this->assertFalse($rightTeamViews[1]->canEdit);
    }

    public function test_nullable_tenant_scope_upserts_clean_up_duplicate_rows_and_acquire_cache_lock(): void
    {
        $user = $this->makeUser(55);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $user);

        // Seed accidental duplicate rows for nullable tenant_scope in both preferences and states tables.
        $now = now();
        DB::table('tabula_user_preferences')->insert([
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'owner_type' => $user::class,
                'owner_id' => '55',
                'tenant_scope' => null,
                'schema_version' => 1,
                'preferences' => json_encode(['visible' => ['old1']], JSON_THROW_ON_ERROR),
                'created_at' => $now->subMinute(),
                'updated_at' => $now->subMinute(),
            ],
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'owner_type' => $user::class,
                'owner_id' => '55',
                'tenant_scope' => null,
                'schema_version' => 1,
                'preferences' => json_encode(['visible' => ['old2']], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('tabula_user_states')->insert([
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'owner_type' => $user::class,
                'owner_id' => '55',
                'tenant_scope' => null,
                'state' => json_encode(['search' => 'dup1'], JSON_THROW_ON_ERROR),
                'created_at' => $now->subMinute(),
                'updated_at' => $now->subMinute(),
            ],
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'owner_type' => $user::class,
                'owner_id' => '55',
                'tenant_scope' => null,
                'state' => json_encode(['search' => 'dup2'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $prefStore = new DatabasePreferenceStore(scopeResolver: null);
        $stateStore = new DatabaseStateStore(preferences: new PreferenceManager);
        config()->set('tabula.preferences.drivers.database.scope_resolver', null);

        $expectedPrefLockKey = 'tabula:upsert:prefs:orders:'.$user::class.':55';
        $expectedStateLockKey = 'tabula:upsert:state:orders:'.$user::class.':55';
        $mockLock = new class
        {
            public int $calls = 0;

            public function block(int $seconds, callable $callback): mixed
            {
                $this->calls++;

                return $callback();
            }
        };

        Cache::shouldReceive('lock')
            ->once()
            ->with($expectedPrefLockKey, 5)
            ->andReturn($mockLock);

        Cache::shouldReceive('lock')
            ->once()
            ->with($expectedStateLockKey, 5)
            ->andReturn($mockLock);

        $prefStore->savePreferences($req, 'orders', new ColumnPreferences(visible: ['fresh']));
        $stateStore->put($req, 'orders', ['search' => 'fresh']);

        $this->assertSame(2, $mockLock->calls);
        $this->assertSame(1, DB::table('tabula_user_preferences')->whereNull('tenant_scope')->count());
        $this->assertSame(['fresh'], $prefStore->getPreferences($req, 'orders')?->visible);
        $this->assertSame(1, DB::table('tabula_user_states')->whereNull('tenant_scope')->count());
        $this->assertSame(['search' => 'fresh'], $stateStore->get($req, 'orders'));
    }

    public function test_preference_manager_falls_back_to_tabula_tenant_resolver_when_scope_resolver_is_unset_or_null(): void
    {
        $manager = $this->app->make(PreferenceManager::class);
        $user = $this->makeUser(77);
        $request = Request::create('/orders');
        $request->setUserResolver(static fn () => $user);

        try {
            $activeTenant = 'tenant-a';
            Tabula::resolveTenantUsing(static function () use (&$activeTenant): string {
                return $activeTenant;
            });

            // Null config falls back to Tabula::tenantResolver() in both resolveTenantScope() and driver('database').
            config()->set('tabula.preferences.drivers.database.scope_resolver', null);
            $this->assertSame('tenant-a', $manager->resolveTenantScope($request));

            $store = $manager->driver('database');
            $this->assertInstanceOf(DatabasePreferenceStore::class, $store);
            $this->assertSame('tenant-a', $store->resolveTenantScope($request));

            $store->savePreferences($request, 'orders', new ColumnPreferences(visible: ['order_number']));
            $activeTenant = 'tenant-b';
            $this->assertSame('tenant-b', $manager->resolveTenantScope($request));
            $this->assertSame('tenant-b', $store->resolveTenantScope($request));
            $this->assertNull($store->getPreferences($request, 'orders'));

            // Unset config key also falls back cleanly, including invokable class-string resolvers.
            config()->set('tabula.preferences.drivers.database', []);
            Tabula::resolveTenantUsing(StubPreferenceTenantResolver::class);
            $this->assertSame('invokable-tenant', $manager->resolveTenantScope($request));

            $invokableStore = $manager->driver('database');
            $this->assertInstanceOf(DatabasePreferenceStore::class, $invokableStore);
            $this->assertSame('invokable-tenant', $invokableStore->resolveTenantScope($request));

            // Explicit config scope_resolver takes precedence over Tabula::tenantResolver().
            config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): string => 'config-tenant');
            $this->assertSame('config-tenant', $manager->resolveTenantScope($request));

            $configStore = $manager->driver('database');
            $this->assertInstanceOf(DatabasePreferenceStore::class, $configStore);
            $this->assertSame('config-tenant', $configStore->resolveTenantScope($request));

            // Clearing the global resolver with null config restores null tenant scope.
            config()->set('tabula.preferences.drivers.database.scope_resolver', null);
            Tabula::clearTenantResolver();
            $this->assertNull($manager->resolveTenantScope($request));
            $clearedStore = $manager->driver('database');
            $this->assertInstanceOf(DatabasePreferenceStore::class, $clearedStore);
            $this->assertNull($clearedStore->resolveTenantScope($request));
        } finally {
            Tabula::clearTenantResolver();
        }
    }

    public function test_preference_manager_normalizes_empty_and_whitespace_scope_resolver_before_fallback(): void
    {
        $manager = $this->app->make(PreferenceManager::class);
        $user = $this->makeUser(78);
        $request = Request::create('/orders');
        $request->setUserResolver(static fn () => $user);

        try {
            Tabula::resolveTenantUsing(static fn (): string => 'fallback-tenant');

            foreach (['', '   '] as $blankResolver) {
                config()->set('tabula.preferences.drivers.database.scope_resolver', $blankResolver);
                $this->assertSame('fallback-tenant', $manager->resolveTenantScope($request));

                $store = $manager->driver('database');
                $this->assertInstanceOf(DatabasePreferenceStore::class, $store);
                $this->assertSame('fallback-tenant', $store->resolveTenantScope($request));
            }

            Tabula::clearTenantResolver();
            config()->set('tabula.preferences.drivers.database.scope_resolver', '');
            $this->assertNull($manager->resolveTenantScope($request));

            $clearedStore = $manager->driver('database');
            $this->assertInstanceOf(DatabasePreferenceStore::class, $clearedStore);
            $this->assertNull($clearedStore->resolveTenantScope($request));
        } finally {
            Tabula::clearTenantResolver();
        }
    }

    private function migrateTabulaTables(): void
    {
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

    private function makeUser(int $id): User
    {
        $user = new class extends User
        {
            protected $table = 'users';

            protected $guarded = [];

            public ?int $team_id = null;
        };
        $user->id = $id;
        $user->exists = true;

        return $user;
    }
}

final class StubPreferenceTenantResolver
{
    public function __invoke(Request $request): string
    {
        return 'invokable-tenant';
    }
}
