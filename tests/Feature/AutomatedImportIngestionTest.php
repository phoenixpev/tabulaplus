<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\ImportIngestionSource;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Events\ImportIngestionCompleted;
use Tabula\Events\ImportIngestionStarted;
use Tabula\Exceptions\IngestionFileTooLargeException;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Ingestion\ClaimedIngestionFile;
use Tabula\Imports\Ingestion\FilesystemDiskIngestionSource;
use Tabula\Imports\Ingestion\ImportIngestionConfig;
use Tabula\Imports\Ingestion\ImportIngestionManager;
use Tabula\Imports\Ingestion\ImportIngestionPipeline;
use Tabula\Imports\Ingestion\IngestionFileDescriptor;
use Tabula\Imports\Ingestion\NullImportIngestionSource;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfilePreset;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\Stores\CacheImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Imports\Transforms\ImportTransform;
use Tabula\Jobs\IngestImportFileJob;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AutomatedImportIngestionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Schema::create('auto_ingest_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->softDeletes();
            $table->timestamps();
        });

        Cache::flush();
        Storage::fake('local');
        Storage::fake('ingest_disk');
        Storage::fake('forbidden_disk');

        $migration = require dirname(__DIR__, 2).'/database/migrations/create_tabula_import_mapping_profiles_table.php.stub';
        $migration->up();

        config()->set('tabula.routing.throttle', null);
        config()->set('tabula.imports.throttle', null);
        config()->set('tabula.imports.ingestion.pipelines', []);
        config()->set('tabula.imports.ingestion.allowed_disks', ['ingest_disk', 'local']);
        config()->set('tabula.imports.ingestion.retention_days', null);
        config()->set('tabula.imports.profiles.driver', 'database');

        DatabaseImportMappingProfileStore::flushRequestCache();
        ImportMappingProfileResolver::flushRequestCache();
        Tabula::clearFakeImportProfiles();
        Tabula::clearRegisteredImportIngestions();

        AutoIngestOrdersTable::$teamId = null;
        AutoIngestOrdersTable::$maxFileSizeKb = 1024;
        AutoIngestOrdersTable::$skipInvalidRows = false;
        AutoIngestOrdersTable::$authorizeImport = true;
        AutoIngestOrdersTable::$runAsUserId = null;
        AutoIngestOrdersTable::$runAsUserClass = null;
        AutoIngestOrdersTable::$systemActorId = 'cron:orders';
        AutoIngestOrdersTable::$profileId = null;
        AutoIngestOrdersTable::$autoMatchProfiles = true;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        DatabaseImportMappingProfileStore::flushRequestCache();
        ImportMappingProfileResolver::flushRequestCache();
        Tabula::clearFakeImportProfiles();
        Tabula::clearRegisteredImportIngestions();

        parent::tearDown();
    }

    public function test_filesystem_source_enforces_allowed_disks_age_guard_traversal_atomic_claim_streaming_cap_and_stale_recovery(): void
    {
        $source = new FilesystemDiskIngestionSource;
        $storage = Storage::disk('ingest_disk');

        $storage->put('drop/inbox/.hidden.csv', "a\n1\n");
        $storage->put('drop/inbox/partial.csv.tmp', "a\n1\n");
        $storage->put('drop/inbox/browser.csv.crdownload', "a\n1\n");
        $storage->put('drop/inbox/ignore.json', '{}');
        $storage->put('drop/inbox/eligible.csv', "Ref,State\nORD-1,paid\n");
        $storage->put('drop/inbox/too-young.csv', "Ref,State\nORD-2,paid\n");

        // Age eligible.csv (and noise files) by 60s, keep too-young.csv at current time.
        $past = time() - 60;
        foreach (['.hidden.csv', 'partial.csv.tmp', 'browser.csv.crdownload', 'ignore.json', 'eligible.csv'] as $name) {
            @touch($storage->path('drop/inbox/'.$name), $past);
        }

        $config = ImportIngestionConfig::make('sec-test')
            ->disk('ingest_disk')
            ->prefixes(inbox: 'drop/inbox', processing: 'drop/processing', processed: 'drop/processed', failed: 'drop/failed')
            ->minFileAgeSeconds(15);

        $pending = $source->listPendingFiles($config);
        $this->assertCount(1, $pending);
        $this->assertSame('eligible.csv', $pending[0]->filename);

        // Traversal attempt in descriptor returns null cleanly.
        $traversal = new IngestionFileDescriptor(
            path: 'drop/inbox/../../secret.csv',
            filename: '../secret.csv',
            sizeBytes: 10,
            lastModifiedAt: CarbonImmutable::now('UTC')->subMinutes(5),
            disk: 'ingest_disk',
        );
        $this->assertNull($source->claimFile($config, $traversal, 'run-bad-1'));

        // Atomic claim: first caller claims, second racing caller gets null.
        $claim1 = $source->claimFile($config, $pending[0], '01JTESTCLAIM0001');
        $claim2 = $source->claimFile($config, $pending[0], '01JTESTCLAIM0002');
        $this->assertInstanceOf(ClaimedIngestionFile::class, $claim1);
        $this->assertNull($claim2);
        $this->assertFalse($storage->exists('drop/inbox/eligible.csv'));
        $this->assertTrue($storage->exists($claim1->processingPath));

        // Streaming size cap aborts before writing full payload and cleans up temp file.
        $bigFile = str_repeat('X', 20000);
        $storage->put('drop/inbox/huge.csv', $bigFile);
        @touch($storage->path('drop/inbox/huge.csv'), $past);
        $hugeDescriptor = $source->listPendingFiles($config)[0];
        $hugeClaim = $source->claimFile($config, $hugeDescriptor, '01JTESTHUGE00001');
        $this->assertNotNull($hugeClaim);

        $threwTooLarge = false;
        try {
            $source->downloadToTempPath($config, $hugeClaim, maxBytes: 4096);
        } catch (IngestionFileTooLargeException $e) {
            $threwTooLarge = true;
            $this->assertSame(4096, $e->maxBytes);
            $this->assertGreaterThan(4096, $e->actualBytes);
            $this->assertSame('huge.csv', $e->filename);
        }
        $this->assertTrue($threwTooLarge);

        // recoverStaleProcessingFiles restores stale processing files back to inbox/, leaving fresh ones alone.
        $storage->put('drop/processing/run-fresh_fresh.csv', "Ref\nA\n");
        @touch($storage->path($claim1->processingPath), time() - 7200);
        @touch($storage->path($hugeClaim->processingPath), time() - 7200);

        $recovered = $source->recoverStaleProcessingFiles($config, staleAfterMinutes: 60);
        $this->assertSame(2, $recovered);
        $this->assertTrue($storage->exists('drop/inbox/eligible.csv'));
        $this->assertTrue($storage->exists('drop/inbox/huge.csv'));
        $this->assertTrue($storage->exists('drop/processing/run-fresh_fresh.csv'));

        // Unallowed disk fails closed with InvalidArgumentException.
        $blockedConfig = ImportIngestionConfig::make()->disk('forbidden_disk');
        $this->expectException(InvalidArgumentException::class);
        $source->listPendingFiles($blockedConfig);
    }

    public function test_command_dry_run_sync_csv_and_xlsx_ingestion_events_receipts_and_checksum_dedup(): void
    {
        Event::fake([ImportIngestionStarted::class, ImportIngestionCompleted::class]);

        $team = Team::create(['name' => 'Ingest Co', 'slug' => 'ingest-co']);
        AutoIngestOrdersTable::$teamId = $team->id;
        Route::table('/auto-ingest-orders', AutoIngestOrdersTable::class)->name('auto_ingest.orders');

        $storage = Storage::disk('ingest_disk');
        $csvBody = "Vendor_Order,Vendor_State,Vendor_Amount\nING-100,settled,4500\n";
        $storage->put('auto/orders/inbox/morning.csv', $csvBody);

        $xlsxTemp = $this->createXlsxFile([
            'Orders' => [
                ['Vendor_Order', 'Vendor_State', 'Vendor_Amount'],
                ['ING-200', 'settled', 7200],
            ],
        ]);
        try {
            $storage->put('auto/orders/inbox/afternoon.xlsx', (string) file_get_contents($xlsxTemp));
        } finally {
            @unlink($xlsxTemp);
        }

        // Advance time past minFileAgeSeconds (10s).
        $now = CarbonImmutable::now('UTC')->addSeconds(30);
        CarbonImmutable::setTestNow($now);

        // 1. Dry-run leaves inbox files untouched and writes 0 DB rows.
        $this->artisan('tabula:run-import-ingestion', ['--dry-run' => true])
            ->expectsOutputToContain('Matched 2 import ingestion file(s).')
            ->assertExitCode(0);

        $this->assertSame(0, Order::query()->count());
        $this->assertTrue($storage->exists('auto/orders/inbox/morning.csv'));
        $this->assertTrue($storage->exists('auto/orders/inbox/afternoon.xlsx'));
        Event::assertDispatched(ImportIngestionStarted::class, static fn (ImportIngestionStarted $e): bool => $e->dryRun === true && $e->pendingCount === 2);

        // 2. Sync execution ingests both CSV and XLSX, archives originals + _receipt.json, and sets fillScope team_id.
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])
            ->expectsOutputToContain('Dispatched 2 import ingestion file(s).')
            ->assertExitCode(0);

        $this->assertFalse($storage->exists('auto/orders/inbox/morning.csv'));
        $this->assertFalse($storage->exists('auto/orders/inbox/afternoon.xlsx'));

        $order1 = Order::query()->where('order_number', 'ING-100')->firstOrFail();
        $this->assertSame($team->id, $order1->team_id);
        $this->assertSame('completed', $order1->status);
        $this->assertSame(4500, $order1->amount_cents);
        $this->assertSame('EUR', $order1->currency);

        $order2 = Order::query()->where('order_number', 'ING-200')->firstOrFail();
        $this->assertSame($team->id, $order2->team_id);
        $this->assertSame('completed', $order2->status);
        $this->assertSame(7200, $order2->amount_cents);

        $dateBucket = $now->format('Y/m/d');
        $processedFiles = $storage->files("auto/orders/processed/{$dateBucket}");
        $receipts = array_values(array_filter($processedFiles, static fn (string $p): bool => str_ends_with($p, '_receipt.json')));
        $this->assertCount(2, $receipts);
        $receiptJson = json_decode((string) $storage->get($receipts[0]), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('processed', $receiptJson['status']);
        $this->assertSame(1, $receiptJson['imported']);
        $this->assertSame('preset:vendor_eu', $receiptJson['profile_id']);

        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->status === 'processed' && $e->filename === 'morning.csv');
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->status === 'processed' && $e->filename === 'afternoon.xlsx');

        // 3. Dropping identical duplicate file hits SHA-256 deduplication without modifying DB!
        Order::query()->where('order_number', 'ING-100')->update(['amount_cents' => 9999]);
        $storage->put('auto/orders/inbox/morning-duplicate.csv', $csvBody);
        CarbonImmutable::setTestNow($now->addSeconds(30));

        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])
            ->expectsOutputToContain('Dispatched 1 import ingestion file(s).')
            ->assertExitCode(0);

        // Amount remains 9999 (duplicate skipped), and event emitted with status 'skipped' + 'duplicate_checksum'.
        $this->assertSame(9999, Order::query()->where('order_number', 'ING-100')->value('amount_cents'));
        Event::assertDispatched(ImportIngestionCompleted::class, static function (ImportIngestionCompleted $e): bool {
            return $e->status === 'skipped'
                && $e->reasonCode === 'duplicate_checksum'
                && $e->filename === 'morning-duplicate.csv';
        });

        // 4. --recover-stale + --table=... + --sync recovers stale processing file and ingests it cleanly.
        $storage->put('auto/orders/processing/01JSTALECSV00001_recovered.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nING-REC-1,settled,880\n");
        @touch($storage->path('auto/orders/processing/01JSTALECSV00001_recovered.csv'), time() - 7200);
        CarbonImmutable::setTestNow($now->addSeconds(60));

        $this->artisan('tabula:run-import-ingestion', [
            '--table' => 'auto_ingest_orders',
            '--recover-stale' => true,
            '--sync' => true,
        ])
            ->expectsOutputToContain('Recovered 1 stale processing file(s).')
            ->assertExitCode(0);

        $this->assertSame(1, Order::query()->where('order_number', 'ING-REC-1')->count());
    }

    public function test_validation_failure_unmatchable_headers_oversized_file_and_fail_closed_actor_quarantine(): void
    {
        Event::fake([ImportIngestionCompleted::class]);

        Route::table('/auto-ingest-orders', AutoIngestOrdersTable::class)->name('auto_ingest.orders');
        $storage = Storage::disk('ingest_disk');
        $now = CarbonImmutable::now('UTC');
        $dateBucket = $now->format('Y/m/d');

        // 1. Invalid row with formula injection payload + skipInvalidRows=false -> quarantined with sanitized _errors.csv!
        $storage->put(
            'auto/orders/inbox/bad-rows.csv',
            "Vendor_Order,Vendor_State,Vendor_Amount\nING-OK,settled,100\n=CMD('calc'),broken_state,200\n",
        );
        CarbonImmutable::setTestNow($now->addSeconds(30));

        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);

        $this->assertSame(0, Order::query()->count());
        $failedFiles = $storage->files("auto/orders/failed/{$dateBucket}");
        $errorCsv = collect($failedFiles)->first(static fn (string $p): bool => str_ends_with($p, '_errors.csv'));
        $failureJsonPath = collect($failedFiles)->first(static fn (string $p): bool => str_ends_with($p, '_failure.json'));
        $this->assertIsString($errorCsv);
        $this->assertIsString($failureJsonPath);
        $this->assertStringContainsString("'=CMD('calc')", (string) $storage->get($errorCsv));

        $failureData = json_decode((string) $storage->get($failureJsonPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('validation_failed', $failureData['reason_code']);

        // 2. Unmatchable headers -> quarantined with reason_code 'no_matching_profile'.
        $storage->put('auto/orders/inbox/unknown-headers.csv', "Unrelated_A,Unrelated_B\nfoo,bar\n");
        CarbonImmutable::setTestNow($now->addSeconds(60));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->status === 'quarantined' && $e->reasonCode === 'no_matching_profile');

        // 3. Oversized file exceeding maxFileSizeKb (1 KB) -> quarantined with reason_code 'file_too_large'.
        AutoIngestOrdersTable::$maxFileSizeKb = 1;
        $storage->put('auto/orders/inbox/oversized.csv', "Vendor_Order,Vendor_State,Vendor_Amount\n".str_repeat("ING-BIG,settled,100\n", 100));
        CarbonImmutable::setTestNow($now->addSeconds(90));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->status === 'quarantined' && $e->reasonCode === 'file_too_large');

        // 4. Fail-closed actor: missing actor (neither asSystemActor nor runAsUser) -> actor_unauthorized.
        AutoIngestOrdersTable::$maxFileSizeKb = 1024;
        AutoIngestOrdersTable::$systemActorId = null;
        AutoIngestOrdersTable::$runAsUserId = null;
        $storage->put('auto/orders/inbox/no-actor.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nING-NOACT,settled,100\n");
        CarbonImmutable::setTestNow($now->addSeconds(120));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        $this->assertSame(0, Order::query()->where('order_number', 'ING-NOACT')->count());
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->filename === 'no-actor.csv' && $e->reasonCode === 'actor_unauthorized');

        // 5. Soft-deleted / missing runAsUser -> fail-closed actor_unauthorized via OwnerAuthorizationGuard.
        $deletedUser = AutoIngestUser::create(['name' => 'Inactive Ops', 'email' => 'ops@example.test']);
        $deletedUserId = $deletedUser->id;
        $deletedUser->delete();
        AutoIngestOrdersTable::$runAsUserId = $deletedUserId;
        AutoIngestOrdersTable::$runAsUserClass = AutoIngestUser::class;
        $storage->put('auto/orders/inbox/deleted-owner.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nING-DEL,settled,100\n");
        CarbonImmutable::setTestNow($now->addSeconds(150));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->filename === 'deleted-owner.csv' && $e->reasonCode === 'actor_unauthorized');

        // 6. Unauthorized import policy -> fail-closed import_unauthorized; skipInvalidRows=true commits valid subset.
        AutoIngestOrdersTable::$runAsUserId = null;
        AutoIngestOrdersTable::$systemActorId = 'cron:orders';
        AutoIngestOrdersTable::$authorizeImport = false;
        $storage->put('auto/orders/inbox/unauth-import.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nING-UNAUTH,settled,100\n");
        CarbonImmutable::setTestNow($now->addSeconds(180));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->filename === 'unauth-import.csv' && $e->reasonCode === 'import_unauthorized');

        AutoIngestOrdersTable::$authorizeImport = true;
        AutoIngestOrdersTable::$skipInvalidRows = true;
        $storage->put(
            'auto/orders/inbox/partial-ok.csv',
            "Vendor_Order,Vendor_State,Vendor_Amount\nING-PARTIAL,settled,333\nING-BAD,broken_state,444\n",
        );
        CarbonImmutable::setTestNow($now->addSeconds(210));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        $this->assertSame(1, Order::query()->where('order_number', 'ING-PARTIAL')->count());
        Event::assertDispatched(ImportIngestionCompleted::class, static function (ImportIngestionCompleted $e): bool {
            return $e->filename === 'partial-ok.csv'
                && $e->status === 'processed'
                && $e->imported === 1
                && $e->invalid === 1
                && $e->skipped === 1;
        });
    }

    public function test_async_dispatch_closure_free_serialization_cli_filters_failed_handler_and_custom_driver(): void
    {
        Event::fake([ImportIngestionCompleted::class]);
        Bus::fake([IngestImportFileJob::class]);

        $storage = Storage::disk('ingest_disk');
        $storage->put('pipe-a/inbox/a1.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nA1,settled,10\n");
        $storage->put('pipe-a/inbox/a2.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nA2,settled,20\n");
        $storage->put('pipe-b/inbox/b1.csv', "Vendor_Order,Vendor_State,Vendor_Amount\nB1,settled,30\n");

        Tabula::registerImportIngestion(
            ImportIngestionPipeline::make(
                'pipe_alpha',
                AutoIngestOrdersTable::class,
                ImportIngestionConfig::make('pipe_alpha')
                    ->disk('ingest_disk')
                    ->prefixes(inbox: 'pipe-a/inbox', processing: 'pipe-a/processing', processed: 'pipe-a/processed', failed: 'pipe-a/failed')
                    ->resolveTenantScopeUsing(static fn (): string => 'closure-resolved-acme')
                    ->when(static fn (): bool => true)
                    ->asSystemActor('cron:alpha')
                    ->queue('imports-high'),
            ),
        );

        config()->set('tabula.imports.ingestion.pipelines', [
            [
                'key' => 'pipe_beta',
                'table' => AutoIngestOrdersTable::class,
                'disk' => 'ingest_disk',
                'inbox' => 'pipe-b/inbox',
                'processing' => 'pipe-b/processing',
                'processed' => 'pipe-b/processed',
                'failed' => 'pipe-b/failed',
                'tenant_scope' => 'beta',
                'system_actor' => 'cron:beta',
            ],
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds(30));

        $this->artisan('tabula:run-import-ingestion', [
            '--pipeline' => 'pipe_alpha',
            '--tenant' => 'closure-resolved-acme',
            '--max-files' => 1,
        ])
            ->expectsOutputToContain('Dispatched 1 import ingestion file(s).')
            ->assertExitCode(0);

        $dispatchedJob = null;
        Bus::assertDispatched(IngestImportFileJob::class, static function (IngestImportFileJob $job) use (&$dispatchedJob): bool {
            $dispatchedJob = $job;

            return $job->pipelineKey === 'pipe_alpha' && $job->queue === 'imports-high';
        });
        $this->assertInstanceOf(IngestImportFileJob::class, $dispatchedJob);

        // Verify queue payload has zero Closure dependencies and round-trips through serialize/unserialize.
        $rehydrated = unserialize(serialize($dispatchedJob));
        $this->assertInstanceOf(IngestImportFileJob::class, $rehydrated);
        $this->assertSame('pipe_alpha', $rehydrated->pipelineKey);

        // Test terminal queue failure quarantine via IngestImportFileJob::failed().
        $rehydrated->failed(new RuntimeException('Simulated OOM crash'));
        $bucket = CarbonImmutable::now('UTC')->format('Y/m/d');
        $failedFiles = $storage->files("pipe-a/failed/{$bucket}");
        $this->assertNotEmpty($failedFiles);
        Event::assertDispatched(ImportIngestionCompleted::class, static fn (ImportIngestionCompleted $e): bool => $e->status === 'quarantined' && $e->reasonCode === 'job_failed');

        // Custom ingestion driver extension via Tabula::extendImportIngestionSource().
        $nullCustom = new NullImportIngestionSource;
        Tabula::extendImportIngestionSource('sftp_custom', static fn (): ImportIngestionSource => $nullCustom);
        $manager = $this->app->make(ImportIngestionManager::class);
        $this->assertSame($nullCustom, $manager->driver('sftp_custom'));
    }

    public function test_prune_command_prunes_expired_cache_profiles_and_aged_ingestion_artifacts(): void
    {
        config()->set('cache.default', 'array');

        $baseNow = CarbonImmutable::parse('2026-07-01T12:00:00Z');
        CarbonImmutable::setTestNow($baseNow);

        // 1. Seed expired + fresh CacheImportMappingProfileStore entries.
        $cacheStore = new CacheImportMappingProfileStore(cacheStore: 'array', ttlDays: 10);
        $req = new Request;
        $req->setUserResolver(static fn () => new GenericUser(['id' => 99]));

        $expiredProf = $cacheStore->save($req, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Old Cache Profile',
            visibility: ImportProfileVisibility::Team,
            mapping: ['order_number' => 'Ref'],
        ), 'prune-tenant');

        CarbonImmutable::setTestNow($baseNow->addDays(15));
        $freshProf = $cacheStore->save($req, 'orders', new ImportMappingProfileData(
            id: '',
            tableName: 'orders',
            name: 'Fresh Cache Profile',
            visibility: ImportProfileVisibility::Team,
            mapping: ['order_number' => 'Order'],
        ), 'prune-tenant');

        // 2. Seed aged and recent ingestion processed/failed files.
        $storage = Storage::disk('ingest_disk');
        $oldProcessed = 'auto/orders/processed/2026/05/01/run-old_a.csv';
        $oldReceipt = 'auto/orders/processed/2026/05/01/run-old_receipt.json';
        $oldFailed = 'auto/orders/failed/2026/05/01/run-old2_b.csv';
        $freshProcessed = 'auto/orders/processed/2026/07/16/run-new_c.csv';

        foreach ([$oldProcessed, $oldReceipt, $oldFailed, $freshProcessed] as $path) {
            $storage->put($path, 'data');
        }

        // Old files have OS mtime in the past relative to $baseNow + 15 days.
        $oldMtime = $baseNow->subDays(45)->getTimestamp();
        $freshMtime = $baseNow->addDays(15)->getTimestamp();
        @touch($storage->path($oldProcessed), $oldMtime);
        @touch($storage->path($oldReceipt), $oldMtime);
        @touch($storage->path($oldFailed), $oldMtime);
        @touch($storage->path($freshProcessed), $freshMtime);

        Route::table('/auto-ingest-prune', AutoIngestOrdersTable::class)->name('auto_ingest.prune');

        // Without retention_days, cache profile prunes cleanly while ingestion artifacts stay untouched.
        config()->set('tabula.imports.ingestion.retention_days', null);
        $this->artisan('tabula:prune')->assertExitCode(0);

        $this->assertNull($cacheStore->findSystemById('orders', $expiredProf->id, 'prune-tenant'));
        $this->assertNotNull($cacheStore->findSystemById('orders', $freshProf->id, 'prune-tenant'));
        $this->assertTrue($storage->exists($oldProcessed));
        $this->assertTrue($storage->exists($oldFailed));

        // With retention_days = 14, aged ingestion artifacts are pruned while fresh artifacts remain.
        config()->set('tabula.imports.ingestion.retention_days', 14);
        $this->artisan('tabula:prune')
            ->expectsOutputToContain('3 ingestion artifact(s)')
            ->assertExitCode(0);

        $this->assertFalse($storage->exists($oldProcessed));
        $this->assertFalse($storage->exists($oldReceipt));
        $this->assertFalse($storage->exists($oldFailed));
        $this->assertTrue($storage->exists($freshProcessed));
    }

    public function test_system_actor_ingestion_ignores_personal_profiles_and_run_as_user_isolates_owner(): void
    {
        Event::fake([ImportIngestionCompleted::class]);
        Route::table('/auto-ingest-sec', AutoIngestOrdersTable::class)->name('auto_ingest.sec');

        $userA = AutoIngestUser::create(['name' => 'Ops User A', 'email' => 'ops-a@example.test']);
        $userB = AutoIngestUser::create(['name' => 'Ops User B', 'email' => 'ops-b@example.test']);
        $tableName = (new AutoIngestOrdersTable)->name();

        $personalMapping = [
            'order_number' => 'Custom_Ref',
            'status' => 'Custom_State',
            'amount_cents' => 'Custom_Amt',
        ];
        $personalProfileId = 'personal-hijack-1';
        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => $personalProfileId,
            'table_name' => $tableName,
            'tenant_scope' => null,
            'owner_id' => 'user:'.$userA->id,
            'visibility' => 'personal',
            'name' => 'Attacker Personal Profile',
            'description' => null,
            'header_signature' => ImportMappingProfileData::computeHeaderSignature($personalMapping),
            'mapping' => json_encode($personalMapping, JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => '{}',
            'sheet_mappings' => '{}',
            'transforms' => json_encode(['status' => [['type' => 'map_values', 'params' => ['map' => ['settled' => 'completed']]]]], JSON_THROW_ON_ERROR),
            'column_defaults' => json_encode(['currency' => 'XXX'], JSON_THROW_ON_ERROR),
            'match_mode' => 'upsert',
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $storage = Storage::disk('ingest_disk');
        $now = CarbonImmutable::now('UTC');

        // 1. System actor ignores User A's personal profile during auto-matching -> quarantined as no_matching_profile.
        AutoIngestOrdersTable::$systemActorId = 'cron:orders';
        AutoIngestOrdersTable::$runAsUserId = null;
        AutoIngestOrdersTable::$runAsUserClass = null;
        $storage->put('auto/orders/inbox/personal-hijack.csv', "Custom_Ref,Custom_State,Custom_Amt\nHIJACK-1,settled,100\n");
        CarbonImmutable::setTestNow($now->addSeconds(30));

        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        $this->assertSame(0, Order::query()->where('order_number', 'HIJACK-1')->count());
        Event::assertDispatched(
            ImportIngestionCompleted::class,
            static fn (ImportIngestionCompleted $e): bool => $e->filename === 'personal-hijack.csv' && $e->reasonCode === 'no_matching_profile',
        );

        // 2. Team-shared profile outranks User A's personal default profile even under runAsUser(User A).
        $teamProfileId = 'team-shared-orders-1';
        DB::table('tabula_import_mapping_profiles')->insert([
            'id' => $teamProfileId,
            'table_name' => $tableName,
            'tenant_scope' => null,
            'owner_id' => 'user:'.$userB->id,
            'visibility' => 'team',
            'name' => 'Official Team Profile',
            'description' => null,
            'header_signature' => ImportMappingProfileData::computeHeaderSignature($personalMapping),
            'mapping' => json_encode($personalMapping, JSON_THROW_ON_ERROR),
            'header_aliases' => '{}',
            'slot_mappings' => '{}',
            'sheet_mappings' => '{}',
            'transforms' => json_encode(['status' => [['type' => 'map_values', 'params' => ['map' => ['settled' => 'completed']]]]], JSON_THROW_ON_ERROR),
            'column_defaults' => json_encode(['currency' => 'GBP'], JSON_THROW_ON_ERROR),
            'match_mode' => 'upsert',
            'is_default' => false,
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        AutoIngestOrdersTable::$runAsUserId = $userA->id;
        AutoIngestOrdersTable::$runAsUserClass = AutoIngestUser::class;
        $storage->put('auto/orders/inbox/team-wins.csv', "Custom_Ref,Custom_State,Custom_Amt\nTEAM-WIN-1,settled,550\n");
        CarbonImmutable::setTestNow($now->addSeconds(60));

        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        $teamOrder = Order::query()->where('order_number', 'TEAM-WIN-1')->firstOrFail();
        $this->assertSame('GBP', $teamOrder->currency);
        Event::assertDispatched(
            ImportIngestionCompleted::class,
            static fn (ImportIngestionCompleted $e): bool => $e->filename === 'team-wins.csv' && $e->profileId === $teamProfileId,
        );

        // 3. Explicit profileId pointing to User A's personal profile fails closed under both runAsUser(User B) and asSystemActor.
        AutoIngestOrdersTable::$profileId = $personalProfileId;
        AutoIngestOrdersTable::$runAsUserId = $userB->id;
        $storage->put('auto/orders/inbox/cross-user-explicit.csv', "Custom_Ref,Custom_State,Custom_Amt\nXUSER-1,settled,100\n");
        CarbonImmutable::setTestNow($now->addSeconds(90));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        Event::assertDispatched(
            ImportIngestionCompleted::class,
            static fn (ImportIngestionCompleted $e): bool => $e->filename === 'cross-user-explicit.csv' && $e->reasonCode === 'profile_not_found',
        );

        AutoIngestOrdersTable::$runAsUserId = null;
        AutoIngestOrdersTable::$systemActorId = 'cron:orders';
        $storage->put('auto/orders/inbox/system-personal-explicit.csv', "Custom_Ref,Custom_State,Custom_Amt\nSYS-PRIV-1,settled,100\n");
        CarbonImmutable::setTestNow($now->addSeconds(120));
        $this->artisan('tabula:run-import-ingestion', ['--sync' => true])->assertExitCode(0);
        Event::assertDispatched(
            ImportIngestionCompleted::class,
            static fn (ImportIngestionCompleted $e): bool => $e->filename === 'system-personal-explicit.csv' && $e->reasonCode === 'profile_not_found',
        );
    }

    /**
     * @param  array<string, list<list<string|int|float|bool|null>>>  $sheets
     */
    private function createXlsxFile(array $sheets): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tabula_ingest_xlsx_');
        $this->assertIsString($tmp);
        $xlsxPath = $tmp.'.xlsx';
        @unlink($tmp);

        $writer = new Writer;
        $writer->openToFile($xlsxPath);
        $first = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($name);
            $first = false;

            foreach ($rows as $rowValues) {
                $writer->addRow(Row::fromValues($rowValues));
            }
        }

        $writer->close();

        return $xlsxPath;
    }
}

final class AutoIngestUser extends Authenticatable
{
    use SoftDeletes;

    protected $table = 'auto_ingest_users';

    protected $guarded = [];
}

final class AutoIngestOrdersTable extends AbstractTable
{
    public static ?int $teamId = null;

    public static int $maxFileSizeKb = 1024;

    public static bool $skipInvalidRows = false;

    public static bool $authorizeImport = true;

    public static int|string|null $runAsUserId = null;

    public static ?string $runAsUserClass = null;

    public static ?string $systemActorId = 'cron:orders';

    public static ?string $profileId = null;

    public static bool $autoMatchProfiles = true;

    public function query(): Builder
    {
        return self::$teamId !== null
            ? Order::query()->where('team_id', self::$teamId)
            : Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $ingestion = ImportIngestionConfig::make('orders_auto')
            ->disk('ingest_disk')
            ->prefixes(
                inbox: 'auto/orders/inbox',
                processing: 'auto/orders/processing',
                processed: 'auto/orders/processed',
                failed: 'auto/orders/failed',
            )
            ->minFileAgeSeconds(10)
            ->skipInvalidRows(self::$skipInvalidRows)
            ->autoMatchProfiles(self::$autoMatchProfiles);

        if (self::$profileId !== null) {
            $ingestion->profileId(self::$profileId);
        }

        if (self::$runAsUserId !== null) {
            $ingestion->runAsUser(self::$runAsUserId, self::$runAsUserClass);
        } elseif (self::$systemActorId !== null) {
            $ingestion->asSystemActor(self::$systemActorId);
        }

        $config = ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->maxFileSizeKb(self::$maxFileSizeKb)
            ->upsertBy(['order_number'])
            ->authorize(static fn (): bool => self::$authorizeImport)
            ->columns([
                ImportColumn::make('order_number', 'Order Number')->required(),
                ImportColumn::make('status', 'Status')->required()->rules([Rule::in(['pending', 'completed'])]),
                ImportColumn::make('amount_cents', 'Amount')->rules(['integer']),
                ImportColumn::make('currency', 'Currency'),
            ])
            ->presetMappingProfiles([
                ImportMappingProfilePreset::make('vendor_eu', 'Vendor EU Drop')
                    ->mapping([
                        'order_number' => 'Vendor_Order',
                        'status' => 'Vendor_State',
                        'amount_cents' => 'Vendor_Amount',
                    ])
                    ->transforms([
                        'status' => [
                            ImportTransform::trim(),
                            ImportTransform::lowercase(),
                            ImportTransform::mapValues(['settled' => 'completed'], caseInsensitive: true),
                        ],
                    ])
                    ->defaults([
                        'currency' => 'EUR',
                        'team_id' => 99999,
                    ])
                    ->matchMode(ImportMatchMode::Upsert),
            ])
            ->mappingProfiles(ImportMappingProfileConfig::make()->driver('database'))
            ->automatedIngestion($ingestion);

        if (self::$teamId !== null) {
            $config->fillScope(['team_id' => self::$teamId]);
        }

        return $config;
    }
}
