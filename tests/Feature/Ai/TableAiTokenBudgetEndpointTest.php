<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TableAiService;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Events\TableAiBudgetExceeded;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Events\TableAiTokenBudgetThresholdReached;
use Tabula\Events\TableAiTokenUsageRecorded;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Filters\SelectFilter;
use Tabula\Http\Controllers\TableAiController;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiTokenBudgetEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        Tabula::clearTenantResolver();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Tabula::clearTenantResolver();

        parent::tearDown();
    }

    public function test_disabled_by_default_executes_zero_budget_store_calls_and_leaves_200_payload_unchanged(): void
    {
        Order::create(['order_number' => 'ORD-100', 'status' => 'paid', 'amount_cents' => 2000]);
        Route::table('/budget-disabled', BudgetInheritedOrdersTable::class)->name('budget.disabled');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid orders.',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150],
        ])->respondWithSummary([
            'headline' => '1 paid order',
            'bullets' => ['Total $20.00.'],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 40, 'total_tokens' => 160],
        ]);

        $budgetStore = Tabula::fakeAiTokenBudgetStore();
        Event::fake([
            TableAiTokenUsageRecorded::class,
            TableAiBudgetExceeded::class,
            TableAiTokenBudgetThresholdReached::class,
        ]);

        $queryRes = $this->postJson('/budget-disabled/ai/query', ['prompt' => 'paid orders'])->assertOk();
        $summaryRes = $this->postJson('/budget-disabled/ai/summarize', ['state' => []])->assertOk();

        // 200 OK payloads remain strictly byte-for-byte compatible (no token/budget keys leaked).
        $this->assertArrayNotHasKey('usage', $queryRes->json());
        $this->assertArrayNotHasKey('token_usage', $queryRes->json());
        $this->assertArrayNotHasKey('budget', $queryRes->json());
        $this->assertArrayNotHasKey('usage', $summaryRes->json());
        $this->assertArrayNotHasKey('budget', $summaryRes->json());

        $this->assertSame([], $budgetStore->recordedReconciliations());
        $this->assertSame(0, $budgetStore->activeReservationsCount());

        Event::assertNotDispatched(TableAiTokenUsageRecorded::class);
        Event::assertNotDispatched(TableAiBudgetExceeded::class);
        Event::assertNotDispatched(TableAiTokenBudgetThresholdReached::class);
    }

    public function test_global_opt_in_per_table_opt_out_and_dynamic_plan_closure_resolution(): void
    {
        Order::create(['order_number' => 'ORD-200', 'status' => 'paid', 'amount_cents' => 3000]);
        Route::table('/budget-global-inherited', BudgetInheritedOrdersTable::class)->name('budget.global_inherited');
        Route::table('/budget-opt-out', BudgetOptOutOrdersTable::class)->name('budget.opt_out');
        Route::table('/budget-closure', BudgetPlanClosureOrdersTable::class)->name('budget.closure');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid orders.',
            'usage' => ['input_tokens' => 300, 'output_tokens' => 100, 'total_tokens' => 400],
        ]);
        $budgetStore = Tabula::fakeAiTokenBudgetStore();

        config()->set('tabula.ai.token_budgets.enabled', true);
        config()->set('tabula.ai.token_budgets.limits.user_daily', 500);
        config()->set('tabula.ai.token_budgets.min_reserve_tokens', 50);

        $starterUser = new GenericUser(['id' => 10, 'tenant_id' => 't-1', 'plan' => 'starter']);
        $enterpriseUser = new GenericUser(['id' => 11, 'tenant_id' => 't-2', 'plan' => 'enterprise']);

        // Global enabled applies to inherited table (first call uses 400/500, second blocks 429).
        $this->actingAs($starterUser)->postJson('/budget-global-inherited/ai/query', ['prompt' => 'first'])->assertOk();
        $this->actingAs($starterUser)->postJson('/budget-global-inherited/ai/query', ['prompt' => 'second'])->assertStatus(429)
            ->assertJsonPath('code', 'ai_token_budget_exceeded')
            ->assertJsonPath('scope', 'user_daily');

        // Opt-out table bypasses global budget even for the exhausted user.
        $this->actingAs($starterUser)->postJson('/budget-opt-out/ai/query', ['prompt' => 'bypass'])->assertOk();
        $this->assertCount(1, $budgetStore->recordedReconciliations());

        // Dynamic closure resolves distinct limits per plan tier.
        $this->actingAs($starterUser)->postJson('/budget-closure/ai/query', ['prompt' => 'starter blocked'])
            ->assertStatus(429)
            ->assertJsonPath('scope', 'user_daily');
        $this->actingAs($enterpriseUser)->postJson('/budget-closure/ai/query', ['prompt' => 'enterprise allowed'])
            ->assertOk();

        // Metering-only mode: enabled with null limits tracks usage without blocking.
        config()->set('tabula.ai.token_budgets.limits', [
            'user_daily' => null,
            'user_monthly' => null,
            'tenant_daily' => null,
            'tenant_monthly' => null,
        ]);
        $this->actingAs($starterUser)->postJson('/budget-global-inherited/ai/query', ['prompt' => 'metering only'])
            ->assertOk();
        $this->assertCount(3, $budgetStore->recordedReconciliations());
    }

    public function test_preflight_enforcement_privacy_cache_hit_fairness_and_threshold_events(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T15:16:20Z'));

        Order::create(['order_number' => 'ORD-300', 'status' => 'paid', 'amount_cents' => 5000]);
        Route::table('/budget-strict', BudgetStrictOrdersTable::class)->name('budget.strict');

        $fake = Tabula::fakeAi();
        $budgetStore = Tabula::fakeAiTokenBudgetStore();

        Event::fake([
            TableAiTokenUsageRecorded::class,
            TableAiBudgetExceeded::class,
            TableAiTokenBudgetThresholdReached::class,
            TableAiQueryExecuted::class,
        ]);

        $actor = new GenericUser(['id' => 21, 'tenant_id' => 'secret-tenant-xyz']);

        // 1. First query uses 1250/1500 user_daily (83.33%) -> crosses 80% threshold once.
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid.',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 250, 'total_tokens' => 1250],
            'model' => 'fake-pro',
        ]);

        $this->actingAs($actor)->postJson('/budget-strict/ai/query', ['prompt' => 'paid orders'])->assertOk();
        $this->assertSame(0, $budgetStore->activeReservationsCount());

        Event::assertDispatched(TableAiTokenUsageRecorded::class, static fn (TableAiTokenUsageRecorded $e): bool => $e->capability === 'query'
            && $e->billableTokens === 1250
            && $e->tenantId === 'secret-tenant-xyz'
            && $e->actorId === 'user:21');
        Event::assertDispatchedTimes(TableAiTokenBudgetThresholdReached::class, 1);

        // 2. Identical prompt hits AI cache -> consumes 0 tokens and fires NO usage/threshold events.
        $cachedRes = $this->actingAs($actor)->postJson('/budget-strict/ai/query', ['prompt' => 'paid orders'])->assertOk();
        $this->assertTrue((bool) $cachedRes->json('cached'));
        $this->assertCount(1, $fake->recordedQueries());
        Event::assertDispatchedTimes(TableAiTokenUsageRecorded::class, 1);

        // 3. Second distinct prompt uses 150 tokens -> 1400/1500 (93.33%): threshold must NOT re-fire!
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150],
        ]);
        $this->actingAs($actor)->postJson('/budget-strict/ai/query', ['prompt' => 'pending orders'])->assertOk();
        Event::assertDispatchedTimes(TableAiTokenBudgetThresholdReached::class, 1);

        // 4. Third distinct prompt requires > 100 estimated reserve -> 1400 + >100 > 1500 -> blocked pre-flight (429)!
        $blocked = $this->actingAs($actor)->postJson('/budget-strict/ai/query', ['prompt' => 'all large orders']);
        $blocked->assertStatus(429)
            ->assertJsonPath('code', 'ai_token_budget_exceeded')
            ->assertJsonPath('reason', 'token_budget_exceeded')
            ->assertJsonPath('scope', 'user_daily')
            ->assertJsonPath('reset_at', '2026-12-10T00:00:00Z');

        $expectedRetryAfter = CarbonImmutable::parse('2026-12-10T00:00:00Z')->getTimestamp() - CarbonImmutable::now('UTC')->getTimestamp();
        $this->assertSame($expectedRetryAfter, $blocked->json('retry_after'));
        $this->assertSame((string) $expectedRetryAfter, $blocked->headers->get('Retry-After'));

        // Driver was NOT invoked on pre-flight rejection.
        $this->assertCount(2, $fake->recordedQueries());

        // Privacy check: 429 JSON never leaks tenant_id, actor_id, exact usage, or limit numbers.
        $rawBody = (string) $blocked->getContent();
        $this->assertStringNotContainsString('secret-tenant-xyz', $rawBody);
        $this->assertStringNotContainsString('user:21', $rawBody);
        $this->assertStringNotContainsString('1400', $rawBody);
        $this->assertStringNotContainsString('1500', $rawBody);

        // Cached query continues working even while budget is exhausted!
        $this->actingAs($actor)->postJson('/budget-strict/ai/query', ['prompt' => 'paid orders'])
            ->assertOk()
            ->assertJsonPath('cached', true);

        Event::assertDispatched(TableAiBudgetExceeded::class, static fn (TableAiBudgetExceeded $e): bool => $e->scope === AiTokenBudgetScope::UserDaily
            && $e->usedTokens === 1400
            && $e->limitTokens === 1500);
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->status === 'budget_exceeded'
            && $e->usage === null);

        // 5. Advancing past midnight UTC opens a new window and allows threshold to fire once again.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10T00:01:00Z'));
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid new day.',
            'usage' => ['input_tokens' => 1100, 'output_tokens' => 150, 'total_tokens' => 1250],
        ]);
        $this->actingAs($actor)->postJson('/budget-strict/ai/query', ['prompt' => 'new day query'])->assertOk();
        Event::assertDispatchedTimes(TableAiTokenBudgetThresholdReached::class, 2);
    }

    public function test_driver_error_releases_reservation_empty_proposal_bills_and_null_usage_uses_fallback(): void
    {
        Order::create(['order_number' => 'ORD-400', 'status' => 'paid', 'amount_cents' => 4000]);
        Route::table('/budget-strict-errors', BudgetStrictOrdersTable::class)->name('budget.strict_errors');

        $fake = Tabula::fakeAi();
        $budgetStore = Tabula::fakeAiTokenBudgetStore();
        $actor = new GenericUser(['id' => 31, 'tenant_id' => 't-err']);

        Event::fake([TableAiTokenUsageRecorded::class, TableAiQueryExecuted::class]);

        // 1. Upstream transport error -> reservation released, 0 billed.
        $fake->failWith(new RuntimeException('Upstream 502'));
        $this->actingAs($actor)->postJson('/budget-strict-errors/ai/query', ['prompt' => 'will fail 502'])->assertStatus(502);
        $this->assertSame(0, $budgetStore->activeReservationsCount());
        $this->assertSame([], $budgetStore->recordedReconciliations());

        // 2. Upstream rate limit 429 -> reservation released, 0 billed.
        $fake->failWith(AiRateLimitException::exceeded(30, 'fake'));
        $this->actingAs($actor)->postJson('/budget-strict-errors/ai/query', ['prompt' => 'will fail 429'])->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited');
        $this->assertSame(0, $budgetStore->activeReservationsCount());
        $this->assertSame([], $budgetStore->recordedReconciliations());

        // 3. Valid driver response later rejected by AiQueryProposalValidator as ai_proposal_empty STILL bills tokens!
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['nonexistent_col' => 'x']],
            'explanation' => 'Hallucinated filter.',
            'usage' => ['input_tokens' => 120, 'output_tokens' => 30, 'total_tokens' => 150],
        ]);
        $this->actingAs($actor)->postJson('/budget-strict-errors/ai/query', ['prompt' => 'empty proposal'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty');

        $this->assertCount(1, $budgetStore->recordedReconciliations());
        $this->assertSame(150, $budgetStore->recordedReconciliations()[0]['billable_tokens']);
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->status === 'empty'
            && $e->usage?->totalTokens === 150);

        // 4. Custom driver returning usage: null triggers AiTokenEstimator fallback (estimated: true).
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid without usage.',
        ]);
        $this->actingAs($actor)->postJson('/budget-strict-errors/ai/query', ['prompt' => 'missing usage'])->assertOk();
        $this->assertCount(2, $budgetStore->recordedReconciliations());
        $second = $budgetStore->recordedReconciliations()[1];
        $this->assertTrue($second['usage']->estimated);
        $this->assertGreaterThan(0, $second['billable_tokens']);
    }

    public function test_summarize_uncached_fast_fail_skips_aggregate_sql_and_import_assist_meters_tokens(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:00:00Z'));

        Order::create(['order_number' => 'ORD-500', 'status' => 'paid', 'amount_cents' => 8000]);
        Route::table('/budget-full', BudgetFullCapabilitiesOrdersTable::class)->name('budget.full');

        Storage::fake('local');
        $actor = new GenericUser(['id' => 41, 'tenant_id' => 't-full']);
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "Ord Num\nORD-1\n");
        $preview = $this->actingAs($actor)->postJson('/budget-full/import/preview', ['file' => $csv])->assertOk();
        $importToken = (string) $preview->json('import_token');

        $fake = Tabula::fakeAi();
        $budgetStore = Tabula::fakeAiTokenBudgetStore();

        $fake->respondWithImportAssist([
            'suggestions' => [['column_key' => 'order_number', 'suggested_header' => 'Ord Num', 'confidence' => 0.99, 'reason' => 'Exact']],
            'usage' => ['input_tokens' => 400, 'output_tokens' => 100, 'total_tokens' => 500],
        ])->respondWithSummary([
            'headline' => 'Summary',
            'bullets' => ['1 order.'],
            'usage' => ['input_tokens' => 400, 'output_tokens' => 100, 'total_tokens' => 500],
        ]);

        // 500 via import_assist + 500 via summarize = 1000/1000 user_daily.
        $this->actingAs($actor)->postJson('/budget-full/ai/import-assist', ['import_token' => $importToken])->assertOk();
        $this->actingAs($actor)->postJson('/budget-full/ai/summarize', ['state' => []])->assertOk();
        $this->assertCount(2, $budgetStore->recordedReconciliations());

        // Cached summarize call consumes 0 tokens even at 0 remaining budget.
        Route::table('/budget-full-cached', BudgetFullCachedOrdersTable::class)->name('budget.full_cached');
        $fake->respondWithSummary([
            'headline' => 'Cached summary',
            'bullets' => ['1 order.'],
            'usage' => ['input_tokens' => 400, 'output_tokens' => 100, 'total_tokens' => 500],
        ]);
        $cachedActor = new GenericUser(['id' => 42, 'tenant_id' => 't-full']);
        $this->actingAs($cachedActor)->postJson('/budget-full-cached/ai/summarize', ['state' => []])->assertOk();
        // Now 500/500 used on user_daily for cachedActor; repeating same summary hits cache (0 tokens).
        $repeatSummary = $this->actingAs($cachedActor)->postJson('/budget-full-cached/ai/summarize', ['state' => []])->assertOk();
        $this->assertTrue((bool) $repeatSummary->json('cached'));
        $this->assertCount(3, $budgetStore->recordedReconciliations());

        // Next summarize call with cacheTtl === 0 must fail fast with 0 SQL aggregate queries!
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($actor)->postJson('/budget-full/ai/summarize', ['state' => []])
            ->assertStatus(429)
            ->assertJsonPath('code', 'ai_token_budget_exceeded')
            ->assertJsonPath('scope', 'user_daily');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_multi_tenant_isolation_missing_tenant_fail_closed_embed_isolation_and_octane_safety(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:00:00Z'));

        Order::create(['order_number' => 'ORD-600', 'status' => 'paid', 'amount_cents' => 1200]);
        Route::table('/budget-tenant', BudgetTenantScopedOrdersTable::class)->name('budget.tenant');
        Route::table('/budget-tenant-skip', BudgetTenantSkipOrdersTable::class)->name('budget.tenant_skip');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid.',
            'usage' => ['input_tokens' => 450, 'output_tokens' => 50, 'total_tokens' => 500],
        ]);
        Tabula::fakeAiTokenBudgetStore();

        $userInTenantA = new GenericUser(['id' => 99, 'tenant_id' => 'tenant-alpha']);
        $otherInTenantA = new GenericUser(['id' => 100, 'tenant_id' => 'tenant-alpha']);
        $sameUserInTenantB = new GenericUser(['id' => 99, 'tenant_id' => 'tenant-beta']);
        $noTenantUser = new GenericUser(['id' => 99, 'tenant_id' => null]);

        // User 99 in Tenant Alpha exhausts Tenant Alpha's 500 tenant_daily cap.
        $this->actingAs($userInTenantA)->postJson('/budget-tenant/ai/query', ['prompt' => 'alpha 1'])->assertOk();
        $this->actingAs($otherInTenantA)->postJson('/budget-tenant/ai/query', ['prompt' => 'alpha 2'])
            ->assertStatus(429)
            ->assertJsonPath('scope', 'tenant_daily');

        // Same user_id 99 in Tenant Beta has isolated user and tenant budgets (Octane single-instance test).
        $this->actingAs($sameUserInTenantB)->postJson('/budget-tenant/ai/query', ['prompt' => 'beta 1'])->assertOk();

        // Missing tenant with default missing_tenant_behavior = 'reject' fails closed with 403 and logs warning.
        Log::spy();
        $this->actingAs($noTenantUser)->postJson('/budget-tenant/ai/query', ['prompt' => 'no tenant'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');
        Log::shouldHaveReceived('warning')->once();

        // Missing tenant with missing_tenant_behavior = 'skip' enforces user limits only.
        $this->actingAs($noTenantUser)->postJson('/budget-tenant-skip/ai/query', ['prompt' => 'skip tenant'])->assertOk();

        // Public embed isolation: embed-flagged request returns 404 before calling AI driver or budget store.
        $driverCallsBefore = count($fake->recordedQueries());
        $embedReq = Request::create('/budget-tenant/ai/query', 'POST', ['prompt' => 'embed attack']);
        $embedReq->attributes->set('tabula.embed', true);
        $embedReq->setUserResolver(static fn (): GenericUser => $sameUserInTenantB);
        $embedRes = $this->app->make(TableAiController::class)
            ->handleQueryForTable(new BudgetTenantScopedOrdersTable, $embedReq);
        $this->assertSame(404, $embedRes->getStatusCode());
        $this->assertSame($driverCallsBefore, count($fake->recordedQueries()));

        // Extension endpoint helper executeMeteredDriverCall() works on same TableAiService singleton.
        $service = $this->app->make(TableAiService::class);
        $extReq = Request::create('/budget-tenant/ai/custom', 'POST');
        $extReq->setUserResolver(static fn (): GenericUser => $sameUserInTenantB);
        $result = $service->executeMeteredDriverCall(
            table: new BudgetTenantScopedOrdersTable,
            aiConfig: AiConfig::make()->tokenBudget(AiTokenBudgetConfig::make()->userDaily(2000)),
            request: $extReq,
            capability: 'custom_ext',
            driverName: 'fake',
            actorId: 'user:99',
            promptHash: hash('sha256', 'ext'),
            startHrTime: hrtime(true),
            requestPayload: ['x' => 'y'],
            driverCall: static fn (): object => (object) ['usage' => new AiTokenUsage(10, 20, 30), 'model' => 'fake-m'],
        );
        $this->assertSame(30, $result['usage']?->totalTokens);
    }

    public function test_database_store_weighted_gemini_e2e_and_tabula_prune(): void
    {
        Schema::dropIfExists('tabula_ai_token_usage');
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_ai_token_usage_table.php.stub';
        $migration->up();

        Order::create(['order_number' => 'ORD-700', 'status' => 'paid', 'amount_cents' => 9000]);
        Route::table('/budget-gemini-db', BudgetWeightedGeminiOrdersTable::class)->name('budget.gemini_db');

        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'secret-db-gemini-key');
        config()->set('tabula.ai.token_budgets.store', 'database');
        config()->set('tabula.ai.token_budgets.stores.database.retention_days', 30);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'explanation' => 'Paid orders.',
                            'confidence' => 0.95,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                // Non-cached input = 200 - 100 = 100 (1x = 100)
                // Cached input     = 100 (0.25x = 25)
                // Output           = 50 (4x = 200)
                // Thought          = 25 (4x = 100)
                // Billable total   = 425
                'usageMetadata' => [
                    'promptTokenCount' => 200,
                    'candidatesTokenCount' => 50,
                    'thoughtsTokenCount' => 25,
                    'cachedContentTokenCount' => 100,
                    'totalTokenCount' => 275,
                ],
            ], 200),
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        $actor = new GenericUser(['id' => 701, 'tenant_id' => 'org-db']);

        $this->actingAs($actor)->postJson('/budget-gemini-db/ai/query', ['prompt' => 'paid orders'])->assertOk();

        $rows = DB::table('tabula_ai_token_usage')->get();
        $this->assertCount(4, $rows); // user_daily, user_monthly, tenant_daily, tenant_monthly

        $userDailyRow = $rows->firstWhere('window_type', 'daily');
        $this->assertNotNull($userDailyRow);
        $this->assertSame(425, (int) $userDailyRow->billable_tokens);
        $this->assertSame(200, (int) $userDailyRow->prompt_tokens);
        $this->assertSame(50, (int) $userDailyRow->completion_tokens);
        $this->assertSame(275, (int) $userDailyRow->total_tokens);
        $this->assertSame(25, (int) $userDailyRow->thought_tokens);
        $this->assertSame(100, (int) $userDailyRow->cached_tokens);
        $this->assertSame(1, (int) $userDailyRow->request_count);
        $this->assertSame(0, (int) $userDailyRow->reserved_tokens);
        $this->assertNull($userDailyRow->active_reservations);

        // Insert an expired row older than retention_days and verify tabula:prune cleans only it.
        DB::table('tabula_ai_token_usage')->insert([
            'id' => '01OLDROW000000000000000001',
            'scope_type' => 'user',
            'subject_key' => 'old-subject',
            'tenant_id' => 'org-db',
            'actor_id' => 'user:701',
            'window_type' => 'daily',
            'window_key' => '2026-10-01',
            'window_resets_at' => '2026-10-02 00:00:00',
            'billable_tokens' => 100,
            'reserved_tokens' => 0,
            'prompt_tokens' => 50,
            'completion_tokens' => 50,
            'total_tokens' => 100,
            'thought_tokens' => 0,
            'cached_tokens' => 0,
            'request_count' => 1,
            'created_at' => '2026-10-01 12:00:00',
            'updated_at' => '2026-10-01 12:00:00',
        ]);

        $this->artisan('tabula:prune')->assertSuccessful();
        $this->assertSame(0, DB::table('tabula_ai_token_usage')->where('id', '01OLDROW000000000000000001')->count());
        $this->assertSame(4, DB::table('tabula_ai_token_usage')->count());
    }
}

