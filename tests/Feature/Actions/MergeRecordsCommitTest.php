<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\Merge\DuplicateDisposition;
use Tabula\Actions\Merge\MergeExecutionContext;
use Tabula\Actions\Merge\MergeField;
use Tabula\Actions\Merge\MergeFieldStrategy;
use Tabula\Actions\Merge\MergeRecordsExecutor;
use Tabula\Actions\Merge\MergeRelationImpact;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\MakerCheckerResult;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\ApprovalStore;
use Tabula\Details\RowDetail;
use Tabula\Events\TableActionExecuted;
use Tabula\Events\TableRecordMergeApprovalRequested;
use Tabula\Events\TableRecordsMerged;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\MakerCheckerViolationException;
use Tabula\Exceptions\MergeConflictException;
use Tabula\Query\TableQueryContext;
use Tabula\Security\RowLockManager;
use Tabula\TabulaManager;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class MergeRecordsCommitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createCommitTestTables();

        config()->set('tabula.approvals.enabled', true);
        config()->set('tabula.approvals.store', 'database');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        MergeCommitTestState::reset();
        $this->app->make(TabulaManager::class)->clearTenantResolver();
        config()->set('tabula.approvals.drivers.database.scope_resolver', null);

        parent::tearDown();
    }

    public function test_atomic_commit_merges_all_strategies_reparents_relations_soft_deletes_and_redacts_audit(): void
    {
        Event::fake([TableRecordsMerged::class, TableActionExecuted::class]);

        $operator = new GenericUser(['id' => 1, 'name' => 'Lead Ops']);
        $this->actingAs($operator);

        $master = CommitAccount::create([
            'name' => 'Acme Corp',
            'email' => 'old@acme.test',
            'notes' => "Primary note\n---\nShared note",
            'tags' => ['vip', 'enterprise'],
            'credit_limit' => 25000,
            'min_tier' => 10,
            'ssn' => '111-11-1111',
            'is_admin' => false,
            'created_at' => CarbonImmutable::parse('2025-01-01T00:00:00Z'),
        ]);
        $dup = CommitAccount::create([
            'name' => 'Acme LLC',
            'email' => 'billing@acme.test',
            'notes' => "Shared note\n---\nDuplicate note",
            'tags' => ['enterprise', 'emea'],
            'credit_limit' => 40000,
            'min_tier' => 3,
            'ssn' => '999-99-9999',
            'is_admin' => true,
            'created_at' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
        ]);

        // Seed relations on duplicate (plus 1 HasOne profile only on dup -> clean re-parent; 0 on master)
        CommitOrder::create(['account_id' => $dup->id, 'amount_cents' => 1500]);
        CommitOrder::create(['account_id' => $dup->id, 'amount_cents' => 2500]);
        CommitNote::create(['noteable_type' => CommitAccount::class, 'noteable_id' => $dup->id, 'body' => 'Audit']);
        CommitProfile::create(['account_id' => $dup->id, 'website' => 'https://dup.test']);

        $segOverlap = CommitSegment::create(['slug' => 'vip']);
        $segNew = CommitSegment::create(['slug' => 'eu-west']);
        DB::table('commit_account_segment')->insert([
            ['account_id' => $master->id, 'segment_id' => $segOverlap->id, 'role' => 'owner'],
            ['account_id' => $dup->id, 'segment_id' => $segOverlap->id, 'role' => 'secondary'],
            ['account_id' => $dup->id, 'segment_id' => $segNew->id, 'role' => 'migrated-role'],
        ]);

        DB::table('commit_tickets')->insert([
            ['account_id' => $dup->id, 'subject' => 'Onboarding ticket'],
        ]);

        Route::table('/mrg-commit', CommitStandardTable::class)->name('mrg.commit');

        $list = $this->getJson('/mrg-commit')->assertOk()->json('data');
        $kMaster = $list[0]['_key'];
        $kDup = $list[1]['_key'];

        $choices = [
            'name' => ['source' => 'row', 'row_key' => $kMaster],
            'email' => ['source' => 'custom', 'value' => 'ap@acme.example'],
            'notes' => ['source' => 'strategy'],
            'tags' => ['source' => 'strategy'],
            'credit_limit' => ['source' => 'strategy'],
            'min_tier' => ['source' => 'strategy'],
            'display_code' => ['source' => 'strategy'],
            'ssn' => ['source' => 'row', 'row_key' => $kDup],
        ];

        $preview = $this->postJson('/mrg-commit/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kDup, $kMaster], // Pass in descending order to verify deterministic ascending lock order later
            'master_key' => $kMaster,
            'field_choices' => $choices,
        ])->assertOk();

        $token = (string) $preview->json('merge_token');
        $this->assertStringStartsWith('tb_mrg_', $token);

        // Wrong confirmation phrase -> 422 confirmation_phrase_mismatch
        $this->postJson('/mrg-commit/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kDup, $kMaster],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kMaster,
                'field_choices' => $choices,
                'confirm_phrase' => 'WRONG',
            ],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'confirmation_phrase_mismatch')
            ->assertJsonValidationErrors(['input.confirm_phrase']);

        // Track SQL query ordering for FOR UPDATE deadlock freedom
        DB::flushQueryLog();
        DB::enableQueryLog();

        $commitRes = $this->postJson('/mrg-commit/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kDup, $kMaster],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kMaster,
                'field_choices' => $choices,
                'row_versions' => [
                    $kMaster => $preview->json('records.1._version'),
                    $kDup => $preview->json('records.0._version'),
                ],
                'confirm_phrase' => 'MERGE',
            ],
        ], ['Idempotency-Key' => 'idem-merge-1'])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Confirm ascending PK order for lock query
        $lockQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'from "commit_accounts"')
                && str_contains((string) $q['query'], 'order by')
                && str_contains((string) $q['query'], 'asc'),
        ));
        $this->assertNotEmpty($lockQueries, 'Expected deterministic ascending ORDER BY query inside transaction.');

        $commitRes->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('refresh', 'table')
            ->assertJsonPath('clear_selection', true)
            ->assertJsonPath('meta.merge.master_key', $kMaster)
            ->assertJsonPath('meta.merge.absorbed_keys.0', $kDup)
            ->assertJsonPath('meta.merge.disposition', 'soft_delete')
            ->assertJsonPath('meta.merge.reparented_counts.orders', 2)
            ->assertJsonPath('meta.merge.reparented_counts.notes', 1)
            ->assertJsonPath('meta.merge.reparented_counts.profile', 1)
            ->assertJsonPath('meta.merge.reparented_counts.segments', 1)
            ->assertJsonPath('meta.merge.reparented_counts.tickets', 1)
            ->assertJsonPath('meta.merge.approval_status', null);

        // Verify surviving master record attributes & allowlist safety (`is_admin` remains false!)
        $freshMaster = CommitAccount::findOrFail($master->id);
        $this->assertSame('Acme Corp', $freshMaster->name);
        $this->assertSame('ap@acme.example', $freshMaster->email);
        $this->assertSame("Primary note\n---\nShared note\n---\nDuplicate note", $freshMaster->notes);
        $this->assertSame(['vip', 'enterprise', 'emea'], $freshMaster->tags);
        $this->assertSame(40000, $freshMaster->credit_limit);
        $this->assertSame(3, $freshMaster->min_tier);
        $this->assertSame('ACME-1', $freshMaster->display_code);
        $this->assertSame('999-99-9999', $freshMaster->ssn);
        $this->assertFalse($freshMaster->is_admin);

        // Duplicate soft-deleted
        $this->assertNull(CommitAccount::find($dup->id));
        $this->assertNotNull(CommitAccount::withTrashed()->find($dup->id)?->deleted_at);

        // All relations reparented & BelongsToMany pivot column preserved + no duplicate pivot
        $this->assertSame(2, CommitOrder::where('account_id', $master->id)->count());
        $this->assertSame(1, CommitNote::where('noteable_id', $master->id)->count());
        $this->assertSame(1, CommitProfile::where('account_id', $master->id)->count());
        $this->assertSame(2, DB::table('commit_account_segment')->where('account_id', $master->id)->count());
        $this->assertSame('owner', DB::table('commit_account_segment')->where('account_id', $master->id)->where('segment_id', $segOverlap->id)->value('role'));
        $this->assertSame('migrated-role', DB::table('commit_account_segment')->where('account_id', $master->id)->where('segment_id', $segNew->id)->value('role'));
        $this->assertSame(0, DB::table('commit_account_segment')->where('account_id', $dup->id)->count());
        $this->assertSame(1, DB::table('commit_tickets')->where('account_id', $master->id)->count());

        // Temporary merge locks released after commit
        $lockManager = $this->app->make(RowLockManager::class);
        $otherUserReq = Request::create('/');
        $otherUserReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 99, 'name' => 'Checker']));
        $this->assertNull($lockManager->otherHolder('commit_standard', $master->id, $otherUserReq));

        // Audit events verify masked PII is redacted as '[REDACTED]' while fieldProvenance stays intact
        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($kMaster, $kDup, $master, $dup): bool {
            return $ev->masterRowKey === $kMaster
                && $ev->masterRecordId === $master->id
                && $ev->absorbedRowKeys === [$kDup]
                && $ev->absorbedRecordIds === [$dup->id]
                && $ev->winningFields['ssn'] === '[REDACTED]'
                && $ev->winningFields['email'] === 'ap@acme.example'
                && $ev->fieldProvenance['ssn']['source'] === 'row'
                && $ev->fieldProvenance['ssn']['row_key'] === $kDup
                && $ev->fieldProvenance['email']['source'] === 'custom'
                && $ev->reparentedCounts['orders'] === 2
                && $ev->disposition === 'soft_delete';
        });
        Event::assertDispatched(TableActionExecuted::class, 1);

        // Idempotency-Key replay returns cached 200 without re-executing merge or dispatching duplicate events
        $replay = $this->postJson('/mrg-commit/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kDup, $kMaster],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kMaster,
                'field_choices' => $choices,
                'row_versions' => [
                    $kMaster => $preview->json('records.1._version'),
                    $kDup => $preview->json('records.0._version'),
                ],
                'confirm_phrase' => 'MERGE',
            ],
        ], ['Idempotency-Key' => 'idem-merge-1'])->assertOk();
        $this->assertSame('true', $replay->headers->get('Idempotent-Replayed'));
        Event::assertDispatchedTimes(TableRecordsMerged::class, 1);

        // Reusing Idempotency-Key with different payload -> 422 idempotency_key_reused
        $this->postJson('/mrg-commit/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kDup,
                'field_choices' => $choices,
            ],
        ], ['Idempotency-Key' => 'idem-merge-1'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');
    }

    public function test_dispositions_archive_delete_custom_merge_using_and_tx_rollback(): void
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Admin']);
        $this->actingAs($user);

        // 1. Archive disposition with closure
        $a1 = CommitAccount::create(['name' => 'Keep A', 'email' => 'a@t.com']);
        $a2 = CommitAccount::create(['name' => 'Archive B', 'email' => 'b@t.com']);

        MergeCommitTestState::$disposition = DuplicateDisposition::Archive;
        Route::table('/mrg-archive', FlexibleDispositionTable::class)->name('mrg.archive');

        $rows = $this->getJson('/mrg-archive')->assertOk()->json('data');
        $k1 = $rows[0]['_key'];
        $k2 = $rows[1]['_key'];
        $prev1 = $this->postJson('/mrg-archive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$k1, $k2],
        ])->assertOk();

        $this->postJson('/mrg-archive/action', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $prev1->json('merge_token'),
                'master_key' => $k1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $k1]],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.disposition', 'archive');

        $archivedB = CommitAccount::findOrFail($a2->id);
        $this->assertSame('merged', $archivedB->archived_status);
        $this->assertSame($a1->id, $archivedB->merged_into_id);

        // 2. Delete disposition (hard forceDelete)
        $d1 = CommitAccount::create(['name' => 'Keep D1', 'email' => 'd1@t.com']);
        $d2 = CommitAccount::create(['name' => 'Purge D2', 'email' => 'd2@t.com']);
        MergeCommitTestState::$disposition = DuplicateDisposition::Delete;

        $rowsD = $this->getJson('/mrg-archive')->assertOk()->json('data');
        $kd1 = collect($rowsD)->firstWhere('cells.name', 'Keep D1')['_key'];
        $kd2 = collect($rowsD)->firstWhere('cells.name', 'Purge D2')['_key'];
        $prev2 = $this->postJson('/mrg-archive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$kd1, $kd2],
        ])->assertOk();

        $this->postJson('/mrg-archive/action', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$kd1, $kd2],
            'input' => [
                'merge_token' => $prev2->json('merge_token'),
                'master_key' => $kd1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kd1]],
            ],
        ])->assertOk();
        $this->assertNull(CommitAccount::withTrashed()->find($d2->id));

        // 3. Transaction rollback on exception + RowLockManager lock release in finally
        $r1 = CommitAccount::create(['name' => 'Original Name', 'email' => 'r1@t.com']);
        $r2 = CommitAccount::create(['name' => 'Updated Name Candidate', 'email' => 'r2@t.com']);
        CommitOrder::create(['account_id' => $r2->id, 'amount_cents' => 999]);
        MergeCommitTestState::$disposition = DuplicateDisposition::SoftDelete;
        MergeCommitTestState::$throwInsideReparent = true;

        $rowsR = $this->getJson('/mrg-archive')->assertOk()->json('data');
        $kr1 = collect($rowsR)->firstWhere('cells.name', 'Original Name')['_key'];
        $kr2 = collect($rowsR)->firstWhere('cells.name', 'Updated Name Candidate')['_key'];
        $prevR = $this->postJson('/mrg-archive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$kr1, $kr2],
            'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kr2]],
        ])->assertOk();

        $this->postJson('/mrg-archive/action', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$kr1, $kr2],
            'input' => [
                'merge_token' => $prevR->json('merge_token'),
                'master_key' => $kr1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kr2]],
            ],
        ])->assertStatus(500);

        // Master name AND order ownership rolled back cleanly; lock released in finally!
        $this->assertSame('Original Name', CommitAccount::findOrFail($r1->id)->name);
        $this->assertNotNull(CommitAccount::find($r2->id));
        $this->assertSame(0, CommitOrder::where('account_id', $r1->id)->count());

        $otherUserReq = Request::create('/');
        $otherUserReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 77, 'name' => 'Other']));
        $tableName = $this->app->make(FlexibleDispositionTable::class)->name();
        $this->assertNull($this->app->make(RowLockManager::class)->otherHolder($tableName, $r1->id, $otherUserReq));
        $this->assertNull($this->app->make(RowLockManager::class)->otherHolder($tableName, $r2->id, $otherUserReq));

        // 4. SoftDelete misconfiguration on model without SoftDeletes -> 422 disposition_misconfigured
        $c1 = Customer::create(['name' => 'C1', 'email' => 'c1@test.com']);
        $c2 = Customer::create(['name' => 'C2', 'email' => 'c2@test.com']);
        Route::table('/mrg-nosoft', NoSoftDeletesCustomerTable::class)->name('mrg.nosoft');
        $cRows = $this->getJson('/mrg-nosoft')->assertOk()->json('data');
        $ck1 = $cRows[0]['_key'];
        $ck2 = $cRows[1]['_key'];
        $cPrev = $this->postJson('/mrg-nosoft/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_customers',
            'keys' => [$ck1, $ck2],
        ])->assertOk();

        $this->postJson('/mrg-nosoft/action', [
            'scope' => 'bulk',
            'action' => 'merge_customers',
            'keys' => [$ck1, $ck2],
            'input' => [
                'merge_token' => $cPrev->json('merge_token'),
                'master_key' => $ck1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $ck1]],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'disposition_misconfigured');

        // 5. Custom disposition + mergeUsing escape hatch
        MergeCommitTestState::$throwInsideReparent = false;
        MergeCommitTestState::$useCustomMergeUsing = true;
        MergeCommitTestState::$customMergeCalled = 0;

        $prevU = $this->postJson('/mrg-archive/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$kr1, $kr2],
            'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kr2]],
        ])->assertOk();

        $this->postJson('/mrg-archive/action', [
            'scope' => 'bulk',
            'action' => 'merge_flex',
            'keys' => [$kr1, $kr2],
            'input' => [
                'merge_token' => $prevU->json('merge_token'),
                'master_key' => $kr1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kr2]],
            ],
        ])->assertOk();

        $this->assertSame(1, MergeCommitTestState::$customMergeCalled);
        $this->assertSame('Updated Name Candidate', CommitAccount::findOrFail($r1->id)->name);
    }

    public function test_token_expiry_tamper_plan_mismatch_locks_missing_and_toctou_conflicts(): void
    {
        $now = CarbonImmutable::parse('2026-12-09T12:00:00Z');
        CarbonImmutable::setTestNow($now);

        $alice = new GenericUser(['id' => 1, 'name' => 'Alice']);
        $bob = new GenericUser(['id' => 2, 'name' => 'Bob']);
        $this->actingAs($alice);

        $a1 = CommitAccount::create(['name' => 'Acme One', 'email' => 'one@test.com']);
        $a2 = CommitAccount::create(['name' => 'Acme Two', 'email' => 'two@test.com']);
        $a3 = CommitAccount::create(['name' => 'Acme Three', 'email' => 'three@test.com']);

        Route::table('/mrg-sec', CommitStandardTable::class)->name('mrg.sec');
        $rows = $this->getJson('/mrg-sec')->assertOk()->json('data');
        $k1 = $rows[0]['_key'];
        $k2 = $rows[1]['_key'];
        $k3 = $rows[2]['_key'];

        $choices = [
            'name' => ['source' => 'row', 'row_key' => $k1],
            'email' => ['source' => 'row', 'row_key' => $k1],
            'notes' => ['source' => 'strategy'],
            'tags' => ['source' => 'strategy'],
            'credit_limit' => ['source' => 'strategy'],
            'min_tier' => ['source' => 'strategy'],
            'display_code' => ['source' => 'strategy'],
        ];

        $preview = $this->postJson('/mrg-sec/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'master_key' => $k1,
            'field_choices' => $choices,
        ])->assertOk();
        $token = (string) $preview->json('merge_token');

        // 1. Tampered token -> 409 merge_token_invalid
        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $token.'tampered',
                'master_key' => $k1,
                'field_choices' => $choices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_token_invalid');

        // 2. Plan mismatch: change field choice without refreshing preview -> 409 merge_plan_mismatch
        $badChoices = $choices;
        $badChoices['name'] = ['source' => 'row', 'row_key' => $k2];
        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $token,
                'master_key' => $k1,
                'field_choices' => $badChoices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_plan_mismatch');

        // 3. Plan mismatch: flip master_key -> 409 merge_plan_mismatch
        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $token,
                'master_key' => $k2,
                'field_choices' => $choices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_plan_mismatch');

        // 4. Plan mismatch: change keys[] -> 409 merge_plan_mismatch
        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k3],
            'input' => [
                'merge_token' => $token,
                'master_key' => $k1,
                'field_choices' => $choices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_plan_mismatch');

        // 5. Foreign RowLockManager lock on duplicate -> 409 merge_row_locked
        $lockManager = $this->app->make(RowLockManager::class);
        $bobRequest = Request::create('/');
        $bobRequest->setUserResolver(static fn (): GenericUser => $bob);
        $tableName = $this->app->make(CommitStandardTable::class)->name();
        $lockManager->acquire($tableName, $a2->id, $bobRequest, ttlSeconds: 60, blockOtherEditors: true);

        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $token,
                'master_key' => $k1,
                'field_choices' => $choices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'merge_row_locked')
            ->assertJsonPath('conflict_keys.0', $k2);

        $lockManager->release($tableName, $a2->id, $bobRequest);

        // 6. TOCTOU state_hash & _version drift (same second attribute change!) -> 409 merge_version_conflict + fresh rows
        $a2->update(['name' => 'Modified Concurrent Name']);
        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $token,
                'master_key' => $k1,
                'field_choices' => $choices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'merge_version_conflict')
            ->assertJsonPath('rows.1.cells.name', 'Modified Concurrent Name');

        // 7. Token expiry -> 409 merge_token_expired
        CarbonImmutable::setTestNow($now->addMinutes(10));
        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $token,
                'master_key' => $k1,
                'field_choices' => $choices,
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_token_expired');

        // 8. Missing record deleted between fresh preview and commit -> 409 merge_record_missing
        $freshPrev = $this->postJson('/mrg-sec/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k3],
        ])->assertOk();
        $a3->delete();

        $this->postJson('/mrg-sec/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k3],
            'input' => [
                'merge_token' => $freshPrev->json('merge_token'),
                'master_key' => $k1,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $k1],
                    'email' => ['source' => 'row', 'row_key' => $k1],
                    'notes' => ['source' => 'strategy'],
                    'tags' => ['source' => 'strategy'],
                    'credit_limit' => ['source' => 'strategy'],
                    'min_tier' => ['source' => 'strategy'],
                    'display_code' => ['source' => 'strategy'],
                ],
                'confirm_phrase' => 'MERGE',
            ],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'merge_record_missing')
            ->assertJsonPath('conflict_keys.0', $k3);
    }

    public function test_feat_03_approval_chain_maker_checker_handoff_completion_and_revalidate_drift(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Event::fake([
            TableRecordMergeApprovalRequested::class,
            TableRecordsMerged::class,
        ]);

        $maker = new GenericUser(['id' => 10, 'name' => 'Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 20, 'name' => 'Finance Approver', 'role' => 'finance']);

        $master = CommitAccount::create(['name' => 'High Value Master', 'email' => 'hv1@acme.test', 'credit_limit' => 80000]);
        $dup = CommitAccount::create(['name' => 'High Value Dup', 'email' => 'hv2@acme.test', 'credit_limit' => 95000]);
        $originalDupUpdatedAt = $dup->updated_at;
        CommitOrder::create(['account_id' => $dup->id, 'amount_cents' => 5000]);

        Route::table('/mrg-approval', ApprovalGatedMergeTable::class)->name('mrg.approval');

        $this->actingAs($maker);
        $rows = $this->getJson('/mrg-approval')->assertOk()->json('data');
        $kMaster = $rows[0]['_key'];
        $kDup = $rows[1]['_key'];

        $preview = $this->postJson('/mrg-approval/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_approved',
            'keys' => [$kMaster, $kDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kMaster],
                'email' => ['source' => 'row', 'row_key' => $kDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $preview->assertJsonPath('requires_approval', true)
            ->assertJsonPath('approval_chain.key', 'customer_merge_chain')
            ->assertJsonPath('can_commit', true);

        $submitRes = $this->postJson('/mrg-approval/action', [
            'scope' => 'bulk',
            'action' => 'merge_approved',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $preview->json('merge_token'),
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'email' => ['source' => 'row', 'row_key' => $kDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
                'approval_note' => 'Verified duplicate legal entities',
            ],
        ])->assertOk();

        $submitRes->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'info')
            ->assertJsonPath('meta.merge.approval_status', 'pending')
            ->assertJsonPath('meta.merge.chain_key', 'customer_merge_chain');

        $approvalRequestId = (string) $submitRes->json('meta.merge.approval_request_id');
        $this->assertNotEmpty($approvalRequestId);

        // No premature mutations yet!
        $this->assertSame('hv1@acme.test', CommitAccount::findOrFail($master->id)->email);
        $this->assertSame(80000, CommitAccount::findOrFail($master->id)->credit_limit);
        $this->assertNotNull(CommitAccount::find($dup->id));
        $this->assertSame(1, CommitOrder::where('account_id', $dup->id)->count());

        Event::assertDispatched(TableRecordMergeApprovalRequested::class, static function (TableRecordMergeApprovalRequested $ev) use ($approvalRequestId, $kMaster, $kDup): bool {
            return $ev->approvalRequestId === $approvalRequestId
                && $ev->chainKey === 'customer_merge_chain'
                && $ev->masterRowKey === $kMaster
                && $ev->absorbedRowKeys === [$kDup];
        });
        Event::assertNotDispatched(TableRecordsMerged::class);

        // Maker cannot self-approve -> 403 MakerCheckerViolationException
        $chain = ApprovalGatedMergeTable::chain();
        $engine = $this->app->make(ApprovalEngine::class);
        $makerReq = Request::create('/');
        $makerReq->setUserResolver(static fn (): GenericUser => $maker);

        try {
            $engine->recordDecision($chain, $master->fresh(), ApprovalDecision::Approve, $makerReq);
            $this->fail('Expected MakerCheckerViolationException when maker attempts self-approval.');
        } catch (MakerCheckerViolationException) {
            $this->addToAssertionCount(1);
        }

        // Test revalidateOnCommit drift failure via HTTP ApprovalAction while awaiting approval:
        $this->actingAs($checker);
        $dup->update(['email' => 'changed-mid-flight@acme.test']);

        $this->postJson('/mrg-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_version_conflict');

        // Non-partial bulk ApprovalAction path also maps MergeConflictException cleanly to HTTP 409
        $this->postJson('/mrg-approval/action', [
            'scope' => 'bulk',
            'action' => 'bulk_review_approval',
            'keys' => [$kMaster],
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_version_conflict');

        // Approval request remains pending & master unmutated after drift rollback; restore original email + timestamp deterministically to proceed with completion
        $dup->timestamps = false;
        $dup->forceFill([
            'email' => 'hv2@acme.test',
            'updated_at' => $originalDupUpdatedAt,
        ])->save();
        $dup->timestamps = true;
        $pendingRow = DB::table('tabula_approval_requests')->where('id', $approvalRequestId)->first();
        $this->assertSame('pending', $pendingRow->status);
        $this->assertNull(json_decode((string) $pendingRow->meta, true)['pending_merge']['executed_at'] ?? null);

        // Now Checker approves via ApprovalAction -> atomic execution & TableRecordsMerged event!
        $approveRes = $this->postJson('/mrg-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $approveRes->assertJsonPath('ok', true);

        $freshMaster = CommitAccount::findOrFail($master->id);
        $this->assertSame('hv2@acme.test', $freshMaster->email);
        $this->assertSame(95000, $freshMaster->credit_limit);
        $this->assertNull(CommitAccount::find($dup->id));
        $this->assertSame(1, CommitOrder::where('account_id', $master->id)->count());

        $approvedReqRow = DB::table('tabula_approval_requests')->where('id', $approvalRequestId)->first();
        $this->assertSame('approved', $approvedReqRow->status);
        $this->assertNotEmpty(json_decode((string) $approvedReqRow->meta, true)['pending_merge']['executed_at'] ?? null);

        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($approvalRequestId, $master, $dup): bool {
            return $ev->approvalRequestId === $approvalRequestId
                && $ev->masterRecordId === $master->id
                && $ev->absorbedRecordIds === [$dup->id]
                && $ev->reparentedCounts['orders'] === 1;
        });

        // Second direct executeApprovedMerge call is idempotent (does not duplicate or fail)
        $executor = $this->app->make(MergeRecordsExecutor::class);
        $approvalData = $engine->findRequest($chain, $freshMaster, Request::create('/'));
        $this->assertNotNull($approvalData);
        $tableInstance = $this->app->make(ApprovalGatedMergeTable::class);
        $idempotentOutcome = $executor->executeApprovedMerge(
            $tableInstance,
            $tableInstance->resolveConfig(),
            $tableInstance->bulkActions()[0],
            $approvalData,
            Request::create('/'),
        );
        $this->assertSame($freshMaster->id, $idempotentOutcome['master']->id);
        Event::assertDispatchedTimes(TableRecordsMerged::class, 1);
    }

    public function test_feat_03_scoped_subtable_and_route_scoped_approval_completion(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Event::fake([
            TableRecordMergeApprovalRequested::class,
            TableRecordsMerged::class,
        ]);

        $maker = new GenericUser(['id' => 11, 'name' => 'Ops Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 22, 'name' => 'Finance Checker', 'role' => 'finance']);

        // Part A: Scoped sub-table ($this->context()->parent(...)) + maker-gated ActionGroup
        $parentA = CommitAccount::create(['name' => 'Parent A', 'email' => 'pa@scoped.test']);
        $parentB = CommitAccount::create(['name' => 'Parent B', 'email' => 'pb@scoped.test']);

        $ordA1 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 1200]);
        $ordA2 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 3400]);
        $ordB1 = CommitOrder::create(['account_id' => $parentB->id, 'amount_cents' => 5000]);
        $ordB2 = CommitOrder::create(['account_id' => $parentB->id, 'amount_cents' => 6000]);

        Route::table('/mrg-scoped-approval', ScopedApprovalParentMergeTable::class)->name('mrg.scoped.approval');

        $this->actingAs($maker);
        $parentRows = $this->getJson('/mrg-scoped-approval')->assertOk()->json('data');
        $kParentA = $parentRows[0]['_key'];

        $makerDetailA = $this->getJson("/mrg-scoped-approval/row/{$kParentA}/details")->assertOk();
        $previewUrlA = (string) $makerDetailA->json('sub_tables.orders.endpoints.action_preview');
        $actionUrlA = (string) $makerDetailA->json('sub_tables.orders.endpoints.action');
        $kOrdA1 = $makerDetailA->json('sub_tables.orders.data.0._key');
        $kOrdA2 = $makerDetailA->json('sub_tables.orders.data.1._key');

        $scopedPreview = $this->postJson($previewUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_orders',
            'keys' => [$kOrdA1, $kOrdA2],
        ])->assertOk();

        $scopedPreview->assertJsonPath('requires_approval', true)
            ->assertJsonPath('can_commit', true);

        $scopedSubmit = $this->postJson($actionUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_orders',
            'keys' => [$kOrdA1, $kOrdA2],
            'input' => [
                'merge_token' => $scopedPreview->json('merge_token'),
                'master_key' => $kOrdA1,
                'field_choices' => [
                    'amount_cents' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk();

        $scopedSubmit->assertJsonPath('meta.merge.approval_status', 'pending');
        $this->assertNotNull(CommitOrder::find($ordA2->id));
        Event::assertNotDispatched(TableRecordsMerged::class);

        $this->actingAs($checker);
        $checkerDetailA = $this->getJson("/mrg-scoped-approval/row/{$kParentA}/details")->assertOk();
        $checkerActionUrlA = (string) $checkerDetailA->json('sub_tables.orders.endpoints.action');
        $checkerOrdA1 = $checkerDetailA->json('sub_tables.orders.data.0._key');

        $this->postJson($checkerActionUrlA, [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $checkerOrdA1,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(3400, CommitOrder::findOrFail($ordA1->id)->amount_cents);
        $this->assertNull(CommitOrder::find($ordA2->id));
        $this->assertNotNull(CommitOrder::find($ordB1->id));
        $this->assertNotNull(CommitOrder::find($ordB2->id));

        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($ordA1, $ordA2): bool {
            return $ev->tableClass === ScopedApprovalOrdersMergeTable::class
                && $ev->masterRecordId === $ordA1->id
                && $ev->absorbedRecordIds === [$ordA2->id];
        });

        // Part B: Route-parameterized table ($this->context()->route(...)) + maker-gated ActionGroup
        $rMaster = CommitAccount::create(['tenant_id' => 55, 'name' => 'Route Master', 'email' => 'rm1@route.test', 'credit_limit' => 100]);
        $rDup = CommitAccount::create(['tenant_id' => 55, 'name' => 'Route Dup', 'email' => 'rm2@route.test', 'credit_limit' => 500]);
        $rOther = CommitAccount::create(['tenant_id' => 56, 'name' => 'Other Tenant', 'email' => 'other@route.test', 'credit_limit' => 999]);

        Route::table('/mrg-route/{tenantId}/accounts', RouteScopedApprovalMergeTable::class)->name('mrg.route.approval');

        $this->actingAs($maker);
        $routeRows = $this->getJson('/mrg-route/55/accounts')->assertOk()->json('data');
        $this->assertCount(2, $routeRows);
        $kRMaster = $routeRows[0]['_key'];
        $kRDup = $routeRows[1]['_key'];

        $routePreview = $this->postJson('/mrg-route/55/accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_route_approved',
            'keys' => [$kRMaster, $kRDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kRMaster],
                'email' => ['source' => 'row', 'row_key' => $kRDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $this->postJson('/mrg-route/55/accounts/action', [
            'scope' => 'bulk',
            'action' => 'merge_route_approved',
            'keys' => [$kRMaster, $kRDup],
            'input' => [
                'merge_token' => $routePreview->json('merge_token'),
                'master_key' => $kRMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kRMaster],
                    'email' => ['source' => 'row', 'row_key' => $kRDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        $this->actingAs($checker);
        $this->postJson('/mrg-route/55/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kRMaster,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('ok', true);

        $freshRMaster = CommitAccount::findOrFail($rMaster->id);
        $this->assertSame('rm2@route.test', $freshRMaster->email);
        $this->assertSame(500, $freshRMaster->credit_limit);
        $this->assertNull(CommitAccount::find($rDup->id));
        $this->assertNotNull(CommitAccount::find($rOther->id));

        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($rMaster, $rDup): bool {
            return $ev->tableClass === RouteScopedApprovalMergeTable::class
                && $ev->masterRecordId === $rMaster->id
                && $ev->absorbedRecordIds === [$rDup->id];
        });

        // Part C: Custom non-Tabula route fallback binds TableContext::fromRequest($request) and traverses nested ActionGroups
        $cMaster = CommitAccount::create(['tenant_id' => 7, 'name' => 'Nested Master', 'email' => 'n1@route.test', 'credit_limit' => 200]);
        $cDup = CommitAccount::create(['tenant_id' => 7, 'name' => 'Nested Dup', 'email' => 'n2@route.test', 'credit_limit' => 700]);
        $engine = $this->app->make(ApprovalEngine::class);
        $nestedChain = NestedGroupRouteApprovalMergeTable::chain();

        Route::post('/custom-merge-submit/{tenantId}/{accountId}', static function (Request $req) use ($engine, $nestedChain, $cDup): JsonResponse {
            $account = CommitAccount::findOrFail((int) $req->route('accountId'));
            $engine->submit(new ApprovalSubmissionContext(
                model: $account,
                request: $req,
                actor: $req->user(),
                input: [],
                chain: $nestedChain,
                tenantScope: null,
                idempotencyKey: 'nested-route-idem-1',
                config: [
                    'skip_from_state_check' => true,
                    'skip_model_status_update' => true,
                    'meta' => [
                        'pending_merge' => [
                            'version' => 1,
                            'table_class' => NestedGroupRouteApprovalMergeTable::class,
                            'table_name' => 'nested_group_route_approval_merge',
                            'action_key' => 'merge_nested_route',
                            'row_key_column' => 'id',
                            'master_id' => $account->id,
                            'duplicate_ids' => [$cDup->id],
                            'field_choices' => [
                                'email' => ['source' => 'row', 'row_id' => (string) $cDup->id],
                                'credit_limit' => ['source' => 'strategy'],
                            ],
                            'disposition' => 'soft_delete',
                            'revalidate_on_commit' => false,
                            'skip_model_status_update' => true,
                        ],
                    ],
                ],
            ));

            return response()->json(['ok' => true]);
        });

        Route::post('/custom-merge-approve/{tenantId}/{accountId}', static function (Request $req) use ($engine, $nestedChain): JsonResponse {
            $account = CommitAccount::findOrFail((int) $req->route('accountId'));
            $engine->recordDecision($nestedChain, $account, ApprovalDecision::Approve, $req);

            return response()->json(['ok' => true]);
        });

        $this->actingAs($maker);
        $this->postJson("/custom-merge-submit/7/{$cMaster->id}")->assertOk()->assertJsonPath('ok', true);

        $this->actingAs($checker);
        $this->postJson("/custom-merge-approve/7/{$cMaster->id}")->assertOk()->assertJsonPath('ok', true);

        $freshCMaster = CommitAccount::findOrFail($cMaster->id);
        $this->assertSame('n2@route.test', $freshCMaster->email);
        $this->assertSame(700, $freshCMaster->credit_limit);
        $this->assertNull(CommitAccount::find($cDup->id));
    }

    public function test_feat_03_scoped_and_route_scoped_approval_adversarial_edge_cases(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Event::fake([
            TableRecordMergeApprovalRequested::class,
            TableRecordsMerged::class,
        ]);

        $maker = new GenericUser(['id' => 11, 'name' => 'Ops Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 22, 'name' => 'Finance Checker', 'role' => 'finance']);
        $otherEditor = new GenericUser(['id' => 33, 'name' => 'Lock Holder']);

        // 1. Scoped sub-table: cross-parent move, foreign row lock, and reject decision while pending approval
        $parentA = CommitAccount::create(['name' => 'Parent A', 'email' => 'pa@edge.test']);
        $parentB = CommitAccount::create(['name' => 'Parent B', 'email' => 'pb@edge.test']);

        $ordA1 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 1100]);
        $ordA2 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 2200]);
        $ordA3 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 3300]);

        Route::table('/mrg-scoped-edge', ScopedApprovalParentMergeTable::class)->name('mrg.scoped.edge');

        $this->actingAs($maker);
        $parentRows = $this->getJson('/mrg-scoped-edge')->assertOk()->json('data');
        $kParentA = $parentRows[0]['_key'];

        $makerDetailA = $this->getJson("/mrg-scoped-edge/row/{$kParentA}/details")->assertOk();
        $previewUrlA = (string) $makerDetailA->json('sub_tables.orders.endpoints.action_preview');
        $actionUrlA = (string) $makerDetailA->json('sub_tables.orders.endpoints.action');
        $kOrdA1 = $makerDetailA->json('sub_tables.orders.data.0._key');
        $kOrdA2 = $makerDetailA->json('sub_tables.orders.data.1._key');
        $kOrdA3 = $makerDetailA->json('sub_tables.orders.data.2._key');

        $previewMoved = $this->postJson($previewUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_orders',
            'keys' => [$kOrdA1, $kOrdA2],
        ])->assertOk();

        $this->postJson($actionUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_orders',
            'keys' => [$kOrdA1, $kOrdA2],
            'input' => [
                'merge_token' => $previewMoved->json('merge_token'),
                'master_key' => $kOrdA1,
                'field_choices' => [
                    'amount_cents' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        // Reassign ordA2 to parentB while pending: parentA scoped approval MUST fail with 409 merge_record_missing
        $ordA2->update(['account_id' => $parentB->id]);

        $this->actingAs($checker);
        $checkerDetailA = $this->getJson("/mrg-scoped-edge/row/{$kParentA}/details")->assertOk();
        $checkerActionUrlA = (string) $checkerDetailA->json('sub_tables.orders.endpoints.action');
        $checkerOrdA1 = $checkerDetailA->json('sub_tables.orders.data.0._key');

        $this->postJson($checkerActionUrlA, [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $checkerOrdA1,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_record_missing');

        $this->assertSame(1100, CommitOrder::findOrFail($ordA1->id)->amount_cents);
        $this->assertNotNull(CommitOrder::find($ordA2->id));
        Event::assertNotDispatched(TableRecordsMerged::class);

        // Rejecting the pending request leaves ordA1 unmerged and allows a fresh submission
        $this->postJson($checkerActionUrlA, [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $checkerOrdA1,
            'input' => ['decision' => 'reject', 'reason' => 'Duplicate moved parent'],
        ])->assertOk()->assertJsonPath('ok', true);
        Event::assertNotDispatched(TableRecordsMerged::class);

        // Fresh scoped pending merge: foreign RowLockManager lock blocks with 409 merge_row_locked before commit
        $this->actingAs($maker);
        $previewLock = $this->postJson($previewUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_orders',
            'keys' => [$kOrdA1, $kOrdA3],
        ])->assertOk();

        $this->postJson($actionUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_orders',
            'keys' => [$kOrdA1, $kOrdA3],
            'input' => [
                'merge_token' => $previewLock->json('merge_token'),
                'master_key' => $kOrdA1,
                'field_choices' => [
                    'amount_cents' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        $lockManager = $this->app->make(RowLockManager::class);
        $otherReq = Request::create('/');
        $otherReq->setUserResolver(static fn (): GenericUser => $otherEditor);
        $scopedTableName = $this->app->make(ScopedApprovalOrdersMergeTable::class)->name();
        $lockManager->acquire($scopedTableName, $ordA3->id, $otherReq, ttlSeconds: 60, blockOtherEditors: true);

        $this->actingAs($checker);
        $this->postJson($checkerActionUrlA, [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $checkerOrdA1,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_row_locked');
        $lockManager->release($scopedTableName, $ordA3->id, $otherReq);

        // 2. Route-scoped multi-prefix table where BOTH ActionGroup and MergeRecordsAction restrict to ops maker:
        //    cross-tenant approval is blocked cleanly without touching tenant 55 records
        $rMaster = CommitAccount::create(['tenant_id' => 55, 'name' => 'Strict Master', 'email' => 's1@route.test', 'credit_limit' => 100]);
        $rDup = CommitAccount::create(['tenant_id' => 55, 'name' => 'Strict Dup', 'email' => 's2@route.test', 'credit_limit' => 450]);
        CommitAccount::create(['tenant_id' => 56, 'name' => 'Foreign Tenant', 'email' => 'f56@route.test', 'credit_limit' => 999]);

        Route::table('/mrg-strict-admin/{tenantId}/accounts', RouteScopedStrictActionMergeTable::class)->name('mrg.strict.admin');
        Route::table('/mrg-strict-portal/{tenantId}/accounts', RouteScopedStrictActionMergeTable::class)->name('mrg.strict.portal');

        $this->actingAs($maker);
        $portalRows55 = $this->getJson('/mrg-strict-portal/55/accounts')->assertOk()->json('data');
        $kRMaster = $portalRows55[0]['_key'];
        $kRDup = $portalRows55[1]['_key'];

        $strictPreview = $this->postJson('/mrg-strict-portal/55/accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kRMaster, $kRDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kRMaster],
                'email' => ['source' => 'row', 'row_key' => $kRDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $this->postJson('/mrg-strict-portal/55/accounts/action', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kRMaster, $kRDup],
            'input' => [
                'merge_token' => $strictPreview->json('merge_token'),
                'master_key' => $kRMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kRMaster],
                    'email' => ['source' => 'row', 'row_key' => $kRDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        // Cross-tenant attempt using tenant 56 route cannot decode tenant 55 row_key or complete tenant 55's merge
        $portalRows56 = $this->actingAs($checker)->getJson('/mrg-strict-portal/56/accounts')->assertOk()->json('data');
        $kTenant56Row = $portalRows56[0]['_key'];
        $this->postJson('/mrg-strict-portal/56/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kRMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403);
        $this->postJson('/mrg-strict-portal/56/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kTenant56Row,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'approval_state_conflict');
        $this->assertNotNull(CommitAccount::find($rDup->id));

        // Direct ApprovalEngine call on a tenantId=56 route request must fail with MergeConflictException (never merge tenant 55)
        Route::post('/mrg-strict-portal/{tenantId}/direct-approve/{accountId}', static function (Request $req): JsonResponse {
            $account = CommitAccount::findOrFail((int) $req->route('accountId'));
            app(ApprovalEngine::class)->recordDecision(
                RouteScopedStrictActionMergeTable::chain(),
                $account,
                ApprovalDecision::Approve,
                $req,
            );

            return response()->json(['ok' => true]);
        })->name('mrg.strict.portal.direct');

        try {
            $this->withoutExceptionHandling()
                ->actingAs($checker)
                ->postJson("/mrg-strict-portal/56/direct-approve/{$rMaster->id}");
            $this->fail('Expected MergeConflictException when approving tenant 55 merge from tenant 56 route.');
        } catch (MergeConflictException) {
            $this->addToAssertionCount(1);
        } finally {
            $this->withExceptionHandling();
            $this->assertNotNull(CommitAccount::find($rDup->id));
        }
    }

    public function test_feat_03_scoped_zero_stage_auto_approval_strict_action_auth_and_tampered_target_rejection(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Event::fake([
            TableRecordMergeApprovalRequested::class,
            TableRecordsMerged::class,
        ]);

        $maker = new GenericUser(['id' => 11, 'name' => 'Ops Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 22, 'name' => 'Finance Checker', 'role' => 'finance']);

        // A. Route-scoped multi-prefix table where BOTH ActionGroup and MergeRecordsAction deny checker:
        //    TOCTOU drift yields 409, and valid approval by checker completes merge cleanly
        $rMaster = CommitAccount::create(['tenant_id' => 55, 'name' => 'Strict Master', 'email' => 's1@route.test', 'credit_limit' => 100]);
        $rDup = CommitAccount::create(['tenant_id' => 55, 'name' => 'Strict Dup', 'email' => 's2@route.test', 'credit_limit' => 450]);

        Route::table('/mrg-strict2-admin/{tenantId}/accounts', RouteScopedStrictActionMergeTable::class)->name('mrg.strict2.admin');
        Route::table('/mrg-strict2-portal/{tenantId}/accounts', RouteScopedStrictActionMergeTable::class)->name('mrg.strict2.portal');

        // Checker cannot even see or preview the maker-only MergeRecordsAction
        $this->actingAs($checker);
        $checkerRows = $this->getJson('/mrg-strict2-portal/55/accounts')->assertOk()->json('data');
        $this->postJson('/mrg-strict2-portal/55/accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$checkerRows[0]['_key'], $checkerRows[1]['_key']],
        ])->assertStatus(404);

        $this->actingAs($maker);
        $makerRows = $this->getJson('/mrg-strict2-portal/55/accounts')->assertOk()->json('data');
        $kRMaster = $makerRows[0]['_key'];
        $kRDup = $makerRows[1]['_key'];

        $preview = $this->postJson('/mrg-strict2-portal/55/accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kRMaster, $kRDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kRMaster],
                'email' => ['source' => 'row', 'row_key' => $kRDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kRMaster, $kRDup],
            'input' => [
                'merge_token' => $preview->json('merge_token'),
                'master_key' => $kRMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kRMaster],
                    'email' => ['source' => 'row', 'row_key' => $kRDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        // Modify rDup while pending -> checker approval catches version/state_hash drift (409)
        $rDup->update(['credit_limit' => 777]);
        $this->actingAs($checker);
        $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kRMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409);

        // Reject first request so master can be resubmitted cleanly after drift
        $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kRMaster,
            'input' => ['decision' => 'reject', 'reason' => 'Stale snapshot'],
        ])->assertOk();

        $this->actingAs($maker);
        $preview2 = $this->postJson('/mrg-strict2-portal/55/accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kRMaster, $kRDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kRMaster],
                'email' => ['source' => 'row', 'row_key' => $kRDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kRMaster, $kRDup],
            'input' => [
                'merge_token' => $preview2->json('merge_token'),
                'master_key' => $kRMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kRMaster],
                    'email' => ['source' => 'row', 'row_key' => $kRDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        $this->actingAs($checker);
        $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kRMaster,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(777, CommitAccount::findOrFail($rMaster->id)->credit_limit);
        $this->assertSame('s2@route.test', CommitAccount::findOrFail($rMaster->id)->email);
        $this->assertNull(CommitAccount::find($rDup->id));

        // B. 0-stage auto-approve chain on a scoped sub-table resolves parent scope inside ApprovalEngine::submit()
        $parentA = CommitAccount::create(['name' => 'Zero Stage Parent A', 'email' => 'zpa@scoped.test']);
        $parentB = CommitAccount::create(['name' => 'Zero Stage Parent B', 'email' => 'zpb@scoped.test']);
        $ordA1 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 1000]);
        $ordA2 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 2500]);
        $ordB1 = CommitOrder::create(['account_id' => $parentB->id, 'amount_cents' => 4000]);

        Route::table('/mrg-scoped-zero', ScopedZeroStageParentMergeTable::class)->name('mrg.scoped.zero');

        $this->actingAs($maker);
        $zeroParents = $this->getJson('/mrg-scoped-zero')->assertOk()->json('data');
        $kZeroParentA = collect($zeroParents)->firstWhere('cells.name', 'Zero Stage Parent A')['_key'];
        $zeroDetailA = $this->getJson("/mrg-scoped-zero/row/{$kZeroParentA}/details")->assertOk();
        $zeroPreviewUrl = (string) $zeroDetailA->json('sub_tables.orders.endpoints.action_preview');
        $zeroActionUrl = (string) $zeroDetailA->json('sub_tables.orders.endpoints.action');
        $kZ1 = $zeroDetailA->json('sub_tables.orders.data.0._key');
        $kZ2 = $zeroDetailA->json('sub_tables.orders.data.1._key');

        $zeroPreview = $this->postJson($zeroPreviewUrl, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_zero',
            'keys' => [$kZ1, $kZ2],
        ])->assertOk();

        $this->postJson($zeroActionUrl, [
            'scope' => 'bulk',
            'action' => 'merge_scoped_zero',
            'keys' => [$kZ1, $kZ2],
            'input' => [
                'merge_token' => $zeroPreview->json('merge_token'),
                'master_key' => $kZ1,
                'field_choices' => [
                    'amount_cents' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(2500, CommitOrder::findOrFail($ordA1->id)->amount_cents);
        $this->assertNull(CommitOrder::find($ordA2->id));
        $this->assertNotNull(CommitOrder::find($ordB1->id));

        // C. Non-MergeRecordsAction key in pending_merge throws MergeConflictException (409), not TypeError
        $badTargetAcc = CommitAccount::create(['tenant_id' => 55, 'name' => 'Bad Action Key', 'email' => 'bad@route.test', 'credit_limit' => 100]);
        $badDupAcc = CommitAccount::create(['tenant_id' => 55, 'name' => 'Bad Action Dup', 'email' => 'bad2@route.test', 'credit_limit' => 200]);

        $this->actingAs($maker);
        $badRows = $this->getJson('/mrg-strict2-portal/55/accounts')->assertOk()->json('data');
        $kBad = collect($badRows)->firstWhere('cells.name', 'Bad Action Key')['_key'];
        $kBadDup = collect($badRows)->firstWhere('cells.name', 'Bad Action Dup')['_key'];

        $badPrev = $this->postJson('/mrg-strict2-portal/55/accounts/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kBad, $kBadDup],
        ])->assertOk();

        $badSubmit = $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'bulk',
            'action' => 'merge_route_strict',
            'keys' => [$kBad, $kBadDup],
            'input' => [
                'merge_token' => $badPrev->json('merge_token'),
                'master_key' => $kBad,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kBad],
                    'email' => ['source' => 'row', 'row_key' => $kBad],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk();

        $badReqId = (string) $badSubmit->json('meta.merge.approval_request_id');
        $badRow = DB::table('tabula_approval_requests')->where('id', $badReqId)->first();
        $badMeta = json_decode((string) $badRow->meta, true);
        $badMeta['pending_merge']['action_key'] = 'non_merge_ping';
        DB::table('tabula_approval_requests')->where('id', $badReqId)->update([
            'meta' => json_encode($badMeta, JSON_THROW_ON_ERROR),
        ]);

        $this->actingAs($checker);
        $this->postJson('/mrg-strict2-portal/55/accounts/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kBad,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_plan_mismatch');
    }

    public function test_column_sensitive_dlp_commit_enforcement_and_audit_redaction(): void
    {
        Event::fake([TableRecordsMerged::class, TableActionExecuted::class]);

        $operator = new GenericUser(['id' => 1, 'name' => 'DLP Operator']);
        $this->actingAs($operator);

        $master = CommitAccount::create([
            'name' => 'DLP Master',
            'email' => 'dlp1@acme.test',
            'ssn' => '111-11-1111',
            'notes' => 'CONFIDENTIAL-NOTE-1',
        ]);
        $dup = CommitAccount::create([
            'name' => 'DLP Dup',
            'email' => 'dlp2@acme.test',
            'ssn' => '999-99-9999',
            'notes' => 'CONFIDENTIAL-NOTE-2',
        ]);

        Route::table('/mrg-dlp-commit', SensitiveDlpCommitTable::class)->name('mrg.dlp.commit');

        $rows = $this->getJson('/mrg-dlp-commit')->assertOk()->json('data');
        $kMaster = $rows[0]['_key'];
        $kDup = $rows[1]['_key'];

        $preview = $this->postJson('/mrg-dlp-commit/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_commit',
            'keys' => [$kMaster, $kDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kMaster],
                'ssn' => ['source' => 'row', 'row_key' => $kDup],
            ],
        ])->assertOk();

        $fieldsByKey = collect($preview->json('fields'))->keyBy('key');
        $this->assertArrayHasKey('name', $fieldsByKey);
        $this->assertArrayHasKey('ssn', $fieldsByKey);
        $this->assertArrayNotHasKey('notes', $fieldsByKey);
        $this->assertStringNotContainsString('111-11-1111', (string) $preview->getContent());
        $this->assertStringNotContainsString('999-99-9999', (string) $preview->getContent());
        $this->assertStringNotContainsString('CONFIDENTIAL-NOTE-1', (string) $preview->getContent());
        $this->assertSame('[REDACTED]', $fieldsByKey['ssn']['resolved_value']);
        $this->assertSame('[REDACTED]', $fieldsByKey['ssn']['resolved_display']);
        $this->assertSame('DLP Master', $preview->json('records.0.display_label'));

        $token = (string) $preview->json('merge_token');

        // Tampering sensitive `notes` (without allowMasked + authorize) into commit field_choices -> 422
        $this->postJson('/mrg-dlp-commit/action', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_commit',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'ssn' => ['source' => 'row', 'row_key' => $kDup],
                    'notes' => ['source' => 'row', 'row_key' => $kDup],
                ],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['input.field_choices.notes']);

        // Valid commit updates DB attribute cleanly while redacting TableRecordsMerged::$winningFields
        $this->postJson('/mrg-dlp-commit/action', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_commit',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'ssn' => ['source' => 'row', 'row_key' => $kDup],
                ],
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $freshMaster = CommitAccount::findOrFail($master->id);
        $this->assertSame('999-99-9999', $freshMaster->ssn);
        $this->assertNull(CommitAccount::find($dup->id));

        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($master, $dup, $kDup): bool {
            return $ev->masterRecordId === $master->id
                && $ev->absorbedRecordIds === [$dup->id]
                && $ev->winningFields['name'] === 'DLP Master'
                && $ev->winningFields['ssn'] === '[REDACTED]'
                && $ev->fieldProvenance['ssn']['source'] === 'row'
                && $ev->fieldProvenance['ssn']['row_key'] === $kDup;
        });
    }

    public function test_column_sensitive_dlp_commit_strategies_custom_input_json_and_approval(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Event::fake([
            TableRecordMergeApprovalRequested::class,
            TableRecordsMerged::class,
            TableActionExecuted::class,
        ]);

        $maker = new GenericUser(['id' => 11, 'name' => 'DLP Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 22, 'name' => 'DLP Checker', 'role' => 'finance']);

        $master = CommitAccount::create([
            'name' => 'Safe Co Master',
            'email' => 'safe1@acme.test',
            'ssn' => '111-22-3333',
            'credit_limit' => 25000,
            'tags' => ['tier' => 'GOLD-SECRET'],
            'notes' => 'HIDDEN-SENSITIVE-1',
        ]);
        $dup = CommitAccount::create([
            'name' => 'Safe Co Dup',
            'email' => 'safe2@acme.test',
            'ssn' => '444-55-6666',
            'credit_limit' => 90000,
            'tags' => ['tier' => 'PLATINUM-SECRET'],
            'notes' => 'HIDDEN-SENSITIVE-2',
        ]);

        Route::table('/mrg-dlp-adv', SensitiveDlpAdversarialCommitTable::class)->name('mrg.dlp.adv');

        // 1. Immediate commit: sensitive(true) MoneyCell, sensitive('pii') custom input, hidden sensitive alias, auth-only field, JSON path
        MergeCommitTestState::$requireDlpApproval = false;
        $this->actingAs($maker);
        $rows = $this->getJson('/mrg-dlp-adv')->assertOk()->json('data');
        $kMaster = $rows[0]['_key'];
        $kDup = $rows[1]['_key'];

        $preview = $this->postJson('/mrg-dlp-adv/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_adv',
            'keys' => [$kMaster, $kDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kMaster],
                'ssn' => ['source' => 'custom', 'value' => '555-00-5555'],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $rawPreview = (string) $preview->getContent();
        $this->assertStringNotContainsString('111-22-3333', $rawPreview);
        $this->assertStringNotContainsString('444-55-6666', $rawPreview);
        $this->assertStringNotContainsString('555-00-5555', $rawPreview);
        $this->assertStringNotContainsString('$250.00', $rawPreview);
        $this->assertStringNotContainsString('$900.00', $rawPreview);
        $this->assertStringNotContainsString('90000', $rawPreview);
        $this->assertStringNotContainsString('GOLD-SECRET', $rawPreview);
        $this->assertStringNotContainsString('HIDDEN-SENSITIVE', $rawPreview);

        // display_label & danger_confirm.message skip leading sensitive columns and resolve `name`
        $this->assertSame('Safe Co Master', $preview->json('records.0.display_label'));
        $this->assertSame('Safe Co Dup', $preview->json('records.1.display_label'));
        $this->assertStringContainsString('Safe Co Master', (string) $preview->json('danger_confirm.message'));
        $this->assertStringNotContainsString('111-22-3333', (string) $preview->json('danger_confirm.message'));

        $fieldsByKey = collect($preview->json('fields'))->keyBy('key');
        $this->assertArrayHasKey('ssn', $fieldsByKey);
        $this->assertArrayHasKey('credit_limit', $fieldsByKey);
        $this->assertArrayNotHasKey('ssn_auth_only', $fieldsByKey);
        $this->assertArrayNotHasKey('tier_blocked', $fieldsByKey);
        $this->assertArrayNotHasKey('notes_alias', $fieldsByKey);

        // Non-MaskedTextCell sensitive columns (MoneyCell & custom-input TextCell) redact both values_by_row and resolved values
        $this->assertSame('[REDACTED]', $fieldsByKey['credit_limit']['values_by_row'][$kMaster]['raw']);
        $this->assertSame('[REDACTED]', $fieldsByKey['credit_limit']['values_by_row'][$kMaster]['display']);
        $this->assertSame('[REDACTED]', $fieldsByKey['credit_limit']['resolved_value']);
        $this->assertSame('[REDACTED]', $fieldsByKey['credit_limit']['resolved_display']);
        $this->assertSame('[REDACTED]', $fieldsByKey['ssn']['resolved_value']);
        $this->assertSame('[REDACTED]', $fieldsByKey['ssn']['resolved_display']);

        $token = (string) $preview->json('merge_token');

        // Tampering excluded fields (missing allowMasked, JSON path sensitive, or alias of hidden sensitive column) -> 422
        foreach (['ssn_auth_only', 'tier_blocked', 'notes_alias'] as $tamperedKey) {
            $this->postJson('/mrg-dlp-adv/action', [
                'scope' => 'bulk',
                'action' => 'merge_dlp_adv',
                'keys' => [$kMaster, $kDup],
                'input' => [
                    'merge_token' => $token,
                    'master_key' => $kMaster,
                    'confirm_phrase' => 'MERGE',
                    'field_choices' => [
                        'name' => ['source' => 'row', 'row_key' => $kMaster],
                        $tamperedKey => ['source' => 'row', 'row_key' => $kDup],
                    ],
                ],
            ])->assertStatus(422)->assertJsonValidationErrors(["input.field_choices.{$tamperedKey}"]);
        }

        // Valid commit persists custom SSN + Max credit_limit in DB while redacting commit toast and audit event
        $commitRes = $this->postJson('/mrg-dlp-adv/action', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_adv',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $token,
                'master_key' => $kMaster,
                'confirm_phrase' => 'MERGE',
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'ssn' => ['source' => 'custom', 'value' => '555-00-5555'],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertStringContainsString('Safe Co Master', (string) $commitRes->json('message'));
        $this->assertStringNotContainsString('555-00-5555', (string) $commitRes->json('message'));
        $this->assertStringNotContainsString('111-22-3333', (string) $commitRes->json('message'));

        $freshMaster = CommitAccount::findOrFail($master->id);
        $this->assertSame('555-00-5555', $freshMaster->ssn);
        $this->assertSame(90000, $freshMaster->credit_limit);

        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($master): bool {
            return $ev->masterRecordId === $master->id
                && $ev->winningFields['ssn'] === '[REDACTED]'
                && $ev->winningFields['credit_limit'] === '[REDACTED]';
        });

        // 2. FEAT-03 approval completion on sensitive(true) columns also emits '[REDACTED]' winningFields
        MergeCommitTestState::$requireDlpApproval = true;
        $aMaster = CommitAccount::create([
            'name' => 'Approval DLP Master',
            'email' => 'adlp1@acme.test',
            'ssn' => '777-11-1111',
            'credit_limit' => 10000,
        ]);
        $aDup = CommitAccount::create([
            'name' => 'Approval DLP Dup',
            'email' => 'adlp2@acme.test',
            'ssn' => '888-22-2222',
            'credit_limit' => 55000,
        ]);

        $rows2 = $this->getJson('/mrg-dlp-adv')->assertOk()->json('data');
        $kAMaster = collect($rows2)->firstWhere('cells.name', 'Approval DLP Master')['_key'];
        $kADup = collect($rows2)->firstWhere('cells.name', 'Approval DLP Dup')['_key'];

        $appPreview = $this->postJson('/mrg-dlp-adv/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_adv',
            'keys' => [$kAMaster, $kADup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kAMaster],
                'ssn' => ['source' => 'row', 'row_key' => $kADup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $this->postJson('/mrg-dlp-adv/action', [
            'scope' => 'bulk',
            'action' => 'merge_dlp_adv',
            'keys' => [$kAMaster, $kADup],
            'input' => [
                'merge_token' => $appPreview->json('merge_token'),
                'master_key' => $kAMaster,
                'confirm_phrase' => 'MERGE',
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kAMaster],
                    'ssn' => ['source' => 'row', 'row_key' => $kADup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        $this->actingAs($checker);
        $this->postJson('/mrg-dlp-adv/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kAMaster,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('ok', true);

        $freshAMaster = CommitAccount::findOrFail($aMaster->id);
        $this->assertSame('888-22-2222', $freshAMaster->ssn);
        $this->assertSame(55000, $freshAMaster->credit_limit);

        Event::assertDispatched(TableRecordsMerged::class, static function (TableRecordsMerged $ev) use ($aMaster): bool {
            return $ev->masterRecordId === $aMaster->id
                && $ev->winningFields['ssn'] === '[REDACTED]'
                && $ev->winningFields['credit_limit'] === '[REDACTED]';
        });
    }

    public function test_octane_statelessness_across_sequential_tenants_and_actors(): void
    {
        $user1 = new GenericUser(['id' => 101, 'name' => 'Tenant 1 User']);
        $user2 = new GenericUser(['id' => 202, 'name' => 'Tenant 2 User']);

        $t1a = CommitAccount::create(['tenant_id' => 1, 'name' => 'T1 A', 'email' => 't1a@test.com']);
        $t1b = CommitAccount::create(['tenant_id' => 1, 'name' => 'T1 B', 'email' => 't1b@test.com']);
        $t2a = CommitAccount::create(['tenant_id' => 2, 'name' => 'T2 A', 'email' => 't2a@test.com']);
        $t2b = CommitAccount::create(['tenant_id' => 2, 'name' => 'T2 B', 'email' => 't2b@test.com']);

        /** @var TabulaManager $tabula */
        $tabula = $this->app->make(TabulaManager::class);
        $tabula->resolveTenantUsing(static fn (Request $req): string => 'tenant:'.(string) MergeCommitTestState::$activeTenantId);

        Route::table('/mrg-octane', TenantScopedCommitTable::class)->name('mrg.octane');

        // Cycle 1: Tenant 1 / User 1 mints a merge token
        MergeCommitTestState::$activeTenantId = 1;
        $this->actingAs($user1);
        $t1Rows = $this->getJson('/mrg-octane')->assertOk()->json('data');
        $prevT1 = $this->postJson('/mrg-octane/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$t1Rows[0]['_key'], $t1Rows[1]['_key']],
        ])->assertOk();
        $t1Token = (string) $prevT1->json('merge_token');

        // Cycle 2: Tenant 2 / User 2 using the SAME singleton MergeRecordsExecutor & MergeTokenCodec
        MergeCommitTestState::$activeTenantId = 2;
        $this->actingAs($user2);
        $t2Rows = $this->getJson('/mrg-octane')->assertOk()->json('data');

        // Cannot replay Tenant 1 token in Tenant 2 -> 409 merge_token_invalid
        $this->postJson('/mrg-octane/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$t2Rows[0]['_key'], $t2Rows[1]['_key']],
            'input' => [
                'merge_token' => $t1Token,
                'master_key' => $t2Rows[0]['_key'],
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $t2Rows[0]['_key']],
                    'email' => ['source' => 'row', 'row_key' => $t2Rows[0]['_key']],
                ],
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_token_invalid');

        // Valid Tenant 2 commit succeeds without any stale state from Cycle 1
        $prevT2 = $this->postJson('/mrg-octane/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$t2Rows[0]['_key'], $t2Rows[1]['_key']],
        ])->assertOk();

        $this->postJson('/mrg-octane/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$t2Rows[0]['_key'], $t2Rows[1]['_key']],
            'input' => [
                'merge_token' => $prevT2->json('merge_token'),
                'master_key' => $t2Rows[0]['_key'],
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $t2Rows[0]['_key']],
                    'email' => ['source' => 'row', 'row_key' => $t2Rows[0]['_key']],
                ],
            ],
        ])->assertOk();

        $this->assertNull(CommitAccount::find($t2b->id));
        $this->assertNotNull(CommitAccount::find($t1b->id));
    }

    public function test_scoped_subtable_merge_and_cross_scope_token_isolation(): void
    {
        $user = new GenericUser(['id' => 301, 'name' => 'Scoped Operator']);
        $parentA = CommitAccount::create(['name' => 'Account A', 'email' => 'a@scoped.test']);
        $parentB = CommitAccount::create(['name' => 'Account B', 'email' => 'b@scoped.test']);

        $ordA1 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 1200]);
        $ordA2 = CommitOrder::create(['account_id' => $parentA->id, 'amount_cents' => 3400]);
        $ordB1 = CommitOrder::create(['account_id' => $parentB->id, 'amount_cents' => 5000]);
        $ordB2 = CommitOrder::create(['account_id' => $parentB->id, 'amount_cents' => 6000]);

        Route::table('/mrg-scoped-parent', ScopedParentMergeTable::class)->name('mrg.scoped.parent');

        $this->actingAs($user);
        $parentList = $this->getJson('/mrg-scoped-parent')->assertOk()->json('data');
        $kParentA = $parentList[0]['_key'];
        $kParentB = $parentList[1]['_key'];

        $detailA = $this->getJson("/mrg-scoped-parent/row/{$kParentA}/details")->assertOk();
        $detailB = $this->getJson("/mrg-scoped-parent/row/{$kParentB}/details")->assertOk();

        $this->assertTrue((bool) $detailA->json('sub_tables.orders.schema.capabilities.record_merge'));

        $previewUrlA = (string) $detailA->json('sub_tables.orders.endpoints.action_preview');
        $actionUrlA = (string) $detailA->json('sub_tables.orders.endpoints.action');
        $actionUrlB = (string) $detailB->json('sub_tables.orders.endpoints.action');

        $kOrdA1 = $detailA->json('sub_tables.orders.data.0._key');
        $kOrdA2 = $detailA->json('sub_tables.orders.data.1._key');
        $kOrdB1 = $detailB->json('sub_tables.orders.data.0._key');
        $kOrdB2 = $detailB->json('sub_tables.orders.data.1._key');

        $previewA = $this->postJson($previewUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_orders',
            'keys' => [$kOrdA1, $kOrdA2],
        ])->assertOk();

        $tokenA = (string) $previewA->json('merge_token');
        $this->assertStringStartsWith('tb_mrg_', $tokenA);

        // Replaying Parent A's merge_token against Parent B's scoped action endpoint must be rejected (409 merge_token_invalid)
        $this->postJson($actionUrlB, [
            'scope' => 'bulk',
            'action' => 'merge_orders',
            'keys' => [$kOrdB1, $kOrdB2],
            'input' => [
                'merge_token' => $tokenA,
                'master_key' => $kOrdB1,
                'field_choices' => [
                    'amount_cents' => ['source' => 'strategy'],
                ],
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_token_invalid');

        // Valid commit on Parent A merges orders under Parent A (1200 + max=3400) and deletes duplicate order
        $commitA = $this->postJson($actionUrlA, [
            'scope' => 'bulk',
            'action' => 'merge_orders',
            'keys' => [$kOrdA1, $kOrdA2],
            'input' => [
                'merge_token' => $tokenA,
                'master_key' => $kOrdA1,
                'field_choices' => [
                    'amount_cents' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk();

        $commitA->assertJsonPath('ok', true)
            ->assertJsonPath('meta.merge.disposition', 'delete');

        $this->assertSame(3400, CommitOrder::findOrFail($ordA1->id)->amount_cents);
        $this->assertNull(CommitOrder::find($ordA2->id));
        $this->assertNotNull(CommitOrder::find($ordB1->id));
        $this->assertNotNull(CommitOrder::find($ordB2->id));
    }

    public function test_merge_using_preserves_custom_action_result_fields(): void
    {
        Event::fake([TableRecordsMerged::class, TableActionExecuted::class]);

        $operator = new GenericUser(['id' => 55, 'name' => 'Custom Merger']);
        $this->actingAs($operator);

        $a1 = CommitAccount::create(['name' => 'Alpha Corp', 'email' => 'alpha@acme.test']);
        $a2 = CommitAccount::create(['name' => 'Alpha LLC', 'email' => 'dup@acme.test']);
        $b1 = CommitAccount::create(['name' => 'Beta Corp', 'email' => 'beta@acme.test']);
        $b2 = CommitAccount::create(['name' => 'Beta LLC', 'email' => 'bdup@acme.test']);

        Route::table('/mrg-custom-result', CustomActionResultMergeTable::class)->name('mrg.custom.result');

        $rows = $this->getJson('/mrg-custom-result')->assertOk()->json('data');
        $kA1 = $rows[0]['_key'];
        $kA2 = $rows[1]['_key'];
        $kB1 = $rows[2]['_key'];
        $kB2 = $rows[3]['_key'];

        // Case 1: Custom status, message, redirect, download, undo, and meta are preserved alongside clear_selection and meta.merge
        $preview1 = $this->postJson('/mrg-custom-result/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_custom_result',
            'keys' => [$kA1, $kA2],
            'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kA2]],
        ])->assertOk();

        $res1 = $this->postJson('/mrg-custom-result/action', [
            'scope' => 'bulk',
            'action' => 'merge_custom_result',
            'keys' => [$kA1, $kA2],
            'input' => [
                'merge_token' => $preview1->json('merge_token'),
                'master_key' => $kA1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kA2]],
            ],
        ])->assertOk();

        $res1->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('message', 'Custom merge warning completed.')
            ->assertJsonPath('refresh', 'table')
            ->assertJsonPath('clear_selection', true)
            ->assertJsonPath('redirect', '/customers/custom-redirect')
            ->assertJsonPath('download', '/exports/merge-report.csv')
            ->assertJsonPath('undo.label', 'Undo custom merge')
            ->assertJsonPath('meta.audit_ref', 'MRG-CUSTOM-1')
            ->assertJsonPath('meta.merge.master_key', $kA1)
            ->assertJsonPath('meta.merge.absorbed_keys.0', $kA2)
            ->assertJsonPath('meta.merge.disposition', 'soft_delete')
            ->assertJsonPath('meta.merge.approval_status', null);

        $this->assertNotEmpty($res1->json('undo.token'));
        $this->assertSame('Alpha LLC', CommitAccount::findOrFail($a1->id)->name);
        $this->assertNull(CommitAccount::find($a2->id));

        // Case 2: Null message falls back to standard merge summary while retaining explicit status, noRefresh(), and custom meta
        MergeCommitTestState::$customActionResultMode = 'null_message_no_refresh';

        $preview2 = $this->postJson('/mrg-custom-result/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_custom_result',
            'keys' => [$kB1, $kB2],
        ])->assertOk();

        $res2 = $this->postJson('/mrg-custom-result/action', [
            'scope' => 'bulk',
            'action' => 'merge_custom_result',
            'keys' => [$kB1, $kB2],
            'input' => [
                'merge_token' => $preview2->json('merge_token'),
                'master_key' => $kB1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kB1]],
            ],
        ])->assertOk();

        $res2->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'info')
            ->assertJsonPath('refresh', 'none')
            ->assertJsonPath('clear_selection', true)
            ->assertJsonPath('meta.custom_flag', true)
            ->assertJsonPath('meta.merge.master_key', $kB1);
        $this->assertStringContainsString('Merged 1 duplicate record into', (string) $res2->json('message'));
        $this->assertNotNull(CommitAccount::find($b1->id));
        $this->assertNull(CommitAccount::find($b2->id));
    }

    public function test_feat_03_json_column_approval_store_and_after_paginate_succeed_while_detecting_real_drift(): void
    {
        Event::fake([
            TableRecordMergeApprovalRequested::class,
            TableRecordsMerged::class,
        ]);

        $maker = new GenericUser(['id' => 10, 'name' => 'Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 20, 'name' => 'Finance Approver', 'role' => 'finance']);

        $master = CommitAccount::create(['name' => 'Json Master', 'email' => 'jm@acme.test', 'credit_limit' => 80000]);
        $dup = CommitAccount::create(['name' => 'Json Dup', 'email' => 'jd@acme.test', 'credit_limit' => 95000]);
        $originalDupUpdatedAt = $dup->updated_at;
        CommitOrder::create(['account_id' => $dup->id, 'amount_cents' => 2500]);

        Route::table('/mrg-json-approval', JsonStoreApprovalMergeTable::class)->name('mrg.json.approval');

        $this->actingAs($maker);
        $rows = $this->getJson('/mrg-json-approval')->assertOk()->json('data');
        $kMaster = $rows[0]['_key'];
        $kDup = $rows[1]['_key'];

        $preview = $this->postJson('/mrg-json-approval/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_json_approved',
            'keys' => [$kMaster, $kDup],
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kMaster],
                'email' => ['source' => 'row', 'row_key' => $kDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $preview->assertJsonPath('requires_approval', true);

        $submit = $this->postJson('/mrg-json-approval/action', [
            'scope' => 'bulk',
            'action' => 'merge_json_approved',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $preview->json('merge_token'),
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'email' => ['source' => 'row', 'row_key' => $kDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk();

        $submit->assertJsonPath('meta.merge.approval_status', 'pending');
        $this->assertNotNull(CommitAccount::findOrFail($master->id)->approval_state);

        // Real attribute drift on duplicate must still fail with 409 merge_version_conflict
        $this->actingAs($checker);
        $dup->update(['email' => 'tampered@acme.test']);

        $this->postJson('/mrg-json-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_version_conflict');

        // Restore original duplicate email & timestamp; approval_state JSON change + afterPaginate must NOT trigger false 409!
        $dup->timestamps = false;
        $dup->forceFill(['email' => 'jd@acme.test', 'updated_at' => $originalDupUpdatedAt])->save();
        $dup->timestamps = true;

        $this->postJson('/mrg-json-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $freshMaster = CommitAccount::findOrFail($master->id);
        $this->assertSame('jd@acme.test', $freshMaster->email);
        $this->assertSame(95000, $freshMaster->credit_limit);
        $this->assertNull(CommitAccount::find($dup->id));
        $this->assertSame(1, CommitOrder::where('account_id', $master->id)->count());

        $decodedDoc = json_decode((string) $freshMaster->approval_state, true);
        $this->assertSame('approved', $decodedDoc['status'] ?? null);
        $this->assertNotEmpty($decodedDoc['meta']['pending_merge']['executed_at'] ?? null);

        // Zero-stage auto-approved chain with JsonColumnApprovalStore
        MergeCommitTestState::$zeroStageJsonApproval = true;
        $z1 = CommitAccount::create(['name' => 'Zero Master', 'email' => 'z1@acme.test', 'credit_limit' => 70000]);
        $z2 = CommitAccount::create(['name' => 'Zero Dup', 'email' => 'z2@acme.test', 'credit_limit' => 90000]);
        $zRows = $this->actingAs($maker)->getJson('/mrg-json-approval')->assertOk()->json('data');
        $kz1 = collect($zRows)->firstWhere('cells.name', 'Zero Master')['_key'];
        $kz2 = collect($zRows)->firstWhere('cells.name', 'Zero Dup')['_key'];

        $zChoices = [
            'name' => ['source' => 'row', 'row_key' => $kz1],
            'email' => ['source' => 'row', 'row_key' => $kz2],
            'credit_limit' => ['source' => 'strategy'],
        ];

        $zPrev = $this->postJson('/mrg-json-approval/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_json_approved',
            'keys' => [$kz1, $kz2],
            'field_choices' => $zChoices,
        ])->assertOk();

        $this->postJson('/mrg-json-approval/action', [
            'scope' => 'bulk',
            'action' => 'merge_json_approved',
            'keys' => [$kz1, $kz2],
            'input' => [
                'merge_token' => $zPrev->json('merge_token'),
                'master_key' => $kz1,
                'field_choices' => $zChoices,
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'approved');

        $this->assertNull(CommitAccount::find($z2->id));
        $this->assertSame('z2@acme.test', CommitAccount::findOrFail($z1->id)->email);
    }

    public function test_commit_maps_approval_exceptions_to_structured_http_responses(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        $maker = new GenericUser(['id' => 10, 'name' => 'Maker', 'role' => 'ops']);
        $this->actingAs($maker);

        $master = CommitAccount::create(['name' => 'Dup Submit Master', 'email' => 'ds1@acme.test', 'credit_limit' => 80000]);
        $dup1 = CommitAccount::create(['name' => 'Dup Submit 1', 'email' => 'ds2@acme.test', 'credit_limit' => 85000]);
        $dup2 = CommitAccount::create(['name' => 'Dup Submit 2', 'email' => 'ds3@acme.test', 'credit_limit' => 90000]);

        Route::table('/mrg-approval-ex', ApprovalGatedMergeTable::class)->name('mrg.approval.ex');

        $rows = $this->getJson('/mrg-approval-ex')->assertOk()->json('data');
        $kMaster = $rows[0]['_key'];
        $kDup1 = $rows[1]['_key'];
        $kDup2 = $rows[2]['_key'];

        $prev1 = $this->postJson('/mrg-approval-ex/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_approved',
            'keys' => [$kMaster, $kDup1],
        ])->assertOk();

        $prev2 = $this->postJson('/mrg-approval-ex/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_approved',
            'keys' => [$kMaster, $kDup2],
        ])->assertOk();

        // First submission creates pending approval
        $this->postJson('/mrg-approval-ex/action', [
            'scope' => 'bulk',
            'action' => 'merge_approved',
            'keys' => [$kMaster, $kDup1],
            'input' => [
                'merge_token' => $prev1->json('merge_token'),
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'email' => ['source' => 'row', 'row_key' => $kMaster],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        // Second submission for same master must return 422 already_submitted (never HTTP 500)
        $this->postJson('/mrg-approval-ex/action', [
            'scope' => 'bulk',
            'action' => 'merge_approved',
            'keys' => [$kMaster, $kDup2],
            'input' => [
                'merge_token' => $prev2->json('merge_token'),
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'email' => ['source' => 'row', 'row_key' => $kMaster],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'already_submitted');

        // ApprovalConflictException (409) & MakerCheckerViolationException (403) during commit() map to structured HTTP JSON
        $tabula = $this->app->make(TabulaManager::class);
        $tabula->extendApprovalStore('throw_conflict', static fn (): ApprovalStore => new ThrowingMergeApprovalStore('conflict'));
        $tabula->extendApprovalStore('throw_maker', static fn (): ApprovalStore => new ThrowingMergeApprovalStore('maker'));

        Route::table('/mrg-approval-ex-custom', CustomThrowingApprovalTable::class)->name('mrg.approval.ex.custom');

        $c1 = CommitAccount::create(['name' => 'Ex Custom 1', 'email' => 'ec1@acme.test', 'credit_limit' => 80000]);
        $c2 = CommitAccount::create(['name' => 'Ex Custom 2', 'email' => 'ec2@acme.test', 'credit_limit' => 90000]);
        $exRows = $this->getJson('/mrg-approval-ex-custom')->assertOk()->json('data');
        $kEx1 = collect($exRows)->firstWhere('cells.name', 'Ex Custom 1')['_key'];
        $kEx2 = collect($exRows)->firstWhere('cells.name', 'Ex Custom 2')['_key'];

        MergeCommitTestState::$throwingApprovalStore = 'throw_conflict';
        $exPrev1 = $this->postJson('/mrg-approval-ex-custom/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_throwing',
            'keys' => [$kEx1, $kEx2],
        ])->assertOk();

        $this->postJson('/mrg-approval-ex-custom/action', [
            'scope' => 'bulk',
            'action' => 'merge_throwing',
            'keys' => [$kEx1, $kEx2],
            'input' => [
                'merge_token' => $exPrev1->json('merge_token'),
                'master_key' => $kEx1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kEx1]],
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'approval_state_conflict');

        MergeCommitTestState::$throwingApprovalStore = 'throw_maker';
        $exPrev2 = $this->postJson('/mrg-approval-ex-custom/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_throwing',
            'keys' => [$kEx1, $kEx2],
        ])->assertOk();

        $this->postJson('/mrg-approval-ex-custom/action', [
            'scope' => 'bulk',
            'action' => 'merge_throwing',
            'keys' => [$kEx1, $kEx2],
            'input' => [
                'merge_token' => $exPrev2->json('merge_token'),
                'master_key' => $kEx1,
                'field_choices' => ['name' => ['source' => 'row', 'row_key' => $kEx1]],
            ],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');
    }

    public function test_same_actor_cross_tenant_token_isolation_and_approval_tenant_scope_consistency(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        $sameUser = new GenericUser(['id' => 101, 'name' => 'Multi-Tenant Operator', 'role' => 'finance']);
        $this->actingAs($sameUser);

        $a1 = CommitAccount::create(['tenant_id' => 1, 'name' => 'Shared Key A', 'email' => 'shared-a@t.com', 'credit_limit' => 80000]);
        $a2 = CommitAccount::create(['tenant_id' => 1, 'name' => 'Shared Key B', 'email' => 'shared-b@t.com', 'credit_limit' => 90000]);

        /** @var TabulaManager $tabula */
        $tabula = $this->app->make(TabulaManager::class);
        $tabula->resolveTenantUsing(static fn (Request $req): string => 'tenant:'.(string) MergeCommitTestState::$activeTenantId);

        // Configure approval-specific scope_resolver separate from preferences scope_resolver
        config()->set('tabula.approvals.drivers.database.scope_resolver', static fn (Request $req): string => 'appr-tenant:'.(string) MergeCommitTestState::$activeTenantId);

        Route::table('/mrg-same-actor-tenant', SameActorTenantApprovalTable::class)->name('mrg.same.actor.tenant');

        // Same user in Tenant 1 previews [a1, a2]
        MergeCommitTestState::$activeTenantId = 1;
        $rows = $this->getJson('/mrg-same-actor-tenant')->assertOk()->json('data');
        $k1 = $rows[0]['_key'];
        $k2 = $rows[1]['_key'];

        $prevT1 = $this->postJson('/mrg-same-actor-tenant/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
        ])->assertOk();
        $t1Token = (string) $prevT1->json('merge_token');

        // Same user switches to Tenant 2 (where same IDs exist because query omits tenant filter here to isolate token check) -> 409 merge_token_invalid!
        MergeCommitTestState::$activeTenantId = 2;
        $this->postJson('/mrg-same-actor-tenant/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $t1Token,
                'master_key' => $k1,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $k1],
                    'email' => ['source' => 'row', 'row_key' => $k1],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_token_invalid');

        // Switch back to Tenant 1 and submit for approval -> stored under approval tenant_scope 'appr-tenant:1' (not '__global__')
        MergeCommitTestState::$activeTenantId = 1;
        $submit = $this->postJson('/mrg-same-actor-tenant/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $t1Token,
                'master_key' => $k1,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $k1],
                    'email' => ['source' => 'row', 'row_key' => $k1],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk();

        $reqId = (string) $submit->json('meta.merge.approval_request_id');
        $storedRow = DB::table('tabula_approval_requests')->where('id', $reqId)->first();
        $this->assertSame('appr-tenant:1', $storedRow->tenant_scope);

        // Class-string tenant resolver via Tabula::resolveTenantUsing(ClassName) is also enforced across same-actor tenants
        $tabula->resolveTenantUsing(MergeCommitStringTenantResolver::class);
        MergeCommitTestState::$activeTenantId = 10;
        $strPrev = $this->postJson('/mrg-same-actor-tenant/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
        ])->assertOk();

        MergeCommitTestState::$activeTenantId = 20;
        $this->postJson('/mrg-same-actor-tenant/action', [
            'scope' => 'bulk',
            'action' => 'merge_records',
            'keys' => [$k1, $k2],
            'input' => [
                'merge_token' => $strPrev->json('merge_token'),
                'master_key' => $k1,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $k1],
                    'email' => ['source' => 'row', 'row_key' => $k1],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_token_invalid');
    }

    public function test_approval_completion_enforces_authorize_many_and_eligibility_on_duplicates_and_ascending_lock_order(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        $maker = new GenericUser(['id' => 10, 'name' => 'Maker', 'role' => 'ops']);
        $checker = new GenericUser(['id' => 20, 'name' => 'Finance Approver', 'role' => 'finance']);
        $otherEditor = new GenericUser(['id' => 30, 'name' => 'Concurrent Editor']);

        // Create duplicate FIRST (smaller ID) and master SECOND (larger ID) to verify duplicate_id < master_id ascending lock order!
        $dupLowerId = CommitAccount::create(['name' => 'Lower ID Dup', 'email' => 'lower@acme.test', 'credit_limit' => 95000]);
        $masterHigherId = CommitAccount::create(['name' => 'Higher ID Master', 'email' => 'higher@acme.test', 'credit_limit' => 80000]);
        CommitOrder::create(['account_id' => $dupLowerId->id, 'amount_cents' => 4200]);

        Route::table('/mrg-guard-approval', GuardedApprovalMergeTable::class)->name('mrg.guard.approval');

        $this->actingAs($maker);
        $rows = $this->getJson('/mrg-guard-approval')->assertOk()->json('data');
        $kDup = $rows[0]['_key'];
        $kMaster = $rows[1]['_key'];

        $preview = $this->postJson('/mrg-guard-approval/action/preview', [
            'scope' => 'bulk',
            'action' => 'merge_guarded',
            'keys' => [$kMaster, $kDup],
            'master_key' => $kMaster,
            'field_choices' => [
                'name' => ['source' => 'row', 'row_key' => $kMaster],
                'email' => ['source' => 'row', 'row_key' => $kDup],
                'credit_limit' => ['source' => 'strategy'],
            ],
        ])->assertOk();

        $this->postJson('/mrg-guard-approval/action', [
            'scope' => 'bulk',
            'action' => 'merge_guarded',
            'keys' => [$kMaster, $kDup],
            'input' => [
                'merge_token' => $preview->json('merge_token'),
                'master_key' => $kMaster,
                'field_choices' => [
                    'name' => ['source' => 'row', 'row_key' => $kMaster],
                    'email' => ['source' => 'row', 'row_key' => $kDup],
                    'credit_limit' => ['source' => 'strategy'],
                ],
            ],
        ])->assertOk()->assertJsonPath('meta.merge.approval_status', 'pending');

        $this->actingAs($checker);

        // 1. Foreign RowLockManager lock on duplicate must return 409 merge_row_locked before SQL FOR UPDATE
        $lockManager = $this->app->make(RowLockManager::class);
        $otherReq = Request::create('/');
        $otherReq->setUserResolver(static fn (): GenericUser => $otherEditor);
        $tableName = $this->app->make(GuardedApprovalMergeTable::class)->name();
        $lockManager->acquire($tableName, $dupLowerId->id, $otherReq, ttlSeconds: 60, blockOtherEditors: true);

        $this->postJson('/mrg-guard-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'merge_row_locked');

        $lockManager->release($tableName, $dupLowerId->id, $otherReq);

        // 2. Duplicate becomes ineligible while pending approval -> 422, nothing merged
        MergeCommitTestState::$ineligibleAccountId = $dupLowerId->id;
        $this->postJson('/mrg-guard-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(422);
        MergeCommitTestState::$ineligibleAccountId = null;

        // 3. authorizeMany() denies duplicate while pending approval -> 403, nothing merged
        MergeCommitTestState::$denyAuthorizeManyAccountId = $dupLowerId->id;
        $this->postJson('/mrg-guard-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403);
        MergeCommitTestState::$denyAuthorizeManyAccountId = null;

        // 4. Successful approval locks [dupLowerId, masterHigherId] in ascending PK order BEFORE tabula_approval_requests!
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/mrg-guard-approval/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $kMaster,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $participantLockIdx = null;
        $approvalReqSelectIndices = [];
        $approvalReqUpdateIdx = null;

        foreach ($queries as $idx => $entry) {
            $sql = (string) ($entry['query'] ?? '');

            if ($participantLockIdx === null
                && str_contains($sql, 'from "commit_accounts"')
                && str_contains($sql, 'in (?, ?)')
                && str_contains($sql, 'order by "commit_accounts"."id" asc')
            ) {
                $participantLockIdx = $idx;
            }

            if (str_starts_with($sql, 'select') && str_contains($sql, 'from "tabula_approval_requests"')) {
                $approvalReqSelectIndices[] = $idx;
            }

            if ($approvalReqUpdateIdx === null && str_starts_with($sql, 'update "tabula_approval_requests"')) {
                $approvalReqUpdateIdx = $idx;
            }
        }

        $this->assertNotNull($participantLockIdx, 'Expected ascending IN (?, ?) lock query across master & duplicate.');
        $this->assertNotEmpty($approvalReqSelectIndices, 'Expected tabula_approval_requests queries.');
        $this->assertNotNull($approvalReqUpdateIdx, 'Expected tabula_approval_requests update query.');

        // The locking SELECT on tabula_approval_requests inside the transaction must run AFTER the ascending participant lock query
        $txApprovalReqSelectIdx = max($approvalReqSelectIndices);
        $this->assertGreaterThan(
            $participantLockIdx,
            $txApprovalReqSelectIdx,
            'Participant rows must be locked in ascending PK order BEFORE locking tabula_approval_requests inside the transaction.',
        );
        $this->assertLessThan($approvalReqUpdateIdx, $participantLockIdx);

        // Verify merge completed and RowLockManager locks were released
        $this->assertSame('lower@acme.test', CommitAccount::findOrFail($masterHigherId->id)->email);
        $this->assertNull(CommitAccount::find($dupLowerId->id));
        $this->assertSame(1, CommitOrder::where('account_id', $masterHigherId->id)->count());
        $this->assertNull($lockManager->otherHolder($tableName, $dupLowerId->id, $otherReq));
        $this->assertNull($lockManager->otherHolder($tableName, $masterHigherId->id, $otherReq));
    }

    private function createCommitTestTables(): void
    {
        Schema::create('commit_accounts', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->json('tags')->nullable();
            $table->integer('credit_limit')->nullable();
            $table->integer('min_tier')->nullable();
            $table->string('display_code')->nullable();
            $table->string('ssn')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->string('archived_status')->nullable();
            $table->unsignedBigInteger('merged_into_id')->nullable();
            $table->text('approval_state')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('commit_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('commit_accounts')->cascadeOnDelete();
            $table->integer('amount_cents')->default(0);
            $table->timestamps();
        });

        Schema::create('commit_notes', static function (Blueprint $table): void {
            $table->id();
            $table->string('noteable_type');
            $table->unsignedBigInteger('noteable_id');
            $table->string('body');
            $table->timestamps();
        });

        Schema::create('commit_profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('commit_accounts')->cascadeOnDelete();
            $table->string('website');
            $table->timestamps();
        });

        Schema::create('commit_segments', static function (Blueprint $table): void {
            $table->id();
            $table->string('slug');
            $table->timestamps();
        });

        Schema::create('commit_account_segment', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('commit_accounts')->cascadeOnDelete();
            $table->foreignId('segment_id')->constrained('commit_segments')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->unique(['account_id', 'segment_id']);
        });

        Schema::create('commit_tickets', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('account_id');
            $table->string('subject');
        });
    }
}

final class MergeCommitTestState
{
    public static int $activeTenantId = 1;

    public static DuplicateDisposition $disposition = DuplicateDisposition::SoftDelete;

    public static bool $throwInsideReparent = false;

    public static bool $useCustomMergeUsing = false;

    public static int $customMergeCalled = 0;

    public static string $customActionResultMode = 'full';

    public static bool $zeroStageJsonApproval = false;

    public static ?int $ineligibleAccountId = null;

    public static ?int $denyAuthorizeManyAccountId = null;

    public static string $throwingApprovalStore = 'throw_conflict';

    public static bool $requireDlpApproval = false;

    public static function reset(): void
    {
        self::$activeTenantId = 1;
        self::$disposition = DuplicateDisposition::SoftDelete;
        self::$throwInsideReparent = false;
        self::$useCustomMergeUsing = false;
        self::$customMergeCalled = 0;
        self::$customActionResultMode = 'full';
        self::$zeroStageJsonApproval = false;
        self::$ineligibleAccountId = null;
        self::$denyAuthorizeManyAccountId = null;
        self::$throwingApprovalStore = 'throw_conflict';
        self::$requireDlpApproval = false;
    }
}

final class CommitAccount extends Model
{
    use SoftDeletes;

    protected $table = 'commit_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'credit_limit' => 'integer',
            'min_tier' => 'integer',
            'is_admin' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CommitOrder, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(CommitOrder::class, 'account_id');
    }

    /**
     * @return MorphMany<CommitNote, $this>
     */
    public function notes(): MorphMany
    {
        return $this->morphMany(CommitNote::class, 'noteable');
    }

    /**
     * @return HasOne<CommitProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(CommitProfile::class, 'account_id');
    }

    /**
     * @return BelongsToMany<CommitSegment, $this>
     */
    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(CommitSegment::class, 'commit_account_segment', 'account_id', 'segment_id')
            ->withPivot('role');
    }
}

final class CommitOrder extends Model
{
    protected $table = 'commit_orders';

    protected $guarded = [];
}

final class CommitNote extends Model
{
    protected $table = 'commit_notes';

    protected $guarded = [];
}

final class CommitProfile extends Model
{
    protected $table = 'commit_profiles';

    protected $guarded = [];
}

final class CommitSegment extends Model
{
    protected $table = 'commit_segments';

    protected $guarded = [];
}

final class CommitStandardTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name'),
            TextColumn::make('email'),
            TextColumn::make('ssn')->component(MaskedTextCell::make()),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_records', 'Merge Accounts')
                ->displayLabelUsing(static fn (CommitAccount $row): string => "{$row->name} (#{$row->id})")
                ->mergeableFields([
                    MergeField::make('name')->rules(['required', 'string', 'max:255']),
                    MergeField::make('email')->allowCustomInput()->rules(['required', 'email']),
                    MergeField::make('notes')->strategy(MergeFieldStrategy::ConcatUnique)->separator("\n---\n"),
                    MergeField::make('tags')->strategy(MergeFieldStrategy::ConcatUnique),
                    MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                    MergeField::make('min_tier')->strategy(MergeFieldStrategy::Min),
                    MergeField::make('display_code')->resolveUsing(
                        static fn (CommitAccount $m): string => 'ACME-'.$m->id,
                    ),
                    MergeField::make('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ])
                ->impactRelations([
                    MergeRelationImpact::make('orders', 'Orders'),
                    MergeRelationImpact::make('notes', 'Notes'),
                    MergeRelationImpact::make('profile', 'Profile'),
                    MergeRelationImpact::make('segments', 'Segments')->onPivotConflict('deduplicate'),
                    MergeRelationImpact::make('tickets', 'Tickets')
                        ->countUsing(static fn (CommitAccount $master, EloquentCollection $dups): int => (int) DB::table('commit_tickets')->whereIn('account_id', $dups->modelKeys())->count())
                        ->reparentUsing(static fn (CommitAccount $master, EloquentCollection $dups): int => (int) DB::table('commit_tickets')->whereIn('account_id', $dups->modelKeys())->update(['account_id' => $master->id])),
                ])
                ->duplicateDisposition(DuplicateDisposition::SoftDelete)
                ->dangerConfirm('MERGE'),
        ];
    }
}

final class FlexibleDispositionTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        $action = MergeRecordsAction::make('merge_flex', 'Merge Flexible')
            ->mergeableFields([MergeField::make('name')])
            ->impactRelations([
                MergeRelationImpact::make('orders', 'Orders')
                    ->reparentUsing(static function (CommitAccount $master, EloquentCollection $dups): int {
                        $affected = (int) CommitOrder::whereIn('account_id', $dups->modelKeys())->update(['account_id' => $master->id]);

                        if (MergeCommitTestState::$throwInsideReparent) {
                            throw new RuntimeException('Simulated reparenting failure.');
                        }

                        return $affected;
                    }),
            ])
            ->duplicateDisposition(MergeCommitTestState::$disposition)
            ->archiveAttributes(static fn (CommitAccount $dup, CommitAccount $master): array => [
                'archived_status' => 'merged',
                'merged_into_id' => $master->id,
            ]);

        if (MergeCommitTestState::$useCustomMergeUsing) {
            $action->mergeUsing(static function (MergeExecutionContext $context): void {
                MergeCommitTestState::$customMergeCalled++;
                $context->applyResolvedFieldsToMaster();
                $context->reparentDefaultRelations();
                $context->disposeDuplicates();
            });
        }

        return [$action];
    }
}

final class NoSoftDeletesCustomerTable extends AbstractTable
{
    public function query(): Builder
    {
        return Customer::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_customers')
                ->mergeableFields([MergeField::make('name')])
                ->duplicateDisposition(DuplicateDisposition::SoftDelete),
        ];
    }
}

final class ApprovalGatedMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('customer_merge_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_approved', 'Merge With Approval')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email'),
                    MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                ])
                ->impactRelations([
                    MergeRelationImpact::make('orders', 'Orders'),
                ])
                ->requireApproval(
                    chain: self::chain(),
                    when: static fn (CommitAccount $m, EloquentCollection $dups, array $fields, array $impacts): bool => ($impacts['orders']['count'] ?? 0) > 0 || (int) ($fields['credit_limit'] ?? 0) >= 50000,
                    revalidateOnCommit: true,
                ),
            self::chain()->toAction('bulk_review_approval')->allowPartialFailures(false),
        ];
    }
}

final class TenantScopedCommitTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()
            ->where('tenant_id', MergeCommitTestState::$activeTenantId)
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_records')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email'),
                ]),
        ];
    }
}

final class ScopedSubOrdersMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        $account = $this->context()->parent('commit_account');

        return $account instanceof CommitAccount
            ? $account->orders()->getQuery()->orderBy('id')
            : CommitOrder::query()->whereRaw('1 = 0');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_orders', 'Merge Orders')
                ->mergeableFields([
                    MergeField::make('amount_cents', 'Amount')->strategy(MergeFieldStrategy::Max),
                ])
                ->duplicateDisposition(DuplicateDisposition::Delete),
        ];
    }
}

final class ScopedParentMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('orders', ScopedSubOrdersMergeTable::class);
        });
    }
}

final class CustomActionResultMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_custom_result', 'Merge Custom Result')
                ->mergeableFields([MergeField::make('name')])
                ->undo('undo_custom_merge', static fn (): null => null)
                ->mergeUsing(static function (MergeExecutionContext $context): ActionResult {
                    $context->applyResolvedFieldsToMaster();
                    $context->reparentDefaultRelations();
                    $context->disposeDuplicates();

                    if (MergeCommitTestState::$customActionResultMode === 'null_message_no_refresh') {
                        return ActionResult::info()
                            ->noRefresh()
                            ->meta(['custom_flag' => true]);
                    }

                    return ActionResult::warning('Custom merge warning completed.')
                        ->redirect('/customers/custom-redirect')
                        ->download('/exports/merge-report.csv')
                        ->undoable('Undo custom merge', 60, 'undo_custom_merge', ['master_id' => $context->master->getKey()])
                        ->meta(['audit_ref' => 'MRG-CUSTOM-1']);
                }),
        ];
    }
}

final class JsonStoreApprovalMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        $stages = MergeCommitTestState::$zeroStageJsonApproval
            ? []
            : [
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ];

        return ApprovalChain::make('json_merge_chain')
            ->store('json_column')
            ->stages($stages)
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function afterPaginate(SupportCollection $pageModels, TableQueryContext $context): array
    {
        foreach ($pageModels as $row) {
            $row->setAttribute('computed_badge', 'tier:'.(string) ($row->credit_limit ?? 0));
            $row->syncOriginalAttribute('computed_badge');
        }

        return [];
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_json_approved', 'Merge With Json Approval')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email'),
                    MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                ])
                ->impactRelations([
                    MergeRelationImpact::make('orders', 'Orders'),
                ])
                ->requireApproval(
                    chain: self::chain(),
                    when: static fn (): bool => true,
                    revalidateOnCommit: true,
                ),
        ];
    }
}

