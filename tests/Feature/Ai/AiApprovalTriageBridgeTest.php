<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\Triage\AiApprovalTriageAggregator;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalAction;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalChain;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalFilter;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalManager;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalPlugin;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStage;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStatusCell;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalSupport;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiApprovalTriageBridgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        FakeApprovalSupport::migrateApprovalTables();
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        BridgeTestFixtures::reset();
    }

    protected function tearDown(): void
    {
        AiApprovalBridge::resetForTesting();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        BridgeTestFixtures::reset();

        parent::tearDown();
    }

    public function test_unavailable_feat03_bridge_forces_noop_zero_queries_and_preserves_schema_hash(): void
    {
        $actor = new GenericUser(['id' => 10, 'roles' => ['finance']]);
        Order::create(['order_number' => 'ORD-100', 'status' => 'pending', 'amount_cents' => 50000, 'currency' => 'USD']);

        $fake = Tabula::fakeAi();
        AiApprovalBridge::fakeUnavailable(true);

        Route::table('/triage-absent-baseline', BridgeDisabledTriageTable::class)->name('triage.absent_baseline');
        Route::table('/triage-absent-optin', BridgeExplicitOptInTable::class)->name('triage.absent_optin');

        $baseline = $this->actingAs($actor)->getJson('/triage-absent-baseline')->assertOk();
        $optInWhenAbsent = $this->actingAs($actor)->getJson('/triage-absent-optin')->assertOk();

        $optInWhenAbsent
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null)
            ->assertJsonMissingPath('schema.ai.approval_triage')
            ->assertJsonMissingPath('schema.ai.approval_triage_chain_key')
            ->assertJsonMissingPath('schema.ai.approval_triage_handoff_mode')
            ->assertJsonMissingPath('schema.ai.approval_triage_example_prompts');

        // Schema hash and AI schema hash remain invariant when FEAT-03 is absent.
        $this->assertSame($baseline->json('schema_hash'), $optInWhenAbsent->json('schema_hash'));

        $sanitizer = $this->app->make(AiSchemaSanitizer::class);
        $baseReq = Request::create('/triage-absent-baseline', 'GET');
        $baseReq->setUserResolver(static fn () => $actor);
        $baseTable = new BridgeDisabledTriageTable;
        $optTable = new BridgeExplicitOptInTable;

        $this->assertSame(
            $sanitizer->buildSchema($baseTable, $baseTable->resolveConfig(), $baseTable->resolveConfig()->getAiConfig(), $baseReq)->schemaHash,
            $sanitizer->buildSchema($optTable, $optTable->resolveConfig(), $optTable->resolveConfig()->getAiConfig(), $baseReq)->schemaHash,
        );

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($actor)->postJson('/triage-absent-optin/ai/approval-triage', [
            'prompt' => 'Show overdue items',
            'state' => [],
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $approvalQueries = array_filter(
            $queries,
            static fn (array $q): bool => str_contains($q['query'], 'tabula_approval'),
        );

        $this->assertSame([], $approvalQueries);
        $this->assertSame([], $fake->approvalTriageRequests());
    }

    public function test_disabled_triage_has_zero_overhead_and_does_not_resolve_triage_aggregator(): void
    {
        $actor = new GenericUser(['id' => 11, 'roles' => ['finance']]);
        Order::create(['order_number' => 'ORD-200', 'status' => 'pending', 'amount_cents' => 90000, 'currency' => 'USD']);

        FakeApprovalSupport::activate(new FakeApprovalManager);
        $fake = Tabula::fakeAi()
            ->respondWithQuery(new AiQueryDriverResponse(proposedState: ['filters' => ['status' => 'pending']], explanation: 'Pending orders.', confidence: 1.0))
            ->respondWithSummary(new AiSummaryDriverResponse(headline: 'Orders ok.', bullets: []));

        BridgeTestFixtures::$chain = FakeApprovalChain::make('expense_approval')
            ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);

        Route::table('/triage-off', BridgeDisabledTriageTable::class)->name('triage.off');

        $res = $this->actingAs($actor)->getJson('/triage-off')->assertOk();
        $res->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null)
            ->assertJsonMissingPath('schema.ai.approval_triage');

        $this->assertFalse($this->app->resolved(AiApprovalTriageAggregator::class));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($actor)->postJson('/triage-off/set', [
            'operation' => 'reset_preferences',
        ])->assertOk();
        $this->actingAs($actor)->postJson('/triage-off/ai/query', ['prompt' => 'all orders', 'state' => []])->assertOk();
        $this->actingAs($actor)->postJson('/triage-off/ai/summarize', ['state' => []])->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $approvalQueries = array_filter(
            $queries,
            static fn (array $q): bool => str_contains($q['query'], 'tabula_approval'),
        );
        $this->assertSame([], $approvalQueries);
        $this->assertSame([], $fake->approvalTriageRequests());

        $this->actingAs($actor)->postJson('/triage-off/ai/approval-triage', ['state' => []])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_returns_404_when_table_has_no_chain_or_uses_null_approval_store(): void
    {
        $actor = new GenericUser(['id' => 12, 'roles' => ['finance']]);

        // 1. FEAT-03 installed, opt-in enabled, NO chain on table.
        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        Route::table('/triage-no-chain', BridgeNoChainOptInTable::class)->name('triage.no_chain');

        $this->actingAs($actor)->getJson('/triage-no-chain')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null);

        $this->actingAs($actor)->postJson('/triage-no-chain/ai/approval-triage', ['state' => []])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // 2. Chain configured, but resolves to NullApprovalStore.
        AiApprovalBridge::flushRequestCache();
        BridgeTestFixtures::$chain = FakeApprovalChain::make('null_store_chain')
            ->storeDriver('null')
            ->stages([FakeApprovalStage::make('finance')->authorize(static fn (): bool => true)]);

        Route::table('/triage-null-store', BridgeExplicitOptInTable::class)->name('triage.null_store');

        $this->actingAs($actor)->getJson('/triage-null-store')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_approval_triage', false)
            ->assertJsonPath('endpoints.ai_approval_triage', null);

        $this->actingAs($actor)->postJson('/triage-null-store/ai/approval-triage', ['state' => []])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_auto_discovers_chain_from_all_five_sources_and_emits_wire_metadata(): void
    {
        $actor = new GenericUser(['id' => 13]);
        FakeApprovalSupport::activate(new FakeApprovalManager);
        Tabula::fakeAi();

        $stage = FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true);

        $cases = [
            'explicit' => [
                'uri' => '/disc-explicit',
                'class' => BridgeExplicitOptInTable::class,
                'chain_key' => 'chain_explicit',
            ],
            'table_plugin' => [
                'uri' => '/disc-plugin',
                'class' => BridgePluginTable::class,
                'chain_key' => 'chain_table_plugin',
            ],
            'action_in_group' => [
                'uri' => '/disc-action',
                'class' => BridgeActionGroupTable::class,
                'chain_key' => 'chain_action',
            ],
            'approval_filter' => [
                'uri' => '/disc-filter',
                'class' => BridgeFilterTable::class,
                'chain_key' => 'chain_filter',
            ],
            'status_cell' => [
                'uri' => '/disc-cell',
                'class' => BridgeStatusCellTable::class,
                'chain_key' => 'chain_cell',
            ],
        ];

        foreach ($cases as $name => $case) {
            AiApprovalBridge::flushRequestCache();
            BridgeTestFixtures::$chain = FakeApprovalChain::make($case['chain_key'])->stages([$stage]);
            Route::table($case['uri'], $case['class'])->name("triage.disc.{$name}");

            $res = $this->actingAs($actor)->getJson($case['uri'])->assertOk();
            $res->assertJsonPath('schema.capabilities.ai_approval_triage', true)
                ->assertJsonPath('schema.ai.approval_triage', true)
                ->assertJsonPath('schema.ai.approval_triage_chain_key', $case['chain_key'])
                ->assertJsonPath('schema.ai.approval_triage_example_prompts.0', 'Show overdue approvals');

            $endpoint = $res->json('endpoints.ai_approval_triage');
            $this->assertIsString($endpoint);
            $this->assertStringEndsWith("{$case['uri']}/ai/approval-triage", $endpoint);

            $triageRes = $this->actingAs($actor)->postJson($endpoint, ['state' => []])->assertOk();
            $triageRes->assertJsonPath('chain_key', $case['chain_key'])
                ->assertJsonPath('pii_free_aggregates_only', true);
        }

        // Also verify global config('tabula.plugins') discovery.
        AiApprovalBridge::flushRequestCache();
        $globalChain = FakeApprovalChain::make('chain_global_plugin')->stages([$stage]);
        config(['tabula.plugins' => [new FakeApprovalPlugin($globalChain)]]);
        Route::table('/disc-global-plugin', BridgeNoChainOptInTable::class)->name('triage.disc.global_plugin');

        $globalRes = $this->actingAs($actor)->getJson('/disc-global-plugin')->assertOk();
        $globalRes->assertJsonPath('schema.capabilities.ai_approval_triage', true)
            ->assertJsonPath('schema.ai.approval_triage_chain_key', 'chain_global_plugin');
        config(['tabula.plugins' => []]);
    }
}

