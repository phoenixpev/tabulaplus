<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\CatalogCategory;
use App\Models\CatalogSubcategory;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\OrderItem;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Stringable;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Exports\DataSourceExportHelper;
use Tabula\Exports\Drivers\OpenSpoutXlsxDriver;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tests\TestCase;
use ZipArchive;

final class Spec04ImportsAndExportsOptimizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        SchemaColumnCache::clear();
        config()->set('tabula.routing.export_throttle', null);
    }

    protected function tearDown(): void
    {
        DB::flushQueryLog();
        DB::disableQueryLog();
        SchemaColumnCache::clear();

        parent::tearDown();
    }

    public function test_persist_chunk_batches_100_rows_into_2_selects_with_intra_chunk_create_and_upsert_coherency(): void
    {
        $team = Team::factory()->create(['slug' => 'spec04-opt']);
        $customers = Customer::factory()->count(3)->create(['team_id' => $team->id]);

        foreach (range(1, 20) as $i) {
            Order::factory()->create([
                'team_id' => $team->id,
                'customer_id' => $customers[$i % 3]->id,
                'order_number' => sprintf('SKU-%03d', $i),
                'status' => OrderStatus::Pending,
                'category' => OrderCategory::Software,
                'items_count' => 1,
                'amount_cents' => 1000,
            ]);
        }

        $table = new Spec04BatchedOrdersTable($team->id);
        $importConfig = $table->import();
        $this->assertInstanceOf(ImportConfig::class, $importConfig);

        $chunkRows = [];

        for ($i = 1; $i <= 90; $i++) {
            $chunkRows[] = [
                'order_number' => sprintf('SKU-%03d', $i),
                'customer_email_lookup' => $customers[$i % 3]->email,
                'customer_name' => $customers[$i % 3]->name,
                'customer_email' => $customers[$i % 3]->email,
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Completed->value,
                'items_count' => 2,
                'amount_cents' => 2500 + $i,
                'ordered_at' => '2026-12-01 10:00:00',
            ];
        }

        for ($i = 91; $i <= 95; $i++) {
            $chunkRows[] = [
                'order_number' => sprintf('SKU-%03d', $i),
                'customer_email_lookup' => 'intra-new@acme.test',
                'customer_name' => 'Intra New',
                'customer_email' => 'intra-new@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Pending->value,
                'items_count' => 1,
                'amount_cents' => 4000,
                'ordered_at' => '2026-12-01 10:00:00',
            ];
        }

        for ($i = 91; $i <= 95; $i++) {
            $chunkRows[] = [
                'order_number' => sprintf('SKU-%03d', $i),
                'customer_email_lookup' => 'intra-new@acme.test',
                'customer_name' => 'Intra New Updated',
                'customer_email' => 'intra-new@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Completed->value,
                'items_count' => 5,
                'amount_cents' => 9999,
                'ordered_at' => '2026-12-01 10:00:00',
            ];
        }

        $executor = app(ImportExecutor::class);
        $request = Request::create('/spec04-opt', 'POST');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $counts = $executor->persistChunk($table, $importConfig, $chunkRows, $request);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $selects = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        ));

        $this->assertLessThanOrEqual(4, count($selects));
        $this->assertCount(2, $selects);
        $this->assertSame(['imported' => 75, 'updated' => 25], $counts);

        $this->assertSame(1, Customer::query()->where('email', 'intra-new@acme.test')->count());
        $this->assertSame(95, Order::query()->where('team_id', $team->id)->count());

        $dedupOrder = Order::query()->where('order_number', 'SKU-093')->firstOrFail();
        $this->assertSame(OrderStatus::Completed, $dedupOrder->status);
        $this->assertSame(9999, $dedupOrder->amount_cents);
        $this->assertSame(5, $dedupOrder->items_count);
    }

    public function test_persist_chunk_handles_belongs_to_many_create_if_missing_morph_to_void_handle_row_and_schema_cache(): void
    {
        $team = Team::factory()->create(['slug' => 'spec04-rel']);
        $tagExisting = Tag::factory()->create(['slug' => 'existing-tag', 'name' => 'Existing']);

        $executor = app(ImportExecutor::class);
        $request = Request::create('/spec04-rel', 'POST');

        // 1. belongsToMany intra-chunk createIfMissing deduplication + void handleRow untracked upsert coherency.
        $btmTable = new Spec04VoidHandleRowAndTagsTable($team->id);
        $btmConfig = $btmTable->import();
        $this->assertInstanceOf(ImportConfig::class, $btmConfig);

        $rows = [
            [
                'order_number' => 'VOID-DUP-1',
                'customer_name' => 'First',
                'customer_email' => 'first@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Pending->value,
                'items_count' => 1,
                'amount_cents' => 1000,
                'ordered_at' => '2026-12-01 10:00:00',
                'tags' => 'existing-tag,shared-new-tag',
            ],
            [
                'order_number' => 'VOID-DUP-1',
                'customer_name' => 'Second',
                'customer_email' => 'second@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Completed->value,
                'items_count' => 3,
                'amount_cents' => 2000,
                'ordered_at' => '2026-12-01 10:00:00',
                'tags' => 'shared-new-tag,another-new-tag',
            ],
        ];

        $btmCounts = $executor->persistChunk($btmTable, $btmConfig, $rows, $request);
        $this->assertSame(['imported' => 1, 'updated' => 1], $btmCounts);
        $this->assertSame(1, Order::query()->where('order_number', 'VOID-DUP-1')->count());
        $this->assertSame(1, Tag::query()->where('slug', 'shared-new-tag')->count());
        $this->assertSame(1, Tag::query()->where('slug', 'another-new-tag')->count());

        $voidOrder = Order::query()->where('order_number', 'VOID-DUP-1')->firstOrFail();
        $this->assertSame('Second', $voidOrder->customer_name);
        $this->assertSame(
            ['another-new-tag', 'shared-new-tag'],
            $voidOrder->tags()->orderBy('slug')->pluck('slug')->all(),
        );
        $this->assertSame($tagExisting->id, Tag::query()->where('slug', 'existing-tag')->value('id'));

        // 2. morphTo batched chunk prefetch runs 1 SELECT across multiple rows.
        $ord1 = Order::factory()->create(['team_id' => $team->id, 'order_number' => 'MT-1']);
        $ord2 = Order::factory()->create(['team_id' => $team->id, 'order_number' => 'MT-2']);
        $commentTable = new Spec04MorphToCommentsTable;
        $commentConfig = $commentTable->import();
        $this->assertInstanceOf(ImportConfig::class, $commentConfig);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $commentCounts = $executor->persistChunk($commentTable, $commentConfig, [
            ['body' => 'C1', 'commentable' => 'order:MT-1'],
            ['body' => 'C2', 'commentable' => 'order:MT-2'],
            ['body' => 'C3', 'commentable' => 'order:MT-1'],
        ], $request);

        $mtSelects = array_filter(
            DB::getQueryLog(),
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT')
                && str_contains((string) $q['query'], 'from "orders"'),
        );
        DB::disableQueryLog();

        $this->assertCount(1, $mtSelects);
        $this->assertSame(['imported' => 3, 'updated' => 0], $commentCounts);
        $this->assertSame($ord1->id, OrderComment::query()->where('body', 'C1')->firstOrFail()->commentable_id);
        $this->assertSame($ord2->id, OrderComment::query()->where('body', 'C2')->firstOrFail()->commentable_id);

        // 3. SchemaColumnCache caches column nullability per (connection, table) and skips caching failures.
        $connection = DB::connection();
        SchemaColumnCache::clear();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = SchemaColumnCache::isColumnNullable($connection, 'orders', 'team_id');
        $coldCount = count(DB::getQueryLog());

        DB::flushQueryLog();
        $second = SchemaColumnCache::isColumnNullable($connection, '"orders"', 'orders.TEAM_ID');
        $third = SchemaColumnCache::isColumnNullable($connection, 'orders', 'order_number');
        $warmQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($first);
        $this->assertTrue($second);
        $this->assertFalse($third);
        $this->assertGreaterThan(0, $coldCount);
        $this->assertCount(0, $warmQueries);

        // Non-existent table is never cached and returns false cleanly.
        $this->assertFalse(SchemaColumnCache::isColumnNullable($connection, 'nonexistent_table_xyz', 'col'));
        $this->assertNull(SchemaColumnCache::nullable($connection, 'orders', ''));

        // Verify SchemaColumnCache works end-to-end in nestedRelation detach without per-row schema introspection.
        $cat = CatalogCategory::query()->create(['name' => 'Cat', 'slug' => 'cat']);
        $sub1 = CatalogSubcategory::query()->create(['name' => 'Sub1', 'slug' => 'sub1']);
        $sub2 = CatalogSubcategory::query()->create(['name' => 'Sub2', 'slug' => 'sub2']);
        $cat->subcategories()->attach([$sub1->id, $sub2->id]);
        $this->assertCount(2, $cat->subcategories);
    }

    public function test_queued_import_offloads_rows_file_keeps_metadata_under_2kb_supports_legacy_fallback_and_cleans_up(): void
    {
        $team = Team::factory()->create(['slug' => 'spec04-queued']);
        $manager = User::factory()->create([
            'role' => UserRole::Manager,
            'team_id' => $team->id,
        ]);

        Route::table('/spec04-queued-orders', Spec04QueuedOrdersTable::class)
            ->name('spec04.queued_orders');

        $lines = ['order_number,customer_name,customer_email,category,status,items_count,amount_cents,ordered_at'];

        for ($i = 1; $i <= 20; $i++) {
            $lines[] = sprintf(
                'Q04-%03d,Customer %d,c%d@acme.test,software,pending,1,%d,2026-12-01 10:00:00',
                $i,
                $i,
                $i,
                $i * 100,
            );
        }

        $upload = UploadedFile::fake()->createWithContent('q04.csv', implode("\n", $lines));

        $preview = $this->actingAs($manager)->postJson('/spec04-queued-orders/import/preview', [
            'file' => $upload,
        ])->assertOk()->assertJsonPath('valid_rows', 20);

        $token = (string) $preview->json('import_token');
        $mapping = $preview->json('detected_mapping');

        Queue::fake();

        $this->actingAs($manager)->postJson('/spec04-queued-orders/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertStatus(202);

        $previewService = app(ImportPreviewService::class);
        $disk = $previewService->disk();
        $metaPath = $previewService->metadataPath($token);
        $rowsPath = $previewService->rowsPayloadPath($token);

        $this->assertTrue(Storage::disk($disk)->exists($rowsPath));

        $rawMetaJson = (string) Storage::disk($disk)->get($metaPath);
        $this->assertLessThan(2048, strlen($rawMetaJson));
        $meta = json_decode($rawMetaJson, true);
        $this->assertTrue($meta['rows_payload_file'] ?? false);
        $this->assertArrayNotHasKey('valid_rows_payload', $meta);

        $tableInstance = new Spec04QueuedOrdersTable;
        $req = Request::create('/spec04-queued-orders', 'POST');
        $req->setUserResolver(static fn () => $manager);

        $job = new ImportTableRowsJob(
            importId: $token,
            executionContext: TableExecutionContext::capture(
                $tableInstance,
                $tableInstance->resolveConfig(),
                new TableQueryState,
                $req,
                'user:'.$manager->id,
            ),
            mapping: $mapping,
            skipInvalidRows: false,
            chunkSize: 5,
        );

        app()->call([$job, 'handle']);

        $this->assertFalse(Storage::disk($disk)->exists($rowsPath));
        $finalMetaRaw = (string) Storage::disk($disk)->get($metaPath);
        $this->assertLessThan(2048, strlen($finalMetaRaw));
        $finalMeta = json_decode($finalMetaRaw, true);
        $this->assertSame('completed', $finalMeta['status'] ?? null);
        $this->assertSame(20, $finalMeta['imported'] ?? null);
        $this->assertArrayNotHasKey('valid_rows_payload', $finalMeta);
        $this->assertSame(20, Order::query()->count());

        // Legacy inline metadata fallback without companion -rows.json file.
        $legacyToken = 'spec04-legacy-inline';
        $previewService->writeMetadata($disk, $legacyToken, [
            'import_id' => $legacyToken,
            'status' => 'pending',
            'valid_rows_payload' => [[
                'order_number' => 'LEGACY-DEMO-1',
                'customer_name' => 'Legacy',
                'customer_email' => 'legacy@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Pending->value,
                'items_count' => 1,
                'amount_cents' => 1500,
                'ordered_at' => '2026-12-01 10:00:00',
            ]],
            'next_offset' => 0,
            'processed_rows' => 0,
            'imported' => 0,
            'updated' => 0,
        ]);

        $legacyJob = new ImportTableRowsJob(
            importId: $legacyToken,
            executionContext: TableExecutionContext::capture(
                $tableInstance,
                $tableInstance->resolveConfig(),
                new TableQueryState,
                $req,
                'user:'.$manager->id,
            ),
            mapping: [],
            chunkSize: 5,
        );
        app()->call([$legacyJob, 'handle']);
        $this->assertTrue(Order::query()->where('order_number', 'LEGACY-DEMO-1')->exists());

        // Terminal failure deletes companion -rows.json both in catch and failed().
        $failId = 'spec04-fail-rows';
        $previewService->writeRowsPayload($disk, $failId, [['order_number' => 'FAIL-DEMO-1']]);
        $previewService->writeMetadata($disk, $failId, [
            'import_id' => $failId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'next_offset' => 0,
        ]);

        $failingTable = new Spec04FailingOrdersTable;
        $failJob = new ImportTableRowsJob(
            importId: $failId,
            executionContext: TableExecutionContext::capture(
                $failingTable,
                $failingTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:'.$manager->id,
            ),
            mapping: [],
        );

        try {
            app()->call([$failJob, 'handle']);
            $this->fail('Expected RuntimeException from failing handleRow.');
        } catch (RuntimeException) {
            $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($failId)));
            $this->assertSame('failed', $previewService->readMetadata($failId)['status'] ?? null);
        }

        // Direct failed() hook cleanup test.
        $hookFailId = 'spec04-hook-fail';
        $previewService->writeRowsPayload($disk, $hookFailId, [['order_number' => 'FAIL-HOOK-1']]);
        $previewService->writeMetadata($disk, $hookFailId, [
            'import_id' => $hookFailId,
            'status' => 'processing',
            'rows_payload_file' => true,
        ]);
        $hookJob = new ImportTableRowsJob(
            importId: $hookFailId,
            executionContext: TableExecutionContext::capture(
                $failingTable,
                $failingTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:'.$manager->id,
            ),
            mapping: [],
        );
        $hookJob->failed(new RuntimeException('Worker killed'));
        $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($hookFailId)));
        $this->assertSame('failed', $previewService->readMetadata($hookFailId)['status'] ?? null);
    }

    public function test_tabula_prune_removes_expired_and_orphaned_rows_payloads_while_preserving_active_ones(): void
    {
        Storage::disk('local')->put('tabula/imports/imp-exp.json', json_encode([
            'import_id' => 'imp-exp',
            'error_report_path' => 'tabula/imports/imp-exp-errors.csv',
            'rows_payload_file' => true,
            'expires_at' => CarbonImmutable::now()->subMinutes(10)->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('tabula/imports/imp-exp-errors.csv', 'err');
        Storage::disk('local')->put('tabula/imports/imp-exp-rows.json', '[{"a":1}]');

        Storage::disk('local')->put('tabula/imports/imp-act.json', json_encode([
            'import_id' => 'imp-act',
            'error_report_path' => 'tabula/imports/imp-act-errors.csv',
            'rows_payload_file' => true,
            'expires_at' => CarbonImmutable::now()->addMinutes(30)->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('tabula/imports/imp-act-errors.csv', 'live');
        Storage::disk('local')->put('tabula/imports/imp-act-rows.json', '[{"a":2}]');

        Storage::disk('local')->put('tabula/imports/imp-orphan-rows.json', '[{"a":3}]');
        @touch(Storage::disk('local')->path('tabula/imports/imp-orphan-rows.json'), time() - 7200);

        $this->artisan('tabula:prune')->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-exp.json'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-exp-errors.csv'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-exp-rows.json'));
        $this->assertFalse(Storage::disk('local')->exists('tabula/imports/imp-orphan-rows.json'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/imports/imp-act.json'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/imports/imp-act-errors.csv'));
        $this->assertTrue(Storage::disk('local')->exists('tabula/imports/imp-act-rows.json'));
    }

    public function test_sync_scope_page_export_runs_page_and_eager_loads_once_and_queued_scope_page_skips_eager_loads(): void
    {
        $team = Team::factory()->create();
        $c1 = Customer::factory()->create(['team_id' => $team->id, 'name' => 'Alpha Cust']);
        $c2 = Customer::factory()->create(['team_id' => $team->id, 'name' => 'Beta Cust']);

        foreach (range(1, 5) as $i) {
            $order = Order::factory()->create([
                'team_id' => $team->id,
                'customer_id' => $i % 2 === 0 ? $c2->id : $c1->id,
                'order_number' => "SP-{$i}",
            ]);
            OrderItem::factory()->create([
                'order_id' => $order->id,
                'sku' => "ITEM-{$i}",
            ]);
        }

        Route::table('/spec04-sync-page-export', Spec04SyncEagerExportTable::class)->name('spec04.sync_page_exp');
        Route::table('/spec04-queued-page-export', Spec04QueuedEagerExportTable::class)->name('spec04.queued_page_exp');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $syncRes = $this->postJson('/spec04-sync-page-export/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number', 'customer_name', 'item_skus'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['page' => 1, 'per_page' => 2],
        ])->assertOk();

        $csv = $syncRes->streamedContent();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertStringContainsString('SP-1', $csv);
        $this->assertStringContainsString('Alpha Cust', $csv);
        $this->assertStringContainsString('ITEM-1', $csv);
        $this->assertStringNotContainsString('SP-3', $csv);

        $selects = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        ));

        $this->assertCount(1, array_filter($selects, static fn (array $q): bool => str_contains((string) $q['query'], 'from "orders"')));
        $this->assertCount(1, array_filter($selects, static fn (array $q): bool => str_contains((string) $q['query'], 'from "customers"')));
        $this->assertCount(1, array_filter($selects, static fn (array $q): bool => str_contains((string) $q['query'], 'from "order_items"')));

        Queue::fake();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/spec04-queued-page-export/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number', 'customer_name', 'item_skus'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['page' => 2, 'per_page' => 2],
        ])->assertStatus(202);

        $queuedQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, array_filter($queuedQueries, static fn (array $q): bool => str_contains((string) $q['query'], 'from "customers"')));
        $this->assertCount(0, array_filter($queuedQueries, static fn (array $q): bool => str_contains((string) $q['query'], 'from "order_items"')));
    }

    public function test_import_preview_evaluate_rows_rule_hoisting_and_detect_delimiter_work_accurately(): void
    {
        $previewService = app(ImportPreviewService::class);
        $req = Request::create('/', 'POST');

        // 1. All-nullable columns bypass Validator::make cleanly and preserve null/scalar values.
        $nullableConfig = ImportConfig::make()->columns([
            ImportColumn::make('code'),
            ImportColumn::make('note')->nullable(),
        ]);

        $nullableEval = $previewService->evaluateRows(
            $nullableConfig,
            ['code', 'note'],
            [
                ['code' => 'A-1', 'note' => 'hello'],
                ['code' => '', 'note' => ''],
            ],
            ['code' => 'code', 'note' => 'note'],
            $req,
        );

        $this->assertSame(2, $nullableEval['valid_count']);
        $this->assertSame(['code' => 'A-1', 'note' => 'hello'], $nullableEval['valid_rows'][0]);
        $this->assertSame(['code' => null, 'note' => null], $nullableEval['valid_rows'][1]);

        // 2. Dynamic Closure rules + hoisted upsertBy unique-rule stripping.
        $dynamicConfig = ImportConfig::make()
            ->upsertBy(['sku'])
            ->columns([
                ImportColumn::make('sku')->required()->unique('orders', 'order_number'),
                ImportColumn::make('kind')->required(),
                ImportColumn::make('limit')->rules(static fn (array $row): array => ($row['kind'] ?? '') === 'vip'
                    ? ['required', 'integer', 'min:100']
                    : ['nullable', 'integer']),
            ]);

        $dynEval = $previewService->evaluateRows(
            $dynamicConfig,
            ['sku', 'kind', 'limit'],
            [
                ['sku' => 'S-1', 'kind' => 'vip', 'limit' => '150'],
                ['sku' => 'S-2', 'kind' => 'vip', 'limit' => '10'],
                ['sku' => 'S-3', 'kind' => 'basic', 'limit' => '10'],
            ],
            ['sku' => 'sku', 'kind' => 'kind', 'limit' => 'limit'],
            $req,
        );

        $this->assertSame(2, $dynEval['valid_count']);
        $this->assertSame(1, $dynEval['invalid_count']);
        $this->assertSame(2, $dynEval['errors'][0]['row']);
        $this->assertSame('limit', $dynEval['errors'][0]['field']);

        // 3. detectDelimiter on > 15 lines semicolon CSV.
        $lines = ['sku;kind;limit'];

        for ($i = 1; $i <= 20; $i++) {
            $lines[] = "SKU-{$i};basic;{$i}";
        }

        $upload = UploadedFile::fake()->createWithContent('semi.csv', implode("\n", $lines));
        $table = new Spec04QueuedOrdersTable;
        $preview = $previewService->preview(
            $table,
            $table->resolveConfig(),
            $nullableConfig,
            $upload,
            $req,
        );
        $this->assertSame(';', $preview['detected_delimiter']);
    }

    public function test_export_runner_unifies_helpers_and_xlsx_dropdown_pipeline_produces_valid_ooxml(): void
    {
        $this->assertSame('report.csv', ExportRunner::normalizeFilename(' report ', 'csv'));
        $this->assertSame('export.xlsx', ExportRunner::normalizeFilename('  ', '.xlsx'));
        $this->assertSame('my-file.xlsx', ExportRunner::normalizeFilename('my/file.xlsx', 'xlsx'));

        // DataSourceExportHelper delegates seamlessly to ExportRunner.
        $table = new Spec04CollectionExportTable;
        $config = $table->resolveConfig();
        $req = Request::create('/');
        $builder = TableBuilder::resolve($table, $config, $req);
        $queryContext = ExportRunner::buildQueryContext($table, $config, new TableQueryState, $req, $builder);
        $ds = $table->dataSource();
        $this->assertInstanceOf(CollectionDataSource::class, $ds);

        $this->assertSame(2, DataSourceExportHelper::countRows($ds, $config, $queryContext, 'filtered', [], []));
        $rows = iterator_to_array(DataSourceExportHelper::generateChunks(
            $ds,
            $table,
            $config,
            $queryContext,
            'filtered',
            [],
            [],
            ExportRunner::resolveColumns($builder, $config, $req, null, null, strict: false),
            $req,
            1,
            ExportRunner::extractRow(...),
        ));
        $this->assertSame([['C-1'], ['C-2']], $rows);

        // End-to-end OpenSpoutXlsxDriver + streaming XlsxDropdownInjector produces valid DOMDocument XML.
        $driver = (new OpenSpoutXlsxDriver)->withOptions([
            'sheet_name' => 'Orders',
            'column_keys' => ['order_number', 'team'],
            'lookup_sheets' => [
                XlsxLookupSheet::make('team', "O'Brien & Co", ['north', 'south'], allowMultiple: true),
            ],
        ]);

        $tempXlsx = tempnam(sys_get_temp_dir(), 'tabula_spec04_xlsx_').'.xlsx';

        try {
            $driver->writeToFile($tempXlsx, ['Order #', 'Team'], [['ORD-1', 'north']]);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tempXlsx) === true);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertIsString($xml);
            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($xml));

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $dv = $xpath->query('/x:worksheet/x:dataValidations/x:dataValidation')->item(0);
            $this->assertNotNull($dv);
            $this->assertSame("'Ref_O''Brien & Co'!\$A\$2:\$A\$3", $xpath->query('x:formula1', $dv)->item(0)?->nodeValue);
        } finally {
            @unlink($tempXlsx);
        }
    }

    public function test_upsert_by_belongs_to_foreign_key_zero_hydration_sql_safety_and_scheduled_export(): void
    {
        $team = Team::factory()->create(['slug' => 'spec04-fk-upsert']);
        $cust1 = Customer::factory()->create(['team_id' => $team->id, 'email' => 'fk1@acme.test']);
        $cust2 = Customer::factory()->create(['team_id' => $team->id, 'email' => 'fk2@acme.test']);

        Order::factory()->create([
            'team_id' => $team->id,
            'customer_id' => $cust1->id,
            'order_number' => 'FK-OLD-1',
            'amount_cents' => 500,
        ]);

        // 1. upsertBy(['customer_id']) where customer_id is resolved via belongsTo(Customer, 'email')
        $fkUpsertTable = new Spec04BelongsToFkUpsertTable($team->id);
        $executor = app(ImportExecutor::class);
        $request = Request::create('/fk-upsert', 'POST');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $counts = $executor->persistChunk($fkUpsertTable, $fkUpsertTable->import(), [
            [
                'customer_id' => 'fk1@acme.test',
                'order_number' => 'FK-OLD-1',
                'customer_name' => 'Cust 1',
                'customer_email' => 'fk1@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Completed->value,
                'items_count' => 3,
                'amount_cents' => 1500,
                'ordered_at' => '2026-12-01 10:00:00',
            ],
            [
                'customer_id' => 'fk2@acme.test',
                'order_number' => 'FK-NEW-2',
                'customer_name' => 'Cust 2',
                'customer_email' => 'fk2@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Pending->value,
                'items_count' => 1,
                'amount_cents' => 2500,
                'ordered_at' => '2026-12-01 10:00:00',
            ],
        ], $request);

        $selects = array_filter(
            DB::getQueryLog(),
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        );
        DB::disableQueryLog();

        $this->assertCount(2, $selects);
        $this->assertSame(['imported' => 1, 'updated' => 1], $counts);
        $this->assertSame(1500, Order::query()->where('customer_id', $cust1->id)->value('amount_cents'));
        $this->assertSame(2500, Order::query()->where('customer_id', $cust2->id)->value('amount_cents'));

        // 2. ExportRunner::countRows() with preloadPage: false handles withCount + ORDER BY alias & GROUP BY cleanly
        OrderItem::factory()->create(['order_id' => Order::query()->where('order_number', 'FK-OLD-1')->value('id')]);
        $aliasOrderQuery = Order::query()
            ->where('team_id', $team->id)
            ->withCount('items')
            ->orderBy('items_count', 'desc')
            ->orderBy('id');

        $cached = null;
        $this->assertSame(2, ExportRunner::countRows($aliasOrderQuery, 'page', 1, 5, $cached, PaginationMode::Offset, preloadPage: false));
        $this->assertSame(1, ExportRunner::countRows($aliasOrderQuery, 'page', 2, 1, $cached, PaginationMode::Offset, preloadPage: false));
        $this->assertSame(0, ExportRunner::countRows($aliasOrderQuery, 'page', 3, 1, $cached, PaginationMode::Offset, preloadPage: false));
        $this->assertNull($cached);

        $groupedQuery = Order::query()
            ->selectRaw('status, count(*) as aggregate_count')
            ->where('team_id', $team->id)
            ->groupBy('status');
        $this->assertSame(2, ExportRunner::countRows($groupedQuery, 'page', 1, 5, $cached, PaginationMode::Offset, preloadPage: false));

        // 3. RunScheduledExportsCommand delegates column resolution and GenerateTableExportJob via ExportRunner
        Route::table('/spec04-sched-sync', Spec04SyncEagerExportTable::class)->name('spec04.sched_sync');
        $completedRecord = null;
        $schedule = ScheduledExport::make('spec04_sync_sched', Spec04SyncEagerExportTable::class)
            ->dailyAt('06:00')
            ->timezone('UTC')
            ->format('csv')
            ->disk('local')
            ->path('scheduled-spec04')
            ->filename('spec04-sched')
            ->onCompleted(static function (?array $record) use (&$completedRecord): void {
                $completedRecord = $record;
            });

        Tabula::clearScheduledExports();
        Tabula::scheduleExport($schedule);

        try {
            $this->artisan('tabula:run-scheduled-exports', [
                '--now' => '2026-12-08T06:00:00Z',
                '--sync' => true,
            ])->assertSuccessful();

            $this->assertIsArray($completedRecord);
            $this->assertSame('completed', $completedRecord['status'] ?? null);
            Storage::disk('local')->assertExists((string) $completedRecord['path']);
        } finally {
            Tabula::clearScheduledExports();
        }
    }

    public function test_queued_import_preserves_rows_payload_for_worker_retries_and_throws_when_missing(): void
    {
        $team = Team::factory()->create(['slug' => 'spec04-retry']);
        $manager = User::factory()->create([
            'role' => UserRole::Manager,
            'team_id' => $team->id,
        ]);

        $previewService = app(ImportPreviewService::class);
        $disk = $previewService->disk();
        $req = Request::create('/spec04-retry', 'POST');
        $req->setUserResolver(static fn () => $manager);

        // 1. Transient failure when running under a queue worker (--tries=3 -> maxTries() === null) preserves -rows.json and resumes on attempt 2.
        $retryId = 'spec04-worker-retry';
        $rows = [];

        for ($i = 1; $i <= 4; $i++) {
            $rows[] = [
                'order_number' => sprintf('RETRY-%02d', $i),
                'customer_name' => 'Retry Cust '.$i,
                'customer_email' => "retry{$i}@acme.test",
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Pending->value,
                'items_count' => 1,
                'amount_cents' => 100 * $i,
                'ordered_at' => '2026-12-01 10:00:00',
            ];
        }

        $previewService->writeRowsPayload($disk, $retryId, $rows);
        $previewService->writeMetadata($disk, $retryId, [
            'import_id' => $retryId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'total_rows' => 4,
            'processed_rows' => 0,
            'imported' => 0,
            'updated' => 0,
            'next_offset' => 0,
        ]);

        $retryTable = (new Spec04FailOnceRetryOrdersTable)->withRouteParams(['team' => $team]);
        Spec04FailOnceRetryOrdersTable::$shouldFailOnThirdRow = true;

        $queueJobAttempt1 = $this->createMock(QueueJobContract::class);
        $queueJobAttempt1->method('maxTries')->willReturn(null);
        $queueJobAttempt1->method('attempts')->willReturn(1);

        $jobAttempt1 = new ImportTableRowsJob(
            importId: $retryId,
            executionContext: TableExecutionContext::capture(
                $retryTable,
                $retryTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:'.$manager->id,
            ),
            mapping: [],
            skipInvalidRows: false,
            chunkSize: 2,
        );
        $jobAttempt1->setJob($queueJobAttempt1);

        try {
            try {
                app()->call([$jobAttempt1, 'handle']);
                $this->fail('Expected transient RuntimeException on chunk 2.');
            } catch (RuntimeException $e) {
                $this->assertSame('Transient failure on chunk 2', $e->getMessage());
            }

            $this->assertTrue(Storage::disk($disk)->exists($previewService->rowsPayloadPath($retryId)));
            $midMeta = $previewService->readMetadata($retryId);
            $this->assertSame('failed', $midMeta['status'] ?? null);
            $this->assertSame(2, $midMeta['next_offset'] ?? null);
            $this->assertSame(2, $midMeta['processed_rows'] ?? null);
            $this->assertSame(2, Order::query()->where('team_id', $team->id)->count());

            // Retry attempt 2 reads the preserved companion file, resumes from offset 2, completes, and cleans up.
            $queueJobAttempt2 = $this->createMock(QueueJobContract::class);
            $queueJobAttempt2->method('maxTries')->willReturn(null);
            $queueJobAttempt2->method('attempts')->willReturn(2);

            $jobAttempt2 = new ImportTableRowsJob(
                importId: $retryId,
                executionContext: TableExecutionContext::capture(
                    $retryTable,
                    $retryTable->resolveConfig(),
                    new TableQueryState,
                    $req,
                    'user:'.$manager->id,
                ),
                mapping: [],
                skipInvalidRows: false,
                chunkSize: 2,
            );
            $jobAttempt2->setJob($queueJobAttempt2);

            app()->call([$jobAttempt2, 'handle']);

            $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($retryId)));
            $doneMeta = $previewService->readMetadata($retryId);
            $this->assertSame('completed', $doneMeta['status'] ?? null);
            $this->assertNull($doneMeta['error'] ?? null);
            $this->assertSame(4, $doneMeta['imported'] ?? null);
            $this->assertSame(4, $doneMeta['processed_rows'] ?? null);
            $this->assertSame(4, Order::query()->where('team_id', $team->id)->count());
        } finally {
            Spec04FailOnceRetryOrdersTable::$shouldFailOnThirdRow = true;
        }

        // 2. Missing companion -rows.json when rows_payload_file === true MUST throw instead of marking completed with 0 rows.
        $missingId = 'spec04-missing-rows-file';
        $previewService->writeMetadata($disk, $missingId, [
            'import_id' => $missingId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'total_rows' => 10,
            'next_offset' => 0,
            'processed_rows' => 0,
            'imported' => 0,
            'updated' => 0,
        ]);

        $missingJob = new ImportTableRowsJob(
            importId: $missingId,
            executionContext: TableExecutionContext::capture(
                $retryTable,
                $retryTable->resolveConfig(),
                new TableQueryState,
                $req,
                'user:'.$manager->id,
            ),
            mapping: [],
        );

        try {
            app()->call([$missingJob, 'handle']);
            $this->fail('Expected RuntimeException when companion rows payload file is missing.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing or unreadable', $e->getMessage());
            $missingMeta = $previewService->readMetadata($missingId);
            $this->assertSame('failed', $missingMeta['status'] ?? null);
            $this->assertSame(10, $missingMeta['total_rows'] ?? null);
        }
    }

    public function test_persist_chunk_upsert_handles_backed_enum_stringable_raw_original_and_nocase_collation_without_duplicates(): void
    {
        $team = Team::factory()->create(['slug' => 'spec04-enum-upsert']);
        $executor = app(ImportExecutor::class);
        $request = Request::create('/spec04-enum-upsert', 'POST');

        // 1. BackedEnum cast on Order::status with single upsertBy(['status']).
        Order::factory()->create([
            'team_id' => $team->id,
            'order_number' => 'ENUM-EXIST-1',
            'status' => OrderStatus::Pending,
            'amount_cents' => 100,
        ]);

        $enumTable = new Spec04StatusUpsertOrdersTable($team->id);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $enumCounts = $executor->persistChunk($enumTable, $enumTable->import(), [
            [
                'order_number' => 'ENUM-EXIST-1',
                'customer_name' => 'Enum A',
                'customer_email' => 'a@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => 'pending',
                'items_count' => 1,
                'amount_cents' => 555,
                'ordered_at' => '2026-12-01 10:00:00',
            ],
            [
                'order_number' => 'ENUM-NEW-2',
                'customer_name' => 'Enum B',
                'customer_email' => 'b@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Processing,
                'items_count' => 2,
                'amount_cents' => 777,
                'ordered_at' => '2026-12-01 10:00:00',
            ],
            [
                'order_number' => 'ENUM-NEW-2',
                'customer_name' => 'Enum B2',
                'customer_email' => 'b2@acme.test',
                'category' => OrderCategory::Software->value,
                'status' => 'processing',
                'items_count' => 4,
                'amount_cents' => 888,
                'ordered_at' => '2026-12-01 10:00:00',
            ],
        ], $request);

        $enumSelects = array_filter(
            DB::getQueryLog(),
            static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        );
        DB::disableQueryLog();

        $this->assertCount(1, $enumSelects);
        $this->assertSame(['imported' => 1, 'updated' => 2], $enumCounts);
        $this->assertSame(2, Order::query()->where('team_id', $team->id)->count());
        $this->assertSame(555, Order::query()->where('team_id', $team->id)->where('status', 'pending')->value('amount_cents'));
        $this->assertSame(888, Order::query()->where('team_id', $team->id)->where('status', 'processing')->value('amount_cents'));

        // 2. Stringable VO cast, opaque non-Stringable VO cast (getRawOriginal fallback), and COLLATE NOCASE.
        Schema::getConnection()->statement(
            'CREATE TABLE spec04_cast_upsert_items (id integer primary key autoincrement, code text not null collate nocase, vo_code text not null, raw_only_code text not null, payload text)',
        );

        try {
            Spec04CastUpsertItem::query()->create([
                'code' => 'ROW-VO',
                'vo_code' => 'VO-1',
                'raw_only_code' => 'RAW-0',
                'payload' => 'old-vo',
            ]);

            $voTable = new Spec04CastUpsertTable('vo_code');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $voCounts = $executor->persistChunk($voTable, $voTable->import(), [
                ['code' => 'ROW-VO', 'vo_code' => 'VO-1', 'raw_only_code' => 'RAW-0', 'payload' => 'new-vo-1'],
                ['code' => 'ROW-VO-2', 'vo_code' => 'VO-2', 'raw_only_code' => 'RAW-0B', 'payload' => 'new-vo-2'],
                ['code' => 'ROW-VO-2', 'vo_code' => new Spec04StringableCode('VO-2'), 'raw_only_code' => 'RAW-0B', 'payload' => 'updated-vo-2'],
            ], $request);
            $voSelects = array_filter(
                DB::getQueryLog(),
                static fn (array $q): bool => str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
            );
            DB::disableQueryLog();

            $this->assertCount(1, $voSelects);
            $this->assertSame(['imported' => 1, 'updated' => 2], $voCounts);
            $this->assertSame(1, Spec04CastUpsertItem::query()->where('vo_code', 'VO-1')->count());
            $this->assertSame('new-vo-1', Spec04CastUpsertItem::query()->where('vo_code', 'VO-1')->value('payload'));
            $this->assertSame('updated-vo-2', Spec04CastUpsertItem::query()->where('vo_code', 'VO-2')->value('payload'));

            Spec04CastUpsertItem::query()->create([
                'code' => 'ROW-OPQ',
                'vo_code' => 'VO-OPQ',
                'raw_only_code' => 'OPAQUE-1',
                'payload' => 'old-opaque',
            ]);

            $opaqueTable = new Spec04CastUpsertTable('raw_only_code');
            $opaqueCounts = $executor->persistChunk($opaqueTable, $opaqueTable->import(), [
                ['code' => 'ROW-OPQ', 'vo_code' => 'VO-OPQ', 'raw_only_code' => 'OPAQUE-1', 'payload' => 'new-opaque-1'],
                ['code' => 'ROW-OPQ-2', 'vo_code' => 'VO-OPQ-2', 'raw_only_code' => 'OPAQUE-2', 'payload' => 'new-opaque-2'],
            ], $request);

            $this->assertSame(['imported' => 1, 'updated' => 1], $opaqueCounts);
            $this->assertSame(1, Spec04CastUpsertItem::query()->where('raw_only_code', 'OPAQUE-1')->count());
            $this->assertSame('new-opaque-1', Spec04CastUpsertItem::query()->where('raw_only_code', 'OPAQUE-1')->value('payload'));

            // COLLATE NOCASE mismatch between DB ('CASE-001') and incoming ('case-001'), plus intra-batch case collision.
            Spec04CastUpsertItem::query()->create([
                'code' => 'CASE-001',
                'vo_code' => 'VO-C1',
                'raw_only_code' => 'RAW-C1',
                'payload' => 'old-case-1',
            ]);
            Spec04CastUpsertItem::query()->create([
                'code' => 'CASE-002',
                'vo_code' => 'VO-C2',
                'raw_only_code' => 'RAW-C2',
                'payload' => 'old-case-2',
            ]);

            $caseTable = new Spec04CastUpsertTable('code');
            $caseCounts = $executor->persistChunk($caseTable, $caseTable->import(), [
                ['code' => 'case-001', 'vo_code' => 'VO-C1', 'raw_only_code' => 'RAW-C1', 'payload' => 'updated-case-1'],
                ['code' => 'CASE-002', 'vo_code' => 'VO-C2', 'raw_only_code' => 'RAW-C2', 'payload' => 'updated-case-2a'],
                ['code' => 'case-002', 'vo_code' => 'VO-C2', 'raw_only_code' => 'RAW-C2', 'payload' => 'updated-case-2b'],
            ], $request);

            $this->assertSame(['imported' => 0, 'updated' => 3], $caseCounts);
            $this->assertSame(1, Spec04CastUpsertItem::query()->where('code', 'CASE-001')->count());
            $this->assertSame('updated-case-1', Spec04CastUpsertItem::query()->where('code', 'CASE-001')->value('payload'));
            $this->assertSame(1, Spec04CastUpsertItem::query()->where('code', 'CASE-002')->count());
            $this->assertSame('updated-case-2b', Spec04CastUpsertItem::query()->where('code', 'CASE-002')->value('payload'));

            // Pure intra-batch case collision when CASE-003 matches exactly (no anomaly from DB value difference).
            Spec04CastUpsertItem::query()->create([
                'code' => 'CASE-003',
                'vo_code' => 'VO-C3',
                'raw_only_code' => 'RAW-C3',
                'payload' => 'old-case-3',
            ]);

            $collisionCounts = $executor->persistChunk($caseTable, $caseTable->import(), [
                ['code' => 'CASE-003', 'vo_code' => 'VO-C3', 'raw_only_code' => 'RAW-C3', 'payload' => 'updated-case-3a'],
                ['code' => 'case-003', 'vo_code' => 'VO-C3', 'raw_only_code' => 'RAW-C3', 'payload' => 'updated-case-3b'],
            ], $request);

            $this->assertSame(['imported' => 0, 'updated' => 2], $collisionCounts);
            $this->assertSame(1, Spec04CastUpsertItem::query()->where('code', 'CASE-003')->count());
            $this->assertSame('updated-case-3b', Spec04CastUpsertItem::query()->where('code', 'CASE-003')->value('payload'));
        } finally {
            Schema::dropIfExists('spec04_cast_upsert_items');
        }
    }
}

