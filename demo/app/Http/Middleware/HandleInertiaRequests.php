<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'demoPersona' => $this->resolveDemoPersona($request),
            'demoNav' => $this->resolveDemoNav($request),
        ];
    }

    /**
     * @return array{role: string, name: string, email: string|null}
     */
    private function resolveDemoPersona(Request $request): array
    {
        $user = $request->user();

        if ($user instanceof User) {
            $role = $user->role instanceof UserRole
                ? $user->role->value
                : (string) ($user->role ?? UserRole::Viewer->value);

            return [
                'role' => $role,
                'name' => $user->name,
                'email' => $user->email,
            ];
        }

        return [
            'role' => 'guest',
            'name' => 'Guest Visitor',
            'email' => null,
        ];
    }

    /**
     * @return list<array{
     *     key: string,
     *     group: string,
     *     label: string,
     *     href: string,
     *     description: string,
     *     active: bool,
     * }>
     */
    private function resolveDemoNav(Request $request): array
    {
        $currentPath = '/'.ltrim($request->path(), '/');

        $items = [
            // Core & Querying (9)
            [
                'key' => 'orders',
                'group' => 'core',
                'label' => 'Core Orders & Pagination',
                'href' => '/demo/orders',
                'description' => 'Query engine, sorting, search & transports',
            ],
            [
                'key' => 'infinite-scroll',
                'group' => 'core',
                'label' => 'Infinite Scroll & Skeletons',
                'href' => '/demo/infinite-scroll',
                'description' => 'Auto-load scroll, zero-jump skeletons & pinning',
            ],
            [
                'key' => 'paginated-pages',
                'group' => 'core',
                'label' => 'Paginated Pages & History',
                'href' => '/demo/paginated-pages',
                'description' => 'Offset/Cursor/Simple/Keyset & URL history modes',
            ],
            [
                'key' => 'unpaginated',
                'group' => 'core',
                'label' => 'Unpaginated (All Rows)',
                'href' => '/demo/unpaginated',
                'description' => 'PaginationMode::None, zero LIMIT/OFFSET',
            ],
            [
                'key' => 'details',
                'group' => 'core',
                'label' => 'Row Details & Sub-Tables',
                'href' => '/demo/details',
                'description' => 'Inline/slide-over drawers, sub-tables & modal trails',
            ],
            [
                'key' => 'querying',
                'group' => 'core',
                'label' => 'Querying, Aggregates & Grouping',
                'href' => '/demo/querying',
                'description' => 'Tabs, nested ColumnGroups, QueryBuilderFilter & RowGroup',
            ],
            [
                'key' => 'data-sources',
                'group' => 'core',
                'label' => 'Non-Eloquent DataSources',
                'href' => '/demo/data-sources',
                'description' => 'CollectionDataSource & QueryBuilderDataSource',
            ],
            [
                'key' => 'prefill',
                'group' => 'core',
                'label' => 'Pre-Filled Tables',
                'href' => '/demo/prefill',
                'description' => 'Initial query state, filters, cohorts & draft edits',
            ],
            [
                'key' => 'headless',
                'group' => 'core',
                'label' => 'Headless (@tabula/headless)',
                'href' => '/demo/headless',
                'description' => 'Unstyled composables powering custom Tailwind markup',
            ],

            // Cells, Actions & Views (9)
            [
                'key' => 'components',
                'group' => 'cells-views',
                'label' => 'Cell Components (Display)',
                'href' => '/demo/components',
                'description' => 'Built-in read-only display cell renderers',
            ],
            [
                'key' => 'inline-editing',
                'group' => 'cells-views',
                'label' => 'Inline Editing & Masked PII',
                'href' => '/demo/inline-editing',
                'description' => 'Editable cells, custom stepper, undo & reveal audits',
            ],
            [
                'key' => 'actions',
                'group' => 'cells-views',
                'label' => 'Row Actions & Quick Create',
                'href' => '/demo/actions',
                'description' => '5 action primitives, conditional forms, undo & quick create',
            ],
            [
                'key' => 'bulk-workflows',
                'group' => 'cells-views',
                'label' => 'Bulk Cohorts & Workflows',
                'href' => '/demo/bulk-workflows',
                'description' => 'Cohort selection, queued sweeps, bulk edit & approvals',
            ],
            [
                'key' => 'view-modes',
                'group' => 'cells-views',
                'label' => 'View Modes & Charts',
                'href' => '/demo/view-modes',
                'description' => '9 view modes, charts, FilterPresets & SoftDeletes/Timestamps',
            ],
            [
                'key' => 'batch-editing',
                'group' => 'cells-views',
                'label' => 'Batch Editing & Locks',
                'href' => '/demo/batch-editing',
                'description' => 'Transactional batch edits, edit locks & row pinning',
            ],
            [
                'key' => 'saved-views',
                'group' => 'cells-views',
                'label' => 'Saved Views & Snapshots',
                'href' => '/demo/saved-views',
                'description' => 'ColumnSets, preset/locked views, drivers & snapshots',
            ],
            [
                'key' => 'linked-tables',
                'group' => 'cells-views',
                'label' => 'Multi-Table Linked Dashboard',
                'href' => '/demo/linked-tables',
                'description' => 'Coordinated multi-table Customers + Invoices filtering',
            ],
            [
                'key' => 'planning',
                'group' => 'cells-views',
                'label' => 'TreeGrid & Gantt Planning',
                'href' => '/demo/planning',
                'description' => 'Hierarchical TreeGrid rollups & resource Gantt',
            ],

            // Relationships, Import & Export (2)
            [
                'key' => 'relationships',
                'group' => 'relationships-io',
                'label' => 'Eloquent Relationships',
                'href' => '/demo/relationships',
                'description' => 'All 12 Eloquent relationships, nested dot-notation & labels',
            ],
            [
                'key' => 'import-export',
                'group' => 'relationships-io',
                'label' => 'CSV & XLSX Import / Export',
                'href' => '/demo/import-export',
                'description' => 'XLSX lookup sheets, team-scoped import, profiles & ingestion',
            ],

            // Theming, Plugins & Extending (4)
            [
                'key' => 'theming',
                'group' => 'theming-dx',
                'label' => 'CSS Tokens & Layout Presets',
                'href' => '/demo/theming',
                'description' => 'Live theme, dark mode, RTL, density & filter layouts',
            ],
            [
                'key' => 'plugin-customization',
                'group' => 'theming-dx',
                'label' => 'Plugin Customization',
                'href' => '/demo/plugin-customization',
                'description' => 'TabulaPlugin overrides, slots & custom renderers',
            ],
            [
                'key' => 'ejecting',
                'group' => 'theming-dx',
                'label' => 'Composing & Ejecting',
                'href' => '/demo/ejecting',
                'description' => 'Primitive composition & Vite component ejection',
            ],
            [
                'key' => 'extending',
                'group' => 'theming-dx',
                'label' => 'Extending Classes',
                'href' => '/demo/extending',
                'description' => 'Custom Table, Column, Cell, Filter, Action & View blueprints',
            ],

            // Enterprise, Governance & Audit (10)
            [
                'key' => 'security',
                'group' => 'enterprise-gov',
                'label' => 'Policies, Guardrails & Security',
                'href' => '/demo/security',
                'description' => 'OrderPolicy RBAC, signed row keys, guardrails & idempotency',
            ],
            [
                'key' => 'realtime-and-hooks',
                'group' => 'enterprise-gov',
                'label' => 'AutoColumns, Hooks & Realtime',
                'href' => '/demo/realtime-and-hooks',
                'description' => 'Database schema introspection, hooks & live observability',
            ],
            [
                'key' => 'extensions',
                'group' => 'enterprise-gov',
                'label' => 'Clipboard, Row Diff & Cache',
                'href' => '/demo/extensions',
                'description' => 'One-click copy, CompareRowsAction & query cache tags',
            ],
            [
                'key' => 'public-embed',
                'group' => 'enterprise-gov',
                'label' => 'Signed Public Embed',
                'href' => '/demo/public-embed',
                'description' => 'HMAC-signed tamper-proof iframe embed & CSP headers',
            ],
            [
                'key' => 'scheduled-exports',
                'group' => 'enterprise-gov',
                'label' => 'Scheduled Exports',
                'href' => '/demo/scheduled-exports',
                'description' => 'Recurring cron export registry & next-run schedule preview',
            ],
            [
                'key' => 'cli-reference',
                'group' => 'enterprise-gov',
                'label' => 'Artisan CLI & Generators',
                'href' => '/demo/cli-reference',
                'description' => 'All 17 Artisan commands & schema generator previews',
            ],
            [
                'key' => 'governance',
                'group' => 'enterprise-gov',
                'label' => 'Export Governance & Dry-Run',
                'href' => '/demo/governance',
                'description' => 'DLP watermarks, export quotas & bulk action dry-run',
            ],
            [
                'key' => 'approvals',
                'group' => 'enterprise-gov',
                'label' => 'Multi-Stage Approvals',
                'href' => '/demo/approvals',
                'description' => 'Multi-stage approval chains, SLA escalations & sign-offs',
            ],
            [
                'key' => 'audit',
                'group' => 'enterprise-gov',
                'label' => 'Audit, Snapshots & Break-Glass',
                'href' => '/demo/audit',
                'description' => 'Change history, frozen period snapshots & break-glass PII',
            ],
            [
                'key' => 'collaboration',
                'group' => 'enterprise-gov',
                'label' => 'Comments, Mentions & Merge',
                'href' => '/demo/collaboration',
                'description' => 'Threaded cell comments, @mentions & two-phase record merge',
            ],

            // Automation, Analytics & AI (5)
            [
                'key' => 'automation',
                'group' => 'automation-ai',
                'label' => 'Schedules & Threshold Alerts',
                'href' => '/demo/automation',
                'description' => 'Self-service recurring reports & threshold/delta alerts',
            ],
            [
                'key' => 'dynamic-schema',
                'group' => 'automation-ai',
                'label' => 'Custom Fields & Formulas',
                'href' => '/demo/dynamic-schema',
                'description' => 'Tenant custom fields, SQL formula columns & conditional rules',
            ],
            [
                'key' => 'analytics',
                'group' => 'automation-ai',
                'label' => 'Attachments & Period Analytics',
                'href' => '/demo/analytics',
                'description' => 'Inline JSON file attachments & period-over-period sparklines',
            ],
            [
                'key' => 'ai-assistant',
                'group' => 'automation-ai',
                'label' => 'AI Assistant',
                'href' => '/demo/ai-assistant',
                'description' => 'NL query bar, executive summary & AI command palette',
            ],
            [
                'key' => 'ai-observability',
                'group' => 'automation-ai',
                'label' => 'AI Budgets & Capabilities',
                'href' => '/demo/ai-observability',
                'description' => 'Per-user/tenant token quotas, golden evals & capability schema',
            ],

            // Scale & Stress Lab (4)
            [
                'key' => 'stress-test',
                'group' => 'scale',
                'label' => '1.05M Shipments & Plans',
                'href' => '/demo/stress-test',
                'description' => '1.05M shipments, cursor telemetry & EXPLAIN query plans',
            ],
            [
                'key' => 'scale-wide-matrix',
                'group' => 'scale',
                'label' => '50-Column Wide Matrix',
                'href' => '/demo/scale/wide-matrix',
                'description' => '50-column projection & horizontal scroll benchmark',
            ],
            [
                'key' => 'scale-chaos-lab',
                'group' => 'scale',
                'label' => 'Chaos, Drift & Race Lab',
                'href' => '/demo/scale/chaos-lab',
                'description' => 'Live mutation stream, cache-tag drift & stale race simulator',
            ],
            [
                'key' => 'scale-virtualized',
                'group' => 'scale',
                'label' => 'Virtualized & High-Volume',
                'href' => '/demo/scale/virtualized',
                'description' => 'Virtual scroll & 1k-10k unpaginated slice performance',
            ],
        ];

        return array_map(
            static fn (array $item): array => [
                ...$item,
                'active' => $currentPath === $item['href']
                    || str_starts_with($currentPath, $item['href'].'/')
                    || ($item['key'] === 'details' && str_starts_with($currentPath, '/demo/teams/')),
            ],
            $items,
        );
    }
}
