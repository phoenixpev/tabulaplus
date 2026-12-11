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
                ->has('demoNav', 23)
                ->where('demoNav.0', [
                    'key' => 'orders',
                    'label' => 'Core Orders',
                    'href' => '/demo/orders',
                    'milestone' => 'M1',
                    'description' => 'Query Engine, Pagination & Transports',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.1.status', 'live')
                ->where('demoNav.2.status', 'live')
                ->where('demoNav.3.status', 'live')
                ->where('demoNav.4.status', 'live')
                ->where('demoNav.5.status', 'live')
                ->where('demoNav.6.status', 'live')
                ->where('demoNav.7', [
                    'key' => 'headless',
                    'label' => 'Headless Markup',
                    'href' => '/demo/headless',
                    'milestone' => 'M1',
                    'description' => 'Pure @tabula/headless Custom UI',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.8', [
                    'key' => 'prefill',
                    'label' => 'Pre-Filled Tables',
                    'href' => '/demo/prefill',
                    'milestone' => 'M7',
                    'description' => 'Query State, Rows, Cohorts & Draft Edits',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.9', [
                    'key' => 'paginated-pages',
                    'label' => 'Paginated Pages',
                    'href' => '/demo/paginated-pages',
                    'milestone' => 'M1',
                    'description' => 'Separate Pages per Pagination & History',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.10', [
                    'key' => 'extending',
                    'label' => 'Extending Classes',
                    'href' => '/demo/extending',
                    'milestone' => 'M8',
                    'description' => 'Custom Tables, Columns, Cells, Filters, Actions & Views',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.11', [
                    'key' => 'relationships',
                    'label' => 'Relationships',
                    'href' => '/demo/relationships',
                    'milestone' => 'M8',
                    'description' => 'All 12 Eloquent Relationships, XLSX Lookups & Import',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.12', [
                    'key' => 'enterprise',
                    'label' => 'Enterprise & Policy',
                    'href' => '/demo/enterprise',
                    'milestone' => 'M9',
                    'description' => 'Policies, Guardrails, AutoColumns, Observability & CLI',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.13', [
                    'key' => 'theming',
                    'label' => 'Components & Theming',
                    'href' => '/demo/theming',
                    'milestone' => 'M10',
                    'description' => 'Design Tokens, TabulaPlugin, Primitives, Slots & Ejection',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.14', [
                    'key' => 'stress-test',
                    'label' => '1M+ Stress Test',
                    'href' => '/demo/stress-test',
                    'milestone' => 'Scale',
                    'description' => '1.05M Shipments, 5.35M Total Rows & Cursor Telemetry',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.15', [
                    'key' => 'infinite-scroll',
                    'label' => 'Infinite Scroll & Pinning',
                    'href' => '/demo/infinite-scroll',
                    'milestone' => 'M11',
                    'description' => 'Auto-Load Scroll, Zero-Jump Skeletons & Multi-Pin',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.16', [
                    'key' => 'unpaginated',
                    'label' => 'All Rows (No Pagination)',
                    'href' => '/demo/unpaginated',
                    'milestone' => 'M12',
                    'description' => 'PaginationMode::None, Zero LIMIT/OFFSET & Slice Scaling',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.17', [
                    'key' => 'ai-assistant',
                    'label' => 'AI Assistant',
                    'href' => '/demo/ai-assistant',
                    'milestone' => 'AI',
                    'description' => 'NL Query, Executive Summary, Import Assist & Command Palette',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.18', [
                    'key' => 'governance',
                    'label' => 'Governance & Approvals',
                    'href' => '/demo/governance',
                    'milestone' => 'GOV',
                    'description' => 'Export DLP Governance, Bulk Dry-Run Impact & Multi-Stage Approvals',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.19', [
                    'key' => 'automation-and-schema',
                    'label' => 'Automation & Schema',
                    'href' => '/demo/automation-and-schema',
                    'milestone' => 'AUTO',
                    'description' => 'Self-Service Schedules, Threshold Alerts, Formatting & Custom Schema',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.20', [
                    'key' => 'planning',
                    'label' => 'TreeGrid & Gantt',
                    'href' => '/demo/planning',
                    'milestone' => 'PLAN',
                    'description' => 'Hierarchical TreeGrid Rollups & Interactive Resource Gantt Planning',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.21', [
                    'key' => 'audit-and-collaboration',
                    'label' => 'Audit & Collaboration',
                    'href' => '/demo/audit-and-collaboration',
                    'milestone' => 'AUDIT',
                    'description' => 'Change History, Frozen Snapshots, Break-Glass Reveal, Comments & Record Merge',
                    'status' => 'live',
                    'active' => false,
                ])
                ->where('demoNav.22', [
                    'key' => 'analytics-and-ingestion',
                    'label' => 'Analytics & Ingestion',
                    'href' => '/demo/analytics-and-ingestion',
                    'milestone' => 'DATA',
                    'description' => 'Inline Attachments, Period Comparison Sparklines, Mapping Profiles & Ingestion',
                    'status' => 'live',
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

    public function test_demo_nav_marks_registered_get_route_as_live_and_active(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->get('/demo/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Orders', shouldExist: is_file(resource_path('js/Pages/Demo/Orders.vue')))
                ->where('demoNav.0.status', 'live')
                ->where('demoNav.0.active', true)
                ->where('demoNav.1.status', 'live')
                ->where('demoNav.1.active', false)
                ->where('demoNav.7.status', 'live')
                ->where('demoNav.7.active', false)
                ->where('demoNav.8.status', 'live')
                ->where('demoNav.8.active', false)
                ->where('demoNav.9.status', 'live')
                ->where('demoNav.9.active', false)
                ->where('demoNav.10.status', 'live')
                ->where('demoNav.10.active', false)
            );

        $this->get('/demo/headless')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Headless', shouldExist: is_file(resource_path('js/Pages/Demo/Headless.vue')))
                ->where('demoNav.0.status', 'live')
                ->where('demoNav.0.active', false)
                ->where('demoNav.7.status', 'live')
                ->where('demoNav.7.active', true)
                ->where('demoNav.8.status', 'live')
                ->where('demoNav.8.active', false)
                ->where('demoNav.9.status', 'live')
                ->where('demoNav.9.active', false)
                ->where('demoNav.10.status', 'live')
                ->where('demoNav.10.active', false)
            );

        $this->get('/demo/paginated-pages')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/PaginatedPages', shouldExist: is_file(resource_path('js/Pages/Demo/PaginatedPages.vue')))
                ->where('demoNav.0.status', 'live')
                ->where('demoNav.0.active', false)
                ->where('demoNav.8.status', 'live')
                ->where('demoNav.8.active', false)
                ->where('demoNav.9.status', 'live')
                ->where('demoNav.9.active', true)
                ->where('demoNav.10.status', 'live')
                ->where('demoNav.10.active', false)
            );

        $this->get('/demo/extending')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Extending', shouldExist: is_file(resource_path('js/Pages/Demo/Extending.vue')))
                ->where('demoNav.0.status', 'live')
                ->where('demoNav.0.active', false)
                ->where('demoNav.8.status', 'live')
                ->where('demoNav.8.active', false)
                ->where('demoNav.9.status', 'live')
                ->where('demoNav.9.active', false)
                ->where('demoNav.10.status', 'live')
                ->where('demoNav.10.active', true)
                ->where('demoNav.11.status', 'live')
                ->where('demoNav.11.active', false)
            );

        $this->get('/demo/relationships')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Relationships', shouldExist: is_file(resource_path('js/Pages/Demo/Relationships.vue')))
                ->where('demoNav.10.status', 'live')
                ->where('demoNav.10.active', false)
                ->where('demoNav.11.status', 'live')
                ->where('demoNav.11.active', true)
                ->where('demoNav.12.status', 'live')
                ->where('demoNav.12.active', false)
            );

        $this->get('/demo/enterprise')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Enterprise', shouldExist: is_file(resource_path('js/Pages/Demo/Enterprise.vue')))
                ->where('demoNav.11.status', 'live')
                ->where('demoNav.11.active', false)
                ->where('demoNav.12.status', 'live')
                ->where('demoNav.12.active', true)
                ->where('demoNav.13.status', 'live')
                ->where('demoNav.13.active', false)
            );

        $this->get('/demo/theming')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Theming', shouldExist: is_file(resource_path('js/Pages/Demo/Theming.vue')))
                ->where('demoNav.12.status', 'live')
                ->where('demoNav.12.active', false)
                ->where('demoNav.13.status', 'live')
                ->where('demoNav.13.active', true)
                ->where('demoNav.14.status', 'live')
                ->where('demoNav.14.active', false)
            );

        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/StressTest', shouldExist: is_file(resource_path('js/Pages/Demo/StressTest.vue')))
                ->where('demoNav.13.status', 'live')
                ->where('demoNav.13.active', false)
                ->where('demoNav.14.status', 'live')
                ->where('demoNav.14.active', true)
                ->where('demoNav.15.status', 'live')
                ->where('demoNav.15.active', false)
            );

        $this->get('/demo/infinite-scroll')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/InfiniteScroll', shouldExist: is_file(resource_path('js/Pages/Demo/InfiniteScroll.vue')))
                ->where('demoNav.14.status', 'live')
                ->where('demoNav.14.active', false)
                ->where('demoNav.15.status', 'live')
                ->where('demoNav.15.active', true)
                ->where('demoNav.16.status', 'live')
                ->where('demoNav.16.active', false)
            );

        $this->get('/demo/unpaginated')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Unpaginated', shouldExist: is_file(resource_path('js/Pages/Demo/Unpaginated.vue')))
                ->where('demoNav.15.status', 'live')
                ->where('demoNav.15.active', false)
                ->where('demoNav.16.status', 'live')
                ->where('demoNav.16.active', true)
                ->where('demoNav.17.status', 'live')
                ->where('demoNav.17.active', false)
            );

        $this->get('/demo/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/AiAssistant', shouldExist: is_file(resource_path('js/Pages/Demo/AiAssistant.vue')))
                ->where('demoNav.16.status', 'live')
                ->where('demoNav.16.active', false)
                ->where('demoNav.17.status', 'live')
                ->where('demoNav.17.active', true)
                ->where('demoNav.18.active', false)
            );

        $this->get('/demo/governance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Governance', shouldExist: is_file(resource_path('js/Pages/Demo/Governance.vue')))
                ->where('demoNav.17.active', false)
                ->where('demoNav.18.status', 'live')
                ->where('demoNav.18.active', true)
                ->where('demoNav.19.active', false)
            );

        $this->get('/demo/automation-and-schema')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/AutomationAndSchema', shouldExist: is_file(resource_path('js/Pages/Demo/AutomationAndSchema.vue')))
                ->where('demoNav.18.active', false)
                ->where('demoNav.19.status', 'live')
                ->where('demoNav.19.active', true)
                ->where('demoNav.20.active', false)
            );

        $this->get('/demo/planning')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Planning', shouldExist: is_file(resource_path('js/Pages/Demo/Planning.vue')))
                ->where('demoNav.19.active', false)
                ->where('demoNav.20.status', 'live')
                ->where('demoNav.20.active', true)
            );
    }
}
