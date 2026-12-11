<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Tables\ThemingShowcaseTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoThemingShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);

        parent::tearDown();
    }

    public function test_theming_page_renders_theming_table_composed_table_ejection_reference_and_nav(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Theming.vue'));
        $ejectingShouldExist = is_file(resource_path('js/Pages/Demo/Ejecting.vue'));
        $pluginShouldExist = is_file(resource_path('js/Pages/Demo/PluginCustomization.vue'));
        $props = [];
        $ejectingProps = [];

        $this->get('/demo/theming')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($shouldExist, &$props): void {
                $page->component('Demo/Theming', shouldExist: $shouldExist)
                    ->has('demoNav', 43)
                    ->where('demoNav.24.key', 'security')
                    ->where('demoNav.24.active', false)
                    ->where('demoNav.20', [
                        'key' => 'theming',
                        'group' => 'theming-dx',
                        'label' => 'CSS Tokens & Layout Presets',
                        'href' => '/demo/theming',
                        'description' => 'Live theme, dark mode, RTL, density & filter layouts',
                        'active' => true,
                    ])
                    ->where('demoNav.39.key', 'stress-test')
                    ->where('demoNav.39.active', false)
                    ->where('demoNav.1.key', 'infinite-scroll')
                    ->where('demoNav.1.active', false)
                    ->where('demoNav.3.key', 'unpaginated')
                    ->where('demoNav.3.active', false)
                    ->where('demoNav.37.key', 'ai-assistant')
                    ->where('demoNav.37.active', false)
                    ->where('filterLayout', 'toolbar')
                    ->where('themingTable.schema.name', 'theming_showcase')
                    ->where('themingTable.schema.inertia_prop', 'themingTable')
                    ->where('themingTable.schema.url_param_prefix', 'theming')
                    ->where('themingTable.schema.per_page_options', [6, 10, 25])
                    ->where('themingTable.schema.default_per_page', 6)
                    ->where('themingTable.endpoints.get', '/demo/theming/table')
                    ->where('themingTable.meta.per_page', 6)
                    ->has('themingTable.data', 6)
                    ->has('themingTable.schema.columns', 8)
                    ->has('themingTable.schema.filters', 3);

                $props = $page->toArray()['props'];
            });

        $this->get('/demo/plugin-customization')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($pluginShouldExist): void {
                $page->component('Demo/PluginCustomization', shouldExist: $pluginShouldExist)
                    ->where('demoNav.21.key', 'plugin-customization')
                    ->where('demoNav.21.active', true)
                    ->where('themingTable.schema.name', 'theming_showcase')
                    ->where('themingTable.schema.url_param_prefix', 'plugin')
                    ->where('themingTable.endpoints.get', '/demo/theming/table')
                    ->has('themingTable.data', 6);
            });

        $this->get('/demo/ejecting')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($ejectingShouldExist, &$ejectingProps): void {
                $page->component('Demo/Ejecting', shouldExist: $ejectingShouldExist)
                    ->where('demoNav.22.key', 'ejecting')
                    ->where('demoNav.22.active', true)
                    ->where('composedTable.schema.name', 'theming_showcase')
                    ->where('composedTable.schema.url_param_prefix', 'composed')
                    ->where('composedTable.schema.per_page_options', [6, 10, 25])
                    ->where('composedTable.schema.default_per_page', 6)
                    ->where('composedTable.endpoints.get', '/demo/theming/table')
                    ->where('composedTable.meta.per_page', 6)
                    ->has('composedTable.data', 6)
                    ->where('ejectionReference.publishCommand', 'php artisan vendor:publish --tag=tabula-components')
                    ->where('ejectionReference.diffCommand', 'php artisan tabula:diff-components --stat')
                    ->where('ejectionReference.diffComponentExample', 'php artisan tabula:diff-components --component=TableToolbar.vue')
                    ->where('ejectionReference.defaultEjectedDir', 'resources/js/vendor/tabula/components')
                    ->where('ejectionReference.packageComponentsAlias', '@tabula/components/*')
                    ->has('ejectionReference.steps', 3);

                $ejectingProps = $page->toArray()['props'];
            });

        $this->assertIsArray($props['themingTable'] ?? null);

        $columnsByKey = collect($props['themingTable']['schema']['columns'])->keyBy('key');
        $this->assertSame('tabula:code', $columnsByKey['order_number']['component']['name']);
        $this->assertSame('tabula:text', $columnsByKey['customer_name']['component']['name']);
        $this->assertSame('tabula:badge', $columnsByKey['status']['component']['name']);
        $this->assertSame('tabula:status-dot', $columnsByKey['category']['component']['name']);
        $this->assertSame(['electronics'], $columnsByKey['category']['component']['props']['pulse_values']);
        $this->assertSame('tabula:money', $columnsByKey['amount_cents']['component']['name']);
        $this->assertSame('tabula:number', $columnsByKey['items_count']['component']['name']);
        $this->assertSame('tabula:boolean', $columnsByKey['is_priority']['component']['name']);
        $this->assertSame('VIP', $columnsByKey['is_priority']['component']['props']['true_label']);
        $this->assertSame('Standard', $columnsByKey['is_priority']['component']['props']['false_label']);
        $this->assertSame('tabula:date', $columnsByKey['ordered_at']['component']['name']);

        $filtersByKey = collect($props['themingTable']['schema']['filters'])->keyBy('key');
        $this->assertEqualsCanonicalizing(['status', 'category', 'is_priority'], $filtersByKey->keys()->all());

        $this->assertSame('tabula:expandable-row', $props['themingTable']['schema']['row_component']['name']);
        $this->assertSame('lazy', $props['themingTable']['schema']['row_component']['props']['mode']);
        $this->assertSame('inline', $props['themingTable']['schema']['row_component']['props']['presentation']);

        $rowActions = collect($props['themingTable']['schema']['row_actions'])->keyBy('key');
        $this->assertArrayHasKey('preview', $rowActions->all());
        $this->assertSame('tabula:open-detail', $rowActions['preview']['frontend']['event']);
        $this->assertSame('inline', $rowActions['preview']['frontend']['data']['presentation']);

        $firstRowMeta = $props['themingTable']['data'][0]['meta'] ?? [];
        $this->assertNotEmpty($firstRowMeta['currency'] ?? null);
        $this->assertNotEmpty($firstRowMeta['customer_email'] ?? null);

        $this->assertStringContainsString(
            "ejectedDir: 'resources/js/vendor/tabula/components'",
            (string) ($ejectingProps['ejectionReference']['viteConfigSnippet'] ?? ''),
        );
    }

    public function test_theming_and_ejecting_pages_preserve_url_parameter_prefixes(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $props = [];
        $composedProps = [];

        $this->get('/demo/theming?'.http_build_query([
            'theming' => ['page' => 2],
        ]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props): void {
                $page->where('themingTable.state.page', 2)
                    ->where('themingTable.meta.current_page', 2);

                $props = $page->toArray()['props'];
            });

        $this->get('/demo/ejecting?'.http_build_query([
            'composed' => ['filters' => ['status' => OrderStatus::Pending->value]],
        ]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$composedProps): void {
                $page->where('composedTable.state.page', 1)
                    ->where('composedTable.meta.current_page', 1)
                    ->where('composedTable.state.filters.status', OrderStatus::Pending->value);

                $composedProps = $page->toArray()['props'];
            });

        $this->assertNull($props['themingTable']['state']['filters']['status'] ?? null);
        $this->assertNotEmpty($composedProps['composedTable']['data']);

        foreach ($composedProps['composedTable']['data'] as $row) {
            $this->assertSame(OrderStatus::Pending->value, $row['cells']['status']);
        }

        $themingKeys = array_column($props['themingTable']['data'], '_key');
        $firstPageProps = $this->get('/demo/theming')
            ->assertOk()
            ->original->getData()['page']['props'] ?? [];

        if (is_array($firstPageProps) && isset($firstPageProps['themingTable']['data'])) {
            $page1Keys = array_column($firstPageProps['themingTable']['data'], '_key');
            $this->assertSame([], array_intersect($page1Keys, $themingKeys));
        }
    }

    public function test_theming_table_endpoint_supports_pagination_search_filters_sorting_and_row_details(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $page1 = $this->getJson('/demo/theming/table?page=1')->assertOk();
        $page2 = $this->getJson('/demo/theming/table?page=2')->assertOk();

        $this->assertSame(1, $page1->json('meta.current_page'));
        $this->assertSame(6, $page1->json('meta.per_page'));
        $this->assertCount(6, $page1->json('data'));
        $this->assertSame(2, $page2->json('meta.current_page'));
        $this->assertCount(6, $page2->json('data'));
        $this->assertSame([], array_intersect(
            array_column($page1->json('data'), '_key'),
            array_column($page2->json('data'), '_key'),
        ));

        // Search across order_number / customer_name / category
        $targetOrder = Order::query()->where('category', OrderCategory::Electronics->value)->firstOrFail();
        $searchRes = $this->getJson('/demo/theming/table?'.http_build_query([
            'search' => $targetOrder->order_number,
        ]))->assertOk();

        $this->assertCount(1, $searchRes->json('data'));
        $this->assertSame($targetOrder->order_number, $searchRes->json('data.0.cells.order_number'));

        // Filters: status, category, is_priority
        $filteredRes = $this->getJson('/demo/theming/table?'.http_build_query([
            'filters' => [
                'status' => OrderStatus::Completed->value,
                'category' => OrderCategory::Software->value,
                'is_priority' => '1',
            ],
        ]))->assertOk();

        foreach ($filteredRes->json('data') as $row) {
            $this->assertSame(OrderStatus::Completed->value, $row['cells']['status']);
            $this->assertSame(OrderCategory::Software->value, $row['cells']['category']);
            $this->assertTrue($row['cells']['is_priority']);
        }

        $nonVipRes = $this->getJson('/demo/theming/table?'.http_build_query([
            'filters' => [
                'is_priority' => '0',
            ],
        ]))->assertOk();

        $this->assertNotEmpty($nonVipRes->json('data'));
        foreach ($nonVipRes->json('data') as $row) {
            $this->assertFalse($row['cells']['is_priority']);
        }

        // Sorting by is_priority desc puts VIP rows first
        $sortedVipDesc = $this->getJson('/demo/theming/table?'.http_build_query([
            'sort' => 'is_priority',
            'direction' => 'desc',
            'per_page' => 25,
        ]))->assertOk();

        $flagsDesc = array_map(
            static fn (array $row): bool => (bool) $row['cells']['is_priority'],
            $sortedVipDesc->json('data'),
        );
        $this->assertTrue($flagsDesc[0]);

        $seenStandard = false;
        foreach ($flagsDesc as $flag) {
            if (! $flag) {
                $seenStandard = true;
            } elseif ($seenStandard) {
                $this->fail('Expected all VIP rows before Standard rows when sorting is_priority:desc.');
            }
        }

        // Row details endpoint works for inline preview
        $firstRowKey = (string) $page1->json('data.0._key');
        $firstOrderNumber = (string) $page1->json('data.0.cells.order_number');

        $detailsRes = $this->getJson('/demo/theming/table/row/'.urlencode($firstRowKey).'/details')->assertOk();
        $this->assertSame("Order {$firstOrderNumber}", $detailsRes->json('heading'));
        $this->assertNotEmpty($detailsRes->json('sections'));

        // InteractsWithTables verification
        $this->table(ThemingShowcaseTable::class)
            ->filter('status', OrderStatus::Pending->value)
            ->get()
            ->assertOk()
            ->assertRowCount(6);
    }
}
