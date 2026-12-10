<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RowAction;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiIntentRouteDriverResponse;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\TableAiIntentRouter;
use Tabula\Ai\TableAiService;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\TableAiDriver;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Http\Controllers\TableAiController;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalChain;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalManager;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStage;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalSupport;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiIntentRouterEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        TableAiIntentRouter::flushRequestCache();
        AiApprovalBridge::resetForTesting();
    }

    protected function tearDown(): void
    {
        AiApprovalBridge::resetForTesting();

        parent::tearDown();
    }

    public function test_route_registration_opt_in_and_without_ai_and_authorization(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 350000]);

        Route::table('/rt-off', RouterDisabledOrdersTable::class)->name('rt.off');
        Route::table('/rt-without-ai', RouterServerOrdersTable::class)->name('rt.without_ai')->withoutAi();
        Route::table('/rt-unauth', RouterUnauthorizedOrdersTable::class)->name('rt.unauth');

        $this->assertFalse(Route::has('rt.off.ai.route'));
        $this->assertTrue(Route::has('rt.off.scoped.ai.route'));
        $this->assertFalse(Route::has('rt.without_ai.ai.route'));
        $this->assertFalse(Route::has('rt.without_ai.scoped.ai.route'));
        $this->assertTrue(Route::has('rt.unauth.ai.route'));
        $this->assertTrue(Route::has('rt.unauth.scoped.ai.route'));

        $this->postJson('/rt-off/ai/route', ['prompt' => 'Highlight pending'])->assertStatus(404);
        $this->postJson('/rt-without-ai/ai/route', ['prompt' => 'Highlight pending'])->assertStatus(404);

        $this->postJson('/rt-unauth/ai/route', ['prompt' => 'Highlight pending'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');
    }

    public function test_headline_two_stage_formatting_route_and_contract_header(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 350000]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);

        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'conditional_formatting', 'confidence' => 0.96]],
            reason: 'Prompt asks for amber badge highlight.',
            alternatives: ['query'],
        ));

        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [[
                'name' => 'High-value pending orders',
                'scope' => 'row',
                'target_column' => null,
                'condition' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'status', 'operator' => 'equals', 'value' => 'pending'],
                    ],
                ],
                'style' => [
                    'tone' => 'warning',
                    'indicator' => ['type' => 'badge', 'label' => 'High Value'],
                ],
            ]],
            explanation: 'Added amber badge highlight for pending orders.',
            confidence: 0.94,
        ));

        Route::table('/rt-server', RouterServerOrdersTable::class)->name('rt.server');

        $this->postJson('/rt-server/ai/route', [
            'prompt' => 'Highlight pending orders over $3,000 with an amber badge',
        ], ['X-Tabula-Contract' => '999'])->assertStatus(409);

        Event::fake([TableAiQueryExecuted::class]);

        $res = $this->postJson('/rt-server/ai/route', [
            'prompt' => 'Highlight pending orders over $3,000 with an amber badge',
        ], ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('route.primary', 'conditional_formatting')
            ->assertJsonPath('route.routed_by', 'driver')
            ->assertJsonPath('route.dispatch', 'server')
            ->assertJsonPath('dispatch', 'server')
            ->assertJsonPath('partial_failures', []);

        $this->assertNotEmpty($res->json('proposals.conditional_formatting.proposed_rules'));
        $this->assertStringStartsWith('rt_', (string) $res->json('route.route_id'));
        $this->assertEmpty($fake->recordedQueries());

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'intent_routing' && $e->status === 'ok');
        Event::assertDispatchedTimes(TableAiQueryExecuted::class, 2); // 1 conditional_formatting + 1 intent_routing
    }

    public function test_client_dispatch_mode_serializes_proposals_as_empty_json_object(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 350000]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);

        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'conditional_formatting', 'confidence' => 0.9]],
        ));

        Route::table('/rt-client', RouterClientOrdersTable::class)->name('rt.client');

        Event::fake([TableAiQueryExecuted::class]);

        $res = $this->postJson('/rt-client/ai/route', [
            'prompt' => 'Highlight pending orders',
        ])
            ->assertOk()
            ->assertJsonPath('route.primary', 'conditional_formatting')
            ->assertJsonPath('dispatch', 'client')
            ->assertJsonPath('partial_failures', []);

        $this->assertStringContainsString('"proposals":{}', (string) $res->getContent());
        $this->assertEmpty($fake->recordedFormattingRequests());

        Event::assertDispatchedTimes(TableAiQueryExecuted::class, 1);
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'intent_routing');
    }

    public function test_multi_capability_dispatch_and_max_capabilities_clamp(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 350000]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);

        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [
                ['capability' => 'conditional_formatting', 'confidence' => 0.95],
                ['capability' => 'query', 'confidence' => 0.91],
            ],
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [[
                'name' => 'Pending badge',
                'scope' => 'row',
                'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'pending']]],
                'style' => ['tone' => 'warning'],
            ]],
            explanation: 'Highlighted pending.',
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered pending.',
        ));

        Route::table('/rt-multi', RouterServerOrdersTable::class)->name('rt.multi');
        Route::table('/rt-max1', RouterMaxOneServerOrdersTable::class)->name('rt.max1');

        $multiRes = $this->postJson('/rt-multi/ai/route', [
            'prompt' => 'Show pending orders and highlight them',
        ])->assertOk();

        $this->assertArrayHasKey('conditional_formatting', $multiRes->json('proposals'));
        $this->assertArrayHasKey('query', $multiRes->json('proposals'));

        $maxOneRes = $this->postJson('/rt-max1/ai/route', [
            'prompt' => 'Show pending orders and highlight them',
        ])->assertOk();

        $this->assertSame(['conditional_formatting'], $maxOneRes->json('route.capabilities'));
        $this->assertArrayHasKey('conditional_formatting', $maxOneRes->json('proposals'));
        $this->assertArrayNotHasKey('query', $maxOneRes->json('proposals'));
    }

    public function test_partial_failure_primary_failure_fatal_rate_limit_and_daily_quota(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 350000]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);

        Route::table('/rt-failures', RouterServerOrdersTable::class)->name('rt.failures');

        // 1. Partial failure: formatting succeeds, secondary query produces empty proposal -> 200 + partial_failures.
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [
                ['capability' => 'conditional_formatting', 'confidence' => 0.95],
                ['capability' => 'query', 'confidence' => 0.80],
            ],
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [[
                'name' => 'Pending badge',
                'scope' => 'row',
                'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'pending']]],
                'style' => ['tone' => 'warning'],
            ]],
            explanation: 'Highlighted pending.',
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(proposedState: [], explanation: 'No filter.', confidence: 0.1));

        $partialRes = $this->postJson('/rt-failures/ai/route', [
            'prompt' => 'Highlight pending and maybe filter',
        ])->assertOk();

        $this->assertArrayHasKey('conditional_formatting', $partialRes->json('proposals'));
        $this->assertArrayNotHasKey('query', $partialRes->json('proposals'));
        $this->assertCount(1, $partialRes->json('partial_failures'));
        $this->assertSame('query', $partialRes->json('partial_failures.0.capability'));
        $this->assertSame(422, $partialRes->json('partial_failures.0.status'));
        $this->assertSame('ai_proposal_empty', $partialRes->json('partial_failures.0.code'));

        // 2. Primary failure: single capability fails -> original 422 ai_proposal_empty.
        $fake->reset();
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'query', 'confidence' => 0.9]],
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(proposedState: [], explanation: 'Empty.', confidence: 0.1));

        $this->postJson('/rt-failures/ai/route', ['prompt' => 'Show something'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty');

        // 3. Fatal: stage-2 throws AiRateLimitException -> 429, no second capability attempted.
        $fake->reset();
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [
                ['capability' => 'conditional_formatting', 'confidence' => 0.95],
                ['capability' => 'query', 'confidence' => 0.85],
            ],
        ));
        $fake->failWith(AiRateLimitException::exceeded(retryAfter: 15, provider: 'fake'), 'conditional_formatting');

        $this->postJson('/rt-failures/ai/route', ['prompt' => 'Highlight pending'])
            ->assertStatus(429);
        $this->assertEmpty($fake->recordedQueries());

        // 4. Quota: dailyLimit(1) -> stage 1 consumes the only unit; stage 2 returns 429.
        $fake->reset();
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'query', 'confidence' => 0.95]],
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered.',
        ));

        Route::table('/rt-quota1', RouterDailyLimitOneOrdersTable::class)->name('rt.quota1');
        $this->postJson('/rt-quota1/ai/route', ['prompt' => 'Show pending orders'])
            ->assertStatus(429);
    }

    public function test_capability_parity_payload_gating_embed_stripping_and_zero_sql_overhead(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 350000]);

        FakeApprovalSupport::activate(new FakeApprovalManager);

        Route::table('/rt-parity-off', RouterDisabledOrdersTable::class)->name('rt.parity_off');
        Route::table('/rt-parity-srv', RouterServerOrdersTable::class)->name('rt.parity_srv');
        Route::table('/rt-parity-on', RouterRichCapabilitiesOrdersTable::class)->name('rt.parity_on');

        $user = new GenericUser(['id' => 42, 'name' => 'Admin']);
        $this->actingAs($user);

        // Zero SQL overhead when intentRouting is off vs on during GET list request.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $offPayload = $this->getJson('/rt-parity-off')->assertOk();
        $offQueryCount = count(DB::getQueryLog());
        DB::flushQueryLog();
        $onPayload = $this->getJson('/rt-parity-on')->assertOk();
        $onQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $offPayload->assertJsonPath('schema.capabilities.ai_intent_routing', false)
            ->assertJsonPath('schema.ai.intent_routing', false)
            ->assertJsonPath('schema.ai.intent_routing_max_capabilities', 0)
            ->assertJsonPath('schema.ai.two_stage_schemas', false)
            ->assertJsonPath('endpoints.ai_route', null);

        $onPayload->assertJsonPath('schema.capabilities.ai_intent_routing', true)
            ->assertJsonPath('schema.ai.intent_routing', true)
            ->assertJsonPath('schema.ai.intent_routing_max_capabilities', 2)
            ->assertJsonPath('schema.ai.two_stage_schemas', true)
            ->assertJsonPath('endpoints.ai_route', '/rt-parity-on/ai/route');

        $this->assertSame($offQueryCount, $onQueryCount);

        // Embed stripping
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $richTable = new RouterRichCapabilitiesOrdersTable;
        $richConfig = $richTable->resolveConfig();
        $req = Request::create('/rt-parity-on');
        $req->setUserResolver(static fn (): GenericUser => $user);
        $state = new TableQueryState(now: '2026-12-10T00:00:00Z', timezone: 'UTC');
        $execution = $this->app->make(TableQueryEngine::class)->execute($richTable, $richConfig, $state, $req);
        $serialized = $serializer->serialize($richTable, $richConfig, $state, $execution, $req);
        $stripped = $serializer->stripPayloadForEmbed($serialized, $richTable, $richConfig, Request::create('/rt-parity-on/embed'));

        $this->assertFalse($stripped['schema']['capabilities']['ai_intent_routing']);
        $this->assertNull($stripped['schema']['ai']);
        $this->assertNull($stripped['endpoints']['ai_route']);

        // Embed route request to handleRouteForTable -> 404
        $embedReq = Request::create('/rt-parity-on/ai/route', 'POST', ['prompt' => 'Highlight pending']);
        $embedReq->attributes->set('tabula.embed', true);
        $controller = $this->app->make(TableAiController::class);
        $embedResp = $controller->handleRouteForTable($richTable, $embedReq);
        $this->assertSame(404, $embedResp->getStatusCode());

        // Capability parity between TableAiIntentRouter::capabilities() and TableRouteRegistry endpoints
        $registry = $this->app->make(TableRouteRegistry::class);
        $router = $this->app->make(TableAiIntentRouter::class);

        $mapping = [
            'query' => 'ai_query',
            'conditional_formatting' => 'ai_conditional_formatting',
            'action' => 'ai_action_propose',
            'batch_edits' => 'ai_batch_edits',
            'formula' => 'ai_formula',
            'saved_view' => 'ai_saved_views',
            'quick_create' => 'ai_quick_create',
            'summarize' => 'ai_summarize',
            'investigate' => 'ai_investigate',
            'approval_triage' => 'ai_approval_triage',
            'diagnose' => 'ai_diagnose',
            'what_if' => 'ai_what_if',
        ];

        // Setup fake approval manager for parity table so approval_triage is active for signed-in user
        $mapping['approval_triage'] = 'ai_approval_triage';

        foreach ([
            new RouterDisabledOrdersTable,
            new RouterServerOrdersTable,
            new RouterRichCapabilitiesOrdersTable,
        ] as $fixtureTable) {
            $fixtureConfig = $fixtureTable->resolveConfig();
            $aiCfg = $fixtureConfig->getAiConfig();
            $this->assertNotNull($aiCfg);

            // Register a route for the anonymous or named table so endpointsFor() returns full map
            $prefix = $fixtureTable instanceof RouterDisabledOrdersTable
                ? 'rt.parity_off'
                : ($fixtureTable instanceof RouterRichCapabilitiesOrdersTable ? 'rt.parity_on' : 'rt.parity_srv');
            $fixtureTable = $fixtureTable->forRoutePrefix($prefix);

            $endpoints = $registry->endpointsFor($fixtureTable, $fixtureConfig, $req);
            $routerCaps = $router->capabilities($fixtureTable, $fixtureConfig, $aiCfg, $req);

            $expectedFromEndpoints = [];
            foreach ($mapping as $token => $endpointKey) {
                if (($endpoints[$endpointKey] ?? null) !== null) {
                    $expectedFromEndpoints[] = $token;
                }
            }
            sort($expectedFromEndpoints);

            $actualTokens = array_keys($routerCaps);
            sort($actualTokens);

            $this->assertSame($expectedFromEndpoints, $actualTokens, 'Parity mismatch for '.$fixtureTable::class);
        }
    }

    public function test_saved_view_database_guest_and_disabled_saved_views_are_denied_on_route_and_service(): void
    {
        Order::create(['order_number' => 'ORD-SV-1', 'status' => 'pending', 'amount_cents' => 1500]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);

        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'saved_view', 'confidence' => 0.99]],
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Query fallback.',
        ));
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Should Not Run',
            statePatch: ['filters' => ['status' => 'pending']],
        ));

        Route::table('/rt-sv-db-guest', RouterSavedViewsDatabaseTable::class)->name('rt.sv_db_guest');
        Route::table('/rt-sv-disabled', RouterSavedViewsDisabledTable::class)->name('rt.sv_disabled');

        // 1. Database preference driver as guest: saved_view must be excluded in stage 1 and never reach stage 2.
        $guestRes = $this->postJson('/rt-sv-db-guest/ai/route', ['prompt' => 'Save a view for pending'])
            ->assertOk()
            ->assertJsonPath('route.primary', 'query')
            ->assertJsonPath('route.excluded.0.capability', 'saved_view')
            ->assertJsonPath('route.excluded.0.reason', 'not_available');
        $this->assertArrayNotHasKey('saved_view', $guestRes->json('proposals'));
        $this->assertEmpty($fake->recordedSavedViews());

        // 2. allowSavedViews(false) on TableConfig: saved_view must be excluded in stage 1 and never reach stage 2.
        $disabledRes = $this->postJson('/rt-sv-disabled/ai/route', ['prompt' => 'Save a view for pending'])
            ->assertOk()
            ->assertJsonPath('route.primary', 'query')
            ->assertJsonPath('route.excluded.0.capability', 'saved_view')
            ->assertJsonPath('route.excluded.0.reason', 'not_available');
        $this->assertArrayNotHasKey('saved_view', $disabledRes->json('proposals'));
        $this->assertEmpty($fake->recordedSavedViews());

        // 3. Direct TableAiService::proposeSavedView() enforces identical guards.
        $service = $this->app->make(TableAiService::class);

        $dbTable = new RouterSavedViewsDatabaseTable;
        $dbConfig = $dbTable->resolveConfig();
        $dbAiConfig = $dbConfig->getAiConfig();
        $this->assertNotNull($dbAiConfig);

        try {
            $service->proposeSavedView($dbTable, $dbConfig, $dbAiConfig, Request::create('/rt-sv-db-guest'), 'Save view');
            $this->fail('Expected AuthorizationException for guest with database preference driver.');
        } catch (AuthorizationException) {
            // expected
        }

        $disabledTable = new RouterSavedViewsDisabledTable;
        $disabledConfig = $disabledTable->resolveConfig();
        $disabledAiConfig = $disabledConfig->getAiConfig();
        $this->assertNotNull($disabledAiConfig);

        try {
            $service->proposeSavedView($disabledTable, $disabledConfig, $disabledAiConfig, Request::create('/rt-sv-disabled'), 'Save view');
            $this->fail('Expected NotFoundHttpException when allowSavedViews(false).');
        } catch (NotFoundHttpException) {
            // expected
        }
    }

    public function test_route_validates_nested_diagnostics_and_excludes_route_when_only_summarize_route_is_excluded(): void
    {
        Order::create(['order_number' => 'ORD-VAL-1', 'status' => 'pending', 'amount_cents' => 1500]);

        Route::table('/rt-diag-val', RouterServerOrdersTable::class)->name('rt.diag_val');

        $this->postJson('/rt-diag-val/ai/route', [
            'prompt' => 'Why is ORD-1 missing?',
            'diagnostics' => [
                'lookup' => [
                    ['column' => 'order_number', 'operator' => 'invalid_op', 'value' => 'ORD-1'],
                ],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['diagnostics.lookup.0.operator']);

        $this->postJson('/rt-diag-val/ai/route', [
            'prompt' => 'Why is ORD-1 missing?',
            'diagnostics' => [
                'lookup' => [
                    ['column' => 'a', 'operator' => 'eq', 'value' => '1'],
                    ['column' => 'b', 'operator' => 'eq', 'value' => '2'],
                    ['column' => 'c', 'operator' => 'eq', 'value' => '3'],
                    ['column' => 'd', 'operator' => 'eq', 'value' => '4'],
                ],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['diagnostics.lookup']);

        Route::table('/rt-sum-only-excluded', RouterSummarizeOnlyOrdersTable::class)
            ->name('rt.sum_only_excluded')
            ->except(['ai.summarize']);

        $registry = $this->app->make(TableRouteRegistry::class);
        $sumTable = (new RouterSummarizeOnlyOrdersTable)->forRoutePrefix('rt.sum_only_excluded');
        $endpoints = $registry->endpointsFor($sumTable, $sumTable->resolveConfig(), Request::create('/rt-sum-only-excluded'));
        $this->assertNull($endpoints['ai_summarize']);
        $this->assertNull($endpoints['ai_route']);
    }

    public function test_scoped_sub_table_with_intent_routing_enabled_works_under_disabled_parent(): void
    {
        $order = Order::create(['order_number' => 'ORD-SUB-1', 'status' => 'pending', 'amount_cents' => 2500]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-SUB-1', 'qty' => 3]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'query', 'confidence' => 0.95]],
            reason: 'Filter sub-table.',
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['search' => 'SKU-SUB-1'],
            explanation: 'Filtered items.',
        ));

        Route::table('/rt-parent-off', RouterDisabledParentWithSubTable::class)->name('rt.parent_off');

        $this->assertFalse(Route::has('rt.parent_off.ai.route'));
        $this->assertTrue(Route::has('rt.parent_off.scoped.ai.route'));

        $parentRes = $this->getJson('/rt-parent-off')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');
        $detailRes = $this->getJson("/rt-parent-off/row/{$rowKey}/details")->assertOk();
        $subRouteEndpoint = $detailRes->json('sub_tables.items.endpoints.ai_route');

        $this->assertIsString($subRouteEndpoint);
        $this->assertStringContainsString('/scoped/', $subRouteEndpoint);

        $this->postJson($subRouteEndpoint, ['prompt' => 'Show SKU-SUB-1'])
            ->assertOk()
            ->assertJsonPath('route.primary', 'query')
            ->assertJsonPath('proposals.query.patch.search', 'SKU-SUB-1');
    }

    public function test_diagnose_routing_without_explicit_diagnostics_body_defaults_from_route_inputs(): void
    {
        $order = Order::create(['order_number' => 'ORD-DIAG-1', 'status' => 'pending', 'amount_cents' => 2500]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);

        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'diagnose', 'confidence' => 0.95]],
            reason: 'Investigate missing order.',
        ));
        $fake->respondWithDiagnostics([
            'mode' => 'missing_record',
            'lookup' => [
                ['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-DIAG-1'],
            ],
        ]);

        Route::table('/rt-diag-default', RouterRichCapabilitiesOrdersTable::class)->name('rt.diag_default');

        $res = $this->postJson('/rt-diag-default/ai/route', [
            'prompt' => 'Why is ORD-DIAG-1 missing?',
            'state' => ['filters' => ['status' => 'paid']],
            'selected_row_keys' => [(string) $order->id],
        ])
            ->assertOk()
            ->assertJsonPath('route.primary', 'diagnose')
            ->assertJsonPath('route.routed_by', 'driver')
            ->assertJsonPath('partial_failures', []);

        $this->assertNotNull($res->json('proposals.diagnose'));
        $diagReq = $fake->lastDiagnosticRequest();
        $this->assertNotNull($diagReq);
        $this->assertSame('Why is ORD-DIAG-1 missing?', $diagReq->prompt);
        $this->assertTrue($diagReq->hasSelectedRows);
    }

    public function test_route_validates_current_views_elements(): void
    {
        Order::create(['order_number' => 'ORD-CV-1', 'status' => 'pending', 'amount_cents' => 1500]);

        $fake = Tabula::fakeAi();
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'query', 'confidence' => 0.9]],
        ));
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered.',
        ));

        Route::table('/rt-cv-val', RouterServerOrdersTable::class)->name('rt.cv_val');

        $this->postJson('/rt-cv-val/ai/route', [
            'prompt' => 'Show pending orders',
            'current_views' => [
                ['group' => 'Operations'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['current_views.0.id', 'current_views.0.name']);

        $this->postJson('/rt-cv-val/ai/route', [
            'prompt' => 'Show pending orders',
            'current_views' => [
                ['id' => str_repeat('a', 129), 'name' => str_repeat('b', 121), 'group' => str_repeat('c', 81)],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'current_views.0.id',
            'current_views.0.name',
            'current_views.0.group',
        ]);

        $this->postJson('/rt-cv-val/ai/route', [
            'prompt' => 'Show pending orders',
            'current_views' => [
                ['id' => 'view_1', 'name' => 'Pending Orders', 'group' => null],
            ],
        ])->assertOk();
    }
}

final class RouterDisabledOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowConditionalFormatting(true)
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->conditionalFormatting(true)
                    ->intentRouting(false),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->inCents(true)->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            NumberRangeFilter::make('amount_cents')->multiplier(100),
        ];
    }
}