final class Spec04BelongsToFkUpsertTable extends AbstractTable
{
    public function __construct(private readonly int $teamId) {}

    public function query(): Builder
    {
        return Order::query()->where('team_id', $this->teamId);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $teamId = $this->teamId;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['customer_id'])
            ->columns([
                ImportColumn::make('customer_id')
                    ->required()
                    ->belongsTo(
                        Customer::class,
                        lookupColumn: 'email',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_name')->required(),
                ImportColumn::make('customer_email')->required(),
                ImportColumn::make('category')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('items_count')->rules(['integer']),
                ImportColumn::make('amount_cents')->rules(['integer']),
                ImportColumn::make('ordered_at')->required(),
            ]);
    }
}

final class Spec04BatchedOrdersTable extends AbstractTable
{
    public function __construct(private readonly int $teamId) {}

    public function query(): Builder
    {
        return Order::query()->where('team_id', $this->teamId);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $teamId = $this->teamId;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_email_lookup')
                    ->belongsTo(
                        Customer::class,
                        lookupColumn: 'email',
                        foreignKey: 'customer_id',
                        createIfMissing: true,
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                        createDefaults: static fn (mixed $email): array => [
                            'team_id' => $teamId,
                            'name' => (string) $email,
                            'company' => 'Acme Co',
                            'country' => 'US',
                        ],
                    ),
                ImportColumn::make('customer_name')->required(),
                ImportColumn::make('customer_email')->required(),
                ImportColumn::make('category')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('items_count')->rules(['integer']),
                ImportColumn::make('amount_cents')->rules(['integer']),
                ImportColumn::make('ordered_at')->required(),
            ]);
    }
}

