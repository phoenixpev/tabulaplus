<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Enums\ExecutionMode;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableImportsOptimizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        DB::flushQueryLog();
        DB::disableQueryLog();

        parent::tearDown();
    }

    public function test_persist_chunk_batches_100_rows_into_2_selects_and_deduplicates_intra_chunk_creates_and_upserts(): void
    {
        $team = Team::create(['name' => 'OptTeam', 'slug' => 'opt-team']);

        $existingCustomers = [];

        foreach ([1, 2, 3] as $i) {
            $existingCustomers[] = Customer::create([
                'name' => "Customer {$i}",
                'email' => "cust{$i}@acme.test",
            ]);
        }

        foreach (range(1, 20) as $i) {
            Order::create([
                'team_id' => $team->id,
                'customer_id' => $existingCustomers[$i % 3]->id,
                'order_number' => sprintf('SKU-%03d', $i),
                'status' => 'pending',
                'amount_cents' => 100,
            ]);
        }

        $table = (new OptBatchedImportOrdersTable)->withRouteParams(['team' => $team]);
        $importConfig = $table->import();
        $this->assertInstanceOf(ImportConfig::class, $importConfig);

        $chunkRows = [];

        // 20 existing updates + 70 new inserts with existing customers.
        for ($i = 1; $i <= 90; $i++) {
            $chunkRows[] = [
                'order_number' => sprintf('SKU-%03d', $i),
                'customer_email' => sprintf('cust%d@acme.test', ($i % 3) + 1),
                'status' => 'completed',
                'amount_cents' => 500 + $i,
            ];
        }

        // 5 rows sharing a single missing customer (createIfMissing: true must INSERT customer once).
        for ($i = 91; $i <= 95; $i++) {
            $chunkRows[] = [
                'order_number' => sprintf('SKU-%03d', $i),
                'customer_email' => 'intra-new@acme.test',
                'status' => 'pending',
                'amount_cents' => 700,
            ];
        }

        // 5 rows repeating SKU-091..SKU-095 in the SAME chunk (must update instead of inserting duplicates).
        for ($i = 91; $i <= 95; $i++) {
            $chunkRows[] = [
                'order_number' => sprintf('SKU-%03d', $i),
                'customer_email' => 'intra-new@acme.test',
                'status' => 'completed',
                'amount_cents' => 999,
            ];
        }

        $executor = $this->app->make(ImportExecutor::class);
        $request = Request::create('/opt-orders', 'POST');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $counts = $executor->persistChunk($table, $importConfig, $chunkRows, $request);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $selects = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        ));

        $this->assertLessThanOrEqual(4, count($selects), 'Expected <= 4 SELECT queries for 100-row chunk.');
        $this->assertCount(2, $selects);
        $this->assertSame(['imported' => 75, 'updated' => 25], $counts);

        $this->assertSame(1, Customer::query()->where('email', 'intra-new@acme.test')->count());
        $this->assertSame(95, Order::query()->where('team_id', $team->id)->count());

        $dedupOrder = Order::query()->where('order_number', 'SKU-093')->firstOrFail();
        $this->assertSame('completed', $dedupOrder->status);
        $this->assertSame(999, $dedupOrder->amount_cents);
    }

    public function test_queued_import_offloads_rows_payload_keeps_metadata_under_2kb_supports_legacy_fallback_and_cleans_up(): void
    {
        $team = Team::create(['name' => 'QueuedOpt', 'slug' => 'queued-opt']);
        Route::model('team', Team::class);
        Route::table('/opt-teams/{team}/queued-orders', OptQueuedImportOrdersTable::class)
            ->name('opt_teams.queued_orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 42]);

        $lines = ['order_number,status,amount_cents'];

        for ($i = 1; $i <= 25; $i++) {
            $lines[] = sprintf('QOPT-%03d,pending,%d', $i, $i * 10);
        }

        $file = UploadedFile::fake()->createWithContent('queued_opt.csv', implode("\n", $lines));

        $preview = $this->actingAs($user)->postJson('/opt-teams/queued-opt/queued-orders/import/preview', [
            'file' => $file,
        ])->assertOk()->assertJsonPath('valid_rows', 25);

        $token = (string) $preview->json('import_token');
        $mapping = $preview->json('detected_mapping');

        Queue::fake();

        $this->actingAs($user)->postJson('/opt-teams/queued-opt/queued-orders/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertStatus(202);

        $previewService = $this->app->make(ImportPreviewService::class);
        $disk = $previewService->disk();
        $metaPath = $previewService->metadataPath($token);
        $rowsPath = $previewService->rowsPayloadPath($token);

        $this->assertTrue(Storage::disk($disk)->exists($rowsPath));

        $rawMetaJson = (string) Storage::disk($disk)->get($metaPath);
        $this->assertLessThan(2048, strlen($rawMetaJson));
        $meta = json_decode($rawMetaJson, true);
        $this->assertIsArray($meta);
        $this->assertTrue($meta['rows_payload_file'] ?? false);
        $this->assertArrayNotHasKey('valid_rows_payload', $meta);

        $tableInstance = (new OptQueuedImportOrdersTable)->withRouteParams(['team' => $team]);
        $req = Request::create('/opt-teams/queued-opt/queued-orders', 'POST');
        $req->setUserResolver(static fn () => $user);

        $job = new ImportTableRowsJob(
            importId: $token,
            executionContext: TableExecutionContext::capture(
                $tableInstance,
                $tableInstance->resolveConfig(),
                new TableQueryState,
                $req,
                'user:42',
            ),
            mapping: $mapping,
            skipInvalidRows: false,
            chunkSize: 5,
        );

        $this->app->call([$job, 'handle']);

        $this->assertFalse(Storage::disk($disk)->exists($rowsPath));
        $finalMetaJson = (string) Storage::disk($disk)->get($metaPath);
        $this->assertLessThan(2048, strlen($finalMetaJson));
        $finalMeta = json_decode($finalMetaJson, true);
        $this->assertSame('completed', $finalMeta['status'] ?? null);
        $this->assertSame(25, $finalMeta['imported'] ?? null);
        $this->assertArrayNotHasKey('valid_rows_payload', $finalMeta);
        $this->assertSame(25, Order::query()->where('team_id', $team->id)->count());

        // Legacy fallback: metadata with inline valid_rows_payload and no -rows.json executes cleanly.
        $legacyId = 'legacy-inline-opt';
        $previewService->writeMetadata($disk, $legacyId, [
            'import_id' => $legacyId,
            'table_name' => $tableInstance->name(),
            'owner_id' => 'user:42',
            'status' => 'pending',
            'valid_rows_payload' => [
                ['order_number' => 'LEGACY-1', 'status' => 'pending', 'amount_cents' => 111],
            ],
            'next_offset' => 0,
            'processed_rows' => 0,
            'imported' => 0,
            'updated' => 0,
        ]);

        $legacyJob = new ImportTableRowsJob(
            importId: $legacyId,
            executionContext: TableExecutionContext::capture(
                $tableInstance,
                $tableInstance->resolveConfig(),
                new TableQueryState,
                $req,
                'user:42',
            ),
            mapping: [],
            chunkSize: 5,
        );

        $this->app->call([$legacyJob, 'handle']);
        $this->assertTrue(Order::query()->where('order_number', 'LEGACY-1')->exists());

        // Terminal failure deletes companion -rows.json.
        $failId = 'fail-cleanup-opt';
        $previewService->writeRowsPayload($disk, $failId, [['order_number' => 'FAIL-1']]);
        $previewService->writeMetadata($disk, $failId, [
            'import_id' => $failId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'next_offset' => 0,
        ]);

        $failingTable = new OptFailingImportOrdersTable;
        $failJob = new ImportTableRowsJob(
            importId: $failId,
            executionContext: TableExecutionContext::capture(
                $failingTable,
                $failingTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:42',
            ),
            mapping: [],
        );

        try {
            $this->app->call([$failJob, 'handle']);
            $this->fail('Expected RuntimeException from failing handleRow.');
        } catch (RuntimeException) {
            $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($failId)));
            $this->assertSame('failed', $previewService->readMetadata($failId)['status'] ?? null);
        }
    }

    public function test_queued_import_preserves_rows_payload_for_worker_retries_and_throws_when_missing(): void
    {
        $team = Team::create(['name' => 'RetryTeam', 'slug' => 'retry-team']);
        $user = new GenericUser(['id' => 42]);
        $previewService = $this->app->make(ImportPreviewService::class);
        $disk = $previewService->disk();

        $req = Request::create('/opt-retry', 'POST');
        $req->setUserResolver(static fn () => $user);

        $retryId = 'opt-worker-retry';
        $previewService->writeRowsPayload($disk, $retryId, [
            ['order_number' => 'OPT-R1', 'status' => 'pending', 'amount_cents' => 100],
            ['order_number' => 'OPT-R2', 'status' => 'pending', 'amount_cents' => 200],
            ['order_number' => 'OPT-R3', 'status' => 'pending', 'amount_cents' => 300],
            ['order_number' => 'OPT-R4', 'status' => 'pending', 'amount_cents' => 400],
        ]);
        $previewService->writeMetadata($disk, $retryId, [
            'import_id' => $retryId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'total_rows' => 4,
            'next_offset' => 0,
            'processed_rows' => 0,
            'imported' => 0,
            'updated' => 0,
        ]);

        $retryTable = (new OptFailOnceRetryOrdersTable)->withRouteParams(['team' => $team]);
        OptFailOnceRetryOrdersTable::$shouldFailOnThirdRow = true;

        $queueJobAttempt1 = $this->createMock(QueueJobContract::class);
        $queueJobAttempt1->method('maxTries')->willReturn(null);
        $queueJobAttempt1->method('attempts')->willReturn(1);

        $attempt1Job = new ImportTableRowsJob(
            importId: $retryId,
            executionContext: TableExecutionContext::capture(
                $retryTable,
                $retryTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:42',
            ),
            mapping: [],
            chunkSize: 2,
        );
        $attempt1Job->setJob($queueJobAttempt1);

        try {
            try {
                $this->app->call([$attempt1Job, 'handle']);
                $this->fail('Expected transient failure on chunk 2.');
            } catch (RuntimeException $e) {
                $this->assertSame('Transient failure on chunk 2', $e->getMessage());
            }

            $this->assertTrue(Storage::disk($disk)->exists($previewService->rowsPayloadPath($retryId)));
            $midMeta = $previewService->readMetadata($retryId);
            $this->assertSame('failed', $midMeta['status'] ?? null);
            $this->assertSame(2, $midMeta['next_offset'] ?? null);
            $this->assertSame(2, Order::query()->where('team_id', $team->id)->count());

            $queueJobAttempt2 = $this->createMock(QueueJobContract::class);
            $queueJobAttempt2->method('maxTries')->willReturn(null);
            $queueJobAttempt2->method('attempts')->willReturn(2);

            $attempt2Job = new ImportTableRowsJob(
                importId: $retryId,
                executionContext: TableExecutionContext::capture(
                    $retryTable,
                    $retryTable->resolveConfig(),
                    new TableQueryState,
                    $req,
                    'user:42',
                ),
                mapping: [],
                chunkSize: 2,
            );
            $attempt2Job->setJob($queueJobAttempt2);

            $this->app->call([$attempt2Job, 'handle']);

            $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($retryId)));
            $doneMeta = $previewService->readMetadata($retryId);
            $this->assertSame('completed', $doneMeta['status'] ?? null);
            $this->assertNull($doneMeta['error'] ?? null);
            $this->assertSame(4, $doneMeta['imported'] ?? null);
            $this->assertSame(4, Order::query()->where('team_id', $team->id)->count());
        } finally {
            OptFailOnceRetryOrdersTable::$shouldFailOnThirdRow = true;
        }

        // Missing companion -rows.json throws RuntimeException when rows_payload_file is true.
        $missingId = 'opt-missing-rows';
        $previewService->writeMetadata($disk, $missingId, [
            'import_id' => $missingId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'total_rows' => 10,
            'next_offset' => 0,
        ]);

        $missingJob = new ImportTableRowsJob(
            importId: $missingId,
            executionContext: TableExecutionContext::capture(
                $retryTable,
                $retryTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:42',
            ),
            mapping: [],
        );

        try {
            $this->app->call([$missingJob, 'handle']);
            $this->fail('Expected RuntimeException for missing companion rows file.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing or unreadable', $e->getMessage());
            $missingMeta = $previewService->readMetadata($missingId);
            $this->assertSame('failed', $missingMeta['status'] ?? null);
            $this->assertSame(10, $missingMeta['total_rows'] ?? null);
        }
    }

    public function test_persist_chunk_upsert_handles_backed_enum_cast_without_duplicates(): void
    {
        $team = Team::create(['name' => 'EnumTeam', 'slug' => 'enum-team']);
        OptEnumOrder::query()->create([
            'team_id' => $team->id,
            'order_number' => 'ENUM-1',
            'status' => OptEnumStatus::Pending,
            'amount_cents' => 100,
        ]);

        $table = (new OptEnumUpsertOrdersTable)->withRouteParams(['team' => $team]);
        $executor = $this->app->make(ImportExecutor::class);
        $req = Request::create('/opt-enum-upsert', 'POST');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $counts = $executor->persistChunk($table, $table->import(), [
            ['order_number' => 'ENUM-1', 'status' => 'pending', 'amount_cents' => 555],
            ['order_number' => 'ENUM-2', 'status' => OptEnumStatus::Completed, 'amount_cents' => 777],
            ['order_number' => 'ENUM-2', 'status' => 'completed', 'amount_cents' => 888],
        ], $req);

        $selects = array_filter(
            DB::getQueryLog(),
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        );
        DB::disableQueryLog();

        $this->assertCount(1, $selects);
        $this->assertSame(['imported' => 1, 'updated' => 2], $counts);
        $this->assertSame(2, Order::query()->where('team_id', $team->id)->count());
        $this->assertSame(555, Order::query()->where('team_id', $team->id)->where('status', 'pending')->value('amount_cents'));
        $this->assertSame(888, Order::query()->where('team_id', $team->id)->where('status', 'completed')->value('amount_cents'));
    }
}

