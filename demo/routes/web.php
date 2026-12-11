<?php

declare(strict_types=1);

use App\Http\Controllers\DemoAiAssistantController;
use App\Http\Controllers\DemoAnalyticsAndIngestionController;
use App\Http\Controllers\DemoAuditAndCollaborationController;
use App\Http\Controllers\DemoAutomationAndSchemaController;
use App\Http\Controllers\DemoEnterpriseController;
use App\Http\Controllers\DemoExtensionsController;
use App\Http\Controllers\DemoGovernanceController;
use App\Http\Controllers\DemoImportExportController;
use App\Http\Controllers\DemoOrdersShowcaseController;
use App\Http\Controllers\DemoPaginatedPagesController;
use App\Http\Controllers\DemoPersonaController;
use App\Http\Controllers\DemoRelationshipsController;
use App\Http\Controllers\DemoStressTestController;
use App\Http\Controllers\OrderController;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Team;
use App\Tables\ActionsShowcaseTable;
use App\Tables\AiAssistantShowcaseTable;
use App\Tables\AnalyticsAndIngestionOrdersTable;
use App\Tables\AuditAndCollaborationOrdersTable;
use App\Tables\AutomationOrdersTable;
use App\Tables\BatchEditingOrdersTable;
use App\Tables\BulkWorkflowsShowcaseTable;
use App\Tables\CollaborationOrdersTable;
use App\Tables\ComponentsCatalogTable;
use App\Tables\CustomersDashboardTable;
use App\Tables\DetailsAndQueryingTable;
use App\Tables\DynamicSchemaOrdersTable;
use App\Tables\Enterprise\AutoColumnsOrdersTable;
use App\Tables\Enterprise\PolicyOrdersTable;
use App\Tables\ExtendingShowcaseTable;
use App\Tables\ExtensionsShowcaseTable;
use App\Tables\GovernanceApprovalsTable;
use App\Tables\GovernanceOrdersTable;
use App\Tables\HeadlessOrdersTable;
use App\Tables\ImportExportOrdersTable;
use App\Tables\InfiniteScrollOrdersTable;
use App\Tables\InlineEditingCatalogTable;
use App\Tables\InvoicesDashboardTable;
use App\Tables\OrdersTable;
use App\Tables\PaginatedPagesOrdersTable;
use App\Tables\PlanningWbsTable;
use App\Tables\PrefillShowcaseTable;
use App\Tables\ProductsCollectionTable;
use App\Tables\ProductsQueryBuilderTable;
use App\Tables\QueryingShowcaseTable;
use App\Tables\Relationships\RelationshipsLabelsTable;
use App\Tables\Relationships\RelationshipsNestedProductsTable;
use App\Tables\Relationships\RelationshipsNotesTable;
use App\Tables\Relationships\RelationshipsOrdersTable;
use App\Tables\Relationships\RelationshipsXlsxModesTable;
use App\Tables\StressShipmentsTable;
use App\Tables\StressVirtualizedShipmentsTable;
use App\Tables\StressWideMatrixTable;
use App\Tables\TeamScopedOrdersTable;
use App\Tables\ThemingShowcaseTable;
use App\Tables\UnpaginatedOrdersTable;
use App\Tables\UnpaginatedStressSliceTable;
use App\Tables\ViewModesShowcaseTable;
use App\Tables\ViewsAndIoOrdersTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tabula\Query\TablePrefill;

Route::redirect('/', '/demo/orders');
Route::redirect('/demo/enterprise', '/demo/security', 302)->name('demo.enterprise.legacy');
Route::redirect('/demo/views-and-io', '/demo/saved-views', 302)->name('demo.views-and-io.legacy');
Route::redirect('/demo/details-and-querying', '/demo/details', 302)->name('demo.details-and-querying.legacy');
Route::redirect('/demo/audit-and-collaboration', '/demo/audit', 302)->name('demo.audit-and-collaboration.legacy');
Route::redirect('/demo/automation-and-schema', '/demo/automation', 302)->name('demo.automation-and-schema.legacy');
Route::redirect('/demo/analytics-and-ingestion', '/demo/analytics', 302)->name('demo.analytics-and-ingestion.legacy');

Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
Route::post('/demo/persona', [DemoPersonaController::class, 'store'])->name('demo.persona.store');

