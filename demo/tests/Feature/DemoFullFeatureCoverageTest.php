<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Jobs\DemoAuditOrderJob;
use App\Mail\DemoOrderSummaryMail;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DemoOrderNotice;
use App\Tables\ActionsShowcaseTable;
use App\Tables\BatchEditingOrdersTable;
use App\Tables\BulkWorkflowsShowcaseTable;
use App\Tables\ComponentsCatalogTable;
use App\Tables\DetailsAndQueryingTable;
use App\Tables\ImportExportOrdersTable;
use App\Tables\InlineEditingCatalogTable;
use App\Tables\OrdersTable;
use App\Tables\QueryingShowcaseTable;
use App\Tables\ThemingShowcaseTable;
use App\Tables\ViewModesShowcaseTable;
use App\Tables\ViewsAndIoOrdersTable;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tabula\AbstractTable;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\FilterLayout;
use Tabula\Enums\QuickCreatePosition;
use Tabula\Enums\TimelineOrientation;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

final class DemoFullFeatureCoverageTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_demo_orders_covers_load_more_cursor_total_clamp_search_modes_density_theme_pins_and_multi_sort(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        Order::factory()->create([
            'order_number' => 'ORD-MATCH-ALPHA',
            'customer_name' => 'Aaron Alphabet',
            'shipped_at' => CarbonImmutable::parse('2026-11-01T10:00:00Z'),
            'status' => OrderStatus::Processing,
        ]);
        Order::factory()->create([
            'order_number' => 'XX-ORD-MATCH-ALPHA',
            'customer_name' => 'Zelda Omega',
            'shipped_at' => CarbonImmutable::parse('2026-11-02T10:00:00Z'),
            'status' => OrderStatus::Completed,
        ]);

        // LoadMore pagination + includeCursorTotal + cursor sort safety for relation/count/JSON sorts
        $loadMore1 = $this->getJson('/demo/orders/data?pagination_mode=load_more&per_page=10')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'load_more')
            ->assertJsonPath('meta.mode', 'load_more')
            ->assertJsonPath('meta.total', 240)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonCount(10, 'data');

        $loadMoreColumns = collect($loadMore1->json('schema.columns'))->keyBy('key');
        $this->assertFalse($loadMoreColumns->get('customer_name')['sortable']);
        $this->assertFalse($loadMoreColumns->get('items_count')['sortable']);
        $this->assertFalse($loadMoreColumns->get('is_priority')['sortable']);

        $nextCursor = (string) $loadMore1->json('meta.next_cursor');
        $this->assertNotSame('', $nextCursor);
        $loadMore2 = $this->getJson('/demo/orders/data?'.http_build_query([
            'pagination_mode' => 'load_more',
            'per_page' => 10,
            'cursor' => $nextCursor,
        ]))
            ->assertOk()
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonCount(10, 'data');
        $this->assertEmpty(array_intersect(
            array_column($loadMore1->json('data'), '_key'),
            array_column($loadMore2->json('data'), '_key'),
        ));

        // Cursor mode also exposes exact cursor total
        $this->getJson('/demo/orders/data?pagination_mode=cursor&per_page=10')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'cursor')
            ->assertJsonPath('meta.total', 240);

        // clampOutOfRangePage clamps page=999 down to last page (24) with non-empty tail rows
        $this->getJson('/demo/orders/data?page=999&per_page=10')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 24)
            ->assertJsonPath('meta.last_page', 24)
            ->assertJsonCount(10, 'data');

        // SearchMode: contains vs starts_with vs exact
        $this->getJson('/demo/orders/data?'.http_build_query([
            'search_mode' => 'contains',
            'search' => 'ORD-MATCH-ALPHA',
        ]))
            ->assertOk()
            ->assertJsonPath('schema.search.mode', 'contains')
            ->assertJsonCount(2, 'data');

        $this->getJson('/demo/orders/data?'.http_build_query([
            'search_mode' => 'starts_with',
            'search' => 'ORD-MATCH',
        ]))
            ->assertOk()
            ->assertJsonPath('schema.search.mode', 'starts_with')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-MATCH-ALPHA');

        $this->getJson('/demo/orders/data?'.http_build_query([
            'search_mode' => 'exact',
            'search' => 'ORD-MATCH',
        ]))
            ->assertOk()
            ->assertJsonPath('schema.search.mode', 'exact')
            ->assertJsonCount(0, 'data');

        $this->getJson('/demo/orders/data?'.http_build_query([
            'search_mode' => 'exact',
            'search' => 'ORD-MATCH-ALPHA',
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-MATCH-ALPHA');

        // Display toggles (multi_default_sort) + column features. Density, theme and auto_load_on_scroll moved to
        // /demo/theming and /demo/infinite-scroll, so Orders ignores those query params and keeps fixed defaults.
        $displayRes = $this->getJson('/demo/orders/data?density=spacious&theme=minimal&auto_load_on_scroll=1&multi_default_sort=1')
            ->assertOk()
            ->assertJsonPath('schema.default_density', 'comfortable')
            ->assertJsonPath('schema.auto_load_on_scroll', false)
            ->assertJsonPath('schema.default_sort', [
                ['column' => 'status', 'direction' => 'desc'],
                ['column' => 'ordered_at', 'direction' => 'asc'],
            ]);

        $cols = collect($displayRes->json('schema.columns'))->keyBy('key');
        $this->assertSame('left', $cols->get('order_number')['default_pin'] ?? null);
        $this->assertArrayNotHasKey('theme', $cols->get('order_number')['meta'] ?? []);
        $this->assertArrayNotHasKey('auto_load_on_scroll', $cols->get('order_number')['meta'] ?? []);
        $this->assertTrue($cols->get('order_number')['meta']['multi_default_sort'] ?? false);
        $this->assertSame('FX', $cols->get('amount_cents')['unit'] ?? null);
        $this->assertSame(0, $cols->get('items_count')['component']['props']['decimals'] ?? null);
        $this->assertSame(' pcs', $cols->get('items_count')['component']['props']['suffix'] ?? null);

        // DateColumn::highlightWhenPast highlights past shipped_at rows in _cell_meta
        $pastRow = $this->getJson('/demo/orders/data?'.http_build_query([
            'search_mode' => 'exact',
            'search' => 'ORD-MATCH-ALPHA',
        ]))->assertOk()->json('data.0');
        $this->assertSame('warning', $pastRow['_cell_meta']['shipped_at']['tone'] ?? null);
        $this->assertSame('Shipped date is in the past', $pastRow['_cell_meta']['shipped_at']['tooltip'] ?? null);

        // SortByRelation::belongsTo('customer', 'name') sorts ascending cleanly by related Customer::name
        $sortedCustomers = $this->getJson('/demo/orders/data?'.http_build_query([
            'sort' => [['column' => 'customer_name', 'direction' => 'asc']],
            'per_page' => 25,
        ]))->assertOk()->json('data');
        $firstCustomerName = Order::query()
            ->where('order_number', $sortedCustomers[0]['cells']['order_number'])
            ->with('customer')
            ->firstOrFail()
            ->customer
            ?->name;
        $lastCustomerName = Order::query()
            ->where('order_number', $sortedCustomers[count($sortedCustomers) - 1]['cells']['order_number'])
            ->with('customer')
            ->firstOrFail()
            ->customer
            ?->name;
        $this->assertLessThanOrEqual(0, strcmp((string) $firstCustomerName, (string) $lastCustomerName));

        // DemoOrdersShowcaseController validates & persists display options separately without altering 3-key SESSION_KEY;
        // removed density/theme/auto_load_on_scroll/url_history_mode inputs are ignored rather than persisted.
        $this->postJson(route('demo.orders.showcase'), ['search_mode' => 'fuzzy'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['search_mode']);

        $this->post(route('demo.orders.showcase'), [
            'pagination_mode' => 'load_more',
            'search_mode' => 'starts_with',
            'density' => 'compact',
            'theme' => 'minimal',
            'auto_load_on_scroll' => true,
            'url_history_mode' => 'push',
            'multi_default_sort' => true,
        ])
            ->assertStatus(303)
            ->assertSessionHas(OrdersTable::SESSION_KEY, [
                'pagination_mode' => 'load_more',
                'count_strategy' => 'exact',
                'transport_mode' => 'tanstack-query',
            ])
            ->assertSessionHas(OrdersTable::DISPLAY_SESSION_KEY, [
                'search_mode' => 'starts_with',
                'multi_default_sort' => true,
            ]);

        $this->get(route('demo.orders.page'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('showcase', [
                    'pagination_mode' => 'load_more',
                    'count_strategy' => 'exact',
                    'transport_mode' => 'tanstack-query',
                ])
                ->where('ordersTable.schema.pagination_mode', 'load_more')
                ->where('ordersTable.schema.default_density', 'comfortable')
                ->where('ordersTable.schema.auto_load_on_scroll', false)
                ->where('ordersTable.schema.url_history_mode', 'replace')
                ->where('ordersTable.schema.search.mode', 'starts_with')
            );
    }

    public function test_demo_components_covers_cell_props_confirm_undo_custom_messages_and_channel_cycle_interaction(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $componentsPayload = null;
        $this->get('/demo/components')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$componentsPayload): void {
                $page->component('Demo/Components', shouldExist: is_file(resource_path('js/Pages/Demo/Components.vue')))
                    ->has('componentsCatalogTable.schema.columns', 17);
                $componentsPayload = $page->toArray()['props']['componentsCatalogTable'];
            });

        $displayColumns = collect($componentsPayload['schema']['columns'])->keyBy('key');
        $this->assertSame('ID-', $displayColumns->get('order_number')['component']['props']['prefix'] ?? null);
        $this->assertSame(4, $displayColumns->get('order_number')['component']['props']['mask_tail'] ?? null);
        $this->assertSame('rounded', $displayColumns->get('customer_avatar')['component']['props']['shape'] ?? null);
        $this->assertTrue($displayColumns->get('team_link')['component']['props']['external'] ?? false);
        $this->assertFalse($displayColumns->get('team_link')['component']['props']['inertia'] ?? true);

        $inlinePayload = null;
        $this->get('/demo/inline-editing')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$inlinePayload): void {
                $page->component('Demo/InlineEditing', shouldExist: is_file(resource_path('js/Pages/Demo/InlineEditing.vue')))
                    ->has('inlineEditingTable.schema.columns', 13);
                $inlinePayload = $page->toArray()['props']['inlineEditingTable'];
            });

        $inlineColumns = collect($inlinePayload['schema']['columns'])->keyBy('key');
        $this->assertTrue($inlineColumns->get('customer_name')['component']['props']['multiline'] ?? false);
        $this->assertSame(5, $inlineColumns->get('items_count_edit')['component']['props']['step'] ?? null);
        $this->assertSame('2020-01-01', $inlineColumns->get('shipped_at')['component']['props']['min_date'] ?? null);
        $this->assertSame('2035-12-31', $inlineColumns->get('shipped_at')['component']['props']['max_date'] ?? null);
        $this->assertSame(
            'Update Amount?',
            $inlineColumns->get('amount_cents')['component']['interactions'][0]['confirm']['title'] ?? null,
        );

        // Order with zero tags still serializes TagListCell comma separator string fallback on ComponentsCatalogTable
        $team = Team::query()->orderBy('id')->firstOrFail();
        $untaggedOrder = Order::factory()->create([
            'team_id' => $team->id,
            'order_number' => 'ORD-COMP-NOTAGS',
            'customer_name' => 'Comma Tag Tester',
            'metadata' => ['channel' => 'web', 'priority_tier' => 'standard', 'warehouse' => 'us-east-1'],
        ]);
        $untaggedOrder->tags()->detach();

        $rowRes = $this->table(ComponentsCatalogTable::class)
            ->search('ORD-COMP-NOTAGS')
            ->get()
            ->assertOk()
            ->assertRowCount(1);
        $row = $rowRes->rows()[0];
        $this->assertSame(
            ['standard', 'web'],
            array_column($row['cells']['tags'], 'value'),
        );
        $this->assertStringStartsWith(
            'https://example.test/teams/',
            (string) ($row['_component_props']['team_link']['url'] ?? ''),
        );

        // Guest forbidden on cycle_channel
        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'channel_pill', 'cycle_channel')
            ->assertForbidden();

        // Manager interactions: custom messages, date min/max, confirm/undo amount_cents, and cycle_channel
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'customer_company', 'update', ['value' => ''])
            ->assertUnprocessable()
            ->baseResponse()
            ->assertJsonFragment(['Company name is required for billing.']);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'items_count_edit', 'update', ['value' => 0])
            ->assertUnprocessable()
            ->baseResponse()
            ->assertJsonFragment(['Order quantity must be at least 1 unit.']);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'items_count_edit', 'update', ['value' => 'not_numeric'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'shipped_at', 'update', ['value' => '2015-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'shipped_at', 'update', ['value' => '2026-12-10 09:30:00'])
            ->assertOk();
        $this->assertSame('2026-12-10', $untaggedOrder->fresh()?->shipped_at?->toDateString());

        $previousAmount = $untaggedOrder->amount_cents;
        $amountUpdateRes = $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder, 'amount_cents', 'update', ['value' => 88800])
            ->assertOk();
        $this->assertSame(88800, $untaggedOrder->fresh()?->amount_cents);
        $undoToken = (string) $amountUpdateRes->json('undo.token');
        $this->assertNotSame('', $undoToken);

        $this->postJson('/demo/inline-editing/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame($previousAmount, $untaggedOrder->fresh()?->amount_cents);

        // CustomCell::interaction('cycle_channel'): web -> api -> sales -> partner -> web
        foreach (['api', 'sales', 'partner', 'web'] as $expectedChannel) {
            $cycleRes = $this->table(InlineEditingCatalogTable::class)
                ->interact($untaggedOrder->fresh(), 'channel_pill', 'cycle_channel')
                ->assertOk();
            $this->assertSame($expectedChannel, $cycleRes->json('meta.channel'));
            $this->assertSame($expectedChannel, $untaggedOrder->fresh()?->metadata['channel'] ?? null);
        }

        $this->table(InlineEditingCatalogTable::class)
            ->interact($untaggedOrder->fresh(), 'channel_pill', 'cycle_channel', ['value' => 'invalid-channel'])
            ->assertUnprocessable();
    }

    public function test_demo_actions_covers_workflow_presets_queued_bulk_empty_state_menu_and_closure_cohort(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $pendingOne = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 25000,
            'customer_email' => 'alpha@tabula.test',
        ]);
        $pendingTwo = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 75000,
            'customer_email' => 'beta@tabula.test',
        ]);
        $pendingHighTwo = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 90000,
            'customer_email' => 'gamma@tabula.test',
        ]);
        $completedOrder = Order::factory()->create([
            'status' => OrderStatus::Completed,
            'currency' => 'USD',
            'amount_cents' => 30000,
        ]);

        // Schema checks with query toggles (?row_actions_menu=1, ?quick_create_position=top, ?cohort=closure)
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        // Guest empty_state action hidden & forbidden on execution
        $guestRes = $this->getJson('/demo/actions/data')->assertOk();
        $this->assertNull($guestRes->json('schema.empty_state.action'));
        $this->postJson('/demo/actions/action', [
            'scope' => 'table',
            'action' => 'create_sample_order',
            'input' => [],
        ])->assertForbidden();

        $this->actingAs($admin);
        $adminActionsSchemaRes = $this->getJson('/demo/actions/data?row_actions_menu=1&quick_create_position=top')
            ->assertOk()
            ->assertJsonPath('schema.row_actions_menu.enabled', true)
            ->assertJsonPath('schema.row_actions.0.key', 'row_actions_menu')
            ->assertJsonPath('schema.quick_create.position', 'top')
            ->assertJsonPath('schema.empty_state.action.key', 'create_sample_order');

        $qcFieldNames = array_column($adminActionsSchemaRes->json('schema.quick_create.fields'), 'name');
        $this->assertContains('ordered_at', $qcFieldNames);
        $this->assertContains('notes', $qcFieldNames);

        $createAction = collect($adminActionsSchemaRes->json('schema.header_actions'))->firstWhere('key', 'create');
        $serviceTierField = collect($createAction['fields'] ?? [])->firstWhere('name', 'service_tier');
        $this->assertSame('fulfillment_type', $serviceTierField['options_map']['field'] ?? null);

        $adminBulkSchemaRes = $this->getJson('/demo/bulk-workflows/data?cohort=closure')
            ->assertOk()
            ->assertJsonPath('schema.selection.match_columns', []);

        $bulkByKey = collect($adminBulkSchemaRes->json('schema.bulk_actions'))->keyBy('key');
        $this->assertArrayHasKey('bulk_queued_audit', $bulkByKey->all());
        $workflowGroup = $bulkByKey->get('workflow');
        $this->assertSame('group', $workflowGroup['type'] ?? null);
        $workflowKeys = array_column($workflowGroup['actions'] ?? [], 'key');
        $this->assertSame([
            'approve_orders',
            'sync_tags',
            'fulfill_pipeline',
            'dispatch_audit_job',
            'send_order_summary',
            'notify_order_owner',
            'dispatch_webhook',
        ], $workflowKeys);

        // Confirm schema check on PipelineAction
        $pipelineSchema = collect($workflowGroup['actions'])->firstWhere('key', 'fulfill_pipeline');
        $this->assertSame('Run Fulfillment Pipeline?', $pipelineSchema['confirm']['title'] ?? null);

        // Closure matchSelectedBy rejects mismatched tier_band (25000 standard vs 75000 enterprise)
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('bulk_edit', [$pendingOne, $pendingTwo], ['fields' => ['notes' => 'Cohort fail']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['keys']);

        // Matching enterprise tier_band (>= 50000 USD) succeeds
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('bulk_edit', [$pendingTwo, $pendingHighTwo], ['fields' => ['notes' => 'Cohort pass']])
            ->assertActionSucceeded();

        // CreateAction extended fields (date, checkbox, optionsMap select)
        $this->table(ActionsShowcaseTable::class)
            ->headerAction('create', [
                'order_number' => 'ORD-ACT-MAP-1',
                'customer_name' => 'Mapped Customer',
                'customer_email' => 'mapped@tabula.test',
                'category' => 'software',
                'items_count' => 2,
                'amount_cents' => 30000,
                'fulfillment_type' => 'standard',
                'service_tier' => 'insured',
                'shipped_at' => '2026-12-20',
                'vip_flag' => true,
            ])
            ->assertActionSucceeded();
        $mappedOrder = Order::query()->where('order_number', 'ORD-ACT-MAP-1')->firstOrFail();
        $this->assertSame('insured', $mappedOrder->metadata['service_tier'] ?? null);
        $this->assertSame('vip', $mappedOrder->metadata['priority_tier'] ?? null);
        $this->assertSame('2026-12-20', $mappedOrder->shipped_at?->toDateString());

        // QuickCreate date & textarea fields
        $this->table(ActionsShowcaseTable::class)
            ->set([
                'operation' => 'create_row',
                'values' => [
                    'order_number' => 'ORD-QC-EXT-1',
                    'customer_name' => 'Quick Notes Client',
                    'customer_email' => 'qc-ext@tabula.test',
                    'category' => 'electronics',
                    'items_count' => 4,
                    'amount_cents' => 52000,
                    'ordered_at' => '2026-12-01',
                    'notes' => 'Deliver before noon',
                ],
            ])
            ->assertStatus(201);
        $qcOrder = Order::query()->where('order_number', 'ORD-QC-EXT-1')->firstOrFail();
        $this->assertSame('2026-12-01', $qcOrder->ordered_at->toDateString());
        $this->assertSame('Deliver before noon', $qcOrder->notes);

        // Switch cohort back to default columns for subsequent bulk tests
        $this->getJson('/demo/bulk-workflows/data?cohort=columns')->assertOk();

        // EmptyState CTA action creates a sample order
        $beforeOrders = Order::query()->count();
        $this->postJson('/demo/actions/action', [
            'scope' => 'table',
            'action' => 'create_sample_order',
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame($beforeOrders + 1, Order::query()->count());

        // Sync run of JobAction writes AuditLog (executed before Queue::fake() activates)
        $auditOrder = Order::factory()->create(['status' => OrderStatus::Processing, 'currency' => 'USD']);
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('dispatch_audit_job', [$auditOrder], ['audit_note' => 'Recorded via job'])
            ->assertActionSucceeded();
        $this->assertTrue(AuditLog::query()->where('order_id', $auditOrder->id)->where('event', 'job_audited')->exists());

        // ApprovalAction: reject requires reason; valid approve/reject update status, notes, audit log & notification
        Notification::fake();
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('approve_orders', [$pendingOne], ['decision' => 'reject'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['input.reason']);

        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('approve_orders', [$pendingOne], [
                'decision' => 'reject',
                'reason' => 'Missing customs tax ID',
            ])
            ->assertActionSucceeded();
        $this->assertSame(OrderStatus::Cancelled, $pendingOne->fresh()?->status);
        $this->assertSame('Missing customs tax ID', $pendingOne->fresh()?->notes);
        $this->assertTrue(AuditLog::query()->where('order_id', $pendingOne->id)->where('event', 'order.reject')->exists());
        Notification::assertSentTo($admin, DemoOrderNotice::class);

        // Ineligible Completed row fails PipelineAction
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('fulfill_pipeline', [$completedOrder], ['pipeline_note' => 'Should fail'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['keys']);

        // PipelineAction succeeds transactionally on pendingTwo
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('fulfill_pipeline', [$pendingTwo], ['pipeline_note' => 'Auto-fulfilled by pipeline'])
            ->assertActionSucceeded();
        $this->assertSame(OrderStatus::Completed, $pendingTwo->fresh()?->status);
        $this->assertNotNull($pendingTwo->fresh()?->shipped_at);
        $this->assertTrue(AuditLog::query()->where('order_id', $pendingTwo->id)->where('event', 'pipeline.fulfilled')->exists());

        // RelationAction syncs tags
        $tags = Tag::query()->orderBy('id')->limit(2)->pluck('id')->map(static fn (int|string $id): string => (string) $id)->all();
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('sync_tags', [$pendingHighTwo], ['ids' => $tags])
            ->assertActionSucceeded();
        $this->assertCount(2, $pendingHighTwo->fresh('tags')->tags);

        // MailAction sends DemoOrderSummaryMail cleanly via array mailer
        Mail::fake();
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('send_order_summary', [$auditOrder], ['summary_note' => 'Enclosed receipt'])
            ->assertActionSucceeded();
        Mail::assertSent(DemoOrderSummaryMail::class, static fn (DemoOrderSummaryMail $mail): bool => $mail->hasTo($auditOrder->customer_email));

        // NotificationAction sends DemoOrderNotice cleanly
        Notification::fake();
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('notify_order_owner', [$auditOrder], ['notice_message' => 'Priority review'])
            ->assertActionSucceeded();
        Notification::assertSentTo($admin, DemoOrderNotice::class);

        // WebhookAction: Manager 403, Admin dispatches HMAC-signed POST via Http::fake()
        $this->actingAs($manager);
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('dispatch_webhook', [$auditOrder])
            ->assertForbidden();

        $this->actingAs($admin);
        Http::fake(['https://example.test/*' => Http::response(['received' => true], 200)]);
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('dispatch_webhook', [$auditOrder])
            ->assertActionSucceeded();
        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://example.test/webhooks/tabula-orders'
            && str_starts_with($req->header('X-Tabula-Signature')[0] ?? '', 'sha256='));

        // Queued dispatch tests: bulk_queued_audit (ExecutionMode::Queued) + JobAction DemoAuditOrderJob
        Queue::fake();
        $queuedTarget = Order::factory()->create(['status' => OrderStatus::Processing, 'currency' => 'USD']);
        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('bulk_queued_audit', [$queuedTarget])
            ->assertActionQueued();
        Queue::assertPushed(RunBulkActionJob::class);

        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('dispatch_audit_job', [$pendingHighTwo], ['audit_note' => 'Queue test'])
            ->assertActionSucceeded();
        Queue::assertPushed(DemoAuditOrderJob::class, static fn (DemoAuditOrderJob $job): bool => $job->orderId === $pendingHighTwo->id);
    }

    public function test_demo_views_and_io_covers_live_xlsx_export_import_migrations_drivers_and_preset_modifiers(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        $table = new ViewsAndIoOrdersTable;
        $this->assertSame(2, $table->schemaVersion());

        // ImportColumn::unique() is registered on ImportExportOrdersTable order_number
        $importTable = new ImportExportOrdersTable;
        $importColumns = collect($importTable->import()?->getColumns() ?? [])->keyBy(static fn ($col): string => $col->getKey());
        $orderNumberRules = $importColumns->get('order_number')->buildRules([], isUpsertKey: false);
        $this->assertNotEmpty(array_filter($orderNumberRules, static fn (mixed $rule): bool => $rule instanceof Unique));

        // schemaVersion + migrateSavedState remaps v1 legacy column aliases
        $migrated = $table->migrateSavedState([
            'filters' => ['total_cents' => ['min' => 500]],
            'sort' => [['column' => 'order_no', 'direction' => 'asc']],
            'columns' => [
                'visible' => ['order_no', 'customer', 'total_cents'],
                'order' => ['customer', 'order_no', 'total_cents'],
                'widths' => ['total_cents' => 180],
                'pinned' => ['left' => ['order_no'], 'right' => ['total_cents']],
            ],
        ], 1);
        $this->assertSame(['amount_cents' => ['min' => 500]], $migrated['filters']);
        $this->assertSame([['column' => 'order_number', 'direction' => 'asc']], $migrated['sort']);
        $this->assertSame(['order_number', 'customer_name', 'amount_cents'], $migrated['columns']['visible']);
        $this->assertSame(['customer_name', 'order_number', 'amount_cents'], $migrated['columns']['order']);
        $this->assertSame(['amount_cents' => 180], $migrated['columns']['widths']);
        $this->assertSame(['order_number'], $migrated['columns']['pinned']['left']);
        $this->assertSame(['amount_cents'], $migrated['columns']['pinned']['right']);

        // Persisted v1 tabula_saved_views record migrates cleanly when selected
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $v1ViewId = (string) Str::ulid();
        DB::table('tabula_saved_views')->insert([
            'id' => $v1ViewId,
            'table_name' => $table->name(),
            'owner_type' => $admin->getMorphClass(),
            'owner_id' => (string) $admin->id,
            'tenant_scope' => null,
            'schema_version' => 1,
            'name' => 'Legacy v1 View',
            'group' => null,
            'is_shared' => true,
            'is_locked' => false,
            'visible_to_roles' => null,
            'shared_with_users' => null,
            'shared_with_teams' => null,
            'is_default' => false,
            'state' => json_encode([
                'filters' => ['total_cents' => ['min' => 100]],
                'sort' => [['column' => 'order_no', 'direction' => 'desc']],
                'columns' => [
                    'visible' => ['order_no', 'customer', 'total_cents'],
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($admin);
        $migratedViewRes = $this->getJson('/demo/saved-views/data?'.http_build_query(['orders' => ['view' => $v1ViewId]]))
            ->assertOk()
            ->assertJsonPath('state.filters.amount_cents.min', 100)
            ->assertJsonPath('state.sort.0.column', 'order_number');

        $migratedSavedView = collect($migratedViewRes->json('dynamic.views'))->firstWhere('id', $v1ViewId);
        $this->assertNotNull($migratedSavedView);
        $this->assertSame(
            ['order_number', 'customer_name', 'amount_cents'],
            $migratedSavedView['state']['columns']['visible'] ?? null,
        );

        // preference_driver, state_driver, default_view & PresetView column modifiers on /demo/saved-views
        $driverRes = $this->getJson('/demo/saved-views/data?preference_driver=session&state_driver=database&default_view=high_value_usd')
            ->assertOk()
            ->assertJsonPath('schema.schema_version', 2)
            ->assertJsonPath('schema.preference_driver', 'session')
            ->assertJsonPath('schema.state_driver', 'database')
            ->assertJsonPath('state.view', 'preset:high_value_usd')
            ->assertJsonPath('state.filters.currency', 'USD');

        $presetById = collect($driverRes->json('dynamic.views'))->keyBy('id');
        $activePipeline = $presetById->get('preset:active_pipeline');
        $this->assertFalse($activePipeline['is_default'] ?? true);
        $this->assertIsArray($activePipeline['state']['columns']['visible'] ?? null);
        $this->assertIsArray($activePipeline['state']['columns']['order'] ?? null);
        $this->assertSame(150, $activePipeline['state']['columns']['widths']['order_number'] ?? null);

        // default_view=none clears active_pipeline preset default so state.view is null and rows are unfiltered
        $noneDefaultRes = $this->getJson('/demo/saved-views/data?default_view=none')
            ->assertOk();
        $this->assertNull($noneDefaultRes->json('state.view'));
        $this->assertSame([
            'status' => null,
            'category' => null,
            'currency' => null,
            'is_shipped' => null,
            'amount_cents' => null,
        ], $noneDefaultRes->json('state.filters'));
        $this->assertSame(Order::query()->count(), $noneDefaultRes->json('meta.total'));
        $noneActivePipeline = collect($noneDefaultRes->json('dynamic.views'))->firstWhere('id', 'preset:active_pipeline');
        $this->assertFalse($noneActivePipeline['is_default'] ?? true);

        // Switching back to default_view=active_pipeline restores active_pipeline as default
        $activeDefaultRes = $this->getJson('/demo/saved-views/data?default_view=active_pipeline')
            ->assertOk()
            ->assertJsonPath('state.view', 'preset:active_pipeline');
        $restoredActivePipeline = collect($activeDefaultRes->json('dynamic.views'))->firstWhere('id', 'preset:active_pipeline');
        $this->assertTrue($restoredActivePipeline['is_default'] ?? false);

        // export_mode=queued forces queued export even for a 1-row subset on /demo/import-export
        Queue::fake();
        $this->postJson('/demo/import-export/export?export_mode=queued', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'query' => [
                'filters' => ['status' => 'completed', 'currency' => 'KWD'],
            ],
        ])->assertStatus(202)->assertJsonPath('mode', 'queued');
        Queue::assertPushed(GenerateTableExportJob::class);

        // Live XLSX Export + XLSX Template + XLSX Import Round-Trip via OpenSpout on /demo/import-export
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $xlsxExport = $this->post('/demo/import-export/export?export_mode=auto', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'query' => [
                'filters' => ['status' => 'completed', 'currency' => 'EUR'],
            ],
        ])->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $xlsxExport->headers->get('Content-Type'),
        );

        $exportTmp = tempnam(sys_get_temp_dir(), 'tabula_test_export_').'.xlsx';
        file_put_contents($exportTmp, $xlsxExport->streamedContent());
        $exportSheets = $this->readXlsxSheetNames($exportTmp);
        @unlink($exportTmp);
        $this->assertContains('Ref_Customers', $exportSheets);
        $this->assertContains('Ref_Currencies', $exportSheets);

        // XLSX Import template contains Ref_Teams and Ref_Customers
        $templateRes = $this->get('/demo/import-export/import/template?format=xlsx')->assertOk();
        $templateTmp = tempnam(sys_get_temp_dir(), 'tabula_test_tpl_').'.xlsx';
        file_put_contents($templateTmp, $templateRes->streamedContent());
        $templateSheets = $this->readXlsxSheetNames($templateTmp);
        @unlink($templateTmp);
        $this->assertContains('Ref_Teams', $templateSheets);
        $this->assertContains('Ref_Customers', $templateSheets);

        // Live XLSX Upload -> Preview -> Commit
        $importTmp = tempnam(sys_get_temp_dir(), 'tabula_test_imp_').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($importTmp);
        $writer->addRow(Row::fromValues([
            'order_number',
            'customer_name',
            'customer_email',
            'category',
            'status',
            'items_count',
            'amount_cents',
            'currency',
            'notes',
            'team_slug',
        ]));
        $writer->addRow(Row::fromValues([
            'ORD-XLSX-1001',
            'Grace Hopper',
            'grace@tabula.test',
            'software',
            'processing',
            2,
            64000,
            'USD',
            'Valid XLSX row',
            'north-america',
        ]));
        $writer->addRow(Row::fromValues([
            'ORD-XLSX-BADTEAM',
            'Invalid Team',
            'badteam@tabula.test',
            'software',
            'pending',
            1,
            12000,
            'USD',
            'Invalid team slug',
            'nonexistent-team',
        ]));
        $writer->close();

        $xlsxUpload = new UploadedFile(
            $importTmp,
            'orders.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );

        $preview = $this->postJson('/demo/import-export/import/preview', ['file' => $xlsxUpload])->assertOk();
        @unlink($importTmp);

        $this->assertSame(1, $preview->json('valid_rows'));
        $this->assertSame(1, $preview->json('invalid_rows'));
        $this->assertSame('team_slug', $preview->json('errors.0.field'));

        $commit = $this->postJson('/demo/import-export/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => true,
        ])->assertOk();
        $this->assertSame(1, $commit->json('imported'));
        $this->assertSame(1, $commit->json('skipped'));
        $this->assertTrue(Order::query()->where('order_number', 'ORD-XLSX-1001')->exists());
    }

    public function test_demo_details_and_querying_covers_all_filters_structured_search_summaries_tabs_modals_eager_and_grouped(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06T12:00:00Z'));

        Order::factory()->create([
            'order_number' => 'ORD-DT-TODAY',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Electronics,
            'amount_cents' => 35000,
            'shipped_at' => CarbonImmutable::parse('2026-12-06T09:00:00Z'),
            'metadata' => ['priority_tier' => 'vip', 'channel' => 'api', 'warehouse' => 'us-east-1'],
        ]);
        Order::factory()->create([
            'order_number' => 'ORD-DT-YESTERDAY',
            'status' => OrderStatus::Processing,
            'category' => OrderCategory::Services,
            'amount_cents' => 280000,
            'shipped_at' => CarbonImmutable::parse('2026-12-05T14:00:00Z'),
            'metadata' => ['priority_tier' => 'standard', 'channel' => 'partner', 'warehouse' => 'eu-central-1'],
        ]);
        Order::factory()->create([
            'order_number' => 'ORD-DT-LASTMONTH',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Furniture,
            'amount_cents' => 42000,
            'shipped_at' => CarbonImmutable::parse('2026-11-15T10:00:00Z'),
            'metadata' => ['priority_tier' => 'express', 'channel' => 'sales', 'warehouse' => 'us-east-1'],
        ]);

        // Schema checks on QueryingShowcaseTable: all filters, all 8 DatePresets, summaries Both scopes
        $schemaRes = $this->getJson('/demo/querying/data')
            ->assertOk();
        $filtersByKey = collect($schemaRes->json('schema.filters'))->keyBy('key');
        $this->assertSame('callback', $filtersByKey->get('min_line_items')['type'] ?? null);
        $this->assertTrue($filtersByKey->get('currency')['async'] ?? false);
        $this->assertTrue($filtersByKey->get('category')['searchable'] ?? false);
        $this->assertSame(0, $filtersByKey->get('amount_cents')['min'] ?? null);
        $this->assertSame(50000, $filtersByKey->get('amount_cents')['max'] ?? null);
        $this->assertSame(5, $filtersByKey->get('amount_cents')['step'] ?? null);
        $this->assertSame(
            ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_quarter', 'year_to_date'],
            array_column($filtersByKey->get('shipped_at')['presets'] ?? [], 'value'),
        );

        $detailsSchemaRes = $this->getJson('/demo/details/data')->assertOk();
        $auditModalAction = collect($detailsSchemaRes->json('schema.row_actions'))->firstWhere('key', 'order_audit_logs');
        $this->assertSame('modal', $auditModalAction['modal']['presentation'] ?? null);

        // Summaries on amount_cents: Sum index 0 (filtered) + Average, Min, Max, CustomSummary(vip_share) in Both scopes
        $summaryList = $schemaRes->json('summaries.amount_cents');
        $this->assertSame('sum', $summaryList[0]['key'] ?? null);
        $summaryPairs = array_map(
            static fn (array $entry): string => "{$entry['key']}:{$entry['scope']}",
            $summaryList,
        );
        foreach (['avg:filtered', 'avg:page', 'min:filtered', 'min:page', 'max:filtered', 'max:page', 'vip_share:filtered', 'vip_share:page'] as $expectedPair) {
            $this->assertContains($expectedPair, $summaryPairs);
        }

        // CallbackFilter min_line_items=4
        $min4 = $this->table(QueryingShowcaseTable::class)
            ->filter('min_line_items', '4')
            ->get()
            ->assertOk();
        $this->assertNotEmpty($min4->rows());
        foreach ($min4->rows() as $r) {
            $this->assertGreaterThanOrEqual(4, $r['cells']['line_items_count']);
        }

        // Filter::jsonPath channel='api'
        $apiRows = $this->table(QueryingShowcaseTable::class)
            ->filter('channel', 'api')
            ->get()
            ->assertOk()
            ->rows();
        $this->assertNotEmpty($apiRows);
        foreach ($apiRows as $r) {
            $dbOrder = Order::query()->where('order_number', $r['cells']['order_number'])->firstOrFail();
            $this->assertSame('api', $dbOrder->metadata['channel'] ?? null);
        }

        // SelectFilter::optionsFromQuery currency returns distinct DB currencies
        $currencyOpts = $this->table(QueryingShowcaseTable::class)
            ->filterOptions('currency')
            ->assertOk()
            ->json('options');
        $this->assertSame(['EUR', 'JPY', 'KWD', 'USD'], array_column($currencyOpts, 'value'));

        // MultiSelectFilter searchable on category
        $catRows = $this->table(QueryingShowcaseTable::class)
            ->filter('category', ['electronics', 'services'])
            ->get()
            ->assertOk()
            ->rows();
        $this->assertNotEmpty($catRows);
        foreach ($catRows as $r) {
            $this->assertContains($r['cells']['category'], ['electronics', 'services']);
        }

        // DateRangeFilter::whereDate(true) across Today, Yesterday, LastMonth, ThisQuarter
        $todayRows = $this->table(QueryingShowcaseTable::class)
            ->filter('shipped_at', ['preset' => 'today'])
            ->get()
            ->assertOk()
            ->rows();
        $this->assertContains('ORD-DT-TODAY', array_column(array_column($todayRows, 'cells'), 'order_number'));

        $yesterdayRows = $this->table(QueryingShowcaseTable::class)
            ->filter('shipped_at', ['preset' => 'yesterday'])
            ->get()
            ->assertOk()
            ->rows();
        $this->assertContains('ORD-DT-YESTERDAY', array_column(array_column($yesterdayRows, 'cells'), 'order_number'));

        $lastMonthRows = $this->table(QueryingShowcaseTable::class)
            ->filter('shipped_at', ['preset' => 'last_month'])
            ->perPage(50)
            ->get()
            ->assertOk()
            ->rows();
        $this->assertContains('ORD-DT-LASTMONTH', array_column(array_column($lastMonthRows, 'cells'), 'order_number'));

        $quarterRows = $this->table(QueryingShowcaseTable::class)
            ->filter('shipped_at', ['preset' => 'this_quarter'])
            ->perPage(50)
            ->get()
            ->assertOk()
            ->rows();
        $this->assertNotEmpty($quarterRows);

        // NumberRangeFilter bounds (0..50000 step 5) + rejects > 50000
        $this->getJson('/demo/querying/data?'.http_build_query([
            'querying' => ['filters' => ['amount_cents' => ['min' => 30000, 'max' => 45000]]],
        ]))->assertOk();
        $this->getJson('/demo/querying/data?'.http_build_query([
            'querying' => ['filters' => ['amount_cents' => ['max' => 60000]]],
        ]))->assertUnprocessable();

        // Structured search chips: status:completed, -status:cancelled, amount_cents:>=50000
        $completedSearch = $this->table(QueryingShowcaseTable::class)
            ->search('status:completed')
            ->get()
            ->assertOk()
            ->rows();
        $this->assertNotEmpty($completedSearch);
        foreach ($completedSearch as $r) {
            $this->assertSame('completed', $r['cells']['status']);
        }

        $excludedCancelled = $this->table(QueryingShowcaseTable::class)
            ->search('-status:cancelled')
            ->perPage(25)
            ->get()
            ->assertOk()
            ->rows();
        $this->assertNotEmpty($excludedCancelled);
        foreach ($excludedCancelled as $r) {
            $this->assertNotSame('cancelled', $r['cells']['status']);
        }

        $highSearch = $this->table(QueryingShowcaseTable::class)
            ->search('amount_cents:>=50000')
            ->get()
            ->assertOk()
            ->rows();
        $this->assertNotEmpty($highSearch);
        foreach ($highSearch as $r) {
            $this->assertGreaterThanOrEqual(50000, $r['cells']['amount_cents']);
        }

        // TableTab high_value uses custom query, columns, and sort
        $highValueRes = $this->table(QueryingShowcaseTable::class)
            ->tab('high_value')
            ->get()
            ->assertOk();
        $this->assertNotEmpty($highValueRes->rows());
        foreach ($highValueRes->rows() as $r) {
            $this->assertGreaterThanOrEqual(250000, $r['cells']['amount_cents']);
        }
        $highTabSchema = collect($highValueRes->json('schema.tabs'))->firstWhere('key', 'high_value');
        $this->assertSame(['order_number', 'customer_name', 'status', 'amount_cents', 'ordered_at'], $highTabSchema['defaults']['columns'] ?? null);
        $this->assertSame([['column' => 'amount_cents', 'direction' => 'desc']], $highTabSchema['defaults']['sort'] ?? null);

        // RowDetail::tabs([...]) + nested ModalAction inspect_detail_json on DetailsAndQueryingTable
        $itemOrder = Order::query()->whereHas('items')->firstOrFail();
        $detailRes = $this->table(DetailsAndQueryingTable::class)
            ->rowDetails($itemOrder)
            ->assertOk();
        $tabSection = collect($detailRes->json('sections'))->firstWhere('type', 'tabs');
        $this->assertNotNull($tabSection);
        $this->assertSame(
            ['overview', 'line_items', 'audit_notes'],
            array_column($tabSection['data']['tabs'] ?? [], 'key'),
        );

        $itemOrderKey = $this->encodeKeys(DetailsAndQueryingTable::class, [$itemOrder])[0];
        $this->getJson('/demo/details/action/inspect_detail_json/modal?row_key='.urlencode($itemOrderKey))
            ->assertOk()
            ->assertJsonPath('payload.order_number', $itemOrder->order_number);

        // ExpandMode::Eager on DetailsAndQueryingTable & RowGroup::default(true) on QueryingShowcaseTable
        $eagerRes = $this->getJson('/demo/details/data?expand_mode=eager')
            ->assertOk()
            ->assertJsonPath('schema.row_component.props.mode', 'eager');
        $this->assertNotNull($eagerRes->json('data.0._component_props._row.detail'));

        $groupedRes = $this->getJson('/demo/querying/data?grouped=1')
            ->assertOk()
            ->assertJsonPath('state.group_by', 'status');
        $this->assertNotEmpty($groupedRes->json('groups'));
    }

    public function test_demo_view_modes_covers_grid_items_per_row_kanban_swimlanes_timeline_map_bottom_pin_mobile_lock_and_date_charts(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        // GridView itemsPerRow (2, 3, 4, 5) with rowsPerPageOptions [2,3,4,6] & defaultRowsPerPage(3) -> zero orphan cards
        foreach ([2, 3, 4, 5] as $cols) {
            $expectedPerPage = 3 * $cols;
            $gridRes = $this->getJson("/demo/view-modes/data?mode=grid&grid_cols={$cols}")
                ->assertOk()
                ->assertJsonPath('meta.grid_pagination.items_per_row', $cols)
                ->assertJsonPath('meta.grid_pagination.rows_per_page', 3)
                ->assertJsonPath('meta.grid_pagination.rows_per_page_options', [2, 3, 4, 6])
                ->assertJsonPath('meta.grid_pagination.items_per_page', $expectedPerPage)
                ->assertJsonCount($expectedPerPage, 'data');

            $gridModeSchema = collect($gridRes->json('schema.view_modes'))->firstWhere('key', 'grid');
            $this->assertSame($cols, $gridModeSchema['props']['items_per_row'] ?? null);
            $this->assertSame([2, 3, 4, 6], $gridModeSchema['props']['rows_per_page_options'] ?? null);
            $this->assertSame(3, $gridModeSchema['props']['default_rows_per_page'] ?? null);
        }

        // Kanban swimlaneBy('category')->perColumnLimit(8), TimelineView orientation toggle, MapView cluster + viewport filter
        $modesRes = $this->getJson('/demo/view-modes/data?timeline_orientation=vertical&mobile_cards=1')
            ->assertOk()
            ->assertJsonPath('schema.mobile_layout.mode', 'cards');

        $modesByKey = collect($modesRes->json('schema.view_modes'))->keyBy('key');
        $this->assertSame('category', $modesByKey->get('kanban')['props']['swimlane_by'] ?? null);
        $this->assertSame(8, $modesByKey->get('kanban')['props']['per_column_limit'] ?? null);
        $this->assertSame('vertical', $modesByKey->get('timeline')['props']['orientation'] ?? null);
        $this->assertTrue($modesByKey->get('map')['props']['cluster'] ?? false);
        $this->assertTrue($modesByKey->get('map')['props']['viewport_filtering'] ?? false);

        $this->getJson('/demo/view-modes/data?timeline_orientation=horizontal')
            ->assertOk();
        $horizontalModes = collect(
            $this->getJson('/demo/view-modes/data')->assertOk()->json('schema.view_modes'),
        )->keyBy('key');
        $this->assertSame('horizontal', $horizontalModes->get('timeline')['props']['orientation'] ?? null);

        // Hard lock toggle & pinRowWhen live on BatchEditingOrdersTable (/demo/batch-editing/data)
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);
        $this->getJson('/demo/batch-editing/data?hard_lock=1')
            ->assertOk()
            ->assertJsonPath('schema.locking.block_other_editors', true);
        $this->getJson('/demo/batch-editing/data?hard_lock=0')
            ->assertOk()
            ->assertJsonPath('schema.locking.block_other_editors', false);

        // pinRowWhen marks cancelled non-VIP orders as 'bottom' and VIP orders as 'top'
        $cancelledRowOrder = Order::factory()->create([
            'order_number' => 'ORD-PIN-BOT-1',
            'status' => OrderStatus::Cancelled,
            'metadata' => ['priority_tier' => 'standard', 'channel' => 'web', 'warehouse' => 'us-east-1'],
        ]);
        $pinnedBot = $this->table(BatchEditingOrdersTable::class)
            ->search($cancelledRowOrder->order_number)
            ->get()
            ->assertOk()
            ->rows()[0];
        $this->assertSame('bottom', $pinnedBot['_pinned'] ?? null);

        // ChartType::Line (monthly_avg_order_value, Aggregate::Avg, DateBucket::Month) & ChartType::Area (weekly_order_volume)
        $chartsRes = $this->table(ViewModesShowcaseTable::class)
            ->include('charts')
            ->get()
            ->assertOk();
        $charts = $chartsRes->json('charts');
        $this->assertArrayHasKey('monthly_avg_order_value', $charts);
        $this->assertSame('line', $charts['monthly_avg_order_value']['type'] ?? null);
        $this->assertSame('avg', $charts['monthly_avg_order_value']['meta']['aggregate'] ?? null);
        $this->assertSame('month', $charts['monthly_avg_order_value']['meta']['bucket'] ?? null);
        $this->assertNotEmpty($charts['monthly_avg_order_value']['values'] ?? []);
        $this->assertNotEmpty($charts['monthly_avg_order_value']['points'] ?? []);

        $this->assertArrayHasKey('weekly_order_volume', $charts);
        $this->assertSame('area', $charts['weekly_order_volume']['type'] ?? null);
        $this->assertSame('count', $charts['weekly_order_volume']['meta']['aggregate'] ?? null);
        $this->assertSame('week', $charts['weekly_order_volume']['meta']['bucket'] ?? null);
        $this->assertNotEmpty($charts['weekly_order_volume']['values'] ?? []);
        $this->assertNotEmpty($charts['weekly_order_volume']['points'] ?? []);

        // MapView filterByViewport(true) bounds filter scopes markers to coordinates window
        $usWestCustomer = Customer::factory()->create(['latitude' => 37.7749, 'longitude' => -122.4194]);
        $europeCustomer = Customer::factory()->create(['latitude' => 52.5200, 'longitude' => 13.4050]);
        $usOrder = Order::factory()->create(['customer_id' => $usWestCustomer->id, 'order_number' => 'ORD-MAP-US']);
        Order::factory()->create(['customer_id' => $europeCustomer->id, 'order_number' => 'ORD-MAP-EU']);

        $mapRes = $this->getJson('/demo/view-modes/data?'.http_build_query([
            'mode' => 'map',
            'per_page' => 50,
            'bounds' => ['south' => 30, 'west' => -130, 'north' => 45, 'east' => -115],
        ]))->assertOk();
        $mapOrderNumbers = array_column(array_column($mapRes->json('data'), 'cells'), 'order_number');
        $this->assertContains($usOrder->order_number, $mapOrderNumbers);
        $this->assertNotContains('ORD-MAP-EU', $mapOrderNumbers);
    }

    public function test_all_new_showcase_toggles_tolerate_sessionless_requests_and_invalid_values(): void
    {
        $ordersTable = new OrdersTable;
        $sessionlessOrdersReq = Request::create('/demo/orders', 'GET', [
            'search_mode' => 'bogus',
            'density' => 'bogus',
            'theme' => 'bogus',
            'auto_load_on_scroll' => 'not-bool',
            'multi_default_sort' => 'not-bool',
        ]);
        $display = $ordersTable->showcaseDisplayOptions($sessionlessOrdersReq);
        $this->assertSame(['search_mode' => 'contains', 'multi_default_sort' => false], $display);

        $actionsTable = new ActionsShowcaseTable;
        $sessionlessActionsReq = Request::create('/demo/actions', 'GET', [
            'quick_create_position' => 'invalid',
            'row_actions_menu' => 'not-bool',
        ]);
        $this->assertSame(QuickCreatePosition::Bottom, $actionsTable->resolveQuickCreatePosition($sessionlessActionsReq));
        $this->assertFalse($actionsTable->resolveRowActionsMenu($sessionlessActionsReq));

        $bulkTable = new BulkWorkflowsShowcaseTable;
        $this->assertSame('columns', $bulkTable->resolveCohortMode(Request::create('/demo/bulk-workflows', 'GET', ['cohort' => 'invalid'])));

        $viewsTable = new ViewsAndIoOrdersTable;
        $sessionlessViewsReq = Request::create('/demo/saved-views', 'GET', [
            'preference_driver' => 'invalid',
            'state_driver' => 'invalid',
            'default_view' => 'invalid',
        ]);
        $this->assertSame('database', $viewsTable->resolvePreferenceDriver($sessionlessViewsReq));
        $this->assertSame('url', $viewsTable->resolveStateDriver($sessionlessViewsReq));
        $this->assertSame('preset:active_pipeline', $viewsTable->defaultView($sessionlessViewsReq));
        $this->assertSame('active_pipeline', $viewsTable->resolveDefaultView($sessionlessViewsReq));
        $this->assertNull(
            $viewsTable->defaultView(Request::create('/demo/saved-views', 'GET', ['default_view' => 'none'])),
        );

        $importExportTable = new ImportExportOrdersTable;
        $this->assertSame(ExecutionMode::Auto, $importExportTable->resolveExportMode(Request::create('/demo/import-export', 'GET', ['export_mode' => 'invalid'])));

        $themingTable = new ThemingShowcaseTable;
        $this->assertSame(FilterLayout::Toolbar, $themingTable->resolveFilterLayout(Request::create('/demo/theming', 'GET', ['filter_layout' => 'invalid'])));

        $detailsTable = new DetailsAndQueryingTable;
        $sessionlessDetailsReq = Request::create('/demo/details', 'GET', [
            'expand_mode' => 'invalid',
        ]);
        $this->assertSame(ExpandMode::Lazy, $detailsTable->resolveExpandMode($sessionlessDetailsReq));

        $queryingTable = new QueryingShowcaseTable;
        $this->assertFalse($queryingTable->resolveGroupedDefault(Request::create('/demo/querying', 'GET', ['grouped' => 'not-bool'])));

        $viewModesTable = new ViewModesShowcaseTable;
        $sessionlessViewModesReq = Request::create('/demo/view-modes', 'GET', [
            'grid_cols' => '99',
            'timeline_orientation' => 'diagonal',
            'mobile_cards' => 'not-bool',
        ]);
        $this->assertSame(3, $viewModesTable->resolveGridCols($sessionlessViewModesReq));
        $this->assertSame(TimelineOrientation::Horizontal, $viewModesTable->resolveTimelineOrientation($sessionlessViewModesReq));
        $this->assertFalse($viewModesTable->resolveMobileCards($sessionlessViewModesReq));

        $batchTable = new BatchEditingOrdersTable;
        $this->assertFalse($batchTable->resolveHardLock(Request::create('/demo/batch-editing', 'GET', ['hard_lock' => 'not-bool'])));
    }

    /**
     * @return list<string>
     */
    private function readXlsxSheetNames(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $names = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $names[] = $sheet->getName();
            }
        } finally {
            $reader->close();
        }

        return $names;
    }

    /**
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
