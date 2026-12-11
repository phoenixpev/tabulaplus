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
     *     label: string,
     *     href: string,
     *     milestone: string,
     *     description: string,
     *     status: 'live'|'upcoming',
     *     active: bool,
     * }>
     */
    private function resolveDemoNav(Request $request): array
    {
        $currentPath = '/'.ltrim($request->path(), '/');

        $items = [
            [
                'key' => 'orders',
                'label' => 'Core Orders',
                'href' => '/demo/orders',
                'milestone' => 'M1',
                'description' => 'Query Engine, Pagination & Transports',
            ],
            [
                'key' => 'components',
                'label' => 'Cell Components',
                'href' => '/demo/components',
                'milestone' => 'M2',
                'description' => '24 Built-in Cells & Custom Stepper',
            ],
            [
                'key' => 'actions',
                'label' => 'Actions & Bulk',
                'href' => '/demo/actions',
                'milestone' => 'M2',
                'description' => 'Action Primitives, Cohorts & Precognition',
            ],
            [
                'key' => 'views-and-io',
                'label' => 'Views & I/O',
                'href' => '/demo/views-and-io',
                'milestone' => 'M3',
                'description' => 'Saved Views, Multi-Table & CSV/XLSX',
            ],
            [
                'key' => 'details-and-querying',
                'label' => 'Details & Sub-Tables',
                'href' => '/demo/details-and-querying',
                'milestone' => 'M4',
                'description' => 'Drawers, Scope Chains & Aggregates',
            ],
            [
                'key' => 'view-modes',
                'label' => 'View Modes & UX',
                'href' => '/demo/view-modes',
                'milestone' => 'M5',
                'description' => 'Kanban, Calendar, Maps & Batch Edit',
            ],
            [
                'key' => 'extensions',
                'label' => 'Extensions (v2)',
                'href' => '/demo/extensions',
                'milestone' => 'M6',
                'description' => 'Public Embeds, Caching & Diff Modal',
            ],
            [
                'key' => 'headless',
                'label' => 'Headless Markup',
                'href' => '/demo/headless',
                'milestone' => 'M1',
                'description' => 'Pure @tabula/headless Custom UI',
            ],
            [
                'key' => 'prefill',
                'label' => 'Pre-Filled Tables',
                'href' => '/demo/prefill',
                'milestone' => 'M7',
                'description' => 'Query State, Rows, Cohorts & Draft Edits',
            ],
            [
                'key' => 'paginated-pages',
                'label' => 'Paginated Pages',
                'href' => '/demo/paginated-pages',
                'milestone' => 'M1',
                'description' => 'Separate Pages per Pagination & History',
            ],
            [
                'key' => 'extending',
                'label' => 'Extending Classes',
                'href' => '/demo/extending',
                'milestone' => 'M8',
                'description' => 'Custom Tables, Columns, Cells, Filters, Actions & Views',
            ],
            [
                'key' => 'relationships',
                'label' => 'Relationships',
                'href' => '/demo/relationships',
                'milestone' => 'M8',
                'description' => 'All 12 Eloquent Relationships, XLSX Lookups & Import',
            ],
            [
                'key' => 'enterprise',
                'label' => 'Enterprise & Policy',
                'href' => '/demo/enterprise',
                'milestone' => 'M9',
                'description' => 'Policies, Guardrails, AutoColumns, Observability & CLI',
            ],
            [
                'key' => 'theming',
                'label' => 'Components & Theming',
                'href' => '/demo/theming',
                'milestone' => 'M10',
                'description' => 'Design Tokens, TabulaPlugin, Primitives, Slots & Ejection',
            ],
            [
                'key' => 'stress-test',
                'label' => '1M+ Stress Test',
                'href' => '/demo/stress-test',
                'milestone' => 'Scale',
                'description' => '1.05M Shipments, 5.35M Total Rows & Cursor Telemetry',
            ],
            [
                'key' => 'infinite-scroll',
                'label' => 'Infinite Scroll & Pinning',
                'href' => '/demo/infinite-scroll',
                'milestone' => 'M11',
                'description' => 'Auto-Load Scroll, Zero-Jump Skeletons & Multi-Pin',
            ],
            [
                'key' => 'unpaginated',
                'label' => 'All Rows (No Pagination)',
                'href' => '/demo/unpaginated',
                'milestone' => 'M12',
                'description' => 'PaginationMode::None, Zero LIMIT/OFFSET & Slice Scaling',
            ],
            [
                'key' => 'ai-assistant',
                'label' => 'AI Assistant',
                'href' => '/demo/ai-assistant',
                'milestone' => 'AI',
                'description' => 'NL Query, Executive Summary, Import Assist & Command Palette',
            ],
            [
                'key' => 'governance',
                'label' => 'Governance & Approvals',
                'href' => '/demo/governance',
                'milestone' => 'GOV',
                'description' => 'Export DLP Governance, Bulk Dry-Run Impact & Multi-Stage Approvals',
            ],
            [
                'key' => 'automation-and-schema',
                'label' => 'Automation & Schema',
                'href' => '/demo/automation-and-schema',
                'milestone' => 'AUTO',
                'description' => 'Self-Service Schedules, Threshold Alerts, Formatting & Custom Schema',
            ],
            [
                'key' => 'planning',
                'label' => 'TreeGrid & Gantt',
                'href' => '/demo/planning',
                'milestone' => 'PLAN',
                'description' => 'Hierarchical TreeGrid Rollups & Interactive Resource Gantt Planning',
            ],
            [
                'key' => 'audit-and-collaboration',
                'label' => 'Audit & Collaboration',
                'href' => '/demo/audit-and-collaboration',
                'milestone' => 'AUDIT',
                'description' => 'Change History, Frozen Snapshots, Break-Glass Reveal, Comments & Record Merge',
            ],
            [
                'key' => 'analytics-and-ingestion',
                'label' => 'Analytics & Ingestion',
                'href' => '/demo/analytics-and-ingestion',
                'milestone' => 'DATA',
                'description' => 'Inline Attachments, Period Comparison Sparklines, Mapping Profiles & Ingestion',
            ],
        ];

        return array_map(
            static fn (array $item): array => [
                ...$item,
                'status' => 'live',
                'active' => $currentPath === $item['href']
                    || str_starts_with($currentPath, $item['href'].'/')
                    || ($item['key'] === 'details-and-querying' && str_starts_with($currentPath, '/demo/teams/')),
            ],
            $items,
        );
    }
}
