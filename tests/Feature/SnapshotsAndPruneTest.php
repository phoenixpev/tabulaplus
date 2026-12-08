<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Exports\ExportStatusManager;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Snapshots\SnapshotManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class SnapshotsAndPruneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');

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

    public function test_shareable_snapshots_work_with_cache_and_database_stores_and_strip_unauthorized_columns_and_filters(): void
    {
        Order::create(['order_number' => 'SNAP-1', 'status' => 'pending', 'amount_cents' => 500]);
        Order::create(['order_number' => 'SNAP-2', 'status' => 'completed', 'amount_cents' => 900]);

        Route::table('/snap-orders', SnapshotOrdersTable::class)->name('snap.orders');
        Route::table('/snap-disabled', SnapshotDisabledTable::class)->name('snap.disabled');

        // Disabled snapshots return 403.
        $this->postJson('/snap-disabled/set', [
            'operation' => 'create_snapshot',
            'state' => ['search' => 'SNAP-1'],
        ])->assertStatus(403);

        $creator = new GenericUser(['id' => 1]);

        foreach (['cache', 'database'] as $driver) {
            config()->set('tabula.snapshots.driver', $driver);

            $createRes = $this->actingAs($creator)->postJson('/snap-orders/set', [
                'operation' => 'create_snapshot',
                'state' => [
                    'search' => 'SNAP-1',
                    'filters' => [
                        'status' => 'pending',
                        'hidden_filter' => 'secret',
                    ],
                    'sort' => [
                        ['column' => 'hidden_col', 'direction' => 'desc'],
                        ['column' => 'order_number', 'direction' => 'asc'],
                    ],
                ],
            ], ['Idempotency-Key' => "snap-{$driver}-1"]);

            $createRes->assertStatus(201)
                ->assertJsonPath('ok', true);

            $snapshotId = (string) $createRes->json('snapshot_id');
            $url = (string) $createRes->json('url');
            $this->assertStringContainsString("snapshot={$snapshotId}", $url);

            // Idempotency replay returns same snapshot_id.
            $this->actingAs($creator)->postJson('/snap-orders/set', [
                'operation' => 'create_snapshot',
                'state' => [
                    'search' => 'SNAP-1',
                    'filters' => [
                        'status' => 'pending',
                        'hidden_filter' => 'secret',
                    ],
                    'sort' => [
                        ['column' => 'hidden_col', 'direction' => 'desc'],
                        ['column' => 'order_number', 'direction' => 'asc'],
                    ],
                ],
            ], ['Idempotency-Key' => "snap-{$driver}-1"])
                ->assertStatus(201)
                ->assertHeader('Idempotent-Replayed', 'true')
                ->assertJsonPath('snapshot_id', $snapshotId);

            // Resolving ?snapshot=... (even as unauthenticated visitor) applies sanitized state and enforces authorize().
            $this->app->make('auth')->forgetGuards();
            $this->getJson($url)
                ->assertOk()
                ->assertJsonPath('state.search', 'SNAP-1')
                ->assertJsonPath('state.filters.status', 'pending')
                ->assertJsonMissingPath('state.filters.hidden_filter')
                ->assertJsonPath('state.sort.0.column', 'order_number')
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.cells.order_number', 'SNAP-1');

            // Authorization still enforced when ?snapshot= is visited.
            $this->getJson($url.'&deny=1')->assertStatus(403);
        }

        // Cross-tenant scope isolation for snapshots.
        $tenant = 'tenant-a';
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$tenant): string {
            return $tenant;
        });

        $tenantSnap = $this->postJson('/snap-orders/set', [
            'operation' => 'create_snapshot',
            'state' => ['search' => 'SNAP-2'],
        ])->assertStatus(201);

        $tenant = 'tenant-b';
        $this->getJson((string) $tenantSnap->json('url'))
            ->assertOk()
            ->assertJsonPath('state.search', '')
            ->assertJsonCount(2, 'data');
    }

    public function test_tabula_prune_command_cleans_expired_exports_imports_snapshots_and_completed_or_expired_batches(): void
    {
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

        // 1. Expired vs active cache + DB exports.
        Storage::disk('local')->put('tabula/exports/exp-old.csv', 'old');
        Storage::disk('local')->put('tabula/exports/exp-live.csv', 'live');
        Storage::disk('local')->put('tabula/exports/exp-db-old.csv', 'db-old');
        Storage::disk('local')->put('tabula/exports/exp-db-live.csv', 'db-live');

        $exports = $this->app->make(ExportStatusManager::class);
        $exports->store('cache')->put('exp-old', [
            'export_id' => 'exp-old',
            'table_name' => 'orders',
            'owner_id' => 'user:1',
            'status' => 'completed',
            'disk' => 'local',
            'path' => 'tabula/exports/exp-old.csv',
            'expires_at' => CarbonImmutable::now()->subMinutes(10)->toIso8601String(),
        ], 60);
        $exports->store('cache')->put('exp-live', [
            'export_id' => 'exp-live',
            'table_name' => 'orders',
            'owner_id' => 'user:1',
            'status' => 'completed',
            'disk' => 'local',
            'path' => 'tabula/exports/exp-live.csv',
            'expires_at' => CarbonImmutable::now()->addMinutes(30)->toIso8601String(),
        ], 60);
        $exports->store('database')->put('01J00000000000000000000001', [
            'export_id' => '01J00000000000000000000001',
            'table_name' => 'orders',
            'owner_id' => 'user:1',
            'status' => 'completed',
            'format' => 'csv',
            'disk' => 'local',
            'path' => 'tabula/exports/exp-db-old.csv',
            'expires_at' => CarbonImmutable::now()->subMinutes(10)->toIso8601String(),
        ], 60);
        $exports->store('database')->put('01J00000000000000000000002', [
            'export_id' => '01J00000000000000000000002',
            'table_name' => 'orders',
            'owner_id' => 'user:1',
            'status' => 'completed',
            'format' => 'csv',
            'disk' => 'local',
            'path' => 'tabula/exports/exp-db-live.csv',
            'expires_at' => CarbonImmutable::now()->addMinutes(30)->toIso8601String(),
        ], 60);

        // 2. Expired vs active temp import metadata, companion -rows.json payloads, and error CSV.
        Storage::disk('local')->put('tabula/imports/imp-old.json', json_encode([
            'import_id' => 'imp-old',
            'error_report_path' => 'tabula/imports/imp-old-errors.csv',
            'rows_payload_file' => true,
            'expires_at' => CarbonImmutable::now()->subMinutes(5)->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('tabula/imports/imp-old-errors.csv', 'err');
        Storage::disk('local')->put('tabula/imports/imp-old-rows.json', json_encode([['order_number' => 'OLD-1']], JSON_THROW_ON_ERROR));

        Storage::disk('local')->put('tabula/imports/imp-live.json', json_encode([
            'import_id' => 'imp-live',
            'error_report_path' => 'tabula/imports/imp-live-errors.csv',
            'rows_payload_file' => true,
            'expires_at' => CarbonImmutable::now()->addMinutes(30)->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('tabula/imports/imp-live-errors.csv', 'live err');
        Storage::disk('local')->put('tabula/imports/imp-live-rows.json', json_encode([['order_number' => 'LIVE-1']], JSON_THROW_ON_ERROR));

        Storage::disk('local')->put('tabula/imports/imp-orphan-rows.json', json_encode([['order_number' => 'ORPHAN-1']], JSON_THROW_ON_ERROR));
        @touch(Storage::disk('local')->path('tabula/imports/imp-orphan-rows.json'), time() - 7200);

        // 3. Expired vs active snapshots (both cache and DB).
        $snapshots = $this->app->make(SnapshotManager::class);
        $snapshots->store('cache')->put('snap-c-old', 'orders', null, null, null, ['search' => 'x'], CarbonImmutable::now()->subMinute());
        $snapshots->store('cache')->put('snap-c-live', 'orders', null, null, null, ['search' => 'y'], CarbonImmutable::now()->addHour());
        $snapshots->store('database')->put('snap-d-old', 'orders', null, null, null, ['search' => 'x'], CarbonImmutable::now()->subMinute());
        $snapshots->store('database')->put('snap-d-live', 'orders', null, null, null, ['search' => 'y'], CarbonImmutable::now()->addHour());

        // 4. Completed / expired / pending bulk action batches.
        RunBulkActionJob::writeBatchState('batch-completed', [
            'batch_id' => 'batch-completed',
            'status' => 'completed',
        ]);
        RunBulkActionJob::writeBatchState('batch-expired', [
            'batch_id' => 'batch-expired',
            'status' => 'pending',
            'expires_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
        ]);
        RunBulkActionJob::writeBatchState('batch-pending', [
            'batch_id' => 'batch-pending',
            'status' => 'pending',
            'expires_at' => CarbonImmutable::now()->addHour()->toIso8601String(),
        ]);

        $this->artisan('tabula:prune')->assertSuccessful();

        // Expired artifacts removed, active artifacts preserved.
        $this->assertFalse(Storage::disk('local')->exists('tabula/exports/exp-old.csv'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/exports/exp-live.csv'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/exports/exp-db-old.csv'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/exports/exp-db-live.csv'));
        $this->assertNull($exports->store('cache')->get('exp-old'));
        $this->assertNotNull($exports->store('cache')->get('exp-live'));
        $this->assertNull($exports->store('database')->get('01J00000000000000000000001'));
        $this->assertNotNull($exports->store('database')->get('01J00000000000000000000002'));

        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-old.json'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-old-errors.csv'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-old-rows.json'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-orphan-rows.json'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/imports/imp-live.json'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/imports/imp-live-errors.csv'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/imports/imp-live-rows.json'));

        $this->assertNull($snapshots->store('cache')->get('snap-c-old', 'orders'));
        $this->assertNotNull($snapshots->store('cache')->get('snap-c-live', 'orders'));
        $this->assertNull($snapshots->store('database')->get('snap-d-old', 'orders'));
        $this->assertNotNull($snapshots->store('database')->get('snap-d-live', 'orders'));

        $this->assertNull(RunBulkActionJob::readBatchState('batch-completed'));
        $this->assertNull(RunBulkActionJob::readBatchState('batch-expired'));
        $this->assertNotNull(RunBulkActionJob::readBatchState('batch-pending'));
    }
}

final class SnapshotOrdersTable extends AbstractTable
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
            TextColumn::make('hidden_col')->sortable()->visible(false),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
            SelectFilter::make('hidden_filter')->options(['secret' => 'Secret'])->visible(false),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->shareableSnapshots(true, 14);
    }
}

final class SnapshotDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}