final class SameActorTenantApprovalTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('same_actor_tenant_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (): bool => true),
            ]);
    }

    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_records')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email'),
                    MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                ])
                ->requireApproval(self::chain()),
        ];
    }
}

final class GuardedApprovalMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('guarded_merge_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function authorizeMany(SupportCollection $pageModels, Request $request): void
    {
        if (MergeCommitTestState::$denyAuthorizeManyAccountId !== null) {
            foreach ($pageModels as $model) {
                if ((int) $model->getKey() === MergeCommitTestState::$denyAuthorizeManyAccountId) {
                    throw new AuthorizationException('Unauthorized duplicate row.');
                }
            }
        }
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_guarded', 'Merge Guarded')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('email'),
                    MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                ])
                ->impactRelations([
                    MergeRelationImpact::make('orders', 'Orders'),
                ])
                ->eligibleWhen(static fn (CommitAccount $row): bool => MergeCommitTestState::$ineligibleAccountId === null || (int) $row->id !== MergeCommitTestState::$ineligibleAccountId)
                ->requireApproval(self::chain()),
        ];
    }
}

final class MergeCommitStringTenantResolver
{
    public function __invoke(Request $request): string
    {
        return 'class-tenant:'.(string) MergeCommitTestState::$activeTenantId;
    }
}

