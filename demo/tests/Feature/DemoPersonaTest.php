<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemoPersonaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_guest_shares_default_guest_persona_and_nav_with_live_m1_routes(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demoPersona', [
                    'role' => 'guest',
                    'name' => 'Guest Visitor',
                    'email' => null,
                ])
                ->has('demoNav', 43)
                ->where('demoNav.0', [
                    'key' => 'orders',
                    'group' => 'core',
                    'label' => 'Core Orders & Pagination',
                    'href' => '/demo/orders',
                    'description' => 'Query engine, sorting, search & transports',
                    'active' => false,
                ])
                ->where('demoNav.7', [
                    'key' => 'prefill',
                    'group' => 'core',
                    'label' => 'Pre-Filled Tables',
                    'href' => '/demo/prefill',
                    'description' => 'Initial query state, filters, cohorts & draft edits',
                    'active' => false,
                ])
                ->where('demoNav.8', [
                    'key' => 'headless',
                    'group' => 'core',
                    'label' => 'Headless (@tabula/headless)',
                    'href' => '/demo/headless',
                    'description' => 'Unstyled composables powering custom Tailwind markup',
                    'active' => false,
                ])
                ->where('demoNav.2', [
                    'key' => 'paginated-pages',
                    'group' => 'core',
                    'label' => 'Paginated Pages & History',
                    'href' => '/demo/paginated-pages',
                    'description' => 'Offset/Cursor/Simple/Keyset & URL history modes',
                    'active' => false,
                ])
                ->where('demoNav.23', [
                    'key' => 'extending',
                    'group' => 'theming-dx',
                    'label' => 'Extending Classes',
                    'href' => '/demo/extending',
                    'description' => 'Custom Table, Column, Cell, Filter, Action & View blueprints',
                    'active' => false,
                ])
                ->where('demoNav.18', [
                    'key' => 'relationships',
                    'group' => 'relationships-io',
                    'label' => 'Eloquent Relationships',
                    'href' => '/demo/relationships',
                    'description' => 'All 12 Eloquent relationships, nested dot-notation & labels',
                    'active' => false,
                ])
                ->where('demoNav.24', [
                    'key' => 'security',
                    'group' => 'enterprise-gov',
                    'label' => 'Policies, Guardrails & Security',
                    'href' => '/demo/security',
                    'description' => 'OrderPolicy RBAC, signed row keys, guardrails & idempotency',
                    'active' => false,
                ])
                ->where('demoNav.20', [
                    'key' => 'theming',
                    'group' => 'theming-dx',
                    'label' => 'CSS Tokens & Layout Presets',
                    'href' => '/demo/theming',
                    'description' => 'Live theme, dark mode, RTL, density & filter layouts',
                    'active' => false,
                ])
                ->where('demoNav.39', [
                    'key' => 'stress-test',
                    'group' => 'scale',
                    'label' => '1.05M Shipments & Plans',
                    'href' => '/demo/stress-test',
                    'description' => '1.05M shipments, cursor telemetry & EXPLAIN query plans',
                    'active' => false,
                ])
                ->where('demoNav.1', [
                    'key' => 'infinite-scroll',
                    'group' => 'core',
                    'label' => 'Infinite Scroll & Skeletons',
                    'href' => '/demo/infinite-scroll',
                    'description' => 'Auto-load scroll, zero-jump skeletons & pinning',
                    'active' => false,
                ])
                ->where('demoNav.3', [
                    'key' => 'unpaginated',
                    'group' => 'core',
                    'label' => 'Unpaginated (All Rows)',
                    'href' => '/demo/unpaginated',
                    'description' => 'PaginationMode::None, zero LIMIT/OFFSET',
                    'active' => false,
                ])
                ->where('demoNav.37', [
                    'key' => 'ai-assistant',
                    'group' => 'automation-ai',
                    'label' => 'AI Assistant',
                    'href' => '/demo/ai-assistant',
                    'description' => 'NL query bar, executive summary & AI command palette',
                    'active' => false,
                ])
                ->where('demoNav.30', [
                    'key' => 'governance',
                    'group' => 'enterprise-gov',
                    'label' => 'Export Governance & Dry-Run',
                    'href' => '/demo/governance',
                    'description' => 'DLP watermarks, export quotas & bulk action dry-run',
                    'active' => false,
                ])
                ->where('demoNav.34', [
                    'key' => 'automation',
                    'group' => 'automation-ai',
                    'label' => 'Schedules & Threshold Alerts',
                    'href' => '/demo/automation',
                    'description' => 'Self-service recurring reports & threshold/delta alerts',
                    'active' => false,
                ])
                ->where('demoNav.17', [
                    'key' => 'planning',
                    'group' => 'cells-views',
                    'label' => 'TreeGrid & Gantt Planning',
                    'href' => '/demo/planning',
                    'description' => 'Hierarchical TreeGrid rollups & resource Gantt',
                    'active' => false,
                ])
                ->where('demoNav.32', [
                    'key' => 'audit',
                    'group' => 'enterprise-gov',
                    'label' => 'Audit, Snapshots & Break-Glass',
                    'href' => '/demo/audit',
                    'description' => 'Change history, frozen period snapshots & break-glass PII',
                    'active' => false,
                ])
                ->where('demoNav.36', [
                    'key' => 'analytics',
                    'group' => 'automation-ai',
                    'label' => 'Attachments & Period Analytics',
                    'href' => '/demo/analytics',
                    'description' => 'Inline JSON file attachments & period-over-period sparklines',
                    'active' => false,
                ])
                ->where('demoNav.42', [
                    'key' => 'scale-virtualized',
                    'group' => 'scale',
                    'label' => 'Virtualized & High-Volume',
                    'href' => '/demo/scale/virtualized',
                    'description' => 'Virtual scroll & 1k-10k unpaginated slice performance',
                    'active' => false,
                ])
            );
    }

    public function test_switches_between_admin_manager_viewer_and_guest_personas(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        foreach ([
            'admin' => ['email' => 'admin@tabula.test', 'name' => 'Alex Mercer'],
            'manager' => ['email' => 'manager@tabula.test', 'name' => 'Jordan Taylor'],
            'viewer' => ['email' => 'viewer@tabula.test', 'name' => 'Sam Rivera'],
        ] as $role => $expected) {
            $response = $this->post(route('demo.persona.store'), ['persona' => $role]);

            $response->assertStatus(303)
                ->assertRedirect(route('orders.index'))
                ->assertSessionHas('demo.persona', $role);

            $this->assertAuthenticated();
            $this->assertSame($expected['email'], auth()->user()?->email);

            $this->get(route('orders.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('demoPersona', [
                        'role' => $role,
                        'name' => $expected['name'],
                        'email' => $expected['email'],
                    ])
                );
        }

        // Switch back to guest (with no referer header, falls back to orders.index)
        $guestResponse = $this->post(route('demo.persona.store'), ['persona' => 'guest']);

        $guestResponse->assertStatus(303)
            ->assertRedirect(route('orders.index'))
            ->assertSessionHas('demo.persona', 'guest');

        $this->assertGuest();

        $this->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demoPersona', [
                    'role' => 'guest',
                    'name' => 'Guest Visitor',
                    'email' => null,
                ])
            );
    }

    public function test_switches_personas_using_referer_when_provided(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $response = $this
            ->from('/orders?page=2')
            ->post(route('demo.persona.store'), ['persona' => 'admin']);

        $response->assertStatus(303)
            ->assertRedirect('/orders?page=2')
            ->assertSessionHas('demo.persona', 'admin');
    }

    public function test_rejects_invalid_persona_and_unseeded_persona_users(): void
    {
        // Unseeded database rejects valid non-guest persona with 422 validation error.
        $this->postJson(route('demo.persona.store'), ['persona' => 'admin'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['persona']);

        $this->assertGuest();

        // Invalid persona choice fails validation.
        $this->seed(DemoShowcaseSeeder::class);

        $this->postJson(route('demo.persona.store'), ['persona' => 'superadmin'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['persona']);

        $this->postJson(route('demo.persona.store'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['persona']);
    }

    public function test_demo_nav_marks_registered_get_route_as_active_and_legacy_routes_redirect(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $routeChecks = [
            ['/demo/orders', 'Demo/Orders', 0],
            ['/demo/infinite-scroll', 'Demo/InfiniteScroll', 1],
            ['/demo/paginated-pages', 'Demo/PaginatedPages', 2],
            ['/demo/unpaginated', 'Demo/Unpaginated', 3],
            ['/demo/details', 'Demo/Details', 4],
            ['/demo/querying', 'Demo/Querying', 5],
            ['/demo/data-sources', 'Demo/DataSources', 6],
            ['/demo/prefill', 'Demo/Prefill', 7],
            ['/demo/headless', 'Demo/Headless', 8],
            ['/demo/extending', 'Demo/Extending', 23],
            ['/demo/relationships', 'Demo/Relationships', 18],
            ['/demo/theming', 'Demo/Theming', 20],
            ['/demo/plugin-customization', 'Demo/PluginCustomization', 21],
            ['/demo/ejecting', 'Demo/Ejecting', 22],
            ['/demo/security', 'Demo/Security', 24],
            ['/demo/realtime-and-hooks', 'Demo/RealtimeAndHooks', 25],
            ['/demo/public-embed', 'Demo/PublicEmbed', 27],
            ['/demo/scheduled-exports', 'Demo/ScheduledExports', 28],
            ['/demo/cli-reference', 'Demo/CliReference', 29],
            ['/demo/governance', 'Demo/Governance', 30],
            ['/demo/approvals', 'Demo/Approvals', 31],
            ['/demo/audit', 'Demo/Audit', 32],
            ['/demo/collaboration', 'Demo/Collaboration', 33],
            ['/demo/automation', 'Demo/Automation', 34],
            ['/demo/dynamic-schema', 'Demo/DynamicSchema', 35],
            ['/demo/analytics', 'Demo/Analytics', 36],
            ['/demo/ai-assistant', 'Demo/AiAssistant', 37],
            ['/demo/ai-observability', 'Demo/AiObservability', 38],
            ['/demo/stress-test', 'Demo/StressTest', 39],
            ['/demo/planning', 'Demo/Planning', 17],
        ];

        $ensurePagesExist = (bool) config('inertia.testing.ensure_pages_exist', true);

        try {
            foreach ($routeChecks as [$uri, $component, $activeIndex]) {
                $shouldExist = is_file(resource_path("js/Pages/{$component}.vue"));
                config(['inertia.testing.ensure_pages_exist' => $shouldExist]);

                $prevIndex = $activeIndex > 0 ? $activeIndex - 1 : 1;
                $nextIndex = $activeIndex < 42 ? $activeIndex + 1 : 41;

                $this->get($uri)
                    ->assertOk()
                    ->assertInertia(fn (Assert $page) => $page
                        ->component($component, shouldExist: $shouldExist)
                        ->has('demoNav', 43)
                        ->where("demoNav.{$activeIndex}.active", true)
                        ->where("demoNav.{$prevIndex}.active", false)
                        ->where("demoNav.{$nextIndex}.active", false)
                    );
            }
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $ensurePagesExist]);
        }

        $redirects = [
            '/demo/enterprise' => '/demo/security',
            '/demo/views-and-io' => '/demo/saved-views',
            '/demo/details-and-querying' => '/demo/details',
            '/demo/audit-and-collaboration' => '/demo/audit',
            '/demo/automation-and-schema' => '/demo/automation',
            '/demo/analytics-and-ingestion' => '/demo/analytics',
        ];

        foreach ($redirects as $legacyUri => $canonicalUri) {
            $this->get($legacyUri)
                ->assertStatus(302)
                ->assertRedirect($canonicalUri);
        }
    }
}
