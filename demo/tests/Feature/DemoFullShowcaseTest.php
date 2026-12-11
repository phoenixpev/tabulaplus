<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use App\Tables\ActionsShowcaseTable;
use App\Tables\BatchEditingOrdersTable;
use App\Tables\BulkWorkflowsShowcaseTable;
use App\Tables\CustomersDashboardTable;
use App\Tables\DetailsAndQueryingTable;
use App\Tables\ExtensionsShowcaseTable;
use App\Tables\ImportExportOrdersTable;
use App\Tables\InlineEditingCatalogTable;
use App\Tables\InvoicesDashboardTable;
use App\Tables\ProductsCollectionTable;
use App\Tables\ProductsQueryBuilderTable;
use App\Tables\QueryingShowcaseTable;
use App\Tables\ThemingShowcaseTable;
use App\Tables\ViewModesShowcaseTable;
use App\Tables\ViewsAndIoOrdersTable;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\AbstractTable;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\FilterLayout;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TabulaManager;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoFullShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_root_redirects_to_demo_orders_while_orders_index_and_all_eleven_nav_routes_are_live(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/')->assertRedirect('/demo/orders');

        $this->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index', shouldExist: is_file(resource_path('js/Pages/Orders/Index.vue')))
                ->where('initialData.meta.total', 238)
                ->has('demoNav', 43)
                ->missing('demoNav.0.status')
                ->missing('demoNav.0.milestone')
                ->where('demoNav.0.key', 'orders')
                ->where('demoNav.0.href', '/demo/orders')
                ->where('demoNav.1.href', '/demo/infinite-scroll')
                ->where('demoNav.2.href', '/demo/paginated-pages')
                ->where('demoNav.3.href', '/demo/unpaginated')
                ->where('demoNav.4.href', '/demo/details')
                ->where('demoNav.5.href', '/demo/querying')
                ->where('demoNav.6.href', '/demo/data-sources')
                ->where('demoNav.7.href', '/demo/prefill')
                ->where('demoNav.8.href', '/demo/headless')
                ->where('demoNav.9.href', '/demo/components')
                ->where('demoNav.10.href', '/demo/inline-editing')
                ->where('demoNav.11.href', '/demo/actions')
                ->where('demoNav.12.href', '/demo/bulk-workflows')
                ->where('demoNav.13.href', '/demo/view-modes')
                ->where('demoNav.14.href', '/demo/batch-editing')
                ->where('demoNav.15.href', '/demo/saved-views')
                ->where('demoNav.16.href', '/demo/linked-tables')
                ->where('demoNav.17.href', '/demo/planning')
                ->where('demoNav.18.href', '/demo/relationships')
                ->where('demoNav.19.href', '/demo/import-export')
                ->where('demoNav.20.href', '/demo/theming')
                ->where('demoNav.23.href', '/demo/extending')
                ->where('demoNav.24.href', '/demo/security')
                ->where('demoNav.26.href', '/demo/extensions')
                ->where('demoNav.29.href', '/demo/cli-reference')
                ->where('demoNav.37.href', '/demo/ai-assistant')
                ->where('demoNav.39.href', '/demo/stress-test')
                ->where('demoNav.42.href', '/demo/scale/virtualized')
            );
    }

    public function test_demo_components_supports_quantity_stepper_and_audited_masked_tax_id_reveal(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/demo/components')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Components', shouldExist: is_file(resource_path('js/Pages/Demo/Components.vue')))
                ->has('componentsCatalogTable.schema.columns', 17)
                ->missing('recentRevealLogs')
            );

        $this->get('/demo/inline-editing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/InlineEditing', shouldExist: is_file(resource_path('js/Pages/Demo/InlineEditing.vue')))
                ->has('inlineEditingTable.schema.columns', 13)
                ->has('recentRevealLogs', 10)
            );

        $order = Order::query()->with('customer')->whereHas('customer')->firstOrFail();
        $initialQty = $order->items_count;
        $rawTaxId = (string) $order->customer?->tax_id;

        // Data payload masks customer tax_id (zero-leak invariant)
        $listResponse = $this->table(InlineEditingCatalogTable::class)
            ->search($order->order_number)
            ->get()
            ->assertOk()
            ->assertRowCount(1);

        $maskedValue = $listResponse->rows()[0]['cells']['tax_id'];
        $this->assertNotSame($rawTaxId, $maskedValue);
        $this->assertStringContainsString('•', (string) $maskedValue);

        // Guest cannot increment QuantityStepperCell or reveal tax_id
        $this->table(InlineEditingCatalogTable::class)
            ->interact($order, 'items_count', 'increment')
            ->assertForbidden();

        $this->table(InlineEditingCatalogTable::class)
            ->interact($order, 'tax_id', 'reveal')
            ->assertForbidden();

        // Manager can increment & decrement QuantityStepperCell
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($order, 'items_count', 'increment')
            ->assertOk();

        $this->assertSame($initialQty + 1, $order->fresh()?->items_count);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($order->fresh(), 'items_count', 'decrement')
            ->assertOk();

        $this->assertSame($initialQty, $order->fresh()?->items_count);

        // Admin reveal triggers TableSensitiveValueRevealed listener -> persisted AuditLog & page prop feed
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $beforeCount = AuditLog::query()->where('event', 'customer.tax_id_revealed')->count();

        $revealResponse = $this->table(InlineEditingCatalogTable::class)
            ->interact($order->fresh(), 'tax_id', 'reveal')
            ->assertOk();

        $this->assertSame($rawTaxId, $revealResponse->json('meta.revealed_value'));
        $this->assertSame($beforeCount + 1, AuditLog::query()->where('event', 'customer.tax_id_revealed')->count());

        $latestAudit = AuditLog::query()
            ->where('event', 'customer.tax_id_revealed')
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame($order->id, $latestAudit->order_id);
        $this->assertSame('Alex Mercer', $latestAudit->actor_name);

        $this->get('/demo/inline-editing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/InlineEditing', shouldExist: is_file(resource_path('js/Pages/Demo/InlineEditing.vue')))
                ->where('recentRevealLogs.0.id', $latestAudit->id)
                ->where('recentRevealLogs.0.order_id', $order->id)
                ->where('recentRevealLogs.0.event', 'customer.tax_id_revealed')
                ->where('recentRevealLogs.0.actor_name', 'Alex Mercer')
                ->where('recentRevealLogs.0.column', 'tax_id')
                ->hasAll([
                    'recentRevealLogs.0.id',
                    'recentRevealLogs.0.order_id',
                    'recentRevealLogs.0.event',
                    'recentRevealLogs.0.actor_name',
                    'recentRevealLogs.0.description',
                    'recentRevealLogs.0.column',
                    'recentRevealLogs.0.created_at',
                ])
                ->missing('recentRevealLogs.0.context')
                ->missing('recentRevealLogs.0.ip')
                ->missing('recentRevealLogs.0.decoded_id')
                ->missing('recentRevealLogs.0.row_key')
            );
    }

    public function test_demo_actions_supports_primitives_presets_cohorts_summaries_undo_queue_and_quick_create(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/demo/actions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Actions', shouldExist: is_file(resource_path('js/Pages/Demo/Actions.vue')))
                ->where('actionsTable.schema.inertia_prop', 'actionsTable')
                ->where('actionsTable.schema.capabilities.row_selection', false)
            );

        $this->get('/demo/bulk-workflows')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/BulkWorkflows', shouldExist: is_file(resource_path('js/Pages/Demo/BulkWorkflows.vue')))
                ->where('bulkWorkflowsTable.schema.inertia_prop', 'bulkWorkflowsTable')
                ->where('bulkWorkflowsTable.schema.selection.match_columns', ['status', 'currency'])
            );

        $cancelledOrder = Order::query()->where('status', OrderStatus::Cancelled)->firstOrFail();
        $refundedOrder = Order::factory()->create([
            'status' => OrderStatus::Completed,
            'currency' => 'USD',
            'metadata' => ['priority_tier' => 'standard', 'refunded' => true],
        ]);
        $pendingUsdOne = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 12500,
        ]);
        $pendingUsdTwo = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 17500,
        ]);
        $processingUsd = Order::factory()->create([
            'status' => OrderStatus::Processing,
            'currency' => 'USD',
            'amount_cents' => 20000,
        ]);

        // Unselectable flags for cancelled and refunded rows live on BulkWorkflowsShowcaseTable
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->search($cancelledOrder->order_number)
            ->get()
            ->assertOk()
            ->assertRowHas(0, '_selectable', false);

        $this->table(BulkWorkflowsShowcaseTable::class)
            ->search($refundedOrder->order_number)
            ->get()
            ->assertOk()
            ->assertRowHas(0, '_selectable', false);

        // Selection summary endpoint returns scalar aggregate for matching USD cohort
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->set([
                'operation' => 'selection_summary',
                'keys' => $this->encodeKeys(BulkWorkflowsShowcaseTable::class, [$pendingUsdOne, $pendingUsdTwo]),
            ])
            ->assertOk()
            ->baseResponse()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('summaries.amount_cents.0.key', 'sum')
            ->assertJsonPath('summaries.amount_cents.0.value', 30000);

        // Guest cannot mutate via quickCreate, row actions, or bulk actions
        $this->table(ActionsShowcaseTable::class)
            ->set([
                'operation' => 'create_row',
                'values' => [
                    'order_number' => 'ORD-QC-BLOCKED',
                    'customer_name' => 'Guest User',
                    'customer_email' => 'guest@example.test',
                    'category' => 'software',
                    'items_count' => 1,
                    'amount_cents' => 1000,
                ],
            ])
            ->assertForbidden();

        // DownloadAction works for guests too
        $this->post('/demo/actions/action', [
            'scope' => 'table',
            'action' => 'download_manifest',
            'input' => [],
        ])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $receiptRes = $this->table(ActionsShowcaseTable::class)
            ->rowAction('download_receipt', $pendingUsdOne);
        $receiptRes->assertOk();
        $this->assertStringContainsString($pendingUsdOne->order_number, $receiptRes->baseResponse()->streamedContent());

        // ModalAction & TableModalAction resolve lazy props directly at JSON root
        $pendingKey = $this->encodeKeys(ActionsShowcaseTable::class, [$pendingUsdOne])[0];
        $this->getJson('/demo/actions/action/inspect_order_json/modal?row_key='.urlencode($pendingKey))
            ->assertOk()
            ->assertJsonPath('payload.order_number', $pendingUsdOne->order_number);

        $this->getJson('/demo/actions/action/order_audit_logs/modal?row_key='.urlencode($pendingKey))
            ->assertOk()
            ->assertJsonPath('schema.name', 'order_audit_logs')
            ->assertJsonStructure(['endpoints' => ['get']]);

        // Manager executes reactive CreateAction, QuickCreate, FunctionAction + Undo, Toggle, Duplicate, Edit, Delete + Undo
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        // Reactive requiredWhen check on CreateAction
        $this->table(ActionsShowcaseTable::class)
            ->headerAction('create', [
                'order_number' => 'ORD-CREATE-FAIL',
                'customer_name' => 'Missing Tracking',
                'customer_email' => 'missing@example.test',
                'category' => 'software',
                'items_count' => 2,
                'amount_cents' => 12000,
                'fulfillment_type' => 'express',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.courier_tracking']);

        $this->table(ActionsShowcaseTable::class)
            ->headerAction('create', [
                'order_number' => 'ORD-CREATE-PASS',
                'customer_name' => 'Created Express',
                'customer_email' => 'express@example.test',
                'category' => 'software',
                'items_count' => 2,
                'amount_cents' => 24000,
                'fulfillment_type' => 'express',
                'courier_tracking' => 'TRK-8899',
            ])
            ->assertActionSucceeded();

        $createdOrder = Order::query()->where('order_number', 'ORD-CREATE-PASS')->firstOrFail();
        $this->assertSame('TRK-8899', $createdOrder->metadata['courier_tracking'] ?? null);

        // QuickCreateConfig
        $this->table(ActionsShowcaseTable::class)
            ->set([
                'operation' => 'create_row',
                'values' => [
                    'order_number' => 'ORD-QC-1001',
                    'customer_name' => 'Quick Creator',
                    'customer_email' => 'qc@example.test',
                    'category' => 'electronics',
                    'items_count' => 3,
                    'amount_cents' => 45000,
                ],
            ])
            ->assertStatus(201);

        $this->assertTrue(Order::query()->where('order_number', 'ORD-QC-1001')->exists());

        // FunctionAction mark_vip + reactive validation + undoable revert
        $this->table(ActionsShowcaseTable::class)
            ->rowAction('mark_vip', $pendingUsdOne, ['priority_tier' => 'vip'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.escalation_reason']);

        $previousTier = (string) ($pendingUsdOne->metadata['priority_tier'] ?? 'standard');
        $flagRes = $this->table(ActionsShowcaseTable::class)
            ->rowAction('mark_vip', $pendingUsdOne, [
                'priority_tier' => 'vip',
                'escalation_reason' => 'Executive SLA',
            ])
            ->assertActionSucceeded();

        $this->assertSame('vip', $pendingUsdOne->fresh()?->metadata['priority_tier'] ?? null);
        $undoToken = (string) $flagRes->json('undo.token');
        $this->assertNotSame('', $undoToken);

        $this->postJson('/demo/actions/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame($previousTier, $pendingUsdOne->fresh()?->metadata['priority_tier'] ?? null);

        // ToggleAction, DuplicateAction, EditAction
        $this->table(ActionsShowcaseTable::class)->rowAction('toggle_shipped', $pendingUsdOne)->assertActionSucceeded();
        $this->assertNotNull($pendingUsdOne->fresh()?->shipped_at);

        $dupRes = $this->table(ActionsShowcaseTable::class)->rowAction('duplicate', $pendingUsdOne)->assertActionSucceeded();
        $this->assertNotNull($dupRes->json('meta.duplicated_key'));

        $this->table(ActionsShowcaseTable::class)
            ->rowAction('edit', $pendingUsdOne, [
                'customer_name' => 'Edited Cohort Customer',
                'status' => 'pending',
                'amount_cents' => 19900,
                'notes' => 'Updated via EditAction',
            ])
            ->assertActionSucceeded();
        $this->assertSame('Edited Cohort Customer', $pendingUsdOne->fresh()?->customer_name);

        // Lifecycle ActionGroup: Manager can delete + undo restore; Manager CANNOT force_delete (Admin-only 403)
        $delRes = $this->table(ActionsShowcaseTable::class)
            ->rowAction('delete', $createdOrder)
            ->assertActionSucceeded();
        $this->assertTrue($createdOrder->fresh(['customer'])?->trashed() ?? false);

        $delUndo = (string) $delRes->json('undo.token');
        $this->postJson('/demo/actions/action', [
            'scope' => 'undo',
            'token' => $delUndo,
        ])->assertOk();
        $this->assertFalse($createdOrder->fresh()?->trashed() ?? true);

        $this->table(ActionsShowcaseTable::class)
            ->rowAction('delete', $createdOrder)
            ->assertActionSucceeded();
        $this->table(ActionsShowcaseTable::class)
            ->rowAction('force_delete', $createdOrder)
            ->assertForbidden();

        // Cohort mismatch fails bulk_edit
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('bulk_edit', [$pendingUsdOne, $processingUsd], [
                'fields' => ['notes' => 'Should fail cohort'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['keys']);

        // Matching cohort succeeds sync bulk_expedite with undo
        $syncExpedite = $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('bulk_expedite', [$pendingUsdOne, $pendingUsdTwo], [
                'courier' => 'DHL Express',
            ])
            ->assertActionSucceeded();
        $this->assertSame('DHL Express', $pendingUsdOne->fresh()?->metadata['courier'] ?? null);
        $this->assertSame('DHL Express', $pendingUsdTwo->fresh()?->metadata['courier'] ?? null);

        $this->postJson('/demo/bulk-workflows/action', [
            'scope' => 'undo',
            'token' => (string) $syncExpedite->json('undo.token'),
        ])->assertOk();

        // Exceeding queueThreshold (25) triggers RunBulkActionJob
        Order::factory()->count(28)->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
        ]);
        Queue::fake();

        $this->table(BulkWorkflowsShowcaseTable::class)
            ->filter('status', 'pending')
            ->filter('currency', 'USD')
            ->bulkAction('bulk_expedite', input: ['courier' => 'UPS Next Day'], selectAllMatching: true)
            ->assertActionQueued();

        Queue::assertPushed(RunBulkActionJob::class);

        // Admin can permanently force_delete soft-deleted record
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $this->table(ActionsShowcaseTable::class)
            ->rowAction('force_delete', $createdOrder)
            ->assertActionSucceeded();
        $this->assertNull(Order::withTrashed()->find($createdOrder->id));
    }

    public function test_demo_views_and_io_supports_views_layouts_snapshots_exports_imports_and_linked_tables(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        // Default preset active_pipeline lives on /demo/saved-views; FilterLayout switcher lives on /demo/theming
        $this->get('/demo/saved-views')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/SavedViews', shouldExist: is_file(resource_path('js/Pages/Demo/SavedViews.vue')))
                ->missing('filterLayout')
                ->missing('customersTable')
                ->missing('invoicesTable')
                ->where('viewsOrdersTable.state.view', 'preset:active_pipeline')
                ->where('viewsOrdersTable.state.filters.status', 'processing')
                ->has('viewsOrdersTable.schema.column_sets', 3)
                ->has('viewsOrdersTable.dynamic.views', 3)
            );

        $this->get('/demo/theming?filter_layout=sidebar')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Theming', shouldExist: is_file(resource_path('js/Pages/Demo/Theming.vue')))
                ->where('filterLayout', 'sidebar')
                ->where('themingTable.schema.filter_layout', 'sidebar')
            );

        $this->assertSame('sidebar', session(ThemingShowcaseTable::SESSION_KEY));

        $this->getJson('/demo/theming/table')
            ->assertOk()
            ->assertJsonPath('schema.filter_layout', 'sidebar');

        $this->get('/demo/theming')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filterLayout', 'sidebar')
                ->where('themingTable.schema.filter_layout', 'sidebar')
            );

        // Saved Views & Locked Team Views on /demo/saved-views
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $this->actingAs($manager);
        $this->table(ViewsAndIoOrdersTable::class)
            ->set([
                'operation' => 'save_view',
                'name' => 'Manager Pending View',
                'state' => ['filters' => ['status' => 'pending']],
            ])
            ->assertStatus(201);

        // Manager cannot create locked views
        $this->table(ViewsAndIoOrdersTable::class)
            ->set([
                'operation' => 'save_view',
                'name' => 'Locked Attempt',
                'is_shared' => true,
                'is_locked' => true,
                'state' => ['filters' => ['status' => 'completed']],
            ])
            ->assertForbidden();

        // Admin creates locked team view
        $this->actingAs($admin);
        $this->table(ViewsAndIoOrdersTable::class)
            ->set([
                'operation' => 'save_view',
                'name' => 'Finance Locked Team View',
                'is_shared' => true,
                'is_locked' => true,
                'state' => ['filters' => ['currency' => 'USD']],
            ])
            ->assertStatus(201);

        // Shareable Snapshot restores state cleanly
        $snap = $this->table(ViewsAndIoOrdersTable::class)
            ->set([
                'operation' => 'create_snapshot',
                'state' => [
                    'filters' => ['status' => 'completed', 'currency' => 'EUR'],
                    'per_page' => 25,
                ],
            ])
            ->assertStatus(201);

        $snapshotId = (string) $snap->json('snapshot_id');
        $this->getJson('/demo/saved-views/data?'.http_build_query(['orders' => ['snapshot' => $snapshotId]]))
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'completed')
            ->assertJsonPath('state.filters.currency', 'EUR')
            ->assertJsonPath('state.per_page', 25);

        // Sync CSV export with metadata header + watermark, and queued export above threshold 100 on /demo/import-export
        $syncExport = $this->post('/demo/import-export/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'query' => [
                'filters' => ['status' => 'completed', 'currency' => 'EUR'],
            ],
        ])->assertOk();
        $csvContent = $syncExport->streamedContent();
        $this->assertStringContainsString('Exported by Alex Mercer (admin)', $csvContent);

        Queue::fake();
        $this->postJson('/demo/import-export/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'query' => [
                'filters' => [],
            ],
        ])->assertStatus(202)->assertJsonPath('mode', 'queued');
        Queue::assertPushed(GenerateTableExportJob::class);

        // Import: Guest forbidden, Manager gets template + preview (with errors) + error CSV + idempotent commit
        auth()->logout();
        $this->get('/demo/import-export/import/template')->assertForbidden();

        $this->actingAs($manager);
        $templateRes = $this->get('/demo/import-export/import/template')->assertOk();
        $this->assertStringContainsString('ORD-2026-9001', $templateRes->streamedContent());

        $csvBody = implode("\n", [
            'order_number,customer_name,customer_email,category,status,items_count,amount_cents,currency,notes',
            'ORD-IMP-1001,Imported Valid,valid@tabula.test,software,pending,2,55000,USD,First batch',
            'ORD-IMP-BAD,Bad Amount,bad@tabula.test,software,pending,2,not_an_int,USD,Should reject',
        ]);
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csvBody);

        $preview = $this->postJson('/demo/import-export/import/preview', [
            'file' => $file,
        ])->assertOk();

        $importToken = (string) $preview->json('import_token');
        $mapping = (array) $preview->json('detected_mapping');
        $this->assertSame(1, $preview->json('valid_rows'));
        $this->assertSame(1, $preview->json('invalid_rows'));

        $commit = $this->postJson('/demo/import-export/import', [
            'import_token' => $importToken,
            'mapping' => $mapping,
            'skip_invalid_rows' => true,
        ])->assertOk();

        $this->assertSame(1, $commit->json('imported'));
        $this->assertSame(1, $commit->json('skipped'));
        $errorReportUrl = (string) $commit->json('error_report_url');
        $this->assertNotSame('', $errorReportUrl);

        $errorCsv = $this->get($errorReportUrl)->assertOk()->streamedContent();
        $this->assertStringContainsString('ORD-IMP-BAD', $errorCsv);

        $importedOrder = Order::query()->where('order_number', 'ORD-IMP-1001')->firstOrFail();
        $this->assertSame($manager->team_id, $importedOrder->team_id);

        // Linked tables live on /demo/linked-tables while preserving /demo/views-and-io/* endpoints
        $this->get('/demo/linked-tables')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/LinkedTables', shouldExist: is_file(resource_path('js/Pages/Demo/LinkedTables.vue')))
                ->where('customersTable.schema.url_param_prefix', 'customers')
                ->where('invoicesTable.schema.url_param_prefix', 'invoices')
            );

        $customerRes = $this->getJson('/demo/views-and-io/customers')->assertOk();
        $firstCustomerId = $customerRes->json('data.0.cells.id');
        $this->assertIsString($firstCustomerId);

        $customerWithInvoice = Customer::query()->whereHas('invoices')->firstOrFail();
        $expectedInvoiceCount = Invoice::query()->where('customer_id', $customerWithInvoice->id)->count();

        $this->table(InvoicesDashboardTable::class)
            ->filterOptions('customer_id', q: $customerWithInvoice->name)
            ->assertOk()
            ->baseResponse()
            ->assertJsonFragment(['value' => (string) $customerWithInvoice->id]);

        $this->getJson('/demo/views-and-io/invoices?'.http_build_query([
            'invoices' => ['filters' => ['customer_id' => (string) $customerWithInvoice->id]],
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', $expectedInvoiceCount);

        // Keep unused table class reference clean
        $this->assertSame('customers', (new CustomersDashboardTable)->resolveConfig()->getUrlParamPrefix());
    }

    public function test_demo_details_and_querying_supports_subtables_tabs_cascading_filters_rule_builder_grouping_and_reorder(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/demo/details?presentation=slide_over')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Details', shouldExist: is_file(resource_path('js/Pages/Demo/Details.vue')))
                ->where('presentation', 'slide_over')
                ->has('teams', 4)
                ->where('detailsTable.schema.row_component.props.presentation', 'slide_over')
            );

        $this->assertSame('slide_over', session(DetailsAndQueryingTable::SESSION_KEY));

        $detailsDataRes = $this->getJson('/demo/details/data')
            ->assertOk()
            ->assertJsonPath('schema.row_component.props.presentation', 'slide_over');

        $openDetailAction = collect($detailsDataRes->json('schema.row_actions'))
            ->firstWhere('key', 'open_detail');
        $this->assertSame('slide_over', $openDetailAction['frontend']['data']['presentation'] ?? null);

        $this->get('/demo/details')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Details', shouldExist: is_file(resource_path('js/Pages/Demo/Details.vue')))
                ->where('presentation', 'slide_over')
                ->where('detailsTable.schema.row_component.props.presentation', 'slide_over')
            );

        $this->get('/demo/querying')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Querying', shouldExist: is_file(resource_path('js/Pages/Demo/Querying.vue')))
                ->where('queryingTable.schema.search.structured', true)
                ->has('queryingTable.schema.column_groups', 3)
                ->where('queryingTable.dynamic.tab_counts.all', 238)
                ->where('queryingTable.summaries.amount_cents.0.key', 'sum')
            );

        // Tab filtering & counts invariant live on QueryingShowcaseTable
        $pendingCount = Order::query()->where('status', OrderStatus::Pending)->count();
        $this->table(QueryingShowcaseTable::class)
            ->tab('pending')
            ->get()
            ->assertOk()
            ->assertTotalCount($pendingCount)
            ->assertTabCount('all', 238)
            ->assertTabCount('pending', $pendingCount);

        // ExpandableRow & nested tb_sc_* OrderLineItemsTable live on DetailsAndQueryingTable
        $order = Order::query()->whereHas('items')->firstOrFail();
        $details = $this->table(DetailsAndQueryingTable::class)
            ->rowDetails($order)
            ->assertOk();

        $scopedGetEndpoint = (string) $details->json('sub_tables.items.endpoints.get');
        preg_match('#/scoped/([^/?]+)#', $scopedGetEndpoint, $scopeMatches);
        $scopeToken = $scopeMatches[1] ?? '';
        $this->assertStringStartsWith('tb_sc_', $scopeToken);
        $this->assertSame(
            $order->items()->count(),
            $details->json('sub_tables.items.meta.total'),
        );

        // TableModalAction resolves OrderAuditLogsTable scoped to this Order via tb_sc_*
        $orderKey = $this->encodeKeys(DetailsAndQueryingTable::class, [$order])[0];
        $auditModal = $this->getJson('/demo/details/action/order_audit_logs/modal?row_key='.urlencode($orderKey))
            ->assertOk()
            ->assertJsonPath('schema.name', 'order_audit_logs');
        $this->assertStringContainsString('/scoped/tb_sc_', (string) $auditModal->json('endpoints.get'));

        // HasRelationFilter (tags) on QueryingShowcaseTable & rowUrl (_url) on DetailsAndQueryingTable
        $taggedRow = $this->table(QueryingShowcaseTable::class)
            ->filter('tags', 'has')
            ->get()
            ->assertOk();
        $this->assertNotEmpty($taggedRow->rows());

        $detailRows = $this->table(DetailsAndQueryingTable::class)
            ->get()
            ->assertOk();
        $this->assertStringContainsString('/demo/teams/', (string) ($detailRows->rows()[0]['_url'] ?? ''));

        // Manager updates nested OrderItem quantity via scoped endpoint and triggers scope='detail' action
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $item = OrderItem::query()->where('order_id', $order->id)->firstOrFail();
        $itemKey = (string) $details->json('sub_tables.items.data.0._key');
        $newQty = min(98, $item->quantity + 1);

        $this->postJson("/demo/details/scoped/{$scopeToken}/set", [
            'operation' => 'component_interaction',
            'row_key' => $itemKey,
            'column' => 'quantity',
            'interaction' => 'update',
            'payload' => ['value' => $newQty],
        ])->assertOk();
        $this->assertSame($newQty, $item->fresh()?->quantity);

        $this->table(DetailsAndQueryingTable::class)
            ->rowAction('mark_vip_tier', $order, scope: 'detail')
            ->assertActionSucceeded();
        $this->assertSame('vip', $order->fresh()?->metadata['priority_tier'] ?? null);

        // Cascading async customer_id filter depends on team_id on QueryingShowcaseTable
        $this->table(QueryingShowcaseTable::class)
            ->filterOptions('customer_id')
            ->assertOk()
            ->baseResponse()
            ->assertJsonCount(0, 'options');

        $europe = Team::query()->where('slug', 'europe')->firstOrFail();
        $europeOpts = $this->table(QueryingShowcaseTable::class)
            ->filterOptions('customer_id', depends: ['team_id' => (string) $europe->id])
            ->assertOk()
            ->json('options');
        $this->assertNotEmpty($europeOpts);

        foreach ($europeOpts as $opt) {
            $cust = Customer::query()->findOrFail((int) $opt['value']);
            $this->assertSame($europe->id, $cust->team_id);
        }

        // QueryBuilderFilter on JSON priority_tier + amount_cents & structured search
        $qbRes = $this->table(QueryingShowcaseTable::class)
            ->filter('advanced_rules', [
                'combinator' => 'and',
                'rules' => [
                    ['field' => 'priority_tier', 'operator' => 'equals', 'value' => 'vip'],
                    ['field' => 'amount_cents', 'operator' => 'gte', 'value' => 1000],
                ],
            ])
            ->perPage(25)
            ->get()
            ->assertOk();

        foreach ($qbRes->rows() as $row) {
            $this->assertSame('vip', $row['cells']['priority_tier']);
            $this->assertGreaterThanOrEqual(1000, $row['cells']['amount_cents']);
        }

        // Grouping options (including DateBucket Month)
        $this->table(QueryingShowcaseTable::class)
            ->groupBy('ordered_month')
            ->get()
            ->assertOk()
            ->baseResponse()
            ->assertJsonStructure(['groups' => [['key', 'label', 'count']]]);

        // Reordering
        auth()->logout();
        $firstTwo = Order::query()->orderBy('sort_order')->limit(2)->get();
        $swappedKeys = $this->encodeKeys(QueryingShowcaseTable::class, [$firstTwo[1], $firstTwo[0]]);

        $this->table(QueryingShowcaseTable::class)
            ->set(['operation' => 'reorder', 'ordered_keys' => $swappedKeys])
            ->assertForbidden();

        $this->actingAs($manager);
        $this->table(QueryingShowcaseTable::class)
            ->set(['operation' => 'reorder', 'ordered_keys' => $swappedKeys])
            ->assertOk();
        $this->assertLessThan($firstTwo[0]->fresh()->sort_order, $firstTwo[1]->fresh()->sort_order);
    }

    public function test_demo_teams_route_scopes_strictly_by_team_slug(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $europe = Team::query()->where('slug', 'europe')->firstOrFail();
        $expectedTotal = Order::query()->where('team_id', $europe->id)->count();

        $this->get('/demo/teams/europe/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/TeamOrders', shouldExist: is_file(resource_path('js/Pages/Demo/TeamOrders.vue')))
                ->where('team.slug', 'europe')
                ->has('allTeams', 4)
                ->where('teamOrdersTable.endpoints.get', '/demo/teams/europe/orders/data')
                ->where('teamOrdersTable.meta.total', $expectedTotal)
                ->where('demoNav.4.key', 'details')
                ->where('demoNav.4.active', true)
            );

        $dataRes = $this->getJson('/demo/teams/europe/orders/data')->assertOk();
        foreach ($dataRes->json('data') as $row) {
            $order = Order::query()->where('order_number', $row['cells']['order_number'])->firstOrFail();
            $this->assertSame($europe->id, $order->team_id);
        }

        $this->get('/demo/teams/does-not-exist/orders')->assertNotFound();
    }

    public function test_demo_view_modes_supports_nine_modes_charts_batch_edit_transitions_and_data_sources(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/demo/view-modes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/ViewModes', shouldExist: is_file(resource_path('js/Pages/Demo/ViewModes.vue')))
                ->has('viewModesTable.schema.view_modes', 9)
                ->where('viewModesTable.schema.view_modes.8.component', 'demo:view-invoice-strip')
                ->where('viewModesTable.schema.charts_enabled', true)
                ->has('viewModesTable.schema.filter_presets', 3)
                ->where('viewModesTable.schema.capabilities.batch_cell_editing', false)
                ->missing('collectionProductsTable')
                ->missing('queryBuilderProductsTable')
            );

        $ensureDataSourcesExist = (bool) config('inertia.testing.ensure_pages_exist', true);
        config(['inertia.testing.ensure_pages_exist' => is_file(resource_path('js/Pages/Demo/DataSources.vue'))]);

        try {
            $this->get('/demo/data-sources')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Demo/DataSources', shouldExist: is_file(resource_path('js/Pages/Demo/DataSources.vue')))
                    ->where('collectionProductsTable.meta.total', 40)
                    ->missing('queryBuilderProductsTable')
                    ->loadDeferredProps(fn (Assert $reload) => $reload
                        ->where('queryBuilderProductsTable.meta.total', 40)
                    )
                );
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $ensureDataSourcesExist]);
        }

        $this->get('/demo/batch-editing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/BatchEditing', shouldExist: is_file(resource_path('js/Pages/Demo/BatchEditing.vue')))
                ->where('batchEditingTable.schema.capabilities.batch_cell_editing', true)
            );

        // Chart data resolves when switching modes or requesting include[]=charts
        $chartsRes = $this->table(ViewModesShowcaseTable::class)
            ->include('charts')
            ->get()
            ->assertOk();
        $this->assertArrayHasKey('status_breakdown', $chartsRes->json('charts'));
        $this->assertArrayHasKey('category_revenue', $chartsRes->json('charts'));

        // Kanban move & Calendar reschedule: Guest 403, Manager succeeds
        $pendingOrder = Order::query()->where('status', OrderStatus::Pending)->firstOrFail();

        $this->table(ViewModesShowcaseTable::class)
            ->set([
                'operation' => 'view_mode_action',
                'mode' => 'kanban',
                'action' => 'move',
                'row_key' => $this->encodeKeys(ViewModesShowcaseTable::class, [$pendingOrder])[0],
                'payload' => ['to' => 'processing'],
            ])
            ->assertForbidden();

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(ViewModesShowcaseTable::class)
            ->set([
                'operation' => 'view_mode_action',
                'mode' => 'kanban',
                'action' => 'move',
                'row_key' => $this->encodeKeys(ViewModesShowcaseTable::class, [$pendingOrder])[0],
                'payload' => ['to' => 'processing'],
            ])
            ->assertOk();
        $this->assertSame(OrderStatus::Processing, $pendingOrder->fresh()?->status);

        $targetDate = CarbonImmutable::parse('2026-12-15T10:00:00Z');
        $this->table(ViewModesShowcaseTable::class)
            ->set([
                'operation' => 'view_mode_action',
                'mode' => 'calendar',
                'action' => 'reschedule',
                'row_key' => $this->encodeKeys(ViewModesShowcaseTable::class, [$pendingOrder])[0],
                'payload' => ['date' => $targetDate->toIso8601String()],
            ])
            ->assertOk();
        $this->assertSame('2026-12-15', $pendingOrder->fresh()?->ordered_at->toDateString());

        // TransitionAction honors valid from-states
        $cancelledOrder = Order::query()->where('status', OrderStatus::Cancelled)->firstOrFail();
        $this->table(ViewModesShowcaseTable::class)
            ->rowAction('start_processing', $cancelledOrder)
            ->assertForbidden();

        $anotherPending = Order::query()->where('status', OrderStatus::Pending)->firstOrFail();
        $this->table(ViewModesShowcaseTable::class)
            ->rowAction('start_processing', $anotherPending, ['transition_note' => 'Picked up by ops'])
            ->assertActionSucceeded();
        $this->assertSame(OrderStatus::Processing, $anotherPending->fresh()?->status);

        // Ops row action presets emit zero-round-trip _action_meta on serialized rows
        $opsRow = $this->table(ViewModesShowcaseTable::class)
            ->search($anotherPending->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];

        $this->assertSame($anotherPending->order_number, $opsRow['_action_meta']['copy_order_ref']['data']['value'] ?? null);
        $this->assertSame('processing', $opsRow['_action_meta']['same_status_category']['filters']['status'] ?? null);
        $this->assertStringContainsString(
            urlencode($anotherPending->order_number),
            (string) ($opsRow['_action_meta']['print_packing_slip']['url'] ?? ''),
        );

        // FilterPresets apply SQL JsonPath filtering
        $vipRes = $this->table(ViewModesShowcaseTable::class)
            ->presets(['vip_orders'])
            ->get()
            ->assertOk();
        foreach ($vipRes->rows() as $row) {
            $this->assertSame('vip', $row['cells']['priority_tier']);
        }

        // Batch cell editing updates multiple rows atomically on BatchEditingOrdersTable
        $batchOrders = Order::query()->limit(2)->get()->all();
        $batchKeys = $this->encodeKeys(BatchEditingOrdersTable::class, $batchOrders);
        $this->table(BatchEditingOrdersTable::class)
            ->set([
                'operation' => 'batch_component_interaction',
                'changes' => [
                    [
                        'row_key' => $batchKeys[0],
                        'column' => 'customer_name',
                        'interaction' => 'update',
                        'payload' => ['value' => 'Batch Alpha'],
                    ],
                    [
                        'row_key' => $batchKeys[1],
                        'column' => 'customer_name',
                        'interaction' => 'update',
                        'payload' => ['value' => 'Batch Beta'],
                    ],
                ],
            ])
            ->assertOk()
            ->baseResponse()
            ->assertJsonPath('count', 2);

        $this->assertSame('Batch Alpha', $batchOrders[0]->fresh()?->customer_name);
        $this->assertSame('Batch Beta', $batchOrders[1]->fresh()?->customer_name);

        // CollectionDataSource & QueryBuilderDataSource endpoints
        $expectedElectronics = Product::query()->where('category', OrderCategory::Electronics->value)->count();

        $colRes = $this->table(ProductsCollectionTable::class)
            ->filter('category', 'electronics')
            ->get()
            ->assertOk()
            ->assertTotalCount($expectedElectronics);
        $this->assertContains($colRes->rows()[0]['cells']['tier'], ['core', 'pro', 'enterprise']);

        $qbRes = $this->table(ProductsQueryBuilderTable::class)
            ->filter('category', 'electronics')
            ->filter('is_active', 'true')
            ->get()
            ->assertOk();
        $this->assertGreaterThan(0, $qbRes->json('meta.total'));
        $this->assertContains($qbRes->rows()[0]['cells']['tier'], ['core', 'pro', 'enterprise']);
    }

    public function test_demo_extensions_response_cache_compare_rows_scheduled_exports_and_signed_public_embed(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $manager = $this->app->make(TabulaManager::class);
        $this->assertArrayHasKey('daily-orders-ops', $manager->scheduledExports());
        $this->assertArrayHasKey('weekly-completed-orders', $manager->scheduledExports());

        $this->get('/demo/extensions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Extensions', shouldExist: is_file(resource_path('js/Pages/Demo/Extensions.vue')))
                ->missing('embedUrl')
                ->missing('scheduledExportsPreview')
                ->where('extensionsTable.schema.capabilities.clipboard_copy', true)
            );

        $embedUrl = '';
        $this->get('/demo/public-embed')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$embedUrl): void {
                $page->component('Demo/PublicEmbed', shouldExist: is_file(resource_path('js/Pages/Demo/PublicEmbed.vue')))
                    ->where('demoNav.27.key', 'public-embed')
                    ->where('demoNav.27.active', true);

                $embedUrl = (string) $page->toArray()['props']['embedUrl'];
            });

        $this->assertStringContainsString('/demo/extensions/embed', $embedUrl);

        $this->get('/demo/scheduled-exports')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/ScheduledExports', shouldExist: is_file(resource_path('js/Pages/Demo/ScheduledExports.vue')))
                ->where('demoNav.28.key', 'scheduled-exports')
                ->where('demoNav.28.active', true)
                ->has('scheduledExportsPreview', 2)
                ->where('scheduledExportsPreview.0.key', 'daily-orders-ops')
                ->where('scheduledExportsPreview.1.key', 'weekly-completed-orders')
            );

        // Response caching & manual flush (authenticatable actor ensures deterministic session-independent cache key)
        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $this->actingAs($viewer);

        $warm = $this->getJson('/demo/extensions/data')->assertOk();
        $firstOrderNumber = (string) $warm->json('data.0.cells.order_number');
        $originalCustomer = (string) $warm->json('data.0.cells.customer_name');

        Order::query()->where('order_number', $firstOrderNumber)->update([
            'customer_name' => 'Flushed Name Update',
        ]);

        // Still serves cached response before flush
        $this->getJson('/demo/extensions/data')
            ->assertOk()
            ->assertJsonPath('data.0.cells.customer_name', $originalCustomer);

        $this->postJson('/demo/extensions/flush-cache')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->getJson('/demo/extensions/data')
            ->assertOk()
            ->assertJsonPath('data.0.cells.customer_name', 'Flushed Name Update');

        $this->post('/demo/extensions/flush-cache')
            ->assertRedirect('/demo/extensions')
            ->assertStatus(303);

        // CompareRowsAction bounds (2..4 rows)
        $fiveOrders = Order::query()->limit(5)->get()->all();

        $this->table(ExtensionsShowcaseTable::class)
            ->bulkAction('compare', [$fiveOrders[0]])
            ->assertUnprocessable();

        $this->table(ExtensionsShowcaseTable::class)
            ->bulkAction('compare', $fiveOrders)
            ->assertUnprocessable();

        $this->table(ExtensionsShowcaseTable::class)
            ->bulkAction('compare', [$fiveOrders[0], $fiveOrders[1]])
            ->assertActionSucceeded()
            ->baseResponse()
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('meta.min_rows', 2)
            ->assertJsonPath('meta.max_rows', 4);

        // Signed publicEmbed strips sensitive MaskedTextCell column & all mutations
        $this->getJson('/demo/extensions/embed')->assertForbidden();

        $embedPath = (string) preg_replace('#^https?://[^/]+#', '', $embedUrl);
        $embedRes = $this->getJson($embedPath)->assertOk();

        $embedColumnKeys = array_column($embedRes->json('schema.columns'), 'key');
        $this->assertNotContains('tax_id', $embedColumnKeys);
        $this->assertArrayNotHasKey('tax_id', $embedRes->json('data.0.cells'));
        $this->assertFalse($embedRes->json('schema.capabilities.row_selection'));
        $this->assertNull($embedRes->json('endpoints.set'));
        $this->assertNull($embedRes->json('endpoints.action'));

        // Tampering with the signed URL returns 403; sorting by sensitive column on a signed embed returns 422
        $separator = str_contains($embedPath, '?') ? '&' : '?';
        $this->getJson($embedPath.$separator.http_build_query([
            'sort' => 'tax_id',
            'direction' => 'asc',
        ]))->assertForbidden();

        $sensitiveSortUrl = ExtensionsShowcaseTable::signedEmbedUrl([
            'sort' => 'tax_id',
            'direction' => 'asc',
        ]);
        $sensitiveSortPath = (string) preg_replace('#^https?://[^/]+#', '', $sensitiveSortUrl);
        $this->getJson($sensitiveSortPath)->assertUnprocessable();
    }

    public function test_actions_download_manifest_neutralizes_csv_formulas_and_uses_rfc_escape(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $future = CarbonImmutable::now()->addDay();
        $payloads = [
            ['ORD-CSV-EQ', '=SUM(1,2)', $future->addMinutes(6)],
            ['ORD-CSV-PL', '+cmd|calc', $future->addMinutes(5)],
            ['ORD-CSV-MN', '-2+3', $future->addMinutes(4)],
            ['ORD-CSV-AT', '@SUM(A1:A2)', $future->addMinutes(3)],
            ['ORD-CSV-TB', "\tTAB_INJECT", $future->addMinutes(2)],
            ['ORD-CSV-CR', "\rCR_INJECT", $future->addMinute()],
            ['ORD-CSV-BS', 'Slash\\Test', $future],
        ];

        foreach ($payloads as [$orderNumber, $customerName, $orderedAt]) {
            Order::factory()->create([
                'order_number' => $orderNumber,
                'customer_name' => $customerName,
                'ordered_at' => $orderedAt,
            ]);
        }

        $response = $this->post('/demo/actions/action', [
            'scope' => 'table',
            'action' => 'download_manifest',
            'input' => [],
        ])->assertOk();

        $csv = $response->streamedContent();
        $stream = fopen('php://memory', 'r+b');
        $this->assertNotFalse($stream);
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        while (($line = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $rows[] = $line;
        }
        fclose($stream);

        $byOrderNumber = [];
        foreach ($rows as $row) {
            if (isset($row[0])) {
                $byOrderNumber[$row[0]] = $row;
            }
        }

        $this->assertSame("'=SUM(1,2)", $byOrderNumber['ORD-CSV-EQ'][1] ?? null);
        $this->assertSame("'+cmd|calc", $byOrderNumber['ORD-CSV-PL'][1] ?? null);
        $this->assertSame("'-2+3", $byOrderNumber['ORD-CSV-MN'][1] ?? null);
        $this->assertSame("'@SUM(A1:A2)", $byOrderNumber['ORD-CSV-AT'][1] ?? null);
        $this->assertSame("'\tTAB_INJECT", $byOrderNumber['ORD-CSV-TB'][1] ?? null);
        $this->assertSame("'\rCR_INJECT", $byOrderNumber['ORD-CSV-CR'][1] ?? null);
        $this->assertSame('Slash\\Test', $byOrderNumber['ORD-CSV-BS'][1] ?? null);
    }

    public function test_views_and_io_import_enforces_team_scoping_and_restores_soft_deleted_orders(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $europe = Team::query()->where('slug', 'europe')->firstOrFail();
        $this->assertNotSame($manager->team_id, $europe->id);

        $otherActive = Order::factory()->create([
            'team_id' => $europe->id,
            'order_number' => 'ORD-OTHER-ACTIVE',
            'customer_name' => 'Europe Active',
        ]);
        $otherTrashed = Order::factory()->create([
            'team_id' => $europe->id,
            'order_number' => 'ORD-OTHER-TRASHED',
            'customer_name' => 'Europe Trashed',
            'deleted_at' => now(),
        ]);
        $sameTrashed = Order::factory()->create([
            'team_id' => $manager->team_id,
            'order_number' => 'ORD-SAME-TRASHED',
            'customer_name' => 'Before Restore',
            'amount_cents' => 1500,
            'deleted_at' => now(),
        ]);
        $sameActive = Order::factory()->create([
            'team_id' => $manager->team_id,
            'order_number' => 'ORD-SAME-ACTIVE',
            'customer_name' => 'Before Upsert',
        ]);
        $nullTeamOrder = Order::factory()->create([
            'team_id' => null,
            'order_number' => 'ORD-NULL-TEAM',
            'customer_name' => 'Unassigned Before',
        ]);

        $this->actingAs($manager);

        // Cross-team active & soft-deleted order numbers fail validation cleanly
        $crossTeamCsv = implode("\n", [
            'order_number,customer_name,customer_email,category,status,items_count,amount_cents,currency,notes',
            '  ORD-OTHER-ACTIVE  ,Hijack Active,hijack1@tabula.test,software,pending,2,25000,USD,Cross team active',
            'ORD-OTHER-TRASHED,Hijack Trashed,hijack2@tabula.test,software,pending,2,25000,USD,Cross team trashed',
        ]);

        $crossPreview = $this->postJson('/demo/import-export/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('cross-team.csv', $crossTeamCsv),
        ])->assertOk();

        $this->assertSame(0, $crossPreview->json('valid_rows'));
        $this->assertSame(2, $crossPreview->json('invalid_rows'));
        $this->assertSame('order_number', $crossPreview->json('errors.0.field'));
        $this->assertSame('order_number', $crossPreview->json('errors.1.field'));

        $this->postJson('/demo/import-export/import', [
            'import_token' => (string) $crossPreview->json('import_token'),
            'mapping' => (array) $crossPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.1.order_number', 'rows.2.order_number']);

        $this->assertSame($europe->id, $otherActive->fresh()?->team_id);
        $this->assertSame('Europe Active', $otherActive->fresh()?->customer_name);
        $this->assertTrue(Order::withTrashed()->findOrFail($otherTrashed->id)->trashed());
        $this->assertSame($europe->id, Order::withTrashed()->findOrFail($otherTrashed->id)->team_id);

        // Same-team soft-deleted order restores & updates cleanly without SQL UNIQUE error;
        // active same-team order preserves non-null team_id; null-team order fills actor's team_id.
        $validCsv = implode("\n", [
            'order_number,customer_name,customer_email,category,status,items_count,amount_cents,currency,notes',
            '  ORD-SAME-TRASHED  ,Restored Customer,restored@tabula.test,software,processing,4,77700,USD,Restored via import',
            'ORD-SAME-ACTIVE,Upserted Customer,upserted@tabula.test,software,completed,3,33300,EUR,Updated via import',
            'ORD-NULL-TEAM,Claimed Customer,claimed@tabula.test,software,pending,1,11100,USD,Claimed null team',
        ]);

        $validPreview = $this->postJson('/demo/import-export/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('valid-upsert.csv', $validCsv),
        ])->assertOk();

        $this->assertSame(3, $validPreview->json('valid_rows'));
        $this->assertSame(0, $validPreview->json('invalid_rows'));

        $this->postJson('/demo/import-export/import', [
            'import_token' => (string) $validPreview->json('import_token'),
            'mapping' => (array) $validPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('ok', true);

        $restored = Order::query()->where('order_number', 'ORD-SAME-TRASHED')->firstOrFail();
        $this->assertSame($sameTrashed->id, $restored->id);
        $this->assertFalse($restored->trashed());
        $this->assertSame($manager->team_id, $restored->team_id);
        $this->assertSame('Restored Customer', $restored->customer_name);
        $this->assertSame(77700, $restored->amount_cents);

        $updatedActive = $sameActive->fresh();
        $this->assertSame($manager->team_id, $updatedActive?->team_id);
        $this->assertSame('Upserted Customer', $updatedActive?->customer_name);

        $claimed = $nullTeamOrder->fresh();
        $this->assertSame($manager->team_id, $claimed?->team_id);
        $this->assertSame('Claimed Customer', $claimed?->customer_name);

        // Defense-in-depth: handleRow also rejects cross-team mutation directly and preserves non-null team_id
        $handleRow = (new ImportExportOrdersTable)->import()?->getHandleRow();
        $this->assertNotNull($handleRow);

        $europeManager = User::factory()->create([
            'role' => UserRole::Manager,
            'team_id' => $europe->id,
        ]);
        $europeRequest = Request::create('/demo/import-export/import', 'POST');
        $europeRequest->setUserResolver(static fn (): User => $europeManager);

        try {
            $handleRow([
                'order_number' => 'ORD-SAME-ACTIVE',
                'customer_name' => 'Cross Team Direct',
                'customer_email' => 'direct@tabula.test',
                'category' => 'software',
                'status' => 'pending',
                'items_count' => 1,
                'amount_cents' => 1000,
                'currency' => 'USD',
                'notes' => null,
            ], $europeRequest, null);
            $this->fail('Expected ValidationException when handleRow targets another team order.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order_number', $e->errors());
        }

        $this->assertSame($manager->team_id, $sameActive->fresh()?->team_id);
    }

    public function test_extensions_compare_rows_only_references_defined_columns(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $table = $this->app->make(ExtensionsShowcaseTable::class);
        $definedColumnKeys = array_map(
            static fn ($column): string => $column->getKey(),
            $table->columns(),
        );

        $orders = Order::query()->limit(2)->get()->all();
        $compareRes = $this->table(ExtensionsShowcaseTable::class)
            ->bulkAction('compare', $orders)
            ->assertActionSucceeded()
            ->baseResponse();

        $compareColumns = $compareRes->json('meta.compare_columns');
        $this->assertIsArray($compareColumns);
        $this->assertNotContains('items_count', $compareColumns);
        $this->assertSame(
            ['order_number', 'customer_name', 'status', 'category', 'amount_cents', 'ordered_at'],
            $compareColumns,
        );

        foreach ($compareColumns as $columnKey) {
            $this->assertContains($columnKey, $definedColumnKeys);
        }
    }

    public function test_views_and_io_filter_layout_defaults_ignores_invalid_values_and_handles_sessionless_requests(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        // Null and sessionless requests resolve cleanly without throwing on ThemingShowcaseTable
        $table = new ThemingShowcaseTable;
        $this->assertSame(FilterLayout::Toolbar, $table->resolveFilterLayout(null));
        $this->assertSame(
            FilterLayout::Sidebar,
            $table->resolveFilterLayout(Request::create('/demo/theming', 'GET', ['filter_layout' => 'sidebar'])),
        );
        $this->assertSame(
            FilterLayout::Toolbar,
            $table->resolveFilterLayout(Request::create('/demo/theming/table')),
        );

        // Clean session defaults to toolbar on both page and /table
        $this->get('/demo/theming')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Theming', shouldExist: is_file(resource_path('js/Pages/Demo/Theming.vue')))
                ->where('filterLayout', 'toolbar')
                ->where('themingTable.schema.filter_layout', 'toolbar')
            );

        $this->getJson('/demo/theming/table')
            ->assertOk()
            ->assertJsonPath('schema.filter_layout', 'toolbar');

        $this->assertNull(session(ThemingShowcaseTable::SESSION_KEY));

        // Invalid query param on empty session does not persist and falls back to toolbar
        $this->get('/demo/theming?filter_layout=invalid')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Theming', shouldExist: is_file(resource_path('js/Pages/Demo/Theming.vue')))
                ->where('filterLayout', 'toolbar')
                ->where('themingTable.schema.filter_layout', 'toolbar')
            );
        $this->assertNull(session(ThemingShowcaseTable::SESSION_KEY));

        // Valid query param persists to session, and subsequent invalid query param preserves session value
        $this->get('/demo/theming?filter_layout=popover')->assertOk();
        $this->assertSame('popover', session(ThemingShowcaseTable::SESSION_KEY));

        $this->get('/demo/theming?filter_layout=not_a_layout')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Theming', shouldExist: is_file(resource_path('js/Pages/Demo/Theming.vue')))
                ->where('filterLayout', 'popover')
                ->where('themingTable.schema.filter_layout', 'popover')
            );
        $this->assertSame('popover', session(ThemingShowcaseTable::SESSION_KEY));

        $this->getJson('/demo/theming/table?filter_layout=not_a_layout')
            ->assertOk()
            ->assertJsonPath('schema.filter_layout', 'popover');

        // Sessionless Request still resolves cleanly even when container holds a sessioned request
        $this->assertSame(
            FilterLayout::Toolbar,
            $table->resolveFilterLayout(Request::create('/demo/theming/table')),
        );
    }

    public function test_details_and_querying_presentation_defaults_rejects_modal_and_handles_sessionless_requests(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        // Null and sessionless requests resolve cleanly without throwing
        $table = new DetailsAndQueryingTable;
        $this->assertSame(DetailPresentation::Inline, $table->resolvePresentation(null));
        $this->assertSame(
            DetailPresentation::SlideOver,
            $table->resolvePresentation(Request::create('/demo/details', 'GET', ['presentation' => 'slide_over'])),
        );
        $this->assertSame(
            DetailPresentation::Inline,
            $table->resolvePresentation(Request::create('/demo/details', 'GET', ['presentation' => 'modal'])),
        );
        $this->assertSame(
            DetailPresentation::Inline,
            $table->resolvePresentation(Request::create('/demo/details/data')),
        );

        // Clean session defaults to inline on both page and /data
        $this->get('/demo/details')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Details', shouldExist: is_file(resource_path('js/Pages/Demo/Details.vue')))
                ->where('presentation', 'inline')
                ->where('detailsTable.schema.row_component.props.presentation', 'inline')
            );

        $this->getJson('/demo/details/data')
            ->assertOk()
            ->assertJsonPath('schema.row_component.props.presentation', 'inline');

        $this->assertNull(session(DetailsAndQueryingTable::SESSION_KEY));

        // 'modal' and arbitrary invalid values are rejected and not stored in session
        $this->get('/demo/details?presentation=modal')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Details', shouldExist: is_file(resource_path('js/Pages/Demo/Details.vue')))
                ->where('presentation', 'inline')
                ->where('detailsTable.schema.row_component.props.presentation', 'inline')
            );
        $this->assertNull(session(DetailsAndQueryingTable::SESSION_KEY));

        // Allowlisted 'slide_over' persists, and subsequent 'modal' or invalid param preserves session value
        $this->get('/demo/details?presentation=slide_over')->assertOk();
        $this->assertSame('slide_over', session(DetailsAndQueryingTable::SESSION_KEY));

        $this->get('/demo/details?presentation=modal')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Details', shouldExist: is_file(resource_path('js/Pages/Demo/Details.vue')))
                ->where('presentation', 'slide_over')
                ->where('detailsTable.schema.row_component.props.presentation', 'slide_over')
            );
        $this->assertSame('slide_over', session(DetailsAndQueryingTable::SESSION_KEY));

        $this->getJson('/demo/details/data?presentation=bogus')
            ->assertOk()
            ->assertJsonPath('schema.row_component.props.presentation', 'slide_over');

        // Sessionless Request still resolves cleanly even when container holds a sessioned request
        $this->assertSame(
            DetailPresentation::Inline,
            $table->resolvePresentation(Request::create('/demo/details/data')),
        );
    }

    /**
     * Encode row keys using Tabula's configured encoder for tables mounted with explicit keys.
     *
     * @param  class-string<AbstractTable<mixed>>  $tableClass
     * @param  list<Order>  $orders
     * @return list<string>
     */
    private function encodeKeys(string $tableClass, array $orders): array
    {
        $table = $this->app->make($tableClass);
        $config = $table->resolveConfig();
        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $request = request();

        return array_map(
            static fn (Order $order): string => $encoder->encode(
                $order->id,
                $encoders->tableScope($table),
                $encoders->routeScope($table),
                $encoders->actorScope($request),
            ),
            $orders,
        );
    }
}
