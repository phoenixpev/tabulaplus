<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Contracts\TableAiDriver;
use Tabula\Tabula;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

final class AiAssistantDemoTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_config_exposes_ai_defaults_and_routing_ai_throttle(): void
    {
        $this->assertSame('20,1', config('tabula.routing.ai_throttle'));
        $this->assertFalse(config('tabula.ai.expose_error_details'));

        $gemini = config('tabula.ai.drivers.gemini');
        $this->assertIsArray($gemini);
        $this->assertArrayHasKey('api_key', $gemini);
        $this->assertArrayHasKey('model', $gemini);
        $this->assertArrayHasKey('base_url', $gemini);
        $this->assertArrayHasKey('name', $gemini);
        $this->assertArrayHasKey('project_name', $gemini);
        $this->assertArrayHasKey('project_number', $gemini);
        $this->assertArrayHasKey('timeout_seconds', $gemini);
        $this->assertArrayHasKey('connect_timeout_seconds', $gemini);
        $this->assertArrayHasKey('temperature', $gemini);
        $this->assertArrayHasKey('max_output_tokens', $gemini);
    }

    public function test_ai_assistant_showcase_page_renders_schema_nav_charts_and_masked_tax_id(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/AiAssistant.vue'));

        $this->get('/demo/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/AiAssistant', shouldExist: $shouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.37', [
                    'key' => 'ai-assistant',
                    'group' => 'automation-ai',
                    'label' => 'AI Assistant',
                    'href' => '/demo/ai-assistant',
                    'description' => 'NL query bar, executive summary & AI command palette',
                    'active' => true,
                ])
                ->missing('aiObservabilitySummary')
                ->missing('aiCapabilityConfig')
                ->where('aiAssistantTable.schema.name', 'ai_assistant_showcase')
                ->where('aiAssistantTable.schema.inertia_prop', 'aiAssistantTable')
                ->where('aiAssistantTable.schema.command_palette', true)
                ->where('aiAssistantTable.schema.charts_enabled', true)
                ->where('aiAssistantTable.schema.capabilities.command_palette', true)
                ->where('aiAssistantTable.schema.capabilities.ai_query', true)
                ->where('aiAssistantTable.schema.capabilities.ai_summarize', true)
                ->where('aiAssistantTable.schema.capabilities.ai_import_assist', true)
                ->where('aiAssistantTable.schema.capabilities.imports', true)
                ->where('aiAssistantTable.schema.ai.query', true)
                ->where('aiAssistantTable.schema.ai.summarize', true)
                ->where('aiAssistantTable.schema.ai.import_assist', true)
                ->where('aiAssistantTable.schema.ai.max_prompt_length', 500)
                ->where('aiAssistantTable.schema.ai.merge_mode', 'merge')
                ->where('aiAssistantTable.schema.ai.allow_row_sample', false)
                ->has('aiAssistantTable.schema.ai.example_prompts', 4)
                ->where('aiAssistantTable.endpoints.ai_query', '/demo/ai-assistant/ai/query')
                ->where('aiAssistantTable.endpoints.ai_summarize', '/demo/ai-assistant/ai/summarize')
                ->where('aiAssistantTable.endpoints.ai_import_assist', '/demo/ai-assistant/ai/import-assist')
                ->where('aiTokenUsageSummary.tenant_scope', 'demo-public')
                ->where('aiTokenUsageSummary.user_daily_used', 0)
                ->where('aiTokenUsageSummary.tenant_daily_used', 0)
                ->where('aiTokenUsageSummary.request_count', 0)
                ->where('aiAssistantTable.meta.total', 238)
                ->has('aiAssistantTable.data', 10)
                ->has('aiAssistantTable.summaries.amount_cents', 9)
            );

        $dataRes = $this->getJson('/demo/ai-assistant/data?include[]=counts&include[]=charts')
            ->assertOk()
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('dynamic.tab_counts.all', 238)
            ->assertJsonStructure([
                'charts' => [
                    'orders_by_status',
                    'revenue_by_category',
                    'monthly_order_volume',
                ],
            ]);

        $firstRow = $dataRes->json('data.0');
        $order = Order::query()->with('customer')->where('order_number', $firstRow['cells']['order_number'])->firstOrFail();
        $rawTaxId = (string) $order->customer?->tax_id;
        $maskedTaxId = (string) ($firstRow['cells']['tax_id'] ?? '');
        $this->assertNotSame($rawTaxId, $maskedTaxId);
        $this->assertStringContainsString('•', $maskedTaxId);

        // Guest cannot reveal MaskedTextCell; Admin can reveal it
        $this->postJson('/demo/ai-assistant/set', [
            'operation' => 'component_interaction',
            'row_key' => $firstRow['_key'],
            'column' => 'tax_id',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to reveal sensitive values.');

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin)
            ->postJson('/demo/ai-assistant/set', [
                'operation' => 'component_interaction',
                'row_key' => $firstRow['_key'],
                'column' => 'tax_id',
                'interaction' => 'reveal',
                'payload' => [],
            ])
            ->assertOk()
            ->assertJsonPath('meta.revealed_value', $rawTaxId);
    }

    public function test_ai_query_endpoint_executes_against_gemini_fake_and_strips_tax_id(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [
                'filters' => [
                    'status' => 'pending',
                    'currency' => 'USD',
                    'amount_cents' => ['min' => 500],
                    'tax_id' => 'US-99-999999',
                ],
                'sort' => [
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                    ['column' => 'tax_id', 'direction' => 'asc'],
                ],
                'sql' => 'SELECT * FROM orders',
            ],
            explanation: 'Filtered pending USD orders over $500 sorted by amount descending.',
            confidence: 0.96,
        ));

        $res = $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show pending USD orders over $500 sorted by amount descending',
            'state' => [],
        ])->assertOk();

        $res->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('patch.filters.currency', 'USD')
            ->assertJsonPath('patch.filters.amount_cents.min', 500)
            ->assertJsonPath('validated_state.filters.status', 'pending')
            ->assertJsonPath('validated_state.filters.currency', 'USD')
            ->assertJsonPath('validated_state.filters.amount_cents.min', 500)
            ->assertJsonPath('validated_state.sort.0.column', 'amount_cents')
            ->assertJsonPath('validated_state.sort.0.direction', 'desc')
            ->assertJsonPath('confidence', 0.96);

        $this->assertNotEmpty($res->json('applied_chips'));
        $dropped = $res->json('dropped_fields');
        $this->assertContains('filters.tax_id', $dropped);
        $this->assertContains('sort.tax_id', $dropped);
        $this->assertContains('sql', $dropped);

        $fake->assertColumnExcludedFromSchema('tax_id')
            ->assertColumnExcludedFromSchema('customer_name');
        $lastQuery = $fake->lastQueryRequest();
        $this->assertNotNull($lastQuery);
        $this->assertStringContainsString('multiplier 100', (string) $lastQuery->schema->systemContext);
    }

    public function test_ai_summarize_endpoint_executes_against_gemini_fake_with_zero_raw_rows(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        $fake->respondWithSummary(new AiSummaryDriverResponse(
            headline: '238 active orders analyzed across 4 currencies.',
            bullets: [
                'Completed and processing orders account for the majority of active pipeline.',
                'USD remains the highest-volume billing currency.',
            ],
            anomalies: [
                [
                    'severity' => 'info',
                    'title' => 'Multi-currency spread',
                    'detail' => 'Orders span USD, EUR, JPY, and KWD.',
                    'metric' => '4 currencies',
                ],
            ],
            suggestedFollowUps: ['Show cancelled orders in EUR'],
        ));

        $res = $this->postJson('/demo/ai-assistant/ai/summarize', [
            'state' => [],
            'prompt' => 'Summarize order pipeline health and anomalies',
        ])->assertOk();

        $res->assertJsonPath('headline', '238 active orders analyzed across 4 currencies.')
            ->assertJsonPath('based_on_row_count', 238)
            ->assertJsonPath('included_row_sample', false)
            ->assertJsonCount(2, 'bullets')
            ->assertJsonCount(1, 'anomalies')
            ->assertJsonCount(1, 'suggested_follow_ups');

        $fake->assertNoRowDataSent();
        $fake->assertColumnExcludedFromSchema('tax_id')
            ->assertColumnExcludedFromSchema('customer_name');

        $lastSummary = $fake->lastSummaryRequest();
        $this->assertNotNull($lastSummary);
        $this->assertArrayHasKey('amount_cents', $lastSummary->aggregates->summaries);
        $this->assertArrayNotHasKey('tax_id', $lastSummary->aggregates->summaries);
        $this->assertArrayHasKey('orders_by_status', $lastSummary->aggregates->charts);
        $this->assertArrayHasKey('revenue_by_category', $lastSummary->aggregates->charts);
        $this->assertArrayHasKey('monthly_order_volume', $lastSummary->aggregates->charts);
    }

    public function test_ai_import_assist_endpoint_executes_against_gemini_fake_without_sending_sample_values(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Storage::fake('local');

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        $fake->respondWithImportAssist(new AiImportAssistDriverResponse(
            suggestions: [
                [
                    'column_key' => 'order_number',
                    'suggested_header' => 'Ord Ref',
                    'confidence' => 0.96,
                    'reason' => 'Order reference identifier matches order_number.',
                ],
                [
                    'column_key' => 'status',
                    'suggested_header' => 'Stage',
                    'confidence' => 0.91,
                    'reason' => 'Lifecycle stage maps to order status.',
                ],
            ],
            normalizations: [
                [
                    'column_key' => 'amount_cents',
                    'header' => 'Total Cents',
                    'kind' => 'currency_strip',
                    'description' => 'Ensure integer minor units without currency symbols.',
                    'example_before' => '$550.00',
                    'example_after' => '55000',
                ],
            ],
            warnings: ['Verify Total Cents is already scaled to minor currency units.'],
        ));

        $csv = implode("\n", [
            'Ord Ref,Client Name,Client Email,Type,Stage,Qty,Total Cents,Curr,Memo',
            'ORD-AI-9001,Grace Hopper,grace@navy.test,software,pending,2,55000,USD,AI import demo row',
        ]);
        $file = UploadedFile::fake()->createWithContent('ai-orders.csv', $csv);

        $preview = $this->postJson('/demo/ai-assistant/import/preview', [
            'file' => $file,
        ])->assertOk();

        $sessionCookieName = (string) config('session.cookie');
        $sessionCookie = $preview->getCookie($sessionCookieName, decrypt: true);
        $this->assertNotNull($sessionCookie);

        $importToken = (string) $preview->json('import_token');
        $this->assertNotSame('', $importToken);

        $assist = $this->withCredentials()
            ->withCookie($sessionCookieName, (string) $sessionCookie->getValue())
            ->postJson('/demo/ai-assistant/ai/import-assist', [
                'import_token' => $importToken,
            ])
            ->assertOk();

        $assist->assertJsonPath('import_token', $importToken)
            ->assertJsonCount(2, 'suggestions')
            ->assertJsonPath('suggestions.0.column_key', 'order_number')
            ->assertJsonPath('suggestions.0.suggested_header', 'Ord Ref')
            ->assertJsonPath('suggestions.1.column_key', 'status')
            ->assertJsonPath('suggestions.1.suggested_header', 'Stage')
            ->assertJsonCount(1, 'normalizations')
            ->assertJsonPath('normalizations.0.column_key', 'amount_cents')
            ->assertJsonCount(1, 'warnings');

        $fake->assertNoImportSampleValuesSent();

        // Commit mapped rows to verify end-to-end import persistence
        $this->withCredentials()
            ->withCookie($sessionCookieName, (string) $sessionCookie->getValue())
            ->postJson('/demo/ai-assistant/import', [
                'import_token' => $importToken,
                'mapping' => [
                    'order_number' => 'Ord Ref',
                    'customer_name' => 'Client Name',
                    'customer_email' => 'Client Email',
                    'category' => 'Type',
                    'status' => 'Stage',
                    'items_count' => 'Qty',
                    'amount_cents' => 'Total Cents',
                    'currency' => 'Curr',
                    'notes' => 'Memo',
                ],
                'skip_invalid_rows' => false,
            ])->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('orders', [
            'order_number' => 'ORD-AI-9001',
            'customer_name' => 'Grace Hopper',
            'amount_cents' => 55000,
        ]);
    }

    public function test_ai_endpoints_return_structured_gemini_diagnostics_via_http_fake(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        config()->set('app.debug', false);
        config()->set('tabula.ai.expose_error_details', false);
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('tabula.ai.drivers.gemini.api_key', '');

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show pending orders',
            'state' => [],
        ])->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'missing_api_key')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) is unavailable: GEMINI_API_KEY is not configured.')
            ->assertJsonPath('error', 'Gemini (gemini-3.5-flash-lite) is unavailable: GEMINI_API_KEY is not configured.')
            ->assertJsonMissingPath('detail');

        $fakeKey = 'demo-fake-gemini-key-12345';
        config()->set('tabula.ai.drivers.gemini.api_key', $fakeKey);

        Http::fakeSequence()
            ->push([
                'error' => [
                    'status' => 'PERMISSION_DENIED',
                    'message' => 'Your project does not have billing enabled.',
                    'details' => [['reason' => 'BILLING_DISABLED']],
                ],
            ], 403)
            ->push(['error' => ['message' => "API key {$fakeKey} rejected"]], 401)
            ->push(['error' => ['message' => 'Model not found']], 404)
            ->push(['error' => ['message' => 'Quota exceeded']], 429);

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show completed orders',
            'state' => [],
        ])->assertStatus(502)
            ->assertJsonPath('code', 'ai_driver_error')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'billing_depleted')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.')
            ->assertJsonMissingPath('detail');

        config()->set('tabula.ai.expose_error_details', true);

        $authRes = $this->postJson('/demo/ai-assistant/ai/summarize', [
            'state' => [],
        ])->assertStatus(502)
            ->assertJsonPath('code', 'ai_driver_error')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'auth_failed');

        $this->assertStringNotContainsString($fakeKey, (string) $authRes->getContent());
        $this->assertStringContainsString('[REDACTED]', (string) $authRes->json('detail'));

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show cancelled orders',
            'state' => [],
        ])->assertStatus(502)
            ->assertJsonPath('reason', 'model_not_found')
            ->assertJsonPath('message', "Gemini model 'gemini-3.5-flash-lite' was not found or is not available for this API key.");

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show EUR orders',
            'state' => [],
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'rate_limited')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) rate limit exceeded. Please retry shortly.');
    }

    public function test_ai_assistant_authenticated_admin_exposes_all_24_extensions_and_token_usage_summary(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $shouldExist = is_file(resource_path('js/Pages/Demo/AiAssistant.vue'));

        $this->actingAs($admin)
            ->get('/demo/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/AiAssistant', shouldExist: $shouldExist)
                ->where('aiTokenUsageSummary.enabled', true)
                ->where('aiTokenUsageSummary.tenant_scope', 'team:'.$admin->team_id)
                ->where('aiTokenUsageSummary.user_daily_limit', 250000)
                ->where('aiTokenUsageSummary.user_daily_used', 14250)
                ->where('aiTokenUsageSummary.tenant_daily_limit', 1000000)
                ->where('aiTokenUsageSummary.tenant_daily_used', 38900)
                ->where('aiTokenUsageSummary.request_count', 24)
                ->where('aiTokenUsageSummary.warning_threshold_percent', 80)
                ->where('aiAssistantTable.schema.name', 'ai_assistant_showcase')
                ->where('aiAssistantTable.schema.ai.column_visibility', true)
                ->where('aiAssistantTable.schema.ai.pin_rows', true)
                ->where('aiAssistantTable.schema.ai.actions', true)
                ->where('aiAssistantTable.schema.ai.bulk_actions', true)
                ->where('aiAssistantTable.schema.ai.batch_edits', true)
                ->where('aiAssistantTable.schema.ai.conditional_formatting', true)
                ->where('aiAssistantTable.schema.ai.saved_views', true)
                ->where('aiAssistantTable.schema.ai.formula_columns', true)
                ->where('aiAssistantTable.schema.ai.export_prefill', true)
                ->where('aiAssistantTable.schema.ai.schedule_prefill', true)
                ->where('aiAssistantTable.schema.ai.alert_prefill', true)
                ->where('aiAssistantTable.schema.ai.quick_create', true)
                ->where('aiAssistantTable.schema.ai.compare_rows', true)
                ->where('aiAssistantTable.schema.ai.view_navigation', true)
                ->where('aiAssistantTable.schema.ai.multi_turn', true)
                ->where('aiAssistantTable.schema.ai.outlier_investigation', true)
                ->where('aiAssistantTable.schema.ai.column_layout', true)
                ->where('aiAssistantTable.schema.ai.row_drill_down.enabled', true)
                ->where('aiAssistantTable.schema.ai.row_drill_down.link_bus_mode', 'enabled')
                ->where('aiAssistantTable.schema.ai.approval_triage', true)
                ->where('aiAssistantTable.schema.ai.diagnostics', true)
                ->where('aiAssistantTable.schema.ai.what_if_simulation', true)
                ->where('aiAssistantTable.schema.ai.copyable_brief', true)
                ->where('aiAssistantTable.schema.ai.prompt_library.enabled', true)
                ->where('aiAssistantTable.schema.ai.chart_composer', true)
                ->where('aiAssistantTable.schema.ai.multi_language', true)
                ->where('aiAssistantTable.schema.ai.voice_input', true)
                ->has('aiAssistantTable.schema.formulas.definitions', 2)
                ->where('aiAssistantTable.endpoints.ai_action_propose', '/demo/ai-assistant/ai/action/propose')
                ->where('aiAssistantTable.endpoints.ai_action_items', '/demo/ai-assistant/ai/action/items')
                ->where('aiAssistantTable.endpoints.ai_batch_edits', '/demo/ai-assistant/ai/batch-edits')
                ->where('aiAssistantTable.endpoints.ai_conditional_formatting', '/demo/ai-assistant/ai/conditional-formatting')
                ->where('aiAssistantTable.endpoints.ai_formula', '/demo/ai-assistant/ai/formula')
                ->where('aiAssistantTable.endpoints.ai_saved_views', '/demo/ai-assistant/ai/saved-views')
                ->where('aiAssistantTable.endpoints.ai_quick_create', '/demo/ai-assistant/ai/quick-create')
                ->where('aiAssistantTable.endpoints.ai_investigate', '/demo/ai-assistant/ai/investigate')
                ->where('aiAssistantTable.endpoints.ai_what_if', '/demo/ai-assistant/ai/what-if')
                ->where('aiAssistantTable.endpoints.ai_approval_triage', '/demo/ai-assistant/ai/approval-triage')
                ->where('aiAssistantTable.endpoints.ai_diagnose', '/demo/ai-assistant/ai/diagnose')
                ->where('aiAssistantTable.endpoints.ai_prompts', '/demo/ai-assistant/ai/prompts')
                ->where('aiAssistantTable.endpoints.ai_chart_resolve', '/demo/ai-assistant/ai/chart-resolve'),
            );
    }

    public function test_ai_action_proposal_batch_edits_formatting_formula_saved_views_and_quick_create_workflows(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        $dataRes = $this->getJson('/demo/ai-assistant/data')->assertOk();
        $firstRowKey = (string) $dataRes->json('data.0._key');
        $secondRowKey = (string) $dataRes->json('data.1._key');

        // FEAT-12, 13, 19, 21, 22, 23, 25, 26, 33 via rich NL Query patch + multi-language RTL + history
        $fake->respondWithQuery([
            'proposed_state' => [
                'filters' => ['status' => 'pending'],
                'view_mode' => 'kanban',
            ],
            'ui_patch' => [
                'columns' => [
                    'visible' => ['order_number', 'customer_name', 'status', 'amount_cents'],
                    'pinned' => ['left' => ['order_number'], 'right' => []],
                ],
                'density' => 'compact',
            ],
            'row_pinning' => [
                'pinned_keys' => [$firstRowKey],
            ],
            'compare_rows' => [
                'action_key' => 'compare',
                'row_keys' => [$firstRowKey, $secondRowKey],
            ],
            'prefill' => [
                'kind' => 'export',
                'format' => 'xlsx',
                'scope' => 'filtered',
                'columns' => ['order_number', 'customer_name', 'amount_cents'],
            ],
            'response_locale' => 'ar',
            'explanation' => 'تمت تصفية الطلبات المعلقة.',
            'confidence' => 0.94,
            'usage' => ['input_tokens' => 120, 'output_tokens' => 45],
        ]);

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'اعرض الطلبات المعلقة',
            'response_locale' => 'ar',
            'state' => [],
            'history' => [
                [
                    'prompt' => 'Show all orders',
                    'applied_explanation' => 'Showing all orders sorted by date.',
                    'applied_patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('response_locale', 'ar');

        // FEAT-14: Action Propose + Items preview (dry-run human-confirmed proposal)
        $fake->fakeActionResponse([
            'action_key' => 'bulk_flag_priority',
            'scope' => 'bulk',
            'target_mode' => 'query',
            'target_query' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Propose flagging pending orders for priority follow-up.',
            'confidence' => 0.95,
        ]);

        $propose = $this->postJson('/demo/ai-assistant/ai/action/propose', [
            'prompt' => 'Flag pending orders for priority follow-up',
            'state' => [],
        ])->assertOk();

        $actionToken = (string) $propose->json('ai_action_token');
        $this->assertNotSame('', $actionToken);

        $this->postJson('/demo/ai-assistant/ai/action/items', [
            'ai_action_token' => $actionToken,
        ])
            ->assertOk()
            ->assertJsonStructure([
                'affected_items' => [
                    'rows',
                    'columns',
                    'meta' => ['page', 'per_page', 'total'],
                ],
            ]);

        // FEAT-15: Batch Cell Edits staging (dry-run; nothing committed yet)
        $fake->respondWithBatchEdits([
            'target_scope' => 'selection',
            'edits' => [
                ['column_key' => 'notes', 'interaction' => 'update', 'value' => 'Priority Q4 check'],
            ],
            'explanation' => 'Staged ops note updates on selected rows.',
            'confidence' => 0.92,
        ]);

        $this->postJson('/demo/ai-assistant/ai/batch-edits', [
            'prompt' => 'Set notes to Priority Q4 check',
            'selected_row_keys' => [$firstRowKey, $secondRowKey],
        ])->assertOk()
            ->assertJsonPath('drafts.0.column', 'notes');

        // FEAT-16: Conditional Formatting authoring
        $fake->respondWithFormatting([
            'proposed_rules' => [
                [
                    'id' => 'ai_pending_high_value',
                    'name' => 'Pending Over $3,000',
                    'enabled' => true,
                    'priority' => 1,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending'],
                            ['field' => 'amount_cents', 'operator' => 'gte', 'value_type' => 'literal', 'value' => 300000],
                        ],
                    ],
                    'style' => ['tone' => 'warning'],
                ],
            ],
            'explanation' => 'Highlights high-value pending orders.',
        ]);

        $this->postJson('/demo/ai-assistant/ai/conditional-formatting', [
            'prompt' => 'Highlight pending orders over $3,000 in amber',
        ])->assertOk()
            ->assertJsonPath('proposed_rules.0.id', 'ai_pending_high_value');

        // FEAT-17: Saved View Composer
        $fake->respondWithSavedView([
            'operation' => 'create',
            'name' => 'Pending High Value View',
            'state_patch' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Created pending view preset.',
        ]);

        $this->postJson('/demo/ai-assistant/ai/saved-views', [
            'prompt' => 'Save a view of pending orders',
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('name', 'Pending High Value View');

        // FEAT-18: Formula Column Authoring
        $fake->respondWithFormula([
            'label' => 'Net After 15% Tax',
            'expression' => 'ROUND((amount_cents * 0.85) / 100, 2)',
            'format' => 'money',
            'decimals' => 2,
            'currency_code' => 'USD',
            'sql_sortable' => true,
            'explanation' => 'Computes revenue net of 15% tax.',
        ]);

        $this->postJson('/demo/ai-assistant/ai/formula', [
            'prompt' => 'Add a formula column showing order revenue minus 15% tax',
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('expression', 'ROUND((amount_cents * 0.85) / 100, 2)')
            ->assertJsonPath('sql_compilable', true)
            ->assertJsonPath('referenced_columns', ['amount_cents']);

        // FEAT-20: Quick-Create Pre-Fill (validates without inserting DB row)
        $fake->respondWithQuickCreate([
            'extracted_values' => [
                'order_number' => 'ORD-2026-9901',
                'customer_name' => 'Acme Labs',
                'customer_email' => 'ops@acme.test',
                'category' => 'software',
                'status' => 'pending',
                'items_count' => 3,
                'amount_cents' => 1250,
            ],
            'explanation' => 'Extracted order fields from snippet.',
        ]);

        $this->postJson('/demo/ai-assistant/ai/quick-create', [
            'snippet' => 'New order ORD-2026-9901 for Acme Labs (ops@acme.test), software, pending, 3 items, $1,250',
        ])->assertOk()
            ->assertJsonPath('values.order_number', 'ORD-2026-9901')
            ->assertJsonPath('values.amount_cents', 125000);
        $this->assertDatabaseMissing('orders', ['order_number' => 'ORD-2026-9901']);

        // FEAT-32: Dynamic Chart & Grouping Composer resolution
        $this->postJson('/demo/ai-assistant/ai/chart-resolve', [
            'spec' => [
                'chart_type' => 'bar',
                'x_column' => 'status',
                'aggregate' => 'count',
                'title' => 'Orders by Status',
            ],
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('chart_proposal.title', 'Orders by Status')
            ->assertJsonStructure([
                'chart_proposal',
                'chart_preview' => ['series', 'bucket_count'],
            ]);

        // FEAT-26: Row Detail Drill-Down with overview, line-items subtable & approval trail
        $this->getJson('/demo/ai-assistant/row/'.urlencode($firstRowKey).'/details')
            ->assertOk()
            ->assertJsonStructure(['heading', 'sections']);
    }

    public function test_ai_intelligence_what_if_investigate_diagnose_approval_triage_prompt_library_and_token_budget(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        // FEAT-24: Outlier & Data-Quality Investigation
        $fake->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Detected high-value order skew in USD electronics.',
            'cards' => [
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'warning',
                    'column_keys' => ['amount_cents'],
                    'patch' => ['filters' => ['amount_cents' => ['min' => 3000]]],
                    'title' => 'Upper tail amount spike',
                    'explanation' => 'Orders over $3,000 show concentrated high-value activity.',
                    'metric_badge' => '>= $3,000',
                    'confidence' => 0.91,
                ],
            ],
        ]);

        $this->postJson('/demo/ai-assistant/ai/investigate', [
            'prompt' => 'Investigate anomalous order totals',
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('status', 'findings');

        // FEAT-27: Approval Queue Triage
        $fake->respondWithApprovalTriage([
            'headline' => '4 pending approvals (1 overdue SLA)',
            'bullets' => ['Prioritize overdue Stage 1 Manager Review requests.'],
        ]);

        $this->postJson('/demo/ai-assistant/ai/approval-triage', [
            'prompt' => 'Triage my approval queue',
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('headline', '4 pending approvals (1 overdue SLA)');

        // FEAT-28: Self-Service Missing / Disabled Diagnostics
        $fake->respondWithDiagnostics([
            'mode' => 'missing_record',
            'lookup' => [
                ['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-MISSING-001'],
            ],
        ]);

        $this->postJson('/demo/ai-assistant/ai/diagnose', [
            'prompt' => 'Why is ORD-MISSING-001 missing from my table?',
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('mode', 'missing_record');

        // FEAT-29: Deterministic What-If Impact Simulation
        $this->postJson('/demo/ai-assistant/ai/what-if', [
            'state' => [],
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 8,
                'scope_application' => 'active_view',
                'scenario_label' => '8% Loyalty Discount',
            ],
        ])->assertOk()
            ->assertJsonPath('scenario_label', '8% Loyalty Discount');

        // FEAT-31: Saved Prompt Library list + create/update/delete + template execution
        $listRes = $this->getJson('/demo/ai-assistant/ai/prompts')
            ->assertOk();
        $promptTitles = array_column($listRes->json('prompts') ?? [], 'title');
        $this->assertContains('High-Value Status Sweep', $promptTitles);
        $this->assertContains('Pending Backlog Above Floor', $promptTitles);

        $createdPrompt = $this->postJson('/demo/ai-assistant/ai/prompts', [
            'title' => 'My Pending Audit',
            'description' => 'Personal pending order filter',
            'category' => 'Personal',
            'target' => 'query',
            'template' => 'Show {status} orders sorted newest first',
            'parameters' => [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'enum',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'processing', 'label' => 'Processing'],
                    ],
                    'default' => 'pending',
                ],
            ],
            'scope' => 'personal',
        ])->assertStatus(201);

        $createdId = (string) $createdPrompt->json('prompt.id');
        $this->assertNotSame('', $createdId);

        $this->patchJson('/demo/ai-assistant/ai/prompts/'.urlencode($createdId), [
            'title' => 'My Pending Audit Updated',
        ])->assertOk()->assertJsonPath('prompt.title', 'My Pending Audit Updated');

        $fake->respondWithSummary([
            'headline' => 'USD order executive summary.',
            'bullets' => ['Strong USD pipeline completion rate.'],
        ]);

        $this->postJson('/demo/ai-assistant/ai/summarize', [
            'template_id' => '01J0000000A1PRMPT000000002',
            'template_params' => ['currency' => 'USD'],
            'state' => [],
        ])->assertOk()
            ->assertJsonPath('headline', 'USD order executive summary.');

        $this->deleteJson('/demo/ai-assistant/ai/prompts/'.urlencode($createdId))
            ->assertOk()
            ->assertJsonPath('deleted_id', $createdId);

        // FEAT-35: Token Budget Metering & Quota Enforcement
        $beforeUsed = (int) (DB::table('tabula_ai_token_usage')
            ->where('id', '01J0000000A1B0DGET00000001')
            ->value('billable_tokens') ?? 0);

        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Metered query run.',
            'usage' => ['input_tokens' => 200, 'output_tokens' => 50],
        ]);

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show pending orders',
            'state' => [],
        ])->assertOk();

        $afterUsed = (int) DB::table('tabula_ai_token_usage')
            ->where('id', '01J0000000A1B0DGET00000001')
            ->value('billable_tokens');
        $this->assertGreaterThan($beforeUsed, $afterUsed);

        // Exhaust user daily budget -> returns 429 token_budget_exceeded
        DB::table('tabula_ai_token_usage')
            ->where('id', '01J0000000A1B0DGET00000001')
            ->update(['billable_tokens' => 250_000]);

        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show pending orders over budget',
            'state' => [],
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_token_budget_exceeded');
    }

    public function test_ai_authorization_boundaries_across_guest_viewer_and_manager_for_feat12_through_feat35(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        $dataRes = $this->getJson('/demo/ai-assistant/data')->assertOk();
        $firstRowKey = (string) $dataRes->json('data.0._key');

        // Viewer token usage summary is scoped to Viewer's team (not Admin's team)
        $viewerTeam = Team::query()->findOrFail($viewer->team_id);
        $this->actingAs($viewer)
            ->get('/demo/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('aiTokenUsageSummary.tenant_scope', 'team:'.$viewerTeam->id)
                ->where('aiTokenUsageSummary.user_daily_used', 0)
                ->where('aiAssistantTable.schema.ai.actions', false)
                ->where('aiAssistantTable.schema.ai.bulk_actions', false)
                ->where('aiAssistantTable.schema.ai.batch_edits', false)
                ->missing('aiAssistantTable.schema.ai.formula_columns')
                ->where('aiAssistantTable.schema.capabilities.ai_formula_columns', false)
                ->where('aiAssistantTable.schema.ai.quick_create', false)
                ->where('aiAssistantTable.schema.ai.conditional_formatting', true)
                ->where('aiAssistantTable.schema.ai.saved_views', true)
                ->where('aiAssistantTable.schema.ai.approval_triage', true),
            );

        // Guest is forbidden from mutating & signed-in AI endpoints
        auth()->logout();
        $this->postJson('/demo/ai-assistant/ai/action/propose', ['prompt' => 'Flag pending', 'state' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use the AI assistant.');
        $this->postJson('/demo/ai-assistant/ai/batch-edits', ['prompt' => 'Set notes', 'selected_row_keys' => [$firstRowKey]])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use the AI assistant.');
        $this->postJson('/demo/ai-assistant/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to edit conditional formatting rules.');
        $this->postJson('/demo/ai-assistant/ai/saved-views', ['prompt' => 'Save view', 'state' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use AI saved views.');
        $this->postJson('/demo/ai-assistant/ai/formula', ['prompt' => 'Add tax formula', 'state' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to manage formula columns.');
        $this->postJson('/demo/ai-assistant/ai/quick-create', ['snippet' => 'New order ORD-1'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use AI quick create.');
        $this->postJson('/demo/ai-assistant/ai/approval-triage', ['prompt' => 'Triage approvals', 'state' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use the AI assistant.');

        // Guest can list public code prompts read-only, with save/share disabled and zero private prompts exposed
        $guestPromptsRes = $this->getJson('/demo/ai-assistant/ai/prompts')
            ->assertOk()
            ->assertJsonPath('can_save', false)
            ->assertJsonPath('can_share', false)
            ->assertJsonPath('owned_count', 0);
        $guestScopes = array_column($guestPromptsRes->json('prompts') ?? [], 'scope');
        $this->assertNotContains('personal', $guestScopes);

        $this->postJson('/demo/ai-assistant/ai/prompts', [
            'title' => 'Guest Prompt',
            'target' => 'query',
            'template' => 'Show pending orders',
            'parameters' => [],
            'scope' => 'personal',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to manage AI prompt templates.');
        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Schedule daily export',
            'intent' => 'schedule',
            'state' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use the AI assistant.');
        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Alert when pending >= 10',
            'intent' => 'alert',
            'state' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use the AI assistant.');

        // Viewer is forbidden from mutating AI endpoints and sharing team prompts, while personal prompts & read-only AI triage work
        $this->actingAs($viewer);
        $this->postJson('/demo/ai-assistant/ai/action/propose', ['prompt' => 'Flag pending', 'state' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to use the AI assistant.');
        $this->postJson('/demo/ai-assistant/ai/batch-edits', ['prompt' => 'Set notes', 'selected_row_keys' => [$firstRowKey]])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to use the AI assistant.');
        $this->postJson('/demo/ai-assistant/ai/formula', ['prompt' => 'Add tax formula', 'state' => []])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage formula columns.');
        $this->postJson('/demo/ai-assistant/ai/quick-create', ['snippet' => 'New order ORD-1'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to use AI quick create.');

        // Viewer cannot share a prompt to team scope (requires $canMutate)
        $this->postJson('/demo/ai-assistant/ai/prompts', [
            'title' => 'Unauthorized Team Prompt',
            'target' => 'query',
            'template' => 'Show pending orders',
            'parameters' => [],
            'scope' => 'team',
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage AI prompt templates.');

        // Viewer cannot mutate/delete Admin's seeded team prompt
        $this->patchJson('/demo/ai-assistant/ai/prompts/01J0000000A1PRMPT000000001', [
            'title' => 'Hijacked Prompt',
            'target' => 'query',
            'template' => 'Show pending orders',
            'parameters' => [],
        ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage AI prompt templates.');

        $this->deleteJson('/demo/ai-assistant/ai/prompts/01J0000000A1PRMPT000000001')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage AI prompt templates.');

        // Viewer can create personal prompt and run approval triage
        $fake->respondWithApprovalTriage([
            'headline' => 'Viewer approval overview',
            'bullets' => ['2 Stage-1 items pending.'],
        ]);
        $this->postJson('/demo/ai-assistant/ai/approval-triage', [
            'prompt' => 'Summarize pending approvals',
            'state' => [],
        ])->assertOk();

        // Manager can share team prompt
        $this->actingAs($manager)
            ->postJson('/demo/ai-assistant/ai/prompts', [
                'title' => 'Manager Shared Prompt',
                'target' => 'query',
                'template' => 'Show processing orders',
                'parameters' => [],
                'scope' => 'team',
            ])
            ->assertStatus(201);
    }

    public function test_ai_strips_pii_tax_id_blocks_prototype_pollution_and_enforces_validation_boundaries(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        $dataRes = $this->getJson('/demo/ai-assistant/data')->assertOk();
        $firstRowKey = (string) $dataRes->json('data.0._key');

        // 1. Batch edits targeting masked tax_id column are rejected/dropped
        $fake->respondWithBatchEdits([
            'target_scope' => 'selection',
            'edits' => [
                ['column_key' => 'tax_id', 'interaction' => 'update', 'value' => 'LEAKED-TAX'],
                ['column_key' => 'notes', 'interaction' => 'update', 'value' => 'Safe note edit'],
            ],
            'explanation' => 'Attempted edit on tax_id and notes.',
        ]);

        $batchRes = $this->postJson('/demo/ai-assistant/ai/batch-edits', [
            'prompt' => 'Update tax id and notes',
            'selected_row_keys' => [$firstRowKey],
        ])->assertOk();

        $draftColumns = array_column($batchRes->json('drafts') ?? [], 'column');
        $this->assertNotContains('tax_id', $draftColumns);

        // 2. Conditional formatting targeting only tax_id is rejected (422); mixed proposal strips tax_id rule
        $fake->respondWithFormatting([
            'proposed_rules' => [
                [
                    'id' => 'pii_rule',
                    'name' => 'Tax ID leak rule',
                    'enabled' => true,
                    'priority' => 1,
                    'scope' => 'cell',
                    'target_column' => 'tax_id',
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'tax_id', 'operator' => 'contains', 'value_type' => 'literal', 'value' => 'US'],
                        ],
                    ],
                    'style' => ['tone' => 'danger'],
                ],
            ],
            'explanation' => 'Should reject when only tax_id rule exists.',
        ]);

        $this->postJson('/demo/ai-assistant/ai/conditional-formatting', [
            'prompt' => 'Highlight tax IDs starting with US',
        ])->assertStatus(422);

        $fake->respondWithFormatting([
            'proposed_rules' => [
                [
                    'id' => 'pii_rule_mixed',
                    'name' => 'Tax ID leak rule',
                    'enabled' => true,
                    'priority' => 1,
                    'scope' => 'cell',
                    'target_column' => 'tax_id',
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'tax_id', 'operator' => 'contains', 'value_type' => 'literal', 'value' => 'US'],
                        ],
                    ],
                    'style' => ['tone' => 'danger'],
                ],
                [
                    'id' => 'safe_amount_rule',
                    'name' => 'Large Orders',
                    'enabled' => true,
                    'priority' => 2,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'amount_cents', 'operator' => 'gte', 'value_type' => 'literal', 'value' => 100000],
                        ],
                    ],
                    'style' => ['tone' => 'warning'],
                ],
            ],
            'explanation' => 'Should strip tax_id rule and preserve safe rule.',
        ]);

        $fmtRes = $this->postJson('/demo/ai-assistant/ai/conditional-formatting', [
            'prompt' => 'Highlight large orders and tax IDs starting with US',
        ])->assertOk();
        $proposedIds = array_column($fmtRes->json('proposed_rules') ?? [], 'id');
        $this->assertNotContains('pii_rule_mixed', $proposedIds);
        $this->assertContains('safe_amount_rule', $proposedIds);

        // 3. Formula authoring referencing tax_id or SQL injection is rejected (422)
        $fake->respondWithFormula([
            'label' => 'Leaked Tax Formula',
            'expression' => 'tax_id',
            'format' => 'text',
        ]);
        $this->postJson('/demo/ai-assistant/ai/formula', [
            'prompt' => 'Show customer tax_id',
            'state' => [],
        ])->assertStatus(422);

        // 4. What-If simulation rejects tax_id target and prototype-pollution keys
        $this->postJson('/demo/ai-assistant/ai/what-if', [
            'state' => [],
            'spec_override' => [
                'target_column' => 'tax_id',
                'operation' => 'set_constant',
                'value' => 0,
            ],
        ])->assertStatus(422);

        $this->postJson('/demo/ai-assistant/ai/what-if', [
            'state' => ['__proto__' => ['polluted' => true]],
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 5,
            ],
        ])->assertStatus(422);

        // 5. Chart resolve rejects tax_id grouping
        $this->postJson('/demo/ai-assistant/ai/chart-resolve', [
            'spec' => [
                'chart_type' => 'bar',
                'x_column' => 'tax_id',
                'aggregate' => 'count',
            ],
            'state' => [],
        ])->assertStatus(422);

        // 6. Disallowed response_locale and prototype pollution in template_params fail 422
        $this->postJson('/demo/ai-assistant/ai/query', [
            'prompt' => 'Show pending orders',
            'response_locale' => 'invalid_locale!!',
            'state' => [],
        ])->assertStatus(422);

        $this->postJson('/demo/ai-assistant/ai/summarize', [
            'template_id' => '01J0000000A1PRMPT000000002',
            'template_params' => ['__proto__' => 'bad'],
            'state' => [],
        ])->assertStatus(422);
    }

    public function test_feat45_through_feat48_compound_grounding_impact_preview_model_tiers_feedback_and_eval(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $fake);

        // Guest: observability summary & capability schema live on /demo/ai-observability; compound proposals gated on /demo/ai-assistant
        $obsShouldExist = is_file(resource_path('js/Pages/Demo/AiObservability.vue'));
        $this->get('/demo/ai-observability')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/AiObservability', shouldExist: $obsShouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.38', [
                    'key' => 'ai-observability',
                    'group' => 'automation-ai',
                    'label' => 'AI Budgets & Capabilities',
                    'href' => '/demo/ai-observability',
                    'description' => 'Per-user/tenant token quotas, golden evals & capability schema',
                    'active' => true,
                ])
                ->where('aiTokenUsageSummary.tenant_scope', 'demo-public')
                ->where('aiObservabilitySummary.telemetry_enabled', true)
                ->where('aiObservabilitySummary.feedback_enabled', true)
                ->where('aiObservabilitySummary.eval_command', 'php artisan tabula:ai-eval')
                ->where('aiObservabilitySummary.eval_dataset_path', 'tabula/ai-evals/golden.json')
                ->where('aiObservabilitySummary.eval_cases_count', 3)
                ->where('aiObservabilitySummary.model_tiers', [
                    'query' => 'routing',
                    'summarize' => 'fast',
                    'what_if_simulation' => 'reasoning',
                    'outlier_investigation' => 'reasoning',
                ])
                ->where('aiCapabilityConfig.ai.query', true)
                ->where('aiCapabilityConfig.ai.summarize', true)
                ->where('aiCapabilityConfig.capabilities.ai_query', true),
            );

        $this->get('/demo/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/AiAssistant', shouldExist: is_file(resource_path('js/Pages/Demo/AiAssistant.vue')))
                ->missing('aiObservabilitySummary')
                ->missing('aiCapabilityConfig')
                ->where('aiAssistantTable.schema.ai.unit_grounding', true)
                ->where('aiAssistantTable.schema.ai.value_hints', true)
                ->where('aiAssistantTable.schema.ai.clarification_chips', true)
                ->where('aiAssistantTable.schema.ai.dry_run_preview', true)
                ->where('aiAssistantTable.schema.ai.dry_run_preview_max_scan_rows', 5000)
                ->where('aiAssistantTable.schema.ai.compound_proposals', false)
                ->where('aiAssistantTable.schema.ai.transient_highlights', false)
                ->where('aiAssistantTable.endpoints.ai_impact_preview', null)
                ->where('aiAssistantTable.endpoints.ai_feedback', '/demo/ai-assistant/ai/feedback'),
            );

        $this->postJson('/demo/ai-assistant/ai/compound', [
            'prompt' => 'Show pending orders and highlight high value rows',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to use the AI assistant.');

        // Signed-in Admin: compound proposals + transient highlights + dry-run impact preview + feedback
        $this->actingAs($admin)
            ->get('/demo/ai-assistant')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('aiAssistantTable.schema.ai.compound_proposals', true)
                ->where('aiAssistantTable.schema.ai.transient_highlights', true)
                ->where('aiAssistantTable.endpoints.ai_compound', '/demo/ai-assistant/ai/compound')
                ->where('aiAssistantTable.endpoints.ai_impact_preview', '/demo/ai-assistant/ai/impact-preview'),
            );

        // FEAT-47: Dry-run impact preview for conditional formatting
        $impactRes = $this->actingAs($admin)
            ->postJson('/demo/ai-assistant/ai/impact-preview', [
                'kind' => 'conditional_formatting',
                'state' => [],
                'rules' => [
                    [
                        'id' => 'pending_preview_rule',
                        'name' => 'Pending Orders',
                        'enabled' => true,
                        'priority' => 1,
                        'scope' => 'row',
                        'target_column' => null,
                        'condition' => [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending'],
                            ],
                        ],
                        'style' => ['tone' => 'warning'],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonStructure([
                'impact_preview' => ['kind', 'status', 'matched_count', 'total_count', 'delta_vs_current', 'per_rule_counts'],
            ]);
        $this->assertGreaterThan(0, (int) $impactRes->json('impact_preview.matched_count'));

        // FEAT-48: Query emits proposal_id and feedback endpoint records outcome (204)
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Filtered pending orders.',
            'confidence' => 0.95,
        ]);

        $queryRes = $this->actingAs($admin)
            ->postJson('/demo/ai-assistant/ai/query', [
                'prompt' => 'Show pending orders',
                'state' => [],
            ])
            ->assertOk();

        $proposalId = (string) ($queryRes->json('proposal_id') ?? '');
        $this->assertNotSame('', $proposalId);

        $this->actingAs($admin)
            ->postJson('/demo/ai-assistant/ai/feedback', [
                'proposal_id' => $proposalId,
                'outcome' => 'applied',
            ])
            ->assertNoContent();

        // FEAT-48: Golden dataset dry-run and deterministic eval execute cleanly
        $this->artisan('tabula:ai-eval', ['--dry-run' => true])->assertSuccessful();
        $this->artisan('tabula:ai-eval', ['--format' => 'json'])->assertSuccessful();
    }
}