final class ThrowingMergeApprovalStore implements ApprovalStore
{
    public function __construct(private readonly string $mode) {}

    public function findForModel(ApprovalChain $chain, Model $model, ?string $tenantScope, bool $lockForUpdate = false): ?ApprovalRequestData
    {
        return null;
    }

    public function findManyForModels(ApprovalChain $chain, iterable $models, ?string $tenantScope): array
    {
        return [];
    }

    public function createRequest(ApprovalChain $chain, Model $model, ApprovalRequestData $requestData, ?string $tenantScope): ApprovalRequestData
    {
        if ($this->mode === 'conflict') {
            throw ApprovalConflictException::stateConflict($model);
        }

        throw MakerCheckerViolationException::fromResult(new MakerCheckerResult(allowed: false, reason: 'Maker violation'));
    }

    public function recordStepAndUpdateRequest(ApprovalChain $chain, Model $model, ApprovalRequestData $updatedRequest, ApprovalStepData $step, ?string $tenantScope): ApprovalRequestData
    {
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
}

final class CustomThrowingApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function bulkActions(): array
    {
        $chain = ApprovalChain::make('throwing_chain_'.MergeCommitTestState::$throwingApprovalStore)
            ->store(MergeCommitTestState::$throwingApprovalStore)
            ->stages([
                ApprovalStage::make('review')->label('Review'),
            ]);