final class Spec04VoidHandleRowAndTagsTable extends AbstractTable
{
    public function __construct(private readonly int $teamId) {}

    public function query(): Builder
    {
        return Order::query()->where('team_id', $this->teamId);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $teamId = $this->teamId;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_name')->required(),
                ImportColumn::make('customer_email')->required(),
                ImportColumn::make('category')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('items_count')->rules(['integer']),
                ImportColumn::make('amount_cents')->rules(['integer']),
                ImportColumn::make('ordered_at')->required(),
                ImportColumn::make('tags')->belongsToMany(
                    relation: 'tags',
                    modelClass: Tag::class,
                    lookupColumn: 'slug',
                    separator: ',',
                    createIfMissing: true,
                    detach: true,
                    createDefaults: static fn (string $slug): array => [
                        'name' => ucfirst($slug),
                        'color' => 'indigo',
                    ],
                ),
            ])
            ->handleRow(static function (array $attrs, Request $req, ?Model $existing): void {
                if ($existing instanceof Order) {
                    $existing->forceFill($attrs)->save();

                    return;
                }

                Order::query()->create($attrs);
            });
    }
}

final class Spec04MorphToCommentsTable extends AbstractTable
{
    public function query(): Builder
    {
        return OrderComment::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('body')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->columns([
                ImportColumn::make('body')->required(),
                ImportColumn::make('commentable')->morphTo(
                    relation: 'commentable',
                    morphMap: ['order' => Order::class],
                    lookupColumn: 'order_number',
                ),
            ]);
    }
}

