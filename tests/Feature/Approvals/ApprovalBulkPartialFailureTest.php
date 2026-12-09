<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Enums\ExecutionMode;
use Tabula\Filters\ApprovalFilter;
use Tabula\Plugins\ApprovalPlugin;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class ApprovalBulkPartialFailureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('blk_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('role')->nullable();
            $table->timestamps();
        });

        Schema::create('blk_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('amount_cents')->default(10_000);
            $table->string('status')->default('draft');
            $table->string('created_by')->nullable();
            $table->string('manager_id')->nullable();
            $table->string('external_id')->nullable();
            $table->string('external_url')->nullable();
            $table->string('external_driver')->nullable();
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

    public function test_bulk_approve_partial_failures_strict_vs_opt_in_all_fail_and_queued_select_all_matching(): void
    {
        Route::table('/blk-approvals', BlkApprovalTable::class)->name('blk.approvals');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Maker', 'role' => 'manager']);
        $reviewer = BlkUser::create(['id' => 2, 'name' => 'Reviewer', 'role' => 'manager']);
        $vp = new GenericUser(['id' => 3, 'name' => 'VP', 'role' => 'vp_finance']);

        // 3 eligible for reviewer (created by 1, on 'manager' stage)
        $e1 = BlkExpense::create(['title' => 'E1', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '1']);
        $e2 = BlkExpense::create(['title' => 'E2', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '1']);
        $e3 = BlkExpense::create(['title' => 'E3', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '1']);
        // 1 created by reviewer (maker_checker_violation)
        $eMaker = BlkExpense::create(['title' => 'EMaker', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '2']);
        // 1 advanced past manager to 'vp' stage where reviewer lacks permission (stage_unauthorized)
        $eVpStage = BlkExpense::create(['title' => 'EVp', 'amount_cents' => 500_000, 'status' => 'draft', 'created_by' => '1']);

        $list = $this->actingAs($submitter)->getJson('/blk-approvals')->assertOk();
        $keys = array_map(static fn (array $row): string => (string) $row['_key'], $list->json('data'));

        // Verify bulk action schema advertises allow_partial_failures only on opt-in action
        $bulkSchema = collect($list->json('schema.bulk_actions'))->keyBy('key');
        $this->assertTrue($bulkSchema->get('review_approval')['allow_partial_failures'] ?? false);
        $this->assertArrayNotHasKey('allow_partial_failures', $bulkSchema->get('strict_review'));

        // Submit all 5 rows (reviewer submits eMaker himself via e1-3 by submitter, eMaker by reviewer)
        foreach ([$keys[0], $keys[1], $keys[2], $keys[4]] as $k) {
            $this->actingAs($submitter)->postJson('/blk-approvals/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $k, 'input' => []])->assertOk();
        }
        $this->actingAs($submitter)->postJson('/blk-approvals/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $keys[3], 'input' => []])->assertOk();

        // Advance E5 to VP stage via neutral manager so reviewer lacks authorization for VP stage
        $otherManager = new GenericUser(['id' => 9, 'name' => 'Other Mgr', 'role' => 'manager']);
        $this->actingAs($otherManager)->postJson('/blk-approvals/action', ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $keys[4], 'input' => ['decision' => 'approve']])->assertOk();

        // 1. Strict atomic bulk (allowPartialFailures(false)): fails whole batch & mutates 0 rows
        $this->actingAs($reviewer)->postJson('/blk-approvals/action', [
            'scope' => 'bulk',
            'action' => 'strict_review',
            'select_all_matching' => false,
            'keys' => $keys,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403);

        $this->assertSame('pending_approval', $e1->fresh()->status);
        $this->assertSame('pending_approval', $e2->fresh()->status);

        // 2. Opt-in partial failures: 3 succeed, 2 fail (maker_checker_violation + stage_unauthorized) -> HTTP 200 warning
        $partialRes = $this->actingAs($reviewer)->postJson('/blk-approvals/action', [
            'scope' => 'bulk',
            'action' => 'review_approval',
            'select_all_matching' => false,
            'keys' => $keys,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $partialRes->assertJsonPath('status', 'warning')
            ->assertJsonPath('meta.total_count', 5)
            ->assertJsonPath('meta.succeeded_count', 3)
            ->assertJsonPath('meta.failed_count', 2)
            ->assertJsonMissingPath('meta.truncated_failure_count');

        $failuresByKey = collect($partialRes->json('meta.partial_failures'))->keyBy('row_key');
        $this->assertSame('maker_checker_violation', $failuresByKey->get($keys[3])['code'] ?? null);
        $this->assertSame('stage_unauthorized', $failuresByKey->get($keys[4])['code'] ?? null);

        $this->assertSame('approved', $e1->fresh()->status);
        $this->assertSame('approved', $e2->fresh()->status);
        $this->assertSame('approved', $e3->fresh()->status);
        $this->assertSame('pending_approval', $eMaker->fresh()->status);
        $this->assertSame('pending_approval', $eVpStage->fresh()->status);

        // 3. When ALL rows in partial-failure batch fail -> status: 'error', succeeded_count: 0
        $allFailRes = $this->actingAs($reviewer)->postJson('/blk-approvals/action', [
            'scope' => 'bulk',
            'action' => 'review_approval',
            'select_all_matching' => false,
            'keys' => [$keys[3], $keys[4]],
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $allFailRes->assertJsonPath('status', 'error')
            ->assertJsonPath('meta.succeeded_count', 0)
            ->assertJsonPath('meta.failed_count', 2);

        // 4. Queued select-all-matching bulk across multiple chunks (chunkSize=2) merges partial failures cleanly
        $q1 = BlkExpense::create(['title' => 'Q1', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '1']);
        $q2 = BlkExpense::create(['title' => 'Q2', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '1']);
        $q3 = BlkExpense::create(['title' => 'Q3', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '2']);
        $newKeys = collect($this->actingAs($submitter)->getJson('/blk-approvals')->json('data'))
            ->whereIn('cells.title', ['Q1', 'Q2', 'Q3'])
            ->pluck('_key')
            ->values()
            ->all();

        foreach ($newKeys as $nk) {
            $this->actingAs($submitter)->postJson('/blk-approvals/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $nk, 'input' => []])->assertOk();
        }

        // Now pending rows total = eMaker, eVpStage, q1, q2, q3 (5 rows across 3 chunks of size 2!)
        $queuedRes = $this->actingAs($reviewer)->postJson('/blk-approvals/action', [
            'scope' => 'bulk',
            'action' => 'queued_partial_review',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['search' => '', 'filters' => ['approval_status' => 'pending_any']],
            'input' => ['decision' => 'approve'],
        ])->assertStatus(202);

        $statusUrl = (string) $queuedRes->json('status_url');
        $pollRes = $this->actingAs($reviewer)->getJson($statusUrl)->assertOk();
        $this->assertSame('warning', $pollRes->json('result.status'), json_encode($pollRes->json('result')));
        $pollRes->assertJsonPath('status', 'completed')
            ->assertJsonPath('result.status', 'warning')
            ->assertJsonPath('result.meta.succeeded_count', 2)
            ->assertJsonPath('result.meta.failed_count', 3);

        $this->assertSame('approved', $q1->fresh()->status);
        $this->assertSame('approved', $q2->fresh()->status);
        $this->assertSame('pending_approval', $q3->fresh()->status);
    }

    public function test_bulk_submit_partial_failures_and_plugin_no_duplicate_keys(): void
    {
        $observedIdempotencyKeys = [];

        Tabula::extendApprovalSubmissionDriver('blk_ext', static function (Container $app, array $config) use (&$observedIdempotencyKeys): ApprovalSubmissionDriver {
            return new class($observedIdempotencyKeys) implements ApprovalSubmissionDriver
            {
                /** @var list<string> */
                private array $keys;

                /**
                 * @param  list<string>  $keys
                 */
                public function __construct(array &$keys)
                {
                    $this->keys = &$keys;
                }

                public function isTransactional(): bool
                {
                    return false;
                }

                public function supportsWithdraw(): bool
                {
                    return false;
                }

                public function canSubmit(Model $model, Request $request, ?ApprovalChain $chain = null): bool
                {
                    return $model->status === 'draft';
                }

                public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
                {
                    $this->keys[] = $context->idempotencyKey;

                    if (str_contains((string) $context->model->title, 'FAIL_EXT')) {
                        throw new RuntimeException('Downstream ERP timeout');
                    }

                    return ApprovalSubmissionResult::submitted(
                        message: 'OK',
                        driverName: 'blk_ext',
                        externalId: 'EXT-'.$context->model->getKey(),
                    );
                }

                public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
                {
                    throw new RuntimeException('Unsupported');
                }
            };
        });

        Route::table('/blk-submit', BlkSubmitPluginTable::class)->name('blk.submit');
        $submitter = new GenericUser(['id' => 10, 'name' => 'Submitter']);

        $d1 = BlkExpense::create(['title' => 'Draft 1', 'status' => 'draft', 'created_by' => '10']);
        $d2 = BlkExpense::create(['title' => 'Draft 2', 'status' => 'draft', 'created_by' => '10']);
        $d3 = BlkExpense::create(['title' => 'Draft 3', 'status' => 'draft', 'created_by' => '10']);
        $already = BlkExpense::create(['title' => 'Already Pending', 'status' => 'pending_approval', 'created_by' => '10']);
        $failExt = BlkExpense::create(['title' => 'FAIL_EXT Row', 'status' => 'draft', 'created_by' => '10']);

        $list = $this->actingAs($submitter)->getJson('/blk-submit')->assertOk();

        // ApprovalPlugin must not duplicate table-defined column/tab/filter/action keys
        $colKeys = array_column($list->json('schema.columns'), 'key');
        $this->assertSame(1, count(array_keys($colKeys, 'approval_status', true)));
        $tabKeys = array_column($list->json('schema.tabs'), 'key');
        $this->assertSame(1, count(array_keys($tabKeys, 'pending_my_approval', true)));
        $filterKeys = array_column($list->json('schema.filters'), 'key');
        $this->assertSame(1, count(array_keys($filterKeys, 'approval_status', true)));
        $bulkKeys = array_column($list->json('schema.bulk_actions'), 'key');
        $this->assertSame(1, count(array_keys($bulkKeys, 'submit_approval', true)));

        $keys = array_map(static fn (array $r): string => (string) $r['_key'], $list->json('data'));

        $res = $this->actingAs($submitter)->postJson('/blk-submit/action', [
            'scope' => 'bulk',
            'action' => 'submit_approval',
            'select_all_matching' => false,
            'keys' => $keys,
            'input' => [],
        ], ['X-Tabula-Idempotency-Key' => 'bulk-batch-header'])->assertOk();

        $this->assertCount(4, $observedIdempotencyKeys);
        $this->assertCount(4, array_unique($observedIdempotencyKeys));
        $this->assertNotContains('bulk-batch-header', $observedIdempotencyKeys);

        $this->assertSame('warning', $res->json('status'), json_encode($res->json()));
        $res->assertJsonPath('status', 'warning')
            ->assertJsonPath('meta.total_count', 5)
            ->assertJsonPath('meta.succeeded_count', 3)
            ->assertJsonPath('meta.failed_count', 2);

        $failuresByKey = collect($res->json('meta.partial_failures'))->keyBy('row_key');
        $this->assertSame('already_submitted', $failuresByKey->get($keys[3])['code'] ?? null);
        $this->assertSame('external_driver_error', $failuresByKey->get($keys[4])['code'] ?? null);

        $this->assertSame('pending_approval', $d1->fresh()->status);
        $this->assertSame('pending_approval', $d2->fresh()->status);
        $this->assertSame('pending_approval', $d3->fresh()->status);
        $this->assertSame('draft', $failExt->fresh()->status);
    }

    public function test_pending_my_approval_tab_counts_and_filters_across_database_and_json_column_stores(): void
    {
        foreach (['database' => '/blk-filter-db', 'json_column' => '/blk-filter-json'] as $driver => $uri) {
            if ($driver === 'database') {
                Route::table($uri, BlkFilterDbTable::class)->name('blk.filter.db');
            } else {
                Route::table($uri, BlkJsonFilterTable::class)->name('blk.filter.json');
            }

            BlkExpense::query()->delete();

            $maker = new GenericUser(['id' => 1, 'name' => 'Maker']);
            $mgrA = new GenericUser(['id' => 2, 'name' => 'Mgr A', 'role' => 'manager']);
            $mgrB = new GenericUser(['id' => 3, 'name' => 'Mgr B', 'role' => 'manager']);
            $vp = new GenericUser(['id' => 4, 'name' => 'VP', 'role' => 'vp_finance']);

            // 1. Pending Manager (created by maker 1, amount 100_000 -> quorum 2 on manager)
            $r1 = BlkExpense::create(['title' => 'QuorumPending', 'amount_cents' => 100_000, 'status' => 'draft', 'created_by' => '1']);
            // 2. Pending Manager (created by mgrA 2 -> maker-blocked for mgrA, actionable for mgrB)
            $r2 = BlkExpense::create(['title' => 'MakerBlockedForA', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '2']);
            // 3. Pending VP Stage (amount 500_000 -> manager approved, now waiting on VP)
            $r3 = BlkExpense::create(['title' => 'VpStageItem', 'amount_cents' => 500_000, 'status' => 'draft', 'created_by' => '1']);
            // 4. Draft (unsubmitted)
            $r4 = BlkExpense::create(['title' => 'StillDraft', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '1']);

            $allKeys = array_map(static fn (array $r): string => (string) $r['_key'], $this->actingAs($maker)->getJson($uri)->json('data'));

            $this->actingAs($maker)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $allKeys[0], 'input' => []])->assertOk();
            $this->actingAs($mgrB)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $allKeys[1], 'input' => []])->assertOk();
            $this->actingAs($maker)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $allKeys[2], 'input' => []])->assertOk();

            // Advance r3 from manager to VP by mgrA (since $mgrA didn't create $r3), leaving r3 in VP stage; also mgrA votes 1/2 on r1
            $this->actingAs($mgrA)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $allKeys[0], 'input' => ['decision' => 'approve']])->assertOk();
            $this->actingAs($mgrA)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $allKeys[2], 'input' => ['decision' => 'approve']])->assertOk();

            // Check for mgrA: already voted on r1 (0), created r2 (blocked), r3 is on VP stage (unauthorized), r4 draft -> 0 pending_my_approval!
            $mgrATab = $this->actingAs($mgrA)->getJson("{$uri}?tab=pending_my_approval")->assertOk();
            $this->assertCount(0, $mgrATab->json('data'), "Store {$driver}: mgrA should have 0 pending approvals");
            $this->assertSame(0, $mgrATab->json('dynamic.tab_counts.pending_my_approval'));

            // Check for mgrB: can vote 2/2 on r1! (submitted r2 so maker-checker blocks r2 for mgrB!) -> 1 pending_my_approval (QuorumPending)
            $mgrBTab = $this->actingAs($mgrB)->getJson("{$uri}?tab=pending_my_approval")->assertOk();
            $this->assertSame(['QuorumPending'], array_column(array_column($mgrBTab->json('data'), 'cells'), 'title'), "Store {$driver}: mgrB should only see QuorumPending");
            $this->assertSame(1, $mgrBTab->json('dynamic.tab_counts.pending_my_approval'));

            // Check boolean filter pending_my_approval=true for VP -> only VpStageItem!
            $vpBool = $this->actingAs($vp)->getJson("{$uri}?filters[pending_my_approval]=true")->assertOk();
            $this->assertSame(['VpStageItem'], array_column(array_column($vpBool->json('data'), 'cells'), 'title'), "Store {$driver}: VP boolean filter mismatch");

            // Check select filter stage:vp -> only VpStageItem!
            $stageFilter = $this->actingAs($mgrA)->getJson("{$uri}?filters[approval_status]=stage:vp")->assertOk();
            $this->assertSame(['VpStageItem'], array_column(array_column($stageFilter->json('data'), 'cells'), 'title'), "Store {$driver}: stage:vp filter mismatch");
        }
    }

    public function test_pending_my_approval_includes_makers_when_no_guard_attached_and_runs_json_store_in_pure_sql(): void
    {
        foreach (['database' => '/blk-noguard-db', 'json_column' => '/blk-noguard-json'] as $driver => $uri) {
            if ($driver === 'database') {
                Route::table($uri, BlkNoGuardDbTable::class)->name('blk.noguard.db');
            } else {
                Route::table($uri, BlkNoGuardJsonTable::class)->name('blk.noguard.json');
            }

            BlkExpense::query()->delete();
            DB::table('tabula_approval_steps')->delete();
            DB::table('tabula_approval_requests')->delete();

            $mgrA = new GenericUser(['id' => 2, 'name' => 'Mgr A', 'role' => 'manager']);
            $mgrB = new GenericUser(['id' => 3, 'name' => 'Mgr B', 'role' => 'manager']);

            // Mgr A creates AND submits their own record on a chain with NO MakerCheckerGuard
            BlkExpense::create(['title' => 'Self Submitted Quorum', 'amount_cents' => 10_000, 'status' => 'draft', 'created_by' => '2']);
            $rowKey = (string) $this->actingAs($mgrA)->getJson($uri)->json('data.0._key');
            $this->actingAs($mgrA)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $rowKey, 'input' => []])->assertOk();

            // Before voting: Mgr A MUST see it in pending_my_approval (and JsonColumn must execute pure SQL without chunkById/whereIn)
            DB::flushQueryLog();
            DB::enableQueryLog();
            $mgrABefore = $this->actingAs($mgrA)->getJson("{$uri}?tab=pending_my_approval")->assertOk();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertSame(['Self Submitted Quorum'], array_column(array_column($mgrABefore->json('data'), 'cells'), 'title'), "Store {$driver}: maker/submitter should see row when no MakerCheckerGuard");
            $this->assertSame(1, $mgrABefore->json('dynamic.tab_counts.pending_my_approval'));

            if ($driver === 'json_column') {
                foreach ($queries as $q) {
                    $sql = (string) ($q['query'] ?? '');
                    $this->assertStringNotContainsString('limit 250', strtolower($sql), 'JsonColumnApprovalStore should use pure SQL rather than chunkById fallback');
                }
            }

            // Mgr A casts vote 1/2 -> now Mgr A has already voted so excluded; Mgr B still sees it!
            $this->actingAs($mgrA)->postJson("{$uri}/action", ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $rowKey, 'input' => ['decision' => 'approve']])->assertOk();

            $mgrAAfter = $this->actingAs($mgrA)->getJson("{$uri}?tab=pending_my_approval")->assertOk();
            $this->assertCount(0, $mgrAAfter->json('data'), "Store {$driver}: already-voted actor must be excluded");
            $this->assertSame(0, $mgrAAfter->json('dynamic.tab_counts.pending_my_approval'));

            $mgrBTab = $this->actingAs($mgrB)->getJson("{$uri}?tab=pending_my_approval")->assertOk();
            $this->assertSame(['Self Submitted Quorum'], array_column(array_column($mgrBTab->json('data'), 'cells'), 'title'));
            $this->assertSame(1, $mgrBTab->json('dynamic.tab_counts.pending_my_approval'));
        }
    }

    public function test_scoped_stage_sql_always_applies_even_alongside_row_dependent_stages(): void
    {
        Route::table('/blk-scoped-mixed', BlkScopedMixedTable::class)->name('blk.scoped.mixed');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
        $mgrA = new GenericUser(['id' => 2, 'name' => 'Mgr A', 'role' => 'manager']);
        $mgrB = new GenericUser(['id' => 3, 'name' => 'Mgr B', 'role' => 'manager']);
        $vp = new GenericUser(['id' => 4, 'name' => 'VP', 'role' => 'vp_finance']);

        $e1 = BlkExpense::create(['title' => 'For Mgr A', 'amount_cents' => 20_000, 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);
        $e2 = BlkExpense::create(['title' => 'For Mgr B', 'amount_cents' => 20_000, 'status' => 'draft', 'created_by' => '1', 'manager_id' => '3']);

        $keys = array_map(static fn (array $r): string => (string) $r['_key'], $this->actingAs($submitter)->getJson('/blk-scoped-mixed')->json('data'));
        foreach ($keys as $k) {
            $this->actingAs($submitter)->postJson('/blk-scoped-mixed/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $k, 'input' => []])->assertOk();
        }

        // Verify scopeQuery SQL clause ('manager_id') is executed even though stage 'vp' is row-dependent
        DB::flushQueryLog();
        DB::enableQueryLog();
        $mgrATab = $this->actingAs($mgrA)->getJson('/blk-scoped-mixed?tab=pending_my_approval')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(['For Mgr A'], array_column(array_column($mgrATab->json('data'), 'cells'), 'title'));
        $foundScopeSql = false;
        foreach ($queries as $q) {
            if (str_contains((string) ($q['query'] ?? ''), 'manager_id')) {
                $foundScopeSql = true;
                break;
            }
        }
        $this->assertTrue($foundScopeSql, 'Expected scopeQuery SQL clause on manager_id to be executed alongside row-dependent stage');

        // Advance e1 to VP stage; VP sees For Mgr A while Mgr B still sees For Mgr B
        $this->actingAs($mgrA)->postJson('/blk-scoped-mixed/action', ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $keys[0], 'input' => ['decision' => 'approve']])->assertOk();

        $vpTab = $this->actingAs($vp)->getJson('/blk-scoped-mixed?tab=pending_my_approval')->assertOk();
        $this->assertSame(['For Mgr A'], array_column(array_column($vpTab->json('data'), 'cells'), 'title'));

        $mgrBTab = $this->actingAs($mgrB)->getJson('/blk-scoped-mixed?tab=pending_my_approval')->assertOk();
        $this->assertSame(['For Mgr B'], array_column(array_column($mgrBTab->json('data'), 'cells'), 'title'));
    }
}