// Group A: Core & Querying
Route::table('/demo/orders', OrdersTable::class)
    ->name('demo.orders')
    ->withPage('Demo/Orders', static fn (Request $request): array => [
        'showcase' => app(OrdersTable::class)->showcaseOptions($request),
    ]);

Route::post('/demo/orders/showcase', [DemoOrdersShowcaseController::class, 'store'])
    ->name('demo.orders.showcase');

Route::table('/demo/infinite-scroll/orders', InfiniteScrollOrdersTable::class)
    ->name('demo.infinite-scroll.orders');

Route::get('/demo/infinite-scroll', static fn (Request $request) => Inertia::render('Demo/InfiniteScroll', [
    'infiniteTable' => app(InfiniteScrollOrdersTable::class)->toInertiaProp($request),
    'deferredSkeletonTable' => app(InfiniteScrollOrdersTable::class)->withUrlPrefix('inf_def')->toDeferredInertiaProp($request),
]))->name('demo.infinite-scroll');

Route::table('/demo/paginated-pages', PaginatedPagesOrdersTable::class)
    ->name('demo.paginated-pages')
    ->withPage('Demo/PaginatedPages', static fn (Request $request): array => [
        'showcaseMode' => app(PaginatedPagesOrdersTable::class)->showcaseMode($request),
        'pageNumber' => max(1, (int) $request->query('page', 1)),
    ]);

Route::post('/demo/paginated-pages/mode', [DemoPaginatedPagesController::class, 'store'])
    ->name('demo.paginated-pages.mode');

Route::table('/demo/unpaginated/orders', UnpaginatedOrdersTable::class)
    ->name('demo.unpaginated.orders');

Route::table('/demo/unpaginated/stress-slice', UnpaginatedStressSliceTable::class)
    ->name('demo.unpaginated.stress-slice');

Route::get('/demo/unpaginated', static fn (Request $request) => Inertia::render('Demo/Unpaginated', [
    'unpaginatedTable' => app(UnpaginatedOrdersTable::class)->toInertiaProp($request),
    'totalOrdersCount' => Order::query()->count(),
]))->name('demo.unpaginated');

Route::table('/demo/details', DetailsAndQueryingTable::class)
    ->name('demo.details')
    ->withPage('Demo/Details', static fn (Request $request): array => [
        'presentation' => app(DetailsAndQueryingTable::class)->resolvePresentation($request)->value,
        'expandMode' => app(DetailsAndQueryingTable::class)->resolveExpandMode($request)->value,
        'teams' => Team::query()
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'region'])
            ->map(static fn (Team $team): array => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'region' => $team->region,
            ])
            ->values()
            ->all(),
    ]);

Route::table('/demo/teams/{team:slug}/orders', TeamScopedOrdersTable::class)
    ->name('demo.teams.orders')
    ->withPage('Demo/TeamOrders', static function (Request $request): array {
        $team = $request->route('team');
        abort_unless($team instanceof Team, 404);

        return [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'region' => $team->region,
            ],
            'allTeams' => Team::query()
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'region'])
                ->map(static fn (Team $item): array => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'slug' => $item->slug,
                    'region' => $item->region,
                ])
                ->values()
                ->all(),
        ];
    });

Route::table('/demo/querying', QueryingShowcaseTable::class)
    ->name('demo.querying')
    ->withPage('Demo/Querying', static fn (Request $request): array => [
        'groupedDefault' => app(QueryingShowcaseTable::class)->resolveGroupedDefault($request),
    ]);

Route::table('/demo/view-modes/products-collection', ProductsCollectionTable::class)
    ->name('demo.view-modes.products-collection');

Route::table('/demo/view-modes/products-query-builder', ProductsQueryBuilderTable::class)
    ->name('demo.view-modes.products-query-builder');

Route::get('/demo/data-sources', static fn (Request $request) => Inertia::render('Demo/DataSources', [
    'collectionProductsTable' => app(ProductsCollectionTable::class)->toInertiaProp($request),
    'queryBuilderProductsTable' => app(ProductsQueryBuilderTable::class)->toDeferredInertiaProp($request),
]))->name('demo.data-sources');

