<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\SubmitForApprovalAction;
use Tabula\Actions\WithdrawApprovalAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Details\RowDetail;
use Tabula\Events\ApprovalRequestStarted;
use Tabula\Events\ApprovalSubmitted;
use Tabula\Events\ApprovalWithdrawn;
use Tabula\Plugins\ApprovalPlugin;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class SubmitForApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('sub_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->integer('amount_cents')->default(50000);
            $table->string('created_by')->nullable();
            $table->string('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->text('submission_note')->nullable();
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

    public function test_chain_submission_maker_handoff_resubmit_preservation_double_submit_and_withdraw(): void
    {
        Event::fake([
            ApprovalSubmitted::class,
            ApprovalRequestStarted::class,
            ApprovalWithdrawn::class,
        ]);

        Route::table('/sub-expenses', SubExpensesTable::class)->name('sub.expenses');

        $creatorA = new GenericUser(['id' => 101, 'name' => 'Creator A']);
        $submitterB = new GenericUser(['id' => 102, 'name' => 'Submitter B', 'role' => 'manager']);
        $approverC = new GenericUser(['id' => 103, 'name' => 'Approver C', 'role' => 'manager']);

        $expense = SubExpense::create([
            'title' => 'Conference Travel',
            'status' => 'draft',
            'amount_cents' => 50000,
            'created_by' => '101',
        ]);

        $submitterList = $this->actingAs($submitterB)->getJson('/sub-expenses')->assertOk();
        $rowKey = (string) $submitterList->json('data.0._key');

        // 1. Submit for approval
        $submitRes = $this->actingAs($submitterB)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => ['note' => 'Q4 conference travel'],
        ])->assertOk();

        $submitRes->assertJsonPath('ok', true)
            ->assertJsonPath('meta.approval_submission.driver', 'chain')
            ->assertJsonPath('meta.approval_submission.status', 'submitted')
            ->assertJsonPath('meta.approval_submission.submission_attempt', 1)
            ->assertJsonPath('meta.approval_submission.stage_key', 'manager');

        $fresh = $expense->fresh();
        $this->assertSame('pending_approval', $fresh->status);
        $this->assertSame('102', (string) $fresh->submitted_by);
        $this->assertNotNull($fresh->submitted_at);
        $this->assertSame('Q4 conference travel', $fresh->submission_note);

        Event::assertDispatched(ApprovalSubmitted::class);
        Event::assertDispatched(ApprovalRequestStarted::class);

        // 2. Double-submit prevention
        $this->actingAs($submitterB)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'already_submitted');

        // 3. Maker-checker handoff: Submitter B (even with role 'manager') is blocked from approving
        $this->actingAs($submitterB)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // 4. Non-submitter cannot withdraw
        $this->actingAs($approverC)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertStatus(403);

        // 5. Approver C rejects Attempt #1
        $this->actingAs($approverC)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'reject', 'reason' => 'Missing hotel folio'],
        ])->assertOk();

        $this->assertSame('rejected', $expense->fresh()->status);

        // 6. Submitter B re-submits -> submission_attempt = 2 while Attempt #1 history is preserved
        $resubmitRes = $this->actingAs($submitterB)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => ['note' => 'Attached hotel folio'],
        ])->assertOk();

        $resubmitRes->assertJsonPath('meta.approval_submission.status', 'resubmitted')
            ->assertJsonPath('meta.approval_submission.submission_attempt', 2);

        $detail = $this->actingAs($approverC)->getJson("/sub-expenses/row/{$rowKey}/details")->assertOk();
        $steps = $detail->json('sections.0.data.steps');
        $this->assertCount(3, $steps); // Attempt 1 submit + Attempt 1 reject + Attempt 2 submit
        $this->assertSame(1, $steps[0]['submission_attempt']);
        $this->assertSame('submit', $steps[0]['decision']);
        $this->assertSame(1, $steps[1]['submission_attempt']);
        $this->assertSame('reject', $steps[1]['decision']);
        $this->assertSame(2, $steps[2]['submission_attempt']);
        $this->assertSame('submit', $steps[2]['decision']);

        // 7. Submitter B withdraws Attempt #2
        $withdrawRes = $this->actingAs($submitterB)->postJson('/sub-expenses/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $rowKey,
            'input' => ['reason' => 'Duplicate entry'],
        ])->assertOk();

        $withdrawRes->assertJsonPath('meta.approval_submission.status', 'withdrawn');
        $this->assertSame('draft', $expense->fresh()->status);
        Event::assertDispatched(ApprovalWithdrawn::class);
    }

    public function test_allow_resubmit_false_blocks_resubmitting_rejected_records_and_approval_plugin_avoids_duplication(): void
    {
        Route::table('/sub-noresubmit', SubNoResubmitTable::class)->name('sub.noresubmit');

        $submitter = new GenericUser(['id' => 201, 'name' => 'Sub']);
        $approver = new GenericUser(['id' => 202, 'name' => 'App', 'role' => 'manager']);

        $expense = SubExpense::create([
            'title' => 'One-shot',
            'status' => 'draft',
            'created_by' => '201',
        ]);

        $rowKey = (string) $this->actingAs($submitter)->getJson('/sub-noresubmit')->json('data.0._key');

        $this->actingAs($submitter)->postJson('/sub-noresubmit/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();

        $this->actingAs($approver)->postJson('/sub-noresubmit/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'reject', 'reason' => 'Denied permanently'],
        ])->assertOk();

        // Resubmit blocked because allowResubmit(false)
        $this->actingAs($submitter)->postJson('/sub-noresubmit/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertStatus(422);

        $this->assertSame(1, DB::table('tabula_approval_requests')->count());
    }

    public function test_withdraw_fails_closed_without_recorded_submitter_and_blocks_cross_type_id_collision(): void
    {
        Route::table('/sub-withdraw-guard', SubWithdrawGuardTable::class)->name('sub.withdraw.guard');

        // 1. Auto-initialized pending row with NO submitter recorded (submitted_by = null, submitted_by_id = null)
        $orphan = SubExpense::create([
            'title' => 'Orphan Pending',
            'status' => 'pending_approval',
            'created_by' => '10',
            'submitted_by' => null,
        ]);
        DB::table('tabula_approval_requests')->insert([
            'id' => '01J00000000000000000ORPHAN',
            'chain_key' => 'sub_withdraw_guard_chain',
            'subject_type' => SubExpense::class,
            'subject_id' => (string) $orphan->id,
            'tenant_scope' => '__global__',
            'status' => 'pending',
            'submission_attempt' => 1,
            'current_stage_key' => 'manager',
            'stage_attempt' => 1,
            'quorum_current' => 0,
            'quorum_required' => 1,
            'maker_id' => '10',
            'submitted_by_type' => null,
            'submitted_by_id' => null,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Row submitted by SubAltUser#102 (distinct actor type)
        $typedRow = SubExpense::create([
            'title' => 'Typed Submitter',
            'status' => 'draft',
            'created_by' => '10',
        ]);

        $altUser102 = new SubAltUser(102, 'Alt User 102');
        $generic102 = new GenericUser(['id' => 102, 'name' => 'Generic User 102']);

        $list = $this->actingAs($altUser102)->getJson('/sub-withdraw-guard')->assertOk();
        $orphanKey = (string) $list->json('data.0._key');
        $typedKey = (string) $list->json('data.1._key');

        // Default withdraw action must NOT be shown or allowed on orphan row
        $this->assertNotContains('withdraw_approval', $list->json('data.0._actions'));
        $this->actingAs($altUser102)->postJson('/sub-withdraw-guard/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $orphanKey,
            'input' => [],
        ])->assertStatus(403);

        // Submit typed row as SubAltUser#102
        $this->actingAs($altUser102)->postJson('/sub-withdraw-guard/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $typedKey,
            'input' => [],
        ])->assertOk();

        // GenericUser with identical numeric ID 102 must NOT bypass submitted_by_type check
        $this->actingAs($generic102)->postJson('/sub-withdraw-guard/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $typedKey,
            'input' => [],
        ])->assertStatus(403);

        // Original SubAltUser#102 succeeds
        $this->actingAs($altUser102)->postJson('/sub-withdraw-guard/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $typedKey,
            'input' => [],
        ])->assertOk();

        // Explicit ->authorize() allows admin to withdraw orphan row
        $this->actingAs($generic102)->postJson('/sub-withdraw-guard/action', [
            'scope' => 'row',
            'action' => 'admin_withdraw',
            'row_key' => $orphanKey,
            'input' => [],
        ])->assertOk();

        $this->assertSame('draft', $orphan->fresh()->status);
    }

    public function test_withdraw_with_non_transactional_external_driver_uses_three_phase_lock_free_flow_and_non_empty_idempotency_key(): void
    {
        $state = (object) [
            'txLevel' => -1,
            'idempotencyKey' => '',
            'shouldFail' => false,
        ];

        $extDriver = new class($state) implements ApprovalSubmissionDriver
        {
            public function __construct(private object $state) {}

            public function isTransactional(): bool
            {
                return false;
            }

            public function supportsWithdraw(): bool
            {
                return true;
            }

            public function canSubmit(Model $model, Request $request, ?ApprovalChain $chain = null): bool
            {
                if ($chain !== null && ApprovalEngine::resolveInstance()->findRequest($chain, $model, $request) !== null) {
                    return false;
                }

                return $model->status === 'draft';
            }

            public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
            {
                return ApprovalSubmissionResult::submitted(message: 'Sent externally', driverName: 'ext_w', externalId: 'EXT-1');
            }

            public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
            {
                $this->state->txLevel = DB::transactionLevel();
                $this->state->idempotencyKey = $context->idempotencyKey;

                if ($this->state->shouldFail) {
                    throw new RuntimeException('External withdraw timeout');
                }

                return ApprovalSubmissionResult::withdrawn('Cancelled externally', 'ext_w');
            }
        };

        SubExternalWithdrawTable::$driverInstance = $extDriver;
        Route::table('/sub-ext-withdraw', SubExternalWithdrawTable::class)->name('sub.ext.withdraw');

        $user = new GenericUser(['id' => 301, 'name' => 'Submitter']);
        $row = SubExpense::create(['title' => 'Ext Withdraw', 'status' => 'draft', 'created_by' => '301']);
        $rowKey = (string) $this->actingAs($user)->getJson('/sub-ext-withdraw')->json('data.0._key');

        $this->actingAs($user)->postJson('/sub-ext-withdraw/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();

        // Phase 2 failure leaves DB pending_approval intact
        $state->shouldFail = true;
        $this->actingAs($user)->postJson('/sub-ext-withdraw/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'external_driver_error');

        $this->assertSame('pending_approval', $row->fresh()->status);
        $this->assertSame(0, $state->txLevel);
        $this->assertNotSame('', $state->idempotencyKey);

        // Success path runs outside TX and completes Phase 3 withdrawal
        $state->shouldFail = false;
        $state->txLevel = -1;
        $state->idempotencyKey = '';

        $this->actingAs($user)->postJson('/sub-ext-withdraw/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $rowKey,
            'input' => ['reason' => 'No longer needed'],
        ], ['X-Tabula-Idempotency-Key' => 'withdraw-idem-999'])->assertOk();

        $this->assertSame(0, $state->txLevel);
        $this->assertSame('withdraw-idem-999', $state->idempotencyKey);
        $this->assertSame('draft', $row->fresh()->status);
    }

    public function test_phase_three_re_verifies_submit_eligibility_under_lock_before_finalize(): void
    {
        $state = (object) [
            'concurrentHook' => null,
            'afterSubmitCalls' => 0,
        ];

        $extDriver = new class($state) implements ApprovalSubmissionDriver
        {
            public function __construct(private object $state) {}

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
                if ($chain !== null && ApprovalEngine::resolveInstance()->findRequest($chain, $model, $request) !== null) {
                    return false;
                }

                return $model->status === 'draft';
            }

            public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
            {
                if ($this->state->concurrentHook !== null) {
                    ($this->state->concurrentHook)($context->model);
                }

                return ApprovalSubmissionResult::submitted(
                    message: 'Sent',
                    driverName: 'race_ext',
                    externalId: 'EXT-STALE',
                );
            }

            public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
            {
                return ApprovalSubmissionResult::withdrawn();
            }
        };

        SubPhase3RaceTable::$driverInstance = $extDriver;
        SubPhase3RaceTable::$state = $state;
        Route::table('/sub-phase3-race', SubPhase3RaceTable::class)->name('sub.phase3.race');

        $userA = new GenericUser(['id' => 401, 'name' => 'User A']);
        $userB = new GenericUser(['id' => 402, 'name' => 'User B']);

        // 1. Chainless external driver: concurrent transition during Phase 2 must be caught before finalizeSubmission & afterSubmit
        $row1 = SubExpense::create(['title' => 'Chainless Race', 'status' => 'draft', 'created_by' => '401']);
        $key1 = (string) $this->actingAs($userB)->getJson('/sub-phase3-race')->json('data.0._key');

        $state->afterSubmitCalls = 0;
        $state->concurrentHook = static function (Model $m) use ($row1): void {
            SubExpense::query()->whereKey($row1->id)->update([
                'status' => 'pending_approval',
                'submitted_by' => '401',
            ]);
        };

        $this->actingAs($userB)->postJson('/sub-phase3-race/action', [
            'scope' => 'row',
            'action' => 'submit_chainless',
            'row_key' => $key1,
            'input' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'already_submitted');

        $this->assertSame(0, $state->afterSubmitCalls);
        $this->assertSame('401', $row1->fresh()->submitted_by);

        // 2. Chained external driver: stale Phase-1 cache must be invalidated and Phase-3 must reject before finalizeSubmission
        $row2 = SubExpense::create(['title' => 'Chained Race', 'status' => 'draft', 'created_by' => '401']);
        $key2 = (string) $this->actingAs($userB)->getJson('/sub-phase3-race')->json('data.1._key');

        $state->afterSubmitCalls = 0;
        $state->concurrentHook = static function () use ($row2, $userA): void {
            $otherReq = Request::create('/concurrent-submit');
            $otherReq->setUserResolver(static fn () => $userA);
            ApprovalEngine::resolveInstance()->submit(new ApprovalSubmissionContext(
                model: $row2->fresh(),
                request: $otherReq,
                actor: $userA,
                input: [],
                chain: SubPhase3RaceTable::makeChain(),
                tenantScope: null,
                idempotencyKey: 'concurrent-race-2',
            ));
        };

        $this->actingAs($userB)->postJson('/sub-phase3-race/action', [
            'scope' => 'row',
            'action' => 'submit_chained',
            'row_key' => $key2,
            'input' => [],
        ])->assertStatus(422)->assertJsonPath('code', 'already_submitted');

        $this->assertSame(0, $state->afterSubmitCalls);
        $this->assertSame('pending_approval', $row2->fresh()->status);
    }
}

