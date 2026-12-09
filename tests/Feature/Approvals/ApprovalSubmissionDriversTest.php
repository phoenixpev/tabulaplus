<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\SubmitForApprovalAction;
use Tabula\Actions\WithdrawApprovalAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Approvals\SubmissionDrivers\CallbackApprovalSubmissionDriver;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Events\ApprovalSubmitted;
use Tabula\Events\ApprovalWithdrawn;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class ApprovalSubmissionDriversTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Notice: zero approval migrations executed in this suite (tests zero-migration drivers too!)
        Schema::dropAllTables();
        Schema::create('drv_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->text('submission_note')->nullable();
            $table->string('external_driver')->nullable();
            $table->string('external_id')->nullable();
            $table->string('external_url', 2048)->nullable();
            $table->timestamps();
        });
    }

    public function test_status_driver_works_with_zero_migrations_and_dispatches_events_and_notifications(): void
    {
        Notification::fake();
        Event::fake([ApprovalSubmitted::class, ApprovalWithdrawn::class]);
        config()->set('tabula.approvals.submission_driver', 'status');

        Route::table('/drv-status', DrvStatusTable::class)->name('drv.status');
        $user = new DrvNotifiableUser(['id' => 11, 'name' => 'Alice']);

        $expense = DrvExpense::create(['title' => 'Zero Migration Item', 'status' => 'draft']);
        $rowKey = (string) $this->actingAs($user)->getJson('/drv-status')->json('data.0._key');

        $this->actingAs($user)->postJson('/drv-status/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $rowKey,
            'input' => ['note' => 'Please review'],
        ])->assertOk()
            ->assertJsonPath('meta.approval_submission.driver', 'status')
            ->assertJsonPath('meta.approval_submission.status', 'submitted');

        $fresh = $expense->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('11', $fresh->submitted_by);
        $this->assertSame('Please review', $fresh->submission_note);
        Event::assertDispatched(ApprovalSubmitted::class);
        Notification::assertSentTimes(DummyDrvNotification::class, 1);

        // Withdraw reverts back to draft
        $this->actingAs($user)->postJson('/drv-status/action', [
            'scope' => 'row',
            'action' => 'withdraw_approval',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('meta.approval_submission.status', 'withdrawn');

        $this->assertSame('draft', $expense->fresh()->status);
        Event::assertDispatched(ApprovalWithdrawn::class);
    }

    public function test_external_non_transactional_driver_runs_outside_db_transaction_validates_urls_and_handles_failures(): void
    {
        $state = (object) [
            'transactionLevelObserved' => -1,
            'idempotencyKeys' => [],
            'shouldThrow' => false,
            'urlToReturn' => 'https://jira.example.test/browse/FIN-412',
        ];

        Tabula::extendApprovalSubmissionDriver('jira_test', static function (Container $app, array $config) use ($state): ApprovalSubmissionDriver {
            return new class($state) implements ApprovalSubmissionDriver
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
                    return $model->status !== 'pending';
                }

                public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
                {
                    $this->state->transactionLevelObserved = DB::transactionLevel();
                    $this->state->idempotencyKeys[] = $context->idempotencyKey;

                    if ($this->state->shouldThrow) {
                        throw new RuntimeException('Jira upstream 503');
                    }

                    return ApprovalSubmissionResult::submitted(
                        message: 'Created FIN-412',
                        driverName: 'jira_test',
                        externalId: 'FIN-412',
                        externalUrl: $this->state->urlToReturn,
                    );
                }

                public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
                {
                    return ApprovalSubmissionResult::withdrawn('Cancelled Jira ticket.', 'jira_test');
                }
            };
        });

        Route::table('/drv-jira', DrvJiraTable::class)->name('drv.jira');
        $user = new GenericUser(['id' => 15, 'name' => 'Bob']);

        $expense = DrvExpense::create(['title' => 'Vendor Hardware', 'status' => 'draft']);
        $rowKey = (string) $this->actingAs($user)->getJson('/drv-jira')->json('data.0._key');

        // 1. Unsafe javascript: URL is rejected with 422 invalid_external_url and model stays draft
        $state->urlToReturn = 'javascript:alert(1)';
        $this->actingAs($user)->postJson('/drv-jira/action', [
            'scope' => 'row',
            'action' => 'submit_jira',
            'row_key' => $rowKey,
            'input' => ['note' => 'Test'],
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_external_url');
        $this->assertSame('draft', $expense->fresh()->status);

        // 2. Simulated external API failure releases claim lock and leaves model untouched in draft
        $state->urlToReturn = 'https://jira.example.test/browse/FIN-412';
        $state->shouldThrow = true;
        $this->actingAs($user)->postJson('/drv-jira/action', [
            'scope' => 'row',
            'action' => 'submit_jira',
            'row_key' => $rowKey,
            'input' => ['note' => 'Retry test'],
        ])->assertStatus(422)->assertJsonPath('code', 'external_driver_error');
        $this->assertSame('draft', $expense->fresh()->status);

        // 3. Successful call runs outside any DB transaction (transactionLevel === 0) and persists external refs
        $state->shouldThrow = false;
        $okRes = $this->actingAs($user)->postJson('/drv-jira/action', [
            'scope' => 'row',
            'action' => 'submit_jira',
            'row_key' => $rowKey,
            'input' => ['note' => 'Server rack'],
        ], ['X-Tabula-Idempotency-Key' => 'jira-idem-123'])->assertOk();

        $this->assertSame(0, $state->transactionLevelObserved);
        $this->assertContains('jira-idem-123', $state->idempotencyKeys);

        $okRes->assertJsonPath('meta.approval_submission.external_id', 'FIN-412')
            ->assertJsonPath('meta.approval_submission.external_url', 'https://jira.example.test/browse/FIN-412');

        $fresh = $expense->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('FIN-412', $fresh->external_id);
        $this->assertSame('https://jira.example.test/browse/FIN-412', $fresh->external_url);
        $this->assertSame('jira_test', $fresh->external_driver);
    }

    public function test_callback_and_null_submission_drivers(): void
    {
        Route::table('/drv-misc', DrvMiscTable::class)->name('drv.misc');
        $user = new GenericUser(['id' => 99]);

        $expense = DrvExpense::create(['title' => 'Misc', 'status' => 'draft']);
        $rowKey = (string) $this->actingAs($user)->getJson('/drv-misc')->json('data.0._key');

        // Null driver no-ops without mutating record
        $this->actingAs($user)->postJson('/drv-misc/action', [
            'scope' => 'row',
            'action' => 'submit_null',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('meta.approval_submission.status', 'skipped');
        $this->assertSame('draft', $expense->fresh()->status);

        // Callback driver executes custom closure
        $this->actingAs($user)->postJson('/drv-misc/action', [
            'scope' => 'row',
            'action' => 'submit_cb',
            'row_key' => $rowKey,
            'input' => ['note' => 'Via callback'],
        ])->assertOk()->assertJsonPath('meta.approval_submission.external_id', 'CB-77');
        $this->assertSame('in_review', $expense->fresh()->status);
    }

    public function test_transactional_callback_driver_stamps_submission_columns_dispatches_event_and_hands_off_to_maker_checker(): void
    {
        Event::fake([ApprovalSubmitted::class]);
        Route::table('/drv-cb-handoff', DrvCallbackHandoffTable::class)->name('drv.cb.handoff');

        $submitter = new GenericUser(['id' => 22, 'name' => 'Sam Submitter']);
        $reviewer = new GenericUser(['id' => 23, 'name' => 'Rita Reviewer']);

        $expense = DrvExpense::create(['title' => 'Callback Handoff', 'status' => 'draft']);
        $rowKey = (string) $this->actingAs($submitter)->getJson('/drv-cb-handoff')->json('data.0._key');

        $this->actingAs($submitter)->postJson('/drv-cb-handoff/action', [
            'scope' => 'row',
            'action' => 'submit_cb_tx',
            'row_key' => $rowKey,
            'input' => ['note' => 'Verify maker handoff'],
        ])->assertOk()
            ->assertJsonPath('meta.approval_submission.external_id', 'CB-TX-1');

        $fresh = $expense->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('22', $fresh->submitted_by);
        $this->assertNotNull($fresh->submitted_at);
        $this->assertSame('Verify maker handoff', $fresh->submission_note);
        $this->assertSame('CB-TX-1', $fresh->external_id);
        $this->assertSame('callback', $fresh->external_driver);
        Event::assertDispatched(ApprovalSubmitted::class);

        // Submitter 22 is blocked by maker-checker on ApprovalAction
        $this->actingAs($submitter)->postJson('/drv-cb-handoff/action', [
            'scope' => 'row',
            'action' => 'approve_row',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // Different reviewer succeeds
        $this->actingAs($reviewer)->postJson('/drv-cb-handoff/action', [
            'scope' => 'row',
            'action' => 'approve_row',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk();
        $this->assertSame('approved', $expense->fresh()->status);
    }
}

final class DrvExpense extends Model
{
    protected $table = 'drv_expenses';

    protected $guarded = [];
}

final class DrvNotifiableUser extends GenericUser
{
    use Notifiable;

    public function getKey(): mixed
    {
        return $this->getAuthIdentifier();
    }
}

final class DummyDrvNotification extends BaseNotification
{
    public function via(mixed $notifiable): array
    {
        return ['database'];
    }
}

final class DrvStatusTable extends AbstractTable
{
    public function query(): Builder
    {
        return DrvExpense::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title'), TextColumn::make('status')];
    }

    public function rowActions(): array
    {
        return [
            SubmitForApprovalAction::make('submit_approval')
                ->driver('status')
                ->from(['draft', 'rejected'])
                ->to('pending')
                ->submittedByColumn('submitted_by')
                ->submittedAtColumn('submitted_at')
                ->noteColumn('submission_note')
                ->notify(static fn (): DummyDrvNotification => new DummyDrvNotification, static fn ($m, Request $r) => $r->user()),
            WithdrawApprovalAction::make('withdraw_approval')
                ->driver('status')
                ->from('pending')
                ->withdrawTo('draft')
                ->submittedByColumn('submitted_by'),
        ];
    }
}

final class DrvJiraTable extends AbstractTable
{
    public function query(): Builder
    {
        return DrvExpense::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title'), TextColumn::make('status')];
    }

    public function rowActions(): array
    {
        return [
            SubmitForApprovalAction::make('submit_jira', 'Send to Jira')
                ->driver('jira_test')
                ->from(['draft', 'rejected'])
                ->to('pending')
                ->submittedByColumn('submitted_by')
                ->submittedAtColumn('submitted_at')
                ->noteColumn('submission_note')
                ->externalReferenceColumns('external_id', 'external_url', 'external_driver')
                ->requireNote(true),
        ];
    }
}

final class DrvMiscTable extends AbstractTable
{
    public function query(): Builder
    {
        return DrvExpense::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title'), TextColumn::make('status')];
    }

    public function rowActions(): array
    {
        return [
            SubmitForApprovalAction::make('submit_null', 'Submit Null')
                ->driver('null')
                ->from('draft'),
            SubmitForApprovalAction::make('submit_cb', 'Submit Callback')
                ->driver(CallbackApprovalSubmissionDriver::make(
                    submit: static function (ApprovalSubmissionContext $ctx): ApprovalSubmissionResult {
                        $ctx->model->forceFill(['status' => 'in_review'])->save();

                        return ApprovalSubmissionResult::submitted(
                            message: 'Dispatched to workflow.',
                            driverName: 'callback',
                            externalId: 'CB-77',
                        );
                    },
                ))
                ->from('draft'),
        ];
    }
}

final class DrvCallbackHandoffTable extends AbstractTable
{
    public function query(): Builder
    {
        return DrvExpense::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title'), TextColumn::make('status')];
    }

    public function rowActions(): array
    {
        return [
            SubmitForApprovalAction::make('submit_cb_tx', 'Submit TX Callback')
                ->driver(CallbackApprovalSubmissionDriver::make(
                    submit: static fn (ApprovalSubmissionContext $ctx): ApprovalSubmissionResult => ApprovalSubmissionResult::submitted(
                        message: 'Callback TX submitted.',
                        driverName: 'callback',
                        externalId: 'CB-TX-1',
                    ),
                    transactional: true,
                ))
                ->from('draft')
                ->to('pending')
                ->submittedByColumn('submitted_by')
                ->submittedAtColumn('submitted_at')
                ->noteColumn('submission_note')
                ->externalReferenceColumns('external_id', 'external_url', 'external_driver'),
            ApprovalAction::make('approve_row', 'Approve')
                ->from('pending')
                ->approveTo('approved')
                ->rejectTo('rejected')
                ->preventSelfApproval('submitted_by'),
        ];
    }
}
