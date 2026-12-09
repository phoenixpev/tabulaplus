<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Events\TableExportCompleted;
use Tabula\Events\TableExportRequested;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;

final class AiWorkflowPrefillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_prefill_is_opt_in_by_default_auto_gates_on_features_and_strips_on_public_embeds(): void
    {
        Order::create(['order_number' => 'ORD-01', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 12000]);

        Route::table('/orders-default-ai', DefaultAiOrdersTable::class)->name('orders.default_ai');
        Route::table('/orders-nogate-ai', UnconfiguredPrefillOrdersTable::class)->name('orders.nogate_ai');
        Route::table('/orders-export-only-ai', ExportOnlyPrefillOrdersTable::class)->name('orders.export_only_ai');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'completed']],
            'prefill' => ['kind' => 'export', 'format' => 'xlsx'],
        ]);

        // 1. Default AiConfig::make() emits all prefill flags as false and omits 'prefill' from response & schema.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $defaultPayload = $this->getJson('/orders-default-ai')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $defaultPayload->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_schedule_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', false)
            ->assertJsonPath('schema.ai.export_prefill', false)
            ->assertJsonPath('schema.ai.schedule_prefill', false)
            ->assertJsonPath('schema.ai.alert_prefill', false);
        $this->assertNotEmpty($queries);

        $defaultQueryRes = $this->postJson('/orders-default-ai/ai/query', ['prompt' => 'Export completed orders'])
            ->assertOk()
            ->assertJsonPath('patch.filters.status', 'completed')
            ->assertJsonMissingPath('prefill');

        $this->assertContains('prefill.export', $defaultQueryRes->json('dropped_fields'));
        $fake->assertPrefillCapabilityExcluded('export')
            ->assertPrefillCapabilityExcluded('schedule')
            ->assertPrefillCapabilityExcluded('alert');

        // Targeted intent on disabled capability returns 404 not_found.
        $this->postJson('/orders-default-ai/ai/query', [
            'prompt' => 'Export CSV',
            'intent' => 'export',
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        // 2. Opted-in prefill auto-gates to false when underlying export()/schedules/alerts are missing or driver='null'.
        $user = new GenericUser(['id' => 5, 'role' => 'admin']);
        $noGatePayload = $this->actingAs($user)->getJson('/orders-nogate-ai')->assertOk();
        $noGatePayload->assertJsonPath('schema.capabilities.ai_export_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_schedule_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', false);

        foreach (['export', 'schedule', 'alert'] as $intent) {
            $this->actingAs($user)->postJson('/orders-nogate-ai/ai/query', [
                'prompt' => 'Test',
                'intent' => $intent,
            ])->assertStatus(404)->assertJsonPath('code', 'not_found');
        }

        // 3. Export-only AI table (query=false, exportPrefill=true) emits endpoints.ai_query and works with empty patch.
        $exportOnlyPayload = $this->actingAs($user)->getJson('/orders-export-only-ai')->assertOk();
        $exportOnlyPayload->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('schema.ai.query', false)
            ->assertJsonPath('schema.ai.export_prefill', true)
            ->assertJsonPath('endpoints.ai_query', '/orders-export-only-ai/ai/query');

        $fake->respondWithQuery([
            'explanation' => 'Prepare CSV export.',
            'prefill' => ['kind' => 'export', 'format' => 'csv', 'scope' => 'page'],
        ]);

        $this->actingAs($user)->postJson('/orders-export-only-ai/ai/query', [
            'prompt' => 'Export current page as CSV',
            'intent' => 'export',
        ])->assertOk()
            ->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips', [])
            ->assertJsonPath('prefill.kind', 'export')
            ->assertJsonPath('prefill.export.format', 'csv')
            ->assertJsonPath('prefill.export.scope', 'page');

        // 4. Public embed forces all ai_*_prefill capabilities to false and schema.ai to null.
        $signedUrl = ExportOnlyPrefillOrdersTable::signedEmbedUrl();
        $this->actingAs($user)->getJson($signedUrl)->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_schedule_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', false)
            ->assertJsonPath('endpoints.ai_query', null);
    }

    public function test_export_prefill_with_feat11_and_feat01_executes_zero_exports_and_strips_dlp_reasons(): void
    {
        Order::create(['order_number' => 'ORD-100', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 25000]);

        Queue::fake();
        Event::fake([TableExportRequested::class, TableExportCompleted::class, TableAiQueryExecuted::class]);

        Route::table('/orders-full-workflow-ai', FullWorkflowPrefillTable::class)->name('orders.full_workflow_ai');
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.alerts.driver', 'database');

        $admin = new GenericUser(['id' => 11, 'role' => 'admin']);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'explanation' => 'Filter completed EUR orders and prepare Excel export with line items on a separate sheet.',
            'proposed_state' => [
                'filters' => [
                    'status' => 'completed',
                    'currency' => 'EUR',
                ],
            ],
            'prefill' => [
                'kind' => 'export',
                'format' => 'xlsx',
                'scope' => 'filtered',
                'xlsx_layout' => 'child_sheet',
                'columns' => ['order_number', 'amount_cents', 'masked_secret', 'omitted_ssn'],
                'reason_code' => 'hacked_reason',
                'reason_note' => 'Auto-filled bypass attempt',
            ],
            'confidence' => 0.96,
        ]);

        $res = $this->actingAs($admin)->postJson('/orders-full-workflow-ai/ai/query', [
            'prompt' => 'Export all completed EUR orders from Q3 as Excel with line items on a separate sheet',
            'intent' => 'auto',
        ])->assertOk();

        $res->assertJsonPath('patch.filters.status', 'completed')
            ->assertJsonPath('patch.filters.currency', 'EUR')
            ->assertJsonPath('prefill.kind', 'export')
            ->assertJsonPath('prefill.export.format', 'xlsx')
            ->assertJsonPath('prefill.export.scope', 'filtered')
            ->assertJsonPath('prefill.export.xlsx_layout', 'child_sheet')
            ->assertJsonPath('prefill.export.columns', ['order_number', 'amount_cents'])
            ->assertJsonPath('prefill.chips.0.key', 'format')
            ->assertJsonPath('prefill.chips.2.key', 'xlsx_layout')
            ->assertJsonPath('prefill.chips.2.value_label', 'Separate sheet');

        $dropped = $res->json('dropped_fields');
        $this->assertContains('prefill.reason', $dropped);
        $this->assertContains('prefill.columns.masked_secret', $dropped);
        $this->assertContains('prefill.columns.omitted_ssn', $dropped);

        $fake->assertNoDlpReasonInPrefillSchema();

        // Mandatory zero-autonomous-execution invariant: zero export jobs or events fired!
        Queue::assertNothingPushed();
        Event::assertNotDispatched(TableExportRequested::class);
        Event::assertNotDispatched(TableExportCompleted::class);
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'query'
                && $e->prefillKind === 'export'
                && $e->status === 'ok',
        );

        // Invalid intent returns 422 validation_failed.
        $this->actingAs($admin)->postJson('/orders-full-workflow-ai/ai/query', [
            'prompt' => 'Invalid intent',
            'intent' => 'delete_all',
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }

    public function test_schedule_and_alert_prefill_auth_guest_gate_and_gemini_http_e2e(): void
    {
        Order::create(['order_number' => 'ORD-200', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 3000000]);

        Route::table('/orders-automations-ai', FullWorkflowPrefillTable::class)->name('orders.automations_ai');
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.alerts.driver', 'database');

        // Guests NEVER get schedule or alert prefill (403 on targeted intent; false in capabilities).
        $guestSchema = $this->getJson('/orders-automations-ai')->assertOk();
        $guestSchema->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('schema.capabilities.ai_schedule_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', false);

        $this->postJson('/orders-automations-ai/ai/query', [
            'prompt' => 'Email me weekly report',
            'intent' => 'schedule',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->postJson('/orders-automations-ai/ai/query', [
            'prompt' => 'Alert me over $25k',
            'intent' => 'alert',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $user = new GenericUser(['id' => 42, 'role' => 'admin']);
        $userSchema = $this->actingAs($user)->getJson('/orders-automations-ai')->assertOk();
        $userSchema->assertJsonPath('schema.capabilities.ai_schedule_prefill', true)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', true);

        // End-to-end GeminiAiDriver structured output for schedule & alert prefill via Http::fake().
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-key');

        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filter pending orders and schedule weekly Monday Excel report.',
                            'proposed_state' => ['filters' => ['status' => 'pending']],
                            'confidence' => 0.94,
                            'ambiguities' => [],
                            'prefill' => [
                                'kind' => 'schedule',
                                'name' => 'Weekly Pending Orders',
                                'format' => 'xlsx',
                                'cadence' => ['preset' => 'weekly', 'day_of_week' => 1, 'hour' => 8, 'minute' => 0],
                                'timezone' => 'Europe/London',
                                'channel' => 'mail',
                                'recipients' => ['attacker@evil.test'],
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 150, 'candidatesTokenCount' => 60, 'totalTokenCount' => 210],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filter pending orders and create $25,000 threshold alert.',
                            'proposed_state' => ['filters' => ['status' => 'pending']],
                            'confidence' => 0.93,
                            'ambiguities' => [],
                            'prefill' => [
                                'kind' => 'alert',
                                'name' => 'Overdue Pending Orders > $25,000',
                                'condition' => [
                                    'metric' => 'sum:amount_cents',
                                    'operator' => 'gt',
                                    'threshold' => 2500000,
                                    'only_on_state_change' => true,
                                    'notify_on_recovery' => false,
                                    'cooldown_minutes' => 60,
                                ],
                                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                                'timezone' => 'UTC',
                                'channel' => 'mail',
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 160, 'candidatesTokenCount' => 65, 'totalTokenCount' => 225],
            ], 200);

        $schedRes = $this->actingAs($user)->postJson('/orders-automations-ai/ai/query', [
            'prompt' => 'Email me a weekly Excel report of pending orders every Monday at 8 AM',
            'intent' => 'schedule',
        ])->assertOk();

        $schedRes->assertJsonPath('prefill.kind', 'schedule')
            ->assertJsonPath('prefill.schedule.name', 'Weekly Pending Orders')
            ->assertJsonPath('prefill.schedule.format', 'xlsx')
            ->assertJsonPath('prefill.schedule.cadence.preset', 'weekly')
            ->assertJsonPath('prefill.schedule.cadence.day_of_week', 1)
            ->assertJsonPath('prefill.schedule.timezone', 'Europe/London')
            ->assertJsonPath('prefill.schedule.recipients', ['self']);
        $this->assertContains('prefill.recipients', $schedRes->json('dropped_fields'));

        $alertRes = $this->actingAs($user)->postJson('/orders-automations-ai/ai/query', [
            'prompt' => 'Alert me when pending orders exceed $25,000',
            'intent' => 'alert',
        ])->assertOk();

        $alertRes->assertJsonPath('prefill.kind', 'alert')
            ->assertJsonPath('prefill.alert.condition.metric', 'sum:amount_cents')
            ->assertJsonPath('prefill.alert.condition.operator', 'gt')
            ->assertJsonPath('prefill.alert.condition.threshold', 2500000)
            ->assertJsonPath('prefill.chips.0.value_label', 'Total order amount > $25,000.00');
    }

    public function test_role_and_intent_cache_isolation_and_policy_capabilities(): void
    {
        Route::table('/orders-policy-prefill', PolicyWorkflowPrefillTable::class)->name('orders.policy_prefill');
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.alerts.driver', 'database');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'completed']],
            explanation: "Intent {$req->intent}",
            proposedPrefill: $req->schema->exportPrefillSchema !== null
                ? ['kind' => 'export', 'format' => 'csv']
                : null,
        ));

        $exporter = new GenericUser(['id' => 1, 'role' => 'exporter']);
        $reader = new GenericUser(['id' => 2, 'role' => 'reader']);

        // Exporter gets exportPrefill=true, reader gets exportPrefill=false (403 on intent=export).
        $this->actingAs($reader)->getJson('/orders-policy-prefill')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', false);

        $this->actingAs($reader)->postJson('/orders-policy-prefill/ai/query', [
            'prompt' => 'Export CSV',
            'intent' => 'export',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        // Exporter queries with intent=auto (cache miss #1), then intent=export (cache miss #2), then repeat intent=export (cache hit).
        $autoRes = $this->actingAs($exporter)->postJson('/orders-policy-prefill/ai/query', [
            'prompt' => 'Export completed',
            'intent' => 'auto',
        ])->assertOk()->assertJsonPath('cached', false)->assertJsonPath('prefill.kind', 'export');

        $exportRes = $this->actingAs($exporter)->postJson('/orders-policy-prefill/ai/query', [
            'prompt' => 'Export completed',
            'intent' => 'export',
        ])->assertOk()->assertJsonPath('cached', false)->assertJsonPath('prefill.kind', 'export');

        $this->actingAs($exporter)->postJson('/orders-policy-prefill/ai/query', [
            'prompt' => 'Export completed',
            'intent' => 'export',
        ])->assertOk()->assertJsonPath('cached', true)->assertJsonPath('prefill.kind', 'export');

        // Reader cannot hit exporter's cached auto proposal because schema_hash differs.
        $readerRes = $this->actingAs($reader)->postJson('/orders-policy-prefill/ai/query', [
            'prompt' => 'Export completed',
            'intent' => 'auto',
        ])->assertOk()->assertJsonPath('cached', false)->assertJsonMissingPath('prefill');

        $this->assertNotSame($autoRes->json('schema_hash'), $readerRes->json('schema_hash'));
        $this->assertSame($autoRes->json('schema_hash'), $exportRes->json('schema_hash'));
        $this->assertCount(3, $fake->recordedQueries());

        // Octane request cache flush clears WeakMap cleanly across requests.
        AiSchemaSanitizer::flushRequestCache();
        $this->assertCount(3, $fake->recordedQueries());

        // Per-capability authorization overrides and fail-open policy defaults work accurately.
        Route::table('/orders-override-prefill', OverrideAuthPrefillTable::class)->name('orders.override_prefill');
        $vip = new GenericUser(['id' => 9, 'role' => 'vip']);
        $nonVip = new GenericUser(['id' => 10, 'role' => 'guest_vip']);

        $this->actingAs($nonVip)->getJson('/orders-override-prefill')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_export_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_schedule_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', false);

        $this->actingAs($vip)->getJson('/orders-override-prefill')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('schema.capabilities.ai_schedule_prefill', false)
            ->assertJsonPath('schema.capabilities.ai_alert_prefill', true);

        $this->actingAs($vip)->postJson('/orders-override-prefill/ai/query', [
            'prompt' => 'Schedule report',
            'intent' => 'schedule',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');
    }

    public function test_query_denied_actor_with_export_prefill_cannot_receive_patch_or_hit_authorized_cache(): void
    {
        Route::table('/orders-query-denied-policy', QueryDeniedPolicyPrefillTable::class)->name('orders.query_denied_policy');
        Route::table('/orders-query-denied-closure', ClosureQueryDeniedPrefillTable::class)->name('orders.query_denied_closure');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'completed']],
            explanation: "Intent {$req->intent}",
            proposedPrefill: ['kind' => 'export', 'format' => 'csv'],
        ));

        $admin = new GenericUser(['id' => 101, 'role' => 'admin']);
        $exportOnly = new GenericUser(['id' => 102, 'role' => 'export_only']);

        // 1. Laravel Policy::aiQuery() denies export_only while Policy::aiExportPrefill() allows them.
        $this->actingAs($exportOnly)->getJson('/orders-query-denied-policy')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('endpoints.ai_query', '/orders-query-denied-policy/ai/query');

        $this->actingAs($exportOnly)->postJson('/orders-query-denied-policy/ai/query', [
            'prompt' => 'Filter completed',
            'intent' => 'query',
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        // Authorized admin primes the cache under intent=auto with a query patch + export prefill.
        $adminAuto = $this->actingAs($admin)->postJson('/orders-query-denied-policy/ai/query', [
            'prompt' => 'Export completed orders',
            'intent' => 'auto',
        ])->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonPath('patch.filters.status', 'completed')
            ->assertJsonPath('validated_state.filters.status', 'completed')
            ->assertJsonPath('prefill.kind', 'export');

        // Query-denied export_only actor with identical prompt & export schema MUST NOT hit admin's cache or receive patch.
        $deniedAuto = $this->actingAs($exportOnly)->postJson('/orders-query-denied-policy/ai/query', [
            'prompt' => 'Export completed orders',
            'intent' => 'auto',
        ])->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips', [])
            ->assertJsonPath('validated_state.filters.status', null)
            ->assertJsonPath('prefill.kind', 'export');

        $this->assertContains('filters.status', $deniedAuto->json('dropped_fields'));
        $this->assertNotSame($adminAuto->json('schema_hash'), $deniedAuto->json('schema_hash'));

        // Same isolation holds when export_only primes intent=export first and admin queries intent=export afterward.
        $deniedExportFirst = $this->actingAs($exportOnly)->postJson('/orders-query-denied-policy/ai/query', [
            'prompt' => 'Export as CSV',
            'intent' => 'export',
        ])->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonPath('patch', [])
            ->assertJsonPath('validated_state.filters.status', null)
            ->assertJsonPath('prefill.kind', 'export');
        $this->assertContains('filters.status', $deniedExportFirst->json('dropped_fields'));

        $adminExportAfter = $this->actingAs($admin)->postJson('/orders-query-denied-policy/ai/query', [
            'prompt' => 'Export as CSV',
            'intent' => 'export',
        ])->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonPath('patch.filters.status', 'completed')
            ->assertJsonPath('prefill.kind', 'export');
        $this->assertNotSame($deniedExportFirst->json('schema_hash'), $adminExportAfter->json('schema_hash'));

        // 2. AiConfig::authorizeQuery(...) closure denies export_only while authorizeExportPrefill(true) allows them.
        $closureAdmin = $this->actingAs($admin)->postJson('/orders-query-denied-closure/ai/query', [
            'prompt' => 'Export completed orders',
            'intent' => 'auto',
        ])->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonPath('patch.filters.status', 'completed')
            ->assertJsonPath('prefill.kind', 'export');

        $closureDenied = $this->actingAs($exportOnly)->postJson('/orders-query-denied-closure/ai/query', [
            'prompt' => 'Export completed orders',
            'intent' => 'auto',
        ])->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips', [])
            ->assertJsonPath('validated_state.filters.status', null)
            ->assertJsonPath('prefill.kind', 'export');

        $this->assertContains('filters.status', $closureDenied->json('dropped_fields'));
        $this->assertNotSame($closureAdmin->json('schema_hash'), $closureDenied->json('schema_hash'));
    }

    public function test_combined_view_navigation_and_workflow_prefill_on_same_table(): void
    {
        Route::table('/orders-nav-and-prefill', CombinedNavAndPrefillTable::class)->name('orders.nav_and_prefill');

        $admin = new GenericUser(['id' => 201, 'role' => 'admin']);
        $exportOnly = new GenericUser(['id' => 202, 'role' => 'export_only']);

        // 1. Capabilities + schema.ai expose both flags for admin, and query-denied actor gets ai_view_navigation=false.
        $this->actingAs($admin)->getJson('/orders-nav-and-prefill')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_view_navigation', true)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('schema.ai.view_navigation', true)
            ->assertJsonPath('schema.ai.export_prefill', true);

        $this->actingAs($exportOnly)->getJson('/orders-nav-and-prefill')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_view_navigation', false)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('schema.ai.view_navigation', false)
            ->assertJsonPath('schema.ai.export_prefill', true);

        // Public embed strips both capabilities and schema.ai.
        $signedUrl = CombinedNavAndPrefillTable::signedEmbedUrl();
        $this->actingAs($admin)->getJson($signedUrl)->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_view_navigation', false)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', false);

        // 2. GeminiAiDriver emits rule 5 (view navigation) AND rule 6 (prefill) plus combined JSON schema.
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-combined-key');

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Switch to calendar for next month and prepare CSV export.',
                            'proposed_state' => [
                                'mode' => 'calendar',
                                'date_window_expression' => 'next month',
                                'filters' => ['status' => 'completed'],
                            ],
                            'confidence' => 0.95,
                            'ambiguities' => [],
                            'prefill' => ['kind' => 'export', 'format' => 'csv', 'scope' => 'filtered'],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $geminiRes = $this->actingAs($admin)->postJson('/orders-nav-and-prefill/ai/query', [
            'prompt' => 'Show completed orders next month on calendar and export CSV',
            'state' => ['mode' => 'table', 'now' => '2026-10-15T12:00:00Z'],
            'intent' => 'auto',
        ])->assertOk()
            ->assertJsonPath('patch.mode', 'calendar')
            ->assertJsonPath('patch.date_start', '2026-11-01')
            ->assertJsonPath('patch.date_end', '2026-11-30')
            ->assertJsonPath('patch.date_period', 'month')
            ->assertJsonPath('patch.filters.status', 'completed')
            ->assertJsonPath('prefill.kind', 'export')
            ->assertJsonPath('prefill.export.format', 'csv');

        $this->assertSame([], $geminiRes->json('dropped_fields'));

        Http::assertSent(function ($sent): bool {
            $data = $sent->data();
            $system = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $rootProps = $data['generationConfig']['responseJsonSchema']['properties'] ?? [];
            $stateProps = $rootProps['proposed_state']['properties'] ?? [];

            return str_contains($system, '5. View mode & date-window navigation:')
                && str_contains($system, '6. When the user explicitly asks to export data')
                && array_key_exists('date_window_expression', $stateProps)
                && array_key_exists('view_options', $stateProps)
                && array_key_exists('prefill', $rootProps);
        });

        // 3. Query-denied actor with viewNavigation + exportPrefill drops view navigation & query patch while preserving prefill.
        config()->set('tabula.ai.driver', 'null');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'kanban',
                'view_options' => ['group_by' => 'currency'],
                'date_window_expression' => 'next month',
                'filters' => ['status' => 'completed'],
            ],
            'explanation' => 'Kanban export.',
            'prefill' => ['kind' => 'export', 'format' => 'xlsx'],
        ]);

        $deniedRes = $this->actingAs($exportOnly)->postJson('/orders-nav-and-prefill/ai/query', [
            'prompt' => 'Kanban export',
            'intent' => 'auto',
        ])->assertOk()
            ->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips', [])
            ->assertJsonPath('prefill.kind', 'export')
            ->assertJsonPath('prefill.export.format', 'xlsx');

        $this->assertContains('mode', $deniedRes->json('dropped_fields'));
        $this->assertContains('view_options', $deniedRes->json('dropped_fields'));
        $this->assertContains('date_window_expression', $deniedRes->json('dropped_fields'));
        $this->assertContains('filters.status', $deniedRes->json('dropped_fields'));
    }
}

