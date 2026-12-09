<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\RejectionBehavior;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Events\ApprovalChainCompleted;
use Tabula\Events\ApprovalStageApproved;
use Tabula\Events\ApprovalStageRejected;
use Tabula\Events\ApprovalStageReturned;
use Tabula\Events\ApprovalStageSkipped;
use Tabula\Tests\TestCase;

final class MultiStageApprovalChainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('ms_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('amount_cents');
            $table->string('status')->default('draft');
            $table->string('created_by')->nullable();
            $table->string('manager_id')->nullable();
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

    public function test_threshold_skipping_quorum_routing_and_return_to_previous_stage(): void
    {
        Event::fake([
            ApprovalStageApproved::class,
            ApprovalStageSkipped::class,
            ApprovalStageRejected::class,
            ApprovalStageReturned::class,
            ApprovalChainCompleted::class,
        ]);

        Route::table('/ms-expenses', MsExpensesTable::class)->name('ms.expenses');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
        $manager = new GenericUser(['id' => 2, 'name' => 'Line Manager']);
        $financeA = new GenericUser(['id' => 3, 'name' => 'Finance A', 'role' => 'finance']);
        $financeB = new GenericUser(['id' => 4, 'name' => 'Finance B', 'role' => 'finance']);
        $vp = new GenericUser(['id' => 5, 'name' => 'VP Finance', 'role' => 'vp_finance']);

        // 1. $500 (50_000 cents): Manager approves -> Finance & VP skipped -> approved
        $small = MsExpense::create(['title' => 'Small', 'amount_cents' => 50_000, 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);
        $smallKey = (string) $this->actingAs($submitter)->getJson('/ms-expenses')->json('data.0._key');

        $this->actingAs($submitter)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $smallKey,
            'input' => [],
        ])->assertOk();

        $this->actingAs($manager)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $smallKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('message', 'Final approval completed.');

        $this->assertSame('approved', $small->fresh()->status);
        Event::assertDispatched(ApprovalStageSkipped::class, 2);
        Event::assertDispatched(ApprovalChainCompleted::class);

        // 2. $5,000 (500_000 cents): Manager -> Finance (quorum 2) -> Return to Manager -> Re-approve -> Finance 2/2 -> approved
        $medium = MsExpense::create(['title' => 'Medium', 'amount_cents' => 500_000, 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);
        $list = $this->actingAs($submitter)->getJson('/ms-expenses')->assertOk();
        $medKey = (string) $list->json('data.1._key');

        $this->actingAs($submitter)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'submit_approval',
            'row_key' => $medKey,
            'input' => [],
        ])->assertOk();

        // Check detail schema at Stage 1 (manager): 'return' option is narrowed out
        $detailStage1 = $this->actingAs($manager)->getJson("/ms-expenses/row/{$medKey}/details")->assertOk();
        $decisionOpts1 = array_column($detailStage1->json('actions.0.fields.0.options'), 'value');
        $this->assertSame(['approve', 'reject'], $decisionOpts1);

        // Manager approves -> advances to Finance (0/2)
        $this->actingAs($manager)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('message', 'Advanced to Finance Review.');

        // Finance A approves (1/2)
        $this->actingAs($financeA)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('message', 'Recorded approval (1/2) for Finance Review.');

        $this->assertSame('pending_approval', $medium->fresh()->status);

        // Finance A cannot vote twice toward quorum (409 approval_state_conflict)
        $this->actingAs($financeA)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(409)->assertJsonPath('code', 'approval_state_conflict');

        // Check detail schema at Stage 2 (finance): 'return' option IS present
        $detailStage2 = $this->actingAs($financeB)->getJson("/ms-expenses/row/{$medKey}/details")->assertOk();
        $decisionOpts2 = array_column($detailStage2->json('actions.0.fields.0.options'), 'value');
        $this->assertContains('return', $decisionOpts2);

        // Finance B returns to Manager
        $this->actingAs($financeB)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'return', 'reason' => 'Clarify cost center'],
        ])->assertOk()->assertJsonPath('message', 'Returned to Line Manager.');
        Event::assertDispatched(ApprovalStageReturned::class);

        // Manager re-approves (stage_attempt=2, zero unique violation) -> back to Finance (stage_attempt=2, 0/2)
        $this->actingAs($manager)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        // Both Finance A and Finance B approve attempt 2 -> VP skipped -> approved
        $this->actingAs($financeA)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('message', 'Recorded approval (1/2) for Finance Review.');

        $this->actingAs($financeB)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $medKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('message', 'Final approval completed.');

        $this->assertSame('approved', $medium->fresh()->status);

        // 3. $25,000 (2_500_000 cents): flows all the way through VP -> then verify cell + trail
        $large = MsExpense::create(['title' => 'Large', 'amount_cents' => 2_500_000, 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);
        $largeKey = (string) $this->actingAs($submitter)->getJson('/ms-expenses')->json('data.2._key');

        $this->actingAs($submitter)->postJson('/ms-expenses/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $largeKey, 'input' => []])->assertOk();
        $this->actingAs($manager)->postJson('/ms-expenses/action', ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $largeKey, 'input' => ['decision' => 'approve']])->assertOk();
        $this->actingAs($financeA)->postJson('/ms-expenses/action', ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $largeKey, 'input' => ['decision' => 'approve']])->assertOk();
        $this->actingAs($financeB)->postJson('/ms-expenses/action', ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $largeKey, 'input' => ['decision' => 'approve']])->assertOk();

        // Check ApprovalStatusCell on VP stage
        $vpPage = $this->actingAs($vp)->getJson('/ms-expenses')->assertOk();
        $vpCell = $vpPage->json('data.2.cells.approval_status');
        $this->assertSame('pending', $vpCell['status']);
        $this->assertSame('vp', $vpCell['current_stage_key']);
        $this->assertSame(3, $vpCell['stage_index']);
        $this->assertSame(3, $vpCell['total_stages']);
        $this->assertTrue($vpCell['can_act']);

        $this->actingAs($vp)->postJson('/ms-expenses/action', ['scope' => 'row', 'action' => 'review_approval', 'row_key' => $largeKey, 'input' => ['decision' => 'approve']])->assertOk();
        $this->assertSame('approved', $large->fresh()->status);
    }

    public function test_rejection_behavior_rejects_and_dispatches_event(): void
    {
        Event::fake([ApprovalStageRejected::class]);
        Route::table('/ms-expenses', MsExpensesTable::class)->name('ms.expenses.reject');

        $submitter = new GenericUser(['id' => 1]);
        $manager = new GenericUser(['id' => 2]);

        $row = MsExpense::create(['title' => 'Rejected Item', 'amount_cents' => 250_000, 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);
        $rowKey = (string) $this->actingAs($submitter)->getJson('/ms-expenses')->json('data.0._key');

        $this->actingAs($submitter)->postJson('/ms-expenses/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $rowKey, 'input' => []])->assertOk();
        $this->actingAs($manager)->postJson('/ms-expenses/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'reject', 'reason' => 'Out of budget'],
        ])->assertOk();

        $this->assertSame('rejected', $row->fresh()->status);
        Event::assertDispatched(ApprovalStageRejected::class);

        $detail = $this->actingAs($submitter)->getJson("/ms-expenses/row/{$rowKey}/details")->assertOk();
        $this->assertSame('rejected', $detail->json('sections.0.data.status'));
        $this->assertSame('rejected', $detail->json('sections.0.data.stages.0.state'));
    }
}

