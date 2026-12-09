<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Approvals;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ApprovalAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Approvals\ApprovalSubmissionManager;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Approvals\Stores\JsonColumnApprovalStore;
use Tabula\Columns\TextColumn;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Plugins\ApprovalPlugin;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class ApprovalConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('con_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('created_by')->nullable();
            $table->text('approval_state')->nullable();
            $table->timestamps();
        });

        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        config()->set('tabula.approvals.enabled', true);
        config()->set('tabula.approvals.store', 'database');
    }

    public function test_optimistic_version_cas_conflict_throws_409_on_both_database_and_json_stores(): void
    {
        $chainDb = ApprovalChain::make('con_db')->store('database')->stages([ApprovalStage::make('mgr', 'Mgr')]);
        $chainJson = ApprovalChain::make('con_json')->store('json_column', ['column' => 'approval_state'])->stages([ApprovalStage::make('mgr', 'Mgr')]);

        $dbStore = new DatabaseApprovalStore;
        $jsonStore = new JsonColumnApprovalStore('approval_state');

        foreach ([['store' => $dbStore, 'chain' => $chainDb], ['store' => $jsonStore, 'chain' => $chainJson]] as $pair) {
            $store = $pair['store'];
            $chain = $pair['chain'];

            $model = ConExpense::create(['title' => 'Concurrent', 'status' => 'pending', 'created_by' => '1']);

            $reqV1 = $store->createRequest($chain, $model, new ApprovalRequestData(
                id: 'req_'.$chain->getKey(),
                chainKey: $chain->getKey(),
                subjectType: ConExpense::class,
                subjectId: (string) $model->getKey(),
                tenantScope: null,
                status: ApprovalStatus::Pending,
                currentStageKey: 'mgr',
                quorumRequired: 2,
                version: 1,
            ), null);

            // Reader 1 upgrades version 1 -> 2
            $step1 = new ApprovalStepData(
                id: 's1_'.$chain->getKey(),
                approvalRequestId: $reqV1->id,
                submissionAttempt: 1,
                stageKey: 'mgr',
                stageLabel: 'Mgr',
                stageAttempt: 1,
                decision: ApprovalDecision::Approve,
                actorId: '10',
            );
            $store->recordStepAndUpdateRequest($chain, $model, $reqV1->with(['quorumCurrent' => 1, 'version' => 2]), $step1, null);

            // Stale concurrent Reader 2 still holding version 1 attempts version 1 -> 2 update
            $step2Stale = new ApprovalStepData(
                id: 's2_'.$chain->getKey(),
                approvalRequestId: $reqV1->id,
                submissionAttempt: 1,
                stageKey: 'mgr',
                stageLabel: 'Mgr',
                stageAttempt: 1,
                decision: ApprovalDecision::Approve,
                actorId: '20',
            );

            $caught = false;

            try {
                $store->recordStepAndUpdateRequest($chain, $model, $reqV1->with(['quorumCurrent' => 1, 'version' => 2]), $step2Stale, null);
            } catch (ApprovalConflictException $e) {
                $caught = true;
                $this->assertSame(409, $e->getCode());
                $this->assertSame('approval_state_conflict', $e->errorCode);
            }

            $this->assertTrue($caught, 'Expected ApprovalConflictException for '.$chain->getKey());

            // Verify only single step recorded and quorum preserved at 1
            $steps = $store->listSteps($chain, $model, null);
            $this->assertCount(1, $steps);
            $this->assertSame(1, $store->findForModel($chain, $model, null)?->quorumCurrent);
        }
    }

    public function test_http_409_returns_fresh_row_payload_on_stale_action_post(): void
    {
        Route::table('/con-expenses', ConExpenseTable::class)->name('con.expenses');

        $submitter = new GenericUser(['id' => 1]);
        $mgrA = new GenericUser(['id' => 2, 'role' => 'manager']);
        $mgrB = new GenericUser(['id' => 3, 'role' => 'manager']);

        $expense = ConExpense::create(['title' => 'Race Row', 'status' => 'draft', 'created_by' => '1']);
        $rowKey = (string) $this->actingAs($submitter)->getJson('/con-expenses')->json('data.0._key');

        $this->actingAs($submitter)->postJson('/con-expenses/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();

        // Manager A approves -> row transitions to approved
        $this->actingAs($mgrA)->postJson('/con-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        // Manager B had an open modal/button before Manager A clicked -> stale POST gets 409 + fresh row!
        $conflictRes = $this->actingAs($mgrB)->postJson('/con-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409);

        $conflictRes->assertJsonPath('code', 'approval_state_conflict')
            ->assertJsonPath('row._key', $rowKey)
            ->assertJsonPath('row.cells.status', 'approved')
            ->assertJsonPath('row.cells.approval_status.status', 'approved');
    }

    public function test_toctou_race_after_request_cache_warm_invalidates_weakmap_and_returns_fresh_409_cell_and_actions(): void
    {
        foreach (['database' => '/con-race-db', 'json_column' => '/con-race-json'] as $driver => $uri) {
            ConExpense::query()->delete();
            DB::table('tabula_approval_steps')->delete();
            DB::table('tabula_approval_requests')->delete();

            ConRaceTable::$storeDriver = $driver;
            ConRaceTable::$raceHook = null;

            Route::table($uri, ConRaceTable::class)->name("con.race.{$driver}");

            $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
            $mgrA = new GenericUser(['id' => 2, 'name' => 'Manager A', 'role' => 'manager']);
            $mgrB = new GenericUser(['id' => 3, 'name' => 'Manager B', 'role' => 'manager']);

            $expense = ConExpense::create(['title' => "TOCTOU {$driver}", 'status' => 'draft', 'created_by' => '1']);
            $rowKey = (string) $this->actingAs($submitter)->getJson($uri)->json('data.0._key');

            $this->actingAs($submitter)->postJson("{$uri}/action", [
                'scope' => 'row',
                'action' => 'submit_approval',
                'row_key' => $rowKey,
                'input' => [],
            ])->assertOk();

            // Simulate Manager A committing concurrently immediately after Manager B's authorizeAction warms ApprovalEngine's WeakMap requestCache!
            $raceFired = false;
            ConRaceTable::$raceHook = function () use (&$raceFired, $expense, $mgrA, $driver): void {
                if ($raceFired) {
                    return;
                }
                $raceFired = true;

                // Simulate another concurrent HTTP request committing approval via ApprovalEngine
                $otherReq = Request::create('/concurrent');
                $otherReq->setUserResolver(static fn () => $mgrA);
                ApprovalEngine::resolveInstance()->recordDecision(
                    chain: ConRaceTable::makeChainFor($driver),
                    model: $expense->fresh(),
                    decision: ApprovalDecision::Approve,
                    request: $otherReq,
                    input: [],
                );
            };

            $conflictRes = $this->actingAs($mgrB)->postJson("{$uri}/action", [
                'scope' => 'row',
                'action' => 'review_approval',
                'row_key' => $rowKey,
                'input' => ['decision' => 'approve'],
            ])->assertStatus(409);

            $this->assertTrue($raceFired);
            $conflictRes->assertJsonPath('code', 'approval_state_conflict')
                ->assertJsonPath('row._key', $rowKey)
                ->assertJsonPath('row.cells.status', 'approved')
                ->assertJsonPath('row.cells.approval_status.status', 'approved')
                ->assertJsonPath('row.cells.approval_status.can_act', false);

            $this->assertNotContains('review_approval', $conflictRes->json('row._actions') ?? []);
        }
    }

    public function test_octane_singleton_isolation_across_requests_users_and_tenants(): void
    {
        $tenantState = (object) ['tenant' => 'tenant:one'];
        config()->set('tabula.approvals.drivers.database.scope_resolver', static fn (): string => $tenantState->tenant);

        /** @var ApprovalEngine $engine */
        $engine = $this->app->make(ApprovalEngine::class);
        /** @var ApprovalSubmissionManager $subManager */
        $subManager = $this->app->make(ApprovalSubmissionManager::class);

        $this->assertSame($engine, $this->app->make(ApprovalEngine::class));
        $this->assertSame($subManager, $this->app->make(ApprovalSubmissionManager::class));

        $chain = ApprovalChain::make('octane_chain')
            ->store('database')
            ->pendingStatus('pending')
            ->preventSelfApproval('created_by')
            ->stages([ApprovalStage::make('mgr', 'Mgr')->authorizeRole('manager')]);

        $row = ConExpense::create(['title' => 'Shared Model ID', 'status' => 'pending', 'created_by' => '1']);

        // Store request ONLY under tenant:one
        $req1 = Request::create('/a');
        $req1->setUserResolver(static fn () => new GenericUser(['id' => 2, 'role' => 'manager']));
        (new DatabaseApprovalStore)->createRequest($chain, $row, new ApprovalRequestData(
            id: 'req_octane_1',
            chainKey: 'octane_chain',
            subjectType: ConExpense::class,
            subjectId: (string) $row->id,
            tenantScope: 'tenant:one',
            status: ApprovalStatus::Pending,
            currentStageKey: 'mgr',
        ), 'tenant:one');

        $eval1 = $engine->evaluateActorState($chain, $row, $req1);
        $this->assertTrue($eval1['can_act']);

        // Simulate next Octane request on SAME singleton engine with DIFFERENT user & tenant -> zero leaked WeakMap state!
        $tenantState->tenant = 'tenant:two';
        $req2 = Request::create('/b');
        $req2->setUserResolver(static fn () => new GenericUser(['id' => 99, 'role' => 'viewer']));

        $found2 = $engine->findRequest($chain, $row, $req2);
        $this->assertNull($found2);

        $eval2 = $engine->evaluateActorState($chain, $row, $req2);
        $this->assertFalse($eval2['can_act']);
    }

    public function test_external_url_validation_and_100_failure_truncation_cap(): void
    {
        $this->assertSame('https://jira.example.com/browse/X-1', ApprovalSubmissionManager::validateExternalUrl(' https://jira.example.com/browse/X-1 '));
        $this->assertSame('http://internal.local/item', ApprovalSubmissionManager::validateExternalUrl('http://internal.local/item'));
        $this->assertNull(ApprovalSubmissionManager::validateExternalUrl('   '));

        foreach (['javascript:alert(1)', 'data:text/html,hi', 'vbscript:msgbox(1)', '//evil.example/path', "https://bad.test/\nline"] as $badUrl) {
            $threw = false;

            try {
                ApprovalSubmissionManager::validateExternalUrl($badUrl);
            } catch (ApprovalSubmissionException $e) {
                $threw = true;
                $this->assertSame('invalid_external_url', $e->errorCode);
            }

            $this->assertTrue($threw, "Expected invalid_external_url for [{$badUrl}]");
        }

        /** @var ActionExecutor $executor */
        $executor = $this->app->make(ActionExecutor::class);

        $chunk1 = [
            'succeeded' => 1,
            'failed' => 60,
            'total' => 61,
            'affected_keys' => ['k0'],
            'failures' => array_map(static fn (int $i): array => [
                'row_key' => "f{$i}",
                'label' => "Row {$i}",
                'code' => 'maker_checker_violation',
                'message' => 'Denied',
            ], range(1, 60)),
            'truncated_failure_count' => 0,
        ];

        $chunk2 = [
            'succeeded' => 1,
            'failed' => 60,
            'total' => 61,
            'affected_keys' => ['k1'],
            'failures' => array_map(static fn (int $i): array => [
                'row_key' => "f{$i}",
                'label' => "Row {$i}",
                'code' => 'stage_unauthorized',
                'message' => 'Denied',
            ], range(61, 120)),
            'truncated_failure_count' => 0,
        ];

        $merged = $executor->mergePartialFailureSummaries($chunk1, $chunk2);
        $res = $executor->synthesizePartialFailureResult($merged)->toArray();

        $this->assertSame('warning', $res['status']);
        $this->assertSame(2, $res['meta']['succeeded_count']);
        $this->assertSame(120, $res['meta']['failed_count']);
        $this->assertSame(122, $res['meta']['total_count']);
        $this->assertCount(100, $res['meta']['partial_failures']);
        $this->assertSame(20, $res['meta']['truncated_failure_count']);
    }

    public function test_resolve_idempotency_key_scopes_bulk_headers_per_row_while_preserving_single_row_passthrough(): void
    {
        $row1 = ConExpense::create(['title' => 'Row 1', 'status' => 'draft']);
        $row2 = ConExpense::create(['title' => 'Row 2', 'status' => 'draft']);

        // Single-row ('row', 'detail', unset) passes through trimmed header verbatim
        foreach (['row', 'detail', null] as $scope) {
            $req = Request::create('/action', 'POST', $scope !== null ? ['scope' => $scope] : [], [], [], [
                'HTTP_X_TABULA_IDEMPOTENCY_KEY' => '  single-key-123  ',
            ]);

            $this->assertSame('single-key-123', ApprovalEngine::resolveIdempotencyKey($row1, $req, 'tenant-a', 'submit', 1));
        }

        // Bulk scope derives deterministic per-row sha256 key incorporating header + tenant + table + pk + operation + attempt
        $bulkReq = Request::create('/action', 'POST', ['scope' => 'bulk'], [], [], [
            'HTTP_X_TABULA_IDEMPOTENCY_KEY' => '  bulk-batch-xyz  ',
        ]);

        $key1 = ApprovalEngine::resolveIdempotencyKey($row1, $bulkReq, 'tenant-a', 'submit', 1);
        $key2 = ApprovalEngine::resolveIdempotencyKey($row2, $bulkReq, 'tenant-a', 'submit', 1);
        $key1Global = ApprovalEngine::resolveIdempotencyKey($row1, $bulkReq, null, 'submit', 1);
        $key1Attempt2 = ApprovalEngine::resolveIdempotencyKey($row1, $bulkReq, 'tenant-a', 'submit', 2);

        $expectedKey1 = hash('sha256', sprintf(
            '%s:%s:%s:%s:%s:%d',
            'bulk-batch-xyz',
            'tenant-a',
            $row1->getTable(),
            (string) $row1->getKey(),
            'submit',
            1,
        ));

        $this->assertSame($expectedKey1, $key1);
        $this->assertSame($key1, ApprovalEngine::resolveIdempotencyKey($row1, $bulkReq, 'tenant-a', 'submit', 1));
        $this->assertNotSame($key1, $key2);
        $this->assertNotSame($key1, $key1Global);
        $this->assertNotSame($key1, $key1Attempt2);
        $this->assertNotSame('bulk-batch-xyz', $key1);
    }

    public function test_http_409_policy_fallback_matches_policy_resolver_when_update_denied_or_explicit_authorize(): void
    {
        Route::table('/con-policy-409', ConPolicy409Table::class)->name('con.policy.409');

        $submitter = new GenericUser(['id' => 1]);
        $mgrA = new GenericUser(['id' => 2, 'role' => 'manager']);
        $mgrB = new GenericUser(['id' => 3, 'role' => 'manager']);
        $viewer = new GenericUser(['id' => 4, 'role' => 'viewer']);

        $e1 = ConExpense::create(['title' => 'Policy 409 Null Ability', 'status' => 'pending_approval', 'created_by' => '1']);
        $e2 = ConExpense::create(['title' => 'Policy 409 Explicit Auth', 'status' => 'pending_approval', 'created_by' => '1']);

        $rows = $this->actingAs($mgrA)->getJson('/con-policy-409')->assertOk()->json('data');
        $key1 = (string) $rows[0]['_key'];
        $key2 = (string) $rows[1]['_key'];

        // Reviewer A approves both rows (policy->update() returns false, but ApprovalAction has null policyAbility / explicit authorize)
        $this->actingAs($mgrA)->postJson('/con-policy-409/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $key1,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $this->actingAs($mgrA)->postJson('/con-policy-409/action', [
            'scope' => 'row',
            'action' => 'explicit_review',
            'row_key' => $key2,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        // Stale POST by Reviewer B must return 409 approval_state_conflict (not 403!)
        $this->actingAs($mgrB)->postJson('/con-policy-409/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $key1,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'approval_state_conflict');

        $this->actingAs($mgrB)->postJson('/con-policy-409/action', [
            'scope' => 'row',
            'action' => 'explicit_review',
            'row_key' => $key2,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'approval_state_conflict');

        // Explicit authorize callback returning false still returns 403
        $this->actingAs($viewer)->postJson('/con-policy-409/action', [
            'scope' => 'row',
            'action' => 'explicit_review',
            'row_key' => $key2,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403);
    }

    public function test_database_store_unique_violation_catches_never_query_model_inside_aborted_transaction(): void
    {
        $chain = ApprovalChain::make('con_unique_no_fresh')->store('database')->stages([ApprovalStage::make('mgr', 'Mgr')]);
        $store = new DatabaseApprovalStore;
        $model = ConExpense::create(['title' => 'Abort TX Test', 'status' => 'pending', 'created_by' => '1']);

        $reqV1 = $store->createRequest($chain, $model, new ApprovalRequestData(
            id: 'req_unique_1',
            chainKey: $chain->getKey(),
            subjectType: ConExpense::class,
            subjectId: (string) $model->getKey(),
            tenantScope: null,
            status: ApprovalStatus::Pending,
            currentStageKey: 'mgr',
            quorumRequired: 2,
            version: 1,
        ), null);

        // 1. Duplicate createRequest triggers UniqueConstraintViolationException without calling $model->fresh()
        DB::flushQueryLog();
        DB::enableQueryLog();

        $createConflict = null;

        try {
            DB::transaction(static function () use ($store, $chain, $model): void {
                $store->createRequest($chain, $model, new ApprovalRequestData(
                    id: 'req_unique_2',
                    chainKey: $chain->getKey(),
                    subjectType: ConExpense::class,
                    subjectId: (string) $model->getKey(),
                    tenantScope: null,
                    status: ApprovalStatus::Pending,
                    currentStageKey: 'mgr',
                    quorumRequired: 2,
                    version: 1,
                ), null);
            });
        } catch (ApprovalConflictException $e) {
            $createConflict = $e;
        }

        $createQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertInstanceOf(ApprovalConflictException::class, $createConflict);
        $this->assertNull($createConflict->freshModel);

        foreach ($createQueries as $q) {
            $this->assertStringNotContainsString('con_expenses', (string) ($q['query'] ?? ''));
        }

        // 2. Duplicate step insert (after version-matching update) triggers UniqueConstraintViolationException without calling $model->fresh()
        $step1 = new ApprovalStepData(
            id: 'step_unique_1',
            approvalRequestId: $reqV1->id,
            submissionAttempt: 1,
            stageKey: 'mgr',
            stageLabel: 'Mgr',
            stageAttempt: 1,
            decision: ApprovalDecision::Approve,
            actorType: 'GenericUser',
            actorId: '10',
        );
        $reqV2 = $store->recordStepAndUpdateRequest($chain, $model, $reqV1->with(['quorumCurrent' => 1, 'version' => 2]), $step1, null);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $stepConflict = null;

        try {
            DB::transaction(static function () use ($store, $chain, $model, $reqV2): void {
                $dupStep = new ApprovalStepData(
                    id: 'step_unique_2',
                    approvalRequestId: $reqV2->id,
                    submissionAttempt: 1,
                    stageKey: 'mgr',
                    stageLabel: 'Mgr',
                    stageAttempt: 1,
                    decision: ApprovalDecision::Approve,
                    actorType: 'GenericUser',
                    actorId: '10',
                );
                $store->recordStepAndUpdateRequest($chain, $model, $reqV2->with(['quorumCurrent' => 2, 'version' => 3]), $dupStep, null);
            });
        } catch (ApprovalConflictException $e) {
            $stepConflict = $e;
        }

        $stepQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertInstanceOf(ApprovalConflictException::class, $stepConflict);
        $this->assertNull($stepConflict->freshModel);
        $this->assertSame(trans('tabula::tabula.approvals.already_decided'), $stepConflict->getMessage());

        foreach ($stepQueries as $q) {
            $this->assertStringNotContainsString('con_expenses', (string) ($q['query'] ?? ''));
        }
    }
}

final class ConExpense extends Model
{
    protected $table = 'con_expenses';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'approval_state' => 'array',
        ];
    }
}

final class ConExpenseTable extends AbstractTable
{
    public function query(): Builder
    {
        return ConExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $chain = ApprovalChain::make('con_http_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static fn ($a) => $a->from(['draft'])),
        );
    }
}

final class ConRaceTable extends AbstractTable
{
    public static string $storeDriver = 'database';

    public static ?\Closure $raceHook = null;

    public function query(): Builder
    {
        return ConExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $chain = self::makeChainFor(self::$storeDriver);

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static fn ($a) => $a->from(['draft'])),
        );
    }

    public static function makeChainFor(string $driver): ApprovalChain
    {
        return ApprovalChain::make("con_race_{$driver}")
            ->store($driver, $driver === 'json_column' ? ['column' => 'approval_state'] : [])
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorize(static function (Request $req, ?ConExpense $row = null): bool {
                        if (self::$raceHook !== null && (string) $req->user()?->getAuthIdentifier() === '3') {
                            $hook = self::$raceHook;
                            self::$raceHook = null;
                            $hook();
                        }

                        return ($req->user()->role ?? null) === 'manager';
                    }),
            ]);
    }
}

final class ConDenyUpdatePolicy
{
    public function viewAny(): bool
    {
        return true;
    }

    public function view(): bool
    {
        return true;
    }

    public function update(): bool
    {
        return false;
    }
}

final class ConPolicy409Table extends AbstractTable
{
    public function query(): Builder
    {
        return ConExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function rowActions(): array
    {
        $chain = self::makeChain();

        return [
            $chain->toAction('review_approval'),
            ApprovalAction::make('explicit_review', 'Explicit Review')
                ->chain($chain)
                ->policyAbility('update')
                ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'manager'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(ConDenyUpdatePolicy::class);
    }

    private static function makeChain(): ApprovalChain
    {
        return ApprovalChain::make('con_policy_409_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);
    }
}