final class BlkUser extends Model implements Authenticatable
{
    use AuthenticatableTrait;

    protected $table = 'blk_users';

    protected $guarded = [];
}

final class BlkExpense extends Model
{
    protected $table = 'blk_expenses';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'approval_state' => 'array',
        ];
    }
}

final class BlkApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return BlkExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
        ];
    }

    public function bulkActions(): array
    {
        $chain = self::makeChain();

        return [
            $chain->toAction('strict_review', 'Strict Review')->allowPartialFailures(false),
            $chain->toAction('queued_partial_review', 'Queued Partial')
                ->mode(ExecutionMode::Queued)
                ->chunkSize(2)
                ->allowPartialFailures(true),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $chain = self::makeChain();

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static fn ($a) => $a->from(['draft'])),
        );
    }

    private static function makeChain(): ApprovalChain
    {
        return ApprovalChain::make('blk_chain_database')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorizeRole('manager'),
                ApprovalStage::make('vp', 'VP')
                    ->when(static fn (BlkExpense $row): bool => $row->amount_cents >= 500_000)
                    ->authorizeRole('vp_finance'),
            ]);
    }
}

abstract class AbstractBlkFilterTable extends AbstractTable
{
    abstract protected static function storeDriver(): string;

    public function query(): Builder
    {
        return BlkExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
        ];
    }

    public function filters(): array
    {
        return [
            ApprovalFilter::pendingMyApproval(static::makeChain()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->use(
            (new ApprovalPlugin(static::makeChain()))
                ->withSubmitAction(static fn ($a) => $a->from(['draft'])),
        );
    }

    protected static function makeChain(): ApprovalChain
    {
        $store = static::storeDriver();

        return ApprovalChain::make("blk_filter_{$store}")
            ->store($store, $store === 'json_column' ? ['column' => 'approval_state'] : [])
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager_quorum', 'Manager Quorum')
                    ->when(static fn (BlkExpense $row): bool => $row->amount_cents === 100_000)
                    ->authorize(static fn (Request $request, ?BlkExpense $row = null): bool => ($request->user()->role ?? null) === 'manager')
                    ->minApprovals(2),
                ApprovalStage::make('manager', 'Manager')
                    ->when(static fn (BlkExpense $row): bool => $row->amount_cents !== 100_000)
                    ->authorizeRole('manager'),
                ApprovalStage::make('vp', 'VP')
                    ->when(static fn (BlkExpense $row): bool => $row->amount_cents >= 500_000)
                    ->authorizeRole('vp_finance'),
            ]);
    }
}

