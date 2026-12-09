<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Approvals\Stores\NullApprovalStore;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\ApprovalStore;
use Tabula\Details\RowDetail;
use Tabula\Plugins\ApprovalPlugin;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\TestCase;

final class ApprovalStoreDriversTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('st_expenses', static function (Blueprint $table): void {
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

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_parity_across_database_json_cast_and_json_uncast_stores(): void
    {
        Route::table('/st-db', StDatabaseTable::class)->name('st.db');
        Route::table('/st-json-cast', StJsonCastTable::class)->name('st.json.cast');
        Route::table('/st-json-raw', StJsonRawTable::class)->name('st.json.raw');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
        $mgr = new GenericUser(['id' => 2, 'name' => 'Manager', 'role' => 'manager']);
        $finA = new GenericUser(['id' => 3, 'name' => 'Fin A', 'role' => 'finance']);
        $finB = new GenericUser(['id' => 4, 'name' => 'Fin B', 'role' => 'finance']);

        foreach (['/st-db', '/st-json-cast', '/st-json-raw'] as $uri) {
            StExpense::query()->delete();
            DB::table('tabula_approval_steps')->delete();
            DB::table('tabula_approval_requests')->delete();

            $modelClass = $uri === '/st-json-raw' ? StRawExpense::class : StExpense::class;
            $row = $modelClass::create(['title' => "Parity {$uri}", 'status' => 'draft', 'created_by' => '1']);

            $rowKey = (string) $this->actingAs($submitter)->getJson($uri)->json('data.0._key');

            // Submit -> Manager approve -> Finance A approve (1/2) -> Finance B return -> Manager re-approve -> Fin A & B approve
            $this->actingAs($submitter)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $rowKey, 'input' => []])->assertOk();
            $this->actingAs($mgr)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'approve']])->assertOk();
            $this->actingAs($finA)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'approve']])->assertOk();
            $this->actingAs($finB)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'return', 'reason' => 'Re-check']])->assertOk();
            $this->actingAs($mgr)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'approve']])->assertOk();
            $this->actingAs($finA)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'approve']])->assertOk();
            $this->actingAs($finB)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'approve']])->assertOk();

            $this->assertSame('approved', $row->fresh()->status, "Status mismatch for {$uri}");

            $page = $this->actingAs($submitter)->getJson($uri)->assertOk();
            $this->assertSame('approved', $page->json('data.0.cells.approval_status.status'), "Cell status mismatch for {$uri}");
            $this->assertSame('success', $page->json('data.0.cells.approval_status.tone'));

            $detail = $this->actingAs($submitter)->getJson("{$uri}/row/{$rowKey}/details")->assertOk();
            $this->assertSame('approved', $detail->json('sections.0.data.status'));
            // 7 steps: submit + mgr + finA + finB(return) + mgr(2) + finA(2) + finB(2)
            $this->assertCount(7, $detail->json('sections.0.data.steps'));
        }
    }

    public function test_null_store_contract_and_custom_store_extension(): void
    {
        $nullStore = new NullApprovalStore;
        $chain = ApprovalChain::make('c_test')->stages([ApprovalStage::make('mgr', 'Mgr')]);
        $model = StExpense::create(['title' => 'Null Store', 'status' => 'draft']);

        $this->assertNull($nullStore->findForModel($chain, $model, null));
        $this->assertSame([], $nullStore->findManyForModels($chain, [$model], null));
        $this->assertSame([], $nullStore->listSteps($chain, $model, null));
        $this->assertFalse($nullStore->applyPendingFilter(StExpense::query(), $chain, ['mgr'], null));
        $this->assertSame(0, $nullStore->pruneCompletedBefore(CarbonImmutable::now()));

        try {
            $nullStore->createRequest($chain, $model, new ApprovalRequestData(
                id: 'r1',
                chainKey: 'c_test',
                subjectType: StExpense::class,
                subjectId: '1',
                tenantScope: null,
                status: ApprovalStatus::Pending,
            ), null);
            $this->fail('Expected LogicException on NullApprovalStore::createRequest');
        } catch (LogicException $e) {
            $this->assertStringContainsString('null', strtolower($e->getMessage()));
        }

        // Custom ApprovalStore extension via Tabula::extendApprovalStore
        Tabula::extendApprovalStore('in_memory_test', static function (Container $app, array $config): ApprovalStore {
            return new class implements ApprovalStore
            {
                public array $requests = [];

                public function findForModel(ApprovalChain $chain, Model $model, ?string $tenantScope, bool $lockForUpdate = false): ?ApprovalRequestData
                {
                    return $this->requests[(string) $model->getKey()] ?? null;
                }

                public function findManyForModels(ApprovalChain $chain, iterable $models, ?string $tenantScope): array
                {
                    return [];
                }

                public function createRequest(ApprovalChain $chain, Model $model, ApprovalRequestData $requestData, ?string $tenantScope): ApprovalRequestData
                {
                    $this->requests[(string) $model->getKey()] = $requestData;

                    return $requestData;
                }

                public function recordStepAndUpdateRequest(ApprovalChain $chain, Model $model, ApprovalRequestData $updatedRequest, ApprovalStepData $step, ?string $tenantScope): ApprovalRequestData
                {
                    $this->requests[(string) $model->getKey()] = $updatedRequest;

                    return $updatedRequest;
                }

                public function listSteps(ApprovalChain $chain, Model $model, ?string $tenantScope): array
                {
                    return [];
                }

                public function applyPendingFilter(Builder $query, ApprovalChain $chain, array $stageKeys, ?string $tenantScope, ?string $excludeMakerActorId = null, ?string $excludeMakerColumn = null, bool $onlyOverdue = false, ?string $excludeVotedActorId = null): bool
                {
                    return false;
                }

                public function pruneCompletedBefore(CarbonImmutable $cutoff): int
                {
                    return 0;
                }
            };
        });

        $resolved = $this->app->make(ApprovalManager::class)->driver('in_memory_test');
        $this->assertInstanceOf(ApprovalStore::class, $resolved);
    }

    public function test_batch_preloading_eliminates_n_plus_1_queries_on_listing(): void
    {
        Route::table('/st-db', StDatabaseTable::class)->name('st.db.preload');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
        $mgr = new GenericUser(['id' => 2, 'name' => 'Manager', 'role' => 'manager']);

        for ($i = 1; $i <= 25; $i++) {
            StExpense::create(['title' => "Item {$i}", 'status' => 'draft', 'created_by' => '1']);
        }

        $page1 = $this->actingAs($submitter)->getJson('/st-db?per_page=25')->assertOk();
        $keys = array_column($page1->json('data'), '_key');

        // Submit 20 out of 25 rows so most have approval requests + steps
        foreach (array_slice($keys, 0, 20) as $k) {
            $this->actingAs($submitter)->postJson('/st-db/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $k, 'input' => []])->assertOk();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $mgrPage = $this->actingAs($mgr)->getJson('/st-db?per_page=25')->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(25, $mgrPage->json('data'));

        $reqQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) ($q['query'] ?? ''), 'tabula_approval_requests'));
        $stepQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) ($q['query'] ?? ''), 'tabula_approval_steps'));

        $this->assertLessThanOrEqual(2, count($reqQueries), 'Expected constant <= 2 queries against tabula_approval_requests (tab count + batch preload)');
        $this->assertLessThanOrEqual(2, count($stepQueries), 'Expected constant <= 2 queries against tabula_approval_steps (tab count + batch preload)');
    }

    public function test_cross_tenant_isolation_and_global_scope_sentinel(): void
    {
        $tenantState = (object) ['current' => null];
        config()->set('tabula.approvals.drivers.database.scope_resolver', static fn (): ?string => $tenantState->current);

        Route::table('/st-db', StDatabaseTable::class)->name('st.db.tenant');
        $submitter = new GenericUser(['id' => 1, 'name' => 'Sub']);
        $mgr = new GenericUser(['id' => 2, 'name' => 'Mgr', 'role' => 'manager']);

        $rowGlobal = StExpense::create(['title' => 'Global Row', 'status' => 'draft', 'created_by' => '1']);
        $rowTenant = StExpense::create(['title' => 'Alpha Row', 'status' => 'draft', 'created_by' => '1']);

        // Global (null) normalizes to '__global__' in DB so unique constraint never sees NULL duplicates
        $tenantState->current = null;
        $gKey = (string) $this->actingAs($submitter)->getJson('/st-db')->json('data.0._key');
        $this->actingAs($submitter)->postJson('/st-db/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $gKey, 'input' => []])->assertOk();
        $this->assertSame('__global__', DB::table('tabula_approval_requests')->where('subject_id', (string) $rowGlobal->id)->value('tenant_scope'));

        // Tenant A creates request on row 2
        $tenantState->current = 'tenant:alpha';
        $tKey = (string) $this->actingAs($submitter)->getJson('/st-db')->json('data.1._key');
        $this->actingAs($submitter)->postJson('/st-db/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $tKey, 'input' => []])->assertOk();
        $this->assertSame('tenant:alpha', DB::table('tabula_approval_requests')->where('subject_id', (string) $rowTenant->id)->value('tenant_scope'));

        // Tenant B cannot see Tenant A's approval status cell, pending_my_approval, or approve it
        $tenantState->current = 'tenant:beta';
        $betaList = $this->actingAs($mgr)->getJson('/st-db')->assertOk();
        $this->assertNull($betaList->json('data.1.cells.approval_status'));

        $betaPending = $this->actingAs($mgr)->getJson('/st-db?tab=pending_my_approval')->assertOk();
        $this->assertCount(0, $betaPending->json('data'));

        $betaKey = (string) $betaList->json('data.1._key');
        $this->actingAs($mgr)->postJson('/st-db/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $betaKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'approval_state_conflict');
    }

    public function test_other_tenant_check_is_batch_preloaded_without_n_plus_1_queries_and_cache_invalidates(): void
    {
        $tenantState = (object) ['current' => 'tenant:alpha'];
        config()->set('tabula.approvals.drivers.database.scope_resolver', static fn (): ?string => $tenantState->current);

        Route::table('/st-db', StDatabaseTable::class)->name('st.db.other_tenant_batch');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Sub']);
        $mgr = new GenericUser(['id' => 2, 'name' => 'Mgr', 'role' => 'manager']);

        $expenses = [];

        for ($i = 1; $i <= 25; $i++) {
            $expenses[] = StExpense::create(['title' => "Tenant Item {$i}", 'status' => 'draft', 'created_by' => '1']);
        }

        $alphaPage = $this->actingAs($submitter)->getJson('/st-db?per_page=25')->assertOk();

        foreach ($alphaPage->json('data') as $row) {
            $this->actingAs($submitter)->postJson('/st-db/action', [
                'scope' => 'row',
                'action' => 'submit_approval',
                'row_key' => (string) $row['_key'],
                'input' => [],
            ])->assertOk();
        }

        // Switch to tenant:beta where all 25 rows have status='pending_approval' but NO tenant:beta request
        $tenantState->current = 'tenant:beta';

        DB::flushQueryLog();
        DB::enableQueryLog();
        $betaPage = $this->actingAs($mgr)->getJson('/st-db?per_page=25')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(25, $betaPage->json('data'));

        foreach ($betaPage->json('data') as $row) {
            $this->assertNull($row['cells']['approval_status']);
        }

        $reqQueries = array_filter($queries, static fn (array $q): bool => str_contains((string) ($q['query'] ?? ''), 'tabula_approval_requests'));
        $this->assertLessThanOrEqual(3, count($reqQueries), 'Expected constant <= 3 queries against tabula_approval_requests on cross-tenant listing');

        // Direct store batch helper verification
        $store = new DatabaseApprovalStore;
        $chain = ApprovalChain::make('st_parity_chain');
        $otherBeta = $store->findOtherTenantSubjectIds($chain, $expenses, 'tenant:beta');
        $this->assertCount(25, $otherBeta);
        $this->assertSame([], $store->findOtherTenantSubjectIds($chain, $expenses, 'tenant:alpha'));

        // Cache invalidation verification: preload -> delete alpha request -> invalidateCache -> evaluateActorState sees fresh false
        $engine = new ApprovalEngine;
        $req = Request::create('/st-db');
        $req->setUserResolver(static fn () => $mgr);
        $chainFull = ApprovalChain::make('st_parity_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->stages([ApprovalStage::make('manager', 'Manager')->authorizeRole('manager')]);

        $firstModel = $expenses[0]->fresh();
        $engine->preloadForPage($chainFull, [$firstModel], $req);
        $this->assertFalse($engine->evaluateActorState($chainFull, $firstModel, $req)['can_act']);

        DB::table('tabula_approval_requests')->where('subject_id', (string) $firstModel->id)->delete();
        $engine->invalidateCache($chainFull, $firstModel, $req);
        $this->assertTrue($engine->evaluateActorState($chainFull, $firstModel, $req)['can_act']);
    }

    public function test_prefixed_connection_and_cross_connection_filters_work_safely(): void
    {
        // 1. Table-prefixed same connection wraps requestsTable.subject_id cleanly
        config()->set('database.connections.prefixed_sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => 'app_',
        ]);
        DB::purge('prefixed_sqlite');

        Schema::connection('prefixed_sqlite')->create('st_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('created_by')->nullable();
            $table->timestamps();
        });
        DB::setDefaultConnection('prefixed_sqlite');
        try {
            foreach ([
                'create_tabula_approval_requests_table.php.stub',
                'create_tabula_approval_steps_table.php.stub',
            ] as $stub) {
                $migration = require __DIR__.'/../../../database/migrations/'.$stub;
                $migration->up();
            }
        } finally {
            DB::setDefaultConnection('testing');
        }

        $prefixedChain = ApprovalChain::make('prefixed_chain')
            ->store('database', ['connection' => 'prefixed_sqlite'])
            ->pendingStatus('pending_approval')
            ->stages([ApprovalStage::make('manager', 'Manager')]);

        $prefixedStore = new DatabaseApprovalStore(connection: 'prefixed_sqlite');
        $prefixedModel = new class extends Model
        {
            protected $connection = 'prefixed_sqlite';

            protected $table = 'st_expenses';

            protected $guarded = [];
        };

        $p1 = $prefixedModel->newQuery()->create(['title' => 'Prefixed 1', 'status' => 'pending_approval', 'created_by' => '1']);
        $p2 = $prefixedModel->newQuery()->create(['title' => 'Prefixed 2', 'status' => 'pending_approval', 'created_by' => '2']);

        $prefixedStore->createRequest($prefixedChain, $p1, new ApprovalRequestData(
            id: 'req_pref_1',
            chainKey: 'prefixed_chain',
            subjectType: $p1->getMorphClass(),
            subjectId: (string) $p1->getKey(),
            tenantScope: null,
            status: ApprovalStatus::Pending,
            currentStageKey: 'manager',
            makerId: '1',
        ), null);
        $prefixedStore->createRequest($prefixedChain, $p2, new ApprovalRequestData(
            id: 'req_pref_2',
            chainKey: 'prefixed_chain',
            subjectType: $p2->getMorphClass(),
            subjectId: (string) $p2->getKey(),
            tenantScope: null,
            status: ApprovalStatus::Pending,
            currentStageKey: 'manager',
            makerId: '2',
        ), null);

        $pendingQ = $prefixedModel->newQuery();
        $this->assertTrue($prefixedStore->applyPendingFilter($pendingQ, $prefixedChain, ['manager'], null, excludeMakerActorId: '1', excludeMakerColumn: 'created_by', excludeVotedActorId: '99'));
        $this->assertStringContainsString('app_tabula_approval_requests', $pendingQ->toSql());
        $this->assertSame([$p2->getKey()], $pendingQ->pluck('id')->all());

        $statusQ = $prefixedModel->newQuery();
        $this->assertTrue($prefixedStore->applyStatusFilter($statusQ, $prefixedChain, 'pending_any', null));
        $this->assertCount(2, $statusQ->get());

        // 2. Cross-connection: models on 'testing', DatabaseApprovalStore on separate 'approvals_conn'
        config()->set('database.connections.approvals_conn', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('approvals_conn');

        $crossStore = new DatabaseApprovalStore(connection: 'approvals_conn');
        $crossChain = ApprovalChain::make('cross_conn_chain')
            ->store('database', ['connection' => 'approvals_conn'])
            ->pendingStatus('pending_approval')
            ->stages([ApprovalStage::make('manager', 'Manager')]);

        $c1 = StExpense::create(['title' => 'Cross 1', 'status' => 'pending_approval', 'created_by' => '1']);
        $c2 = StExpense::create(['title' => 'Cross 2', 'status' => 'pending_approval', 'created_by' => '2']);
        $c3 = StExpense::create(['title' => 'Cross 3', 'status' => 'approved', 'created_by' => '1']);

        // 2a. Missing tables on approvals_conn -> fail closed (returns false and applies 1 = 0)
        $missingPendingQ = StExpense::query();
        $this->assertFalse($crossStore->applyPendingFilter($missingPendingQ, $crossChain, ['manager'], null));
        $this->assertCount(0, $missingPendingQ->get());

        $missingStatusQ = StExpense::query();
        $this->assertFalse($crossStore->applyStatusFilter($missingStatusQ, $crossChain, 'pending_any', null));
        $this->assertCount(0, $missingStatusQ->get());

        $engine = new ApprovalEngine;
        $engineFilterQ = StExpense::query();
        $engine->applyApprovalFilter($engineFilterQ, $crossChain, 'pending_any', Request::create('/'));
        $this->assertCount(0, $engineFilterQ->get());

        // 2b. Create tables on approvals_conn -> cross-connection filters resolve via store DB without cross-connection WHERE EXISTS
        DB::setDefaultConnection('approvals_conn');
        try {
            foreach ([
                'create_tabula_approval_requests_table.php.stub',
                'create_tabula_approval_steps_table.php.stub',
            ] as $stub) {
                $migration = require __DIR__.'/../../../database/migrations/'.$stub;
                $migration->up();
            }
        } finally {
            DB::setDefaultConnection('testing');
        }

        $reqC1 = $crossStore->createRequest($crossChain, $c1, new ApprovalRequestData(
            id: 'req_cross_1',
            chainKey: 'cross_conn_chain',
            subjectType: StExpense::class,
            subjectId: (string) $c1->id,
            tenantScope: null,
            status: ApprovalStatus::Pending,
            currentStageKey: 'manager',
            makerId: '1',
            stageDueAt: CarbonImmutable::now('UTC')->subHour(),
            version: 1,
        ), null);
        $crossStore->createRequest($crossChain, $c2, new ApprovalRequestData(
            id: 'req_cross_2',
            chainKey: 'cross_conn_chain',
            subjectType: StExpense::class,
            subjectId: (string) $c2->id,
            tenantScope: null,
            status: ApprovalStatus::Pending,
            currentStageKey: 'manager',
            makerId: '2',
            version: 1,
        ), null);
        // Vote by actor 88 on c1 so excludeVotedActorId='88' excludes c1
        $crossStore->recordStepAndUpdateRequest($crossChain, $c1, $reqC1->with(['quorumCurrent' => 1, 'version' => 2]), new ApprovalStepData(
            id: 'step_cross_1',
            approvalRequestId: 'req_cross_1',
            submissionAttempt: 1,
            stageKey: 'manager',
            stageLabel: 'Manager',
            stageAttempt: 1,
            decision: ApprovalDecision::Approve,
            actorId: '88',
        ), null);
        $crossStore->createRequest($crossChain, $c3, new ApprovalRequestData(
            id: 'req_cross_3',
            chainKey: 'cross_conn_chain',
            subjectType: StExpense::class,
            subjectId: (string) $c3->id,
            tenantScope: null,
            status: ApprovalStatus::Approved,
            version: 1,
        ), null);

        $crossPendingQ = StExpense::query();
        $this->assertTrue($crossStore->applyPendingFilter($crossPendingQ, $crossChain, ['manager'], null, excludeMakerActorId: '1', excludeMakerColumn: 'created_by', excludeVotedActorId: '88'));
        $this->assertStringNotContainsString('tabula_approval_requests', $crossPendingQ->toSql());
        $this->assertSame([$c2->id], $crossPendingQ->pluck('id')->all());

        $crossVotedOnlyQ = StExpense::query();
        $this->assertTrue($crossStore->applyPendingFilter($crossVotedOnlyQ, $crossChain, ['manager'], null, excludeVotedActorId: '88'));
        $this->assertSame([$c2->id], $crossVotedOnlyQ->pluck('id')->all());

        $crossOverdueQ = StExpense::query();
        $this->assertTrue($crossStore->applyStatusFilter($crossOverdueQ, $crossChain, 'overdue', null));
        $this->assertStringNotContainsString('tabula_approval_requests', $crossOverdueQ->toSql());
        $this->assertSame([$c1->id], $crossOverdueQ->pluck('id')->all());

        $crossApprovedQ = StExpense::query();
        $this->assertTrue($crossStore->applyStatusFilter($crossApprovedQ, $crossChain, 'approved', null));
        $this->assertSame([$c3->id], $crossApprovedQ->pluck('id')->all());
    }

    public function test_prune_retention_separate_migration_tag_and_doctor_diagnostics(): void
    {
        // Verify publish groups are separate (core migrations never publish approval tables)
        $corePublishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $approvalPublishes = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-approvals-migrations');

        $this->assertNotEmpty($approvalPublishes);
        foreach (array_keys($corePublishes) as $src) {
            $this->assertStringNotContainsString('tabula_approval', $src);
        }
        $approvalSrcs = implode(',', array_keys($approvalPublishes));
        $this->assertStringContainsString('create_tabula_approval_requests_table', $approvalSrcs);
        $this->assertStringContainsString('create_tabula_approval_steps_table', $approvalSrcs);

        CarbonImmutable::setTestNow('2026-12-01 12:00:00');
        $old = CarbonImmutable::now('UTC')->subDays(120)->format('Y-m-d H:i:s');
        $recent = CarbonImmutable::now('UTC')->subDays(10)->format('Y-m-d H:i:s');

        $insertReq = static function (string $id, string $subjectId, string $status, ?string $completedAt) use ($old): void {
            DB::table('tabula_approval_requests')->insert([
                'id' => $id,
                'chain_key' => 'st_db_chain',
                'subject_type' => StExpense::class,
                'subject_id' => $subjectId,
                'tenant_scope' => '__global__',
                'status' => $status,
                'submission_attempt' => 1,
                'current_stage_key' => $status === 'pending' ? 'manager' : null,
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'completed_at' => $completedAt,
                'version' => 1,
                'created_at' => $old,
                'updated_at' => $old,
            ]);
            DB::table('tabula_approval_steps')->insert([
                'id' => 'step_'.$id,
                'approval_request_id' => $id,
                'submission_attempt' => 1,
                'stage_key' => '_submission',
                'stage_label' => 'Submission',
                'stage_attempt' => 1,
                'decision' => 'submit',
                'decided_at' => $old,
                'created_at' => $old,
                'updated_at' => $old,
            ]);
        };

        $insertReq('req_old_approved', '1', 'approved', $old);
        $insertReq('req_old_rejected', '2', 'rejected', $old);
        $insertReq('req_old_pending', '3', 'pending', null);
        $insertReq('req_recent_approved', '4', 'approved', $recent);

        // retention_days = null -> safe no-op
        config()->set('tabula.approvals.retention_days', null);
        Artisan::call('tabula:prune');
        $this->assertSame(4, DB::table('tabula_approval_requests')->count());

        // retention_days = 90 -> deletes only aged terminal requests & their steps
        config()->set('tabula.approvals.retention_days', 90);
        Artisan::call('tabula:prune');

        $remainingIds = DB::table('tabula_approval_requests')->pluck('id')->all();
        sort($remainingIds);
        $this->assertSame(['req_old_pending', 'req_recent_approved'], $remainingIds);
        $this->assertSame(['step_req_old_pending', 'step_req_recent_approved'], DB::table('tabula_approval_steps')->orderBy('id')->pluck('id')->all());

        // Also safe no-op when approval tables do not exist
        Schema::drop('tabula_approval_steps');
        Schema::drop('tabula_approval_requests');
        $this->assertSame(0, Artisan::call('tabula:prune'));

        // Doctor recognizes ApprovalStatusCell ('tabula:approval-status')
        $doctorExit = Artisan::call('tabula:doctor', ['--path' => [__DIR__]]);
        $this->assertSame(0, $doctorExit);
        $this->assertStringNotContainsString('tabula:approval-status', Artisan::output());
    }
}

final class StExpense extends Model
{
    protected $table = 'st_expenses';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'approval_state' => 'array',
        ];
    }
}