        return [
            MergeRecordsAction::make('merge_throwing')
                ->mergeableFields([MergeField::make('name')])
                ->requireApproval($chain),
        ];
    }
}

final class ScopedApprovalOrdersMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('scoped_orders_merge_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        $account = $this->context()->parent('commit_account');

        return $account instanceof CommitAccount
            ? $account->orders()->getQuery()->orderBy('id')
            : CommitOrder::query()->whereRaw('1 = 0');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            ActionGroup::make('maker_tools', 'Maker Tools', [
                MergeRecordsAction::make('merge_scoped_orders', 'Merge Scoped Orders')
                    ->mergeableFields([
                        MergeField::make('amount_cents', 'Amount')->strategy(MergeFieldStrategy::Max),
                    ])
                    ->duplicateDisposition(DuplicateDisposition::Delete)
                    ->requireApproval(
                        chain: self::chain(),
                        when: static fn (): bool => true,
                        revalidateOnCommit: true,
                    ),
            ])->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'ops'),
        ];
    }
}

final class ScopedApprovalParentMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('orders', ScopedApprovalOrdersMergeTable::class);
        });
    }
}

final class RouteScopedApprovalMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('route_accounts_merge_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()
            ->where('tenant_id', (int) $this->context()->route('tenantId', 0))
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            ActionGroup::make('maker_ops', 'Maker Ops', [
                MergeRecordsAction::make('merge_route_approved', 'Merge Route Approved')
                    ->mergeableFields([
                        MergeField::make('name'),
                        MergeField::make('email'),
                        MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                    ])
                    ->requireApproval(
                        chain: self::chain(),
                        when: static fn (): bool => true,
                        revalidateOnCommit: true,
                    ),
            ])->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'ops'),
        ];
    }
}

final class NestedGroupRouteApprovalMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('nested_route_merge_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()
            ->where('tenant_id', (int) $this->context()->route('tenantId', 0))
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function bulkActions(): array
    {
        return [
            ActionGroup::make('outer_ops', 'Outer Ops', [
                ActionGroup::make('inner_ops', 'Inner Ops', [
                    MergeRecordsAction::make('merge_nested_route', 'Merge Nested Route')
                        ->mergeableFields([
                            MergeField::make('email'),
                            MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                        ])
                        ->requireApproval(self::chain()),
                ])->authorize(static fn (): bool => false),
            ])->authorize(static fn (): bool => false),
        ];
    }
}

final class SensitiveDlpCommitTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn')->sensitive(true),
            TextColumn::make('ssn_alias')->attribute('ssn'),
            TextColumn::make('notes')->sensitive(true),
            TextColumn::make('name'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_commit', 'Merge DLP Commit')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('notes'),
                    MergeField::make('ssn')
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                ]),
        ];
    }
}

final class RouteScopedStrictActionMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('route_strict_action_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()
            ->where('tenant_id', (int) $this->context()->route('tenantId', 0))
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name'), TextColumn::make('email')];
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('non_merge_ping', 'Ping')->handle(static fn () => null),
            ActionGroup::make('strict_ops_group', 'Strict Ops', [
                MergeRecordsAction::make('merge_route_strict', 'Merge Route Strict')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'ops')
                    ->mergeableFields([
                        MergeField::make('name'),
                        MergeField::make('email'),
                        MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max),
                    ])
                    ->requireApproval(
                        chain: self::chain(),
                        when: static fn (): bool => true,
                        revalidateOnCommit: true,
                    ),
            ])->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'ops'),
        ];
    }
}

final class ScopedZeroStageOrdersMergeTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('scoped_zero_stage_chain')->stages([]);
    }

    public function query(): Builder
    {
        $account = $this->context()->parent('commit_account');

        return $account instanceof CommitAccount
            ? $account->orders()->getQuery()->orderBy('id')
            : CommitOrder::query()->whereRaw('1 = 0');
    }

    public function columns(): array
    {
        return [TextColumn::make('amount_cents', 'Amount')];
    }

    public function bulkActions(): array
    {
        return [
            ActionGroup::make('zero_stage_ops', 'Zero Stage Ops', [
                MergeRecordsAction::make('merge_scoped_zero', 'Merge Scoped Zero')
                    ->mergeableFields([
                        MergeField::make('amount_cents', 'Amount')->strategy(MergeFieldStrategy::Max),
                    ])
                    ->duplicateDisposition(DuplicateDisposition::Delete)
                    ->requireApproval(
                        chain: self::chain(),
                        when: static fn (): bool => true,
                        revalidateOnCommit: true,
                    ),
            ])->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'ops'),
        ];
    }
}

final class ScopedZeroStageParentMergeTable extends AbstractTable
{
    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('name')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('orders', ScopedZeroStageOrdersMergeTable::class);
        });
    }
}

final class SensitiveDlpAdversarialCommitTable extends AbstractTable
{
    public static function chain(): ApprovalChain
    {
        return ApprovalChain::make('dlp_adv_chain')
            ->stages([
                ApprovalStage::make('finance')
                    ->label('Finance Review')
                    ->authorize(static fn (Request $req): bool => ($req->user()->role ?? null) === 'finance'),
            ])
            ->preventSelfApproval();
    }

