<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\HeaderAction;
use Tabula\Actions\RowAction;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\ScheduledExport;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\PresetView;

final class M6ExtensionsHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        Storage::fake('exports_disk');
        Tabula::clearScheduledExports();
        config()->set('tabula.routing.export_throttle', null);
    }

    protected function tearDown(): void
    {
        Tabula::clearScheduledExports();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_clipboard_copy_capability_defaults_false_and_turns_true_when_enabled(): void
    {
        Order::create(['order_number' => 'CLIP-1', 'status' => 'paid', 'amount_cents' => 1000]);

        Route::table('/m6-default', M6DefaultOrdersTable::class)->name('m6.default');
        Route::table('/m6-clip', M6ClipboardOrdersTable::class)->name('m6.clip');

        $this->getJson('/m6-default')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.clipboard_copy', false)
            ->assertJsonPath('schema.capabilities.public_embed', false);

        $this->getJson('/m6-clip')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.clipboard_copy', true);
    }

    public function test_public_embed_verifies_signed_urls_enforces_read_only_and_strips_sensitive_columns_and_actions(): void
    {
        $order = Order::create([
            'order_number' => 'EMB-100',
            'status' => 'paid',
            'amount_cents' => 25000,
            'notes' => 'Partner Safe',
            'internal_secret' => 'SECRET-9999',
        ]);

        Route::table('/m6-default-disabled', M6DefaultOrdersTable::class)->name('m6.disabled');
        Route::table('/m6-embed-orders', M6PublicEmbedOrdersTable::class)->name('m6.embed');

        // 1. Disabled publicEmbed fails cleanly
        $this->getJson('/m6-default-disabled/embed')->assertNotFound();

        $threwDisabled = false;

        try {
            M6DefaultOrdersTable::signedEmbedUrl();
        } catch (AuthorizationException) {
            $threwDisabled = true;
        }
        $this->assertTrue($threwDisabled);

        // 2. Guest cannot access main interactive endpoint (403), nor unsigned/tampered embed URLs (403)
        $this->getJson('/m6-embed-orders')->assertForbidden();
        $this->getJson('/m6-embed-orders/embed')->assertForbidden();

        // Mint valid relative signed URL while shareable snapshot captures filters
        $snapshotId = (string) Str::ulid();
        $embedTable = new M6PublicEmbedOrdersTable;
        $this->app->make(SnapshotManager::class)->store()->put(
            id: $snapshotId,
            tableName: $embedTable->name(),
            ownerType: null,
            ownerId: null,
            tenantScope: null,
            state: ['filters' => ['status' => 'paid']],
            expiresAt: CarbonImmutable::now()->addMinutes(30),
        );

        $signedUrl = M6PublicEmbedOrdersTable::signedEmbedUrl(
            ttlMinutes: 15,
            snapshotId: $snapshotId,
        );

        // Tampered URL returns 403
        $this->getJson($signedUrl.'&extra=tampered')->assertForbidden();

        // Expired signature returns 403
        CarbonImmutable::setTestNow('2026-12-01 10:00:00');
        $shortUrl = M6PublicEmbedOrdersTable::signedEmbedUrl(ttlMinutes: 5);
        CarbonImmutable::setTestNow('2026-12-01 10:06:00');
        $this->getJson($shortUrl)->assertForbidden();
        CarbonImmutable::setTestNow();

        // Valid signed URL returns 200 read-only embed payload strictly stripped
        $embedRes = $this->getJson($signedUrl)->assertOk();
        $data = $embedRes->json();

        // Endpoints strictly read-only
        $this->assertNull($data['endpoints']['set']);
        $this->assertNull($data['endpoints']['action']);
        $this->assertNull($data['endpoints']['export']);
        $this->assertNull($data['endpoints']['import']);
        $this->assertNull($data['endpoints']['filter_options']);
        $this->assertNull($data['endpoints']['row_details']);
        $this->assertNull($data['endpoints']['scoped']);

        // Mutation schema structures stripped
        $this->assertSame([], $data['schema']['row_actions']);
        $this->assertSame([], $data['schema']['bulk_actions']);
        $this->assertSame([], $data['schema']['header_actions']);
        $this->assertNull($data['schema']['quick_create']);
        $this->assertNull($data['schema']['exports']);
        $this->assertNull($data['schema']['imports']);
        $this->assertNull($data['schema']['locking']);
        $this->assertTrue($data['schema']['capabilities']['embed_read_only']);
        $this->assertFalse($data['schema']['capabilities']['exports']);
        $this->assertFalse($data['schema']['capabilities']['imports']);
        $this->assertFalse($data['schema']['capabilities']['batch_cell_editing']);
        $this->assertFalse($data['schema']['capabilities']['component_interactions']);
        $this->assertFalse($data['schema']['capabilities']['reorderable']);

        // MaskedTextCell sensitive column completely stripped from schema & rows
        $schemaColKeys = array_column($data['schema']['columns'], 'key');
        $this->assertContains('order_number', $schemaColKeys);
        $this->assertNotContains('internal_secret', $schemaColKeys);

        $row = $data['data'][0];
        $this->assertArrayNotHasKey('internal_secret', $row['cells']);
        $this->assertArrayNotHasKey('internal_secret', $row['_interactions']);
        $this->assertSame([], $row['_actions']);
        $this->assertSame([], $row['_bulk_actions']);
        $this->assertSame([], $row['_interactions']);
        $this->assertFalse($row['_selectable']);
        $this->assertNull($row['_locked_by']);
        $this->assertNull($row['_version']);
        $this->assertSame('EMB-100', $row['cells']['order_number']);
        $this->assertStringNotContainsString('SECRET-9999', json_encode($data));

        // Attempt to sort by stripped sensitive column fails 422
        $badSortUrl = M6PublicEmbedOrdersTable::signedEmbedUrl(params: ['sort' => 'internal_secret']);
        $this->getJson($badSortUrl)->assertUnprocessable();
        unset($order);
    }

    public function test_public_embed_completely_strips_dynamic_details_view_modes_groups_charts_and_blocks_sensitive_queries(): void
    {
        $order = Order::create([
            'order_number' => 'EMB-200',
            'status' => 'paid',
            'amount_cents' => 15000,
            'notes' => 'Visible Partner Note',
            'internal_secret' => 'TOP-SECRET-XYZ',
            'metadata' => ['secret_code' => 'JSON-SECRET-777', 'tier' => 'gold'],
        ]);

        Route::table('/m6-hardened-embed', M6HardenedEmbedOrdersTable::class)->name('m6.hardened_embed');
        Route::table('/m6-hardened-qb-embed', M6HardenedQueryBuilderEmbedTable::class)->name('m6.hardened_qb_embed');
        Route::table('/m6-hardened-col-embed', M6HardenedCollectionEmbedTable::class)->name('m6.hardened_col_embed');

        $signedUrl = M6HardenedEmbedOrdersTable::signedEmbedUrl(params: [
            'group_by' => 'status',
            'include_charts' => '1',
            'highlight' => 'fake_token',
        ]);

        $res = $this->getJson($signedUrl)->assertOk();
        $data = $res->json();

        // endpoints.get must point to the read-only signed embed URL
        $this->assertSame(url($signedUrl), $data['endpoints']['get']);
        $this->assertNull($data['endpoints']['page']);
        $this->assertNull($data['endpoints']['set']);
        $this->assertNull($data['endpoints']['row_details']);

        // dynamic stripping
        $this->assertSame([], $data['dynamic']['views']);
        $this->assertNull($data['dynamic']['client_storage_scope']);
        $this->assertNull($data['dynamic']['deep_link']);
        $this->assertArrayNotHasKey('saved_views', $data['dynamic']);
        $this->assertNotContains('internal_secret', $data['dynamic']['preferences']['columns']['visible']);
        $this->assertNotContains('internal_secret', $data['dynamic']['preferences']['columns']['order']);

        // ExpandableRow eager detail and capabilities stripped
        $this->assertFalse($data['schema']['capabilities']['row_expanding']);
        $row = $data['data'][0];
        $this->assertFalse($row['_expandable']);
        $this->assertArrayNotHasKey('detail', $row['_component_props']['_row'] ?? []);

        // View modes can_move / can_reschedule forced false
        $modesByKey = [];
        foreach ($data['schema']['view_modes'] as $mode) {
            $modesByKey[$mode['key']] = $mode;
        }
        $this->assertFalse($modesByKey['kanban']['props']['can_move']);
        $this->assertFalse($modesByKey['calendar']['props']['can_reschedule']);

        // Sensitive summaries, groups[*].summaries, groups[*].subtotals, and charts scrubbed
        $this->assertArrayNotHasKey('internal_secret', $data['summaries'] ?? []);
        $this->assertArrayHasKey('amount_cents', $data['summaries']);
        $this->assertNotEmpty($data['groups']);
        $this->assertArrayNotHasKey('internal_secret', $data['groups'][0]['summaries']);
        $this->assertArrayNotHasKey('internal_secret', $data['groups'][0]['subtotals']);
        $this->assertArrayHasKey('amount_cents', $data['groups'][0]['subtotals']);
        $this->assertArrayHasKey('safe_status', $data['charts']);
        $this->assertArrayNotHasKey('secret_chart', $data['charts']);
        $this->assertArrayNotHasKey('secret_agg_chart', $data['charts']);

        // Schema group_by_options and filters (including QueryBuilderFilter meta.fields) scrubbed
        $groupOptionKeys = array_column($data['schema']['group_by_options'], 'key');
        $this->assertSame(['status'], $groupOptionKeys);

        $filterKeys = array_column($data['schema']['filters'], 'key');
        $this->assertContains('status', $filterKeys);
        $this->assertContains('rules', $filterKeys);
        $this->assertNotContains('secret_filter', $filterKeys);

        $rulesFilter = collect($data['schema']['filters'])->firstWhere('key', 'rules');
        $ruleFieldKeys = array_column($rulesFilter['meta']['fields'], 'key');
        $this->assertSame(['status'], $ruleFieldKeys);
        $this->assertStringNotContainsString('TOP-SECRET-XYZ', json_encode($data));
        $this->assertStringNotContainsString('JSON-SECRET-777', json_encode($data));

        // 422 rejections for sensitive group_by, filters, QueryBuilderFilter rules, and tabs
        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['group_by' => 'secret_group']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['group_by']);

        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['filters' => ['secret_filter' => 'TOP-SECRET-XYZ']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filters.secret_filter']);

        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: [
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'secret_rule', 'operator' => 'equals', 'value' => 'TOP-SECRET-XYZ'],
                    ],
                ],
            ],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['filters.rules']);

        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['tab' => 'secret_tab']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tab']);

        // Search cannot probe stripped MaskedTextCell columns across Eloquent, QueryBuilderDataSource, or CollectionDataSource
        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['search' => 'TOP-SECRET-XYZ']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['search' => 'JSON-SECRET-777']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['search' => 'internal_secret:TOP-SECRET-XYZ']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedEmbedOrdersTable::signedEmbedUrl(params: ['search' => 'EMB-200']))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson(M6HardenedQueryBuilderEmbedTable::signedEmbedUrl(params: ['search' => 'TOP-SECRET-XYZ']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedQueryBuilderEmbedTable::signedEmbedUrl(params: ['search' => 'JSON-SECRET-777']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedQueryBuilderEmbedTable::signedEmbedUrl(params: ['search' => 'EMB-200']))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson(M6HardenedCollectionEmbedTable::signedEmbedUrl(params: ['search' => 'TOP-SECRET-XYZ']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedCollectionEmbedTable::signedEmbedUrl(params: ['search' => 'JSON-SECRET-777']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson(M6HardenedCollectionEmbedTable::signedEmbedUrl(params: ['search' => 'EMB-200']))
            ->assertOk()
            ->assertJsonCount(1, 'data');
        unset($order);
    }

    public function test_query_response_caching_varies_by_user_or_shares_and_auto_flushes_on_all_mutations(): void
    {
        $order = Order::create(['order_number' => 'CACHE-1', 'status' => 'pending', 'amount_cents' => 1000, 'notes' => 'initial']);
        Route::table('/m6-cached-user', M6CachedVaryByUserOrdersTable::class)->name('m6.cached.user');
        Route::table('/m6-cached-shared', M6CachedSharedOrdersTable::class)->name('m6.cached.shared');

        $alice = new GenericUser(['id' => 101, 'name' => 'Alice']);
        $bob = new GenericUser(['id' => 202, 'name' => 'Bob']);

        // 1. First GET populates cache (executes SQL queries)
        $this->actingAs($alice);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $first = $this->getJson('/m6-cached-user')->assertOk();
        $first->assertJsonPath('data.0.cells.notes', 'initial');
        $firstKey = (string) $first->json('data.0._key');
        $firstQueryCount = count(DB::getQueryLog());
        $this->assertGreaterThan(0, $firstQueryCount);

        // Second GET by same user hits cache -> 0 DB queries!
        DB::flushQueryLog();
        $second = $this->getJson('/m6-cached-user')->assertOk();
        $second->assertJsonPath('data.0.cells.notes', 'initial');
        $this->assertCount(0, DB::getQueryLog());

        // Different user when varyByUser: true misses Alice's entry & populates Bob's entry
        $this->actingAs($bob);
        DB::flushQueryLog();
        $bobRes = $this->getJson('/m6-cached-user')->assertOk();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));

        // Update DB directly behind cache to prove cache serves stale until flushed or bypassed
        DB::table('orders')->where('id', $order->id)->update(['notes' => 'behind-cache']);

        $this->actingAs($alice);
        $this->getJson('/m6-cached-user')->assertOk()->assertJsonPath('data.0.cells.notes', 'initial');

        // X-Tabula-Fresh: 1 bypasses & refreshes cache (pass per-request header so defaultHeaders stays clean)
        $this->getJson('/m6-cached-user', ['X-Tabula-Fresh' => '1'])
            ->assertOk()
            ->assertJsonPath('data.0.cells.notes', 'behind-cache');

        // Manual static flushCache() invalidates cache
        DB::table('orders')->where('id', $order->id)->update(['notes' => 'after-manual-flush']);
        M6CachedVaryByUserOrdersTable::flushCache();
        $this->getJson('/m6-cached-user')->assertOk()->assertJsonPath('data.0.cells.notes', 'after-manual-flush');

        // Auto-flush on POST /set component_interaction
        $this->postJson('/m6-cached-user/set', [
            'operation' => 'component_interaction',
            'row_key' => $firstKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'via-set'],
        ])->assertOk();
        $this->getJson('/m6-cached-user')->assertOk()->assertJsonPath('data.0.cells.notes', 'via-set');

        // Auto-flush on POST /action
        $this->postJson('/m6-cached-user/action', [
            'scope' => 'row',
            'action' => 'mark_paid',
            'row_key' => $firstKey,
            'input' => [],
        ])->assertOk();
        $this->getJson('/m6-cached-user')->assertOk()->assertJsonPath('data.0.cells.status', 'paid');

        // Auto-flush on POST /import
        $csvContent = "order_number,amount_cents\nIMP-1,9900\n";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csvContent);
        $preview = $this->postJson('/m6-cached-user/import/preview', ['file' => $file])->assertOk();
        $token = (string) $preview->json('import_token');

        $this->postJson('/m6-cached-user/import', [
            'import_token' => $token,
            'mapping' => ['order_number' => 'order_number', 'amount_cents' => 'amount_cents'],
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $this->getJson('/m6-cached-user')->assertOk()->assertJsonCount(2, 'data');

        // 2. Shared cache (varyByUser: false) -> Bob hits Alice's warm cache with 0 DB queries!
        $this->actingAs($alice);
        DB::flushQueryLog();
        $this->getJson('/m6-cached-shared')->assertOk();
        $this->assertGreaterThan(0, count(DB::getQueryLog()));

        $this->actingAs($bob);
        DB::flushQueryLog();
        $this->getJson('/m6-cached-shared')->assertOk();
        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_scheduled_export_and_cli_command_evaluate_cron_and_dispatch_generate_export_job(): void
    {
        Order::create(['order_number' => 'SCH-1', 'status' => 'paid', 'amount_cents' => 4200]);
        Order::create(['order_number' => 'SCH-2', 'status' => 'pending', 'amount_cents' => 1500]);

        $completedRecord = null;

        $dueSchedule = ScheduledExport::make('morning_paid', M6PublicEmbedOrdersTable::class)
            ->dailyAt('06:00')
            ->timezone('UTC')
            ->format('csv')
            ->state(['filters' => ['status' => 'paid']])
            ->columns(['order_number', 'amount_cents'])
            ->disk('exports_disk')
            ->path('scheduled')
            ->filename('morning-paid-report')
            ->onCompleted(static function (?array $record) use (&$completedRecord): void {
                $completedRecord = $record;
            });

        $notDueSchedule = ScheduledExport::make('evening_all', M6PublicEmbedOrdersTable::class)
            ->dailyAt('18:00')
            ->timezone('UTC')
            ->format('csv');

        $disabledSchedule = ScheduledExport::make('disabled_hourly', M6PublicEmbedOrdersTable::class)
            ->hourly()
            ->when(false);

        Tabula::scheduleExport($dueSchedule)
            ->scheduleExport($notDueSchedule);
        config()->set('tabula.exports.schedules', [$disabledSchedule]);

        // 1. Queued run with Queue::fakeFor() dispatches ONLY due schedule at 06:00 UTC
        Queue::fakeFor(function (): void {
            $exit = Artisan::call('tabula:run-scheduled-exports', [
                '--now' => '2026-11-15T06:00:00Z',
            ]);
            $this->assertSame(0, $exit);

            Queue::assertPushed(GenerateTableExportJob::class, 1);
            Queue::assertPushed(GenerateTableExportJob::class, static function (GenerateTableExportJob $job): bool {
                return $job->format === 'csv'
                    && $job->disk === 'exports_disk'
                    && $job->path === 'scheduled'
                    && $job->columnKeys === ['order_number', 'amount_cents'];
            });
        });

        // 2. Sync run actually executes GenerateTableExportJob end-to-end onto exports_disk
        $syncSchedule = ScheduledExport::make('morning_sync', M6DefaultExportOrdersTable::class)
            ->dailyAt('06:00')
            ->timezone('UTC')
            ->format('csv')
            ->state(['filters' => ['status' => 'paid']])
            ->columns(['order_number', 'amount_cents'])
            ->disk('exports_disk')
            ->path('scheduled')
            ->filename('morning-paid-report')
            ->onCompleted(static function (?array $record) use (&$completedRecord): void {
                $completedRecord = $record;
            });

        Tabula::clearScheduledExports();
        Tabula::scheduleExport($syncSchedule);
        Route::table('/m6-sched-orders', M6DefaultExportOrdersTable::class)->name('m6.sched');

        $syncExit = Artisan::call('tabula:run-scheduled-exports', [
            '--now' => '2026-11-15T06:00:00Z',
            '--sync' => true,
        ]);
        $this->assertSame(0, $syncExit);
        $this->assertIsArray($completedRecord);
        $this->assertSame('completed', $completedRecord['status']);
        Storage::disk('exports_disk')->assertExists((string) $completedRecord['path']);

        $csv = Storage::disk('exports_disk')->get((string) $completedRecord['path']);
        $this->assertStringContainsString('SCH-1', $csv);
        $this->assertStringNotContainsString('SCH-2', $csv);
        $this->assertStringNotContainsString('internal_secret', $csv);
    }

    public function test_scheduled_export_runs_system_schedules_without_http_user_or_ui_export_and_delivers_inside_queued_job(): void
    {
        Mail::fake();
        Notification::fake();

        Order::create([
            'order_number' => 'SYS-1',
            'status' => 'paid',
            'amount_cents' => 5000,
            'internal_secret' => 'HIDDEN-SECRET-88',
        ]);

        // 1. System-initiated schedule on auth-protected table with NO export() config, using notify() + raw email strings (queued, NOT --sync).
        $notifyCompleted = null;
        $notifySchedule = ScheduledExport::make('sys_notify_export', M6AuthRequiredNoExportTable::class)
            ->dailyAt('07:00')
            ->timezone('UTC')
            ->format('csv')
            ->disk('exports_disk')
            ->path('scheduled-sys')
            ->notify(['ops@example.com', 'audit@example.com'], ScheduledTestNotification::class)
            ->onCompleted(static function (?array $record) use (&$notifyCompleted): void {
                $notifyCompleted = $record;
            });

        Tabula::scheduleExport($notifySchedule);

        $capturedJob = null;
        Queue::fakeFor(function () use (&$capturedJob): void {
            $exit = Artisan::call('tabula:run-scheduled-exports', [
                '--now' => '2026-11-15T07:00:00Z',
            ]);
            $this->assertSame(0, $exit);

            Queue::assertPushed(GenerateTableExportJob::class, static function (GenerateTableExportJob $job) use (&$capturedJob): bool {
                $capturedJob = $job;

                return $job->isScheduled === true
                    && $job->enforceScheduleAuthorization === false
                    && $job->scheduleKey === 'sys_notify_export';
            });
        });

        $this->assertInstanceOf(GenerateTableExportJob::class, $capturedJob);

        // Verify job is 100% queue-serializable (no closures) and executes delivery inside handle().
        /** @var GenerateTableExportJob $unserializedJob */
        $unserializedJob = unserialize(serialize($capturedJob));

        $statusManager = $this->app->make(ExportStatusManager::class);
        $initialStatus = $statusManager->get($unserializedJob->exportId);
        $this->assertSame('scheduler:sys_notify_export', $initialStatus['owner_id']);

        $unserializedJob->handle(
            $this->app->make(ExportManager::class),
            $statusManager,
            $this->app->make(TableQueryEngine::class),
            $this->app->make(TableRouteRegistry::class),
        );

        $this->assertIsArray($notifyCompleted);
        $this->assertSame('completed', $notifyCompleted['status']);
        Storage::disk('exports_disk')->assertExists((string) $notifyCompleted['path']);

        $csv = Storage::disk('exports_disk')->get((string) $notifyCompleted['path']);
        $this->assertStringContainsString('SYS-1', $csv);
        $this->assertStringNotContainsString('HIDDEN-SECRET-88', $csv);
        $this->assertStringNotContainsString('internal_secret', $csv);

        Notification::assertSentOnDemand(
            ScheduledTestNotification::class,
            static fn (ScheduledTestNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routeNotificationFor('mail') === 'ops@example.com'
                && ($n->record['status'] ?? null) === 'completed',
        );
        Notification::assertSentOnDemand(
            ScheduledTestNotification::class,
            static fn (ScheduledTestNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routeNotificationFor('mail') === 'audit@example.com',
        );

        // 2. Mail delivery runs inside queued job via default sync queue (WITHOUT --sync flag).
        Tabula::clearScheduledExports();
        $mailCompleted = null;
        $mailSchedule = ScheduledExport::make('sys_mail_export', M6AuthRequiredNoExportTable::class)
            ->dailyAt('08:00')
            ->timezone('UTC')
            ->format('csv')
            ->disk('exports_disk')
            ->path('scheduled-mail')
            ->mail(['reports@example.com'], ScheduledTestMailable::class)
            ->onCompleted(static function (?array $record) use (&$mailCompleted): void {
                $mailCompleted = $record;
            });

        Tabula::scheduleExport($mailSchedule);

        Artisan::call('tabula:run-scheduled-exports', [
            '--now' => '2026-11-15T08:00:00Z',
        ]);

        $this->assertIsArray($mailCompleted);
        $this->assertSame('completed', $mailCompleted['status']);
        Mail::assertSent(ScheduledTestMailable::class, static fn (ScheduledTestMailable $mailable): bool => $mailable->hasTo('reports@example.com'));

        // 3. Explicit executionContext() enforces PolicyResolver authorization (guest denied, user 77 allowed with owner_id=77).
        Tabula::clearScheduledExports();
        $table = new M6AuthRequiredNoExportTable;
        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-11-15T09:00:00Z', timezone: 'UTC');

        $guestCtx = TableExecutionContext::capture($table, $config, $state, Request::create('/'), 'guest:1');
        $deniedExec = false;
        $deniedSchedule = ScheduledExport::make('explicit_guest_denied', M6AuthRequiredNoExportTable::class)
            ->dailyAt('09:00')
            ->executionContext($guestCtx)
            ->onCompleted(static function () use (&$deniedExec): void {
                $deniedExec = true;
            });

        $userReq = Request::create('/');
        $userReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 77, 'name' => 'Ops']));
        $userCtx = TableExecutionContext::capture($table, $config, $state, $userReq, 'user:77');
        $allowedRecord = null;
        $allowedSchedule = ScheduledExport::make('explicit_user_allowed', M6AuthRequiredNoExportTable::class)
            ->dailyAt('09:00')
            ->executionContext($userCtx)
            ->disk('exports_disk')
            ->path('scheduled-explicit')
            ->onCompleted(static function (?array $record) use (&$allowedRecord): void {
                $allowedRecord = $record;
            });

        Tabula::scheduleExport($deniedSchedule)->scheduleExport($allowedSchedule);

        Artisan::call('tabula:run-scheduled-exports', [
            '--now' => '2026-11-15T09:00:00Z',
        ]);

        $this->assertFalse($deniedExec);
        $this->assertIsArray($allowedRecord);
        $this->assertSame('77', $allowedRecord['owner_id']);
        $this->assertSame('completed', $allowedRecord['status']);

        // 4. Direct GenerateTableExportJob execution with enforceScheduleAuthorization: true enforces policy/table auth.
        $statusManager->put('exp-sched-deny', [
            'export_id' => 'exp-sched-deny',
            'status' => 'pending',
            'table_name' => $table->name(),
            'owner_id' => 'guest:1',
        ]);
        $deniedJob = new GenerateTableExportJob(
            exportId: 'exp-sched-deny',
            executionContext: $guestCtx,
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['order_number'],
            isScheduled: true,
            enforceScheduleAuthorization: true,
        );

        $threwAuth = false;

        try {
            $deniedJob->handle(
                $this->app->make(ExportManager::class),
                $statusManager,
                $this->app->make(TableQueryEngine::class),
                $this->app->make(TableRouteRegistry::class),
            );
        } catch (AuthorizationException) {
            $threwAuth = true;
        }
        $this->assertTrue($threwAuth);
    }

    public function test_compare_rows_action_emits_schema_and_enforces_min_max_rows(): void
    {
        $orders = [];

        for ($i = 1; $i <= 5; $i++) {
            $orders[] = Order::create([
                'order_number' => "CMP-{$i}",
                'status' => 'paid',
                'amount_cents' => $i * 1000,
            ]);
        }

        Route::table('/m6-compare', M6CompareOrdersTable::class)->name('m6.compare');

        $list = $this->getJson('/m6-compare')->assertOk();
        $list->assertJsonPath('schema.bulk_actions.0.key', 'compare')
            ->assertJsonPath('schema.bulk_actions.0.type', 'modal')
            ->assertJsonPath('schema.bulk_actions.0.modal.component', 'tabula:compare-rows')
            ->assertJsonPath('schema.bulk_actions.0.min_rows', 2)
            ->assertJsonPath('schema.bulk_actions.0.max_rows', 4)
            ->assertJsonPath('schema.bulk_actions.0.modal.props.compare_columns', ['order_number', 'amount_cents'])
            ->assertJsonPath('schema.bulk_actions.0.modal.props.differences_only', true);

        $keys = array_map(static fn (array $r): string => (string) $r['_key'], $list->json('data'));

        // < minRows (1 row) -> 422
        $this->postJson('/m6-compare/action', [
            'scope' => 'bulk',
            'action' => 'compare',
            'keys' => [$keys[0]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['keys']);

        // > maxRows (5 rows) -> 422
        $this->postJson('/m6-compare/action', [
            'scope' => 'bulk',
            'action' => 'compare',
            'keys' => $keys,
        ])->assertUnprocessable()->assertJsonValidationErrors(['keys']);

        // 3 rows within 2..4 succeeds cleanly
        $this->postJson('/m6-compare/action', [
            'scope' => 'bulk',
            'action' => 'compare',
            'keys' => array_slice($keys, 0, 3),
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('meta.count', 3)
            ->assertJsonPath('meta.min_rows', 2)
            ->assertJsonPath('meta.max_rows', 4);
    }
}

final class M6DefaultOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class M6DefaultExportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv'])->mode(ExecutionMode::Sync);
    }
}

final class M6ClipboardOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->allowClipboardCopy(true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class M6PublicEmbedOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->allowClipboardCopy(true)
            ->allowBatchCellEditing(true)
            ->reorderable('amount_cents')
            ->shareableSnapshots(true)
            ->publicEmbed(true, defaultTtlMinutes: 60, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('status', 'Status'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('internal_secret', 'Secret')
                ->sortable()
                ->component(MaskedTextCell::make()->maskUsing(static fn (string $v): string => '•••')->revealable()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function headerActions(): array
    {
        return [
            HeaderAction::make('create_new', 'New')->handle(static fn () => ActionResult::success()),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('approve', 'Approve')->handle(static fn () => ActionResult::success()),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_op', 'Bulk')->handle(static fn () => ActionResult::success()),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv'])->mode(ExecutionMode::Sync);
    }
}

final class M6CachedVaryByUserOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->cache(ttlSeconds: 120, tags: ['orders'], varyByUser: true)
            ->versionColumn(null);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('notes', 'Notes')->component(EditableTextCell::make()),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('mark_paid', 'Mark Paid')->handle(static function (Order $order): ActionResult {
                $order->update(['status' => 'paid']);

                return ActionResult::success('Paid');
            }),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('amount_cents')->required(),
            ])
            ->handleRow(static fn (array $validated): Order => Order::create($validated));
    }
}

final class M6CachedSharedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->cache(ttlSeconds: 120, tags: ['shared_orders'], varyByUser: false);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class M6CompareOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            CompareRowsAction::make()
                ->minRows(2)
                ->maxRows(4)
                ->columns(['order_number', 'amount_cents'])
                ->highlightDifferencesOnly(true),
        ];
    }
}