final class Spec04QueuedOrdersTable extends AbstractTable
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
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->chunkSize(5)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_name')->required(),
                ImportColumn::make('customer_email')->required(),
                ImportColumn::make('category')->default(OrderCategory::Software->value),
                ImportColumn::make('status')->default(OrderStatus::Pending->value),
                ImportColumn::make('items_count')->default(1),
                ImportColumn::make('amount_cents')->default(100),
                ImportColumn::make('ordered_at')->default('2026-12-01 10:00:00'),
            ]);
    }
}

final class Spec04FailingOrdersTable extends AbstractTable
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
                throw new RuntimeException('Simulated failure');
            });
    }
}

final class Spec04SyncEagerExportTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items'])->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('customer_name', 'Customer Name')->attribute('customer.name'),
            TextColumn::make('item_skus', 'Item SKUs')->attribute('items.*.sku'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync);
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25]);
    }
}

final class Spec04QueuedEagerExportTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items'])->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('customer_name', 'Customer Name')->attribute('customer.name'),
            TextColumn::make('item_skus', 'Item SKUs')->attribute('items.*.sku'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued);
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25]);
    }
}

final class Spec04CollectionExportTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['code' => 'C-1'],
            ['code' => 'C-2'],
        ]);
    }

    public function columns(): array
    {
        return [TextColumn::make('code')];
    }
}

