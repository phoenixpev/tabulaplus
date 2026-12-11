<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Tables\ActionsShowcaseTable;
use App\Tables\AuditAndCollaborationOrdersTable;
use App\Tables\AutomationOrdersTable;
use App\Tables\BatchEditingOrdersTable;
use App\Tables\BulkWorkflowsShowcaseTable;
use App\Tables\CollaborationOrdersTable;
use App\Tables\ComponentsCatalogTable;
use App\Tables\InlineEditingCatalogTable;
use App\Tables\QueryingShowcaseTable;
use App\Tables\ViewModesShowcaseTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

final class AdversarialDemoDeclutterContractTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);

        config(['database.connections.stress.database' => ':memory:']);
        DB::purge('stress');
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        DB::connection('stress')->disableQueryLog();
        DB::connection('stress')->flushQueryLog();

        parent::tearDown();
    }

    public function test_all_45_showcase_pages_enforce_nav_contract_pruned_props_prevent_lazy_loading_and_no_pii_leak(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        /** @var list<string> $taxIds */
        $taxIds = Customer::query()
            ->whereNotNull('tax_id')
            ->pluck('tax_id')
            ->filter(static fn (mixed $taxId): bool => is_string($taxId) && mb_strlen(trim($taxId)) >= 6)
            ->values()
            ->all();

        $this->assertNotEmpty($taxIds);

        // Page 1/45: /orders footer destination (zero demoNav items active)
        $ordersRes = $this->get('/orders')
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('Orders/Index')
                    ->has('demoNav', 43);

                /** @var list<array<string, mixed>> $nav */
                $nav = $page->toArray()['props']['demoNav'];
                $active = array_values(array_filter($nav, static fn (array $item): bool => (bool) ($item['active'] ?? false)));
                $this->assertCount(0, $active, '/orders must not mark any /demo/* nav item active.');
            });

        $this->assertNoPlaintextTaxIds($ordersRes->getContent(), $taxIds, '/orders');

        // Pages 2..44 of 45: all 43 /demo/* sidebar items across 7 topical groups
        $expectedNavPages = [
            ['key' => 'orders', 'group' => 'core', 'href' => '/demo/orders', 'component' => 'Demo/Orders', 'prop' => 'ordersTable', 'missing' => []],
            ['key' => 'infinite-scroll', 'group' => 'core', 'href' => '/demo/infinite-scroll', 'component' => 'Demo/InfiniteScroll', 'prop' => 'infiniteTable', 'missing' => []],
            ['key' => 'paginated-pages', 'group' => 'core', 'href' => '/demo/paginated-pages', 'component' => 'Demo/PaginatedPages', 'prop' => 'paginatedPagesTable', 'missing' => []],
            ['key' => 'unpaginated', 'group' => 'core', 'href' => '/demo/unpaginated', 'component' => 'Demo/Unpaginated', 'prop' => 'unpaginatedTable', 'missing' => ['unpaginatedStressTable', 'activeSlice']],
            ['key' => 'details', 'group' => 'core', 'href' => '/demo/details', 'component' => 'Demo/Details', 'prop' => 'detailsTable', 'missing' => ['queryingTable']],
            ['key' => 'querying', 'group' => 'core', 'href' => '/demo/querying', 'component' => 'Demo/Querying', 'prop' => 'queryingTable', 'missing' => ['detailsTable']],
            ['key' => 'data-sources', 'group' => 'core', 'href' => '/demo/data-sources', 'component' => 'Demo/DataSources', 'prop' => 'collectionProductsTable', 'missing' => ['queryBuilderProductsTable']],
            ['key' => 'prefill', 'group' => 'core', 'href' => '/demo/prefill', 'component' => 'Demo/Prefill', 'prop' => 'prefillTable', 'missing' => []],
            ['key' => 'headless', 'group' => 'core', 'href' => '/demo/headless', 'component' => 'Demo/Headless', 'prop' => 'headlessOrdersTable', 'missing' => []],
            ['key' => 'components', 'group' => 'cells-views', 'href' => '/demo/components', 'component' => 'Demo/Components', 'prop' => 'componentsCatalogTable', 'missing' => ['recentRevealLogs', 'inlineEditingTable']],
            ['key' => 'inline-editing', 'group' => 'cells-views', 'href' => '/demo/inline-editing', 'component' => 'Demo/InlineEditing', 'prop' => 'inlineEditingTable', 'missing' => ['componentsCatalogTable']],
            ['key' => 'actions', 'group' => 'cells-views', 'href' => '/demo/actions', 'component' => 'Demo/Actions', 'prop' => 'actionsTable', 'missing' => ['bulkWorkflowsTable']],
            ['key' => 'bulk-workflows', 'group' => 'cells-views', 'href' => '/demo/bulk-workflows', 'component' => 'Demo/BulkWorkflows', 'prop' => 'bulkWorkflowsTable', 'missing' => ['actionsTable']],
            ['key' => 'view-modes', 'group' => 'cells-views', 'href' => '/demo/view-modes', 'component' => 'Demo/ViewModes', 'prop' => 'viewModesTable', 'missing' => ['collectionProductsTable', 'queryBuilderProductsTable', 'batchEditingTable']],
            ['key' => 'batch-editing', 'group' => 'cells-views', 'href' => '/demo/batch-editing', 'component' => 'Demo/BatchEditing', 'prop' => 'batchEditingTable', 'missing' => ['viewModesTable']],
            ['key' => 'saved-views', 'group' => 'cells-views', 'href' => '/demo/saved-views', 'component' => 'Demo/SavedViews', 'prop' => 'viewsOrdersTable', 'missing' => ['filterLayout', 'customersTable', 'invoicesTable', 'importExportTable']],
            ['key' => 'linked-tables', 'group' => 'cells-views', 'href' => '/demo/linked-tables', 'component' => 'Demo/LinkedTables', 'prop' => 'customersTable', 'missing' => ['viewsOrdersTable']],
            ['key' => 'planning', 'group' => 'cells-views', 'href' => '/demo/planning', 'component' => 'Demo/Planning', 'prop' => 'planningWbsTable', 'missing' => []],
            ['key' => 'relationships', 'group' => 'relationships-io', 'href' => '/demo/relationships', 'component' => 'Demo/Relationships', 'prop' => 'relationshipsOrdersTable', 'missing' => ['relationshipsXlsxModesTable', 'importExportTable']],
            ['key' => 'import-export', 'group' => 'relationships-io', 'href' => '/demo/import-export', 'component' => 'Demo/ImportExport', 'prop' => 'importExportTable', 'missing' => ['relationshipsOrdersTable']],
            ['key' => 'theming', 'group' => 'theming-dx', 'href' => '/demo/theming', 'component' => 'Demo/Theming', 'prop' => 'themingTable', 'missing' => ['composedTable']],
            ['key' => 'plugin-customization', 'group' => 'theming-dx', 'href' => '/demo/plugin-customization', 'component' => 'Demo/PluginCustomization', 'prop' => 'themingTable', 'missing' => ['composedTable']],
            ['key' => 'ejecting', 'group' => 'theming-dx', 'href' => '/demo/ejecting', 'component' => 'Demo/Ejecting', 'prop' => 'composedTable', 'missing' => ['themingTable']],
            ['key' => 'extending', 'group' => 'theming-dx', 'href' => '/demo/extending', 'component' => 'Demo/Extending', 'prop' => 'extendingTable', 'missing' => []],
            ['key' => 'security', 'group' => 'enterprise-gov', 'href' => '/demo/security', 'component' => 'Demo/Security', 'prop' => 'policyTable', 'missing' => ['autoColumnsTable', 'cliCommands']],
            ['key' => 'realtime-and-hooks', 'group' => 'enterprise-gov', 'href' => '/demo/realtime-and-hooks', 'component' => 'Demo/RealtimeAndHooks', 'prop' => 'autoColumnsTable', 'missing' => ['policyTable', 'cliCommands']],
            ['key' => 'extensions', 'group' => 'enterprise-gov', 'href' => '/demo/extensions', 'component' => 'Demo/Extensions', 'prop' => 'extensionsTable', 'missing' => ['embedUrl', 'scheduledExportsPreview']],
            ['key' => 'public-embed', 'group' => 'enterprise-gov', 'href' => '/demo/public-embed', 'component' => 'Demo/PublicEmbed', 'prop' => 'embedUrl', 'missing' => ['extensionsTable', 'scheduledExportsPreview']],
            ['key' => 'scheduled-exports', 'group' => 'enterprise-gov', 'href' => '/demo/scheduled-exports', 'component' => 'Demo/ScheduledExports', 'prop' => 'scheduledExportsPreview', 'missing' => ['extensionsTable', 'embedUrl']],
            ['key' => 'cli-reference', 'group' => 'enterprise-gov', 'href' => '/demo/cli-reference', 'component' => 'Demo/CliReference', 'prop' => 'cliCommands', 'missing' => ['policyTable', 'autoColumnsTable']],
            ['key' => 'governance', 'group' => 'enterprise-gov', 'href' => '/demo/governance', 'component' => 'Demo/Governance', 'prop' => 'governanceOrdersTable', 'missing' => ['governanceApprovalsTable', 'approvalTelemetry']],
            ['key' => 'approvals', 'group' => 'enterprise-gov', 'href' => '/demo/approvals', 'component' => 'Demo/Approvals', 'prop' => 'governanceApprovalsTable', 'missing' => ['governanceOrdersTable', 'exportTelemetry']],
            ['key' => 'audit', 'group' => 'enterprise-gov', 'href' => '/demo/audit', 'component' => 'Demo/Audit', 'prop' => 'auditTable', 'missing' => ['collaborationTable', 'collaborationTelemetry']],
            ['key' => 'collaboration', 'group' => 'enterprise-gov', 'href' => '/demo/collaboration', 'component' => 'Demo/Collaboration', 'prop' => 'collaborationTable', 'missing' => ['auditTable', 'auditTelemetry']],
            ['key' => 'automation', 'group' => 'automation-ai', 'href' => '/demo/automation', 'component' => 'Demo/Automation', 'prop' => 'automationTable', 'missing' => ['dynamicSchemaTable', 'dynamicSchemaSummary']],
            ['key' => 'dynamic-schema', 'group' => 'automation-ai', 'href' => '/demo/dynamic-schema', 'component' => 'Demo/DynamicSchema', 'prop' => 'dynamicSchemaTable', 'missing' => ['automationTable', 'automationSummary']],
            ['key' => 'analytics', 'group' => 'automation-ai', 'href' => '/demo/analytics', 'component' => 'Demo/Analytics', 'prop' => 'analyticsTable', 'missing' => ['importSummary', 'importExportTable']],
            ['key' => 'ai-assistant', 'group' => 'automation-ai', 'href' => '/demo/ai-assistant', 'component' => 'Demo/AiAssistant', 'prop' => 'aiAssistantTable', 'missing' => ['aiObservabilitySummary', 'aiCapabilityConfig']],
            ['key' => 'ai-observability', 'group' => 'automation-ai', 'href' => '/demo/ai-observability', 'component' => 'Demo/AiObservability', 'prop' => 'aiObservabilitySummary', 'missing' => ['aiAssistantTable']],
            ['key' => 'stress-test', 'group' => 'scale', 'href' => '/demo/stress-test', 'component' => 'Demo/StressTest', 'prop' => 'datasetStats', 'missing' => ['wideMatrixTable', 'virtualizedTable', 'unpaginatedStressTable']],
            ['key' => 'scale-wide-matrix', 'group' => 'scale', 'href' => '/demo/scale/wide-matrix', 'component' => 'Demo/Scale/WideMatrix', 'prop' => 'datasetStats', 'missing' => ['stressTable', 'virtualizedTable', 'unpaginatedStressTable']],
            ['key' => 'scale-chaos-lab', 'group' => 'scale', 'href' => '/demo/scale/chaos-lab', 'component' => 'Demo/Scale/ChaosLab', 'prop' => 'datasetStats', 'missing' => ['stressTable', 'wideMatrixTable', 'virtualizedTable', 'unpaginatedStressTable']],
            ['key' => 'scale-virtualized', 'group' => 'scale', 'href' => '/demo/scale/virtualized', 'component' => 'Demo/Scale/Virtualized', 'prop' => 'datasetStats', 'missing' => ['stressTable', 'wideMatrixTable', 'unpaginatedStressTable']],
        ];

        $this->assertCount(43, $expectedNavPages);

        foreach ($expectedNavPages as $index => $spec) {
            $res = $this->get($spec['href'])
                ->assertOk()
                ->assertInertia(function (Assert $page) use ($expectedNavPages, $index, $spec): void {
                    $page->component($spec['component'])
                        ->has('demoNav', 43)
                        ->has($spec['prop']);

                    foreach ($spec['missing'] as $missingProp) {
                        $page->missing($missingProp);
                    }

                    /** @var list<array<string, mixed>> $nav */
                    $nav = $page->toArray()['props']['demoNav'];
                    $activeKeys = [];

                    foreach ($nav as $navIndex => $item) {
                        $this->assertSame($expectedNavPages[$navIndex]['key'], $item['key']);
                        $this->assertSame($expectedNavPages[$navIndex]['group'], $item['group']);
                        $this->assertSame($expectedNavPages[$navIndex]['href'], $item['href']);
                        $this->assertArrayNotHasKey('status', $item);
                        $this->assertArrayNotHasKey('milestone', $item);

                        if ((bool) ($item['active'] ?? false)) {
                            $activeKeys[] = $item['key'];
                        }
                    }

                    $this->assertSame(
                        [$spec['key']],
                        $activeKeys,
                        sprintf('Route %s (#%d) must have exactly itself active in demoNav.', $spec['href'], $index),
                    );
                });

            $this->assertNoPlaintextTaxIds($res->getContent(), $taxIds, $spec['href']);
        }

        // Page 45/45: /demo/teams/{team:slug}/orders keeps only 'details' (#4) active in demoNav
        $teamRes = $this->get('/demo/teams/europe/orders')
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('Demo/TeamOrders')
                    ->has('teamOrdersTable')
                    ->has('team')
                    ->has('allTeams')
                    ->has('demoNav', 43);

                /** @var list<array<string, mixed>> $nav */
                $nav = $page->toArray()['props']['demoNav'];
                $active = array_values(array_filter($nav, static fn (array $item): bool => (bool) ($item['active'] ?? false)));
                $this->assertCount(1, $active);
                $this->assertSame('details', $active[0]['key']);
            });

        $this->assertNoPlaintextTaxIds($teamRes->getContent(), $taxIds, '/demo/teams/europe/orders');
    }

    public function test_legacy_302_redirects_helper_aliases_and_all_17_api_table_endpoints_remain_intact(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Artisan::call('demo:seed-stress', [
            '--rows' => 20,
            '--fresh' => true,
            '--chunk' => 50,
        ]);

        // Root + 6 legacy combined-slug redirects
        $redirects = [
            '/' => '/demo/orders',
            '/demo/enterprise' => '/demo/security',
            '/demo/views-and-io' => '/demo/saved-views',
            '/demo/details-and-querying' => '/demo/details',
            '/demo/audit-and-collaboration' => '/demo/audit',
            '/demo/automation-and-schema' => '/demo/automation',
            '/demo/analytics-and-ingestion' => '/demo/analytics',
        ];

        foreach ($redirects as $legacy => $canonical) {
            $res = $this->get($legacy)->assertStatus(302);
            $location = (string) $res->headers->get('Location');
            $this->assertTrue(
                $location === $canonical || str_ends_with($location, $canonical),
                sprintf('Expected redirect %s -> %s, got %s', $legacy, $canonical, $location),
            );
        }

        // Legacy + canonical non-page helper aliases
        $legacyIdemp = $this->postJson('/demo/enterprise/idempotency-test', [], ['Idempotency-Key' => 'adv-idemp-legacy'])->assertOk();
        $canonicalIdemp = $this->postJson('/demo/security/idempotency-test', [], ['Idempotency-Key' => 'adv-idemp-canon'])->assertOk();
        $this->assertSame(array_keys($canonicalIdemp->json()), array_keys($legacyIdemp->json()));

        $legacyObs = $this->getJson('/demo/enterprise/observability')->assertOk();
        $canonicalObs = $this->getJson('/demo/realtime-and-hooks/observability')->assertOk();
        $this->assertSame(array_keys($canonicalObs->json()), array_keys($legacyObs->json()));

        // Flush cache supports both JSON and Inertia 303 redirect
        $this->postJson('/demo/extensions/flush-cache')
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->post('/demo/extensions/flush-cache')
            ->assertStatus(303)
            ->assertRedirect('/demo/extensions');

        // All 17 preserved API-only Route::table(...) endpoints remain directly fetchable
        $apiEndpoints = [
            '/demo/infinite-scroll/orders',
            '/demo/unpaginated/orders',
            '/demo/unpaginated/stress-slice',
            '/demo/view-modes/products-collection',
            '/demo/view-modes/products-query-builder',
            '/demo/views-and-io/customers',
            '/demo/views-and-io/invoices',
            '/demo/relationships/notes',
            '/demo/relationships/labels',
            '/demo/relationships/nested-products',
            '/demo/relationships/xlsx-modes',
            '/demo/theming/table',
            '/demo/enterprise/auto-columns',
            '/demo/governance/approvals',
            '/demo/stress-test/shipments',
            '/demo/stress-test/wide-matrix',
            '/demo/stress-test/virtualized',
        ];

        $this->assertCount(17, $apiEndpoints);

        foreach ($apiEndpoints as $endpoint) {
            $this->getJson($endpoint)
                ->assertOk()
                ->assertJsonStructure(['schema', 'data']);
        }
    }

    public function test_split_table_isolation_boundaries_prevent_cross_feature_bleed(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        /** @var Order $order */
        $order = Order::query()->with(['customer', 'team'])->orderBy('id')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();

        // 1. Components vs InlineEditing: ComponentsCatalogTable is strictly read-only display cells
        $componentsSchema = $this->getJson('/demo/components/data')->assertOk()->json('schema');
        $componentColKeys = array_column($componentsSchema['columns'], 'key');
        $this->assertNotContains('tax_id', $componentColKeys);
        $this->assertNotContains('channel_pill', $componentColKeys);
        $this->assertNotContains('customer_company', $componentColKeys);

        $compKey = $this->encodeRowKey(ComponentsCatalogTable::class, $order);
        $this->postJson('/demo/components/set', [
            'operation' => 'component_interaction',
            'row_key' => $compKey,
            'column' => 'tax_id',
            'interaction' => 'reveal',
        ])->assertNotFound();

        // Guest and Viewer cannot trigger QuantityStepper or MaskedTextCell reveal on InlineEditingCatalogTable
        $inlineKey = $this->encodeRowKey(InlineEditingCatalogTable::class, $order);
        auth()->logout();
        $this->postJson('/demo/inline-editing/set', [
            'operation' => 'component_interaction',
            'row_key' => $inlineKey,
            'column' => 'items_count',
            'interaction' => 'increment',
            'payload' => [],
        ])->assertForbidden();

        $this->actingAs($viewer);
        $this->postJson('/demo/inline-editing/set', [
            'operation' => 'component_interaction',
            'row_key' => $inlineKey,
            'column' => 'items_count',
            'interaction' => 'increment',
            'payload' => [],
        ])->assertForbidden();

        $this->postJson('/demo/inline-editing/set', [
            'operation' => 'component_interaction',
            'row_key' => $inlineKey,
            'column' => 'tax_id',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertForbidden();

        // Break-glass reveal endpoint belongs to Audit, not InlineEditing (anti-oracle 404)
        $this->postJson('/demo/inline-editing/reveal', [
            'row_key' => $inlineKey,
            'column' => 'tax_id',
        ])->assertNotFound();

        // 2. Actions vs BulkWorkflows: ActionsShowcaseTable has no row selection or bulk actions
        $actionsSchema = $this->getJson('/demo/actions/data')->assertOk()->json('schema');
        $this->assertFalse((bool) ($actionsSchema['capabilities']['row_selection'] ?? false));
        $this->assertSame([], $actionsSchema['bulk_actions'] ?? []);

        $this->actingAs($manager);
        $this->table(ActionsShowcaseTable::class)
            ->bulkAction('bulk_expedite', [$order], ['courier' => 'UPS'])
            ->assertNotFound();

        $this->table(BulkWorkflowsShowcaseTable::class)
            ->bulkAction('bulk_edit', [$order], [])
            ->assertUnprocessable();

        // 3. Details vs Querying: Details omits tabs/column_groups/reorder; Querying handles 0-row vip_share without DivisionByZero
        $detailsSchema = $this->getJson('/demo/details/data')->assertOk()->json('schema');
        $this->assertSame([], $detailsSchema['tabs'] ?? []);
        $this->assertSame([], $detailsSchema['column_groups'] ?? []);
        $this->assertFalse((bool) ($detailsSchema['capabilities']['reorder'] ?? false));

        $zeroMatchRes = $this->getJson('/demo/querying/data?'.http_build_query([
            'querying' => ['search' => 'NO_SUCH_ORDER_ADVERSARIAL_999999'],
        ]))->assertOk();
        $this->assertSame([], $zeroMatchRes->json('data'));
        $vipEntries = array_values(array_filter(
            $zeroMatchRes->json('summaries.amount_cents') ?? [],
            static fn (array $entry): bool => ($entry['key'] ?? null) === 'vip_share',
        ));
        $this->assertCount(2, $vipEntries);
        foreach ($vipEntries as $vipEntry) {
            $this->assertSame('0.0%', $vipEntry['value']);
        }

        $queryingTable = app(QueryingShowcaseTable::class);
        $this->assertFalse($queryingTable->resolveGroupedDefault(Request::create('/demo/querying', 'GET', ['grouped' => 'not-a-bool'])));

        // 4. ViewModes vs BatchEditing: ViewModes rejects batch editing; BatchEditing enforces transactional rollback + pin priority
        $viewModesSchema = $this->getJson('/demo/view-modes/data')->assertOk()->json('schema');
        $this->assertFalse((bool) ($viewModesSchema['capabilities']['batch_cell_editing'] ?? false));
        $this->assertFalse((bool) ($viewModesSchema['capabilities']['row_pinning'] ?? false));

        $vmKey = $this->encodeRowKey(ViewModesShowcaseTable::class, $order);
        $this->postJson('/demo/view-modes/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $vmKey,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Should Not Edit'],
                ],
            ],
        ])->assertNotFound();

        $orders = Order::query()->orderBy('id')->limit(2)->get();
        $firstOrder = $orders[0];
        $secondOrder = $orders[1];
        $originalFirstName = $firstOrder->customer_name;
        $otherUser = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $batchTable = app(BatchEditingOrdersTable::class);
        $encoders = app(RowKeyEncoderManager::class);
        $batchConfig = $batchTable->resolveConfig();
        $encoder = $encoders->encoder($batchConfig->getRowKeyEncoder());
        $tableScope = $encoders->tableScope($batchTable);
        $routeScope = $encoders->routeScope($batchTable);

        $batchKey0 = $encoder->encode($firstOrder->id, $tableScope, $routeScope);
        $batchKey1 = $encoder->encode($secondOrder->id, $tableScope, $routeScope);

        // Lock secondOrder by another user and enable hard_lock via query; transactional batch must roll back firstOrder too
        $lockReq = Request::create('/demo/batch-editing/set', 'POST');
        $lockReq->setUserResolver(static fn (): User => $otherUser);
        app(RowLockManager::class)->acquire($batchTable->name(), $secondOrder->id, $lockReq, 60, true);

        $this->actingAs($manager);
        $txConflict = $this->postJson('/demo/batch-editing/set?hard_lock=1', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $batchKey0,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Transactional Should Rollback'],
                ],
                [
                    'row_key' => $batchKey1,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Blocked By Other Lock'],
                ],
            ],
        ])->assertStatus(409);

        $this->assertFalse((bool) $txConflict->json('ok'));
        $this->assertSame($originalFirstName, $firstOrder->fresh()?->customer_name);

        // Invalid hard_lock query string does not throw
        $this->assertFalse($batchTable->resolveHardLock(Request::create('/demo/batch-editing', 'GET', ['hard_lock' => 'invalid'])));

        // Pin precedence: vip + cancelled pins 'top' (vip wins); non-vip + cancelled pins 'bottom'
        $vipCancelled = Order::factory()->create([
            'order_number' => 'ORD-PIN-VIP-CANCEL',
            'status' => 'cancelled',
            'metadata' => ['priority_tier' => 'vip'],
        ]);
        $stdCancelled = Order::factory()->create([
            'order_number' => 'ORD-PIN-STD-CANCEL',
            'status' => 'cancelled',
            'metadata' => ['priority_tier' => 'standard'],
        ]);

        $pinnedRowsRes = $this->getJson('/demo/batch-editing/data?'.http_build_query([
            'batch_edit' => ['search' => 'ORD-PIN-'],
        ]))->assertOk();

        $pinPositions = [];
        foreach ($pinnedRowsRes->json('data') as $row) {
            $pinPositions[$row['cells']['order_number']] = $row['_pinned'] ?? $row['meta']['_pinned'] ?? null;
        }
        $this->assertSame('top', $pinPositions['ORD-PIN-VIP-CANCEL'] ?? null);
        $this->assertSame('bottom', $pinPositions['ORD-PIN-STD-CANCEL'] ?? null);

        // 5. SavedViews vs ImportExport vs Analytics: SavedViews & Analytics have no import/export bleed
        $savedViewsSchema = $this->getJson('/demo/saved-views/data')->assertOk()->json('schema');
        $this->assertNull($savedViewsSchema['exports'] ?? null);
        $this->assertNull($savedViewsSchema['imports'] ?? null);

        $analyticsSchema = $this->getJson('/demo/analytics/data')->assertOk()->json('schema');
        $this->assertNull($analyticsSchema['imports'] ?? null);

        Storage::fake('local');
        auth()->logout();
        $this->postJson('/demo/import-export/import', [
            'import_token' => 'bogus-token',
            'mapping' => [],
        ])->assertForbidden();

        $this->actingAs($viewer);
        $this->get('/demo/import-export/import/template')->assertForbidden();

        $this->actingAs($manager);
        $this->postJson('/demo/import-export/import', [
            'import_token' => 'non-existent-import-token',
            'mapping' => ['order_number' => 'order_number'],
        ])->assertStatus(422);
    }

    public function test_split_seeder_telemetry_strict_table_scoping_and_negative_inputs(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        // 1. Audit vs Collaboration strict table_name telemetry isolation
        $auditRes = $this->get('/demo/audit')->assertOk();
        /** @var int $baselineAuditChanges */
        $baselineAuditChanges = $auditRes->viewData('page')['props']['auditTelemetry']['change_history_count'];

        $collabRes = $this->get('/demo/collaboration')->assertOk();
        /** @var int $baselineCollabComments */
        $baselineCollabComments = $collabRes->viewData('page')['props']['collaborationTelemetry']['comments_total'];

        // Insert a comment on audit_orders -> collaborationTelemetry must ignore it
        DB::table('tabula_comments')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => AuditAndCollaborationOrdersTable::TABLE_NAME,
            'subject_type' => Order::class,
            'subject_id' => '1',
            'tenant_scope' => '__global__',
            'column_key' => null,
            'parent_id' => null,
            'author_type' => User::class,
            'author_id' => (string) $manager->id,
            'author_label' => $manager->name,
            'author_handle' => 'manager',
            'author_avatar_url' => null,
            'body' => 'Cross-table comment on audit_orders',
            'mentions' => null,
            'is_resolved' => false,
            'resolved_at' => null,
            'resolved_by_id' => null,
            'resolved_by_label' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Insert a change history entry on collaboration_orders -> auditTelemetry must ignore it
        DB::table('tabula_change_history')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => CollaborationOrdersTable::TABLE_NAME,
            'subject_type' => Order::class,
            'subject_id' => '1',
            'tenant_scope' => null,
            'event' => 'updated',
            'changes' => json_encode([], JSON_THROW_ON_ERROR),
            'changed_fields' => json_encode(['notes'], JSON_THROW_ON_ERROR),
            'actor_type' => User::class,
            'actor_id' => (string) $admin->id,
            'actor_label' => $admin->name,
            'ip_address' => null,
            'user_agent' => null,
            'reason' => 'Cross-table entry on collaboration_orders',
            'ticket_id' => null,
            'approval_request_id' => null,
            'approval_chain_key' => null,
            'batch_id' => null,
            'reverted_from_entry_id' => null,
            'occurred_at' => now(),
        ]);

        $this->get('/demo/audit')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auditTelemetry.change_history_count', $baselineAuditChanges)
                ->where('auditTable.schema.comments', null)
            );

        $this->get('/demo/collaboration')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('collaborationTelemetry.comments_total', $baselineCollabComments)
            );

        // Split boundary + guest authorization between Audit and Collaboration
        $this->actingAs($manager);
        $auditKey = (string) $this->getJson('/demo/audit/data')->assertOk()->json('data.0._key');
        $this->postJson('/demo/audit/set', [
            'operation' => 'create_comment',
            'row_key' => $auditKey,
            'body' => 'Comments were moved off /demo/audit',
        ])->assertNotFound();

        auth()->logout();
        $this->postJson('/demo/audit/frozen-snapshots', [
            'period_label' => '2026-Q4',
            'title' => 'Guest Frozen Snapshot Attempt',
            'sync' => true,
        ])->assertForbidden();

        // 2. Automation vs DynamicSchema: valid column keys and strict table_name isolation
        $automationSchema = $this->getJson('/demo/automation/data')->assertOk()->json('schema');
        $automationColumns = array_column($automationSchema['columns'], 'key');

        $scheduledExports = DB::table('tabula_scheduled_exports')
            ->where('table_name', AutomationOrdersTable::TABLE_NAME)
            ->get();

        $this->assertGreaterThanOrEqual(2, $scheduledExports->count());
        foreach ($scheduledExports as $export) {
            /** @var list<string> $exportCols */
            $exportCols = json_decode((string) $export->columns, true, 512, JSON_THROW_ON_ERROR);
            foreach ($exportCols as $col) {
                $this->assertContains($col, $automationColumns, "Scheduled export #{$export->id} references unknown column '{$col}'.");
            }
        }

        $dynamicBefore = $this->get('/demo/dynamic-schema')->assertOk();
        /** @var int $baselineCustomFieldsCount */
        $baselineCustomFieldsCount = count($dynamicBefore->viewData('page')['props']['dynamicSchemaSummary']['custom_fields']);

        // Custom field belonging to automation_orders must NOT appear in DynamicSchema summary
        DB::table('tabula_custom_fields')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => AutomationOrdersTable::TABLE_NAME,
            'tenant_scope' => null,
            'key' => 'foreign_auto_field',
            'label' => 'Foreign Automation Field',
            'type' => 'text',
            'storage_mode' => 'json',
            'storage_target' => 'metadata->foreign_auto_field',
            'sortable' => false,
            'searchable' => false,
            'filterable' => false,
            'editable' => true,
            'exportable' => true,
            'importable' => false,
            'hidden_by_default' => false,
            'required' => false,
            'default_value' => json_encode(null),
            'validation_rules' => json_encode([]),
            'options' => json_encode([]),
            'settings' => json_encode([]),
            'position' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get('/demo/dynamic-schema')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('dynamicSchemaSummary.custom_fields', $baselineCustomFieldsCount)
            );

        // 3. Stress & PaginatedPages mode/slice boundary validation
        $this->postJson('/demo/stress-test/mode', [
            'pagination_mode' => 'infinite_fake',
            'count_strategy' => 'bogus',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pagination_mode', 'count_strategy']);

        $this->post('/demo/stress-test/mode', [
            'pagination_mode' => 'offset',
            'count_strategy' => 'exact',
        ])
            ->assertStatus(303)
            ->assertRedirect('/demo/stress-test');

        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stressConfig.pagination_mode', 'offset')
                ->where('stressConfig.count_strategy', 'exact')
            );

        $this->get('/demo/scale/virtualized?slice=invalid-size')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Scale/Virtualized')
                ->where('activeSlice', 500)
            );

        $this->postJson('/demo/paginated-pages/mode', [
            'url_history_mode' => 'hash_invalid',
            'transport' => 'grpc',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['url_history_mode', 'transport']);
    }

    private function encodeRowKey(string $tableClass, Model $model): string
    {
        $table = app($tableClass);
        $config = $table->resolveConfig();
        $encoders = app(RowKeyEncoderManager::class);
        $encoder = $encoders->encoder($config->getRowKeyEncoder());

        return $encoder->encode(
            $model->getKey(),
            $encoders->tableScope($table),
            $encoders->routeScope($table),
        );
    }

    /**
     * @param  list<string>  $taxIds
     */
    private function assertNoPlaintextTaxIds(string $responseContent, array $taxIds, string $contextRoute): void
    {
        foreach ($taxIds as $taxId) {
            $this->assertStringNotContainsString(
                $taxId,
                $responseContent,
                sprintf('Plaintext customer.tax_id "%s" leaked in response for %s.', $taxId, $contextRoute),
            );
        }
    }
}
