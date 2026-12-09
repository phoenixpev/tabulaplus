<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\DelegationResolution;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Events\ApprovalStageOverdue;
use Tabula\Tests\TestCase;

final class ApprovalDelegationAndSlaTest extends TestCase
{
    public static int $dbOverdueCallbackCount = 0;

    public static int $jsonOverdueCallbackCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::$dbOverdueCallbackCount = 0;
        self::$jsonOverdueCallbackCount = 0;

        Schema::dropAllTables();
        Schema::create('sla_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->string('manager_id')->nullable();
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

    public function test_out_of_office_delegation_records_delegator_and_still_enforces_maker_checker(): void
    {
        Route::table('/sla-db', SlaDatabaseTable::class)->name('sla.db');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
        $oooManager = new GenericUser(['id' => 2, 'name' => 'Sarah Manager', 'role' => 'manager']);
        $delegate = new GenericUser(['id' => 3, 'name' => 'Alex Delegate', 'role' => 'analyst']);
        $stranger = new GenericUser(['id' => 4, 'name' => 'Stranger', 'role' => 'analyst']);

        // Record created by someone else -> delegate (3) acting for Sarah (2) can approve
        $expense = SlaExpense::create([
            'title' => 'Delegated Invoice',
            'status' => 'draft',
            'created_by' => '1',
            'manager_id' => '2',
        ]);

        // Record created by delegate (3) himself -> maker-checker still blocks delegate!
        $selfMade = SlaExpense::create([
            'title' => 'Delegate Own Expense',
            'status' => 'draft',
            'created_by' => '3',
            'manager_id' => '2',
        ]);

        $list = $this->actingAs($submitter)->getJson('/sla-db')->assertOk();
        $key1 = (string) $list->json('data.0._key');
        $key2 = (string) $list->json('data.1._key');

        $this->actingAs($submitter)->postJson('/sla-db/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $key1, 'input' => []])->assertOk();
        $this->actingAs($submitter)->postJson('/sla-db/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $key2, 'input' => []])->assertOk();

        // Stranger without delegation is blocked (403)
        $this->actingAs($stranger)->postJson('/sla-db/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $key1,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403);

        // Maker-checker still blocks delegate (3) on self-created expense despite active OOO delegation
        $this->actingAs($delegate)->postJson('/sla-db/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $key2,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // Delegate sees actionable cell & approves on behalf of Sarah Manager
        $delegateList = $this->actingAs($delegate)->getJson('/sla-db')->assertOk();
        $this->assertTrue($delegateList->json('data.0.cells.approval_status.can_act'));
        $this->assertFalse($delegateList->json('data.1.cells.approval_status.can_act'));
        $this->assertTrue($delegateList->json('data.1.cells.approval_status.maker_blocked'));

        $this->actingAs($delegate)->postJson('/sla-db/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $key1,
            'input' => ['decision' => 'approve', 'reason' => 'Covering OOO'],
        ])->assertOk();

        $this->assertSame('approved', $expense->fresh()->status);

        $detail = $this->actingAs($submitter)->getJson("/sla-db/row/{$key1}/details")->assertOk();
        $steps = $detail->json('sections.0.data.steps');
        $approveStep = $steps[1];
        $this->assertSame('approve', $approveStep['decision']);
        $this->assertSame('Alex Delegate', $approveStep['actor_label']);
        $this->assertSame('Sarah Manager', $approveStep['delegated_from_label']);
    }

    public function test_sla_deadline_overdue_detection_and_once_per_attempt_escalation_on_database_and_json_stores(): void
    {
        Event::fake([ApprovalStageOverdue::class]);
        CarbonImmutable::setTestNow('2026-12-01 10:00:00');

        Route::table('/sla-db', SlaDatabaseTable::class)->name('sla.db.check');
        Route::table('/sla-json', SlaJsonTable::class)->name('sla.json.check');

        $submitter = new GenericUser(['id' => 1, 'name' => 'Submitter']);
        $manager = new GenericUser(['id' => 2, 'name' => 'Manager', 'role' => 'manager']);

        SlaExpense::create(['title' => 'DB Item', 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);
        SlaExpense::create(['title' => 'JSON Item', 'status' => 'draft', 'created_by' => '1', 'manager_id' => '2']);

        $dbKey = (string) $this->actingAs($submitter)->getJson('/sla-db')->json('data.0._key');
        $jsonKey = (string) $this->actingAs($submitter)->getJson('/sla-json')->json('data.1._key');

        $this->actingAs($submitter)->postJson('/sla-db/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $dbKey, 'input' => []])->assertOk();
        $this->actingAs($submitter)->postJson('/sla-json/action', ['scope' => 'row', 'action' => 'submit_approval', 'row_key' => $jsonKey, 'input' => []])->assertOk();

        // Not overdue at submission time (+24h SLA -> due 2026-12-02 10:00:00Z)
        $onTime = $this->actingAs($manager)->getJson('/sla-db')->assertOk();
        $cellBefore = $onTime->json('data.0.cells.approval_status');
        $this->assertFalse($cellBefore['is_overdue']);
        $this->assertSame(0, $cellBefore['overdue_seconds']);
        $this->assertSame('warning', $cellBefore['tone']);
        $this->assertSame('2026-12-02T10:00:00Z', $cellBefore['due_at']);

        // Advance time 25 hours -> overdue by 3600 seconds
        CarbonImmutable::setTestNow('2026-12-02 11:00:00');

        $overdueDb = $this->actingAs($manager)->getJson('/sla-db')->assertOk();
        $cellOverdueDb = $overdueDb->json('data.0.cells.approval_status');
        $this->assertTrue($cellOverdueDb['is_overdue']);
        $this->assertSame(3600, $cellOverdueDb['overdue_seconds']);
        $this->assertSame('danger', $cellOverdueDb['tone']);

        $overdueJson = $this->actingAs($manager)->getJson('/sla-json')->assertOk();
        $cellOverdueJson = $overdueJson->json('data.1.cells.approval_status');
        $this->assertTrue($cellOverdueJson['is_overdue']);
        $this->assertSame(3600, $cellOverdueJson['overdue_seconds']);
        $this->assertSame('danger', $cellOverdueJson['tone']);

        // Run SLA check command across both DB & JSON tables -> fires once per record
        $exit = Artisan::call('tabula:approvals:check-sla', [
            '--table' => [SlaDatabaseTable::class, SlaJsonTable::class],
        ]);
        $this->assertSame(0, $exit);

        Event::assertDispatched(ApprovalStageOverdue::class, 2);
        $this->assertSame(1, self::$dbOverdueCallbackCount);
        $this->assertSame(1, self::$jsonOverdueCallbackCount);

        // Running again for the same stage attempt must NOT re-escalate
        Artisan::call('tabula:approvals:check-sla', [
            '--table' => [SlaDatabaseTable::class, SlaJsonTable::class],
        ]);

        Event::assertDispatched(ApprovalStageOverdue::class, 2);
        $this->assertSame(1, self::$dbOverdueCallbackCount);
        $this->assertSame(1, self::$jsonOverdueCallbackCount);
    }
}

final class SlaExpense extends Model
{
    protected $table = 'sla_expenses';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'approval_state' => 'array',
        ];
    }
}

final class SlaDatabaseTable extends AbstractTable
{
    public function query(): Builder
    {
        return SlaExpense::query()->orderBy('id');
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
            $this->chain()->toSubmitAction()->from(['draft']),
            $this->chain()->toAction('review_approval'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(function (RowDetail $detail): void {
            $detail->approvalTrail($this->chain());
        });
    }

    private function chain(): ApprovalChain
    {
        return ApprovalChain::make('sla_db_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by', 'updated_by')
            ->delegateResolver(static function (Request $req, mixed $row, ApprovalStage $stage): ?DelegationResolution {
                if ((string) $req->user()?->getAuthIdentifier() === '3') {
                    return new DelegationResolution(
                        delegatedFromId: '2',
                        delegatedFromLabel: 'Sarah Manager',
                        delegatedFromUser: new GenericUser(['id' => 2, 'name' => 'Sarah Manager', 'role' => 'manager']),
                    );
                }

                return null;
            })
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorizeRole('manager')
                    ->slaHours(24)
                    ->onOverdue(static function (ApprovalRequestData $req, ?Model $model): void {
                        ApprovalDelegationAndSlaTest::$dbOverdueCallbackCount++;
                    }),
            ]);
    }
}

final class SlaJsonTable extends AbstractTable
{
    public function query(): Builder
    {
        return SlaExpense::query()->orderBy('id');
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
            $this->chain()->toSubmitAction()->from(['draft']),
            $this->chain()->toAction('review_approval'),
        ];
    }

    private function chain(): ApprovalChain
    {
        return ApprovalChain::make('sla_json_chain')
            ->store('json_column', ['column' => 'approval_state'])
            ->pendingStatus('pending_approval')
            ->approvedStatus('approved')
            ->rejectedStatus('rejected')
            ->preventSelfApproval('created_by')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorizeRole('manager')
                    ->slaHours(24)
                    ->onOverdue(static function (ApprovalRequestData $req, ?Model $model): void {
                        ApprovalDelegationAndSlaTest::$jsonOverdueCallbackCount++;
                    }),
            ]);
    }
}
