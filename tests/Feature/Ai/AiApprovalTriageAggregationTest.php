<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use ArrayObject;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\PostgresBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\TableAiDriver;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalAction;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalChain;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalFilter;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalManager;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalRequestData;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStage;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalSupport;
use Tabula\Tests\Fixtures\Approvals\FakeCustomApprovalStore;
use Tabula\Tests\Fixtures\Approvals\FakeDatabaseApprovalStore;
use Tabula\Tests\Fixtures\Approvals\FakeDelegationResolution;
use Tabula\Tests\Fixtures\Approvals\FakeMakerCheckerGuard;
use Tabula\Tests\Fixtures\Approvals\FakeMakerCheckerResult;
use Tabula\Tests\Fixtures\Approvals\FakePendingApprovalTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiApprovalTriageAggregationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'));
        TestSchema::migrate();
        FakeApprovalSupport::migrateApprovalTables();
        FakeApprovalSupport::addJsonApprovalColumnToOrders();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        AggregationTestFixtures::reset();
    }

    protected function tearDown(): void
    {
        config([
            'tabula.approvals.drivers.database.connection' => null,
            'tabula.approvals.scope_resolver' => null,
        ]);
        config(['database.default' => 'testing']);
        CarbonImmutable::setTestNow();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        AggregationTestFixtures::reset();

        parent::tearDown();
    }

    public function test_enforces_maker_checker_delegation_quorum_stage_and_authorize_many_rules(): void
    {
        $actor = new GenericUser(['id' => 100]);
        $now = CarbonImmutable::now('UTC');

        // 1. Two rows created by actor (customer_id = 100) -> blocked by maker-checker (one break-glass eligible).
        $makerBlocked1 = Order::create(['customer_id' => 100, 'order_number' => 'MC-1', 'status' => 'pending', 'amount_cents' => 200000, 'currency' => 'USD']);
        $makerBlockedBreakGlass = Order::create(['customer_id' => 100, 'is_priority' => true, 'order_number' => 'MC-BG', 'status' => 'pending', 'amount_cents' => 300000, 'currency' => 'USD']);

        // 2. Delegated from Manager X: one created by someone else (actionable+delegated), one created by actor (maker-blocked!).
        $delegatedActionable = Order::create(['customer_id' => 999, 'order_number' => 'DEL-OK', 'status' => 'pending', 'amount_cents' => 1500000, 'currency' => 'USD']);
        $delegatedMakerBlocked = Order::create(['customer_id' => 100, 'order_number' => 'DEL-MC', 'status' => 'pending', 'amount_cents' => 400000, 'currency' => 'USD']);

        // 3. Quorum already voted by actor in current submission/stage attempt -> excluded from pending_my_approval.
        $alreadyVoted = Order::create(['customer_id' => 201, 'order_number' => 'QRM-VOTED', 'status' => 'pending', 'amount_cents' => 600000, 'currency' => 'USD']);

        // 4. Previously voted in stage_attempt=1, now stage_attempt=2 (re-opened/resubmitted) -> actionable!
        $resubmitted = Order::create(['customer_id' => 202, 'order_number' => 'QRM-RESUB', 'status' => 'pending', 'amount_cents' => 1200000, 'currency' => 'EUR']);

        // 5. Waiting in another stage (vp) where actor is NOT authorized -> other_stage_pending_count.
        $otherStage = Order::create(['customer_id' => 203, 'order_number' => 'VP-OTHER', 'status' => 'pending', 'amount_cents' => 800000, 'currency' => 'USD']);

        // 6. Unauthorized by table::authorizeMany() -> completely hidden (existence oracle suppression).
        $forbiddenRow = Order::create(['customer_id' => 204, 'order_number' => 'FORBIDDEN-ROW', 'status' => 'pending', 'amount_cents' => 990000, 'currency' => 'USD']);

        $chain = FakeApprovalChain::make('controls_chain')
            ->makerChecker(new FakeMakerCheckerGuard(static function ($req, $model): FakeMakerCheckerResult {
                $blocked = (int) $model->customer_id === 100;

                return new FakeMakerCheckerResult(
                    allowed: ! $blocked,
                    canBreakGlass: $blocked && (bool) $model->is_priority,
                );
            }))
            ->delegateResolver(static function ($req, $model, $stage): ?FakeDelegationResolution {
                if (in_array($model->order_number, ['DEL-OK', 'DEL-MC'], true)) {
                    return new FakeDelegationResolution(delegatedFromId: '888');
                }

                return null;
            })
            ->stages([
                FakeApprovalStage::make('finance', 'Finance Review')
                    ->minApprovals(2)
                    ->authorize(static fn ($req, $model, $delegation): bool => $model->order_number !== 'DEL-OK' && $model->order_number !== 'DEL-MC' ? true : $delegation !== null),
                FakeApprovalStage::make('vp', 'VP Sign-Off')
                    ->authorize(static fn (): bool => false),
            ]);

        AggregationTestFixtures::$chain = $chain;
        AggregationTestFixtures::$forbiddenOrderNumbers = ['FORBIDDEN-ROW'];

        FakeApprovalSupport::seedPendingDbRequest($makerBlocked1, 'controls_chain', 'finance');
        FakeApprovalSupport::seedPendingDbRequest($makerBlockedBreakGlass, 'controls_chain', 'finance');
        FakeApprovalSupport::seedPendingDbRequest($delegatedActionable, 'controls_chain', 'finance', [
            'stage_due_at' => $now->subHours(10)->toDateTimeString(),
            'stage_started_at' => $now->subHours(34)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedPendingDbRequest($delegatedMakerBlocked, 'controls_chain', 'finance');

        $votedReqId = FakeApprovalSupport::seedPendingDbRequest($alreadyVoted, 'controls_chain', 'finance', [
            'quorum_current' => 1,
            'quorum_required' => 2,
        ]);
        FakeApprovalSupport::seedApprovalStep($votedReqId, 'finance', GenericUser::class, '100', 'approve', [
            'submission_attempt' => 1,
            'stage_attempt' => 1,
        ]);

        $resubReqId = FakeApprovalSupport::seedPendingDbRequest($resubmitted, 'controls_chain', 'finance', [
            'submission_attempt' => 1,
            'stage_attempt' => 2,
            'quorum_current' => 1,
            'quorum_required' => 2,
            'stage_due_at' => $now->addHours(12)->toDateTimeString(),
            'stage_started_at' => $now->subHours(12)->toDateTimeString(),
        ]);
        // Vote on old stage_attempt=1 must NOT block stage_attempt=2!
        FakeApprovalSupport::seedApprovalStep($resubReqId, 'finance', GenericUser::class, '100', 'approve', [
            'submission_attempt' => 1,
            'stage_attempt' => 1,
        ]);

        FakeApprovalSupport::seedPendingDbRequest($otherStage, 'controls_chain', 'vp');
        FakeApprovalSupport::seedPendingDbRequest($forbiddenRow, 'controls_chain', 'finance');

        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        Route::table('/agg-controls', AggregationTestTable::class)->name('agg.controls');

        $res = $this->actingAs($actor)->postJson('/agg-controls/ai/approval-triage', [
            'prompt' => 'Show overdue items over $10k',
            'state' => [],
        ])->assertOk();

        // Actionable = DEL-OK ($15k USD, overdue 10h) + QRM-RESUB (€12k EUR, due soon 12h, quorum 1/2) => 2 total.
        $res->assertJsonPath('metrics.pending_my_approval', 2)
            ->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.due_soon_sla_count', 1)
            ->assertJsonPath('metrics.max_overdue_hours', 10)
            ->assertJsonPath('metrics.oldest_pending_hours', 34)
            ->assertJsonPath('metrics.blocked_by_maker_checker_count', 3)
            ->assertJsonPath('metrics.break_glass_eligible_count', 1)
            ->assertJsonPath('metrics.already_voted_by_actor_count', 1)
            ->assertJsonPath('metrics.delegated_actionable_count', 1)
            ->assertJsonPath('metrics.quorum_in_progress_count', 1)
            ->assertJsonPath('metrics.other_stage_pending_count', 1)
            ->assertJsonPath('metrics.total_pending_visible', 7)
            ->assertJsonPath('metrics.evaluated_pending_rows', 7)
            ->assertJsonPath('metrics.is_truncated', false);

        // Multi-currency separation (USD $15,000, EUR €12,000).
        $currencies = collect($res->json('metrics.amount_totals_by_currency'))->keyBy('currency');
        $this->assertEquals(15000.0, $currencies['USD']['sum']);
        $this->assertSame(1, $currencies['USD']['count']);
        $this->assertSame(1, $currencies['USD']['overdue_count']);
        $this->assertSame(1, $currencies['USD']['high_value_count']);
        $this->assertEquals(10000.0, $currencies['USD']['high_value_threshold']);

        $this->assertEquals(12000.0, $currencies['EUR']['sum']);
        $this->assertSame(1, $currencies['EUR']['count']);
        $this->assertSame(0, $currencies['EUR']['overdue_count']);
        $this->assertSame(1, $currencies['EUR']['high_value_count']);

        // Prompt threshold bucket ("over $10k" -> > 10000 USD -> 1 USD row matching currency hint!).
        $res->assertJsonPath('metrics.prompt_threshold_bucket.operator', 'gt')
            ->assertJsonPath('metrics.prompt_threshold_bucket.currency', 'USD')
            ->assertJsonPath('metrics.prompt_threshold_bucket.actionable_count', 1)
            ->assertJsonPath('metrics.prompt_threshold_bucket.overdue_count', 1)
            ->assertJsonPath('metrics.prompt_threshold_bucket.sum', 15000);

        // Baseline chips include overdue, pending, prompt threshold (with multiplier-scaled min=1000000), and stage!
        $chipsById = collect($res->json('filter_chips'))->keyBy('id');
        $this->assertTrue($chipsById->has('chip_overdue_mine'));
        $this->assertTrue($chipsById->has('chip_pending_mine'));
        $this->assertSame(1000000, $chipsById['chip_prompt_threshold']['patch']['filters']['amount_cents']['min']);
        $this->assertTrue($chipsById->has('chip_stage_finance'));
    }

    public function test_supports_json_column_and_custom_stores_and_truncation_cap(): void
    {
        $actor = new GenericUser(['id' => 110]);
        $now = CarbonImmutable::now('UTC');

        $jsonChain = FakeApprovalChain::make('json_chain')
            ->storeDriver('json_column')
            ->stages([FakeApprovalStage::make('ops', 'Ops')->authorize(static fn (): bool => true)]);

        AggregationTestFixtures::$chain = $jsonChain;

        Order::create([
            'order_number' => 'JS-1',
            'status' => 'pending',
            'amount_cents' => 250000,
            'currency' => 'GBP',
            'approval_state' => json_encode([
                'id' => 'js-req-1',
                'chain_key' => 'json_chain',
                'status' => 'pending',
                'current_stage_key' => 'ops',
                'submission_attempt' => 1,
                'stage_attempt' => 1,
                'stage_due_at' => $now->subHours(5)->toDateTimeString(),
                'steps' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        Order::create([
            'order_number' => 'JS-VOTED',
            'status' => 'pending',
            'amount_cents' => 100000,
            'currency' => 'GBP',
            'approval_state' => json_encode([
                'id' => 'js-req-2',
                'chain_key' => 'json_chain',
                'status' => 'pending',
                'current_stage_key' => 'ops',
                'submission_attempt' => 1,
                'stage_attempt' => 1,
                'steps' => [
                    [
                        'submission_attempt' => 1,
                        'stage_key' => 'ops',
                        'stage_attempt' => 1,
                        'decision' => 'approve',
                        'actor_type' => GenericUser::class,
                        'actor_id' => '110',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        Route::table('/json-triage', AggregationTestTable::class)->name('agg.json');

        $jsonRes = $this->actingAs($actor)->postJson('/json-triage/ai/approval-triage', ['state' => []])->assertOk();
        $jsonRes->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.already_voted_by_actor_count', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.currency', 'GBP')
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 2500);

        // Truncation cap test (min clamp 50 rows).
        AggregationTestFixtures::$maxScanRows = 50;
        for ($i = 0; $i < 55; $i++) {
            Order::create([
                'order_number' => "TRUNC-{$i}",
                'status' => 'pending',
                'amount_cents' => 10000,
                'currency' => 'GBP',
                'approval_state' => json_encode([
                    'id' => "js-trunc-{$i}",
                    'chain_key' => 'json_chain',
                    'status' => 'pending',
                    'current_stage_key' => 'ops',
                ], JSON_THROW_ON_ERROR),
            ]);
        }

        AiApprovalBridge::flushRequestCache();
        $truncRes = $this->actingAs($actor)->postJson('/json-triage/ai/approval-triage', [
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $truncRes->assertJsonPath('metrics.is_truncated', true)
            ->assertJsonPath('metrics.evaluated_pending_rows', 50);

        // Custom ApprovalStore supporting applyPendingFilter + findManyForModels.
        AggregationTestFixtures::$maxScanRows = 2000;
        $customChain = FakeApprovalChain::make('custom_chain')
            ->storeDriver('custom')
            ->stages([FakeApprovalStage::make('ops', 'Ops')->authorize(static fn (): bool => true)]);
        AggregationTestFixtures::$chain = $customChain;
        $customOrder = Order::where('order_number', 'JS-1')->firstOrFail();

        $customManager = new FakeApprovalManager([
            'custom' => new FakeCustomApprovalStore([
                (string) $customOrder->id => new FakeApprovalRequestData(
                    id: 'cust-1',
                    status: 'pending',
                    currentStageKey: 'ops',
                ),
            ]),
        ], 'custom');

        AiApprovalBridge::resetForTesting();
        FakeApprovalSupport::activate($customManager);
        $customRes = $this->actingAs($actor)->postJson('/json-triage/ai/approval-triage', ['state' => []])->assertOk();
        $customRes->assertJsonPath('chain_key', 'custom_chain')
            ->assertJsonPath('metrics.pending_my_approval', 1);
    }

    public function test_caching_snapshot_invalidation_force_refresh_daily_quota_and_audit_event(): void
    {
        Event::fake([TableAiQueryExecuted::class]);

        $actor = new GenericUser(['id' => 120]);
        $order = Order::create(['order_number' => 'CACHE-1', 'status' => 'pending', 'amount_cents' => 50000, 'currency' => 'USD']);

        AggregationTestFixtures::$chain = FakeApprovalChain::make('cache_chain')
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);
        AggregationTestFixtures::$dailyLimit = 2;

        $reqId = FakeApprovalSupport::seedPendingDbRequest($order, 'cache_chain', 'finance');
        FakeApprovalSupport::activate(new FakeApprovalManager);
        $fake = Tabula::fakeAi();

        Route::table('/cache-triage', AggregationTestTable::class)->name('agg.cache');
        RateLimiter::clear('tabula:ai:daily:aggregation_test_table:120');

        // 1st request -> cache miss, consumes quota 1/2.
        $first = $this->actingAs($actor)->postJson('/cache-triage/ai/approval-triage', ['state' => []])->assertOk();
        $first->assertJsonPath('cached', false)->assertJsonPath('metrics.pending_my_approval', 1);
        $this->assertCount(1, $fake->approvalTriageRequests());

        // 2nd identical request -> cache hit (cached: true), NO driver call, NO daily quota consumed!
        $second = $this->actingAs($actor)->postJson('/cache-triage/ai/approval-triage', ['state' => []])->assertOk();
        $second->assertJsonPath('cached', true)->assertJsonPath('metrics.pending_my_approval', 1);
        $this->assertCount(1, $fake->approvalTriageRequests());

        // Approving a new item mutates snapshotHash -> immediate cache invalidation! Consumes quota 2/2.
        $order2 = Order::create(['order_number' => 'CACHE-2', 'status' => 'pending', 'amount_cents' => 70000, 'currency' => 'USD']);
        FakeApprovalSupport::seedPendingDbRequest($order2, 'cache_chain', 'finance');
        $third = $this->actingAs($actor)->postJson('/cache-triage/ai/approval-triage', ['state' => []])->assertOk();
        $third->assertJsonPath('cached', false)->assertJsonPath('metrics.pending_my_approval', 2);
        $this->assertCount(2, $fake->approvalTriageRequests());

        // force_refresh skips cache and hits daily quota limit (2/2 exhausted) -> 429 with Retry-After!
        $limited = $this->actingAs($actor)->postJson('/cache-triage/ai/approval-triage', [
            'state' => [],
            'force_refresh' => true,
        ]);
        $limited->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertHeader('Retry-After');

        // Also assert cache-hit audit event + cache-miss audit event dispatched cleanly.
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'approval_triage' && $e->cacheHit === true);
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'approval_triage' && $e->status === 'rate_limited');
    }

    public function test_third_party_table_ai_driver_fallback_uses_summarize_aggregates_without_rows(): void
    {
        $actor = new GenericUser(['id' => 130]);
        $order = Order::create(['order_number' => 'LEGACY-1', 'status' => 'pending', 'amount_cents' => 300000, 'currency' => 'USD']);

        AggregationTestFixtures::$chain = FakeApprovalChain::make('legacy_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::seedPendingDbRequest($order, 'legacy_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(4)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager);

        $capturedSummaryRequests = [];
        Tabula::extendAiDriver('legacy-only', static function () use (&$capturedSummaryRequests): TableAiDriver {
            return new class($capturedSummaryRequests) implements TableAiDriver
            {
                /** @param  list<AiSummaryRequest>  $captured */
                public function __construct(private array &$captured) {}

                public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
                {
                    return new AiQueryDriverResponse([], '', 1.0);
                }

                public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
                {
                    $this->captured[] = $request;

                    return new AiSummaryDriverResponse(
                        headline: '1 overdue approval waiting on Finance.',
                        bullets: ['Legacy summarizeAggregates fallback worked cleanly.'],
                        anomalies: [
                            [
                                'severity' => 'critical',
                                'title' => 'Overdue SLA Breach',
                                'detail' => '1 item exceeds SLA window.',
                                'metric' => '4h overdue',
                            ],
                        ],
                    );
                }

                public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
                {
                    return new AiImportAssistDriverResponse([]);
                }
            };
        });

        config(['tabula.ai.driver' => 'legacy-only']);
        Route::table('/legacy-driver-triage', AggregationTestTable::class)->name('agg.legacy');

        $res = $this->actingAs($actor)->postJson('/legacy-driver-triage/ai/approval-triage', ['state' => []])->assertOk();
        $res->assertJsonPath('headline', '1 overdue approval waiting on Finance.')
            ->assertJsonPath('priority_callouts.0.category', 'sla_breach')
            ->assertJsonPath('priority_callouts.0.severity', 'critical')
            ->assertJsonPath('metrics.pending_my_approval', 1);

        $this->assertNotEmpty($res->json('filter_chips'));
        $this->assertCount(1, $capturedSummaryRequests);
        $this->assertSame([], $capturedSummaryRequests[0]->sampleRows);
    }

    public function test_gemini_driver_executes_triage_structured_output_via_http_fake(): void
    {
        $actor = new GenericUser(['id' => 140]);
        $order = Order::create([
            'order_number' => 'GEM-SECRET-ORDER',
            'status' => 'pending',
            'amount_cents' => 1200000,
            'currency' => 'USD',
        ]);

        AggregationTestFixtures::$chain = FakeApprovalChain::make('gemini_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::seedPendingDbRequest($order, 'gemini_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(8)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager);

        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-secret-key');
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.5-flash-lite-001',
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'headline' => '1 overdue $12,000 USD item needs review.',
                                        'bullets' => ['1 SLA breach in Finance Review ($12,000 USD).'],
                                        'priority_callouts' => [
                                            [
                                                'id' => 'sla_1',
                                                'category' => 'sla_breach',
                                                'severity' => 'critical',
                                                'title' => '8h Overdue SLA',
                                                'detail' => '1 item awaiting review.',
                                                'metric' => '$12,000 USD',
                                                'filter_chip_id' => 'gem_overdue',
                                            ],
                                        ],
                                        'filter_chips' => [
                                            [
                                                'id' => 'gem_overdue',
                                                'label' => 'Overdue in Finance',
                                                'description' => 'Filter to SLA breached items',
                                                'tone' => 'danger',
                                                'estimated_count' => 1,
                                                'merge_mode' => 'merge',
                                                'patch' => ['filters' => ['approval_status' => 'overdue']],
                                            ],
                                        ],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 250,
                    'candidatesTokenCount' => 90,
                    'totalTokenCount' => 340,
                ],
            ]),
        ]);

        Route::table('/gemini-triage', AggregationTestTable::class)->name('agg.gemini');

        $res = $this->actingAs($actor)->postJson('/gemini-triage/ai/approval-triage', [
            'prompt' => 'Focus on overdue USD items',
            'state' => ['search' => 'SECRET_CUSTOMER_NAME'],
        ])->assertOk();

        $res->assertJsonPath('headline', '1 overdue $12,000 USD item needs review.')
            ->assertJsonPath('priority_callouts.0.filter_chip_id', 'gem_overdue')
            ->assertJsonPath('filter_chips.0.id', 'gem_overdue');

        Http::assertSent(static function (\Illuminate\Http\Client\Request $httpReq): bool {
            $body = $httpReq->data();
            $systemText = (string) ($body['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');

            return $httpReq->hasHeader('x-goog-api-key', 'test-gemini-secret-key')
                && ($body['generationConfig']['responseMimeType'] ?? null) === 'application/json'
                && is_array($body['generationConfig']['responseJsonSchema'] ?? null)
                && str_contains($systemText, 'gemini_chain')
                && ! str_contains($systemText, 'GEM-SECRET-ORDER')
                && ! str_contains($userText, 'SECRET_CUSTOMER_NAME')
                && str_contains($userText, '"has_active_search":true');
        });
    }

    public function test_cross_connection_database_store_and_read_replica_connection_sharing(): void
    {
        $actor = new GenericUser(['id' => 150]);

        // 1. Separate database connection for approvals ('approvals_conn').
        // Drop approval tables from the default connection so any accidental query against default fails loudly.
        Schema::dropIfExists('tabula_approval_steps');
        Schema::dropIfExists('tabula_approval_requests');

        config([
            'database.connections.approvals_conn' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'tabula.approvals.drivers.database.connection' => 'approvals_conn',
        ]);
        DB::purge('approvals_conn');
        FakeApprovalSupport::migrateApprovalTables('approvals_conn');

        $order1 = Order::create(['order_number' => 'XCONN-1', 'status' => 'pending', 'amount_cents' => 300000, 'currency' => 'USD']);
        $order2 = Order::create(['order_number' => 'XCONN-2', 'status' => 'pending', 'amount_cents' => 450000, 'currency' => 'USD']);

        // Also seed > 500 pending records on another order batch to exercise chunked whereIn (> 500 IDs).
        $now = CarbonImmutable::now('UTC');
        FakeApprovalSupport::seedPendingDbRequest($order1, 'xconn_chain', 'finance', [
            'stage_due_at' => $now->subHours(3)->toDateTimeString(),
        ], connection: 'approvals_conn');
        $votedReqId = FakeApprovalSupport::seedPendingDbRequest($order2, 'xconn_chain', 'finance', [
            'quorum_current' => 1,
            'quorum_required' => 2,
        ], connection: 'approvals_conn');
        FakeApprovalSupport::seedApprovalStep($votedReqId, 'finance', GenericUser::class, '150', 'approve', connection: 'approvals_conn');

        AggregationTestFixtures::$chain = FakeApprovalChain::make('xconn_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->minApprovals(2)->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::activate(new FakeApprovalManager([
            'database' => new FakeDatabaseApprovalStore(connection: 'approvals_conn'),
        ]));
        Tabula::fakeAi();

        Route::table('/cross-conn-triage', AggregationTestTable::class)->name('agg.xconn');

        $res = $this->actingAs($actor)->postJson('/cross-conn-triage/ai/approval-triage', ['state' => []])->assertOk();
        $res->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.already_voted_by_actor_count', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 3000);

        // Empty pending requests on separate connection cleanly yields 0 without errors.
        AiApprovalBridge::flushRequestCache();
        AggregationTestFixtures::$chain = FakeApprovalChain::make('xconn_empty_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        $emptyRes = $this->actingAs($actor)->postJson('/cross-conn-triage/ai/approval-triage', [
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $emptyRes->assertJsonPath('metrics.pending_my_approval', 0);

        // > 500 pending subject IDs on separate connection exercises bounded keyset streaming.
        $chunkedIds = [];
        for ($i = 1; $i <= 505; $i++) {
            $chunkedOrder = Order::create([
                'order_number' => "XCHUNK-{$i}",
                'status' => 'pending',
                'amount_cents' => 1000,
                'currency' => 'USD',
            ]);
            FakeApprovalSupport::seedPendingDbRequest($chunkedOrder, 'xconn_chunked_chain', 'finance', [], connection: 'approvals_conn');
            $chunkedIds[] = $chunkedOrder->id;
        }
        $this->assertCount(505, $chunkedIds);

        AiApprovalBridge::flushRequestCache();
        AggregationTestFixtures::$chain = FakeApprovalChain::make('xconn_chunked_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        $chunkedRes = $this->actingAs($actor)->postJson('/cross-conn-triage/ai/approval-triage', [
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $chunkedRes->assertJsonPath('metrics.pending_my_approval', 505)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 5050);

        // 2. Read replica sharing when store connection is null and TableConfig::readConnection('orders_replica') is active.
        config(['tabula.approvals.drivers.database.connection' => null]);
        $tempDbPath = tempnam(sys_get_temp_dir(), 'tabula_triage_replica_');
        $this->assertNotFalse($tempDbPath);

        try {
            config([
                'database.connections.orders_primary' => [
                    'driver' => 'sqlite',
                    'database' => $tempDbPath,
                    'prefix' => '',
                ],
                'database.connections.orders_replica' => [
                    'driver' => 'sqlite',
                    'database' => $tempDbPath,
                    'prefix' => '',
                ],
                'database.default' => 'orders_primary',
            ]);
            DB::purge('orders_primary');
            DB::purge('orders_replica');

            Schema::connection('orders_primary')->create('orders', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('team_id')->nullable();
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->string('order_number');
                $table->string('status')->default('pending');
                $table->integer('amount_cents')->default(0);
                $table->string('currency')->default('USD');
                $table->boolean('is_priority')->default(false);
                $table->softDeletes();
                $table->timestamps();
            });
            FakeApprovalSupport::migrateApprovalTables('orders_primary');

            $replicaOrder1 = (new Order)->setConnection('orders_primary');
            $replicaOrder1->fill(['order_number' => 'REP-1', 'status' => 'pending', 'amount_cents' => 200000, 'currency' => 'USD']);
            $replicaOrder1->save();

            $replicaOrder2 = (new Order)->setConnection('orders_primary');
            $replicaOrder2->fill(['order_number' => 'REP-2', 'status' => 'pending', 'amount_cents' => 150000, 'currency' => 'USD']);
            $replicaOrder2->save();

            FakeApprovalSupport::seedPendingDbRequest($replicaOrder1, 'replica_chain', 'finance', [], connection: 'orders_primary');
            $repVotedId = FakeApprovalSupport::seedPendingDbRequest($replicaOrder2, 'replica_chain', 'finance', [
                'quorum_current' => 1,
                'quorum_required' => 2,
            ], connection: 'orders_primary');
            FakeApprovalSupport::seedApprovalStep($repVotedId, 'finance', GenericUser::class, '150', 'approve', connection: 'orders_primary');

            AiApprovalBridge::resetForTesting();
            AggregationTestFixtures::$chain = FakeApprovalChain::make('replica_chain')
                ->stages([FakeApprovalStage::make('finance', 'Finance')->minApprovals(2)->authorize(static fn (): bool => true)]);
            AggregationTestFixtures::$readConnection = 'orders_replica';
            FakeApprovalSupport::activate(new FakeApprovalManager([
                'database' => new FakeDatabaseApprovalStore(connection: null),
            ]));

            Route::table('/replica-triage', ReplicaAggregationTestTable::class)->name('agg.replica');

            DB::connection('orders_replica')->enableQueryLog();
            DB::connection('orders_replica')->flushQueryLog();
            DB::connection('orders_primary')->enableQueryLog();
            DB::connection('orders_primary')->flushQueryLog();

            $repRes = $this->actingAs($actor)->postJson('/replica-triage/ai/approval-triage', ['state' => []])->assertOk();
            $repRes->assertJsonPath('metrics.pending_my_approval', 1)
                ->assertJsonPath('metrics.already_voted_by_actor_count', 1)
                ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 2000);

            $replicaQueries = DB::connection('orders_replica')->getQueryLog();
            $primaryQueries = DB::connection('orders_primary')->getQueryLog();
            DB::connection('orders_replica')->disableQueryLog();
            DB::connection('orders_primary')->disableQueryLog();

            $replicaStepQueries = array_filter(
                $replicaQueries,
                static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_steps'),
            );
            $primaryStepQueries = array_filter(
                $primaryQueries,
                static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_steps'),
            );
            $this->assertNotEmpty($replicaStepQueries, 'Expected tabula_approval_steps query to run on read replica connection.');
            $this->assertSame([], $primaryStepQueries);
        } finally {
            config(['database.default' => 'testing']);
            config(['tabula.approvals.drivers.database.connection' => null]);
            DB::disconnect('orders_primary');
            DB::disconnect('orders_replica');
            DB::disconnect('approvals_conn');
            @unlink($tempDbPath);
        }
    }

    public function test_keyset_chunk_by_id_limit_and_custom_order_tie_breaking(): void
    {
        $actor = new GenericUser(['id' => 160]);
        $chain = FakeApprovalChain::make('keyset_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        AggregationTestFixtures::$chain = $chain;
        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        // Seed 55 pending orders: oldest 5 have amount 10000 ($100), newest 50 have amount 20000 ($200).
        for ($i = 1; $i <= 55; $i++) {
            $order = Order::create([
                'order_number' => "KS-{$i}",
                'status' => 'pending',
                'amount_cents' => $i <= 5 ? 10000 : 20000,
                'currency' => 'USD',
            ]);
            FakeApprovalSupport::seedPendingDbRequest($order, 'keyset_chain', 'finance');
        }

        // 1. Unordered query with maxScanRows=50 -> uses keyset chunkById + limit 51 (zero OFFSET).
        AggregationTestFixtures::$maxScanRows = 50;
        Route::table('/keyset-asc', AggregationTestTable::class)->name('agg.keyset_asc');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $ascRes = $this->actingAs($actor)->postJson('/keyset-asc/ai/approval-triage', ['state' => []])->assertOk();
        $ascQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $ascRes->assertJsonPath('metrics.evaluated_pending_rows', 50)
            ->assertJsonPath('metrics.is_truncated', true);

        $ascOrderScans = array_values(array_filter(
            $ascQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
        ));
        $this->assertNotEmpty($ascOrderScans);
        foreach ($ascOrderScans as $scan) {
            $this->assertStringNotContainsString('offset', strtolower($scan['query']));
        }
        $this->assertStringContainsString('limit 51', strtolower($ascOrderScans[0]['query']));

        // 2. PK descending order -> uses keyset chunkByIdDesc scanning newest 50 rows ($200 each = $10,000).
        Route::table('/keyset-desc', PkDescAggregationTestTable::class)->name('agg.keyset_desc');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $descRes = $this->actingAs($actor)->postJson('/keyset-desc/ai/approval-triage', ['state' => []])->assertOk();
        $descQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $descRes->assertJsonPath('metrics.evaluated_pending_rows', 50)
            ->assertJsonPath('metrics.is_truncated', true)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 10000);

        $descOrderScans = array_values(array_filter(
            $descQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
        ));
        $this->assertNotEmpty($descOrderScans);
        $this->assertStringNotContainsString('offset', strtolower($descOrderScans[0]['query']));
        $this->assertStringContainsString('desc limit 51', strtolower($descOrderScans[0]['query']));

        // 3. Custom non-PK ordering (created_at desc) with ties across the 200-row chunk boundary.
        // Add 160 more rows (total 215) all with identical created_at.
        $tiedTimestamp = CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC');
        Order::query()->update(['created_at' => $tiedTimestamp, 'updated_at' => $tiedTimestamp]);
        for ($i = 56; $i <= 215; $i++) {
            $order = new Order([
                'order_number' => "TIE-{$i}",
                'status' => 'pending',
                'amount_cents' => 10000,
                'currency' => 'USD',
            ]);
            $order->created_at = $tiedTimestamp;
            $order->updated_at = $tiedTimestamp;
            $order->save();
            FakeApprovalSupport::seedPendingDbRequest($order, 'keyset_chain', 'finance');
        }

        AggregationTestFixtures::$maxScanRows = 2000;
        Route::table('/custom-order-ties', CustomOrderTiesAggregationTestTable::class)->name('agg.custom_ties');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $tiesRes = $this->actingAs($actor)->postJson('/custom-order-ties/ai/approval-triage', ['state' => []])->assertOk();
        $tiesQueries = DB::getQueryLog();
        DB::disableQueryLog();

        // 5 rows @ $100 + 50 rows @ $200 + 160 rows @ $100 = $26,500 across 215 rows (zero duplicates/skips).
        $tiesRes->assertJsonPath('metrics.pending_my_approval', 215)
            ->assertJsonPath('metrics.evaluated_pending_rows', 215)
            ->assertJsonPath('metrics.is_truncated', false)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 26500);

        $tiesOrderScans = array_values(array_filter(
            $tiesQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
        ));
        $this->assertCount(2, $tiesOrderScans);
        $this->assertStringContainsString('"created_at" desc, "orders"."id" asc', strtolower($tiesOrderScans[0]['query']));
    }

    public function test_tenant_scope_normalizes_to_global_equality_without_or_null_and_uses_sqlite_index_seek(): void
    {
        $actor = new GenericUser(['id' => 170]);
        $order = Order::create(['order_number' => 'GLB-1', 'status' => 'pending', 'amount_cents' => 25000, 'currency' => 'USD']);

        AggregationTestFixtures::$chain = FakeApprovalChain::make('global_scope_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::seedPendingDbRequest($order, 'global_scope_chain', 'finance');
        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        Route::table('/global-scope-triage', AggregationTestTable::class)->name('agg.global_scope');

        foreach ([null, ''] as $rawScope) {
            config(['tabula.approvals.scope_resolver' => static fn (): ?string => $rawScope]);
            AiApprovalBridge::flushRequestCache();

            DB::enableQueryLog();
            DB::flushQueryLog();
            $res = $this->actingAs($actor)->postJson('/global-scope-triage/ai/approval-triage', [
                'state' => [],
                'force_refresh' => true,
            ])->assertOk();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $res->assertJsonPath('metrics.pending_my_approval', 1);

            $reqQueries = array_values(array_filter(
                $queries,
                static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_requests'),
            ));
            $this->assertNotEmpty($reqQueries);

            foreach ($reqQueries as $q) {
                $lower = strtolower($q['query']);
                $this->assertStringNotContainsString('is null', $lower);
                $this->assertStringContainsString('tenant_scope', $lower);
                $this->assertContains('__global__', $q['bindings']);
            }

            // Verify SQLite uses single-range index seek on tabula_approval_req_queue_idx or tabula_approval_req_subject_uidx.
            $probeQuery = $reqQueries[0];
            $planRows = DB::select('EXPLAIN QUERY PLAN '.$probeQuery['query'], $probeQuery['bindings']);
            $planDetails = implode(' | ', array_map(static fn (object $row): string => (string) ($row->detail ?? ''), $planRows));
            $this->assertMatchesRegularExpression('/USING INDEX tabula_approval_req_(queue_idx|subject_uidx)/', $planDetails);
            $this->assertStringNotContainsString('MULTI-INDEX OR', $planDetails);
            $this->assertStringNotContainsString('SCAN tabula_approval_requests', $planDetails);
        }

        // Also check EXPLAIN QUERY PLAN for whereExists query shape with r.tenant_scope = '__global__'.
        $existsSql = 'select * from "orders" where exists (select 1 from "tabula_approval_requests" as "r" where "r"."tenant_scope" = ? and "r"."chain_key" = ? and "r"."status" = ? and "r"."subject_type" = ? and "r"."subject_id" = CAST("orders"."id" AS TEXT))';
        $existsPlan = DB::select('EXPLAIN QUERY PLAN '.$existsSql, ['__global__', 'global_scope_chain', 'pending', (new Order)->getMorphClass()]);
        $existsDetails = implode(' | ', array_map(static fn (object $row): string => (string) ($row->detail ?? ''), $existsPlan));
        $this->assertStringContainsString('tabula_approval_req_subject_uidx', $existsDetails);
        $this->assertStringNotContainsString('MULTI-INDEX OR', $existsDetails);
    }

    public function test_same_connection_probe_switches_between_pk_where_in_and_where_exists_and_handles_string_and_uuid_pks(): void
    {
        $actor = new GenericUser(['id' => 175]);
        $nowStr = CarbonImmutable::now('UTC')->toDateTimeString();
        $dueStr = CarbonImmutable::now('UTC')->addHours(24)->toDateTimeString();

        // 1. <= 500 pending rows -> limit 1001 probe + direct PK whereIn (no whereExists, no orWhereIn).
        AggregationTestFixtures::$chain = FakeApprovalChain::make('probe_small_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        for ($i = 1; $i <= 5; $i++) {
            $o = Order::create(['order_number' => "PRB-S-{$i}", 'status' => 'pending', 'amount_cents' => 10000, 'currency' => 'USD']);
            FakeApprovalSupport::seedPendingDbRequest($o, 'probe_small_chain', 'finance');
        }

        Route::table('/probe-triage', AggregationTestTable::class)->name('agg.probe');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $smallRes = $this->actingAs($actor)->postJson('/probe-triage/ai/approval-triage', ['state' => []])->assertOk();
        $smallQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $smallRes->assertJsonPath('metrics.pending_my_approval', 5);
        $smallProbe = array_values(array_filter(
            $smallQueries,
            static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_requests') && str_contains(strtolower($q['query']), 'limit 1001'),
        ));
        $this->assertCount(1, $smallProbe);

        $smallOrderScans = array_values(array_filter(
            $smallQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
        ));
        $this->assertNotEmpty($smallOrderScans);
        $this->assertStringNotContainsString('exists (', strtolower($smallOrderScans[0]['query']));
        $this->assertStringContainsString('"orders"."id" in (', strtolower($smallOrderScans[0]['query']));
        $this->assertStringNotContainsString(' or "orders"."id" in', strtolower($smallOrderScans[0]['query']));

        // 2. 501..1000 pending rows (505 rows) -> limit 1001 probe + chunked orWhereIn at 500 (no whereExists).
        $orderRows = [];
        for ($i = 1; $i <= 505; $i++) {
            $orderRows[] = [
                'order_number' => "PRB-M-{$i}",
                'status' => 'pending',
                'amount_cents' => 1000,
                'currency' => 'USD',
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }
        Order::query()->insert($orderRows);
        $mediumOrderIds = Order::query()->where('order_number', 'like', 'PRB-M-%')->pluck('id')->all();
        $reqRows = [];
        $morphClass = (new Order)->getMorphClass();
        foreach ($mediumOrderIds as $idx => $oid) {
            $reqRows[] = [
                'id' => sprintf('med_%04d', $idx),
                'tenant_scope' => '__global__',
                'chain_key' => 'probe_med_chain',
                'subject_type' => $morphClass,
                'subject_id' => (string) $oid,
                'status' => 'pending',
                'submission_attempt' => 1,
                'current_stage_key' => 'finance',
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'stage_started_at' => $nowStr,
                'stage_due_at' => $dueStr,
                'submitted_at' => $nowStr,
                'version' => 1,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }
        foreach (array_chunk($reqRows, 250) as $chunk) {
            DB::table('tabula_approval_requests')->insert($chunk);
        }

        AiApprovalBridge::flushRequestCache();
        AggregationTestFixtures::$chain = FakeApprovalChain::make('probe_med_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $medRes = $this->actingAs($actor)->postJson('/probe-triage/ai/approval-triage', [
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $medQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $medRes->assertJsonPath('metrics.pending_my_approval', 505);
        $medOrderScans = array_values(array_filter(
            $medQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
        ));
        $this->assertNotEmpty($medOrderScans);
        $this->assertStringNotContainsString('exists (', strtolower($medOrderScans[0]['query']));
        $this->assertStringContainsString(' or "orders"."id" in (', strtolower($medOrderScans[0]['query']));

        // 3. > 1000 pending rows (1001 rows) -> probe hits 1001 and falls back to whereExists with integer PK CAST.
        $largeOrderRows = [];
        for ($i = 1; $i <= 1001; $i++) {
            $largeOrderRows[] = [
                'order_number' => "PRB-L-{$i}",
                'status' => 'pending',
                'amount_cents' => 1000,
                'currency' => 'USD',
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }
        foreach (array_chunk($largeOrderRows, 250) as $chunk) {
            Order::query()->insert($chunk);
        }
        $largeOrderIds = Order::query()->where('order_number', 'like', 'PRB-L-%')->pluck('id')->all();
        $largeReqRows = [];
        foreach ($largeOrderIds as $idx => $oid) {
            $largeReqRows[] = [
                'id' => sprintf('lrg_%04d', $idx),
                'tenant_scope' => '__global__',
                'chain_key' => 'probe_large_chain',
                'subject_type' => $morphClass,
                'subject_id' => (string) $oid,
                'status' => 'pending',
                'submission_attempt' => 1,
                'current_stage_key' => 'finance',
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'stage_started_at' => $nowStr,
                'stage_due_at' => $dueStr,
                'submitted_at' => $nowStr,
                'version' => 1,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }
        foreach (array_chunk($largeReqRows, 250) as $chunk) {
            DB::table('tabula_approval_requests')->insert($chunk);
        }

        AiApprovalBridge::flushRequestCache();
        AggregationTestFixtures::$chain = FakeApprovalChain::make('probe_large_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $largeRes = $this->actingAs($actor)->postJson('/probe-triage/ai/approval-triage', [
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $largeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $largeRes->assertJsonPath('metrics.pending_my_approval', 1001);
        $largeOrderScans = array_values(array_filter(
            $largeQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
        ));
        $this->assertNotEmpty($largeOrderScans);
        $this->assertStringContainsString('exists (select 1 from "tabula_approval_requests" as "r"', strtolower($largeOrderScans[0]['query']));
        $this->assertStringContainsString('"r"."tenant_scope" = ?', strtolower($largeOrderScans[0]['query']));
        $this->assertStringContainsString('cast("orders"."id" as text)', strtolower($largeOrderScans[0]['query']));
        $this->assertStringNotContainsString('tenant_scope" is null', strtolower($largeOrderScans[0]['query']));

        // 4. String PK model omits CAST(...) in SQLite whereExists fallback when > 1000 rows.
        Schema::dropIfExists('string_orders');
        Schema::create('string_orders', static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->integer('amount_cents')->default(0);
            $table->string('currency')->default('USD');
            $table->timestamps();
        });

        $strOrderRows = [];
        $strReqRows = [];
        $strMorph = (new StringPkOrder)->getMorphClass();
        for ($i = 1; $i <= 1001; $i++) {
            $strId = sprintf('str-ord-%04d', $i);
            $strOrderRows[] = [
                'id' => $strId,
                'order_number' => "STR-{$i}",
                'status' => 'pending',
                'amount_cents' => 1000,
                'currency' => 'USD',
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
            $strReqRows[] = [
                'id' => sprintf('str_req_%04d', $i),
                'tenant_scope' => '__global__',
                'chain_key' => 'str_pk_chain',
                'subject_type' => $strMorph,
                'subject_id' => $strId,
                'status' => 'pending',
                'submission_attempt' => 1,
                'current_stage_key' => 'finance',
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'stage_started_at' => $nowStr,
                'stage_due_at' => $dueStr,
                'submitted_at' => $nowStr,
                'version' => 1,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }
        foreach (array_chunk($strOrderRows, 250) as $chunk) {
            DB::table('string_orders')->insert($chunk);
        }
        foreach (array_chunk($strReqRows, 250) as $chunk) {
            DB::table('tabula_approval_requests')->insert($chunk);
        }

        AiApprovalBridge::flushRequestCache();
        AggregationTestFixtures::$chain = FakeApprovalChain::make('str_pk_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        Route::table('/probe-string-pk', StringPkAggregationTestTable::class)->name('agg.string_pk');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $strRes = $this->actingAs($actor)->postJson('/probe-string-pk/ai/approval-triage', ['state' => []])->assertOk();
        $strQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $strRes->assertJsonPath('metrics.pending_my_approval', 1001);
        $strOrderScans = array_values(array_filter(
            $strQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from "string_orders"'),
        ));
        $this->assertNotEmpty($strOrderScans);
        $this->assertStringContainsString('exists (select 1 from "tabula_approval_requests" as "r"', strtolower($strOrderScans[0]['query']));
        $this->assertStringContainsString('"r"."subject_id" = "string_orders"."id"', strtolower($strOrderScans[0]['query']));
        $this->assertStringNotContainsString('cast(', strtolower($strOrderScans[0]['query']));

        // 5. Postgres string PK omits CAST for varchar and retains CAST(... AS TEXT) for native uuid.
        foreach (['uuid' => true, 'varchar' => false] as $colType => $expectsCast) {
            $connName = "pg_{$colType}_conn";
            $driverName = "fake_pg_{$colType}";
            /** @var ArrayObject<int, string> $capturedSql */
            $capturedSql = new ArrayObject;

            DB::extend($driverName, static function (array $connConfig, string $name) use ($colType, $capturedSql): PostgresConnection {
                $pdo = new PDO('sqlite::memory:');
                $connConfig['name'] = $name;

                return new class($pdo, '', '', $connConfig, $colType, $capturedSql) extends PostgresConnection
                {
                    /** @param ArrayObject<int, string> $capturedSql */
                    public function __construct(
                        PDO $pdo,
                        string $database,
                        string $tablePrefix,
                        array $config,
                        private readonly string $colType,
                        private readonly ArrayObject $capturedSql,
                    ) {
                        parent::__construct($pdo, $database, $tablePrefix, $config);
                    }

                    public function getDriverName(): string
                    {
                        return 'pgsql';
                    }

                    public function getSchemaBuilder(): PostgresBuilder
                    {
                        $colType = $this->colType;

                        return new class($this, $colType) extends PostgresBuilder
                        {
                            public function __construct(PostgresConnection $connection, private readonly string $colType)
                            {
                                parent::__construct($connection);
                            }

                            public function getColumns($table): array
                            {
                                return [
                                    [
                                        'name' => 'id',
                                        'type_name' => $this->colType,
                                        'type' => $this->colType === 'uuid' ? 'uuid' : 'character varying(36)',
                                        'collation' => null,
                                        'nullable' => false,
                                        'default' => null,
                                        'auto_increment' => false,
                                        'comment' => null,
                                        'generation' => null,
                                    ],
                                ];
                            }
                        };
                    }

                    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
                    {
                        $this->capturedSql[] = $query;

                        if (str_contains($query, 'tabula_approval_requests') && str_contains(strtolower($query), 'limit 1001')) {
                            $rows = [];
                            for ($i = 1; $i <= 1001; $i++) {
                                $rows[] = (object) ['subject_id' => sprintf('00000000-0000-0000-0000-%012d', $i)];
                            }

                            return $rows;
                        }

                        return [];
                    }

                    public function statement($query, $bindings = []): bool
                    {
                        $this->capturedSql[] = $query;

                        return true;
                    }

                    public function transaction(Closure $callback, $attempts = 1): mixed
                    {
                        return $callback($this);
                    }
                };
            });

            config(["database.connections.{$connName}" => ['driver' => $driverName, 'database' => 'fake_pg']]);
            DB::purge($connName);

            try {
                AggregationTestFixtures::$pgConnection = $connName;
                AggregationTestFixtures::$chain = FakeApprovalChain::make("pg_{$colType}_chain")
                    ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
                AiApprovalBridge::resetForTesting();
                FakeApprovalSupport::activate(new FakeApprovalManager([
                    'database' => new FakeDatabaseApprovalStore(connection: $connName),
                ]));

                Route::table("/probe-pg-{$colType}", PostgresStringPkAggregationTestTable::class)->name("agg.pg_{$colType}");
                $this->actingAs($actor)->postJson("/probe-pg-{$colType}/ai/approval-triage", ['state' => []])->assertOk();

                $pgOrderQueries = array_values(array_filter(
                    $capturedSql->getArrayCopy(),
                    static fn (string $sql): bool => str_contains($sql, 'from "string_orders"'),
                ));
                $this->assertNotEmpty($pgOrderQueries);
                $this->assertStringContainsString('exists (select 1 from "tabula_approval_requests" as "r"', strtolower($pgOrderQueries[0]));

                if ($expectsCast) {
                    $this->assertStringContainsString('cast("string_orders"."id" as text)', strtolower($pgOrderQueries[0]));
                } else {
                    $this->assertStringContainsString('"r"."subject_id" = "string_orders"."id"', strtolower($pgOrderQueries[0]));
                    $this->assertStringNotContainsString('cast(', strtolower($pgOrderQueries[0]));
                }
            } finally {
                DB::disconnect($connName);
                AggregationTestFixtures::$pgConnection = null;
            }
        }
    }

    public function test_non_default_model_connection_routes_requests_and_steps_to_default_and_streams_bounded_batches(): void
    {
        $actor = new GenericUser(['id' => 180]);
        $nowStr = CarbonImmutable::now('UTC')->toDateTimeString();
        $dueStr = CarbonImmutable::now('UTC')->addHours(24)->toDateTimeString();

        // 1. Model with protected $connection = 'orders_db' while store connection is null (uses default 'testing').
        config([
            'database.connections.orders_db' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('orders_db');
        Schema::connection('orders_db')->create('orders', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->integer('amount_cents')->default(0);
            $table->string('currency')->default('USD');
            $table->boolean('is_priority')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        try {
            $dedicatedOrder1 = new DedicatedConnectionOrder([
                'order_number' => 'DED-1',
                'status' => 'pending',
                'amount_cents' => 250000,
                'currency' => 'USD',
            ]);
            $dedicatedOrder1->save();

            $dedicatedOrder2 = new DedicatedConnectionOrder([
                'order_number' => 'DED-2',
                'status' => 'pending',
                'amount_cents' => 150000,
                'currency' => 'USD',
            ]);
            $dedicatedOrder2->save();

            FakeApprovalSupport::seedPendingDbRequest($dedicatedOrder1, 'ded_chain', 'finance');
            $votedDedicatedId = FakeApprovalSupport::seedPendingDbRequest($dedicatedOrder2, 'ded_chain', 'finance', [
                'quorum_current' => 1,
                'quorum_required' => 2,
            ]);
            FakeApprovalSupport::seedApprovalStep($votedDedicatedId, 'finance', GenericUser::class, '180', 'approve');

            AggregationTestFixtures::$chain = FakeApprovalChain::make('ded_chain')
                ->stages([FakeApprovalStage::make('finance', 'Finance')->minApprovals(2)->authorize(static fn (): bool => true)]);
            FakeApprovalSupport::activate(new FakeApprovalManager([
                'database' => new FakeDatabaseApprovalStore(connection: null),
            ]));
            Tabula::fakeAi();

            Route::table('/dedicated-conn-triage', DedicatedConnectionTestTable::class)->name('agg.ded_conn');

            DB::connection('orders_db')->enableQueryLog();
            DB::connection('orders_db')->flushQueryLog();
            DB::connection('testing')->enableQueryLog();
            DB::connection('testing')->flushQueryLog();

            $dedRes = $this->actingAs($actor)->postJson('/dedicated-conn-triage/ai/approval-triage', ['state' => []])->assertOk();

            $ordersDbQueries = DB::connection('orders_db')->getQueryLog();
            $defaultQueries = DB::connection('testing')->getQueryLog();
            DB::connection('orders_db')->disableQueryLog();
            DB::connection('testing')->disableQueryLog();

            $dedRes->assertJsonPath('metrics.pending_my_approval', 1)
                ->assertJsonPath('metrics.already_voted_by_actor_count', 1)
                ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 2500);

            // Neither tabula_approval_requests nor tabula_approval_steps ran on orders_db!
            foreach ($ordersDbQueries as $q) {
                $this->assertStringNotContainsString('tabula_approval_', $q['query']);
            }
            $this->assertNotEmpty(array_filter($defaultQueries, static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_requests')));
            $this->assertNotEmpty(array_filter($defaultQueries, static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_steps')));

            // 2. Same dedicated model with readConnection('orders_db_replica') active and store connection null:
            // readConnection is a replica of orders_db, NOT of default 'testing', so approval tables still route to 'testing'!
            $dedTempDb = tempnam(sys_get_temp_dir(), 'tabula_ded_rep_');
            $this->assertNotFalse($dedTempDb);

            try {
                config([
                    'database.connections.orders_db' => [
                        'driver' => 'sqlite',
                        'database' => $dedTempDb,
                        'prefix' => '',
                    ],
                    'database.connections.orders_db_replica' => [
                        'driver' => 'sqlite',
                        'database' => $dedTempDb,
                        'prefix' => '',
                    ],
                ]);
                DB::purge('orders_db');
                DB::purge('orders_db_replica');

                Schema::connection('orders_db')->create('orders', static function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('team_id')->nullable();
                    $table->unsignedBigInteger('customer_id')->nullable();
                    $table->string('order_number');
                    $table->string('status')->default('pending');
                    $table->integer('amount_cents')->default(0);
                    $table->string('currency')->default('USD');
                    $table->boolean('is_priority')->default(false);
                    $table->softDeletes();
                    $table->timestamps();
                });

                $repDedicated1 = new DedicatedConnectionOrder([
                    'order_number' => 'DED-REP-1',
                    'status' => 'pending',
                    'amount_cents' => 300000,
                    'currency' => 'USD',
                ]);
                $repDedicated1->save();

                DB::connection('testing')->table('tabula_approval_requests')->delete();
                DB::connection('testing')->table('tabula_approval_steps')->delete();
                FakeApprovalSupport::seedPendingDbRequest($repDedicated1, 'ded_rep_chain', 'finance');

                AiApprovalBridge::flushRequestCache();
                AggregationTestFixtures::$chain = FakeApprovalChain::make('ded_rep_chain')
                    ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
                AggregationTestFixtures::$readConnection = 'orders_db_replica';

                Route::table('/dedicated-conn-rep-triage', DedicatedConnectionTestTable::class)->name('agg.ded_conn_rep');

                DB::connection('orders_db_replica')->enableQueryLog();
                DB::connection('orders_db_replica')->flushQueryLog();
                $dedRepRes = $this->actingAs($actor)->postJson('/dedicated-conn-rep-triage/ai/approval-triage', [
                    'state' => [],
                    'force_refresh' => true,
                ])->assertOk();
                $repQueries = DB::connection('orders_db_replica')->getQueryLog();
                DB::connection('orders_db_replica')->disableQueryLog();

                $dedRepRes->assertJsonPath('metrics.pending_my_approval', 1)
                    ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 3000);
                $this->assertNotEmpty(array_filter($repQueries, static fn (array $q): bool => str_contains($q['query'], 'from "orders"')));
                foreach ($repQueries as $q) {
                    $this->assertStringNotContainsString('tabula_approval_', $q['query']);
                }
            } finally {
                DB::disconnect('orders_db_replica');
                AggregationTestFixtures::$readConnection = null;
                @unlink($dedTempDb);
            }
        } finally {
            DB::disconnect('orders_db');
        }

        // 3. Cross-connection streaming in <= 500-ID keyset batches and truncation cap enforcement.
        config([
            'database.connections.stream_approvals' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('stream_approvals');
        FakeApprovalSupport::migrateApprovalTables('stream_approvals');

        try {
            $streamOrderRows = [];
            for ($i = 1; $i <= 1200; $i++) {
                $streamOrderRows[] = [
                    'order_number' => "STRM-{$i}",
                    'status' => 'pending',
                    'amount_cents' => 1000,
                    'currency' => 'USD',
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ];
            }
            foreach (array_chunk($streamOrderRows, 250) as $chunk) {
                Order::query()->insert($chunk);
            }
            $streamOrderIds = Order::query()->where('order_number', 'like', 'STRM-%')->orderBy('id')->pluck('id')->all();
            $streamReqRows = [];
            $morph = (new Order)->getMorphClass();
            foreach ($streamOrderIds as $idx => $oid) {
                $streamReqRows[] = [
                    'id' => sprintf('strm_%05d', $idx + 1),
                    'tenant_scope' => '__global__',
                    'chain_key' => 'stream_chain',
                    'subject_type' => $morph,
                    'subject_id' => (string) $oid,
                    'status' => 'pending',
                    'submission_attempt' => 1,
                    'current_stage_key' => 'finance',
                    'stage_attempt' => 1,
                    'quorum_current' => 0,
                    'quorum_required' => 1,
                    'stage_started_at' => $nowStr,
                    'stage_due_at' => $dueStr,
                    'submitted_at' => $nowStr,
                    'version' => 1,
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ];
            }
            foreach (array_chunk($streamReqRows, 250) as $chunk) {
                DB::connection('stream_approvals')->table('tabula_approval_requests')->insert($chunk);
            }

            AiApprovalBridge::resetForTesting();
            AggregationTestFixtures::$chain = FakeApprovalChain::make('stream_chain')
                ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
            AggregationTestFixtures::$maxScanRows = 2000;
            FakeApprovalSupport::activate(new FakeApprovalManager([
                'database' => new FakeDatabaseApprovalStore(connection: 'stream_approvals'),
            ]));

            Route::table('/stream-triage', AggregationTestTable::class)->name('agg.stream');

            DB::connection('stream_approvals')->enableQueryLog();
            DB::connection('stream_approvals')->flushQueryLog();
            DB::connection('testing')->enableQueryLog();
            DB::connection('testing')->flushQueryLog();

            $fullStream = $this->actingAs($actor)->postJson('/stream-triage/ai/approval-triage', ['state' => []])->assertOk();

            $approvalQueries = DB::connection('stream_approvals')->getQueryLog();
            $orderQueries = DB::connection('testing')->getQueryLog();
            DB::connection('stream_approvals')->disableQueryLog();
            DB::connection('testing')->disableQueryLog();

            $fullStream->assertJsonPath('metrics.pending_my_approval', 1200)
                ->assertJsonPath('metrics.is_truncated', false)
                ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 12000);

            // Keyset stream batches: 500 + 500 + 200 => 3 paginated request queries.
            $streamReqBatches = array_values(array_filter(
                $approvalQueries,
                static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_requests') && str_contains(strtolower($q['query']), 'order by "id" asc limit 500'),
            ));
            $this->assertCount(3, $streamReqBatches);
            $this->assertStringNotContainsString('where "id" >', strtolower($streamReqBatches[0]['query']));
            $this->assertStringContainsString('"id" >', strtolower($streamReqBatches[1]['query']));
            $this->assertStringContainsString('"id" >', strtolower($streamReqBatches[2]['query']));

            // Every subject scan query has <= 500 IDs in a single whereIn (never concatenated orWhereIn).
            $subjectScans = array_values(array_filter(
                $orderQueries,
                static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
            ));
            $this->assertNotEmpty($subjectScans);
            foreach ($subjectScans as $scan) {
                $this->assertStringNotContainsString(' or "orders"."id" in', strtolower($scan['query']));
                // <= 500 whereIn ID bindings (+ at most 1 chunkById cursor binding).
                $this->assertLessThanOrEqual(501, count($scan['bindings']));
            }

            // Truncation at maxScanRows = 50 stops streaming after the first batch without fetching batches 2 or 3.
            AggregationTestFixtures::$maxScanRows = 50;
            AiApprovalBridge::flushRequestCache();
            DB::connection('stream_approvals')->enableQueryLog();
            DB::connection('stream_approvals')->flushQueryLog();

            $truncStream = $this->actingAs($actor)->postJson('/stream-triage/ai/approval-triage', [
                'state' => [],
                'force_refresh' => true,
            ])->assertOk();

            $truncApprovalQueries = DB::connection('stream_approvals')->getQueryLog();
            DB::connection('stream_approvals')->disableQueryLog();

            $truncStream->assertJsonPath('metrics.evaluated_pending_rows', 50)
                ->assertJsonPath('metrics.is_truncated', true);

            $truncStreamBatches = array_values(array_filter(
                $truncApprovalQueries,
                static fn (array $q): bool => str_contains($q['query'], 'tabula_approval_requests') && str_contains(strtolower($q['query']), 'limit 500'),
            ));
            $this->assertCount(1, $truncStreamBatches);

            // Cross-batch exact boundary: when Batch 1 yields exactly 50 matching orders (450 soft-deleted)
            // and Batch 2 has remaining matching orders, Batch 2 probes with limit 1 and marks is_truncated = true.
            $idsToDelete = array_slice($streamOrderIds, 50, 450);
            Order::query()->whereIn('id', $idsToDelete)->delete();
            AiApprovalBridge::flushRequestCache();
            DB::connection('testing')->enableQueryLog();
            DB::connection('testing')->flushQueryLog();

            $boundaryStream = $this->actingAs($actor)->postJson('/stream-triage/ai/approval-triage', [
                'state' => [],
                'force_refresh' => true,
            ])->assertOk();

            $boundaryOrderQueries = DB::connection('testing')->getQueryLog();
            DB::connection('testing')->disableQueryLog();

            $boundaryStream->assertJsonPath('metrics.evaluated_pending_rows', 50)
                ->assertJsonPath('metrics.pending_my_approval', 50)
                ->assertJsonPath('metrics.is_truncated', true);

            $boundaryScans = array_values(array_filter(
                $boundaryOrderQueries,
                static fn (array $q): bool => str_contains($q['query'], 'from "orders"'),
            ));
            $this->assertCount(2, $boundaryScans);
            $this->assertStringContainsString('limit 1', strtolower($boundaryScans[1]['query']));
        } finally {
            DB::disconnect('stream_approvals');
        }
    }
}

final class AggregationTestFixtures
{
    public static ?FakeApprovalChain $chain = null;

    /** @var list<string> */
    public static array $forbiddenOrderNumbers = [];

    public static int $maxScanRows = 2000;

    public static ?int $dailyLimit = null;

    public static ?string $readConnection = null;

    public static ?string $pgConnection = null;

    public static function reset(): void
    {
        self::$chain = null;
        self::$forbiddenOrderNumbers = [];
        self::$maxScanRows = 2000;
        self::$dailyLimit = null;
        self::$readConnection = null;
        self::$pgConnection = null;
    }
}

final class AggregationTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function authorizeMany(Collection $pageModels, Request $request): void
    {
        foreach ($pageModels as $model) {
            if (in_array($model->order_number, AggregationTestFixtures::$forbiddenOrderNumbers, true)) {
                throw new AuthorizationException('Forbidden record.');
            }
        }
    }

    public function configure(TableConfig $config): void
    {
        $ai = AiConfig::make()
            ->approvalTriage(true, AggregationTestFixtures::$chain)
            ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
            ->approvalTriageHighValueThresholds(['USD' => 10_000, 'EUR' => 10_000, 'GBP' => 8_000])
            ->approvalTriageDueSoonHours(24)
            ->approvalTriageMaxScanRows(AggregationTestFixtures::$maxScanRows);

        if (AggregationTestFixtures::$dailyLimit !== null) {
            $ai->dailyLimit(AggregationTestFixtures::$dailyLimit);
        }

        $config->ai($ai);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function filters(): array
    {
        $filters = [
            NumberRangeFilter::make('amount_cents', 'Amount')->multiplier(1),
        ];

        if (AggregationTestFixtures::$chain !== null) {
            $filters[] = FakeApprovalFilter::make('approval_status')->chain(AggregationTestFixtures::$chain);
        }

        return $filters;
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')->allowPartialFailures(true);

        if (AggregationTestFixtures::$chain !== null) {
            $action->chain(AggregationTestFixtures::$chain);
        }

        return [$action];
    }
}

final class ReplicaAggregationTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return (new Order)->setConnection('orders_primary')->newQuery();
    }

    public function configure(TableConfig $config): void
    {
        if (AggregationTestFixtures::$readConnection !== null) {
            $config->connection(AggregationTestFixtures::$readConnection);
        }

        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, AggregationTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD'),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class PkDescAggregationTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id', 'desc');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, AggregationTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageMaxScanRows(AggregationTestFixtures::$maxScanRows),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class CustomOrderTiesAggregationTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('created_at', 'desc');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, AggregationTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageMaxScanRows(AggregationTestFixtures::$maxScanRows),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class StringPkOrder extends Model
{
    protected $table = 'string_orders';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];
}

final class DedicatedConnectionOrder extends Model
{
    protected $connection = 'orders_db';

    protected $table = 'orders';

    protected $guarded = [];
}

final class StringPkAggregationTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return StringPkOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, AggregationTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageMaxScanRows(AggregationTestFixtures::$maxScanRows),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class PostgresStringPkAggregationTestTable extends AbstractTable
{
    public function query(): Builder
    {
        $model = new StringPkOrder;

        if (AggregationTestFixtures::$pgConnection !== null) {
            $model->setConnection(AggregationTestFixtures::$pgConnection);
        }

        return $model->newQuery();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, AggregationTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageMaxScanRows(AggregationTestFixtures::$maxScanRows),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}

final class DedicatedConnectionTestTable extends AbstractTable
{
    public function query(): Builder
    {
        return DedicatedConnectionOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        if (AggregationTestFixtures::$readConnection !== null) {
            $config->connection(AggregationTestFixtures::$readConnection);
        }

        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, AggregationTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD'),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}
