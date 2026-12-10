<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\SummaryScope;
use Tabula\Events\FrozenSnapshotCaptured;
use Tabula\Events\FrozenSnapshotCaptureFailed;
use Tabula\Events\FrozenSnapshotDeleted;
use Tabula\Events\FrozenSnapshotSignedOff;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotStoreUnavailableException;
use Tabula\Filters\SelectFilter;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotListResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\FrozenSnapshots\Storage\FilesystemFrozenSnapshotBlobStorage;
use Tabula\FrozenSnapshots\Stores\ArrayFrozenSnapshotStore;
use Tabula\FrozenSnapshots\Stores\DatabaseFrozenSnapshotStore;
use Tabula\FrozenSnapshots\Stores\NullFrozenSnapshotStore;
use Tabula\Jobs\CaptureFrozenSnapshotJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Summaries\Average;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FrozenSnapshotLifecycleTest extends TestCase
{
    private const array CONTRACT_HEADERS = ['X-Tabula-Contract' => '1'];

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Config::set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Storage::fake('local');

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_frozen_snapshots_table.php.stub';
        $migration->up();

        Route::table('/disabled-orders', DisabledFrozenOrdersTable::class)->name('disabled.orders');
        Route::table('/close-orders', LifecycleOrdersTable::class)->name('close.orders');
        Route::table('/collection-orders', CollectionSourceFrozenTable::class)->name('collection.orders');
        Route::table('/parent-close-orders', ParentWithScopedFrozenTable::class)->name('parent.close.orders');
    }

    public function test_opt_in_zero_overhead_and_null_store_behaviour(): void
    {
        Order::create(['order_number' => 'ORD-01', 'amount_cents' => 1000]);

        // Spy on FrozenSnapshotManager to verify ZERO store resolutions occur when table does not opt in.
        $spy = new class extends AbstractFrozenStoreSpy {};
        Tabula::extendFrozenSnapshotStore('spy', static function () use ($spy) {
            $spy->resolved++;

            return new ArrayFrozenSnapshotStore;
        });
        Config::set('tabula.frozen_snapshots.driver', 'spy');

        $payloadRes = $this->getJson('/disabled-orders', self::CONTRACT_HEADERS)->assertOk();
        $this->assertFalse($payloadRes->json('schema.capabilities.frozen_snapshots'));
        $this->assertArrayNotHasKey('frozen_snapshots', $payloadRes->json('schema'));
        $this->assertNull($payloadRes->json('endpoints.frozen_snapshots'));
        $this->assertSame(0, $spy->resolved);
        $this->assertFalse($this->app->resolved(FrozenSnapshotManager::class));

        // Disabled table HTTP endpoints return 404.
        $this->getJson('/disabled-orders/frozen-snapshots', self::CONTRACT_HEADERS)->assertStatus(404);
        $this->postJson('/disabled-orders/frozen-snapshots', ['period_label' => 'Q1'], self::CONTRACT_HEADERS)->assertStatus(404);

        // Enabled table with default 'null' driver emits false/null in schema/endpoints and returns 422 on store.
        Config::set('tabula.frozen_snapshots.driver', 'null');
        $enabledNullRes = $this->getJson('/close-orders', self::CONTRACT_HEADERS)->assertOk();
        $this->assertFalse($enabledNullRes->json('schema.capabilities.frozen_snapshots'));
        $this->assertArrayNotHasKey('frozen_snapshots', $enabledNullRes->json('schema'));
        $this->assertNull($enabledNullRes->json('endpoints.frozen_snapshots'));

        $this->getJson('/close-orders/frozen-snapshots', self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $nullStorePost = $this->postJson('/close-orders/frozen-snapshots', ['period_label' => 'Q1'], self::CONTRACT_HEADERS);
        $nullStorePost->assertStatus(422)
            ->assertJsonPath('code', 'frozen_snapshot_store_unavailable')
            ->assertJsonPath('error_code', 'frozen_snapshot_store_unavailable');
    }

    public function test_database_store_sync_capture_archive_view_immutability_and_retention_lock_delete(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'filesystem');
        Config::set('tabula.frozen_snapshots.blob.disk', 'local');
        Event::fake([FrozenSnapshotCaptured::class, FrozenSnapshotDeleted::class]);

        $ord1 = Order::create(['order_number' => 'INV-100', 'status' => 'posted', 'amount_cents' => 12000, 'currency' => 'USD']);
        $ord2 = Order::create(['order_number' => 'INV-200', 'status' => 'posted', 'amount_cents' => 38000, 'currency' => 'USD']);
        Order::create(['order_number' => 'INV-300', 'status' => 'draft', 'amount_cents' => 99000, 'currency' => 'USD']);

        $creator = new GenericUser(['id' => 101, 'name' => 'Alex Rivera']);

        $schemaRes = $this->actingAs($creator)->getJson('/close-orders', self::CONTRACT_HEADERS)->assertOk();
        $this->assertTrue($schemaRes->json('schema.capabilities.frozen_snapshots'));
        $this->assertNotNull($schemaRes->json('endpoints.frozen_snapshots'));
        $this->assertSame(['csv', 'xlsx'], $schemaRes->json('schema.frozen_snapshots.export_formats'));
        $this->assertSame(7, $schemaRes->json('schema.frozen_snapshots.default_retention_days'));

        $captureRes = $this->actingAs($creator)->postJson('/close-orders/frozen-snapshots', [
            'period_label' => 'Q3 2026 Close',
            'description' => 'Posted invoices ledger',
            'state' => [
                'filters' => ['status' => 'posted'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
        ], self::CONTRACT_HEADERS);

        $captureRes->assertStatus(201)
            ->assertJsonPath('snapshot.status', 'ready')
            ->assertJsonPath('snapshot.row_count', 2)
            ->assertJsonPath('snapshot.period_label', 'Q3 2026 Close')
            ->assertJsonPath('snapshot.is_locked', true)
            ->assertJsonPath('snapshot.can_delete', false)
            ->assertJsonPath('snapshot.can_sign_off', false)
            ->assertJsonPath('integrity.status', 'verified');

        $snapshotId = (string) $captureRes->json('snapshot.id');

        // Confirm internal fields are NEVER exposed in summary JSON.
        $summaryKeys = array_keys((array) $captureRes->json('snapshot'));
        foreach (['storage_path', 'storage_disk', 'created_by_actor_id', 'created_by_id', 'signature', 'row_stream_hash', 'blob_sha256'] as $secretKey) {
            $this->assertNotContains($secretKey, $summaryKeys);
        }

        // Mutate and soft-delete live DB rows after period close!
        $ord1->update(['amount_cents' => 77777]);
        $ord2->delete();

        // Opening frozen Archive Mode shows exact immutable values & summaries at freeze time.
        $viewer = new GenericUser(['id' => 202, 'name' => 'Jane Controller']);
        $archiveRes = $this->actingAs($viewer)->getJson("/close-orders/frozen-snapshots/{$snapshotId}?sort=amount_cents:desc", self::CONTRACT_HEADERS);
        $archiveRes->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('integrity.status', 'verified')
            ->assertJsonPath('frozen_snapshot.query_state.filters.status', 'posted')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.cells.order_number', 'INV-200')
            ->assertJsonPath('data.0.cells.amount_cents', 38000)
            ->assertJsonPath('data.1.cells.order_number', 'INV-100')
            ->assertJsonPath('data.1.cells.amount_cents', 12000)
            ->assertJsonPath('summaries.amount_cents.0.value', 50000);

        // Attempting DELETE while under 7-day retention lock returns 423 Locked.
        $this->actingAs($creator)->deleteJson("/close-orders/frozen-snapshots/{$snapshotId}", [], self::CONTRACT_HEADERS)
            ->assertStatus(423)
            ->assertJsonPath('code', 'frozen_snapshot_locked')
            ->assertJsonPath('error_code', 'frozen_snapshot_locked')
            ->assertJsonPath('is_permanently_locked', false);

        // Create an unlocked snapshot (retention_days: 0) and confirm DELETE removes DB + blob.
        $unlockedRes = $this->actingAs($creator)->postJson('/close-orders/frozen-snapshots', [
            'period_label' => 'Unlocked Scratch Close',
            'retention_days' => 0,
        ], self::CONTRACT_HEADERS)->assertStatus(201);

        $unlockedId = (string) $unlockedRes->json('snapshot.id');
        $unlockedRow = DB::table('tabula_frozen_snapshots')->where('id', $unlockedId)->first();
        $this->assertNotNull($unlockedRow);
        $this->assertTrue(Storage::disk('local')->exists((string) $unlockedRow->storage_path));

        $this->actingAs($creator)->deleteJson("/close-orders/frozen-snapshots/{$unlockedId}", [], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('id', $unlockedId);

        $this->assertNull(DB::table('tabula_frozen_snapshots')->where('id', $unlockedId)->first());
        $this->assertFalse(Storage::disk('local')->exists((string) $unlockedRow->storage_path));

        Event::assertDispatched(FrozenSnapshotCaptured::class, 2);
        Event::assertDispatched(FrozenSnapshotDeleted::class, 1);
    }

    public function test_queued_capture_job_tenancy_rehydration_polling_and_failure_cleanup(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'filesystem');
        Config::set('tabula.frozen_snapshots.blob.disk', 'local');
        Config::set('tabula.frozen_snapshots.sync_row_threshold', 1);

        $initializedTenant = null;
        $finalized = false;
        Config::set('tabula.queue.tenancy_initializer', static function (TableExecutionContext $ctx) use (&$initializedTenant): void {
            $initializedTenant = $ctx->tenantScope;
        });
        Config::set('tabula.queue.tenancy_finalizer', static function () use (&$finalized): void {
            $finalized = true;
        });

        Order::create(['order_number' => 'Q-01', 'amount_cents' => 100]);
        Order::create(['order_number' => 'Q-02', 'amount_cents' => 200]);

        Queue::fake();
        $user = new GenericUser(['id' => 11, 'name' => 'Async User']);

        $queuedRes = $this->actingAs($user)->postJson('/close-orders/frozen-snapshots', [
            'period_label' => 'Async Close',
        ], self::CONTRACT_HEADERS);

        $queuedRes->assertStatus(202)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('poll_interval_ms', 1500);

        $snapshotId = (string) $queuedRes->json('snapshot_id');
        $statusUrl = (string) $queuedRes->json('status_url');
        $this->assertStringContainsString("/frozen-snapshots/{$snapshotId}/status", $statusUrl);

        // Before job runs, reading returns 409 not_ready and /status reports pending.
        $this->actingAs($user)->getJson($statusUrl, self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->actingAs($user)->getJson("/close-orders/frozen-snapshots/{$snapshotId}", self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('code', 'frozen_snapshot_not_ready')
            ->assertJsonPath('error_code', 'frozen_snapshot_not_ready');

        /** @var CaptureFrozenSnapshotJob|null $dispatchedJob */
        $dispatchedJob = null;
        Queue::assertPushed(CaptureFrozenSnapshotJob::class, static function (CaptureFrozenSnapshotJob $job) use (&$dispatchedJob): bool {
            $dispatchedJob = $job;

            return true;
        });
        $this->assertInstanceOf(CaptureFrozenSnapshotJob::class, $dispatchedJob);

        // Execute queued job cleanly.
        $this->app->call([$dispatchedJob, 'handle']);
        $this->assertTrue($finalized);
        $this->assertNull($initializedTenant);

        $this->actingAs($user)->getJson($statusUrl, self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('row_count', 2)
            ->assertJsonPath('snapshot.id', $snapshotId);

        // Test failed capture marks 'failed', emits event, and deletes any partial blob.
        Event::fake([FrozenSnapshotCaptureFailed::class]);
        Order::create(['order_number' => 'Q-03', 'amount_cents' => 300]);
        $queuedFailRes = $this->actingAs($user)->postJson('/close-orders/frozen-snapshots', [
            'period_label' => 'Will Fail Job',
        ], self::CONTRACT_HEADERS)->assertStatus(202);

        $failId = (string) $queuedFailRes->json('snapshot_id');
        // Exceed max_rows inside queued job execution to force failure.
        Config::set('tabula.frozen_snapshots.max_rows', 1);

        /** @var CaptureFrozenSnapshotJob|null $failJob */
        $failJob = null;
        Queue::assertPushed(CaptureFrozenSnapshotJob::class, static function (CaptureFrozenSnapshotJob $job) use ($failId, &$failJob): bool {
            if ($job->snapshotId === $failId) {
                $failJob = $job;

                return true;
            }

            return false;
        });
        $this->assertInstanceOf(CaptureFrozenSnapshotJob::class, $failJob);
        $this->app->call([$failJob, 'handle']);

        $this->actingAs($user)->getJson("/close-orders/frozen-snapshots/{$failId}/status", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 'failed');
        Event::assertDispatched(FrozenSnapshotCaptureFailed::class);
    }

    public function test_enforces_max_rows_and_max_snapshots_per_table_and_supports_custom_datasource_cursor(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'filesystem');
        Config::set('tabula.frozen_snapshots.blob.disk', 'local');

        for ($i = 1; $i <= 4; $i++) {
            Order::create(['order_number' => "LIM-{$i}", 'amount_cents' => 100 * $i]);
        }

        Config::set('tabula.frozen_snapshots.max_rows', 3);
        $this->postJson('/close-orders/frozen-snapshots', ['period_label' => 'Too Large'], self::CONTRACT_HEADERS)
            ->assertStatus(422)
            ->assertJsonPath('code', 'frozen_snapshot_row_limit_exceeded')
            ->assertJsonPath('error_code', 'frozen_snapshot_row_limit_exceeded');
        $this->assertSame(0, DB::table('tabula_frozen_snapshots')->count());

        // CollectionDataSource cursor capture + max_snapshots_per_table=1 limit.
        Config::set('tabula.frozen_snapshots.max_rows', 100);
        Config::set('tabula.frozen_snapshots.max_snapshots_per_table', 1);

        $firstCol = $this->postJson('/collection-orders/frozen-snapshots', ['period_label' => 'Collection 1'], self::CONTRACT_HEADERS)
            ->assertStatus(201)
            ->assertJsonPath('snapshot.row_count', 2);
        $colId = (string) $firstCol->json('snapshot.id');

        $this->getJson("/collection-orders/frozen-snapshots/{$colId}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('data.0.cells.sku', 'SKU-A')
            ->assertJsonPath('data.1.cells.sku', 'SKU-B');

        $this->postJson('/collection-orders/frozen-snapshots', ['period_label' => 'Collection 2'], self::CONTRACT_HEADERS)
            ->assertStatus(422)
            ->assertJsonPath('code', 'frozen_snapshot_limit_exceeded')
            ->assertJsonPath('error_code', 'frozen_snapshot_limit_exceeded');
    }

    public function test_sign_off_quorum_distinct_roles_maker_checker_and_break_glass(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'array');
        Event::fake([FrozenSnapshotSignedOff::class]);
        LifecycleQuorumTable::$hookFiredCount = 0;

        Order::create(['order_number' => 'QRM-1', 'amount_cents' => 5000]);
        Route::table('/quorum-orders', LifecycleQuorumTable::class)->name('quorum.orders');

        $creator = new GenericUser(['id' => 1, 'name' => 'Creator Jane']);
        $controller = new GenericUser(['id' => 2, 'name' => 'Controller Bob']);
        $cfo = new GenericUser(['id' => 3, 'name' => 'CFO Alice']);

        $res = $this->actingAs($creator)->postJson('/quorum-orders/frozen-snapshots', [
            'period_label' => 'FY26 Annual Close',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $id = (string) $res->json('snapshot.id');

        // Creator blocked by disallowCreatorSignOff + MakerCheckerGuard.
        $this->actingAs($creator)->postJson("/quorum-orders/frozen-snapshots/{$id}/sign-off", [
            'sign_off_role' => 'controller',
            'attestation_note' => 'Trying self sign-off',
        ], self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('code', 'frozen_snapshot_maker_checker_violation')
            ->assertJsonPath('error_code', 'frozen_snapshot_maker_checker_violation');

        // First signer -> partially_signed.
        $this->actingAs($controller)->postJson("/quorum-orders/frozen-snapshots/{$id}/sign-off", [
            'sign_off_role' => 'controller',
            'attestation_note' => 'Tied out subledger',
        ], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('snapshot.status', 'partially_signed');

        // Duplicate signer blocked.
        $this->actingAs($controller)->postJson("/quorum-orders/frozen-snapshots/{$id}/sign-off", [
            'sign_off_role' => 'cfo',
            'attestation_note' => 'Trying second sign',
        ], self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('code', 'frozen_snapshot_duplicate_sign_off')
            ->assertJsonPath('error_code', 'frozen_snapshot_duplicate_sign_off');

        // Duplicate role by CFO blocked when distinctRoles = true.
        $this->actingAs($cfo)->postJson("/quorum-orders/frozen-snapshots/{$id}/sign-off", [
            'sign_off_role' => 'controller',
            'attestation_note' => 'Wrong role',
        ], self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('code', 'frozen_snapshot_duplicate_sign_off_role')
            ->assertJsonPath('error_code', 'frozen_snapshot_duplicate_sign_off_role');

        // CFO signs with 'cfo' role -> signed_off!
        $this->actingAs($cfo)->postJson("/quorum-orders/frozen-snapshots/{$id}/sign-off", [
            'sign_off_role' => 'cfo',
            'attestation_note' => 'Approved FY26 Close',
        ], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('snapshot.status', 'signed_off')
            ->assertJsonCount(2, 'snapshot.sign_offs');

        $this->assertSame(2, LifecycleQuorumTable::$hookFiredCount);
        Event::assertDispatched(FrozenSnapshotSignedOff::class, 2);

        // Break-glass MakerCheckerGuard table allows emergency sign-off with valid reason.
        Route::table('/breakglass-orders', BreakGlassCloseTable::class)->name('breakglass.orders');
        $bgCreate = $this->actingAs($creator)->postJson('/breakglass-orders/frozen-snapshots', [
            'period_label' => 'Emergency Close',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $bgId = (string) $bgCreate->json('snapshot.id');

        $this->actingAs($creator)->postJson("/breakglass-orders/frozen-snapshots/{$bgId}/sign-off", [
            'break_glass' => true,
            'break_glass_reason' => 'Sole emergency officer present during close window',
        ], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('snapshot.status', 'signed_off');
    }

    public function test_prune_command_preserves_locked_and_deletes_unlocked_expired_and_failed_snapshots(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'filesystem');
        Config::set('tabula.frozen_snapshots.blob.disk', 'local');

        /** @var DatabaseFrozenSnapshotStore $store */
        $store = $this->app->make(FrozenSnapshotManager::class)->store('database');
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        Storage::disk('local')->put('tabula/frozen-snapshots/orders/locked-perm.ndjson.gz', 'perm');
        Storage::disk('local')->put('tabula/frozen-snapshots/orders/locked-future.ndjson.gz', 'future');
        Storage::disk('local')->put('tabula/frozen-snapshots/orders/expired-unlocked.ndjson.gz', 'exp');
        Storage::disk('local')->put('tabula/frozen-snapshots/orders/failed-old.ndjson.gz', 'fail');

        $makeRec = static fn (string $id, array $overrides): FrozenSnapshotRecord => new FrozenSnapshotRecord(
            id: $id,
            tableName: 'orders',
            tenantScope: null,
            scopeFingerprint: null,
            periodLabel: $id,
            description: null,
            status: $overrides['status'] ?? FrozenSnapshotStatus::Ready,
            frozenAt: $now->subDays(10),
            queryState: [],
            schemaHash: str_repeat('0', 64),
            columnsFingerprint: str_repeat('0', 64),
            columnsManifest: [],
            summaryTotals: [],
            rowCount: 0,
            maskedMode: 'redacted',
            storageDisk: 'local',
            storagePath: "tabula/frozen-snapshots/orders/{$id}.ndjson.gz",
            compression: 'gzip',
            blobSizeBytes: 4,
            blobSha256: null,
            isPermanentlyLocked: $overrides['perm'] ?? false,
            lockedUntil: $overrides['lockedUntil'] ?? null,
            expiresAt: $overrides['expiresAt'] ?? null,
            createdAt: $overrides['createdAt'] ?? $now,
        );

        // Even with expires_at in the past, permanent lock & active locked_until must NEVER be pruned.
        $store->create($makeRec('locked-perm', ['perm' => true, 'expiresAt' => $now->subDays(5)]));
        $store->create($makeRec('locked-future', ['lockedUntil' => $now->addDays(3), 'expiresAt' => $now->subDays(5)]));
        $store->create($makeRec('expired-unlocked', ['expiresAt' => $now->subMinute()]));
        $store->create($makeRec('failed-old', ['status' => FrozenSnapshotStatus::Failed, 'createdAt' => $now->subHours(48)]));

        $this->artisan('tabula:prune')->assertSuccessful();

        $this->assertNotNull($store->find('locked-perm', 'orders', null));
        $this->assertNotNull($store->find('locked-future', 'orders', null));
        $this->assertNull($store->find('expired-unlocked', 'orders', null));
        $this->assertNull($store->find('failed-old', 'orders', null));

        $this->assertTrue(Storage::disk('local')->exists('tabula/frozen-snapshots/orders/locked-perm.ndjson.gz'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/frozen-snapshots/orders/locked-future.ndjson.gz'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/frozen-snapshots/orders/expired-unlocked.ndjson.gz'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/frozen-snapshots/orders/failed-old.ndjson.gz'));
    }

    public function test_filesystem_worm_object_lock_headers_scoped_sub_tables_and_public_embed_stripping(): void
    {
        // Verify S3 WORM ObjectLockMode & ObjectLockRetainUntilDate are attached when enabled.
        Storage::shouldReceive('disk')->with('s3-worm')->andReturn(new class extends FilesystemAdapter
        {
            public array $lastPut = [];

            public function __construct() {}

            public function put($path, $contents, $options = [])
            {
                $this->lastPut = ['path' => $path, 'options' => $options];

                return true;
            }
        });

        $wormStorage = new FilesystemFrozenSnapshotBlobStorage(
            disk: 's3-worm',
            wormObjectLock: true,
            wormLockMode: 'COMPLIANCE',
        );
        $lockUntil = CarbonImmutable::parse('2030-01-01T00:00:00Z', 'UTC');
        $stream = fopen('php://temp', 'w+b');
        $this->assertNotFalse($stream);
        fwrite($stream, 'test-blob');
        $wormStorage->writeStream('snapshots/worm.ndjson.gz', $stream, $lockUntil);
        fclose($stream);

        /** @var object{lastPut: array{path: string, options: array<string, mixed>}} $fakeDisk */
        $fakeDisk = Storage::disk('s3-worm');
        $this->assertSame('COMPLIANCE', $fakeDisk->lastPut['options']['ObjectLockMode']);
        $this->assertSame($lockUntil->utc()->toAtomString(), $fakeDisk->lastPut['options']['ObjectLockRetainUntilDate']);

        // Scoped sub-table isolation & Public Embed stripping.
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'array');

        $parentOrder = Order::create(['order_number' => 'PAR-1', 'amount_cents' => 15000]);
        $parentOrder->items()->create(['sku' => 'ITEM-SUB-1', 'qty' => 3]);

        // Load parent table row and fetch /row/{rowKey}/details so scoped endpoint URL is issued cleanly.
        $parentPayload = $this->getJson('/parent-close-orders', self::CONTRACT_HEADERS)->assertOk();
        $rowKey = (string) $parentPayload->json('data.0._key');
        $details = $this->getJson("/parent-close-orders/row/{$rowKey}/details", self::CONTRACT_HEADERS)->assertOk();
        $subEndpoint = (string) $details->json('sub_tables.items.endpoints.frozen_snapshots');
        $this->assertStringContainsString('/scoped/', $subEndpoint);

        // Capture a frozen snapshot via scoped endpoint.
        $scopedCapture = $this->postJson($subEndpoint, ['period_label' => 'Item Sub Close'], self::CONTRACT_HEADERS)
            ->assertStatus(201);
        $scopedId = (string) $scopedCapture->json('snapshot.id');

        $this->getJson("{$subEndpoint}/{$scopedId}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('data.0.cells.sku', 'ITEM-SUB-1');

        // Root table cannot access scoped snapshot ID (404).
        $this->getJson("/parent-close-orders/frozen-snapshots/{$scopedId}", self::CONTRACT_HEADERS)->assertStatus(404);

        // Second parent order's scoped sub-table cannot access first parent's scoped snapshot ID (404 scope_fingerprint isolation).
        $parentOrder2 = Order::create(['order_number' => 'PAR-2', 'amount_cents' => 25000]);
        $parentOrder2->items()->create(['sku' => 'ITEM-SUB-2', 'qty' => 1]);
        $parentPayload2 = $this->getJson('/parent-close-orders', self::CONTRACT_HEADERS)->assertOk();
        $row2 = collect($parentPayload2->json('data'))->firstWhere('cells.order_number', 'PAR-2');
        $this->assertIsArray($row2);
        $details2 = $this->getJson('/parent-close-orders/row/'.((string) $row2['_key']).'/details', self::CONTRACT_HEADERS)->assertOk();
        $subEndpoint2 = (string) $details2->json('sub_tables.items.endpoints.frozen_snapshots');
        $this->assertNotSame($subEndpoint, $subEndpoint2);
        $this->getJson("{$subEndpoint2}/{$scopedId}", self::CONTRACT_HEADERS)->assertStatus(404);

        // List endpoint supports search & status filtering cleanly.
        $this->postJson('/close-orders/frozen-snapshots', ['period_label' => 'Filterable Period'], self::CONTRACT_HEADERS)->assertStatus(201);
        $listFiltered = $this->getJson('/close-orders/frozen-snapshots?search=Filterable&status=ready', self::CONTRACT_HEADERS)->assertOk();
        $this->assertCount(1, $listFiltered->json('data'));
        $this->assertSame('Filterable Period', $listFiltered->json('data.0.period_label'));

        // Permanently locked snapshot rejects DELETE with 423 and is_permanently_locked=true.
        Route::table('/perm-locked-orders', PermanentLockOrdersTable::class)->name('perm.locked');
        $permRes = $this->postJson('/perm-locked-orders/frozen-snapshots', ['period_label' => 'FY26 Immutable'], self::CONTRACT_HEADERS)
            ->assertStatus(201)
            ->assertJsonPath('snapshot.is_permanently_locked', true)
            ->assertJsonPath('snapshot.is_locked', true)
            ->assertJsonPath('snapshot.can_delete', false);
        $permId = (string) $permRes->json('snapshot.id');
        $this->deleteJson("/perm-locked-orders/frozen-snapshots/{$permId}", [], self::CONTRACT_HEADERS)
            ->assertStatus(423)
            ->assertJsonPath('error_code', 'frozen_snapshot_locked')
            ->assertJsonPath('is_permanently_locked', true);

        // Public embed strips all frozen snapshot capabilities, schema, and endpoints.
        /** @var TablePayloadSerializer $serializer */
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $table = new LifecycleOrdersTable;
        $stripped = $serializer->stripPayloadForEmbed(
            $this->getJson('/close-orders', self::CONTRACT_HEADERS)->json(),
            $table,
            $table->resolveConfig(),
            Request::create('/close-orders/embed'),
            '/close-orders/embed',
        );
        $this->assertFalse($stripped['schema']['capabilities']['frozen_snapshots']);
        $this->assertNull($stripped['schema']['frozen_snapshots']);
        $this->assertNull($stripped['endpoints']['frozen_snapshots']);

        /** @var TableRouteRegistry $registry */
        $registry = $this->app->make(TableRouteRegistry::class);
        $embedUrl = $registry->embedSignedUrl($table, $table->resolveConfig());
        $this->assertNotNull($embedUrl);
        $embedHttp = $this->getJson($embedUrl)->assertOk();
        $this->assertFalse($embedHttp->json('schema.capabilities.frozen_snapshots'));
        $this->assertNull($embedHttp->json('schema.frozen_snapshots'));
        $this->assertNull($embedHttp->json('endpoints.frozen_snapshots'));
    }

    public function test_zero_fraction_float_summary_totals_round_trip_cleanly_in_database_store(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'array');

        Order::create(['order_number' => 'AVG-1', 'amount_cents' => 100]);
        Order::create(['order_number' => 'AVG-2', 'amount_cents' => 200]);

        Route::table('/avg-close-orders', AvgSummaryFrozenTable::class)->name('avg.close.orders');

        $creator = new GenericUser(['id' => 10, 'name' => 'Creator']);
        $checker = new GenericUser(['id' => 20, 'name' => 'Checker']);

        $capture = $this->actingAs($creator)->postJson('/avg-close-orders/frozen-snapshots', [
            'period_label' => 'Avg Zero Fraction Close',
        ], self::CONTRACT_HEADERS)
            ->assertStatus(201)
            ->assertJsonPath('integrity.status', 'verified');

        $id = (string) $capture->json('snapshot.id');

        // Hydrating from DB must preserve float 150.0 so verify() remains Verified on read, sign-off, export, and diff.
        FrozenSnapshotSigner::flushRequestCache();
        $this->actingAs($checker)->getJson("/avg-close-orders/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'verified')
            ->assertJsonPath('summaries.amount_cents.0.value', 150);

        $this->actingAs($checker)->postJson("/avg-close-orders/frozen-snapshots/{$id}/sign-off", [], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'verified')
            ->assertJsonPath('snapshot.status', 'signed_off');

        $this->actingAs($checker)->getJson("/avg-close-orders/frozen-snapshots/{$id}/diff", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'verified');
    }

    public function test_atomic_sign_off_rejects_stale_chain_and_duplicate_quorum_conflicts(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'array');

        Order::create(['order_number' => 'RACE-1', 'amount_cents' => 5000]);
        Route::table('/race-quorum-orders', LifecycleQuorumTable::class)->name('race.quorum.orders');

        $creator = new GenericUser(['id' => 1, 'name' => 'Creator']);
        $res = $this->actingAs($creator)->postJson('/race-quorum-orders/frozen-snapshots', [
            'period_label' => 'Concurrent Sign-Off Close',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $id = (string) $res->json('snapshot.id');

        /** @var DatabaseFrozenSnapshotStore $store */
        $store = $this->app->make(FrozenSnapshotManager::class)->store('database');
        $signer = $this->app->make(FrozenSnapshotSigner::class);
        $record = $store->find($id, (new LifecycleQuorumTable)->name(), null);
        $this->assertNotNull($record);

        // Two signers compute attestations concurrently against the same unlocked chain tail (previousSignature = null).
        $signedAt = CarbonImmutable::now('UTC')->startOfSecond();
        $att1 = $signer->signAttestation($record, '01RACE1', 'user:2', 'User', 'Controller', 'controller', 'OK', $signedAt, null);
        $att2Stale = $signer->signAttestation($record, '01RACE2', 'user:3', 'User', 'CFO', 'cfo', 'OK', $signedAt, null);

        $first = $store->appendSignOff($id, $record->tableName, null, $att1, FrozenSnapshotStatus::PartiallySigned, distinctRoles: true, allowAdditionalSignOffs: false);
        $this->assertSame(FrozenSnapshotStatus::PartiallySigned, $first->status);

        // Stale previousSignature (null instead of att1->attestationSignature) is rejected cleanly without corrupting chain.
        try {
            $store->appendSignOff($id, $record->tableName, null, $att2Stale, FrozenSnapshotStatus::SignedOff, distinctRoles: true, allowAdditionalSignOffs: false);
            $this->fail('Expected FrozenSnapshotConflictException on stale previousSignature.');
        } catch (FrozenSnapshotConflictException $e) {
            $this->assertSame('frozen_snapshot_sign_off_conflict', $e->errorCode);
        }

        // Duplicate signer and duplicate role under lock are also rejected by store.
        $dupSigner = $signer->signAttestation($first, '01RACE3', 'user:2', 'User', 'Controller', 'cfo', 'Dup', $signedAt, $att1->attestationSignature);
        try {
            $store->appendSignOff($id, $record->tableName, null, $dupSigner, FrozenSnapshotStatus::SignedOff, distinctRoles: true);
            $this->fail('Expected duplicate signer rejection.');
        } catch (FrozenSnapshotConflictException $e) {
            $this->assertSame('frozen_snapshot_duplicate_sign_off', $e->errorCode);
        }

        $dupRole = $signer->signAttestation($first, '01RACE4', 'user:3', 'User', 'CFO', 'controller', 'Dup role', $signedAt, $att1->attestationSignature);
        try {
            $store->appendSignOff($id, $record->tableName, null, $dupRole, FrozenSnapshotStatus::SignedOff, distinctRoles: true);
            $this->fail('Expected duplicate role rejection.');
        } catch (FrozenSnapshotConflictException $e) {
            $this->assertSame('frozen_snapshot_duplicate_sign_off_role', $e->errorCode);
        }

        // Properly chained second signer completes quorum and remains cryptographically Verified.
        $att2Valid = $signer->signAttestation($first, '01RACE5', 'user:3', 'User', 'CFO', 'cfo', 'Approved', $signedAt, $att1->attestationSignature);
        $completed = $store->appendSignOff($id, $record->tableName, null, $att2Valid, FrozenSnapshotStatus::PartiallySigned, distinctRoles: true, allowAdditionalSignOffs: false);
        $this->assertSame(FrozenSnapshotStatus::SignedOff, $completed->status);

        $blobs = $this->app->make(FrozenSnapshotManager::class)->blobs('array');
        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $signer->verify($completed, $blobs)->status);

        // Additional sign-off when allowAdditionalSignOffs=false is rejected.
        $extra = $signer->signAttestation($completed, '01RACE6', 'user:4', 'User', 'Auditor', 'auditor', 'Extra', $signedAt, $att2Valid->attestationSignature);
        try {
            $store->appendSignOff($id, $record->tableName, null, $extra, FrozenSnapshotStatus::SignedOff, distinctRoles: false, allowAdditionalSignOffs: false);
            $this->fail('Expected signOffClosed rejection.');
        } catch (FrozenSnapshotConflictException $e) {
            $this->assertSame('frozen_snapshot_duplicate_sign_off', $e->errorCode);
        }
    }

    public function test_queued_capture_job_fails_safely_on_deleted_parent_deleted_user_or_revoked_authorization(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'array');
        Config::set('tabula.frozen_snapshots.sync_row_threshold', 0);

        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });

        Queue::fake();
        Event::fake([FrozenSnapshotCaptureFailed::class]);

        // 1. Deleted parent model on scoped sub-table must fail job without capturing unscoped rows from other parents.
        $parent1 = Order::create(['order_number' => 'PAR-DEL-1', 'amount_cents' => 100]);
        $parent1->items()->create(['sku' => 'P1-SKU', 'qty' => 1]);
        $parent2 = Order::create(['order_number' => 'PAR-KEEP-2', 'amount_cents' => 200]);
        $parent2->items()->create(['sku' => 'P2-SKU', 'qty' => 2]);

        $payload = $this->getJson('/parent-close-orders', self::CONTRACT_HEADERS)->assertOk();
        $row1 = collect($payload->json('data'))->firstWhere('cells.order_number', 'PAR-DEL-1');
        $this->assertIsArray($row1);
        $details = $this->getJson('/parent-close-orders/row/'.((string) $row1['_key']).'/details', self::CONTRACT_HEADERS)->assertOk();
        $subEndpoint = (string) $details->json('sub_tables.items.endpoints.frozen_snapshots');

        $queuedScoped = $this->postJson($subEndpoint, ['period_label' => 'Scoped Queued'], self::CONTRACT_HEADERS)->assertStatus(202);
        $scopedSnapId = (string) $queuedScoped->json('snapshot_id');

        $parent1->forceDelete();

        /** @var CaptureFrozenSnapshotJob|null $scopedJob */
        $scopedJob = null;
        Queue::assertPushed(CaptureFrozenSnapshotJob::class, static function (CaptureFrozenSnapshotJob $job) use ($scopedSnapId, &$scopedJob): bool {
            if ($job->snapshotId === $scopedSnapId) {
                $scopedJob = $job;

                return true;
            }

            return false;
        });
        $this->assertInstanceOf(CaptureFrozenSnapshotJob::class, $scopedJob);
        $this->app->call([$scopedJob, 'handle']);

        $scopedRow = DB::table('tabula_frozen_snapshots')->where('id', $scopedSnapId)->first();
        $this->assertNotNull($scopedRow);
        $this->assertSame('failed', $scopedRow->status);
        $this->assertSame(0, (int) $scopedRow->row_count);

        // 2. Deleted Eloquent user while job is queued -> fails cleanly.
        $eloquentUser = LifecycleEloquentUser::create(['name' => 'Temp Closer', 'email' => 'temp@example.com']);
        $userQueued = $this->actingAs($eloquentUser)->postJson('/close-orders/frozen-snapshots', [
            'period_label' => 'Deleted User Close',
        ], self::CONTRACT_HEADERS)->assertStatus(202);
        $userSnapId = (string) $userQueued->json('snapshot_id');

        $eloquentUser->delete();

        /** @var CaptureFrozenSnapshotJob|null $userJob */
        $userJob = null;
        Queue::assertPushed(CaptureFrozenSnapshotJob::class, static function (CaptureFrozenSnapshotJob $job) use ($userSnapId, &$userJob): bool {
            if ($job->snapshotId === $userSnapId) {
                $userJob = $job;

                return true;
            }

            return false;
        });
        $this->assertInstanceOf(CaptureFrozenSnapshotJob::class, $userJob);
        $this->app->call([$userJob, 'handle']);

        $this->getJson("/close-orders/frozen-snapshots/{$userSnapId}/status", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        // 3. Revoked authorization while job is queued -> fails cleanly.
        RevocableAuthOrdersTable::$allowCreate = true;
        Route::table('/revocable-close-orders', RevocableAuthOrdersTable::class)->name('revocable.close.orders');
        $actor = new GenericUser(['id' => 99, 'name' => 'Revoked Actor']);
        $revQueued = $this->actingAs($actor)->postJson('/revocable-close-orders/frozen-snapshots', [
            'period_label' => 'Revoked Auth Close',
        ], self::CONTRACT_HEADERS)->assertStatus(202);
        $revSnapId = (string) $revQueued->json('snapshot_id');

        RevocableAuthOrdersTable::$allowCreate = false;

        /** @var CaptureFrozenSnapshotJob|null $revJob */
        $revJob = null;
        Queue::assertPushed(CaptureFrozenSnapshotJob::class, static function (CaptureFrozenSnapshotJob $job) use ($revSnapId, &$revJob): bool {
            if ($job->snapshotId === $revSnapId) {
                $revJob = $job;

                return true;
            }

            return false;
        });
        $this->assertInstanceOf(CaptureFrozenSnapshotJob::class, $revJob);
        $this->app->call([$revJob, 'handle']);

        $this->actingAs($actor)->getJson("/revocable-close-orders/frozen-snapshots/{$revSnapId}/status", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        Event::assertDispatched(FrozenSnapshotCaptureFailed::class, 3);
    }

    public function test_database_prune_unlocked_handles_over_500_rows_in_bounded_batches_and_preserves_locked_rows(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');

        /** @var DatabaseFrozenSnapshotStore $store */
        $store = $this->app->make(FrozenSnapshotManager::class)->store('database');
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        $rows = [];

        for ($i = 0; $i < 505; $i++) {
            $id = sprintf('01JPRUNE%018d', $i);
            $rows[] = [
                'id' => $id,
                'table_name' => 'orders',
                'tenant_scope' => null,
                'scope_fingerprint' => null,
                'period_label' => "Expired {$i}",
                'description' => null,
                'status' => FrozenSnapshotStatus::Ready->value,
                'frozen_at' => $now->subDays(10)->toDateTimeString(),
                'query_state' => '[]',
                'schema_hash' => str_repeat('0', 64),
                'columns_fingerprint' => str_repeat('0', 64),
                'columns_manifest' => '[]',
                'summary_totals' => '[]',
                'row_count' => 0,
                'masked_mode' => 'redacted',
                'storage_disk' => 'array',
                'storage_path' => "snapshots/{$id}.ndjson.gz",
                'compression' => 'gzip',
                'blob_size_bytes' => 0,
                'blob_sha256' => null,
                'format_version' => 1,
                'row_stream_hash' => null,
                'content_hash' => null,
                'signing_key_id' => null,
                'signature' => null,
                'created_by_actor_id' => null,
                'created_by_type' => null,
                'created_by_id' => null,
                'created_by_name' => null,
                'required_sign_offs' => 1,
                'sign_offs' => '[]',
                'signed_off_at' => null,
                'is_permanently_locked' => false,
                'locked_until' => null,
                'expires_at' => $now->subMinute()->toDateTimeString(),
                'error_message' => null,
                'created_at' => $now->subDays(10)->toDateTimeString(),
                'updated_at' => $now->subDays(10)->toDateTimeString(),
            ];
        }

        // Insert across chunks for SQLite parameter limits.
        foreach (array_chunk($rows, 25) as $chunk) {
            DB::table('tabula_frozen_snapshots')->insert($chunk);
        }

        $store->create(new FrozenSnapshotRecord(
            id: '01JPRUNELOCKEDPERM00000000',
            tableName: 'orders',
            tenantScope: null,
            scopeFingerprint: null,
            periodLabel: 'Locked Perm',
            description: null,
            status: FrozenSnapshotStatus::Ready,
            frozenAt: $now->subDays(10),
            queryState: [],
            schemaHash: str_repeat('0', 64),
            columnsFingerprint: str_repeat('0', 64),
            columnsManifest: [],
            summaryTotals: [],
            rowCount: 0,
            maskedMode: 'redacted',
            storageDisk: 'array',
            storagePath: 'snapshots/locked-perm.ndjson.gz',
            compression: 'gzip',
            blobSizeBytes: 0,
            blobSha256: null,
            isPermanentlyLocked: true,
            expiresAt: $now->subMinute(),
            createdAt: $now->subDays(10),
        ));

        $pruned = $store->pruneUnlocked($now, $now->subHours(24));

        $this->assertCount(505, $pruned);
        $this->assertSame(1, DB::table('tabula_frozen_snapshots')->count());
        $this->assertNotNull($store->find('01JPRUNELOCKEDPERM00000000', 'orders', null));
    }

    public function test_atomic_cas_store_guards_and_duplicate_capture_job_cannot_corrupt_finalized_snapshots(): void
    {
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'filesystem');
        Config::set('tabula.frozen_snapshots.blob.disk', 'local');
        Config::set('tabula.frozen_snapshots.sync_row_threshold', 0);

        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $makeRecord = static fn (string $id, FrozenSnapshotStatus $status): FrozenSnapshotRecord => new FrozenSnapshotRecord(
            id: $id,
            tableName: 'orders',
            tenantScope: null,
            scopeFingerprint: null,
            periodLabel: "CAS {$id}",
            description: null,
            status: $status,
            frozenAt: $now,
            queryState: [],
            schemaHash: str_repeat('0', 64),
            columnsFingerprint: str_repeat('0', 64),
            columnsManifest: [],
            summaryTotals: [],
            rowCount: 1,
            maskedMode: 'redacted',
            storageDisk: 'local',
            storagePath: "tabula/frozen-snapshots/orders/{$id}.ndjson.gz",
            compression: 'gzip',
            blobSizeBytes: 10,
            blobSha256: str_repeat('a', 64),
        );

        // 1. Both DatabaseFrozenSnapshotStore and ArrayFrozenSnapshotStore enforce identical atomic CAS state transitions.
        foreach ([new DatabaseFrozenSnapshotStore, new ArrayFrozenSnapshotStore] as $casStore) {
            $pending = $casStore->create($makeRecord('01JCASPENDING0000000000001', FrozenSnapshotStatus::Pending));

            // markReady fails with 409 frozen_snapshot_not_capturing while Pending.
            try {
                $casStore->markReady($pending->with(['status' => FrozenSnapshotStatus::Ready]));
                $this->fail('Expected FrozenSnapshotConflictException when marking Ready from Pending.');
            } catch (FrozenSnapshotConflictException $e) {
                $this->assertSame('frozen_snapshot_not_capturing', $e->errorCode);
                $this->assertSame(409, $e->getCode());
            }

            // markCapturing succeeds once (Pending -> Capturing) and returns false on second claim.
            $this->assertTrue($casStore->markCapturing($pending->id, 'orders', null));
            $this->assertFalse($casStore->markCapturing($pending->id, 'orders', null));

            // markReady succeeds from Capturing -> Ready, and second markReady rejects.
            $ready = $casStore->markReady($pending->with(['status' => FrozenSnapshotStatus::Ready]));
            $this->assertSame(FrozenSnapshotStatus::Ready, $ready->status);

            try {
                $casStore->markReady($ready);
                $this->fail('Expected FrozenSnapshotConflictException on duplicate markReady from Ready.');
            } catch (FrozenSnapshotConflictException $e) {
                $this->assertSame('frozen_snapshot_not_capturing', $e->errorCode);
            }

            // markFailed NEVER overwrites Ready/SignedOff/Failed, and succeeds only from Pending or Capturing.
            $this->assertFalse($casStore->markFailed($ready->id, 'orders', null, 'Should not overwrite ready'));
            $this->assertSame(FrozenSnapshotStatus::Ready, $casStore->find($ready->id, 'orders', null)?->status);

            $signed = $casStore->create($makeRecord('01JCASSIGNED00000000000002', FrozenSnapshotStatus::SignedOff));
            $this->assertFalse($casStore->markCapturing($signed->id, 'orders', null));
            $this->assertFalse($casStore->markFailed($signed->id, 'orders', null, 'Should not overwrite signed_off'));
            $this->assertSame(FrozenSnapshotStatus::SignedOff, $casStore->find($signed->id, 'orders', null)?->status);

            $pendingToFail = $casStore->create($makeRecord('01JCASFAIL0000000000000003', FrozenSnapshotStatus::Pending));
            $this->assertTrue($casStore->markFailed($pendingToFail->id, 'orders', null, 'Failed from pending'));
            $this->assertSame(FrozenSnapshotStatus::Failed, $casStore->find($pendingToFail->id, 'orders', null)?->status);
            $this->assertFalse($casStore->markFailed($pendingToFail->id, 'orders', null, 'Already failed'));

            $capturingToFail = $casStore->create($makeRecord('01JCASFAILCAP0000000000004', FrozenSnapshotStatus::Pending));
            $this->assertTrue($casStore->markCapturing($capturingToFail->id, 'orders', null));
            $this->assertTrue($casStore->markFailed($capturingToFail->id, 'orders', null, 'Failed from capturing'));
            $this->assertSame(FrozenSnapshotStatus::Failed, $casStore->find($capturingToFail->id, 'orders', null)?->status);
        }

        // NullFrozenSnapshotStore throws FrozenSnapshotStoreUnavailableException on all three.
        $nullStore = new NullFrozenSnapshotStore;
        foreach ([
            static fn () => $nullStore->markCapturing('id', 'orders', null),
            static fn () => $nullStore->markReady($makeRecord('01JNULL0000000000000000005', FrozenSnapshotStatus::Ready)),
            static fn () => $nullStore->markFailed('id', 'orders', null, 'err'),
        ] as $op) {
            try {
                $op();
                $this->fail('Expected FrozenSnapshotStoreUnavailableException.');
            } catch (FrozenSnapshotStoreUnavailableException) {
                $this->addToAssertionCount(1);
            }
        }

        // 2. Duplicate CaptureFrozenSnapshotJob delivery cannot overwrite Ready/SignedOff or delete its blob.
        Queue::fake();
        Event::fake([FrozenSnapshotCaptureFailed::class]);

        Order::create(['order_number' => 'DUP-1', 'status' => 'posted', 'amount_cents' => 4500, 'currency' => 'USD']);
        $creator = new GenericUser(['id' => 11, 'name' => 'Creator']);
        $reviewer = new GenericUser(['id' => 12, 'name' => 'Reviewer']);

        $queuedRes = $this->actingAs($creator)->postJson('/close-orders/frozen-snapshots', [
            'period_label' => 'Duplicate Delivery Close',
        ], self::CONTRACT_HEADERS)->assertStatus(202);
        $snapId = (string) $queuedRes->json('snapshot_id');

        /** @var CaptureFrozenSnapshotJob|null $job */
        $job = null;
        Queue::assertPushed(CaptureFrozenSnapshotJob::class, static function (CaptureFrozenSnapshotJob $pushed) use ($snapId, &$job): bool {
            if ($pushed->snapshotId === $snapId) {
                $job = $pushed;

                return true;
            }

            return false;
        });
        $this->assertInstanceOf(CaptureFrozenSnapshotJob::class, $job);

        // First worker completes capture -> Ready.
        $this->app->call([$job, 'handle']);

        /** @var DatabaseFrozenSnapshotStore $dbStore */
        $dbStore = $this->app->make(FrozenSnapshotManager::class)->store('database');
        $readyRecord = $dbStore->find($snapId, (new LifecycleOrdersTable)->name(), null);
        $this->assertNotNull($readyRecord);
        $this->assertSame(FrozenSnapshotStatus::Ready, $readyRecord->status);
        $this->assertTrue(Storage::disk('local')->exists($readyRecord->storagePath));
        $originalBytes = Storage::disk('local')->get($readyRecord->storagePath);

        // Force a would-be failure (max_rows = 0) and replay the serialized duplicate job against Ready.
        Config::set('tabula.frozen_snapshots.max_rows', 0);
        $this->app->call([unserialize(serialize($job)), 'handle']);

        $afterReadyDup = $dbStore->find($snapId, $readyRecord->tableName, null);
        $this->assertNotNull($afterReadyDup);
        $this->assertSame(FrozenSnapshotStatus::Ready, $afterReadyDup->status);
        $this->assertSame($readyRecord->contentHash, $afterReadyDup->contentHash);
        $this->assertTrue(Storage::disk('local')->exists($readyRecord->storagePath));
        $this->assertSame($originalBytes, Storage::disk('local')->get($readyRecord->storagePath));

        // Sign off the snapshot -> SignedOff, then replay duplicate job again.
        Config::set('tabula.frozen_snapshots.max_rows', 50000);
        $this->actingAs($reviewer)->postJson("/close-orders/frozen-snapshots/{$snapId}/sign-off", [], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('snapshot.status', 'signed_off');

        Config::set('tabula.frozen_snapshots.max_rows', 0);
        $this->app->call([unserialize(serialize($job)), 'handle']);

        $afterSignedDup = $dbStore->find($snapId, $readyRecord->tableName, null);
        $this->assertNotNull($afterSignedDup);
        $this->assertSame(FrozenSnapshotStatus::SignedOff, $afterSignedDup->status);
        $this->assertCount(1, $afterSignedDup->signOffs);
        $this->assertTrue(Storage::disk('local')->exists($readyRecord->storagePath));
        $this->assertSame($originalBytes, Storage::disk('local')->get($readyRecord->storagePath));

        // 3. Simulated CAS race where find() sees Pending but markCapturing() loses to another worker.
        $blobs = $this->app->make(FrozenSnapshotManager::class)->blobs('filesystem', 'local');
        $signer = $this->app->make(FrozenSnapshotSigner::class);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $signer->verify($afterSignedDup, $blobs)->status);

        $racedRecord = $afterSignedDup;
        $makeRaceStore = static fn (bool $allowClaim): FrozenSnapshotStore => new class($racedRecord, $allowClaim) implements FrozenSnapshotStore
        {
            public function __construct(
                private readonly FrozenSnapshotRecord $finalized,
                private readonly bool $allowClaim,
            ) {}

            public function isServerBacked(): bool
            {
                return true;
            }

            public function create(FrozenSnapshotRecord $record): FrozenSnapshotRecord
            {
                return $record;
            }

            public function find(string $id, string $tableName, ?string $tenantScope): ?FrozenSnapshotRecord
            {
                return $this->finalized->with(['status' => FrozenSnapshotStatus::Pending]);
            }

            public function list(string $tableName, ?string $tenantScope, array $filters = [], int $page = 1, int $perPage = 20): FrozenSnapshotListResult
            {
                return new FrozenSnapshotListResult([], 0, 1, 20, 1);
            }

            public function markCapturing(string $id, string $tableName, ?string $tenantScope): bool
            {
                return $this->allowClaim;
            }

            public function markReady(FrozenSnapshotRecord $sealedRecord): FrozenSnapshotRecord
            {
                throw FrozenSnapshotConflictException::notCapturing();
            }

            public function markFailed(string $id, string $tableName, ?string $tenantScope, string $errorMessage): bool
            {
                return false;
            }

            public function appendSignOff(string $id, string $tableName, ?string $tenantScope, FrozenSnapshotSignOff $signOff, FrozenSnapshotStatus $nextStatus): FrozenSnapshotRecord
            {
                return $this->finalized;
            }

            public function delete(string $id, string $tableName, ?string $tenantScope): bool
            {
                return false;
            }

            public function pruneUnlocked(CarbonImmutable $now, CarbonImmutable $failedCutoff): array
            {
                return [];
            }
        };

        Tabula::extendFrozenSnapshotStore('race_lose', static fn () => $makeRaceStore(false));
        Tabula::extendFrozenSnapshotStore('race_conflict', static fn () => $makeRaceStore(true));

        Config::set('tabula.frozen_snapshots.max_rows', 50000);
        $losingJob = new CaptureFrozenSnapshotJob(
            snapshotId: $job->snapshotId,
            tableName: $job->tableName,
            tenantScope: $job->tenantScope,
            executionContext: $job->executionContext,
            storeDriver: 'race_lose',
            blobDriver: 'filesystem',
        );
        $this->app->call([$losingJob, 'handle']);

        $this->assertTrue(Storage::disk('local')->exists($readyRecord->storagePath));
        $this->assertSame($originalBytes, Storage::disk('local')->get($readyRecord->storagePath));

        $conflictJob = new CaptureFrozenSnapshotJob(
            snapshotId: $job->snapshotId,
            tableName: $job->tableName,
            tenantScope: $job->tenantScope,
            executionContext: $job->executionContext,
            storeDriver: 'race_conflict',
            blobDriver: 'filesystem',
        );
        $this->app->call([$conflictJob, 'handle']);

        $this->assertTrue(Storage::disk('local')->exists($readyRecord->storagePath));
        Event::assertNotDispatched(FrozenSnapshotCaptureFailed::class);
    }
}

abstract class AbstractFrozenStoreSpy
{
    public int $resolved = 0;
}

final class DisabledFrozenOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }
}

final class LifecycleOrdersTable extends AbstractTable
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
            MoneyColumn::make('amount_cents')
                ->currencyColumn('currency')
                ->sortable()
                ->summarize([Sum::make('Total')->scope(SummaryScope::Filtered)]),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['posted' => 'Posted', 'draft' => 'Draft']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed()->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->retainForDays(7)
                ->disallowCreatorSignOff(true),
        );
    }
}

final class CollectionSourceFrozenTable extends AbstractTable
{
    public function dataSource(): CollectionDataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'sku' => 'SKU-A', 'qty' => 4],
            ['id' => 2, 'sku' => 'SKU-B', 'qty' => 9],
        ]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots();
    }
}

final class LifecycleQuorumTable extends AbstractTable
{
    public static int $hookFiredCount = 0;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->requiredSignOffs(2, ['controller', 'cfo'], distinctRoles: true)
                ->requireAttestationNote(true)
                ->disallowCreatorSignOff(true)
                ->makerChecker(MakerCheckerGuard::make()->creatorColumn('created_by'))
                ->onSignOffApprovalHook(static function (): void {
                    self::$hookFiredCount++;
                }),
        );
    }
}

final class BreakGlassCloseTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->makerChecker(
                    MakerCheckerGuard::make()
                        ->creatorColumn('created_by')
                        ->allowBreakGlass(static fn (): bool => true, requireReason: true, minReasonLength: 10),
                ),
        );
    }
}

