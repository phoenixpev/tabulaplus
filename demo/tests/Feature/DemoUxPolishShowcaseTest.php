<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Tables\InlineEditingCatalogTable;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoUxPolishShowcaseTest extends TestCase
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

    public function test_local_svg_assets_exist_and_seeded_customers_use_offline_safe_paths(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        for ($i = 1; $i <= 8; $i++) {
            $path = public_path("images/demo/avatar-{$i}.svg");
            $this->assertFileExists($path);
            $contents = (string) file_get_contents($path);
            $withoutXmlns = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $contents);
            $this->assertStringContainsString('viewBox="0 0 120 120"', $contents);
            $this->assertStringNotContainsString('http://', $withoutXmlns);
            $this->assertStringNotContainsString('https://', $withoutXmlns);
        }

        for ($i = 1; $i <= 6; $i++) {
            $path = public_path("images/demo/order-cover-{$i}.svg");
            $this->assertFileExists($path);
            $contents = (string) file_get_contents($path);
            $withoutXmlns = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $contents);
            $this->assertStringContainsString('viewBox="0 0 640 360"', $contents);
            $this->assertStringNotContainsString('http://', $withoutXmlns);
            $this->assertStringNotContainsString('https://', $withoutXmlns);
        }

        $customers = Customer::withTrashed()->get();
        $this->assertCount(60, $customers);

        $nullCount = 0;
        $svgCount = 0;

        foreach ($customers as $customer) {
            if ($customer->avatar_url === null) {
                $nullCount++;

                continue;
            }

            $svgCount++;
            $this->assertMatchesRegularExpression('#^/images/demo/avatar-[1-8]\.svg$#', $customer->avatar_url);
            $this->assertFileExists(public_path(ltrim($customer->avatar_url, '/')));
        }

        $this->assertGreaterThan(0, $nullCount);
        $this->assertGreaterThan(0, $svgCount);
    }

    public function test_demo_components_emits_all_three_truncated_text_modes_and_saves_related_customer_company(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $inertiaPayload = null;
        $inlinePayload = null;

        $this->get('/demo/components')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$inertiaPayload): void {
                $page->component('Demo/Components', shouldExist: is_file(resource_path('js/Pages/Demo/Components.vue')))
                    ->has('componentsCatalogTable.schema.columns', 17);

                $inertiaPayload = $page->toArray()['props']['componentsCatalogTable'];
            });

        $this->get('/demo/inline-editing')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$inlinePayload): void {
                $page->component('Demo/InlineEditing', shouldExist: is_file(resource_path('js/Pages/Demo/InlineEditing.vue')))
                    ->has('inlineEditingTable.schema.columns', 13);

                $inlinePayload = $page->toArray()['props']['inlineEditingTable'];
            });

        $this->assertIsArray($inertiaPayload);
        $this->assertIsArray($inlinePayload);
        $columns = collect($inertiaPayload['schema']['columns'])->keyBy('key');
        $inlineColumns = collect($inlinePayload['schema']['columns'])->keyBy('key');

        $notesProps = $columns->get('notes')['component']['props'] ?? [];
        $this->assertSame('hover', $notesProps['full_text_display'] ?? null);
        $this->assertTrue($notesProps['info_button'] ?? false);
        $this->assertTrue($notesProps['tooltip'] ?? false);
        $this->assertSame(28, $notesProps['max_length'] ?? null);

        $shippingProps = $columns->get('shipping_instructions')['component']['props'] ?? [];
        $this->assertSame('popover', $shippingProps['full_text_display'] ?? null);
        $this->assertTrue($shippingProps['info_button'] ?? false);
        $this->assertSame(28, $shippingProps['max_length'] ?? null);
        $this->assertSame('Shipping Instructions', $shippingProps['modal_title'] ?? null);

        $termsProps = $columns->get('contract_terms')['component']['props'] ?? [];
        $this->assertSame('modal', $termsProps['full_text_display'] ?? null);
        $this->assertTrue($termsProps['info_button'] ?? false);
        $this->assertSame(28, $termsProps['max_length'] ?? null);
        $this->assertSame('Full Order Details', $termsProps['modal_title'] ?? null);

        $companyColumn = $inlineColumns->get('customer_company');
        $this->assertSame('tabula:editable-text', $companyColumn['component']['name'] ?? null);

        // Every serialized row exceeds max_length (28) on all 3 truncated text columns, even when DB notes is null
        $dataRes = $this->getJson('/demo/components/data?per_page=25')->assertOk();
        foreach ($dataRes->json('data') as $row) {
            $this->assertGreaterThan(28, mb_strlen((string) ($row['cells']['notes'] ?? '')));
            $this->assertGreaterThan(28, mb_strlen((string) ($row['cells']['shipping_instructions'] ?? '')));
            $this->assertGreaterThan(28, mb_strlen((string) ($row['cells']['contract_terms'] ?? '')));
        }

        // Inline editable customer_company on InlineEditingCatalogTable: Guest 403, Manager updates related Customer model and returns refreshed row
        $order = Order::query()->with('customer')->whereHas('customer')->firstOrFail();
        $originalCompany = $order->customer->company;

        $this->table(InlineEditingCatalogTable::class)
            ->interact($order, 'customer_company', 'update', ['value' => 'Blocked Corp'])
            ->assertForbidden();
        $this->assertSame($originalCompany, $order->customer->fresh()?->company);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(InlineEditingCatalogTable::class)
            ->interact($order, 'customer_company', 'update', ['value' => ''])
            ->assertUnprocessable();

        $updateRes = $this->table(InlineEditingCatalogTable::class)
            ->interact($order, 'customer_company', 'update', ['value' => 'Orbital Logistics Group'])
            ->assertOk();

        $this->assertSame('Orbital Logistics Group', $order->customer->fresh()?->company);
        $this->assertSame('Orbital Logistics Group', $updateRes->json('row.cells.customer_company'));
    }

    public function test_demo_actions_emits_ellipsis_row_actions_menu_and_bulk_workflows_pins_selected_rows(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $actionsSchema = null;

        $this->get('/demo/actions')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$actionsSchema): void {
                $page->component('Demo/Actions', shouldExist: is_file(resource_path('js/Pages/Demo/Actions.vue')));

                $actionsSchema = $page->toArray()['props']['actionsTable']['schema'];
            });

        $this->get('/demo/bulk-workflows')
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('Demo/BulkWorkflows', shouldExist: is_file(resource_path('js/Pages/Demo/BulkWorkflows.vue')))
                    ->where('bulkWorkflowsTable.schema.selection.pin_selected_rows', true);
            });

        $this->assertIsArray($actionsSchema);
        $rowActions = collect($actionsSchema['row_actions'])->keyBy('key');

        $this->assertSame(['mark_vip', 'open_detail', 'edit', 'more'], $rowActions->keys()->all());

        $ellipsisGroup = $rowActions->get('more');
        $this->assertSame('More', $ellipsisGroup['label'] ?? null);
        $this->assertSame('group', $ellipsisGroup['type'] ?? null);
        $this->assertSame('ellipsis', $ellipsisGroup['trigger_style'] ?? null);
        $this->assertTrue($ellipsisGroup['icon_only'] ?? false);

        $childKeys = array_column($ellipsisGroup['actions'] ?? [], 'key');
        $this->assertSame([
            'view_team_portal',
            'copy_order_number',
            'inspect_order_json',
            'download_receipt',
            'order_audit_logs',
            'toggle_shipped',
            'duplicate',
            'delete',
            'restore',
            'force_delete',
        ], $childKeys);
    }

    public function test_demo_orders_and_views_and_io_emit_fixed_url_history_mode_and_column_capabilities(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/demo/saved-views')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('viewsOrdersTable.schema.capabilities.column_resizing', true)
                ->where('viewsOrdersTable.schema.capabilities.column_ordering', true)
            );

        $this->get('/demo/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('showcase.url_history_mode')
                ->where('ordersTable.schema.url_history_mode', 'replace')
                ->where('ordersTable.schema.capabilities.column_resizing', true)
                ->where('ordersTable.schema.capabilities.column_ordering', true)
            );

        // URL history push/replace switching lives on /demo/paginated-pages; Orders ignores the query param.
        $this->get('/demo/orders?url_history_mode=push')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('showcase.url_history_mode')
                ->where('ordersTable.schema.url_history_mode', 'replace')
            );

        $this->getJson('/demo/orders/data?url_history_mode=push')
            ->assertOk()
            ->assertJsonPath('schema.url_history_mode', 'replace');
    }

    public function test_demo_view_modes_emits_local_covers_avatars_row_pinning_and_chronological_date_windows(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06T12:00:00Z'));

        $viewModesSchema = null;

        $this->get('/demo/view-modes')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$viewModesSchema): void {
                $page->component('Demo/ViewModes', shouldExist: is_file(resource_path('js/Pages/Demo/ViewModes.vue')));

                $viewModesSchema = $page->toArray()['props']['viewModesTable']['schema'];
            });

        $this->get('/demo/batch-editing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/BatchEditing', shouldExist: is_file(resource_path('js/Pages/Demo/BatchEditing.vue')))
                ->where('batchEditingTable.schema.capabilities.row_pinning', true)
            );

        $this->assertIsArray($viewModesSchema);
        $modesByKey = collect($viewModesSchema['view_modes'])->keyBy('key');
        $this->assertSame('cover_url', $modesByKey->get('grid')['props']['cover_column'] ?? null);
        $this->assertSame('ordered_at', $modesByKey->get('calendar')['props']['date_column'] ?? null);
        $this->assertSame('ordered_at', $modesByKey->get('timeline')['props']['start_date_column'] ?? null);

        $gridData = $this->getJson('/demo/view-modes/data?per_page=25')->assertOk();
        $hasLocalAvatar = false;
        $hasNullAvatarFallback = false;

        foreach ($gridData->json('data') as $row) {
            $coverUrl = $row['cells']['cover_url'] ?? null;
            $this->assertIsString($coverUrl);
            $this->assertMatchesRegularExpression('#^/images/demo/order-cover-[1-6]\.svg$#', $coverUrl);
            $this->assertFileExists(public_path(ltrim($coverUrl, '/')));

            $avatarProps = $row['_component_props']['customer_avatar'] ?? [];
            $imageUrl = $avatarProps['image_url'] ?? null;
            if ($imageUrl === null) {
                $hasNullAvatarFallback = true;
                $this->assertNotSame('', (string) ($avatarProps['initials'] ?? ''));
            } else {
                $hasLocalAvatar = true;
                $this->assertMatchesRegularExpression('#^/images/demo/avatar-[1-8]\.svg$#', $imageUrl);
                $this->assertFileExists(public_path(ltrim($imageUrl, '/')));
            }
        }

        $this->assertTrue($hasLocalAvatar);
        $this->assertTrue($hasNullAvatarFallback);

        // CalendarView & TimelineView emit meta.date_window and chronologically sorted rows across prev/current/next windows
        $calendarCurrent = $this->getJson('/demo/view-modes/data?mode=calendar')
            ->assertOk()
            ->assertJsonPath('meta.date_window.period', 'month')
            ->assertJsonPath('meta.date_window.date_column', 'ordered_at')
            ->assertJsonPath('meta.date_window.start', '2026-12-01')
            ->assertJsonPath('meta.date_window.end', '2026-12-31');

        $this->assertChronologicalOrderedAt($calendarCurrent->json('data'));
        $this->assertNotEmpty($calendarCurrent->json('data'));

        $nextStart = (string) $calendarCurrent->json('meta.date_window.next_start');
        $nextEnd = (string) $calendarCurrent->json('meta.date_window.next_end');
        $calendarNext = $this->getJson('/demo/view-modes/data?'.http_build_query([
            'mode' => 'calendar',
            'date_period' => 'month',
            'date_start' => $nextStart,
            'date_end' => $nextEnd,
        ]))
            ->assertOk()
            ->assertJsonPath('meta.date_window.start', '2027-01-01')
            ->assertJsonPath('meta.date_window.end', '2027-01-31');

        $this->assertChronologicalOrderedAt($calendarNext->json('data'));
        $this->assertNotEmpty($calendarNext->json('data'));

        $prevStart = (string) $calendarCurrent->json('meta.date_window.prev_start');
        $prevEnd = (string) $calendarCurrent->json('meta.date_window.prev_end');
        $calendarPrev = $this->getJson('/demo/view-modes/data?'.http_build_query([
            'mode' => 'calendar',
            'date_period' => 'month',
            'date_start' => $prevStart,
            'date_end' => $prevEnd,
        ]))
            ->assertOk()
            ->assertJsonPath('meta.date_window.start', '2026-11-01')
            ->assertJsonPath('meta.date_window.end', '2026-11-30');

        $this->assertChronologicalOrderedAt($calendarPrev->json('data'));
        $this->assertNotEmpty($calendarPrev->json('data'));

        $timelineCurrent = $this->getJson('/demo/view-modes/data?mode=timeline')
            ->assertOk()
            ->assertJsonPath('meta.date_window.period', 'month')
            ->assertJsonPath('meta.date_window.date_column', 'ordered_at');

        $this->assertChronologicalOrderedAt($timelineCurrent->json('data'));
        $this->assertNotEmpty($timelineCurrent->json('data'));

        $timelineQuarter = $this->getJson('/demo/view-modes/data?mode=timeline&date_period=quarter')
            ->assertOk()
            ->assertJsonPath('meta.date_window.period', 'quarter')
            ->assertJsonPath('meta.date_window.start', '2026-10-01')
            ->assertJsonPath('meta.date_window.end', '2026-12-31');

        $this->assertChronologicalOrderedAt($timelineQuarter->json('data'));
        $this->assertNotEmpty($timelineQuarter->json('data'));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assertChronologicalOrderedAt(array $rows): void
    {
        $previous = null;

        foreach ($rows as $row) {
            $orderedAt = $row['cells']['ordered_at'] ?? null;
            $this->assertIsString($orderedAt);
            $timestamp = CarbonImmutable::parse($orderedAt)->timestamp;

            if ($previous !== null) {
                $this->assertGreaterThanOrEqual($previous, $timestamp);
            }

            $previous = $timestamp;
        }
    }
}