Route::table('/demo/prefill', PrefillShowcaseTable::class)
    ->name('demo.prefill')
    ->withPage('Demo/Prefill', static fn (Request $request): array => [
        'preset' => PrefillShowcaseTable::resolvePreset($request),
    ])
    ->prefill(static fn (Request $request): TablePrefill => PrefillShowcaseTable::buildPresetPrefill(
        PrefillShowcaseTable::resolvePreset($request),
    ));

Route::table('/demo/headless', HeadlessOrdersTable::class)
    ->name('demo.headless')
    ->withPage('Demo/Headless');

// Group B: Cells, Actions & Views
Route::table('/demo/components', ComponentsCatalogTable::class)
    ->name('demo.components')
    ->withPage('Demo/Components');

Route::table('/demo/inline-editing', InlineEditingCatalogTable::class)
    ->name('demo.inline-editing')
    ->withPage('Demo/InlineEditing', static fn (): array => [
        'recentRevealLogs' => AuditLog::query()
            ->where('event', 'customer.tax_id_revealed')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'order_id', 'event', 'actor_name', 'description', 'context', 'created_at'])
            ->map(static fn (AuditLog $log): array => [
                'id' => $log->id,
                'order_id' => $log->order_id,
                'event' => $log->event,
                'actor_name' => $log->actor_name,
                'description' => $log->description,
                'column' => is_array($log->context) && is_string($log->context['column'] ?? null) ? $log->context['column'] : null,
                'created_at' => $log->created_at?->toIso8601String() ?? '',
            ])
            ->values()
            ->all(),
    ]);

Route::table('/demo/actions', ActionsShowcaseTable::class)
    ->name('demo.actions')
    ->withPage('Demo/Actions');

Route::table('/demo/bulk-workflows', BulkWorkflowsShowcaseTable::class)
    ->name('demo.bulk-workflows')
    ->withPage('Demo/BulkWorkflows');

Route::table('/demo/view-modes', ViewModesShowcaseTable::class)
    ->name('demo.view-modes')
    ->withPage('Demo/ViewModes');

Route::table('/demo/batch-editing', BatchEditingOrdersTable::class)
    ->name('demo.batch-editing')
    ->withPage('Demo/BatchEditing');

Route::table('/demo/saved-views', ViewsAndIoOrdersTable::class)
    ->name('demo.saved-views')
    ->withPage('Demo/SavedViews');

Route::table('/demo/views-and-io/customers', CustomersDashboardTable::class)
    ->name('demo.views-and-io.customers');

Route::table('/demo/views-and-io/invoices', InvoicesDashboardTable::class)
    ->name('demo.views-and-io.invoices');

Route::get('/demo/linked-tables', static fn (Request $request) => Inertia::render('Demo/LinkedTables', [
    'customersTable' => app(CustomersDashboardTable::class)->toInertiaProp($request),
    'invoicesTable' => app(InvoicesDashboardTable::class)->toInertiaProp($request),
]))->name('demo.linked-tables');

Route::table('/demo/planning', PlanningWbsTable::class)
    ->name('demo.planning')
    ->withPage('Demo/Planning');

// Group C: Relationships, Import & Export
Route::table('/demo/relationships', RelationshipsOrdersTable::class)
    ->name('demo.relationships')
    ->withPage('Demo/Relationships', static fn (Request $request): array => app(DemoRelationshipsController::class)->extraProps($request));

Route::table('/demo/relationships/xlsx-modes', RelationshipsXlsxModesTable::class)
    ->name('demo.relationships.xlsx-modes');

Route::table('/demo/relationships/notes', RelationshipsNotesTable::class)
    ->name('demo.relationships.notes');

Route::table('/demo/relationships/labels', RelationshipsLabelsTable::class)
    ->name('demo.relationships.labels');

Route::table('/demo/relationships/nested-products', RelationshipsNestedProductsTable::class)
    ->name('demo.relationships.nested-products');

Route::table('/demo/import-export', ImportExportOrdersTable::class)
    ->name('demo.import-export')
    ->withPage('Demo/ImportExport', static fn (Request $request): array => app(DemoImportExportController::class)->extraProps($request));

// Group D: Theming, Plugins & Extending
Route::table('/demo/theming/table', ThemingShowcaseTable::class)
    ->name('demo.theming.table');

