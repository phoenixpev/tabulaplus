<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
                ->has('demoNav', 18)
                ->where('demoNav.17', [
                    'key' => 'ai-assistant',
                    'label' => 'AI Assistant',
                    'href' => '/demo/ai-assistant',
                    'milestone' => 'AI',
                    'description' => 'NL Query, Executive Summary, Import Assist & Command Palette',
                    'status' => 'live',
                    'active' => true,
                ])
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
        ])->assertForbidden();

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

        $fake->assertColumnExcludedFromSchema('tax_id');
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
        $fake->assertColumnExcludedFromSchema('tax_id');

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
}