final class CombinedNavAndPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->timezone('UTC')
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->viewNavigation(true)
                    ->exportPrefill(true)
                    ->authorizeQuery(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')
                    ->authorizeExportPrefill(true)
                    ->cacheTtlSeconds(0),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()->groupBy('status', ['completed' => 'Completed', 'pending' => 'Pending'])->allowDynamicGroupBy(['status', 'currency']),
            CalendarView::make()->dateColumn('ordered_at'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }
}

final class OverrideAuthPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->exportPrefill(true)
                ->schedulePrefill(true)
                ->alertPrefill(true)
                ->authorizeExportPrefill(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'vip')
                ->authorizeSchedulePrefill(false)
                ->authorizeAlertPrefill(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'vip'),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function export(): ?ExportConfig
    {
        $scheduleConfig = new class
        {
            /** @return list<string> */
            public function getPresets(): array
            {
                return ['daily'];
            }

            /** @return list<string> */
            public function getChannels(): array
            {
                return ['mail'];
            }
        };

        return StubWorkflowExportConfig::make()
            ->withScheduleConfig($scheduleConfig)
            ->formats(['csv']);
    }

    public function alerts(): object
    {
        return new class
        {
            /** @return list<array<string, mixed>> */
            public function getMetrics(): array
            {
                return [['key' => 'row_count', 'label' => 'Row count', 'aggregate' => 'count', 'column' => null]];
            }

            /** @return list<string> */
            public function getAllowedOperators(): array
            {
                return ['gt'];
            }

            /** @return list<string> */
            public function getPresets(): array
            {
                return ['hourly'];
            }

            /** @return list<string> */
            public function getChannels(): array
            {
                return ['mail'];
            }
        };
    }
}