Route::get('/demo/theming', static fn (Request $request) => Inertia::render('Demo/Theming', [
    'themingTable' => app(ThemingShowcaseTable::class)->toInertiaProp($request),
    'filterLayout' => app(ThemingShowcaseTable::class)->resolveFilterLayout($request)->value,
]))->name('demo.theming');

Route::get('/demo/plugin-customization', static fn (Request $request) => Inertia::render('Demo/PluginCustomization', [
    'themingTable' => app(ThemingShowcaseTable::class)->withUrlPrefix('plugin')->toInertiaProp($request),
]))->name('demo.plugin-customization');

Route::get('/demo/ejecting', static fn (Request $request) => Inertia::render('Demo/Ejecting', [
    'composedTable' => app(ThemingShowcaseTable::class)->withUrlPrefix('composed')->toInertiaProp($request),
    'ejectionReference' => [
        'publishCommand' => 'php artisan vendor:publish --tag=tabula-components',
        'diffCommand' => 'php artisan tabula:diff-components --stat',
        'diffComponentExample' => 'php artisan tabula:diff-components --component=TableToolbar.vue',
        'defaultEjectedDir' => 'resources/js/vendor/tabula/components',
        'packageComponentsAlias' => '@tabula/components/*',
        'viteConfigSnippet' => <<<'TS'
import { defineConfig } from 'vite'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        tabula({
            ejectedDir: 'resources/js/vendor/tabula/components',
        }),
    ],
})
TS,
        'steps' => [
            [
                'step' => 1,
                'title' => 'Publish package Vue components',
                'command' => 'php artisan vendor:publish --tag=tabula-components',
                'description' => 'Copies upstream styled Vue components into resources/js/vendor/tabula/components so you can customize markup or Tailwind classes locally.',
            ],
            [
                'step' => 2,
                'title' => 'Resolve ejected overrides in Vite',
                'command' => "tabula({ ejectedDir: 'resources/js/vendor/tabula/components' })",
                'description' => 'The Vite plugin intercepts @tabula/components/* imports and resolves matching files from ejectedDir before falling back to vendor/resurgencebird/tabulaplus/resources/js/components.',
            ],
            [
                'step' => 3,
                'title' => 'Audit upstream diffs before upgrading',
                'command' => 'php artisan tabula:diff-components --stat',
                'description' => 'Compares locally ejected components against upstream package sources (--stat for summary or --component=TableToolbar.vue for line-by-line diff).',
            ],
        ],
    ],
]))->name('demo.ejecting');

Route::table('/demo/extending', ExtendingShowcaseTable::class)
    ->name('demo.extending')
    ->withPage('Demo/Extending');

// Group E: Enterprise, Governance & Audit
Route::table('/demo/security', PolicyOrdersTable::class)
    ->name('demo.security')
    ->withPage('Demo/Security', static fn (Request $request): array => app(DemoEnterpriseController::class)->securityProps($request));

Route::post('/demo/security/idempotency-test', [DemoEnterpriseController::class, 'idempotencyTest'])
    ->name('demo.security.idempotency-test');

Route::post('/demo/enterprise/idempotency-test', [DemoEnterpriseController::class, 'idempotencyTest'])
    ->name('demo.enterprise.idempotency-test');

Route::table('/demo/enterprise/auto-columns', AutoColumnsOrdersTable::class)
    ->name('demo.enterprise.auto-columns')
    ->withoutExports()
    ->withoutImports();

Route::get('/demo/realtime-and-hooks', [DemoEnterpriseController::class, 'realtimeAndHooks'])
    ->name('demo.realtime-and-hooks');

Route::get('/demo/realtime-and-hooks/observability', [DemoEnterpriseController::class, 'observability'])
    ->name('demo.realtime-and-hooks.observability');

Route::get('/demo/enterprise/observability', [DemoEnterpriseController::class, 'observability'])
    ->name('demo.enterprise.observability');

Route::table('/demo/extensions', ExtensionsShowcaseTable::class)
    ->name('demo.extensions')
    ->withPage('Demo/Extensions');

Route::post('/demo/extensions/flush-cache', [DemoExtensionsController::class, 'flushCache'])
    ->name('demo.extensions.flush-cache');

Route::get('/demo/public-embed', [DemoExtensionsController::class, 'publicEmbed'])
    ->name('demo.public-embed');

Route::get('/demo/scheduled-exports', [DemoExtensionsController::class, 'scheduledExports'])
    ->name('demo.scheduled-exports');

