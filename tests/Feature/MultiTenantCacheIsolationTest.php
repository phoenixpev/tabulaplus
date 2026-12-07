<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class MultiTenantCacheIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('role');
            $table->unsignedBigInteger('team_id');
            $table->timestamps();
        });

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        Schema::create('tabula_exports', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('owner_id', 128);
            $table->string('status', 32);
            $table->string('format', 16);
            $table->string('disk', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('filename', 255)->nullable();
            $table->integer('processed_rows')->default(0);
            $table->integer('total_rows')->nullable();
            $table->text('download_url')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Storage::fake('local');

        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function (Request $request): ?string {
            $team = $request->route('team');

            return $team instanceof Team ? 'team:'.$team->id : null;
        });
        config()->set('tabula.exports.queue.status_store', 'database');
        config()->set('tabula.routing.export_throttle', null);
    }

    public function test_interleaved_requests_across_tenants_and_roles_have_zero_cache_bleed_and_invalidate_on_mutation(): void
    {
        $alpha = Team::create(['name' => 'Alpha Corp', 'slug' => 'alpha']);
        $beta = Team::create(['name' => 'Beta Corp', 'slug' => 'beta']);

        $alphaOne = Order::create([
            'team_id' => $alpha->id,
            'order_number' => 'ALPHA-1',
            'status' => 'pending',
            'amount_cents' => 1500,
            'is_priority' => false,
            'internal_secret' => 'ALPHA-AUD-1',
        ]);
        $alphaTwo = Order::create([
            'team_id' => $alpha->id,
            'order_number' => 'ALPHA-2',
            'status' => 'completed',
            'amount_cents' => 2500,
            'is_priority' => false,
            'internal_secret' => 'ALPHA-AUD-2',
        ]);
        $alphaExec = Order::create([
            'team_id' => $alpha->id,
            'order_number' => 'ALPHA-EXEC',
            'status' => 'pending',
            'amount_cents' => 9900,
            'is_priority' => true,
            'internal_secret' => 'ALPHA-EXEC-KEY',
        ]);
        $betaOne = Order::create([
            'team_id' => $beta->id,
            'order_number' => 'BETA-1',
            'status' => 'pending',
            'amount_cents' => 500,
            'is_priority' => false,
            'internal_secret' => 'BETA-AUD-1',
        ]);

        Route::model('team', Team::class);
        Route::table('/tenants/{team}/orders', MultiTenantCachedOrdersTable::class)
            ->name('tenants.orders')
            ->scopeBindings();

        $adminA = $this->makePersonaUser(101, 'admin', $alpha->id);
        $viewerA = $this->makePersonaUser(102, 'viewer', $alpha->id);
        $adminB = $this->makePersonaUser(201, 'admin', $beta->id);

        // Save views scoped to respective tenants and roles.
        $this->actingAs($adminA)->postJson('/tenants/alpha/orders/set', [
            'operation' => 'save_view',
            'name' => 'Alpha Admin Private',
            'is_shared' => false,
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertStatus(201);

        $this->actingAs($adminA)->postJson('/tenants/alpha/orders/set', [
            'operation' => 'save_view',
            'name' => 'Alpha Admin Role Only',
            'is_shared' => true,
            'visible_to_roles' => ['admin'],
            'state' => ['search' => 'ALPHA-EXEC'],
        ])->assertStatus(201);

        $this->actingAs($adminA)->postJson('/tenants/alpha/orders/set', [
            'operation' => 'save_view',
            'name' => 'Alpha Team Shared',
            'is_shared' => true,
            'visible_to_roles' => ['admin', 'viewer'],
            'state' => ['filters' => ['status' => 'completed']],
        ])->assertStatus(201);

        $this->actingAs($adminB)->postJson('/tenants/beta/orders/set', [
            'operation' => 'save_view',
            'name' => 'Beta Admin Shared',
            'is_shared' => true,
            'visible_to_roles' => ['admin'],
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertStatus(201);

        $this->flushSession();

        // 1. Interleave GET: Admin A -> Viewer A -> Admin B -> Guest.
        $resAdminA = $this->actingAs($adminA)->getJson('/tenants/alpha/orders')->assertOk();
        $resAdminA->assertJsonPath('meta.total', 3)
            ->assertJsonPath('dynamic.tab_counts.all', 3)
            ->assertJsonPath('dynamic.tab_counts.pending', 2)
            ->assertJsonPath('dynamic.tab_counts.completed', 1)
            ->assertJsonPath('dynamic.tab_counts.priority_audit', 1);
        $this->assertSame(
            ['ALPHA-1', 'ALPHA-2', 'ALPHA-EXEC'],
            array_column(array_column($resAdminA->json('data'), 'cells'), 'order_number'),
        );
        $this->assertContains('internal_secret', array_column($resAdminA->json('schema.columns'), 'key'));
        $this->assertSame(
            ['Alpha Admin Private', 'Alpha Admin Role Only', 'Alpha Team Shared'],
            array_column($resAdminA->json('dynamic.views'), 'name'),
        );
        $scopeAdminA = (string) $resAdminA->json('dynamic.client_storage_scope');

        $resViewerA = $this->actingAs($viewerA)->getJson('/tenants/alpha/orders')->assertOk();
        $resViewerA->assertJsonPath('meta.total', 2)
            ->assertJsonPath('dynamic.tab_counts.all', 2)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('dynamic.tab_counts.completed', 1);
        $this->assertArrayNotHasKey('priority_audit', $resViewerA->json('dynamic.tab_counts'));
        $this->assertSame(
            ['ALPHA-1', 'ALPHA-2'],
            array_column(array_column($resViewerA->json('data'), 'cells'), 'order_number'),
        );
        $this->assertNotContains('internal_secret', array_column($resViewerA->json('schema.columns'), 'key'));
        $this->assertArrayNotHasKey('internal_secret', $resViewerA->json('data.0.cells'));
        $this->assertSame(
            ['Alpha Team Shared'],
            array_column($resViewerA->json('dynamic.views'), 'name'),
        );
        $scopeViewerA = (string) $resViewerA->json('dynamic.client_storage_scope');
        $this->assertNotSame($scopeAdminA, $scopeViewerA);

        $resAdminB = $this->actingAs($adminB)->getJson('/tenants/beta/orders')->assertOk();
        $resAdminB->assertJsonPath('meta.total', 1)
            ->assertJsonPath('dynamic.tab_counts.all', 1)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('dynamic.tab_counts.completed', 0)
            ->assertJsonPath('dynamic.tab_counts.priority_audit', 0);
        $this->assertSame(
            ['BETA-1'],
            array_column(array_column($resAdminB->json('data'), 'cells'), 'order_number'),
        );
        $this->assertSame(
            ['Beta Admin Shared'],
            array_column($resAdminB->json('dynamic.views'), 'name'),
        );
        $this->assertNotSame($scopeAdminA, (string) $resAdminB->json('dynamic.client_storage_scope'));

        // Guest and cross-tenant Admin A targeting Team B must be denied (403).
        $this->app['auth']->forgetGuards();
        $this->getJson('/tenants/alpha/orders')->assertStatus(403);
        $this->actingAs($adminA)->getJson('/tenants/beta/orders')->assertStatus(403);

        // 2. Cache hits keep each persona isolated with zero duplicate SQL reads on repeat GET.
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        $hitAdminA = $this->actingAs($adminA)->getJson('/tenants/alpha/orders')->assertOk();
        $queriesAdminHit = DB::connection()->getQueryLog();
        $hitAdminA->assertJsonPath('meta.total', 3);
        $orderQueries = array_filter(
            array_column($queriesAdminHit, 'query'),
            static fn (string $sql): bool => str_contains($sql, '"orders"'),
        );
        $this->assertCount(0, $orderQueries);

        $hitViewerA = $this->actingAs($viewerA)->getJson('/tenants/alpha/orders')->assertOk();
        $hitViewerA->assertJsonPath('meta.total', 2);
        $this->assertNotContains('internal_secret', array_column($hitViewerA->json('schema.columns'), 'key'));
        DB::connection()->disableQueryLog();

        // 3. Export isolation across tenants and roles.
        $csvAdminA = $this->actingAs($adminA)->postJson('/tenants/alpha/orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ]);
        $csvAdminA->assertOk();
        $contentA = $csvAdminA->streamedContent();
        $this->assertStringContainsString('ALPHA-EXEC', $contentA);
        $this->assertStringNotContainsString('BETA-1', $contentA);

        $csvAdminB = $this->actingAs($adminB)->postJson('/tenants/beta/orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ]);
        $csvAdminB->assertOk();
        $contentB = $csvAdminB->streamedContent();
        $this->assertStringContainsString('BETA-1', $contentB);
        $this->assertStringNotContainsString('ALPHA-1', $contentB);
        $this->assertStringNotContainsString('ALPHA-EXEC', $contentB);

        // Viewer A is blocked from exporting sensitive/admin-only exports (403).
        $this->actingAs($viewerA)->postJson('/tenants/alpha/orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(403);

        // Queued export isolation: Admin A's export status & signed download cannot be accessed by Admin B or Viewer A.
        Route::table('/tenants-queued/{team}/orders', QueuedTenantExportOrdersTable::class)
            ->name('tenants.queued.orders')
            ->scopeBindings();

        $queuedInit = $this->actingAs($adminA)->postJson('/tenants-queued/alpha/orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $exportId = (string) $queuedInit->json('export_id');
        $statusResA = $this->actingAs($adminA)->getJson("/tenants-queued/alpha/orders/export/{$exportId}")
            ->assertOk()
            ->assertJsonPath('status', 'completed');
        $downloadUrl = (string) $statusResA->json('download_url');
        $this->assertNotSame('', $downloadUrl);

        $this->actingAs($adminB)->getJson("/tenants-queued/beta/orders/export/{$exportId}")->assertStatus(403);
        $this->actingAs($viewerA)->getJson("/tenants-queued/alpha/orders/export/{$exportId}")->assertStatus(403);
        $this->actingAs($adminB)->get($downloadUrl)->assertStatus(403);
        $this->actingAs($viewerA)->get($downloadUrl)->assertStatus(403);

        $downloadA = $this->actingAs($adminA)->get($downloadUrl)->assertOk();
        $downloadedCsvA = $downloadA->streamedContent();
        $this->assertStringContainsString('ALPHA-EXEC', $downloadedCsvA);
        $this->assertStringNotContainsString('BETA-1', $downloadedCsvA);

        // 4. Mutation invalidates BOTH ResponseCache AND Cached count + TabCountResolver immediately.
        $alphaOneKey = (string) $resAdminA->json('data.0._key');
        $alphaOneVersion = (string) $resAdminA->json('data.0._version');
        $alphaTwoKey = (string) $resAdminA->json('data.1._key');

        $this->actingAs($adminA)->postJson('/tenants/alpha/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $alphaOneKey,
            'column' => 'status',
            'interaction' => 'update',
            'version' => $alphaOneVersion,
            'payload' => ['value' => 'completed'],
        ])->assertOk()
            ->assertJsonPath('row.cells.status', 'completed');

        $this->assertSame('completed', $alphaOne->fresh()->status);

        // Flush session so Viewer A does NOT rely on sticky write-session bypass.
        $this->flushSession();

        $afterUpdateViewer = $this->actingAs($viewerA)->getJson('/tenants/alpha/orders')->assertOk();
        $afterUpdateViewer->assertJsonPath('meta.total', 2)
            ->assertJsonPath('dynamic.tab_counts.all', 2)
            ->assertJsonPath('dynamic.tab_counts.pending', 0)
            ->assertJsonPath('dynamic.tab_counts.completed', 2)
            ->assertJsonPath('data.0.cells.status', 'completed');

        $afterUpdateAdmin = $this->actingAs($adminA)->getJson('/tenants/alpha/orders')->assertOk();
        $afterUpdateAdmin->assertJsonPath('meta.total', 3)
            ->assertJsonPath('dynamic.tab_counts.all', 3)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('dynamic.tab_counts.completed', 2);

        // QuickCreate adds a new row on Alpha -> immediate cache invalidation across Viewer A and Admin A.
        $this->actingAs($adminA)->postJson('/tenants/alpha/orders/set', [
            'operation' => 'create_row',
            'values' => ['order_number' => 'ALPHA-NEW'],
        ])->assertStatus(201);

        $this->flushSession();

        $afterCreateViewer = $this->actingAs($viewerA)->getJson('/tenants/alpha/orders')->assertOk();
        $afterCreateViewer->assertJsonPath('meta.total', 3)
            ->assertJsonPath('dynamic.tab_counts.all', 3)
            ->assertJsonPath('dynamic.tab_counts.pending', 1);

        // Bulk archive action deletes ALPHA-2 -> total drops cleanly for Viewer A & Admin A while Team B stays untouched.
        $this->actingAs($adminA)->postJson('/tenants/alpha/orders/action', [
            'scope' => 'bulk',
            'action' => 'archive',
            'keys' => [$alphaTwoKey],
        ])->assertOk();

        $this->assertSoftDeleted('orders', ['id' => $alphaTwo->id]);

        $this->flushSession();

        $afterDeleteViewer = $this->actingAs($viewerA)->getJson('/tenants/alpha/orders')->assertOk();
        $afterDeleteViewer->assertJsonPath('meta.total', 2)
            ->assertJsonPath('dynamic.tab_counts.all', 2)
            ->assertJsonPath('dynamic.tab_counts.completed', 1);

        $this->actingAs($adminB)->getJson('/tenants/beta/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.cells.order_number', 'BETA-1');

        $this->assertSame('pending', $betaOne->fresh()->status);
        $this->assertFalse($alphaExec->fresh()->trashed());
    }

    public function test_shared_cache_with_vary_by_user_false_isolates_tenants_and_query_buffer_counts(): void
    {
        $alpha = Team::create(['name' => 'Tenant Alpha', 'slug' => 't-alpha']);
        $beta = Team::create(['name' => 'Tenant Beta', 'slug' => 't-beta']);

        Order::create(['team_id' => $alpha->id, 'order_number' => 'T-ALPHA-1', 'status' => 'pending', 'amount_cents' => 100]);
        Order::create(['team_id' => $alpha->id, 'order_number' => 'T-ALPHA-2', 'status' => 'pending', 'amount_cents' => 200]);
        Order::create(['team_id' => $beta->id, 'order_number' => 'T-BETA-1', 'status' => 'completed', 'amount_cents' => 300]);

        Route::model('team', Team::class);
        Route::table('/shared-cache/{team}/orders', SharedCacheTenantOrdersTable::class)
            ->name('shared.cache.orders')
            ->scopeBindings();
        Route::table('/count-only/{team}/orders', CountBufferOnlyOrdersTable::class)
            ->name('count.only.orders')
            ->scopeBindings();

        // Warm response cache on Team Alpha with varyByUser = false (Guest + Authenticated user on same team).
        $guestAlpha = $this->getJson('/shared-cache/t-alpha/orders')->assertOk();
        $guestAlpha->assertJsonPath('meta.total', 2)
            ->assertJsonPath('dynamic.tab_counts.pending', 2)
            ->assertJsonPath('schema.preference_driver', 'client');

        // Team Beta must NOT hit Team Alpha's varyByUser=false cache key!
        $guestBeta = $this->getJson('/shared-cache/t-beta/orders')->assertOk();
        $guestBeta->assertJsonPath('meta.total', 1)
            ->assertJsonPath('dynamic.tab_counts.pending', 0)
            ->assertJsonPath('dynamic.tab_counts.completed', 1)
            ->assertJsonPath('data.0.cells.order_number', 'T-BETA-1');

        // Without ResponseCache (QueryCacheBuffer only), CountStrategy::Cached + TabCountResolver isolate tenants cleanly
        // and invalidate immediately when Team Alpha creates an order.
        $alphaAdmin = $this->makePersonaUser(301, 'admin', $alpha->id);
        $betaAdmin = $this->makePersonaUser(302, 'admin', $beta->id);

        $this->actingAs($alphaAdmin)->getJson('/count-only/t-alpha/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('dynamic.tab_counts.pending', 2);

        $this->actingAs($betaAdmin)->getJson('/count-only/t-beta/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('dynamic.tab_counts.pending', 0);

        $this->actingAs($alphaAdmin)->postJson('/count-only/t-alpha/orders/set', [
            'operation' => 'create_row',
            'values' => ['order_number' => 'T-ALPHA-3'],
        ])->assertStatus(201);

        $this->flushSession();

        $this->actingAs($alphaAdmin)->getJson('/count-only/t-alpha/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('dynamic.tab_counts.pending', 3);

        $this->actingAs($betaAdmin)->getJson('/count-only/t-beta/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    private function makePersonaUser(int $id, string $role, int $teamId): TenantTestUser
    {
        return TenantTestUser::create([
            'id' => $id,
            'name' => ucfirst($role).' '.$id,
            'role' => $role,
            'team_id' => $teamId,
        ]);
    }
}

final class MultiTenantCachedOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        $user = $request->user();
        $team = $this->context()->route('team');

        return $user !== null
            && $team instanceof Team
            && (int) ($user->team_id ?? 0) === $team->id;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->cache(ttlSeconds: 60, varyByUser: true)
            ->countStrategy(CountStrategy::Cached, cacheTtl: 60)
            ->preferenceDriver('database')
            ->allowSavedViews(true, allowShared: true)
            ->allowRowSelection();
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;
        $user = request()->user();
        $isAdmin = ($user?->role ?? null) === 'admin';

        return Order::query()
            ->where('team_id', $teamId)
            ->when(! $isAdmin, static fn (Builder $q): Builder => $q->where('is_priority', false))
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            Column::make('status')->component(
                SelectCell::make()
                    ->options(['pending' => 'Pending', 'completed' => 'Completed'])
                    ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin'),
            ),
            TextColumn::make('amount_cents'),
            TextColumn::make('internal_secret')
                ->visible(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default()->withCounts()->cacheCountsSeconds(60),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->withCounts()->cacheCountsSeconds(60),
            TableTab::make('completed', 'Completed')->matchesValue('status', 'completed')->withCounts()->cacheCountsSeconds(60),
            TableTab::make('priority_audit', 'Audit')
                ->matchesValue('is_priority', true)
                ->withCounts()
                ->cacheCountsSeconds(60)
                ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin'),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin')
            ->fields([
                QuickCreateField::text('order_number')->required(),
            ])
            ->createUsing(function (array $data): Order {
                $team = $this->context()->route('team');

                return Order::create([
                    'team_id' => $team instanceof Team ? $team->id : null,
                    'order_number' => (string) $data['order_number'],
                    'status' => 'pending',
                    'is_priority' => false,
                ]);
            });
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('archive', 'Archive')
                ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin')
                ->handle(static function (Collection $records): ActionResult {
                    foreach ($records as $record) {
                        $record->delete();
                    }

                    return ActionResult::success('Archived');
                }),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->mode(ExecutionMode::Sync)
            ->formats(['csv'])
            ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin');
    }
}

final class SharedCacheTenantOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->cache(ttlSeconds: 60, varyByUser: false)
            ->countStrategy(CountStrategy::Cached, cacheTtl: 60)
            ->preferenceDriver('database');
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()
            ->where('team_id', $teamId)
            ->where('is_priority', false)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->withCounts()->cacheCountsSeconds(60),
            TableTab::make('completed', 'Completed')->matchesValue('status', 'completed')->withCounts()->cacheCountsSeconds(60),
        ];
    }
}

final class CountBufferOnlyOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->countStrategy(CountStrategy::Cached, cacheTtl: 60);
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->withCounts()->cacheCountsSeconds(60),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->fields([
                QuickCreateField::text('order_number')->required(),
            ])
            ->createUsing(function (array $data): Order {
                $team = $this->context()->route('team');

                return Order::create([
                    'team_id' => $team instanceof Team ? $team->id : null,
                    'order_number' => (string) $data['order_number'],
                    'status' => 'pending',
                ]);
            });
    }
}

final class QueuedTenantExportOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        $user = $request->user();
        $team = $this->context()->route('team');

        return $user !== null
            && $team instanceof Team
            && (int) ($user->team_id ?? 0) === $team->id;
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->mode(ExecutionMode::Queued)
            ->formats(['csv'])
            ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin');
    }
}

final class TenantTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}