final class BridgeTestFixtures
{
    public static ?FakeApprovalChain $chain = null;

    public static function reset(): void
    {
        self::$chain = null;
    }
}

final class BridgeDisabledTriageTable extends AbstractTable
{
    public function name(): string
    {
        return 'bridge_orders';
    }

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
                ->approvalTriage(false)
                ->approvalTriageExamplePrompts(['Show overdue approvals']),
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
}

final class BridgeNoChainOptInTable extends AbstractTable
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
                ->approvalTriage(true)
                ->approvalTriageExamplePrompts(['Show overdue approvals']),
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

final class BridgeExplicitOptInTable extends AbstractTable
{
    public function name(): string
    {
        return 'bridge_orders';
    }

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
                ->approvalTriage(true, BridgeTestFixtures::$chain)
                ->approvalTriageExamplePrompts(['Show overdue approvals']),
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
}

final class BridgePluginTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $plugins = BridgeTestFixtures::$chain !== null
            ? [new FakeApprovalPlugin(BridgeTestFixtures::$chain, registerFilter: true, registerBulkAction: true)]
            : [];

        $config
            ->use(...$plugins)
            ->ai(
                AiConfig::make()
                    ->approvalTriage(true)
                    ->approvalTriageExamplePrompts(['Show overdue approvals']),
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

final class BridgeActionGroupTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true)
                ->approvalTriageExamplePrompts(['Show overdue approvals']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval');

        if (BridgeTestFixtures::$chain !== null) {
            $action->chain(BridgeTestFixtures::$chain);
        }

        return [
            ActionGroup::make('approvals', 'Approvals')->actions([$action]),
        ];
    }
}

final class BridgeFilterTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true)
                ->approvalTriageExamplePrompts(['Show overdue approvals']),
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
        $filter = FakeApprovalFilter::make('approval_status');

        if (BridgeTestFixtures::$chain !== null) {
            $filter->chain(BridgeTestFixtures::$chain);
        }

        return [
            $filter,
            NumberRangeFilter::make('amount_cents', 'Amount'),
        ];
    }
}

final class BridgeStatusCellTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->approvalTriage(true)
                ->approvalTriageExamplePrompts(['Show overdue approvals']),
        );
    }

    public function columns(): array
    {
        $cell = FakeApprovalStatusCell::make();

        if (BridgeTestFixtures::$chain !== null) {
            $cell->chain(BridgeTestFixtures::$chain);
        }

        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Approval')->component($cell),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }
}