final class OptBatchedImportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return Order::query()->where('team_id', $team instanceof Team ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_email', 'Customer')
                    ->belongsTo(
                        Customer::class,
                        lookupColumn: 'email',
                        foreignKey: 'customer_id',
                        createIfMissing: true,
                        createDefaults: static fn (mixed $email): array => ['name' => (string) $email],
                    ),
                ImportColumn::make('status')->default('pending'),
                ImportColumn::make('amount_cents')->rules(['integer']),
            ]);
    }
}

final class OptQueuedImportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return Order::query()->where('team_id', $team instanceof Team ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->chunkSize(5)
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->default('pending'),
                ImportColumn::make('amount_cents')->rules(['integer']),
            ]);
    }
}

final class OptFailingImportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->columns([ImportColumn::make('order_number')->required()])
            ->handleRow(static function (): void {
                throw new RuntimeException('Simulated terminal row failure');
            });
    }
}

final class OptFailOnceRetryOrdersTable extends AbstractTable
{
    public static bool $shouldFailOnThirdRow = true;

    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return Order::query()->where('team_id', $team instanceof Team ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->default('pending'),
                ImportColumn::make('amount_cents')->rules(['integer']),
            ])
            ->handleRow(static function (array $attrs): Order {
                if (self::$shouldFailOnThirdRow && ($attrs['order_number'] ?? null) === 'OPT-R3') {
                    self::$shouldFailOnThirdRow = false;

                    throw new RuntimeException('Transient failure on chunk 2');
                }

                return Order::query()->create($attrs);
            });
    }
}

enum OptEnumStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}

final class OptEnumOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OptEnumStatus::class,
        ];
    }
}

final class OptEnumUpsertOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return OptEnumOrder::query()->where('team_id', $team instanceof Team ? $team->id : null);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['status'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('amount_cents')->rules(['integer']),
            ]);
    }
}