final class ScopedOrderItemsTable extends AbstractTable
{
    public function query(): Builder
    {
        return $this->boundParentOrderId() !== null
            ? OrderItem::query()->where('order_id', $this->boundParentOrderId())
            : OrderItem::query();
    }

    private function boundParentOrderId(): ?int
    {
        $parent = $this->context()->parent('order');

        return $parent instanceof Order ? (int) $parent->id : null;
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots();
    }
}

final class ParentWithScopedFrozenTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail->subTable(
                    key: 'items',
                    table: ScopedOrderItemsTable::class,
                    configure: static fn (AbstractTable $sub): AbstractTable => $sub->withContext(
                        $sub->context()->withParent('order', $order),
                    ),
                    heading: 'Items',
                );
            })
            ->mode(ExpandMode::Eager);
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots();
    }
}

final class PermanentLockOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(FrozenSnapshotConfig::make()->immutableForever());
    }
}

final class AvgSummaryFrozenTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            MoneyColumn::make('amount_cents')
                ->currencyColumn('currency')
                ->summarize([Average::make('Average')->scope(SummaryScope::Filtered)]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()->requirePeriodLabel(true),
        );
    }
}

final class RevocableAuthOrdersTable extends AbstractTable
{
    public static bool $allowCreate = true;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()->authorizeCreate(static fn (): bool => self::$allowCreate),
        );
    }
}

final class LifecycleEloquentUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];
}