final class SubExpense extends Model
{
    protected $table = 'sub_expenses';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'submitted_at' => 'immutable_datetime',
        ];
    }
}

final class SubExpensesTable extends AbstractTable
{
    public function query(): Builder
    {
        return SubExpense::query();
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
            $detail->approvalTrail($this->approvalChain());
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->use(
            (new ApprovalPlugin($this->approvalChain()))
                ->withSubmitAction(static function ($action): void {
                    $action->from(['draft', 'rejected'])
                        ->submittedByColumn('submitted_by')
                        ->submittedAtColumn('submitted_at')
                        ->noteColumn('submission_note');
                })
                ->withWithdrawAction(),
        );
    }

    private function approvalChain(): ApprovalChain
    {
        return ApprovalChain::make('sub_expense_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorizeRole('manager')
                    ->slaHours(24),
            ]);
    }
}

final class SubNoResubmitTable extends AbstractTable
{
    public function query(): Builder
    {
        return SubExpense::query();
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
        $chain = ApprovalChain::make('no_resubmit_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static function ($action): void {
                    $action->from(['draft', 'rejected'])->allowResubmit(false);
                }),
        );
    }
}

final class SubAltUser implements Authenticatable
{
    public function __construct(
        private int|string $id,
        public string $name = 'Alt',
    ) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}

