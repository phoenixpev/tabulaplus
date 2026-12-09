<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\TableAiService;
use Tabula\Ai\Triage\AiTriageHandoffTokenCodec;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalAction;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalChain;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalFilter;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalManager;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStage;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalSupport;
use Tabula\Tests\Fixtures\Approvals\FakeMakerCheckerGuard;
use Tabula\Tests\Fixtures\Approvals\FakePendingApprovalTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiApprovalTriageHandoffTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'));
        TestSchema::migrate();
        FakeApprovalSupport::migrateApprovalTables();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        HandoffTestFixtures::reset();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        HandoffTestFixtures::reset();

        parent::tearDown();
    }

    public function test_triage_performs_zero_autonomous_mutations_and_supports_feat03_standalone_mode(): void
    {
        $actor = new GenericUser(['id' => 200]);
        $orderOverdue = Order::create(['order_number' => 'HND-OVERDUE', 'status' => 'pending', 'amount_cents' => 200000, 'currency' => 'USD']);
        $orderOnTime = Order::create(['order_number' => 'HND-ONTIME', 'status' => 'pending', 'amount_cents' => 100000, 'currency' => 'USD']);

        HandoffTestFixtures::$chain = FakeApprovalChain::make('standalone_chain')
            ->makerChecker(FakeMakerCheckerGuard::blockCreator('customer_id'))
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        FakeApprovalSupport::seedPendingDbRequest($orderOverdue, 'standalone_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(6)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedPendingDbRequest($orderOnTime, 'standalone_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->addHours(48)->toDateTimeString(),
        ]);

        // Standalone FEAT-03 without FEAT-14 enabled.
        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => false);
        Tabula::fakeAi();

        Route::table('/handoff-standalone', HandoffOrdersTable::class)->name('handoff.standalone');

        $beforeRequests = DB::table('tabula_approval_requests')->get()->toArray();
        $beforeSteps = DB::table('tabula_approval_steps')->count();

        $res = $this->actingAs($actor)->postJson('/handoff-standalone/ai/approval-triage', [
            'prompt' => 'Summarize overdue SLA breaches',
            'state' => [],
        ])->assertOk();

        // Zero DB mutations occurred.
        $this->assertEquals($beforeRequests, DB::table('tabula_approval_requests')->get()->toArray());
        $this->assertSame($beforeSteps, DB::table('tabula_approval_steps')->count());
        $this->assertSame('pending', $orderOverdue->fresh()->status);

        $res->assertJsonPath('handoff.mode', 'feat03_filter_and_select')
            ->assertJsonPath('handoff.action_key', 'review_approval')
            ->assertJsonPath('handoff.scope', 'bulk')
            ->assertJsonPath('handoff.allows_partial_failures', true)
            ->assertJsonPath('handoff.maker_checker_enforced', true)
            ->assertJsonPath('handoff.eligible_count_estimate', 1)
            ->assertJsonPath('handoff.triage_handoff_token', null)
            ->assertJsonPath('handoff.target_query.filters.approval_status', 'overdue');

        // Applying handoff target_query to standard GET endpoint returns strictly the overdue record.
        $filtered = $this->actingAs($actor)->getJson('/handoff-standalone?'.http_build_query($res->json('handoff.target_query')))->assertOk();
        $this->assertCount(1, $filtered->json('data'));
        $this->assertSame('HND-OVERDUE', $filtered->json('data.0.cells.order_number'));
    }

    public function test_feat14_handoff_token_minting_verification_tamper_expiry_and_revocation_checks(): void
    {
        $actor = new GenericUser(['id' => 210]);
        $otherActor = new GenericUser(['id' => 211]);
        $order = Order::create(['order_number' => 'HND-F14', 'status' => 'pending', 'amount_cents' => 350000, 'currency' => 'USD']);

        HandoffTestFixtures::$chain = FakeApprovalChain::make('feat14_chain')
            ->makerChecker(FakeMakerCheckerGuard::blockCreator('customer_id'))
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);
        HandoffTestFixtures::$aiCallable = true;

        FakeApprovalSupport::seedPendingDbRequest($order, 'feat14_chain', 'finance');
        FakeApprovalSupport::activate(new FakeApprovalManager, static fn ($t, $c, $ai, $req, $action): bool => $action->isAiCallable());
        Tabula::fakeAi();

        Route::table('/handoff-feat14', HandoffOrdersTable::class)->name('handoff.feat14');
        Route::table('/handoff-other-table', AlternateHandoffOrdersTable::class)->name('handoff.other');

        $res = $this->actingAs($actor)->postJson('/handoff-feat14/ai/approval-triage', ['state' => []])->assertOk();
        $token = (string) $res->json('handoff.triage_handoff_token');
        $targetQuery = $res->json('handoff.target_query');

        $res->assertJsonPath('handoff.mode', 'feat14_confirm_modal')
            ->assertJsonPath('handoff.eligible_count_estimate', 1);
        $this->assertStringStartsWith(AiTriageHandoffTokenCodec::PREFIX, $token);

        $service = $this->app->make(TableAiService::class);
        $table = new HandoffOrdersTable;
        $config = $table->resolveConfig();

        // 1. Valid verification leaves decision null for explicit human choice.
        $req = Request::create('/handoff-feat14/ai/action/propose', 'POST');
        $req->setUserResolver(static fn () => $actor);

        $verified = $service->verifyTriageHandoffProposal($table, $config, $config->getAiConfig(), $req, $token, $targetQuery);
        $this->assertSame('feat14_chain', $verified['chain_key']);
        $this->assertSame('review_approval', $verified['action_key']);
        $this->assertNull($verified['decision']);

        // 2. Modified target_query -> 403 invalid_ai_triage_handoff_token.
        $tamperedQuery = array_merge($targetQuery, ['tab' => 'all']);
        $this->assertRejectsTriageToken(fn () => $service->verifyTriageHandoffProposal($table, $config, $config->getAiConfig(), $req, $token, $tamperedQuery), $req);

        // 3. Cross-actor replay -> 403 invalid_ai_triage_handoff_token.
        $otherReq = Request::create('/handoff-feat14/ai/action/propose', 'POST');
        $otherReq->setUserResolver(static fn () => $otherActor);
        $this->assertRejectsTriageToken(fn () => $service->verifyTriageHandoffProposal($table, $config, $config->getAiConfig(), $otherReq, $token, $targetQuery), $otherReq);

        // 4. Cross-table replay -> 403 invalid_ai_triage_handoff_token.
        $otherTable = new AlternateHandoffOrdersTable;
        $otherConfig = $otherTable->resolveConfig();
        $this->assertRejectsTriageToken(fn () => $service->verifyTriageHandoffProposal($otherTable, $otherConfig, $otherConfig->getAiConfig(), $req, $token, $targetQuery), $req);

        // 5. Expired token (default TTL 300s) -> 403 invalid_ai_triage_handoff_token.
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds(305));
        $this->assertRejectsTriageToken(fn () => $service->verifyTriageHandoffProposal($table, $config, $config->getAiConfig(), $req, $token, $targetQuery), $req);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'));

        // 6. Revoking aiCallable(false) -> 403 AuthorizationException.
        HandoffTestFixtures::$aiCallable = false;
        AiApprovalBridge::flushRequestCache();
        $revokedReq = Request::create('/handoff-feat14/ai/action/propose', 'POST');
        $revokedReq->setUserResolver(static fn () => $actor);
        try {
            $service->verifyTriageHandoffProposal($table, $config, $config->getAiConfig(), $revokedReq, $token, $targetQuery);
            $this->fail('Expected AuthorizationException after revoking aiCallable(false).');
        } catch (AuthorizationException $e) {
            $this->assertInstanceOf(AuthorizationException::class, $e);
        }
    }

    public function test_zero_actionable_items_returns_null_handoff(): void
    {
        $actor = new GenericUser(['id' => 220]);
        $selfCreated = Order::create(['customer_id' => 220, 'order_number' => 'HND-NONE', 'status' => 'pending', 'amount_cents' => 100000, 'currency' => 'USD']);

        HandoffTestFixtures::$chain = FakeApprovalChain::make('zero_actionable_chain')
            ->makerChecker(FakeMakerCheckerGuard::blockCreator('customer_id'))
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);
        HandoffTestFixtures::$aiCallable = true;

        FakeApprovalSupport::seedPendingDbRequest($selfCreated, 'zero_actionable_chain', 'finance');
        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => true);
        Tabula::fakeAi();

        Route::table('/handoff-zero', HandoffOrdersTable::class)->name('handoff.zero');

        $res = $this->actingAs($actor)->postJson('/handoff-zero/ai/approval-triage', ['state' => []])->assertOk();
        $res->assertJsonPath('metrics.pending_my_approval', 0)
            ->assertJsonPath('metrics.blocked_by_maker_checker_count', 1)
            ->assertJsonPath('handoff', null);
    }

    public function test_scoped_sub_table_triage_endpoint_and_token_scope_isolation(): void
    {
        $actor = new GenericUser(['id' => 230]);
        $orderA = Order::create(['order_number' => 'PAR-A', 'status' => 'pending', 'amount_cents' => 10000, 'currency' => 'USD']);
        $orderB = Order::create(['order_number' => 'PAR-B', 'status' => 'pending', 'amount_cents' => 10000, 'currency' => 'USD']);

        $itemA = $orderA->items()->create(['sku' => 'SKU-SUB-A', 'qty' => 2]);
        $itemB = $orderB->items()->create(['sku' => 'SKU-SUB-B', 'qty' => 5]);

        $subChain = FakeApprovalChain::make('sub_item_chain')
            ->stages([FakeApprovalStage::make('ops', 'Ops')->authorize(static fn (): bool => true)]);
        HandoffTestFixtures::$subChain = $subChain;

        FakeApprovalSupport::seedPendingDbRequest($itemA, 'sub_item_chain', 'ops');
        FakeApprovalSupport::seedPendingDbRequest($itemB, 'sub_item_chain', 'ops');

        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => true);
        Tabula::fakeAi();

        Route::table('/parent-triage-orders', ParentWithApprovalSubTable::class)->name('parent.triage_orders');

        $parentRes = $this->actingAs($actor)->getJson('/parent-triage-orders')->assertOk();
        $rowKeyA = (string) $parentRes->json('data.0._key');

        $detail = $this->actingAs($actor)->getJson("/parent-triage-orders/row/{$rowKeyA}/details")->assertOk();
        $subEndpoint = (string) $detail->json('sub_tables.items.endpoints.ai_approval_triage');

        $this->assertStringContainsString('/scoped/tb_sc_', $subEndpoint);
        $this->assertStringEndsWith('/ai/approval-triage', $subEndpoint);

        // Sub-table triage evaluates ONLY orderA's item (1 actionable, never leaking orderB's item).
        $subTriage = $this->actingAs($actor)->postJson($subEndpoint, ['state' => []])->assertOk();
        $subTriage->assertJsonPath('chain_key', 'sub_item_chain')
            ->assertJsonPath('metrics.pending_my_approval', 1);

        $subToken = (string) $subTriage->json('handoff.triage_handoff_token');
        $subTargetQuery = $subTriage->json('handoff.target_query');
        $this->assertStringStartsWith(AiTriageHandoffTokenCodec::PREFIX, $subToken);

        // Replaying the sub-table token against the un-scoped standalone table MUST fail (different routeScope AAD).
        HandoffTestFixtures::$chain = $subChain;
        HandoffTestFixtures::$aiCallable = true;
        $standalone = new HandoffOrdersTable;
        $req = Request::create('/parent-triage-orders', 'POST');
        $req->setUserResolver(static fn () => $actor);

        $this->assertRejectsTriageToken(
            fn () => $this->app->make(TableAiService::class)->verifyTriageHandoffProposal(
                $standalone,
                $standalone->resolveConfig(),
                $standalone->resolveConfig()->getAiConfig(),
                $req,
                $subToken,
                $subTargetQuery,
            ),
            $req,
        );
    }

    public function test_handoff_resolves_canonical_baseline_chips_despite_driver_dedup_or_cap_and_unsets_null_patch_keys(): void
    {
        $actor = new GenericUser(['id' => 240]);
        $overdueOrder = Order::create(['order_number' => 'CAN-OVR', 'status' => 'pending', 'amount_cents' => 1500000, 'currency' => 'USD']);
        $onTimeOrder = Order::create(['order_number' => 'CAN-OK', 'status' => 'pending', 'amount_cents' => 200000, 'currency' => 'USD']);

        HandoffTestFixtures::$chain = FakeApprovalChain::make('canonical_handoff_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        HandoffTestFixtures::$aiCallable = true;

        FakeApprovalSupport::seedPendingDbRequest($overdueOrder, 'canonical_handoff_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(8)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedPendingDbRequest($onTimeOrder, 'canonical_handoff_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->addHours(48)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => true);
        Route::table('/handoff-canonical', HandoffCanonicalEdgeTable::class)->name('handoff.canonical');

        // 1. Driver proposes identical overdue patch under custom ID "gem_overdue" (deduped against chip_overdue_mine).
        $fake = Tabula::fakeAi()->respondWithApprovalTriage([
            'headline' => '1 overdue item.',
            'bullets' => [],
            'priority_callouts' => [],
            'filter_chips' => [
                [
                    'id' => 'gem_overdue',
                    'label' => 'Overdue Queue',
                    'description' => 'Overdue SLA items',
                    'tone' => 'danger',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => [
                        'tab' => 'pending_my_approval',
                        'filters' => ['approval_status' => 'overdue'],
                    ],
                ],
            ],
        ]);

        $dedupRes = $this->actingAs($actor)->postJson('/handoff-canonical/ai/approval-triage', [
            'prompt' => 'Show overdue items',
            'state' => [],
        ])->assertOk();

        // chip_overdue_mine was deduplicated from filter_chips in favor of gem_overdue,
        // yet handoff MUST still resolve overdue targeting, count, and CTA label.
        $chipIds = array_column($dedupRes->json('filter_chips'), 'id');
        $this->assertContains('gem_overdue', $chipIds);
        $this->assertNotContains('chip_overdue_mine', $chipIds);
        $dedupRes->assertJsonPath('handoff.eligible_count_estimate', 1)
            ->assertJsonPath('handoff.cta_label', 'Review 1 Overdue Item…')
            ->assertJsonPath('handoff.target_query.tab', 'pending_my_approval')
            ->assertJsonPath('handoff.target_query.filters.approval_status', 'overdue');

        // 2. Driver fills all 6 UI chip slots with unrelated filter chips so zero baseline chips enter filter_chips.
        $sixUnrelatedChips = [];
        for ($i = 1; $i <= 6; $i++) {
            $sixUnrelatedChips[] = [
                'id' => "driver_chip_{$i}",
                'label' => "Range {$i}",
                'description' => "Custom slice {$i}",
                'tone' => 'neutral',
                'estimated_count' => 1,
                'merge_mode' => 'merge',
                'patch' => ['filters' => ['amount_cents' => ['min' => $i * 100]]],
            ];
        }

        $fake->respondWithApprovalTriage([
            'headline' => '6 custom chips returned.',
            'bullets' => [],
            'priority_callouts' => [],
            'filter_chips' => $sixUnrelatedChips,
        ]);

        // Overdue prompt still resolves canonical chip_overdue_mine!
        $cappedOverdue = $this->actingAs($actor)->postJson('/handoff-canonical/ai/approval-triage', [
            'prompt' => 'Review overdue items',
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $this->assertCount(6, $cappedOverdue->json('filter_chips'));
        $cappedOverdue->assertJsonPath('handoff.eligible_count_estimate', 1)
            ->assertJsonPath('handoff.cta_label', 'Review 1 Overdue Item…')
            ->assertJsonPath('handoff.target_query.tab', 'pending_my_approval')
            ->assertJsonPath('handoff.target_query.filters.approval_status', 'overdue');

        // Amount threshold prompt still resolves canonical chip_prompt_threshold!
        $cappedThreshold = $this->actingAs($actor)->postJson('/handoff-canonical/ai/approval-triage', [
            'prompt' => 'Show items over $10k',
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $cappedThreshold->assertJsonPath('handoff.eligible_count_estimate', 1)
            ->assertJsonPath('handoff.cta_label', 'Review 1 Matching Item…')
            ->assertJsonPath('handoff.target_query.tab', 'pending_my_approval')
            ->assertJsonPath('handoff.target_query.filters.amount_cents.min', 1000000);

        // General prompt still resolves canonical chip_pending_mine!
        $cappedPending = $this->actingAs($actor)->postJson('/handoff-canonical/ai/approval-triage', [
            'prompt' => '',
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();
        $cappedPending->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query.tab', 'pending_my_approval');

        // 3. Explicit null clearing in handoff patch unsets existing state keys (e.g. tab: null, filters.status: null).
        AiApprovalBridge::flushRequestCache();
        Route::table('/handoff-clear-nulls', HandoffNullClearingTable::class)->name('handoff.clear_nulls');

        $fake->respondWithApprovalTriage([
            'headline' => 'Clear existing tab and status filter.',
            'bullets' => [],
            'priority_callouts' => [],
            'filter_chips' => [
                [
                    'id' => 'clear_tab_and_filter',
                    'label' => 'Clear Tab & Status',
                    'description' => 'Reset active tab and status filter',
                    'tone' => 'info',
                    'estimated_count' => 2,
                    'merge_mode' => 'merge',
                    'patch' => [
                        'tab' => null,
                        'filters' => ['status' => null],
                    ],
                ],
            ],
        ]);

        $cleared = $this->actingAs($actor)->postJson('/handoff-clear-nulls/ai/approval-triage', [
            'state' => [
                'tab' => 'all',
                'search' => 'urgent',
                'filters' => ['status' => 'pending'],
            ],
        ])->assertOk();

        $targetQuery = $cleared->json('handoff.target_query');
        $this->assertIsArray($targetQuery);
        $this->assertArrayNotHasKey('tab', $targetQuery);
        $this->assertArrayNotHasKey('filters', $targetQuery);
        $this->assertSame('urgent', $targetQuery['search'] ?? null);
    }

    public function test_overdue_prompt_falls_back_to_pending_mine_when_table_has_no_approval_filter_or_lacks_overdue_option(): void
    {
        $actor = new GenericUser(['id' => 250]);
        $overdueOrder = Order::create(['order_number' => 'NO-OVR-1', 'status' => 'pending', 'amount_cents' => 200000, 'currency' => 'USD']);
        $onTimeOrder = Order::create(['order_number' => 'NO-OVR-2', 'status' => 'pending', 'amount_cents' => 100000, 'currency' => 'USD']);

        HandoffTestFixtures::$chain = FakeApprovalChain::make('no_overdue_filter_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        HandoffTestFixtures::$aiCallable = true;

        FakeApprovalSupport::seedPendingDbRequest($overdueOrder, 'no_overdue_filter_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(6)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedPendingDbRequest($onTimeOrder, 'no_overdue_filter_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->addHours(48)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => true);
        $fake = Tabula::fakeAi();

        Route::table('/handoff-tab-no-filter', HandoffTabOnlyNoFilterTable::class)->name('handoff.tab_no_filter');
        Route::table('/handoff-tab-filter-no-overdue', HandoffTabAndFilterWithoutOverdueTable::class)->name('handoff.tab_filter_no_overdue');
        Route::table('/handoff-filter-no-overdue-no-tab', HandoffFilterWithoutOverdueNoTabTable::class)->name('handoff.filter_no_overdue_no_tab');

        // 1. Table has TableTab::pendingMyApproval() and NO ApprovalFilter when overdueSlaCount > 0.
        $resNoFilter = $this->actingAs($actor)->postJson('/handoff-tab-no-filter/ai/approval-triage', [
            'prompt' => 'Summarize overdue SLA breaches',
            'state' => [],
        ])->assertOk();

        $resNoFilter->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.pending_my_approval', 2)
            ->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query', ['tab' => 'pending_my_approval']);

        $chipsNoFilter = collect($resNoFilter->json('filter_chips'))->keyBy('id');
        $this->assertFalse($chipsNoFilter->has('chip_overdue_mine'));
        $this->assertTrue($chipsNoFilter->has('chip_pending_mine'));
        $this->assertSame(2, $chipsNoFilter['chip_pending_mine']['estimated_count']);
        $this->assertSame(['tab' => 'pending_my_approval'], $chipsNoFilter['chip_pending_mine']['patch']);

        // 2. Even if AI driver tries to emit chip_overdue_mine, handoff ignores it when canonical chip_overdue_mine is absent.
        $fake->respondWithApprovalTriage([
            'headline' => '1 overdue item.',
            'bullets' => [],
            'priority_callouts' => [],
            'filter_chips' => [
                [
                    'id' => 'chip_overdue_mine',
                    'label' => 'Spoofed Overdue Chip',
                    'description' => 'Non-overdue patch',
                    'tone' => 'danger',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => ['tab' => 'pending_my_approval'],
                ],
            ],
        ]);

        $resDriverSpoof = $this->actingAs($actor)->postJson('/handoff-tab-no-filter/ai/approval-triage', [
            'prompt' => 'Focus on overdue items',
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();

        $resDriverSpoof->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query', ['tab' => 'pending_my_approval']);

        // 3. Table has TableTab::pendingMyApproval() + ApprovalFilter lacking an 'overdue' option.
        Tabula::fakeAi();
        $resTabAndFilter = $this->actingAs($actor)->postJson('/handoff-tab-filter-no-overdue/ai/approval-triage', [
            'prompt' => 'Summarize overdue SLA breaches',
            'state' => [],
        ])->assertOk();

        $resTabAndFilter->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.pending_my_approval', 2)
            ->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query.tab', 'pending_my_approval');
        $this->assertNull($resTabAndFilter->json('handoff.target_query.filters.approval_status'));

        $chipsTabAndFilter = collect($resTabAndFilter->json('filter_chips'))->keyBy('id');
        $this->assertFalse($chipsTabAndFilter->has('chip_overdue_mine'));
        $this->assertTrue($chipsTabAndFilter->has('chip_pending_mine'));

        // 4. Table has no tab + ApprovalFilter lacking an 'overdue' option (falls back to pending_my_approval filter).
        $resFilterOnly = $this->actingAs($actor)->postJson('/handoff-filter-no-overdue-no-tab/ai/approval-triage', [
            'prompt' => 'Summarize overdue SLA breaches',
            'state' => [],
        ])->assertOk();

        $resFilterOnly->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.pending_my_approval', 2)
            ->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query', ['filters' => ['approval_status' => 'pending_my_approval']]);

        $chipsFilterOnly = collect($resFilterOnly->json('filter_chips'))->keyBy('id');
        $this->assertFalse($chipsFilterOnly->has('chip_overdue_mine'));
        $this->assertTrue($chipsFilterOnly->has('chip_pending_mine'));
        $this->assertSame(['filters' => ['approval_status' => 'pending_my_approval']], $chipsFilterOnly['chip_pending_mine']['patch']);
    }

    public function test_driver_spoofed_overdue_or_threshold_chips_cannot_bind_canonical_estimates_without_tab_or_filter(): void
    {
        $actor = new GenericUser(['id' => 260]);
        $overdueOrder = Order::create(['order_number' => 'NO-TAB-OVR', 'status' => 'pending', 'amount_cents' => 1500000, 'currency' => 'USD']);
        $onTimeOrder = Order::create(['order_number' => 'NO-TAB-OK', 'status' => 'pending', 'amount_cents' => 200000, 'currency' => 'USD']);

        HandoffTestFixtures::$chain = FakeApprovalChain::make('no_tab_or_filter_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        HandoffTestFixtures::$aiCallable = true;

        FakeApprovalSupport::seedPendingDbRequest($overdueOrder, 'no_tab_or_filter_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(6)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedPendingDbRequest($onTimeOrder, 'no_tab_or_filter_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->addHours(48)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => true);
        $fake = Tabula::fakeAi();

        Route::table('/handoff-no-tab-no-filter', HandoffNoApprovalTabOrFilterTable::class)->name('handoff.no_tab_no_filter');

        // 1. Driver emits chip_overdue_mine with a non-overdue filter patch when canonical chip_overdue_mine is absent.
        $fake->respondWithApprovalTriage([
            'headline' => '1 overdue item.',
            'bullets' => [],
            'priority_callouts' => [],
            'filter_chips' => [
                [
                    'id' => 'chip_overdue_mine',
                    'label' => 'Spoofed Overdue Chip',
                    'description' => 'Non-overdue status filter',
                    'tone' => 'danger',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ]);

        $resOverdueSpoof = $this->actingAs($actor)->postJson('/handoff-no-tab-no-filter/ai/approval-triage', [
            'prompt' => 'Focus on overdue items',
            'state' => [],
        ])->assertOk();

        $resOverdueSpoof->assertJsonPath('metrics.overdue_sla_count', 1)
            ->assertJsonPath('metrics.pending_my_approval', 2)
            ->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query', ['filters' => ['status' => 'pending']]);

        // 2. Driver emits chip_prompt_threshold with spoofed estimated_count when no amount range filter exists.
        $fake->respondWithApprovalTriage([
            'headline' => 'Matching high-value items.',
            'bullets' => [],
            'priority_callouts' => [],
            'filter_chips' => [
                [
                    'id' => 'chip_prompt_threshold',
                    'label' => 'Spoofed Threshold Chip',
                    'description' => 'Arbitrary estimated_count with status filter',
                    'tone' => 'warning',
                    'estimated_count' => 99,
                    'merge_mode' => 'merge',
                    'patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ]);

        $resThresholdSpoof = $this->actingAs($actor)->postJson('/handoff-no-tab-no-filter/ai/approval-triage', [
            'prompt' => 'Show items over $10k',
            'state' => [],
            'force_refresh' => true,
        ])->assertOk();

        $resThresholdSpoof->assertJsonPath('metrics.pending_my_approval', 2)
            ->assertJsonPath('handoff.eligible_count_estimate', 2)
            ->assertJsonPath('handoff.cta_label', 'Review 2 Pending Items…')
            ->assertJsonPath('handoff.target_query', ['filters' => ['status' => 'pending']]);
    }

    private function assertRejectsTriageToken(callable $fn, Request $request): void
    {
        try {
            $fn();
            $this->fail('Expected InvalidAiTriageHandoffTokenException.');
        } catch (InvalidAiTriageHandoffTokenException $e) {
            $resp = $e->render($request);
            $this->assertSame(403, $resp->getStatusCode());
            $this->assertSame('invalid_ai_triage_handoff_token', $resp->getData(true)['code']);
        }
    }
}

final class HandoffTestFixtures
{
    public static ?FakeApprovalChain $chain = null;

    public static ?FakeApprovalChain $subChain = null;

    public static bool $aiCallable = false;

    public static function reset(): void
    {
        self::$chain = null;
        self::$subChain = null;
        self::$aiCallable = false;
    }
}

final class HandoffOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageHandoffTtlSeconds(300),
        );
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
        return HandoffTestFixtures::$chain !== null
            ? [FakeApprovalFilter::make('approval_status')->chain(HandoffTestFixtures::$chain)]
            : [];
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class AlternateHandoffOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()->approvalTriage(true, HandoffTestFixtures::$chain),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')->aiCallable(true);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class ScopedOrderItemsApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()->approvalTriage(true, HandoffTestFixtures::$subChain),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU'),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')->aiCallable(true);

        if (HandoffTestFixtures::$subChain !== null) {
            $action->chain(HandoffTestFixtures::$subChain);
        }

        return [$action];
    }
}

final class ParentWithApprovalSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', ScopedOrderItemsApprovalTable::class);
        });
    }
}

final class HandoffCanonicalEdgeTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageHandoffTtlSeconds(300),
        );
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

        if (HandoffTestFixtures::$chain !== null) {
            $filters[] = FakeApprovalFilter::make('approval_status')->chain(HandoffTestFixtures::$chain);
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
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class HandoffNullClearingTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageHandoffTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All Orders'),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class HandoffTabOnlyNoFilterTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageHandoffTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class HandoffTabAndFilterWithoutOverdueTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageHandoffTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function filters(): array
    {
        if (HandoffTestFixtures::$chain === null) {
            return [];
        }

        return [
            FakeApprovalFilter::make('approval_status')
                ->chain(HandoffTestFixtures::$chain)
                ->options([
                    'pending_my_approval' => 'Pending My Approval',
                    'pending_any' => 'Any Pending',
                ]),
        ];
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class HandoffFilterWithoutOverdueNoTabTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageHandoffTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function filters(): array
    {
        if (HandoffTestFixtures::$chain === null) {
            return [];
        }

        return [
            FakeApprovalFilter::make('approval_status')
                ->chain(HandoffTestFixtures::$chain)
                ->options([
                    'pending_my_approval' => 'Pending My Approval',
                    'pending_any' => 'Any Pending',
                ]),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}

final class HandoffNoApprovalTabOrFilterTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, HandoffTestFixtures::$chain)
                ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                ->approvalTriageHandoffTtlSeconds(300),
        );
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
        return [
            SelectFilter::make('status', 'Status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')
            ->allowPartialFailures(true)
            ->aiCallable(HandoffTestFixtures::$aiCallable);

        if (HandoffTestFixtures::$chain !== null) {
            $action->chain(HandoffTestFixtures::$chain);
        }

        return [$action];
    }
}