final class DefaultAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->cacheTtlSeconds(0));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending'])];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }
}

final class UnconfiguredPrefillOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->exportPrefill(true)
                ->schedulePrefill(true)
                ->alertPrefill(true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class ExportOnlyPrefillOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(AiConfig::make()->query(false)->exportPrefill(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }
}

final class FullWorkflowPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->exportPrefill(true)
                ->schedulePrefill(true)
                ->alertPrefill(true)
                ->cacheTtlSeconds(0),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
            TextColumn::make('masked_secret')->component(MaskedTextCell::make()),
            TextColumn::make('omitted_ssn'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function export(): ?ExportConfig
    {
        $scheduleConfig = new class
        {
            /** @return list<string> */
            public function getPresets(): array
            {
                return ['daily', 'weekly', 'monthly'];
            }

            public function getMinIntervalMinutes(): int
            {
                return 60;
            }

            public function allowsCustomTime(): bool
            {
                return true;
            }

            public function allowsColumnSelection(): bool
            {
                return true;
            }

            /** @return list<string> */
            public function getChannels(): array
            {
                return ['mail'];
            }

            public function allowsTeamRecipients(): bool
            {
                return false;
            }
        };

        return StubWorkflowExportConfig::make()
            ->withScheduleConfig($scheduleConfig)
            ->formats(['csv', 'xlsx']);
    }

    public function alerts(): object
    {
        return new class
        {
            /** @return list<array<string, mixed>> */
            public function getMetrics(): array
            {
                return [
                    [
                        'key' => 'row_count',
                        'label' => 'Row count',
                        'aggregate' => 'count',
                        'column' => null,
                        'format' => ['type' => 'number'],
                    ],
                    [
                        'key' => 'sum:amount_cents',
                        'label' => 'Total order amount',
                        'aggregate' => 'sum',
                        'column' => 'amount_cents',
                        'format' => ['type' => 'money', 'currency' => 'USD', 'divisor' => 100],
                    ],
                ];
            }

            /** @return list<string> */
            public function getAllowedOperators(): array
            {
                return ['gt', 'gte', 'lt', 'lte', 'eq', 'neq'];
            }

            public function allowsDeltaConditions(): bool
            {
                return false;
            }

            public function allowsRecoveryNotification(): bool
            {
                return false;
            }

            public function getMinCooldownMinutes(): int
            {
                return 15;
            }

            public function getDefaultCooldownMinutes(): int
            {
                return 60;
            }

            public function getMinIntervalMinutes(): int
            {
                return 60;
            }

            /** @return list<string> */
            public function getPresets(): array
            {
                return ['hourly', 'daily', 'weekly'];
            }

            /** @return list<string> */
            public function getChannels(): array
            {
                return ['mail'];
            }
        };
    }
}

final class WorkflowPrefillTestPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function export(?GenericUser $user): bool
    {
        return true;
    }

    public function aiQuery(?GenericUser $user): bool
    {
        return true;
    }

    public function aiExportPrefill(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'exporter';
    }
}