Route::get('/demo/cli-reference', [DemoEnterpriseController::class, 'cliReference'])
    ->name('demo.cli-reference');

Route::table('/demo/governance', GovernanceOrdersTable::class)
    ->name('demo.governance')
    ->withPage('Demo/Governance', static fn (Request $request): array => app(DemoGovernanceController::class)->extraProps($request));

Route::table('/demo/governance/approvals', GovernanceApprovalsTable::class)
    ->name('demo.governance.approvals');

Route::get('/demo/approvals', [DemoGovernanceController::class, 'approvals'])
    ->name('demo.approvals');

Route::table('/demo/audit', AuditAndCollaborationOrdersTable::class)
    ->name('demo.audit')
    ->withPage('Demo/Audit', static fn (Request $request): array => app(DemoAuditAndCollaborationController::class)->auditProps($request));

Route::table('/demo/collaboration', CollaborationOrdersTable::class)
    ->name('demo.collaboration')
    ->withPage('Demo/Collaboration', static fn (Request $request): array => app(DemoAuditAndCollaborationController::class)->collaborationProps($request));

// Group F: Automation, Analytics & AI
Route::table('/demo/automation', AutomationOrdersTable::class)
    ->name('demo.automation')
    ->withPage('Demo/Automation', static fn (): array => app(DemoAutomationAndSchemaController::class)->automationProps());

Route::table('/demo/dynamic-schema', DynamicSchemaOrdersTable::class)
    ->name('demo.dynamic-schema')
    ->withPage('Demo/DynamicSchema', static fn (): array => app(DemoAutomationAndSchemaController::class)->dynamicSchemaProps());

Route::table('/demo/analytics', AnalyticsAndIngestionOrdersTable::class)
    ->name('demo.analytics')
    ->withAttachments(upload: true, delete: true)
    ->withPage('Demo/Analytics', static fn (Request $request): array => app(DemoAnalyticsAndIngestionController::class)->extraProps($request));

Route::table('/demo/ai-assistant', AiAssistantShowcaseTable::class)
    ->name('demo.ai-assistant')
    ->withPage('Demo/AiAssistant', static fn (Request $request): array => app(DemoAiAssistantController::class)->assistantProps($request));

Route::get('/demo/ai-observability', [DemoAiAssistantController::class, 'observability'])
    ->name('demo.ai-observability');

// Group G: Scale & Stress Lab
Route::get('/demo/stress-test', [DemoStressTestController::class, 'index'])
    ->name('demo.stress-test');

Route::post('/demo/stress-test/mode', [DemoStressTestController::class, 'storeMode'])
    ->name('demo.stress-test.mode');

Route::post('/demo/stress-test/benchmark', [DemoStressTestController::class, 'benchmark'])
    ->name('demo.stress-test.benchmark');

Route::table('/demo/stress-test/shipments', StressShipmentsTable::class)
    ->name('demo.stress-test.shipments');

Route::table('/demo/stress-test/wide-matrix', StressWideMatrixTable::class)
    ->name('demo.stress-test.wide-matrix');

Route::table('/demo/stress-test/virtualized', StressVirtualizedShipmentsTable::class)
    ->name('demo.stress-test.virtualized');

Route::post('/demo/stress-test/explain', [DemoStressTestController::class, 'explain'])
    ->middleware('throttle:30,1')
    ->name('demo.stress-test.explain');

Route::post('/demo/stress-test/stream-mutations', [DemoStressTestController::class, 'streamMutations'])
    ->middleware('throttle:30,1')
    ->name('demo.stress-test.stream-mutations');

Route::post('/demo/stress-test/chaos/burst', [DemoStressTestController::class, 'chaosBurst'])
    ->middleware('throttle:30,1')
    ->name('demo.stress-test.chaos.burst');

Route::get('/demo/scale/wide-matrix', [DemoStressTestController::class, 'wideMatrix'])
    ->name('demo.scale.wide-matrix');

Route::get('/demo/scale/chaos-lab', [DemoStressTestController::class, 'chaosLab'])
    ->name('demo.scale.chaos-lab');

Route::get('/demo/scale/virtualized', [DemoStressTestController::class, 'virtualized'])
    ->name('demo.scale.virtualized');
