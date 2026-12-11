<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Http\Controllers\DemoEnterpriseController;
use App\Models\Order;
use App\Models\User;
use App\Policies\OrderPolicy;
use App\Tables\Enterprise\AutoColumnsOrdersTable;
use App\Tables\Enterprise\PolicyOrdersTable;
use App\Tables\OrdersTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Events\TableComponentInteracted;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoEnterpriseShowcaseTest extends TestCase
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

    public function test_enterprise_page_renders_policy_table_auto_columns_table_nav_and_enterprise_props(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Cache::forget(DemoEnterpriseController::OBSERVABILITY_CACHE_KEY);
        Cache::forget(PolicyOrdersTable::HOOK_TELEMETRY_CACHE_KEY);
        Model::preventLazyLoading(true);

        $securityShouldExist = is_file(resource_path('js/Pages/Demo/Security.vue'));
        $securityProps = [];

        $this->get('/demo/security')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($securityShouldExist, &$securityProps): void {
                $page->component('Demo/Security', shouldExist: $securityShouldExist)
                    ->has('demoNav', 43)
                    ->where('demoNav.24', [
                        'key' => 'security',
                        'group' => 'enterprise-gov',
                        'label' => 'Policies, Guardrails & Security',
                        'href' => '/demo/security',
                        'description' => 'OrderPolicy RBAC, signed row keys, guardrails & idempotency',
                        'active' => true,
                    ])
                    ->where('demoNav.25.key', 'realtime-and-hooks')
                    ->where('demoNav.25.active', false)
                    ->where('demoNav.29.key', 'cli-reference')
                    ->where('demoNav.29.active', false)
                    ->where('demoNav.20.key', 'theming')
                    ->where('demoNav.20.active', false)
                    ->where('demoNav.39.key', 'stress-test')
                    ->where('demoNav.39.active', false)
                    ->where('encoderMode', 'encrypted')
                    ->where('guardrailsConfig', [
                        'max_execution_ms' => 5000,
                        'max_filter_count' => 12,
                        'max_search_terms' => 6,
                        'throttle' => '120,1',
                    ])
                    ->missing('policyMatrix')
                    ->missing('cliCommands')
                    ->missing('generatorExamples')
                    ->missing('autoColumnsTable')
                    ->missing('recentEvents')
                    ->where('policyTable.schema.name', 'policy_orders')
                    ->where('policyTable.schema.url_param_prefix', 'ent_policy')
                    ->where('policyTable.schema.inertia_prop', 'policyTable')
                    ->where('policyTable.schema.capabilities.keyboard_navigation', true)
                    ->where('policyTable.schema.capabilities.command_palette', true)
                    ->where('policyTable.schema.capabilities.row_selection', true)
                    ->where('policyTable.schema.capabilities.multi_sort', true)
                    ->where('policyTable.schema.capabilities.row_expanding', true)
                    ->where('hookTelemetry.hooks_executed', [
                        'beforeQuery',
                        'afterPaginate',
                        'authorizeMany',
                        'transformRow',
                    ])
                    ->where('hookTelemetry.last_endpoint', 'inertia')
                    ->where('hookTelemetry.page_row_count', 10)
                    ->where('hookTelemetry.updatable_rows_in_page', 0)
                    ->has('hookTelemetry.request_hooks', 4);

                $securityProps = $page->toArray()['props'];
            });

        $firstRowMeta = $securityProps['policyTable']['data'][0]['meta']['lifecycle_hooks'] ?? null;
        $this->assertIsArray($firstRowMeta);
        $this->assertTrue($firstRowMeta['beforeQuery'] ?? false);
        $this->assertTrue($firstRowMeta['afterPaginate'] ?? false);
        $this->assertTrue($firstRowMeta['authorizeMany'] ?? false);
        $this->assertTrue($firstRowMeta['transformRow'] ?? false);
        $this->assertSame('encrypted', $firstRowMeta['encoder_mode'] ?? null);

        $realtimeShouldExist = is_file(resource_path('js/Pages/Demo/RealtimeAndHooks.vue'));
        $realtimeProps = [];

        $this->get('/demo/realtime-and-hooks')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($realtimeShouldExist, &$realtimeProps): void {
                $page->component('Demo/RealtimeAndHooks', shouldExist: $realtimeShouldExist)
                    ->has('demoNav', 43)
                    ->where('demoNav.25.key', 'realtime-and-hooks')
                    ->where('demoNav.25.active', true)
                    ->where('autoColumnsTable.schema.name', 'auto_columns_orders')
                    ->where('autoColumnsTable.schema.url_param_prefix', 'ent_auto')
                    ->where('autoColumnsTable.schema.inertia_prop', 'autoColumnsTable')
                    ->where('autoColumnsTable.schema.default_density', 'compact')
                    ->where('autoColumnsTable.schema.broadcast', [
                        'channel' => 'orders.demo',
                        'events' => ['OrderUpdated'],
                        'mode' => 'banner',
                    ])
                    ->where('autoColumnsTable.endpoints.export', null)
                    ->where('autoColumnsTable.endpoints.import', null)
                    ->where('autoColumnsTable.endpoints.import_template', null)
                    ->has('hookTelemetry.request_hooks', 4);

                $realtimeProps = $page->toArray()['props'];
            });

        $autoCols = array_column($realtimeProps['autoColumnsTable']['schema']['columns'], 'key');
        $this->assertCount(12, $autoCols);
        $this->assertEqualsCanonicalizing([
            'order_number',
            'customer_name',
            'customer_email',
            'category',
            'status',
            'items_count',
            'amount_cents',
            'currency',
            'ordered_at',
            'shipped_at',
            'sort_order',
            'created_at',
        ], $autoCols);

        $eventTables = array_column($realtimeProps['recentEvents'], 'table_name');
        $this->assertContains('policy_orders', $eventTables);
        $this->assertContains('auto_columns_orders', $eventTables);

        $cliShouldExist = is_file(resource_path('js/Pages/Demo/CliReference.vue'));
        $cliProps = [];

        $this->get('/demo/cli-reference')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($cliShouldExist, &$cliProps): void {
                $page->component('Demo/CliReference', shouldExist: $cliShouldExist)
                    ->has('demoNav', 43)
                    ->where('demoNav.29.key', 'cli-reference')
                    ->where('demoNav.29.active', true)
                    ->has('cliCommands', 17)
                    ->has('generatorExamples', 2);

                $cliProps = $page->toArray()['props'];
            });

        $commandNames = array_column($cliProps['cliCommands'], 'command');
        $this->assertCount(17, $commandNames);
        $this->assertContains('tabula:doctor', $commandNames);
        $this->assertContains('tabula:types', $commandNames);
        $this->assertContains('tabula:run-scheduled-exports', $commandNames);
        $this->assertContains('tabula:generate', $commandNames);
        $this->assertContains('tabula:run-alerts', $commandNames);
        $this->assertContains('tabula:approvals:check-sla', $commandNames);
        $this->assertContains('tabula:run-import-ingestion', $commandNames);
        $this->assertContains('tabula:ai-eval', $commandNames);
    }

    public function test_order_policy_enforces_exact_role_permissions_across_guest_viewer_manager_and_admin(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        $policy = new OrderPolicy;
        $sampleOrder = Order::query()->firstOrFail();

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();

        // Direct policy assertions across all 4 roles
        $this->assertTrue($policy->viewAny(null));
        $this->assertTrue($policy->view(null, $sampleOrder));
        $this->assertFalse($policy->create(null));
        $this->assertFalse($policy->update(null, $sampleOrder));
        $this->assertFalse($policy->delete(null, $sampleOrder));
        $this->assertFalse($policy->restore(null, $sampleOrder));
        $this->assertFalse($policy->forceDelete(null, $sampleOrder));
        $this->assertFalse($policy->export(null));
        $this->assertFalse($policy->import(null));

        $this->assertTrue($policy->viewAny($viewer));
        $this->assertTrue($policy->export($viewer));
        $this->assertFalse($policy->create($viewer));
        $this->assertFalse($policy->update($viewer, $sampleOrder));
        $this->assertFalse($policy->delete($viewer, $sampleOrder));
        $this->assertFalse($policy->restore($viewer, $sampleOrder));
        $this->assertFalse($policy->forceDelete($viewer, $sampleOrder));
        $this->assertFalse($policy->import($viewer));

        $this->assertTrue($policy->create($manager));
        $this->assertTrue($policy->update($manager, $sampleOrder));
        $this->assertTrue($policy->delete($manager, $sampleOrder));
        $this->assertTrue($policy->restore($manager, $sampleOrder));
        $this->assertFalse($policy->forceDelete($manager, $sampleOrder));
        $this->assertTrue($policy->export($manager));
        $this->assertTrue($policy->import($manager));

        $this->assertTrue($policy->forceDelete($admin, $sampleOrder));

        // Ensure Gate::policy(Order::class, OrderPolicy::class) does not break explicit authorize() tables
        $this->table(OrdersTable::class)->get()->assertOk();

        // 1. Guest: read-only + row details allowed; exports, imports, actions, and ToggleCell forbidden
        $guestData = $this->getJson('/demo/security/data')->assertOk();
        $this->assertSame([], $guestData->json('schema.header_actions'));
        $this->assertSame([], $guestData->json('schema.row_actions'));
        $this->assertSame([], $guestData->json('schema.bulk_actions'));
        $this->assertFalse($guestData->json('schema.capabilities.exports'));
        $this->assertFalse($guestData->json('schema.capabilities.imports'));
        $this->assertArrayNotHasKey('is_priority', $guestData->json('data.0._interactions') ?? []);

        $guestRowKey = (string) $guestData->json('data.0._key');
        $this->getJson('/demo/security/row/'.urlencode($guestRowKey).'/details')->assertOk();

        $this->postJson('/demo/security/export', ['format' => 'csv', 'scope' => 'filtered'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to export data.');
        $this->getJson('/demo/security/import/template')
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to download import templates.');
        $this->postJson('/demo/security/action', ['scope' => 'table', 'action' => 'create', 'input' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to execute this action.');
        $this->postJson('/demo/security/action', ['scope' => 'row', 'action' => 'edit', 'row_key' => $guestRowKey, 'input' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to execute this action.');
        $this->postJson('/demo/security/set', [
            'operation' => 'component_interaction',
            'row_key' => $guestRowKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to edit this field.');

        // 2. Viewer: can export, cannot import or mutate
        $this->actingAs($viewer);
        $viewerData = $this->getJson('/demo/security/data')->assertOk();
        $this->assertTrue($viewerData->json('schema.capabilities.exports'));
        $this->assertFalse($viewerData->json('schema.capabilities.imports'));
        $this->assertSame([], $viewerData->json('schema.header_actions'));
        $this->assertSame([], $viewerData->json('schema.row_actions'));
        $this->assertArrayNotHasKey('is_priority', $viewerData->json('data.0._interactions') ?? []);

        $this->post('/demo/security/export', ['format' => 'csv', 'scope' => 'filtered'])->assertOk();
        $this->getJson('/demo/security/import/template')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to download import templates.');
        $this->postJson('/demo/security/action', ['scope' => 'table', 'action' => 'create', 'input' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to execute this action.');
        $this->postJson('/demo/security/set', [
            'operation' => 'component_interaction',
            'row_key' => (string) $viewerData->json('data.0._key'),
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to edit this field.');

        // 3. Manager: can create, update, ToggleCell, delete, restore, export, import; CANNOT forceDelete
        $this->actingAs($manager);
        $managerData = $this->getJson('/demo/security/data')->assertOk();
        $this->assertTrue($managerData->json('schema.capabilities.exports'));
        $this->assertTrue($managerData->json('schema.capabilities.imports'));

        $headerKeys = array_column($managerData->json('schema.header_actions'), 'key');
        $rowActionKeys = array_column($managerData->json('schema.row_actions'), 'key');
        $this->assertContains('create', $headerKeys);
        $this->assertContains('edit', $rowActionKeys);
        $this->assertContains('delete', $rowActionKeys);
        $this->assertContains('restore', $rowActionKeys);
        $this->assertNotContains('force_delete', $rowActionKeys);
        $this->assertSame(['toggle'], $managerData->json('data.0._interactions.is_priority'));

        $firstOrderNumber = (string) $managerData->json('data.0.cells.order_number');
        $firstOrder = Order::query()->where('order_number', $firstOrderNumber)->firstOrFail();
        $targetVip = ($firstOrder->metadata['priority_tier'] ?? 'standard') !== 'vip';

        $this->postJson('/demo/security/set', [
            'operation' => 'component_interaction',
            'row_key' => (string) $managerData->json('data.0._key'),
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => $targetVip],
        ])->assertOk();
        $this->assertSame($targetVip ? 'vip' : 'standard', $firstOrder->fresh()?->metadata['priority_tier'] ?? null);

        $this->postJson('/demo/security/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => [
                'order_number' => 'ORD-ENT-9901',
                'customer_name' => 'Policy Created Co',
                'customer_email' => 'policy-created@tabula.test',
                'category' => OrderCategory::Software->value,
                'status' => OrderStatus::Pending->value,
                'items_count' => 2,
                'amount_cents' => 32000,
                'currency' => 'USD',
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $createdOrder = Order::query()->where('order_number', 'ORD-ENT-9901')->firstOrFail();

        $this->table(PolicyOrdersTable::class)
            ->rowAction('edit', $createdOrder, [
                'customer_name' => 'Policy Updated Co',
                'status' => OrderStatus::Processing->value,
                'amount_cents' => 45000,
                'notes' => 'Updated via PolicyOrdersTable',
            ])
            ->assertActionSucceeded();
        $this->assertSame('Policy Updated Co', $createdOrder->fresh()?->customer_name);

        // Manager can delete & restore, but cannot force_delete
        $this->table(PolicyOrdersTable::class)->rowAction('delete', $createdOrder)->assertActionSucceeded();
        $this->assertTrue($createdOrder->fresh()?->trashed() ?? false);

        $this->table(PolicyOrdersTable::class)
            ->rowAction('force_delete', $createdOrder)
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to execute this action.');

        $this->table(PolicyOrdersTable::class)->rowAction('restore', $createdOrder)->assertActionSucceeded();
        $this->assertFalse($createdOrder->fresh()?->trashed() ?? true);

        // Manager import commit works via OrderPolicy::import
        $this->get('/demo/security/import/template')->assertOk();
        $csvUpload = UploadedFile::fake()->createWithContent('policy-import.csv', implode("\n", [
            'order_number,customer_name,customer_email,category,status,items_count,amount_cents,currency',
            'ORD-ENT-IMP-1,Policy Import Co,import@tabula.test,software,pending,3,64000,USD',
        ]));
        $preview = $this->postJson('/demo/security/import/preview', ['file' => $csvUpload])->assertOk();
        $this->postJson('/demo/security/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        // 4. Admin: has force_delete + full updatable count in hook telemetry
        $this->actingAs($admin);
        $adminData = $this->getJson('/demo/security/data')->assertOk();
        $adminRowActions = array_column($adminData->json('schema.row_actions'), 'key');
        $this->assertContains('force_delete', $adminRowActions);
        $this->assertSame(10, PolicyOrdersTable::hookTelemetry()['updatable_rows_in_page']);

        $this->table(PolicyOrdersTable::class)->rowAction('delete', $createdOrder)->assertActionSucceeded();
        $this->table(PolicyOrdersTable::class)->rowAction('force_delete', $createdOrder)->assertActionSucceeded();
        $this->assertNull(Order::withTrashed()->find($createdOrder->id));
    }

    public function test_encoder_query_parameter_switches_between_encrypted_tb1_and_plain_row_keys(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $encryptedRes = $this->getJson('/demo/security/data')->assertOk();
        $encryptedKey = (string) $encryptedRes->json('data.0._key');
        $this->assertStringStartsWith('tb1_', $encryptedKey);
        $this->assertSame('encrypted', $encryptedRes->json('data.0.meta.lifecycle_hooks.encoder_mode'));

        $this->get('/demo/security?encoder=plain')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Security', shouldExist: is_file(resource_path('js/Pages/Demo/Security.vue')))
                ->where('encoderMode', 'plain')
            );

        $plainRes = $this->getJson('/demo/security/data?encoder=plain')->assertOk();
        $plainKey = (string) $plainRes->json('data.0._key');
        $orderNumber = (string) $plainRes->json('data.0.cells.order_number');
        $order = Order::query()->where('order_number', $orderNumber)->firstOrFail();

        $this->assertSame((string) $order->id, $plainKey);
        $this->assertFalse(str_starts_with($plainKey, 'tb1_'));
        $this->assertSame('plain', $plainRes->json('data.0.meta.lifecycle_hooks.encoder_mode'));

        // Mutations using plain encoder decode plain ID cleanly when ?encoder=plain is supplied
        $manager = User::query()->where('role', UserRole::Manager)->firstOrFail();
        $this->actingAs($manager);

        $this->postJson('/demo/security/action?encoder=plain', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $plainKey,
            'input' => [
                'customer_name' => 'Plain Encoder Updated',
                'status' => $order->status->value,
                'amount_cents' => $order->amount_cents,
                'notes' => 'Plain key verified',
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame('Plain Encoder Updated', $order->fresh()?->customer_name);

        // Next request without ?encoder=plain defaults back to encrypted (no session stickiness)
        $afterRes = $this->getJson('/demo/security/data')->assertOk();
        $this->assertStringStartsWith('tb1_', (string) $afterRes->json('data.0._key'));
    }

    public function test_table_guardrails_enforce_max_search_terms_and_max_filter_count(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->getJson('/demo/security/data?'.http_build_query([
            'ent_policy' => ['search' => 'one two three four five six'],
        ]))->assertOk();

        $this->getJson('/demo/security/data?'.http_build_query([
            'ent_policy' => ['search' => 'one two three four five six seven'],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['search']);

        $tooManyFilters = [];
        for ($i = 1; $i <= 13; $i++) {
            $tooManyFilters["extra_{$i}"] = 'val';
        }

        $this->getJson('/demo/security/data?'.http_build_query([
            'ent_policy' => ['filters' => $tooManyFilters],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filters']);
    }

    public function test_auto_columns_orders_table_excludes_export_and_import_routes_and_supports_scoped_query(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $res = $this->getJson('/demo/enterprise/auto-columns')->assertOk();
        $this->assertCount(12, $res->json('schema.columns'));
        $this->assertNull($res->json('endpoints.export'));
        $this->assertNull($res->json('endpoints.import'));
        $this->assertNull($res->json('endpoints.import_template'));
        $this->assertSame('orders.demo', $res->json('schema.broadcast.channel'));
        $this->assertSame('compact', $res->json('schema.default_density'));

        $filtered = $this->getJson('/demo/enterprise/auto-columns?'.http_build_query([
            'ent_auto' => [
                'search' => 'ORD-2026',
                'filters' => ['status' => OrderStatus::Pending->value],
            ],
        ]))->assertOk();

        $this->assertNotEmpty($filtered->json('data'));
        foreach ($filtered->json('data') as $row) {
            $this->assertSame(OrderStatus::Pending->value, $row['cells']['status']);
        }

        $this->table(AutoColumnsOrdersTable::class)
            ->search('ORD-2026')
            ->filter('status', OrderStatus::Pending->value)
            ->get()
            ->assertOk();

        $exportRes = $this->postJson('/demo/enterprise/auto-columns/export', ['format' => 'csv']);
        $this->assertContains($exportRes->getStatusCode(), [404, 405]);

        $importRes = $this->postJson('/demo/enterprise/auto-columns/import', []);
        $this->assertContains($importRes->getStatusCode(), [404, 405]);

        $templateRes = $this->getJson('/demo/enterprise/auto-columns/import/template');
        $this->assertContains($templateRes->getStatusCode(), [404, 405]);
    }

    public function test_auto_columns_orders_table_supports_flat_page_pagination_query_parameter(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $page1 = $this->getJson('/demo/enterprise/auto-columns?page=1')->assertOk();
        $page2 = $this->getJson('/demo/enterprise/auto-columns?page=2')->assertOk();

        $this->assertSame(1, $page1->json('meta.current_page'));
        $this->assertSame(2, $page2->json('meta.current_page'));
        $this->assertCount(10, $page1->json('data'));
        $this->assertCount(10, $page2->json('data'));

        $page1Keys = array_column($page1->json('data'), '_key');
        $page2Keys = array_column($page2->json('data'), '_key');

        $this->assertCount(10, $page1Keys);
        $this->assertCount(10, $page2Keys);
        $this->assertSame([], array_intersect($page1Keys, $page2Keys));
    }

    public function test_idempotency_endpoint_replays_identical_requests_and_rejects_payload_mismatch(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $payload = ['reference' => 'ENT-42', 'note' => 'first run'];

        // Start guest session and carry session cookie with credentials across JSON requests just like a browser
        $this->startSession();
        $sessionCookieName = (string) config('session.cookie');
        $sessionId = (string) session()->getId();

        $first = $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/demo/security/idempotency-test', $payload, [
                'Idempotency-Key' => 'ent-test-key-1',
            ])
            ->assertOk();

        $this->assertNull($first->headers->get('Idempotent-Replayed'));
        $first->assertJsonPath('ok', true)
            ->assertJsonPath('reference', 'ENT-42')
            ->assertJsonPath('actor_role', 'guest');

        $second = $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/demo/security/idempotency-test', $payload, [
                'Idempotency-Key' => 'ent-test-key-1',
            ])
            ->assertOk();

        $this->assertSame('true', $second->headers->get('Idempotent-Replayed'));
        $this->assertSame($first->json('execution_id'), $second->json('execution_id'));
        $this->assertSame($first->json('payload_digest'), $second->json('payload_digest'));

        // Legacy helper route alias also persists & replays identically
        $legacyFirst = $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/demo/enterprise/idempotency-test', $payload, [
                'Idempotency-Key' => 'ent-test-key-legacy',
            ])
            ->assertOk();
        $this->assertNull($legacyFirst->headers->get('Idempotent-Replayed'));

        $legacyReplay = $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/demo/enterprise/idempotency-test', $payload, [
                'Idempotency-Key' => 'ent-test-key-legacy',
            ])
            ->assertOk();
        $this->assertSame('true', $legacyReplay->headers->get('Idempotent-Replayed'));
        $this->assertSame($legacyFirst->json('execution_id'), $legacyReplay->json('execution_id'));

        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->postJson('/demo/security/idempotency-test', ['reference' => 'ENT-99', 'note' => 'changed'], [
                'Idempotency-Key' => 'ent-test-key-1',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'idempotency_key_reused')
            ->assertJsonValidationErrors(['idempotency_key']);

        // Also verify authenticated actor isolation with the same Idempotency-Key
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $managerFirst = $this->postJson('/demo/security/idempotency-test', $payload, [
            'Idempotency-Key' => 'ent-test-key-1',
        ])->assertOk();

        $this->assertNull($managerFirst->headers->get('Idempotent-Replayed'));
        $managerFirst->assertJsonPath('actor_role', 'manager');
        $this->assertNotSame($first->json('execution_id'), $managerFirst->json('execution_id'));

        $managerReplay = $this->postJson('/demo/security/idempotency-test', $payload, [
            'Idempotency-Key' => 'ent-test-key-1',
        ])->assertOk();

        $this->assertSame('true', $managerReplay->headers->get('Idempotent-Replayed'));
        $this->assertSame($managerFirst->json('execution_id'), $managerReplay->json('execution_id'));
    }

    public function test_observability_listeners_capture_query_action_and_interaction_events_capped_at_15(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Cache::forget(DemoEnterpriseController::OBSERVABILITY_CACHE_KEY);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $dataRes = $this->getJson('/demo/security/data')->assertOk();
        $rowKey = (string) $dataRes->json('data.0._key');
        $orderNumber = (string) $dataRes->json('data.0.cells.order_number');
        $order = Order::query()->where('order_number', $orderNumber)->firstOrFail();

        $this->postJson('/demo/security/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertOk();

        $this->table(PolicyOrdersTable::class)
            ->rowAction('edit', $order, [
                'customer_name' => 'Observability Verified',
                'status' => $order->status->value,
                'amount_cents' => $order->amount_cents,
                'notes' => 'Audited',
            ])
            ->assertActionSucceeded();

        $feed = $this->getJson('/demo/realtime-and-hooks/observability')->assertOk();
        $events = $feed->json('events');
        $this->assertIsArray($events);

        $eventTypes = array_column($events, 'event_type');
        $this->assertContains('TableQueryExecuted', $eventTypes);
        $this->assertContains('TableComponentInteracted', $eventTypes);
        $this->assertContains('TableActionExecuted', $eventTypes);

        // Verify bounded cap at 15 most recent events (and legacy alias parity)
        for ($i = 0; $i < 18; $i++) {
            $this->getJson('/demo/security/data')->assertOk();
        }

        $capped = $this->getJson('/demo/realtime-and-hooks/observability')->assertOk();
        $this->assertCount(15, $capped->json('events'));
        $this->getJson('/demo/enterprise/observability')->assertOk()->assertJsonCount(15, 'events');
    }

    public function test_observability_feed_redacts_revealed_value_and_sensitive_metadata(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Cache::forget(DemoEnterpriseController::OBSERVABILITY_CACHE_KEY);

        $syntheticSecrets = [
            'TAX-SECRET-9999',
            'PASS-SECRET-1111',
            'TOK-SECRET-2222',
            'CLIENT-SECRET-3333',
            'TAXID-SECRET-4444',
            'BEARER-SECRET-5555',
            'NESTED-REVEAL-6666',
            'TOGGLE-STRIP-7777',
        ];

        TableComponentInteracted::dispatch(
            PolicyOrdersTable::class,
            'policy_orders',
            'row-1',
            'tax_id',
            'reveal',
            null,
            '127.0.0.1',
            [
                'revealed_value' => 'TAX-SECRET-9999',
                'nested' => [
                    'api_token' => 'TOK-SECRET-2222',
                ],
            ],
        );

        TableComponentInteracted::dispatch(
            PolicyOrdersTable::class,
            'policy_orders',
            'row-2',
            'is_priority',
            'toggle',
            null,
            '127.0.0.1',
            [
                'revealed_value' => 'TOGGLE-STRIP-7777',
                'client_secret' => 'CLIENT-SECRET-3333',
            ],
        );

        DemoEnterpriseController::recordObservabilityEvent([
            'event_type' => 'TableActionExecuted',
            'table_name' => 'policy_orders',
            'table_class' => 'PolicyOrdersTable',
            'actor' => 'Security Test (admin)',
            'summary' => 'Sensitive payload scrubbing check',
            'details' => [
                'column_key' => 'tax_id',
                'interaction' => 'reveal',
                'row_key' => 'row-9',
                'changed_fields' => ['status'],
                'fqcn' => PolicyOrdersTable::class,
                'password' => 'PASS-SECRET-1111',
                'Authorization' => 'BEARER-SECRET-5555',
                'nested' => [
                    'revealed_value' => 'NESTED-REVEAL-6666',
                    'TAX_ID' => 'TAXID-SECRET-4444',
                    'taxId' => 'TAXID-SECRET-4444',
                    'tax-id' => 'TAXID-SECRET-4444',
                    'deep' => [
                        'client_secret' => 'CLIENT-SECRET-3333',
                        'api_token' => 'TOK-SECRET-2222',
                    ],
                ],
            ],
        ]);

        $realtimeResponse = $this->get('/demo/realtime-and-hooks')->assertOk();
        $realtimeBody = $realtimeResponse->getContent();
        $this->assertIsString($realtimeBody);

        foreach ($syntheticSecrets as $secret) {
            $this->assertStringNotContainsString($secret, $realtimeBody);
        }

        $recentEvents = [];
        $realtimeResponse->assertInertia(function (Assert $page) use (&$recentEvents): void {
            $page->component('Demo/RealtimeAndHooks', shouldExist: is_file(resource_path('js/Pages/Demo/RealtimeAndHooks.vue')));
            $recentEvents = $page->toArray()['props']['recentEvents'];
        });

        $revealEvent = collect($recentEvents)->first(
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'TableComponentInteracted'
                && ($event['details']['interaction'] ?? null) === 'reveal',
        );
        $this->assertIsArray($revealEvent);
        $this->assertSame('tax_id', $revealEvent['details']['column_key']);
        $this->assertSame('reveal', $revealEvent['details']['interaction']);
        $this->assertSame('row-1', $revealEvent['details']['row_key']);
        $this->assertSame(PolicyOrdersTable::class, $revealEvent['details']['fqcn']);
        $this->assertSame('[REDACTED]', $revealEvent['details']['meta']['revealed_value']);
        $this->assertSame('[REDACTED]', $revealEvent['details']['meta']['nested']['api_token']);

        $toggleEvent = collect($recentEvents)->first(
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'TableComponentInteracted'
                && ($event['details']['interaction'] ?? null) === 'toggle',
        );
        $this->assertIsArray($toggleEvent);
        $this->assertArrayNotHasKey('revealed_value', $toggleEvent['details']['meta']);
        $this->assertSame('[REDACTED]', $toggleEvent['details']['meta']['client_secret']);

        $feedResponse = $this->getJson('/demo/realtime-and-hooks/observability')->assertOk();
        $feedContent = $feedResponse->getContent();
        $this->assertIsString($feedContent);

        foreach ($syntheticSecrets as $secret) {
            $this->assertStringNotContainsString($secret, $feedContent);
        }

        $actionEvent = collect($feedResponse->json('events'))->first(
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'TableActionExecuted'
                && ($event['summary'] ?? null) === 'Sensitive payload scrubbing check',
        );
        $this->assertIsArray($actionEvent);
        $this->assertSame('tax_id', $actionEvent['details']['column_key']);
        $this->assertSame('reveal', $actionEvent['details']['interaction']);
        $this->assertSame('row-9', $actionEvent['details']['row_key']);
        $this->assertSame(['status'], $actionEvent['details']['changed_fields']);
        $this->assertSame(PolicyOrdersTable::class, $actionEvent['details']['fqcn']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['password']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['Authorization']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['nested']['revealed_value']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['nested']['TAX_ID']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['nested']['taxId']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['nested']['tax-id']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['nested']['deep']['client_secret']);
        $this->assertSame('[REDACTED]', $actionEvent['details']['nested']['deep']['api_token']);
    }

    public function test_feat10_artisan_schema_scaffolding_commands_run_cleanly_in_dry_run_and_expose_17_cli_commands(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $props = [];
        $cliShouldExist = is_file(resource_path('js/Pages/Demo/CliReference.vue'));
        $this->get('/demo/cli-reference')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($cliShouldExist, &$props): void {
                $page->component('Demo/CliReference', shouldExist: $cliShouldExist)
                    ->has('cliCommands', 17)
                    ->has('generatorExamples', 2);
                $props = $page->toArray()['props'];
            });

        $commandNames = array_column($props['cliCommands'], 'command');
        $this->assertCount(17, array_unique($commandNames));
        $this->assertContains('tabula:generate', $commandNames);
        $this->assertContains('make:table', $commandNames);
        $this->assertContains('tabula:run-alerts', $commandNames);
        $this->assertContains('tabula:approvals:check-sla', $commandNames);
        $this->assertContains('tabula:run-import-ingestion', $commandNames);
        $this->assertContains('tabula:ai-eval', $commandNames);

        $makeTableRef = collect($props['cliCommands'])->firstWhere('command', 'make:table');
        $this->assertIsArray($makeTableRef);
        $this->assertStringContainsString('--table=', (string) ($makeTableRef['signature'] ?? ''));
        $this->assertStringContainsString('--from-table=', (string) ($makeTableRef['signature'] ?? ''));

        // Execute live dry-run schema introspection against SQLite without touching app/Tables
        $generatedDryRunTarget = app_path('Tables/DryRunOrdersGeneratedTable.php');
        $makeTableDryRunTarget = app_path('Tables/DryRunPlanningPreviewTable.php');
        $this->assertFileDoesNotExist($generatedDryRunTarget);
        $this->assertFileDoesNotExist($makeTableDryRunTarget);

        $this->artisan('tabula:generate', [
            'table' => 'orders',
            '--name' => 'DryRunOrdersGeneratedTable',
            '--with-relations' => true,
            '--with-filters' => true,
            '--with-actions' => true,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertFileDoesNotExist($generatedDryRunTarget);

        $this->artisan('make:table', [
            'name' => 'DryRunPlanningPreviewTable',
            '--table' => 'demo_planning_tasks',
            '--with-relations' => true,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertFileDoesNotExist($makeTableDryRunTarget);

        // Adversarial boundary: nonexistent database table fails cleanly without generating files
        $this->artisan('tabula:generate', [
            'table' => 'nonexistent_schema_table_xyz',
            '--dry-run' => true,
        ])->assertFailed();

        // Governance & Alert artisan commands execute cleanly
        $this->artisan('tabula:approvals:check-sla')->assertSuccessful();
        $this->artisan('tabula:run-alerts', ['--dry-run' => true])->assertSuccessful();
    }
}