final class StRawExpense extends Model
{
    protected $table = 'st_expenses';

    protected $guarded = [];
}

abstract class AbstractStParityTable extends AbstractTable
{
    abstract protected static function storeDriver(): string;

    protected static function modelClass(): string
    {
        return StExpense::class;
    }

    public function query(): Builder
    {
        $class = static::modelClass();

        return $class::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(function (RowDetail $detail): void {
            $detail->approvalTrail(static::makeChain());
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->use(
            (new ApprovalPlugin(static::makeChain()))
                ->withSubmitAction(static fn ($a) => $a->from(['draft', 'rejected'])),
        );
    }

    protected static function makeChain(): ApprovalChain
    {
        $store = static::storeDriver();

        return ApprovalChain::make('st_parity_chain')
            ->store($store, $store === 'json_column' ? ['column' => 'approval_state'] : [])
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
                ApprovalStage::make('finance', 'Finance')->authorizeRole('finance')->minApprovals(2)->allowReturnToPrevious(),
            ]);
    }
}

final class StDatabaseTable extends AbstractStParityTable
{
    protected static function storeDriver(): string
    {
        return 'database';
    }
}

final class StJsonCastTable extends AbstractStParityTable
{
    protected static function storeDriver(): string
    {
        return 'json_column';
    }
}

final class StJsonRawTable extends AbstractStParityTable
{
    protected static function storeDriver(): string
    {
        return 'json_column';
    }

    protected static function modelClass(): string
    {
        return StRawExpense::class;
    }
}