final class MsExpense extends Model
{
    protected $table = 'ms_expenses';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}

final class MsExpensesTable extends AbstractTable
{
    public function query(): Builder
    {
        return MsExpense::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
            TextColumn::make('approval_status', 'Approval')->component(ApprovalStatusCell::make($this->chain())),
        ];
    }

    public function rowActions(): array
    {
        return [
            $this->chain()->toSubmitAction()->from(['draft', 'rejected']),
            $this->chain()->toAction('review_approval'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(function (RowDetail $detail): void {
            $detail->approvalTrail($this->chain())
                ->actions([$this->chain()->toAction('review_approval')]);
        });
    }

    private function chain(): ApprovalChain
    {
        return ApprovalChain::make('ms_expense_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->onReject(RejectionBehavior::RejectRequest)
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Line Manager')
                    ->authorize(static fn (Request $req, MsExpense $row): bool => (string) $req->user()?->getAuthIdentifier() === (string) $row->manager_id)
                    ->slaHours(24),
                ApprovalStage::make('finance', 'Finance Review')
                    ->when(static fn (MsExpense $row): bool => $row->amount_cents >= 100_000)
                    ->authorizeRole('finance')
                    ->minApprovals(2)
                    ->slaHours(48)
                    ->allowReturnToPrevious(),
                ApprovalStage::make('vp', 'VP Sign-Off')
                    ->when(static fn (MsExpense $row): bool => $row->amount_cents >= 1_000_000)
                    ->authorizeRole('vp_finance')
                    ->slaHours(72),
            ]);
    }
}