final class BlkFilterDbTable extends AbstractBlkFilterTable
{
    protected static function storeDriver(): string
    {
        return 'database';
    }
}

final class BlkJsonFilterTable extends AbstractBlkFilterTable
{
    protected static function storeDriver(): string
    {
        return 'json_column';
    }
}

final class BlkSubmitPluginTable extends AbstractTable
{
    public function query(): Builder
    {
        return BlkExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        $chain = self::makeChain();

        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
            Column::make('approval_status', 'Custom Approval Col')->component(ApprovalStatusCell::make($chain)),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
            TableTab::pendingMyApproval(self::makeChain()),
        ];
    }

    public function filters(): array
    {
        return [
            ApprovalFilter::make('approval_status', self::makeChain(), 'Custom Filter'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            self::makeChain()->toSubmitAction('submit_approval')
                ->driver('blk_ext')
                ->from(['draft'])
                ->externalReferenceColumns('external_id', 'external_url', 'external_driver')
                ->allowPartialFailures(true),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->use(
            (new ApprovalPlugin(self::makeChain()))
                ->withSubmitAction(static fn ($a) => $a->driver('blk_ext')->from(['draft'])),
        );
    }

    private static function makeChain(): ApprovalChain
    {
        return ApprovalChain::make('blk_submit_chain')
            ->store('database')
            ->submissionDriver('blk_ext')
            ->pendingStatus('pending_approval')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);
    }
}