final class BudgetInheritedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->summarize(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->summarize([Sum::make(), Count::make()]),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending'])];
    }
}

final class BudgetOptOutOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->tokenBudget(false));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class BudgetPlanClosureOrdersTable extends AbstractTable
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
                ->tokenBudget(static fn (Request $request): AiTokenBudgetConfig => ($request->user()?->plan ?? 'starter') === 'enterprise'
                    ? AiTokenBudgetConfig::make()->userDaily(50_000)->reserveEstimatedTokens(true, 50)
                    : AiTokenBudgetConfig::make()->userDaily(500)->reserveEstimatedTokens(true, 50)),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class BudgetStrictOrdersTable extends AbstractTable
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
                ->cacheTtlSeconds(300)
                ->tokenBudget(
                    AiTokenBudgetConfig::make()
                        ->userDaily(1500)
                        ->userMonthly(10_000)
                        ->warningThreshold(80)
                        ->reserveEstimatedTokens(true, 100),
                )
                ->tenantResolver(static fn (Request $request): ?string => $request->user()?->tenant_id),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending'])];
    }
}

final class BudgetFullCapabilitiesOrdersTable extends AbstractTable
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
                ->summarize(true)
                ->importAssist(true)
                ->summaryCacheTtlSeconds(0)
                ->tokenBudget(
                    AiTokenBudgetConfig::make()
                        ->userDaily(1000)
                        ->reserveEstimatedTokens(true, 50),
                )
                ->tenantResolver(static fn (Request $request): ?string => $request->user()?->tenant_id),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->summarize([Sum::make(), Count::make()]),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([ImportColumn::make('order_number')]);
    }
}