final class M6HardenedEmbedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true, defaultTtlMinutes: 60, stripSensitiveColumns: true)
            ->allowSavedViews(true)
            ->stateDriver('client');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->searchable(),
            TextColumn::make('status', 'Status')->searchable(),
            MoneyColumn::make('amount_cents', 'Amount')->summarize(Sum::make('total')),
            TextColumn::make('internal_secret', 'Secret')
                ->searchable()
                ->summarize(Sum::make('secret_sum'))
                ->component(MaskedTextCell::make()),
            TextColumn::make('secret_json', 'Secret JSON')
                ->jsonPath('metadata->secret_code')
                ->searchable()
                ->component(MaskedTextCell::make()),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'internal_secret', 'metadata.secret_code'])
            ->structured(true);
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Eager)
            ->detail(static fn (RowDetail $detail, Order $row): RowDetail => $detail->heading("Order {$row->order_number}"));
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()->groupBy('status', ['paid' => 'Paid'])->onMove(static fn () => null),
            CalendarView::make()->dateColumn('created_at')->onReschedule(static fn () => null),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('paid_only', 'Paid Only')->filters(['status' => 'paid']),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('secret_group', 'Secret Group')->column('internal_secret'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('safe_status', 'Safe Status')->groupBy('status'),
            ChartSeries::make('secret_chart', 'Secret Chart')->groupBy('internal_secret'),
            ChartSeries::make('secret_agg_chart', 'Secret Agg')->groupBy('status')->aggregate(Aggregate::Sum, 'internal_secret'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            SelectFilter::make('secret_filter', 'Secret Filter')->column('internal_secret')->options(['TOP-SECRET-XYZ' => 'Secret']),
            QueryBuilderFilter::make('rules', 'Rules')->fields([
                RuleField::text('status', 'Status'),
                RuleField::text('secret_rule', 'Secret Rule')->column('internal_secret'),
            ]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All'),
            TableTab::make('secret_tab', 'Secret Tab')->matchesValue('internal_secret', 'TOP-SECRET-XYZ'),
        ];
    }
}

final class M6HardenedQueryBuilderEmbedTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(DB::table('orders'));
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true, defaultTtlMinutes: 60, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->searchable(),
            TextColumn::make('internal_secret', 'Secret')->searchable()->component(MaskedTextCell::make()),
            TextColumn::make('secret_json', 'Secret JSON')->jsonPath('metadata->secret_code')->searchable()->component(MaskedTextCell::make()),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number', 'internal_secret', 'metadata.secret_code']);
    }
}

final class M6HardenedCollectionEmbedTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(static fn (): array => Order::query()->get()->map(static fn (Order $o): array => [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'internal_secret' => $o->internal_secret,
            'metadata' => $o->metadata,
        ])->all());
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true, defaultTtlMinutes: 60, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->searchable(),
            TextColumn::make('internal_secret', 'Secret')->searchable()->component(MaskedTextCell::make()),
            TextColumn::make('secret_json', 'Secret JSON')->jsonPath('metadata->secret_code')->searchable()->component(MaskedTextCell::make()),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number', 'internal_secret', 'metadata.secret_code']);
    }
}

final class M6AuthRequiredNoExportTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function export(): ?ExportConfig
    {
        return null;
    }
}

final class ScheduledTestMailable extends Mailable
{
    /**
     * @param  array<string, mixed>|null  $record
     */
    public function __construct(
        public readonly ?array $record = null,
        public readonly ?ScheduledExport $schedule = null,
    ) {}

    public function build(): self
    {
        return $this->subject('Scheduled Export Ready')->html('<p>Export ready</p>');
    }
}

final class ScheduledTestNotification extends BaseNotification
{
    /**
     * @param  array<string, mixed>|null  $record
     */
    public function __construct(
        public readonly ?array $record = null,
        public readonly ?ScheduledExport $schedule = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
