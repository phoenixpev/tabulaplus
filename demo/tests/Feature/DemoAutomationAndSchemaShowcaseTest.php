<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Jobs\GenerateTableExportJob;
use Tests\TestCase;

final class DemoAutomationAndSchemaShowcaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_automation_and_schema_page_renders_seeded_schema_summary_and_config(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $automationShouldExist = is_file(resource_path('js/Pages/Demo/Automation.vue'));
        $dynamicSchemaShouldExist = is_file(resource_path('js/Pages/Demo/DynamicSchema.vue'));

        $this->actingAs($admin)
            ->get('/demo/automation')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Automation', shouldExist: $automationShouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.34', [
                    'key' => 'automation',
                    'group' => 'automation-ai',
                    'label' => 'Schedules & Threshold Alerts',
                    'href' => '/demo/automation',
                    'description' => 'Self-service recurring reports & threshold/delta alerts',
                    'active' => true,
                ])
                ->where('automationTable.schema.name', 'automation_orders')
                ->where('automationTable.schema.inertia_prop', 'automationTable')
                ->where('automationTable.schema.capabilities.scheduled_reports', true)
                ->where('automationTable.schema.capabilities.table_alerts', true)
                ->where('automationSummary.scheduled_exports_count', 2)
                ->where('automationSummary.alerts_count', 2)
                ->has('automationSummary.recent_alert_runs', 4),
            );

        $this->actingAs($admin)
            ->get('/demo/dynamic-schema')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/DynamicSchema', shouldExist: $dynamicSchemaShouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.35', [
                    'key' => 'dynamic-schema',
                    'group' => 'automation-ai',
                    'label' => 'Custom Fields & Formulas',
                    'href' => '/demo/dynamic-schema',
                    'description' => 'Tenant custom fields, SQL formula columns & conditional rules',
                    'active' => true,
                ])
                ->where('dynamicSchemaTable.schema.name', 'dynamic_schema_orders')
                ->where('dynamicSchemaTable.schema.inertia_prop', 'dynamicSchemaTable')
                ->where('dynamicSchemaTable.schema.conditional_formatting.can_manage', true)
                ->where('dynamicSchemaTable.schema.conditional_formatting.allow_row_scope', true)
                ->where('dynamicSchemaTable.schema.capabilities.formula_columns_manage', true)
                ->where('dynamicSchemaTable.state.view', 'preset:priority_alerts')
                ->has('dynamicSchemaTable.dynamic.views', 1)
                ->where('dynamicSchemaTable.dynamic.views.0.id', 'preset:priority_alerts')
                ->where('dynamicSchemaTable.dynamic.views.0.name', 'VIP & Exception Watchlist')
                ->where('dynamicSchemaTable.dynamic.views.0.is_preset', true)
                ->where('dynamicSchemaTable.dynamic.views.0.is_default', true)
                ->has('dynamicSchemaTable.dynamic.views.0.state.formatting_rules', 2)
                ->where('dynamicSchemaTable.dynamic.views.0.state.formatting_rules.0.id', 'high_value_order')
                ->where('dynamicSchemaTable.dynamic.views.0.state.formatting_rules.1.id', 'cancelled_order_status')
                ->has('dynamicSchemaTable.schema.formulas.definitions', 2)
                ->has('dynamicSchemaSummary.custom_fields', 3)
                ->has('dynamicSchemaSummary.formula_columns', 2),
            );
    }

    public function test_feat04_self_service_schedules_and_threshold_alerts_crud_and_execution(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);
        Queue::fake();

        // Guest cannot invoke schedule or alert endpoints
        $this->postJson('/demo/automation/set', [
            'operation' => 'list_schedules',
        ])->assertForbidden();

        $this->postJson('/demo/automation/set', [
            'operation' => 'list_alerts',
        ])->assertForbidden();

        // Signed-in Admin lists seeded schedules and creates/toggles/runs/deletes a new one
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $listSchedules = $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'list_schedules',
            ])
            ->assertOk();
        $this->assertGreaterThanOrEqual(2, count($listSchedules->json('schedules') ?? []));

        $createdSchedule = $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'create_schedule',
                'name' => 'Weekly Audit Digest CSV',
                'state' => ['filters' => ['status' => OrderStatus::Completed->value]],
                'format' => 'csv',
                'columns' => ['order_number', 'customer_name', 'status', 'amount_cents'],
                'cadence' => ['preset' => 'weekly', 'day_of_week' => 1, 'hour' => 8, 'minute' => 30],
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => ['ops@tabula.test'],
            ])
            ->assertStatus(201)
            ->assertJsonPath('ok', true);

        $scheduleId = (string) $createdSchedule->json('schedule.id');
        $this->assertNotSame('', $scheduleId);

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'toggle_schedule',
                'schedule_id' => $scheduleId,
                'is_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('schedule.is_enabled', false);

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'toggle_schedule',
                'schedule_id' => $scheduleId,
                'is_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('schedule.is_enabled', true);

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $scheduleId,
            ])
            ->assertStatus(202)
            ->assertJsonPath('queued', true);
        Queue::assertPushed(GenerateTableExportJob::class);

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'delete_schedule',
                'schedule_id' => $scheduleId,
            ])
            ->assertOk()
            ->assertJsonPath('deleted_id', $scheduleId);

        // Threshold alerts list/test/create/toggle/delete
        $listAlerts = $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'list_alerts',
            ])
            ->assertOk();
        $this->assertGreaterThanOrEqual(2, count($listAlerts->json('alerts') ?? []));

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'test_alert',
                'state' => [],
                'condition' => [
                    'metric' => 'row_count',
                    'operator' => 'gte',
                    'threshold' => 10,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $createdAlert = $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'create_alert',
                'name' => 'Pending Volume Watch',
                'state' => ['filters' => ['status' => OrderStatus::Pending->value]],
                'condition' => [
                    'metric' => 'row_count',
                    'operator' => 'gte',
                    'threshold' => 5,
                    'only_on_state_change' => true,
                    'notify_on_recovery' => true,
                    'cooldown_minutes' => 60,
                ],
                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'notification',
                'recipients' => ['ops@tabula.test'],
            ])
            ->assertStatus(201)
            ->assertJsonPath('ok', true);

        $alertId = (string) $createdAlert->json('alert.id');
        $this->assertNotSame('', $alertId);

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'toggle_alert',
                'alert_id' => $alertId,
                'is_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('alert.is_enabled', false);

        $this->actingAs($admin)
            ->postJson('/demo/automation/set', [
                'operation' => 'delete_alert',
                'alert_id' => $alertId,
            ])
            ->assertOk()
            ->assertJsonPath('deleted_id', $alertId);

        // Existing /demo/extensions and /demo/scheduled-exports continue to render cleanly
        $this->get('/demo/extensions')->assertOk();
        $this->get('/demo/scheduled-exports')->assertOk();
    }

    public function test_feat06_conditional_formatting_saved_view_and_feat08_custom_fields_and_formulas(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        // Data includes seeded custom fields (po_reference, risk_tier, vip_priority) and formulas (avg_item_value, priority_score)
        $dataRes = $this->actingAs($manager)
            ->getJson('/demo/dynamic-schema/data')
            ->assertOk();

        $firstRow = $dataRes->json('data.0');
        $this->assertArrayHasKey('avg_item_value', $firstRow['cells']);
        $this->assertArrayHasKey('priority_score', $firstRow['cells']);
        $this->assertArrayHasKey('po_reference', $firstRow['cells']);
        $this->assertArrayHasKey('risk_tier', $firstRow['cells']);
        $this->assertArrayHasKey('vip_priority', $firstRow['cells']);

        // FEAT-06: Save view with conditional formatting rule
        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'save_view',
                'name' => 'Critical High Risk Watch',
                'state' => [
                    'filters' => ['status' => OrderStatus::Pending->value],
                    'formatting_rules' => [
                        [
                            'id' => 'pending_vip',
                            'name' => 'Pending Orders Over $1,500',
                            'enabled' => true,
                            'priority' => 1,
                            'scope' => 'row',
                            'target_column' => null,
                            'condition' => [
                                'combinator' => 'and',
                                'rules' => [
                                    [
                                        'field' => 'amount_cents',
                                        'operator' => 'gte',
                                        'value_type' => 'literal',
                                        'value' => 150000,
                                    ],
                                ],
                            ],
                            'style' => ['tone' => 'warning', 'emphasis' => 'tinted'],
                        ],
                    ],
                ],
            ])
            ->assertStatus(201);

        // FEAT-08: Custom field inline edit authorized for Manager, denied for Viewer
        $rowOrder = Order::query()
            ->where('order_number', (string) $firstRow['cells']['order_number'])
            ->firstOrFail();

        $this->actingAs($viewer)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'component_interaction',
                'row_key' => $firstRow['_key'],
                'column' => 'po_reference',
                'interaction' => 'update',
                'payload' => ['value' => 'PO-BLOCKED-1'],
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'component_interaction',
                'row_key' => $firstRow['_key'],
                'column' => 'po_reference',
                'interaction' => 'update',
                'payload' => ['value' => 'PO-CUSTOM-9001'],
            ])
            ->assertOk();

        $this->assertSame('PO-CUSTOM-9001', $rowOrder->fresh()?->metadata['po_reference'] ?? null);

        // FEAT-08: Formula validate + save + update + delete
        $this->actingAs($viewer)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'save_formula_column',
                'label' => 'Unauthorized Formula',
                'expression' => 'amount_cents / 100',
                'format' => 'money',
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'validate_formula',
                'expression' => 'ROUND((amount_cents * 0.2) / 100, 2)',
            ])
            ->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('sql_compilable', true);

        $savedFormula = $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'save_formula_column',
                'label' => 'Commission Reserve (20%)',
                'expression' => 'ROUND((amount_cents * 0.2) / 100, 2)',
                'format' => 'money',
                'decimals' => 2,
                'currency' => 'USD',
                'sql_sortable' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $formulaId = (string) $savedFormula->json('formula.id');
        $this->assertNotSame('', $formulaId);
        $this->assertDatabaseHas('tabula_formula_columns', ['id' => $formulaId]);

        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'update_formula_column',
                'formula_id' => $formulaId,
                'label' => 'Commission Reserve (22%)',
                'expression' => 'ROUND((amount_cents * 0.22) / 100, 2)',
                'format' => 'money',
                'decimals' => 2,
                'currency' => 'USD',
                'sql_sortable' => true,
            ])
            ->assertOk()
            ->assertJsonPath('formula.label', 'Commission Reserve (22%)');

        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'delete_formula_column',
                'formula_id' => $formulaId,
            ])
            ->assertOk()
            ->assertJsonPath('deleted_id', $formulaId);

        $this->assertSame(2, DB::table('tabula_formula_columns')->where('table_name', 'dynamic_schema_orders')->count());
    }

    public function test_feat04_rejects_disallowed_recipient_domains_invalid_metrics_and_cross_owner_mutations(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        // Guest is forbidden from schedule/alert/formula/view creation & testing
        $this->postJson('/demo/automation/set', [
            'operation' => 'create_schedule',
            'name' => 'Guest Blocked',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
            'recipients' => ['ops@tabula.test'],
        ])->assertForbidden();

        $this->postJson('/demo/automation/set', [
            'operation' => 'test_alert',
            'state' => [],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 10],
        ])->assertForbidden();

        // Disallowed recipient domain outside tabula.test fails 422
        $this->actingAs($manager)
            ->postJson('/demo/automation/set', [
                'operation' => 'create_schedule',
                'name' => 'External Domain Blocked',
                'state' => [],
                'format' => 'csv',
                'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => ['leak@external-attacker.com'],
            ])
            ->assertStatus(422);

        // Disallowed format fails 422
        $this->actingAs($manager)
            ->postJson('/demo/automation/set', [
                'operation' => 'create_schedule',
                'name' => 'Unsupported Format',
                'state' => [],
                'format' => 'pdf',
                'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => ['ops@tabula.test'],
            ])
            ->assertStatus(422);

        // Unlisted alert metric, cooldown below min (15), and external domain fail 422
        $this->actingAs($manager)
            ->postJson('/demo/automation/set', [
                'operation' => 'create_alert',
                'name' => 'Invalid Metric Alert',
                'state' => [],
                'condition' => [
                    'metric' => 'max:amount_cents',
                    'operator' => 'gte',
                    'threshold' => 100,
                    'cooldown_minutes' => 60,
                ],
                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => ['ops@tabula.test'],
            ])
            ->assertStatus(422);

        $this->actingAs($manager)
            ->postJson('/demo/automation/set', [
                'operation' => 'create_alert',
                'name' => 'Low Cooldown Alert',
                'state' => [],
                'condition' => [
                    'metric' => 'row_count',
                    'operator' => 'gte',
                    'threshold' => 5,
                    'cooldown_minutes' => 5,
                ],
                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => ['ops@tabula.test'],
            ])
            ->assertStatus(422);

        // Cross-owner isolation: Viewer cannot toggle, run-now, or delete Admin's seeded schedule or alert
        $this->actingAs($viewer)
            ->postJson('/demo/automation/set', [
                'operation' => 'toggle_schedule',
                'schedule_id' => '01J0000000SCHEDEXP00000001',
                'is_enabled' => false,
            ])
            ->assertNotFound();

        $this->actingAs($viewer)
            ->postJson('/demo/automation/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => '01J0000000SCHEDEXP00000001',
            ])
            ->assertNotFound();

        $this->actingAs($viewer)
            ->postJson('/demo/automation/set', [
                'operation' => 'delete_schedule',
                'schedule_id' => '01J0000000SCHEDEXP00000001',
            ])
            ->assertNotFound();

        $this->actingAs($viewer)
            ->postJson('/demo/automation/set', [
                'operation' => 'toggle_alert',
                'alert_id' => '01J0000000TBLALERT00000001',
                'is_enabled' => false,
            ])
            ->assertNotFound();

        $this->actingAs($viewer)
            ->postJson('/demo/automation/set', [
                'operation' => 'delete_alert',
                'alert_id' => '01J0000000TBLALERT00000001',
            ])
            ->assertNotFound();
    }

    public function test_feat08_rejects_unsafe_formulas_invalid_custom_field_options_and_supports_search_filter_sort_and_export(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        // Viewer is forbidden from validating, updating, or deleting formulas
        $this->actingAs($viewer)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'validate_formula',
                'expression' => 'amount_cents / 100',
            ])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'delete_formula_column',
                'formula_id' => '01J0000000FRMCOL0000000001',
            ])
            ->assertForbidden();

        // Unsafe SQL injection / unknown column / syntax errors fail validation cleanly
        foreach ([
            'amount_cents; DROP TABLE orders',
            'tax_id * 2',
            '1 +',
        ] as $unsafeExpression) {
            $this->actingAs($manager)
                ->postJson('/demo/dynamic-schema/set', [
                    'operation' => 'validate_formula',
                    'expression' => $unsafeExpression,
                ])
                ->assertOk()
                ->assertJsonPath('valid', false);

            $this->actingAs($manager)
                ->postJson('/demo/dynamic-schema/set', [
                    'operation' => 'save_formula_column',
                    'label' => 'Blocked Unsafe Formula',
                    'expression' => $unsafeExpression,
                    'format' => 'number',
                ])
                ->assertStatus(422);
        }

        // Custom field select validation rejects invalid option; valid option updates metadata JSON
        $dataRes = $this->actingAs($manager)->getJson('/demo/dynamic-schema/data')->assertOk();
        $firstRow = $dataRes->json('data.0');

        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'component_interaction',
                'row_key' => $firstRow['_key'],
                'column' => 'risk_tier',
                'interaction' => 'update',
                'payload' => ['value' => 'extreme'],
            ])
            ->assertStatus(422);

        $this->actingAs($manager)
            ->postJson('/demo/dynamic-schema/set', [
                'operation' => 'component_interaction',
                'row_key' => $firstRow['_key'],
                'column' => 'risk_tier',
                'interaction' => 'update',
                'payload' => ['value' => 'high'],
            ])
            ->assertOk();

        // Custom field search, filter, formula SQL sort, and CSV export with custom fields + formulas
        $searchRes = $this->actingAs($manager)
            ->getJson('/demo/dynamic-schema/data?'.http_build_query([
                'search' => 'PO-2026-0001',
            ]))
            ->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $searchRes->json('meta.total'));

        $filterRes = $this->actingAs($manager)
            ->getJson('/demo/dynamic-schema/data?'.http_build_query([
                'filters' => ['risk_tier' => 'high'],
                'sort' => 'avg_item_value',
                'direction' => 'desc',
            ]))
            ->assertOk();
        $this->assertNotEmpty($filterRes->json('data'));

        $csvExport = $this->actingAs($manager)
            ->post('/demo/dynamic-schema/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => [(string) $firstRow['_key']],
                'columns' => ['order_number', 'po_reference', 'avg_item_value'],
            ])
            ->assertOk();
        $csvBody = $csvExport->streamedContent();
        $this->assertStringContainsString((string) $firstRow['cells']['order_number'], $csvBody);
    }
}
