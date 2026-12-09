<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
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
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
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
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiApprovalTriagePrivacyAndSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        FakeApprovalSupport::migrateApprovalTables();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        PrivacyTestFixtures::reset();
    }

    protected function tearDown(): void
    {
        config(['tabula.approvals.scope_resolver' => null]);
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        PrivacyTestFixtures::reset();

        parent::tearDown();
    }

    public function test_zero_raw_pii_egress_even_with_allow_row_sample_masked_excluded_and_search(): void
    {
        $actor = new GenericUser(['id' => 50, 'name' => 'Reviewer Alice', 'email' => 'reviewer@corp.example']);
        $submitter = Customer::create([
            'name' => 'Secret Vendor Acme Corp',
            'email' => 'secret-vendor@acme-private.example',
            'country' => 'DE',
        ]);

        $order = Order::create([
            'customer_id' => $submitter->id,
            'order_number' => 'INV-SECRET-991',
            'status' => 'pending',
            'amount_cents' => 2500000,
            'currency' => 'USD',
            'notes' => 'CONFIDENTIAL_EXECUTIVE_MERGE_NOTES',
            'internal_secret' => 'DE89370400440532013000',
        ]);

        $chain = FakeApprovalChain::make('secure_chain')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
        PrivacyTestFixtures::$chain = $chain;

        $reqId = FakeApprovalSupport::seedPendingDbRequest($order, 'secure_chain', 'finance', [
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(6)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedApprovalStep($reqId, 'finance', GenericUser::class, '999', 'comment', [
            'comment' => 'PRIVATE_REJECTION_REASON_DO_NOT_LEAK',
            'break_glass_reason' => 'PRIVATE_OVERRIDE_RATIONALE',
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager);
        $fake = Tabula::fakeAi();

        Route::table('/secure-triage', PrivacyHardenedTriageTable::class)->name('secure.triage');

        $res = $this->actingAs($actor)->postJson('/secure-triage/ai/approval-triage', [
            'prompt' => 'Summarize overdue items over $10k',
            'state' => [
                'search' => 'SSN-999-00-1111',
                'filters' => ['status' => 'pending'],
            ],
        ])->assertOk();

        $res->assertJsonPath('pii_free_aggregates_only', true)
            ->assertJsonPath('metrics.pending_my_approval', 1);

        $fake->assertNoPiiSentInApprovalTriage([
            'INV-SECRET-991',
            'Secret Vendor Acme Corp',
            'secret-vendor@acme-private.example',
            'CONFIDENTIAL_EXECUTIVE_MERGE_NOTES',
            'DE89370400440532013000',
            'PRIVATE_REJECTION_REASON_DO_NOT_LEAK',
            'PRIVATE_OVERRIDE_RATIONALE',
            'SSN-999-00-1111',
            'Reviewer Alice',
            'reviewer@corp.example',
        ]);

        $fake->assertColumnExcludedFromSchema('notes')
            ->assertColumnExcludedFromSchema('internal_secret')
            ->assertFilterExcludedFromSchema('hidden_filter');

        $reqArray = $fake->lastApprovalTriageRequest()->toArray();
        $this->assertTrue($reqArray['active_state_summary']['has_active_search']);
        $this->assertArrayNotHasKey('search', $reqArray['active_state_summary']);
    }

    public function test_masked_or_excluded_explicit_amount_column_disables_amount_aggregation(): void
    {
        $actor = new GenericUser(['id' => 51]);
        $order = Order::create([
            'order_number' => 'ORD-MASK-1',
            'status' => 'pending',
            'amount_cents' => 500000,
            'currency' => 'USD',
            'internal_secret' => '999999',
        ]);

        PrivacyTestFixtures::$chain = FakeApprovalChain::make('masked_amt_chain')
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::seedPendingDbRequest($order, 'masked_amt_chain', 'finance');

        FakeApprovalSupport::activate(new FakeApprovalManager);
        $fake = Tabula::fakeAi();

        Route::table('/masked-amount-triage', MaskedAmountTriageTable::class)->name('masked.triage');

        $res = $this->actingAs($actor)->postJson('/masked-amount-triage/ai/approval-triage', ['state' => []])->assertOk();
        $res->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency', []);

        $fake->assertNoPiiSentInApprovalTriage(['999999']);
    }

    public function test_guest_embed_custom_auth_and_policy_gates_fail_closed(): void
    {
        $actor = new GenericUser(['id' => 52]);
        Order::create(['order_number' => 'ORD-AUTH-1', 'status' => 'pending', 'amount_cents' => 150000, 'currency' => 'USD']);

        PrivacyTestFixtures::$chain = FakeApprovalChain::make('auth_chain')
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);

        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        Route::table('/auth-triage', PrivacyHardenedTriageTable::class)->name('auth.triage');

        // Guest denied 403 + schema stripped.
        $this->getJson('/auth-triage')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null);

        $this->postJson('/auth-triage/ai/approval-triage', ['state' => []])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Public embed strips AI capabilities and endpoints completely.
        $signedEmbed = PrivacyHardenedTriageTable::signedEmbedUrl();
        $this->getJson($signedEmbed)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null);

        // Custom authorizeApprovalTriage closure denied -> 403.
        PrivacyTestFixtures::$allowTriage = false;
        AiApprovalBridge::flushRequestCache();
        $this->actingAs($actor)->postJson('/auth-triage/ai/approval-triage', ['state' => []])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');
        PrivacyTestFixtures::$allowTriage = true;

        // Laravel Policy aiApprovalTriage returning false -> 403.
        Route::table('/policy-triage', PolicyGatedTriageTable::class)->name('policy.triage');
        $this->actingAs($actor)->getJson('/policy-triage')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null);

        $this->actingAs($actor)->postJson('/policy-triage/ai/approval-triage', ['state' => []])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');
    }

    public function test_cross_tenant_isolation_and_handoff_token_replay_rejection(): void
    {
        $teamA = Team::create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $teamB = Team::create(['name' => 'Tenant B', 'slug' => 'tenant-b']);
        $actor = new GenericUser(['id' => 60]);

        $orderA = Order::create(['team_id' => $teamA->id, 'order_number' => 'TA-1', 'status' => 'pending', 'amount_cents' => 400000, 'currency' => 'USD']);
        $orderB = Order::create(['team_id' => $teamB->id, 'order_number' => 'TB-1', 'status' => 'pending', 'amount_cents' => 990000, 'currency' => 'EUR']);

        PrivacyTestFixtures::$chain = FakeApprovalChain::make('tenant_chain')
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);

        FakeApprovalSupport::seedPendingDbRequest($orderA, 'tenant_chain', 'finance', [
            'tenant_scope' => 'tenant:'.$teamA->id,
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(2)->toDateTimeString(),
        ]);
        FakeApprovalSupport::seedPendingDbRequest($orderB, 'tenant_chain', 'finance', [
            'tenant_scope' => 'tenant:'.$teamB->id,
            'stage_due_at' => CarbonImmutable::now('UTC')->subHours(10)->toDateTimeString(),
        ]);

        FakeApprovalSupport::activate(new FakeApprovalManager, static fn (): bool => true);
        Tabula::fakeAi();

        PrivacyTestFixtures::$currentTenant = 'tenant:'.$teamA->id;
        config(['tabula.approvals.scope_resolver' => static fn (): string => PrivacyTestFixtures::$currentTenant ?? '__global__']);

        Route::table('/tenant-triage', TenantScopedTriageTable::class)->name('tenant.triage');

        $resA = $this->actingAs($actor)->postJson('/tenant-triage/ai/approval-triage', ['state' => []])->assertOk();
        $resA->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.currency', 'USD')
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 4000);

        $tokenA = (string) $resA->json('handoff.triage_handoff_token');
        $targetQueryA = $resA->json('handoff.target_query');
        $this->assertStringStartsWith(AiTriageHandoffTokenCodec::PREFIX, $tokenA);

        // Switch active tenant to Tenant B and assert Tenant B metrics and Tenant A token rejection (403).
        PrivacyTestFixtures::$currentTenant = 'tenant:'.$teamB->id;
        AiApprovalBridge::flushRequestCache();

        $resB = $this->actingAs($actor)->postJson('/tenant-triage/ai/approval-triage', ['state' => []])->assertOk();
        $resB->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.currency', 'EUR')
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 9900);

        $reqB = Request::create('/tenant-triage/ai/action/propose', 'POST');
        $reqB->setUserResolver(static fn () => $actor);
        $table = new TenantScopedTriageTable;
        $config = $table->resolveConfig();

        try {
            $this->app->make(TableAiService::class)->verifyTriageHandoffProposal(
                table: $table,
                config: $config,
                aiConfig: $config->getAiConfig(),
                request: $reqB,
                handoffToken: $tokenA,
                targetQuery: $targetQueryA,
            );
            $this->fail('Expected InvalidAiTriageHandoffTokenException for cross-tenant token replay.');
        } catch (InvalidAiTriageHandoffTokenException $e) {
            $this->assertSame(403, $e->render($reqB)->getStatusCode());
            $this->assertSame('invalid_ai_triage_handoff_token', $e->render($reqB)->getData(true)['code']);
        }
    }

    public function test_drops_adversarial_hallucinated_filter_chips_strips_control_bytes_and_handles_protocol_errors(): void
    {
        $actor = new GenericUser(['id' => 61]);
        $order = Order::create(['order_number' => 'ORD-SAFE', 'status' => 'pending', 'amount_cents' => 120000, 'currency' => 'USD']);

        PrivacyTestFixtures::$chain = FakeApprovalChain::make('chip_security_chain')
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);
        FakeApprovalSupport::seedPendingDbRequest($order, 'chip_security_chain', 'finance');

        FakeApprovalSupport::activate(new FakeApprovalManager);
        $fake = Tabula::fakeAi()->respondWithApprovalTriage([
            'headline' => "Alert\x00 <b>Review Needed</b>",
            'bullets' => ["Bullet\x07 line"],
            'priority_callouts' => [
                [
                    'id' => 'c1',
                    'category' => 'sla_breach',
                    'severity' => 'critical',
                    'title' => "Overdue\x1B item",
                    'detail' => 'Check ASAP',
                    'metric' => '1',
                    'filter_chip_id' => 'dropped_chip_hidden',
                ],
                [
                    'id' => 'c2',
                    'category' => 'invalid_category',
                    'severity' => 'warning',
                    'title' => 'Should Drop',
                    'detail' => 'Invalid cat',
                    'metric' => null,
                    'filter_chip_id' => null,
                ],
            ],
            'filter_chips' => [
                [
                    'id' => 'proto_chip',
                    'label' => 'Evil',
                    'description' => 'Proto test',
                    'tone' => 'danger',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => ['__proto__' => ['polluted' => true]],
                ],
                [
                    'id' => 'dropped_chip_hidden',
                    'label' => 'Excluded Filter',
                    'description' => 'Hidden',
                    'tone' => 'warning',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => [
                        'filters' => ['hidden_filter' => 'secret'],
                        'tab' => 'unauthorized_tab',
                    ],
                ],
                [
                    'id' => 'safe_chip',
                    'label' => 'Pending Status',
                    'description' => 'Valid status slice',
                    'tone' => 'info',
                    'estimated_count' => 1,
                    'merge_mode' => 'merge',
                    'patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ]);

        Route::table('/chip-triage', PrivacyHardenedTriageTable::class)->name('chip.triage');
        Route::table('/without-ai-triage', PrivacyHardenedTriageTable::class)->name('without.ai_triage')->withoutAi();
        Route::table('/except-triage', PrivacyHardenedTriageTable::class)->name('except.triage')->except(['ai.approval_triage']);

        $this->assertFalse(Route::has('without.ai_triage.ai.approval_triage'));
        $this->assertFalse(Route::has('without.ai_triage.scoped.ai.approval_triage'));
        $this->assertFalse(Route::has('except.triage.ai.approval_triage'));

        // Contract mismatch -> 409.
        $this->actingAs($actor)->postJson('/chip-triage/ai/approval-triage', ['state' => []], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        // Validation errors -> 422.
        $this->actingAs($actor)->postJson('/chip-triage/ai/approval-triage', [
            'prompt' => str_repeat('a', 600),
            'state' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        $this->actingAs($actor)->postJson('/chip-triage/ai/approval-triage', [
            'force_refresh' => 'not-a-boolean',
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Sanitized chip filtering & control-byte stripping.
        $res = $this->actingAs($actor)->postJson('/chip-triage/ai/approval-triage', ['state' => []])->assertOk();
        $res->assertJsonPath('headline', 'Alert <b>Review Needed</b>')
            ->assertJsonPath('bullets.0', 'Bullet line')
            ->assertJsonPath('priority_callouts.0.title', 'Overdue item')
            ->assertJsonPath('priority_callouts.0.filter_chip_id', null)
            ->assertJsonPath('filter_chips.0.id', 'safe_chip');

        $this->assertCount(1, $res->json('priority_callouts'));
        $dropped = $res->json('dropped_fields');
        $this->assertContains('filter_chips.0.patch', $dropped);
        $this->assertContains('priority_callouts.1.category', $dropped);
        $this->assertNotEmpty(array_filter($dropped, static fn (string $f): bool => str_starts_with($f, 'filter_chips.1.')));

        // NullAiDriver fast-fail -> 503 with ZERO SQL queries against tabula_approval_requests.
        config(['tabula.ai.driver' => 'null']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($actor)->postJson('/chip-triage/ai/approval-triage', ['state' => []])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable');
        $nullQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], array_filter($nullQueries, static fn (array $q): bool => str_contains($q['query'], 'tabula_approval')));
    }

    public function test_octane_singleton_isolation_across_sequential_actors(): void
    {
        $actorA = new GenericUser(['id' => 70]);
        $actorB = new GenericUser(['id' => 71]);

        $order1 = Order::create(['customer_id' => 70, 'order_number' => 'OCT-1', 'status' => 'pending', 'amount_cents' => 300000, 'currency' => 'USD']);
        $order2 = Order::create(['customer_id' => 71, 'order_number' => 'OCT-2', 'status' => 'pending', 'amount_cents' => 500000, 'currency' => 'USD']);

        PrivacyTestFixtures::$chain = FakeApprovalChain::make('octane_chain')
            ->makerChecker(FakeMakerCheckerGuard::blockCreator('customer_id'))
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);

        FakeApprovalSupport::seedPendingDbRequest($order1, 'octane_chain', 'finance');
        FakeApprovalSupport::seedPendingDbRequest($order2, 'octane_chain', 'finance');

        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        Route::table('/octane-triage', PrivacyHardenedTriageTable::class)->name('octane.triage');

        // Actor A is blocked on order1 (customer_id=70), actionable on order2.
        $resA = $this->actingAs($actorA)->postJson('/octane-triage/ai/approval-triage', ['state' => []])->assertOk();
        $resA->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.blocked_by_maker_checker_count', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 5000);

        // Sequential request for Actor B on the same container singletons must NOT bleed Actor A metrics/cache.
        $resB = $this->actingAs($actorB)->postJson('/octane-triage/ai/approval-triage', ['state' => []])->assertOk();
        $resB->assertJsonPath('cached', false)
            ->assertJsonPath('metrics.pending_my_approval', 1)
            ->assertJsonPath('metrics.blocked_by_maker_checker_count', 1)
            ->assertJsonPath('metrics.amount_totals_by_currency.0.sum', 3000);
    }
}

final class PrivacyTestFixtures
{
    public static ?FakeApprovalChain $chain = null;

    public static bool $allowTriage = true;

    public static ?string $currentTenant = null;

    public static function reset(): void
    {
        self::$chain = null;
        self::$allowTriage = true;
        self::$currentTenant = null;
    }
}

final class PrivacyHardenedTriageTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->summarize(true)
                    ->allowRowSample(true)
                    ->excludeColumns(['notes'])
                    ->excludeFilters(['hidden_filter'])
                    ->approvalTriage(true, PrivacyTestFixtures::$chain)
                    ->authorizeApprovalTriage(static fn (): bool => PrivacyTestFixtures::$allowTriage)
                    ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                    ->maxPromptLength(300),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        $filters = [
            SelectFilter::make('status', 'Status')->options(['pending' => 'Pending', 'approved' => 'Approved']),
            SelectFilter::make('hidden_filter', 'Hidden')->options(['secret' => 'Secret']),
        ];

        if (PrivacyTestFixtures::$chain !== null) {
            $filters[] = FakeApprovalFilter::make('approval_status')->chain(PrivacyTestFixtures::$chain);
        }

        return $filters;
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
            TableTab::make('unauthorized_tab', 'Admin Only')->authorize(false),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval');

        if (PrivacyTestFixtures::$chain !== null) {
            $action->chain(PrivacyTestFixtures::$chain);
        }

        return [$action];
    }
}

final class MaskedAmountTriageTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, PrivacyTestFixtures::$chain)
                ->approvalTriageAmountColumn('internal_secret', divisor: 1, currencyColumn: null, defaultCurrency: 'USD'),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('internal_secret', 'Secret Amount')->component(MaskedTextCell::make()),
        ];
    }
}

final class TriageTestPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function aiApprovalTriage(mixed $user): bool
    {
        return false;
    }
}

final class PolicyGatedTriageTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(TriageTestPolicy::class)
            ->ai(
                AiConfig::make()
                    ->approvalTriage(true, PrivacyTestFixtures::$chain),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class TenantScopedTriageTable extends AbstractTable
{
    public function query(): Builder
    {
        $query = Order::query();

        if (PrivacyTestFixtures::$currentTenant !== null && str_starts_with(PrivacyTestFixtures::$currentTenant, 'tenant:')) {
            $teamId = (int) substr(PrivacyTestFixtures::$currentTenant, 7);
            $query->where('team_id', '=', $teamId);
        }

        return $query;
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true, PrivacyTestFixtures::$chain)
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

    public function filters(): array
    {
        return PrivacyTestFixtures::$chain !== null
            ? [FakeApprovalFilter::make('approval_status')->chain(PrivacyTestFixtures::$chain)]
            : [];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')->aiCallable(true);

        if (PrivacyTestFixtures::$chain !== null) {
            $action->chain(PrivacyTestFixtures::$chain);
        }

        return [$action];
    }
}