final class SubWithdrawGuardTable extends AbstractTable
{
    public function query(): Builder
    {
        return SubExpense::query()->orderBy('id');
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
        $chain = $this->approvalChain();

        return [
            $chain->toSubmitAction()->from(['draft']),
            $chain->toWithdrawAction(),
            WithdrawApprovalAction::make('admin_withdraw', 'Admin Withdraw')
                ->chain($chain)
                ->authorize(static fn (): bool => true),
        ];
    }

    private function approvalChain(): ApprovalChain
    {
        return ApprovalChain::make('sub_withdraw_guard_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);
    }
}

final class SubExternalWithdrawTable extends AbstractTable
{
    public static ?ApprovalSubmissionDriver $driverInstance = null;

    public function query(): Builder
    {
        return SubExpense::query()->orderBy('id');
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
        $chain = ApprovalChain::make('sub_ext_withdraw_chain')
            ->store('database')
            ->submissionDriver(self::$driverInstance ?? 'chain')
            ->pendingStatus('pending_approval')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);

        $config->use(
            (new ApprovalPlugin($chain))
                ->withSubmitAction(static fn ($a) => $a->from(['draft']))
                ->withWithdrawAction(),
        );
    }
}

final class SubPhase3RaceTable extends AbstractTable
{
    public static ?ApprovalSubmissionDriver $driverInstance = null;

    public static ?object $state = null;

    public function query(): Builder
    {
        return SubExpense::query()->orderBy('id');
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
        $state = self::$state;

        return [
            SubmitForApprovalAction::make('submit_chainless', 'Submit Chainless')
                ->driver(self::$driverInstance ?? 'status')
                ->from(['draft'])
                ->to('pending_approval')
                ->submittedByColumn('submitted_by')
                ->afterSubmit(static function () use ($state): void {
                    if ($state !== null) {
                        $state->afterSubmitCalls++;
                    }
                }),
            SubmitForApprovalAction::make('submit_chained', 'Submit Chained')
                ->chain(self::makeChain())
                ->driver(self::$driverInstance ?? 'chain')
                ->from(['draft'])
                ->submittedByColumn('submitted_by')
                ->afterSubmit(static function () use ($state): void {
                    if ($state !== null) {
                        $state->afterSubmitCalls++;
                    }
                }),
        ];
    }

    public static function makeChain(): ApprovalChain
    {
        return ApprovalChain::make('sub_phase3_race_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);
    }
}
