<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Approvals;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\TransitionAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Columns\TextColumn;
use Tabula\Events\ApprovalBreakGlassUsed;
use Tabula\Plugins\ApprovalPlugin;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class MakerCheckerGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('mc_expenses', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('pending');
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->string('secondary_maker')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->string('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('approval_state')->nullable();
            $table->timestamps();
        });
    }

    public function test_approvals_are_disabled_by_default_and_non_approval_tables_incur_zero_approval_queries(): void
    {
        $this->assertFalse(config('tabula.approvals.enabled'));
        $this->assertSame('null', config('tabula.approvals.store'));
        $this->assertSame('chain', config('tabula.approvals.submission_driver'));

        McExpense::create(['title' => 'Plain row', 'status' => 'pending', 'created_by' => '1']);
        Route::table('/mc-plain', McPlainTable::class)->name('mc.plain');

        DB::enableQueryLog();
        $res = $this->getJson('/mc-plain');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk()->assertJsonCount(1, 'data');

        foreach ($queries as $entry) {
            $this->assertStringNotContainsString('tabula_approval', (string) ($entry['query'] ?? ''));
        }
    }

    public function test_creator_and_modifier_are_blocked_from_self_approval_while_other_reviewer_succeeds(): void
    {
        Route::table('/mc-expenses', McStandardApprovalTable::class)->name('mc.expenses');

        $creator = new GenericUser(['id' => 10, 'name' => 'Creator']);
        $modifier = new GenericUser(['id' => 20, 'name' => 'Modifier']);
        $reviewer = new GenericUser(['id' => 30, 'name' => 'Reviewer']);

        $expense = McExpense::create([
            'title' => 'Travel Flight',
            'status' => 'pending',
            'created_by' => '10',
            'updated_by' => '20',
        ]);

        // Creator does not see approve action and gets 403 maker_checker_violation on direct POST
        $listCreator = $this->actingAs($creator)->getJson('/mc-expenses')->assertOk();
        $this->assertNotContains('approve_expense', $listCreator->json('data.0._actions'));
        $this->assertContains('approve_disabled', $listCreator->json('data.0._actions'));
        $this->assertNotEmpty($listCreator->json('data.0._action_meta.approve_disabled.disabled_reason'));

        $rowKey = (string) $listCreator->json('data.0._key');

        $this->actingAs($creator)->postJson('/mc-expenses/action', [
            'scope' => 'row',
            'action' => 'approve_expense',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // Modifier is also blocked
        $this->actingAs($modifier)->postJson('/mc-expenses/action', [
            'scope' => 'row',
            'action' => 'approve_expense',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        $this->assertSame('pending', $expense->fresh()->status);

        // Separate reviewer succeeds
        $this->actingAs($reviewer)->postJson('/mc-expenses/action', [
            'scope' => 'row',
            'action' => 'approve_expense',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk()->assertJsonPath('ok', true);

        $fresh = $expense->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame('30', (string) $fresh->reviewed_by);
    }

    public function test_custom_maker_resolver_fail_closed_missing_maker_and_canonical_strict_equality(): void
    {
        $guard = MakerCheckerGuard::make()
            ->creatorColumn('created_by')
            ->resolveMakers(static fn (McExpense $row): array => [$row->secondary_maker])
            ->failClosedOnMissingMaker(true);

        $row = McExpense::create([
            'title' => 'Strict Check',
            'status' => 'pending',
            'created_by' => '01',
            'secondary_maker' => '77',
        ]);

        // Unauthenticated actor fails closed
        $guestReq = Request::create('/');
        $this->assertFalse($guard->evaluate($guestReq, $row)->allowed);

        // Actor '1' != '01' (canonical strict comparison, never loose ==)
        $user1 = new GenericUser(['id' => '1']);
        $req1 = Request::create('/');
        $req1->setUserResolver(static fn () => $user1);
        $this->assertTrue($guard->evaluate($req1, $row)->allowed);

        // Actor '01' === '01' is blocked
        $user01 = new GenericUser(['id' => '01']);
        $req01 = Request::create('/');
        $req01->setUserResolver(static fn () => $user01);
        $this->assertFalse($guard->evaluate($req01, $row)->allowed);

        // Custom resolver blocks user 77
        $user77 = new GenericUser(['id' => 77]);
        $req77 = Request::create('/');
        $req77->setUserResolver(static fn () => $user77);
        $this->assertFalse($guard->evaluate($req77, $row)->allowed);

        // failClosedOnMissingMaker(true) blocks when no maker is resolved
        $missingMakerRow = McExpense::create(['title' => 'Null Maker', 'status' => 'pending', 'created_by' => null]);
        $this->assertFalse($guard->evaluate($req1, $missingMakerRow)->allowed);

        // failClosedOnMissingMaker(false) allows when no maker is resolved
        $lenientGuard = MakerCheckerGuard::make()->creatorColumn('created_by')->failClosedOnMissingMaker(false);
        $this->assertTrue($lenientGuard->evaluate($req1, $missingMakerRow)->allowed);
    }

    public function test_break_glass_override_on_approval_and_transition_actions(): void
    {
        Event::fake([ApprovalBreakGlassUsed::class]);
        config()->set('tabula.observability.events', false); // Break-glass event must STILL dispatch

        Route::table('/mc-breakglass', McBreakGlassTable::class)->name('mc.breakglass');

        $creatorCfo = new GenericUser(['id' => 50, 'role' => 'cfo']);
        $creatorNonCfo = new GenericUser(['id' => 51, 'role' => 'analyst']);

        $cfoRow = McExpense::create(['title' => 'CFO Claim', 'status' => 'pending', 'created_by' => '50']);
        $analystRow = McExpense::create(['title' => 'Analyst Claim', 'status' => 'pending', 'created_by' => '51']);

        $cfoKey = (string) $this->actingAs($creatorCfo)->getJson('/mc-breakglass')->json('data.0._key');
        $analystKey = (string) $this->actingAs($creatorNonCfo)->getJson('/mc-breakglass')->json('data.1._key');

        // Non-CFO cannot break glass (403)
        $this->actingAs($creatorNonCfo)->postJson('/mc-breakglass/action', [
            'scope' => 'row',
            'action' => 'release_payment',
            'row_key' => $analystKey,
            'input' => [
                'break_glass' => true,
                'break_glass_reason' => 'Emergency production outage override.',
            ],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // CFO without break_glass=true gets 422
        $this->actingAs($creatorCfo)->postJson('/mc-breakglass/action', [
            'scope' => 'row',
            'action' => 'release_payment',
            'row_key' => $cfoKey,
            'input' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['input.break_glass']);

        // CFO with short break_glass_reason gets 422
        $this->actingAs($creatorCfo)->postJson('/mc-breakglass/action', [
            'scope' => 'row',
            'action' => 'release_payment',
            'row_key' => $cfoKey,
            'input' => [
                'break_glass' => true,
                'break_glass_reason' => 'Too short',
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['input.break_glass_reason']);

        // CFO with valid break_glass_reason succeeds and dispatches ApprovalBreakGlassUsed
        $this->actingAs($creatorCfo)->postJson('/mc-breakglass/action', [
            'scope' => 'row',
            'action' => 'release_payment',
            'row_key' => $cfoKey,
            'input' => [
                'break_glass' => true,
                'break_glass_reason' => 'Sole CFO available during year-end close.',
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame('released', $cfoRow->fresh()->status);

        Event::assertDispatched(ApprovalBreakGlassUsed::class, static function (ApprovalBreakGlassUsed $event) use ($cfoRow): bool {
            return $event->model->is($cfoRow)
                && $event->reason === 'Sole CFO available during year-end close.'
                && in_array('created_by', $event->violatedColumns, true);
        });
    }

    public function test_action_level_maker_checker_is_enforced_with_chain_and_cannot_weaken_chain_guard(): void
    {
        config()->set('tabula.approvals.enabled', true);
        Route::table('/mc-chained', McChainedActionGuardTable::class)->name('mc.chained');

        $creator = new GenericUser(['id' => 60, 'role' => 'cfo']);
        $reviewer = new GenericUser(['id' => 61, 'role' => 'manager']);

        $row = McExpense::create([
            'title' => 'Chained Action Guard',
            'status' => 'pending',
            'created_by' => '60',
            'updated_by' => '60',
        ]);

        $list = $this->actingAs($creator)->getJson('/mc-chained')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        // 1. Action-level preventSelfApproval on chain WITHOUT chain-level guard blocks creator (403)
        $this->assertNotContains('action_guard_only', $list->json('data.0._actions'));
        $this->actingAs($creator)->postJson('/mc-chained/action', [
            'scope' => 'row',
            'action' => 'action_guard_only',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // 2. Action-level guard with break-glass CANNOT weaken chain-level guard that disallows break-glass
        $this->assertNotContains('weaken_attempt', $list->json('data.0._actions'));
        $this->actingAs($creator)->postJson('/mc-chained/action', [
            'scope' => 'row',
            'action' => 'weaken_attempt',
            'row_key' => $rowKey,
            'input' => [
                'decision' => 'approve',
                'break_glass' => true,
                'break_glass_reason' => 'Attempting to weaken chain guard.',
            ],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // 3. Chain-level guard with break-glass CANNOT bypass action-level guard without break-glass
        $this->assertNotContains('strict_action_over_chain_bg', $list->json('data.0._actions'));
        $this->actingAs($creator)->postJson('/mc-chained/action', [
            'scope' => 'row',
            'action' => 'strict_action_over_chain_bg',
            'row_key' => $rowKey,
            'input' => [
                'decision' => 'approve',
                'break_glass' => true,
                'break_glass_reason' => 'Attempting to bypass strict action guard.',
            ],
        ])->assertStatus(403)->assertJsonPath('code', 'maker_checker_violation');

        // 4. Separate reviewer succeeds on action_guard_only
        $this->actingAs($reviewer)->postJson('/mc-chained/action', [
            'scope' => 'row',
            'action' => 'action_guard_only',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $this->assertSame('approved', $row->fresh()->status);
    }

    public function test_return_capable_chain_emits_proper_in_operator_for_required_when_reason(): void
    {
        config()->set('tabula.approvals.enabled', true);
        Route::table('/mc-return-schema', McReturnRequiredSchemaTable::class)->name('mc.return.schema');

        $reviewer = new GenericUser(['id' => 70, 'role' => 'finance']);
        $row = McExpense::create([
            'title' => 'Return Schema Check',
            'status' => 'pending',
            'created_by' => '1',
        ]);

        // Advance past stage 1 (manager) into stage 2 (finance, allowReturnToPrevious)
        $mgr = new GenericUser(['id' => 71, 'role' => 'manager']);
        $rowKey = (string) $this->actingAs($mgr)->getJson('/mc-return-schema')->json('data.0._key');
        $this->actingAs($mgr)->postJson('/mc-return-schema/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve'],
        ])->assertOk();

        $list = $this->actingAs($reviewer)->getJson('/mc-return-schema')->assertOk();
        $reviewSchema = collect($list->json('schema.row_actions'))->firstWhere('key', 'review_approval');
        $reasonField = collect($reviewSchema['fields'] ?? [])->firstWhere('name', 'reason');

        $this->assertSame([
            'field' => 'decision',
            'operator' => 'in',
            'value' => ['reject', 'return'],
        ], $reasonField['required_when'] ?? null);

        // Submitting 'return' without reason must fail validation (422)
        $this->actingAs($reviewer)->postJson('/mc-return-schema/action', [
            'scope' => 'row',
            'action' => 'review_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'return', 'reason' => ''],
        ])->assertStatus(422)->assertJsonValidationErrors(['input.reason']);
    }

    public function test_pending_my_approval_filter_reorders_chunk_by_id_and_skips_sql_exclusion_for_custom_actor_id_resolver(): void
    {
        foreach ([
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        config()->set('tabula.approvals.enabled', true);

        // 1. Non-PK orderBy() must not skip rows across chunkById(250) boundaries
        $now = now()->format('Y-m-d H:i:s');
        $expenseRows = [];
        $reqRows = [];

        for ($i = 1; $i <= 260; $i++) {
            $expenseRows[] = [
                'id' => $i,
                'title' => $i === 1 ? 'ZZZ_Lowest_PK_Row' : sprintf('Item_%03d', 300 - $i),
                'status' => 'pending',
                'created_by' => '999',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $reqRows[] = [
                'id' => sprintf('01J00000000000000000%06d', $i),
                'chain_key' => 'mc_nonpk_order_chain',
                'subject_type' => McExpense::class,
                'subject_id' => (string) $i,
                'tenant_scope' => '__global__',
                'status' => 'pending',
                'submission_attempt' => 1,
                'current_stage_key' => 'manager',
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'maker_id' => '999',
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('mc_expenses')->insert($expenseRows);
        DB::table('tabula_approval_requests')->insert($reqRows);

        $reviewer = new GenericUser(['id' => 50, 'role' => 'manager']);
        $nonPkReq = Request::create('/mc-nonpk');
        $nonPkReq->setUserResolver(static fn () => $reviewer);

        $nonPkChain = ApprovalChain::make('mc_nonpk_order_chain')
            ->store('database')
            ->pendingStatus('pending')
            ->stages([
                ApprovalStage::make('manager', 'Manager')
                    ->authorize(static fn (Request $r, McExpense $row): bool => $row->title !== 'NeverMatch'),
            ]);

        $engine = new ApprovalEngine;
        $nonPkQuery = McExpense::query()->orderBy('title', 'asc');
        $engine->applyPendingMyApprovalFilter($nonPkQuery, $nonPkChain, $nonPkReq);
        $matchedIds = $nonPkQuery->pluck('id')->all();

        $this->assertCount(260, $matchedIds);
        $this->assertContains(1, $matchedIds);

        // 2. Custom resolveActorId() must skip SQL maker/voter pre-exclusion so PHP evaluation uses the custom actor ID
        DB::table('tabula_approval_steps')->delete();
        DB::table('tabula_approval_requests')->delete();
        DB::table('mc_expenses')->delete();

        Route::table('/mc-custom-actor', McCustomActorIdTable::class)->name('mc.custom.actor');

        $rowAllowed = McExpense::create([
            'title' => 'Allowed Custom Actor Row',
            'status' => 'pending',
            'created_by' => '5',
            'updated_by' => '5',
        ]);
        $rowBlocked = McExpense::create([
            'title' => 'Blocked Custom Actor Row',
            'status' => 'pending',
            'created_by' => 'EMP-99',
            'updated_by' => 'EMP-99',
        ]);

        DB::table('tabula_approval_requests')->insert([
            [
                'id' => 'req_custom_allowed',
                'chain_key' => 'mc_custom_actor_chain',
                'subject_type' => McExpense::class,
                'subject_id' => (string) $rowAllowed->id,
                'tenant_scope' => '__global__',
                'status' => 'pending',
                'submission_attempt' => 1,
                'current_stage_key' => 'manager',
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'maker_id' => '5',
                'submitted_by_id' => '5',
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'req_custom_blocked',
                'chain_key' => 'mc_custom_actor_chain',
                'subject_type' => McExpense::class,
                'subject_id' => (string) $rowBlocked->id,
                'tenant_scope' => '__global__',
                'status' => 'pending',
                'submission_attempt' => 1,
                'current_stage_key' => 'manager',
                'stage_attempt' => 1,
                'quorum_current' => 0,
                'quorum_required' => 1,
                'maker_id' => 'EMP-99',
                'submitted_by_id' => 'EMP-99',
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $customActorUser = new GenericUser(['id' => 5, 'emp_code' => 'EMP-99', 'role' => 'manager']);
        $tabRes = $this->actingAs($customActorUser)->getJson('/mc-custom-actor?tab=pending_my_approval')->assertOk();

        $this->assertSame(['Allowed Custom Actor Row'], array_column(array_column($tabRes->json('data'), 'cells'), 'title'));
        $this->assertSame(1, $tabRes->json('dynamic.tab_counts.pending_my_approval'));
    }
}

final class McExpense extends Model
{
    protected $table = 'mc_expenses';

    protected $guarded = [];
}

final class McPlainTable extends AbstractTable
{
    public function query(): Builder
    {
        return McExpense::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            TextColumn::make('status'),
        ];
    }
}

final class McStandardApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return McExpense::query();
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
        return [
            ApprovalAction::make('approve_expense', 'Approve')
                ->from('pending')
                ->approveTo('approved')
                ->rejectTo('rejected')
                ->reviewedByColumn('reviewed_by')
                ->reviewedAtColumn('reviewed_at')
                ->preventSelfApproval('created_by', 'updated_by'),
            ApprovalAction::make('approve_disabled', 'Approve (Disabled View)')
                ->from('pending')
                ->preventSelfApproval('created_by', 'updated_by')
                ->showDisabled(),
        ];
    }
}

final class McBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return McExpense::query()->orderBy('id');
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
        return [
            TransitionAction::make('release_payment', 'Release Payment')
                ->from('pending')
                ->to('released')
                ->makerChecker(
                    MakerCheckerGuard::make()
                        ->creatorColumn('created_by')
                        ->allowBreakGlass(
                            authorize: static fn (Request $request): bool => ($request->user()->role ?? null) === 'cfo',
                            requireReason: true,
                            minReasonLength: 15,
                        ),
                ),
        ];
    }
}

final class McChainedActionGuardTable extends AbstractTable
{
    public function query(): Builder
    {
        return McExpense::query()->orderBy('id');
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
        $noGuardChain = ApprovalChain::make('mc_no_chain_guard')
            ->store('json_column', ['column' => 'approval_state'])
            ->pendingStatus('pending')
            ->approvedStatus('approved')
            ->stages([ApprovalStage::make('s1', 'Stage 1')]);

        $strictChain = ApprovalChain::make('mc_strict_chain')
            ->store('json_column', ['column' => 'approval_state'])
            ->pendingStatus('pending')
            ->approvedStatus('approved')
            ->preventSelfApproval('created_by')
            ->stages([ApprovalStage::make('s1', 'Stage 1')]);

        $bgChain = ApprovalChain::make('mc_bg_chain')
            ->store('json_column', ['column' => 'approval_state'])
            ->pendingStatus('pending')
            ->approvedStatus('approved')
            ->makerChecker(
                MakerCheckerGuard::make()
                    ->creatorColumn('created_by')
                    ->allowBreakGlass(static fn (): bool => true, requireReason: true, minReasonLength: 10),
            )
            ->stages([ApprovalStage::make('s1', 'Stage 1')]);

        return [
            ApprovalAction::make('action_guard_only', 'Action Guard Only')
                ->chain($noGuardChain)
                ->preventSelfApproval('created_by'),
            ApprovalAction::make('weaken_attempt', 'Weaken Attempt')
                ->chain($strictChain)
                ->makerChecker(
                    MakerCheckerGuard::make()
                        ->creatorColumn('created_by')
                        ->allowBreakGlass(static fn (): bool => true, requireReason: true, minReasonLength: 10),
                ),
            ApprovalAction::make('strict_action_over_chain_bg', 'Strict Action Over Chain BG')
                ->chain($bgChain)
                ->preventSelfApproval('created_by'),
        ];
    }
}

final class McReturnRequiredSchemaTable extends AbstractTable
{
    public function query(): Builder
    {
        return McExpense::query()->orderBy('id');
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
        $chain = ApprovalChain::make('mc_return_schema_chain')
            ->store('json_column', ['column' => 'approval_state'])
            ->pendingStatus('pending')
            ->approvedStatus('approved')
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
                ApprovalStage::make('finance', 'Finance')->authorizeRole('finance')->allowReturnToPrevious(),
            ]);

        return [
            $chain->toAction('review_approval'),
        ];
    }
}

final class McCustomActorIdTable extends AbstractTable
{
    public function query(): Builder
    {
        return McExpense::query()->orderBy('id');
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
        $chain = ApprovalChain::make('mc_custom_actor_chain')
            ->store('database')
            ->pendingStatus('pending')
            ->approvedStatus('approved')
            ->makerChecker(
                MakerCheckerGuard::make()
                    ->creatorColumn('created_by')
                    ->modifierColumn('updated_by')
                    ->resolveActorId(static fn (Request $req): ?string => $req->user()->emp_code ?? null),
            )
            ->stages([
                ApprovalStage::make('manager', 'Manager')->authorizeRole('manager'),
            ]);

        $config->use(new ApprovalPlugin($chain));
    }
}