    public function query(): Builder
    {
        return CommitAccount::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('ssn')->sensitive('pii'),
            TextColumn::make('ssn_plain')->attribute('ssn'),
            TextColumn::make('credit_limit')->component(MoneyCell::make()->currency('USD'))->sensitive(true),
            TextColumn::make('tags_tier')->jsonPath('tags.tier')->sensitive(true),
            TextColumn::make('notes')->visible(false)->sensitive(true),
            TextColumn::make('notes_alias')->attribute('notes'),
            TextColumn::make('name'),
        ];
    }

    public function rowActions(): array
    {
        return [
            self::chain()->toAction('review_approval'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_dlp_adv', 'Merge DLP Adversarial')
                ->dangerConfirm('MERGE')
                ->mergeableFields([
                    MergeField::make('name'),
                    MergeField::make('ssn')
                        ->allowCustomInput()
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('credit_limit')
                        ->strategy(MergeFieldStrategy::Max)
                        ->allowMasked(true)
                        ->authorize(static fn (): bool => true),
                    MergeField::make('ssn_auth_only')
                        ->column('ssn')
                        ->authorize(static fn (): bool => true),
                    MergeField::make('tier_blocked')
                        ->column('tags.tier'),
                    MergeField::make('notes_alias')
                        ->column('notes'),
                ])
                ->requireApproval(
                    chain: self::chain(),
                    when: static fn (): bool => MergeCommitTestState::$requireDlpApproval,
                    revalidateOnCommit: false,
                ),
        ];
    }
}