final class BudgetFullCachedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->summarize(true)
                ->summaryCacheTtlSeconds(300)
                ->tokenBudget(
                    AiTokenBudgetConfig::make()
                        ->userDaily(500)
                        ->reserveEstimatedTokens(true, 50),
                )
                ->tenantResolver(static fn (Request $request): ?string => $request->user()?->tenant_id),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->summarize([Sum::make(), Count::make()]),
        ];
    }
}

final class BudgetTenantScopedOrdersTable extends AbstractTable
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
                ->tokenBudget(
                    AiTokenBudgetConfig::make()
                        ->userDaily(1000)
                        ->tenantDaily(500)
                        ->reserveEstimatedTokens(true, 50)
                        ->missingTenantBehavior('reject'),
                )
                ->tenantResolver(static fn (Request $request): ?string => $request->user()?->tenant_id),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class BudgetTenantSkipOrdersTable extends AbstractTable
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
                ->tokenBudget(
                    AiTokenBudgetConfig::make()
                        ->userDaily(1000)
                        ->tenantDaily(500)
                        ->reserveEstimatedTokens(true, 50)
                        ->missingTenantBehavior('skip'),
                )
                ->tenantResolver(static fn (Request $request): ?string => $request->user()?->tenant_id),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class BudgetWeightedGeminiOrdersTable extends AbstractTable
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
                ->tokenBudget(
                    AiTokenBudgetConfig::make()
                        ->userDaily(10_000)
                        ->userMonthly(100_000)
                        ->tenantDaily(50_000)
                        ->tenantMonthly(500_000)
                        ->weighted(input: 1.0, output: 4.0, thought: 4.0, cached: 0.25)
                        ->reserveEstimatedTokens(true, 50),
                )
                ->tenantResolver(static fn (Request $request): ?string => $request->user()?->tenant_id),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}