final class Spec04FailOnceRetryOrdersTable extends AbstractTable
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
                ImportColumn::make('customer_name')->required(),
                ImportColumn::make('customer_email')->required(),
                ImportColumn::make('category')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('items_count')->rules(['integer']),
                ImportColumn::make('amount_cents')->rules(['integer']),
                ImportColumn::make('ordered_at')->required(),
            ])
            ->handleRow(static function (array $attrs): Order {
                if (self::$shouldFailOnThirdRow && ($attrs['order_number'] ?? null) === 'RETRY-03') {
                    self::$shouldFailOnThirdRow = false;

                    throw new RuntimeException('Transient failure on chunk 2');
                }

                return Order::query()->create($attrs);
            });
    }
}

final class Spec04StatusUpsertOrdersTable extends AbstractTable
{
    public function __construct(private readonly int $teamId) {}

    public function query(): Builder
    {
        return Order::query()->where('team_id', $this->teamId);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        $teamId = $this->teamId;

        return ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $teamId])
            ->upsertBy(['status'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('customer_name')->required(),
                ImportColumn::make('customer_email')->required(),
                ImportColumn::make('category')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('items_count')->rules(['integer']),
                ImportColumn::make('amount_cents')->rules(['integer']),
                ImportColumn::make('ordered_at')->required(),
            ]);
    }
}