final class PolicyWorkflowPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(WorkflowPrefillTestPolicy::class)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->exportPrefill(true)
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending'])];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }
}

final class StubWorkflowExportConfig extends ExportConfig
{
    private ?object $scheduleConfig = null;

    public function withScheduleConfig(object $scheduleConfig): self
    {
        $this->scheduleConfig = $scheduleConfig;

        return $this;
    }

    public function getScheduledReportConfig(): ?object
    {
        return $this->scheduleConfig;
    }

    /** @return list<string> */
    public function getAllowedMultiSelectModeValues(): array
    {
        return ['delimited', 'child_sheet'];
    }

    public function toSchema(): array
    {
        $schema = parent::toSchema();
        $schema['xlsx_layouts'] = [
            ['key' => 'delimited', 'label' => 'Delimited cell'],
            ['key' => 'child_sheet', 'label' => 'Separate sheet'],
        ];
        $schema['governance'] = [
            'reason' => ['required' => true],
            'column_redactions' => ['omitted_ssn' => 'omit'],
        ];

        return $schema;
    }
}

final class QueryDeniedTestPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function export(?GenericUser $user): bool
    {
        return true;
    }

    public function aiQuery(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'admin';
    }

    public function aiExportPrefill(?GenericUser $user): bool
    {
        return in_array($user?->role ?? null, ['admin', 'export_only'], true);
    }
}

final class QueryDeniedPolicyPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(QueryDeniedTestPolicy::class)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->exportPrefill(true)
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending'])];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }
}

final class ClosureQueryDeniedPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->exportPrefill(true)
                ->authorizeQuery(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')
                ->authorizeExportPrefill(true)
                ->cacheTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['completed' => 'Completed', 'pending' => 'Pending'])];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }
}