abstract class AbstractBlkNoGuardTable extends AbstractTable
{
    abstract protected static function storeDriver(): string;

    public function query(): Builder
    {
        return BlkExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $store = static::storeDriver();
        $chain = ApprovalChain::make("blk_noguard_{$store}")
            ->store($store, $store === 'json_column' ? ['column' => 'approval_state'] : [])
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorizeRole('manager')
                    ->minApprovals(2),
            ]);

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static fn ($a) => $a->from(['draft'])),
        );
    }
}

final class BlkNoGuardDbTable extends AbstractBlkNoGuardTable
{
    protected static function storeDriver(): string
    {
        return 'database';
    }
}

final class BlkNoGuardJsonTable extends AbstractBlkNoGuardTable
{
    protected static function storeDriver(): string
    {
        return 'json_column';
    }
}

final class BlkScopedMixedTable extends AbstractTable
{
    public function query(): Builder
    {
        return BlkExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $chain = ApprovalChain::make('blk_scoped_mixed')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorize(static fn (Request $req, BlkExpense $row): bool => (string) $req->user()?->getAuthIdentifier() === (string) $row->manager_id)
                    ->scopeQuery(static function (Builder $query, Request $request, array $actorIds): void {
                        $query->whereIn('manager_id', $actorIds);
                    }),
                ApprovalStage::make('vp', 'VP')
                    ->authorize(static fn (Request $req, BlkExpense $row): bool => ($req->user()->role ?? null) === 'vp_finance' && $row->amount_cents >= 10_000),
            ]);

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static fn ($a) => $a->from(['draft'])),
        );
    }
}