final class RouterServerOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowConditionalFormatting(true)
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->conditionalFormatting(true)
                    ->intentRouting(true, maxCapabilities: 2)
                    ->twoStageSchemas(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->inCents(true)->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            NumberRangeFilter::make('amount_cents')->multiplier(100),
        ];
    }
}

final class RouterClientOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowConditionalFormatting(true)
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->conditionalFormatting(true)
                    ->intentRouting(true, maxCapabilities: 2)
                    ->twoStageSchemas(false),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->inCents(true)->sortable(),
        ];
    }
}

final class RouterUnauthorizedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('fake')
                ->query(true)
                ->intentRouting(true)
                ->authorizeIntentRouting(false),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
        ];
    }
}

final class RouterMaxOneServerOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowConditionalFormatting(true)
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->conditionalFormatting(true)
                    ->intentRouting(true, maxCapabilities: 1)
                    ->twoStageSchemas(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class RouterDailyLimitOneOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('fake')
                ->query(true)
                ->dailyLimit(1)
                ->intentRouting(true)
                ->twoStageSchemas(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class RouterRichCapabilitiesOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $chain = FakeApprovalChain::make('rich_chain')
            ->stages([FakeApprovalStage::make('review', 'Review')->authorize(static fn (): bool => true)]);

        $config
            ->allowConditionalFormatting(true)
            ->allowBatchCellEditing(true)
            ->allowSavedViews(true)
            ->formulaColumns(static function (FormulaColumnsConfig $formulas): void {
                $formulas->authorizeManage(true);
            })
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->conditionalFormatting(true)
                    ->actions(true)
                    ->batchEdits(true)
                    ->formulaColumns(true)
                    ->savedViews(true)
                    ->quickCreate(true)
                    ->summarize(true)
                    ->outlierInvestigation(true)
                    ->approvalTriage(true, $chain)
                    ->diagnostics(true)
                    ->whatIfSimulation(true)
                    ->intentRouting(true, maxCapabilities: 2)
                    ->twoStageSchemas(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->inCents(true)->sortable(),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('approve_order', 'Approve')->aiCallable(),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([
            QuickCreateField::text('order_number', 'Order #')->required(),
        ]);
    }
}

final class RouterSavedViewsDatabaseTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->preferenceDriver('database')
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->savedViews(true)
                    ->intentRouting(true)
                    ->twoStageSchemas(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class RouterSavedViewsDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(false)
            ->ai(
                AiConfig::make()
                    ->driver('fake')
                    ->query(true)
                    ->savedViews(true)
                    ->intentRouting(true)
                    ->twoStageSchemas(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class RouterSummarizeOnlyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('fake')
                ->query(false)
                ->summarize(true)
                ->intentRouting(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
        ];
    }
}

final class RouterDisabledParentWithSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('fake')
                ->query(true)
                ->intentRouting(false),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
        ];
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', RouterEnabledSubItemsTable::class);
        });
    }
}

final class RouterEnabledSubItemsTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['sku']);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('fake')
                ->query(true)
                ->intentRouting(true)
                ->twoStageSchemas(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable()->sortable(),
        ];
    }
}