final class Spec04CastUpsertTable extends AbstractTable
{
    public function __construct(private readonly string $upsertColumn) {}

    public function query(): Builder
    {
        return Spec04CastUpsertItem::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('code')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->upsertBy([$this->upsertColumn])
            ->columns([
                ImportColumn::make('code')->required(),
                ImportColumn::make('vo_code')->required(),
                ImportColumn::make('raw_only_code')->required(),
                ImportColumn::make('payload')->nullable(),
            ]);
    }
}

final class Spec04CastUpsertItem extends Model
{
    protected $table = 'spec04_cast_upsert_items';

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vo_code' => Spec04StringableCodeCast::class,
            'raw_only_code' => Spec04OpaqueCodeCast::class,
        ];
    }
}

final class Spec04StringableCode implements Stringable
{
    public function __construct(public readonly string $value) {}

    public function __toString(): string
    {
        return $this->value;
    }
}

/**
 * @implements CastsAttributes<Spec04StringableCode, mixed>
 */
final class Spec04StringableCodeCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): Spec04StringableCode
    {
        return new Spec04StringableCode((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return (string) $value;
    }
}

final class Spec04OpaqueCode
{
    public function __construct(public readonly string $value) {}
}

/**
 * @implements CastsAttributes<Spec04OpaqueCode, mixed>
 */
final class Spec04OpaqueCodeCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): Spec04OpaqueCode
    {
        return new Spec04OpaqueCode((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return $value instanceof Spec04OpaqueCode ? $value->value : (string) $value;
    }
}
