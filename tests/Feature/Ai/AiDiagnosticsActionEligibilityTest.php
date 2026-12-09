<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\BulkAction;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\TransitionAction;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Filters\TrashedFilter;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiDiagnosticsActionEligibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function encodeKey(AbstractTable $table, mixed $rawId, ?Request $request = null): string
    {
        $manager = app(RowKeyEncoderManager::class);
        $config = $table->resolveConfig();

        return $manager->encoder($config->getRowKeyEncoder())->encode(
            $rawId,
            $manager->tableScope($table),
            $manager->routeScope($table),
            $manager->actorScope($request),
        );
    }

    public function test_mode2_zero_llm_selection_transition_and_cohort_redaction(): void
    {
        // NullAiDriver active — Mode 2 with action_key / action_scope='selection' must work with 0 LLM calls.
        config()->set('tabula.ai.driver', 'null');

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $o1 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-E1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000, 'internal_secret' => '111-11-1111']);
        $o2 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-E2', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 2000, 'internal_secret' => '222-22-2222']);
        $o3 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-E3', 'status' => 'archived', 'currency' => 'EUR', 'amount_cents' => 3000, 'internal_secret' => '333-33-3333']);

        Route::table('/diag-mode2-core', Mode2EligibilityOrdersTable::class)->name('diag.mode2_core');
        $actor = new GenericUser(['id' => 20, 'team_id' => $teamA->id]);
        $req = Request::create('/');
        $req->setUserResolver(static fn () => $actor);

        $table = app(Mode2EligibilityOrdersTable::class);
        $k1 = $this->encodeKey($table, $o1->id, $req);
        $k2 = $this->encodeKey($table, $o2->id, $req);
        $k3 = $this->encodeKey($table, $o3->id, $req);

        // TransitionAction with status mismatch must emit action_ineligible WITHOUT duplicate action_unauthorized_row.
        $res = $this->actingAs($actor)->postJson('/diag-mode2-core/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'approve',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2, $k3],
        ])->assertOk();

        $res->assertJsonPath('status', 'blocked')
            ->assertJsonPath('used_ai', false)
            ->assertJsonPath('cached', false)
            ->assertJsonPath('resolved_action.key', 'approve')
            ->assertJsonPath('matched_count', 3);

        $categories = array_column($res->json('blockers'), 'category');
        $this->assertContains('row_unselectable', $categories);
        $this->assertContains('selection_cohort_mismatch', $categories);
        $this->assertContains('action_ineligible', $categories);
        $this->assertNotContains('action_unauthorized_row', $categories);

        // Cohort redaction: MaskedTextCell cohort (ssn) must never leak raw secret!
        $cohortRes = $this->actingAs($actor)->postJson('/diag-mode2-core/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'masked_cohort_action',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2],
        ])->assertOk();

        $cohortBlocker = collect($cohortRes->json('blockers'))->firstWhere('category', 'action_cohort_mismatch');
        $this->assertNotNull($cohortBlocker);
        $this->assertTrue($cohortBlocker['redacted']);
        $this->assertStringNotContainsString('111-11-1111', (string) $cohortRes->getContent());
        $this->assertStringNotContainsString('222-22-2222', (string) $cohortRes->getContent());

        // Selection-only check works cleanly without action_key.
        $selOnly = $this->actingAs($actor)->postJson('/diag-mode2-core/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_scope' => 'selection',
            'row_keys' => [$k1, $k3],
        ])->assertOk();
        $selOnly->assertJsonPath('status', 'blocked')
            ->assertJsonPath('resolved_action', null)
            ->assertJsonPath('used_ai', false);

        // Verified deselect_rows primary remediation present on $res for [k1, k2, k3] -> k2 & k3 blocked.
        $rem = $res->json('remediations.0');
        $this->assertSame('selection_patch', $rem['kind']);
        $this->assertSame('deselect_rows', $rem['selection_patch']['operation']);
        $this->assertEqualsCanonicalizing([$k2, $k3], $rem['selection_patch']['row_keys']);
    }

    public function test_tampered_cross_table_keys_cross_tenant_batch_policy_deny_and_row_locks(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $o1 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-P1', 'status' => 'pending', 'amount_cents' => 1000]);
        $o2 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-P2', 'status' => 'pending', 'amount_cents' => 9000]);
        $oB = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-PB', 'status' => 'pending', 'amount_cents' => 1000]);

        Route::table('/diag-mode2-policy', PolicyAndLockOrdersTable::class)->name('diag.mode2_policy');
        Route::table('/diag-mode2-reveal', PolicyRevealOrdersTable::class)->name('diag.mode2_reveal');
        Route::table('/diag-mode2-advisory-lock', AdvisoryLockAnonOrdersTable::class)->name('diag.mode2_advisory');

        $actor = new GenericUser(['id' => 30, 'team_id' => $teamA->id]);
        $otherUser = new GenericUser(['id' => 99, 'name' => 'Sarah Chen', 'team_id' => $teamA->id]);
        $req = Request::create('/');
        $req->setUserResolver(static fn () => $actor);

        $table = app(PolicyAndLockOrdersTable::class);
        $k1 = $this->encodeKey($table, $o1->id, $req);
        $k2 = $this->encodeKey($table, $o2->id, $req);
        $kCrossTenant = $this->encodeKey($table, $oB->id, $req);

        // Tampered key -> 403 unauthorized.
        $this->actingAs($actor)->postJson('/diag-mode2-policy/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'refund',
            'action_scope' => 'bulk',
            'row_keys' => ['tb1_tampered_invalid_signature'],
        ])->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Cross-table key -> 403 unauthorized.
        $otherTable = app(Mode2EligibilityOrdersTable::class);
        $crossTableKey = $this->encodeKey($otherTable, $o1->id, $req);
        $this->actingAs($actor)->postJson('/diag-mode2-policy/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'refund',
            'action_scope' => 'bulk',
            'row_keys' => [$crossTableKey],
        ])->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Lock row o1 by Sarah Chen.
        $otherReq = Request::create('/');
        $otherReq->setUserResolver(static fn () => $otherUser);
        app(RowLockManager::class)->acquire($table->name(), $o1->id, $otherReq, ttlSeconds: 60, blockOtherEditors: true);

        // Policy messages hidden when diagnosticsRevealPolicyMessages(false).
        PolicyAndLockOrdersTable::$authorizeManyCalls = 0;
        $hiddenRes = $this->actingAs($actor)->postJson('/diag-mode2-policy/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'refund',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2, $kCrossTenant],
        ])->assertOk();

        // authorizeMany called once (zero N+1!).
        $this->assertSame(1, PolicyAndLockOrdersTable::$authorizeManyCalls);
        $hiddenRes->assertJsonPath('status', 'blocked');

        $cats = array_column($hiddenRes->json('blockers'), 'category');
        $this->assertContains('record_not_in_scope', $cats);
        $this->assertContains('action_unauthorized_row', $cats);
        $this->assertContains('row_locked', $cats);
        $this->assertStringNotContainsString('High-value order requires CFO', (string) $hiddenRes->getContent());

        // Lock holder Sarah Chen shown & blocking severity.
        $lockBlocker = collect($hiddenRes->json('blockers'))->firstWhere('category', 'row_locked');
        $this->assertSame('blocking', $lockBlocker['severity']);
        $this->assertStringContainsString('Sarah Chen', $lockBlocker['reason']);

        // Policy messages revealed when diagnosticsRevealPolicyMessages(true).
        $revealTable = app(PolicyRevealOrdersTable::class);
        $rk2 = $this->encodeKey($revealTable, $o2->id, $req);
        $revealRes = $this->actingAs($actor)->postJson('/diag-mode2-reveal/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'refund',
            'action_scope' => 'bulk',
            'row_keys' => [$rk2],
        ])->assertOk();

        $this->assertStringContainsString('High-value order requires CFO', (string) $revealRes->getContent());

        // Advisory lock + diagnosticsRevealLockHolders(false) anonymizes holder and keeps status: 'eligible'.
        $advTable = app(AdvisoryLockAnonOrdersTable::class);
        app(RowLockManager::class)->acquire($advTable->name(), $o1->id, $otherReq, ttlSeconds: 60, blockOtherEditors: false);
        $ak1 = $this->encodeKey($advTable, $o1->id, $req);

        $advRes = $this->actingAs($actor)->postJson('/diag-mode2-advisory-lock/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'refund',
            'action_scope' => 'bulk',
            'row_keys' => [$ak1],
        ])->assertOk();

        $advRes->assertJsonPath('status', 'eligible');
        $advLockBlocker = collect($advRes->json('blockers'))->firstWhere('category', 'row_locked');
        $this->assertSame('warning', $advLockBlocker['severity']);
        $this->assertStringContainsString('another user', $advLockBlocker['reason']);
        $this->assertStringNotContainsString('Sarah Chen', $advLockBlocker['reason']);
    }

    public function test_feat03_maker_checker_approval_stage_quorum_cardinality_and_detail_actions(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $oSelf = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-F03-SELF', 'status' => 'pending', 'amount_cents' => 1000]);
        $oStage = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-F03-STAGE', 'status' => 'pending', 'amount_cents' => 2000]);
        $oVoted = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-F03-VOTED', 'status' => 'pending', 'amount_cents' => 3000]);
        $oBreak = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-F03-BREAK', 'status' => 'pending', 'amount_cents' => 4000]);
        $oStatus = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-F03-STATUS', 'status' => 'approved', 'amount_cents' => 5000]);

        Route::table('/diag-feat03', Feat03BridgedOrdersTable::class)->name('diag.feat03');
        $actor = new GenericUser(['id' => 40, 'team_id' => $teamA->id]);
        $req = Request::create('/');
        $req->setUserResolver(static fn () => $actor);

        $table = app(Feat03BridgedOrdersTable::class);
        $kSelf = $this->encodeKey($table, $oSelf->id, $req);
        $kStage = $this->encodeKey($table, $oStage->id, $req);
        $kVoted = $this->encodeKey($table, $oVoted->id, $req);
        $kBreak = $this->encodeKey($table, $oBreak->id, $req);
        $kStatus = $this->encodeKey($table, $oStatus->id, $req);

        // MakerChecker blocking + ApprovalStage + ApprovalQuorum + ApprovalStatusInvalid without duplicate action_unauthorized_row.
        $res = $this->actingAs($actor)->postJson('/diag-feat03/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'approve_f03',
            'action_scope' => 'bulk',
            'row_keys' => [$kSelf, $kStage, $kVoted, $kStatus],
        ])->assertOk();

        $res->assertJsonPath('status', 'blocked');
        $cats = array_column($res->json('blockers'), 'category');
        $this->assertContains('maker_checker_blocked', $cats);
        $this->assertContains('approval_stage_blocked', $cats);
        $this->assertContains('approval_quorum_voted', $cats);
        $this->assertContains('approval_status_invalid', $cats);
        $this->assertNotContains('action_unauthorized_row', $cats);

        // Break-glass-authorized actor receives warning severity & can_break_glass: true.
        $bgRes = $this->actingAs($actor)->postJson('/diag-feat03/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'break_glass_f03',
            'action_scope' => 'bulk',
            'row_keys' => [$kBreak],
        ])->assertOk();

        $bgRes->assertJsonPath('status', 'eligible')
            ->assertJsonPath('blockers.0.category', 'maker_checker_blocked')
            ->assertJsonPath('blockers.0.severity', 'warning')
            ->assertJsonPath('blockers.0.meta.can_break_glass', true);

        // CompareRowsAction cardinality limits + select_all_matching disabled.
        $cmpRes = $this->actingAs($actor)->postJson('/diag-feat03/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'compare',
            'action_scope' => 'bulk',
            'row_keys' => [$kSelf],
            'select_all_matching' => true,
        ])->assertOk();

        $cmpCats = array_column($cmpRes->json('blockers'), 'category');
        $this->assertContains('batch_limit_exceeded', $cmpCats);

        // Detail action inside ExpandableRow.
        $detailRes = $this->actingAs($actor)->postJson('/diag-feat03/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'detail_refund',
            'action_scope' => 'detail',
            'row_keys' => [$kSelf],
        ])->assertOk();

        $detailRes->assertJsonPath('status', 'eligible')
            ->assertJsonPath('resolved_action.key', 'detail_refund')
            ->assertJsonPath('resolved_action.scope', 'detail');

        // Natural-language Mode 2 prompt resolves action_key via DiagnosticsAiDriver.
        config()->set('tabula.ai.driver', 'fake');
        $fake = Tabula::fakeAi();
        $fake->respondWithDiagnostics([
            'mode' => 'action_eligibility',
            'action_key' => 'approve_f03',
            'action_scope' => 'bulk',
        ]);

        $nlMode2 = $this->actingAs($actor)->postJson('/diag-feat03/ai/diagnose', [
            'prompt' => 'Why cannot I approve this?',
            'row_keys' => [$kSelf],
        ])->assertOk();

        $nlMode2->assertJsonPath('status', 'blocked')
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('resolved_action.key', 'approve_f03');
    }

    public function test_unauthorized_trashed_action_does_not_leak_soft_deleted_records_oracle(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $oTrashed = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-TRASHED-ORACLE', 'status' => 'pending', 'amount_cents' => 1000]);
        $oTrashed->delete();

        $oCrossTenant = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-CROSS-ORACLE', 'status' => 'pending', 'amount_cents' => 1000]);

        Route::table('/diag-trashed-oracle', UnauthorizedTrashedActionOrdersTable::class)->name('diag.trashed_oracle');
        Route::table('/diag-trashed-table-authmany', TrashedTableAuthManyDeniedTable::class)->name('diag.trashed_table_authmany');

        $nonAdmin = new GenericUser(['id' => 50, 'team_id' => $teamA->id, 'is_admin' => false]);
        $admin = new GenericUser(['id' => 51, 'team_id' => $teamA->id, 'is_admin' => true]);

        $nonAdminReq = Request::create('/');
        $nonAdminReq->setUserResolver(static fn () => $nonAdmin);

        $table = app(UnauthorizedTrashedActionOrdersTable::class);
        $kTrashed = $this->encodeKey($table, $oTrashed->id, $nonAdminReq);
        $kCross = $this->encodeKey($table, $oCrossTenant->id, $nonAdminReq);
        $kMissing = $this->encodeKey($table, 999999, $nonAdminReq);

        $normalize = static function (array $payload): array {
            unset($payload['diagnostic_id'], $payload['generated_at']);

            if (isset($payload['blockers']) && is_array($payload['blockers'])) {
                foreach ($payload['blockers'] as &$b) {
                    $b['affected_row_keys'] = ['__KEY__'];
                }
            }

            if (isset($payload['row_diagnostics']) && is_array($payload['row_diagnostics'])) {
                foreach ($payload['row_diagnostics'] as &$r) {
                    $r['row_key'] = '__KEY__';
                }
            }

            return $payload;
        };

        // Non-admin probing ForceDeleteAction (closure authorize) and RestoreAction (policy ability) MUST see identical opaque shape.
        foreach (['force_delete', 'restore'] as $actionKey) {
            $trashedRes = $this->actingAs($nonAdmin)->postJson('/diag-trashed-oracle/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => 'bulk',
                'row_keys' => [$kTrashed],
            ])->assertOk();

            $missingRes = $this->actingAs($nonAdmin)->postJson('/diag-trashed-oracle/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => 'bulk',
                'row_keys' => [$kMissing],
            ])->assertOk();

            $crossRes = $this->actingAs($nonAdmin)->postJson('/diag-trashed-oracle/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => 'bulk',
                'row_keys' => [$kCross],
            ])->assertOk();

            $this->assertStringNotContainsString('ORD-TRASHED-ORACLE', (string) $trashedRes->getContent());
            $trashedRes->assertJsonPath('row_diagnostics.0.row_label', 'Row #1');

            $cats = array_column($trashedRes->json('blockers'), 'category');
            $this->assertContains('record_not_in_scope', $cats);
            $this->assertContains('action_unauthorized_schema', $cats);

            $this->assertSame($normalize($missingRes->json()), $normalize($trashedRes->json()));
            $this->assertSame($normalize($crossRes->json()), $normalize($trashedRes->json()));
        }

        // Detail discovery must NOT load trashed rows when TrashedFilter is absent.
        $detailRes = $this->actingAs($nonAdmin)->postJson('/diag-trashed-oracle/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'detail_refund',
            'action_scope' => 'detail',
            'row_keys' => [$kTrashed],
        ])->assertOk();
        $detailRes->assertJsonPath('status', 'action_unresolved');
        $this->assertStringNotContainsString('ORD-TRASHED-ORACLE', (string) $detailRes->getContent());

        // Authorized admin DOES diagnose the soft-deleted record for RestoreAction cleanly.
        $adminReq = Request::create('/');
        $adminReq->setUserResolver(static fn () => $admin);
        $kAdminTrashed = $this->encodeKey($table, $oTrashed->id, $adminReq);

        $adminRes = $this->actingAs($admin)->postJson('/diag-trashed-oracle/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kAdminTrashed],
        ])->assertOk();
        $adminRes->assertJsonPath('status', 'eligible')
            ->assertJsonPath('row_diagnostics.0.row_label', 'ORD-TRASHED-ORACLE');

        // When table->authorizeMany() throws AuthorizationException, trashed rows loaded via includesTrashed() are evicted and never leaked.
        $authManyTable = app(TrashedTableAuthManyDeniedTable::class);
        $kAuthManyTrashed = $this->encodeKey($authManyTable, $oTrashed->id, $adminReq);
        $deniedRes = $this->actingAs($admin)->postJson('/diag-trashed-table-authmany/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kAuthManyTrashed],
        ])->assertOk();

        $kAuthManyMissing = $this->encodeKey($authManyTable, 999999, $adminReq);
        $missingAuthManyRes = $this->actingAs($admin)->postJson('/diag-trashed-table-authmany/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kAuthManyMissing],
        ])->assertOk();

        $this->assertStringNotContainsString('ORD-TRASHED-ORACLE', (string) $deniedRes->getContent());
        $deniedRes->assertJsonPath('row_diagnostics.0.row_label', 'Row #1');
        $deniedCats = array_column($deniedRes->json('blockers'), 'category');
        $this->assertContains('record_not_in_scope', $deniedCats);
        $this->assertNotContains('action_unauthorized_schema', $deniedCats);
        $this->assertSame($normalize($missingAuthManyRes->json()), $normalize($deniedRes->json()));
    }

    public function test_table_authorize_many_denial_enforces_anti_oracle_parity_across_selection_action_and_detail_modes(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $oAllowed = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-ALLOW-1', 'status' => 'pending', 'amount_cents' => 1000]);
        $oDenied = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-DENIED-SECRET', 'status' => 'pending', 'amount_cents' => 2000]);
        $oCross = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-CROSS-1', 'status' => 'pending', 'amount_cents' => 1000]);

        Route::table('/diag-authmany-parity', AuthorizeManyParityOrdersTable::class)->name('diag.authmany_parity');

        $actor = new GenericUser(['id' => 70, 'team_id' => $teamA->id]);
        $otherUser = new GenericUser(['id' => 71, 'name' => 'Sarah Chen', 'team_id' => $teamA->id]);
        $req = Request::create('/');
        $req->setUserResolver(static fn () => $actor);
        $otherReq = Request::create('/');
        $otherReq->setUserResolver(static fn () => $otherUser);

        $table = app(AuthorizeManyParityOrdersTable::class);
        app(RowLockManager::class)->acquire($table->name(), $oDenied->id, $otherReq, ttlSeconds: 60, blockOtherEditors: true);

        $kAllowed = $this->encodeKey($table, $oAllowed->id, $req);
        $kDenied = $this->encodeKey($table, $oDenied->id, $req);
        $kCross = $this->encodeKey($table, $oCross->id, $req);
        $kMissing = $this->encodeKey($table, 999999, $req);

        $normalize = static function (array $payload): array {
            unset($payload['diagnostic_id'], $payload['generated_at']);

            if (isset($payload['blockers']) && is_array($payload['blockers'])) {
                foreach ($payload['blockers'] as &$b) {
                    $b['affected_row_keys'] = array_fill(0, count($b['affected_row_keys']), '__KEY__');
                }
            }

            if (isset($payload['row_diagnostics']) && is_array($payload['row_diagnostics'])) {
                foreach ($payload['row_diagnostics'] as &$r) {
                    $r['row_key'] = '__KEY__';
                }
            }

            return $payload;
        };

        // 1. Selection mode parity (single denied row & mixed batch with allowed+denied).
        $selDenied = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_scope' => 'selection',
            'row_keys' => [$kDenied],
        ])->assertOk();

        $selMissing = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_scope' => 'selection',
            'row_keys' => [$kMissing],
        ])->assertOk();

        $selCross = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_scope' => 'selection',
            'row_keys' => [$kCross],
        ])->assertOk();

        $selDenied->assertJsonPath('status', 'blocked')
            ->assertJsonPath('row_diagnostics.0.eligible', false)
            ->assertJsonPath('row_diagnostics.0.row_label', 'Row #1');
        $this->assertStringNotContainsString('ORD-DENIED-SECRET', (string) $selDenied->getContent());
        $this->assertStringNotContainsString('Sarah Chen', (string) $selDenied->getContent());
        $this->assertSame($normalize($selMissing->json()), $normalize($selDenied->json()));
        $this->assertSame($normalize($selCross->json()), $normalize($selDenied->json()));

        // Mixed batch [allowed, denied] clears all rows on authorizeMany denial -> both receive record_not_in_scope + Row #N.
        $selMixed = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_scope' => 'selection',
            'row_keys' => [$kAllowed, $kDenied],
        ])->assertOk();

        $selMixed->assertJsonPath('status', 'blocked')
            ->assertJsonPath('row_diagnostics.0.eligible', false)
            ->assertJsonPath('row_diagnostics.0.row_label', 'Row #1')
            ->assertJsonPath('row_diagnostics.1.eligible', false)
            ->assertJsonPath('row_diagnostics.1.row_label', 'Row #2');
        $this->assertStringNotContainsString('ORD-ALLOW-1', (string) $selMixed->getContent());
        $this->assertStringNotContainsString('ORD-DENIED-SECRET', (string) $selMixed->getContent());

        // Positive control for selection mode on allowed row.
        $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_scope' => 'selection',
            'row_keys' => [$kAllowed],
        ])->assertOk()
            ->assertJsonPath('status', 'eligible')
            ->assertJsonPath('row_diagnostics.0.eligible', true)
            ->assertJsonPath('row_diagnostics.0.row_label', 'ORD-ALLOW-1');

        // 2. Action mode parity across bulk & row scopes.
        foreach ([['bulk', 'approve_bulk'], ['row', 'approve_row']] as [$scope, $actionKey]) {
            $actDenied = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => $scope,
                'row_keys' => [$kDenied],
            ])->assertOk();

            $actMissing = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => $scope,
                'row_keys' => [$kMissing],
            ])->assertOk();

            $actCross = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => $scope,
                'row_keys' => [$kCross],
            ])->assertOk();

            $actDenied->assertJsonPath('status', 'blocked')
                ->assertJsonPath('row_diagnostics.0.eligible', false)
                ->assertJsonPath('row_diagnostics.0.row_label', 'Row #1');
            $cats = array_column($actDenied->json('blockers'), 'category');
            $this->assertSame(['record_not_in_scope'], $cats);
            $this->assertStringNotContainsString('ORD-DENIED-SECRET', (string) $actDenied->getContent());
            $this->assertStringNotContainsString('Sarah Chen', (string) $actDenied->getContent());
            $this->assertSame($normalize($actMissing->json()), $normalize($actDenied->json()));
            $this->assertSame($normalize($actCross->json()), $normalize($actDenied->json()));

            // Positive control for action mode on allowed row.
            $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
                'mode' => 'action_eligibility',
                'action_key' => $actionKey,
                'action_scope' => $scope,
                'row_keys' => [$kAllowed],
            ])->assertOk()
                ->assertJsonPath('status', 'eligible')
                ->assertJsonPath('row_diagnostics.0.eligible', true)
                ->assertJsonPath('row_diagnostics.0.row_label', 'ORD-ALLOW-1');
        }

        // 3. Detail scope: authorizeMany runs BEFORE buildDetail(), so denied row returns action_unresolved with 0 buildDetail() calls.
        AuthorizeManyParityOrdersTable::$buildDetailCalls = 0;

        $detailDenied = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'detail_refund',
            'action_scope' => 'detail',
            'row_keys' => [$kDenied],
        ])->assertOk();

        $this->assertSame(0, AuthorizeManyParityOrdersTable::$buildDetailCalls);

        $detailMissing = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'detail_refund',
            'action_scope' => 'detail',
            'row_keys' => [$kMissing],
        ])->assertOk();

        $detailCross = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'detail_refund',
            'action_scope' => 'detail',
            'row_keys' => [$kCross],
        ])->assertOk();

        $detailDenied->assertJsonPath('status', 'action_unresolved')
            ->assertJsonPath('resolved_action', null);
        $this->assertStringNotContainsString('ORD-DENIED-SECRET', (string) $detailDenied->getContent());
        $this->assertSame($normalize($detailMissing->json()), $normalize($detailDenied->json()));
        $this->assertSame($normalize($detailCross->json()), $normalize($detailDenied->json()));

        // Positive control for detail scope on allowed row.
        $detailAllowed = $this->actingAs($actor)->postJson('/diag-authmany-parity/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'detail_refund',
            'action_scope' => 'detail',
            'row_keys' => [$kAllowed],
        ])->assertOk();

        $this->assertSame(1, AuthorizeManyParityOrdersTable::$buildDetailCalls);
        $detailAllowed->assertJsonPath('status', 'eligible')
            ->assertJsonPath('resolved_action.key', 'detail_refund')
            ->assertJsonPath('resolved_action.scope', 'detail');
    }

    public function test_two_parameter_restore_policy_enforces_soft_delete_anti_oracle_parity_when_trashed_filter_unavailable(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $oActive = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-2P-ACTIVE', 'status' => 'pending', 'amount_cents' => 1000]);
        $oTrashedDenied = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-2P-SECRET-TRASH', 'status' => 'restricted', 'amount_cents' => 2000]);
        $oTrashedDenied->delete();
        $oTrashedRestorable = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-2P-RESTORABLE', 'status' => 'restorable', 'amount_cents' => 3000]);
        $oTrashedRestorable->delete();
        $oCrossTenant = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-2P-CROSS', 'status' => 'restricted', 'amount_cents' => 2000]);
        $oCrossTenant->delete();

        Route::table('/diag-2p-no-trash', TwoParamRestoreNoTrashTable::class)->name('diag.2p_no_trash');
        Route::table('/diag-2p-hidden-trash', TwoParamRestoreHiddenTrashTable::class)->name('diag.2p_hidden_trash');
        Route::table('/diag-2p-excl-trash', TwoParamRestoreExcludedTrashTable::class)->name('diag.2p_excl_trash');

        $nonAdmin = new GenericUser(['id' => 80, 'team_id' => $teamA->id, 'is_admin' => false]);
        $admin = new GenericUser(['id' => 81, 'team_id' => $teamA->id, 'is_admin' => true]);
        $lockHolder = new GenericUser(['id' => 82, 'name' => 'Sarah Chen', 'team_id' => $teamA->id]);

        $nonAdminReq = Request::create('/');
        $nonAdminReq->setUserResolver(static fn () => $nonAdmin);
        $adminReq = Request::create('/');
        $adminReq->setUserResolver(static fn () => $admin);
        $holderReq = Request::create('/');
        $holderReq->setUserResolver(static fn () => $lockHolder);

        $normalize = static function (array $payload): array {
            unset($payload['diagnostic_id'], $payload['generated_at']);

            if (isset($payload['blockers']) && is_array($payload['blockers'])) {
                foreach ($payload['blockers'] as &$b) {
                    $b['affected_row_keys'] = array_fill(0, count($b['affected_row_keys']), '__KEY__');
                }
            }

            if (isset($payload['row_diagnostics']) && is_array($payload['row_diagnostics'])) {
                foreach ($payload['row_diagnostics'] as &$r) {
                    $r['row_key'] = '__KEY__';
                }
            }

            return $payload;
        };

        $cases = [
            ['/diag-2p-no-trash', TwoParamRestoreNoTrashTable::class],
            ['/diag-2p-hidden-trash', TwoParamRestoreHiddenTrashTable::class],
            ['/diag-2p-excl-trash', TwoParamRestoreExcludedTrashTable::class],
        ];

        $lockManager = app(RowLockManager::class);

        foreach ($cases as [$uri, $tableClass]) {
            $table = app($tableClass);
            $lockManager->acquire($table->name(), $oTrashedDenied->id, $holderReq, ttlSeconds: 60, blockOtherEditors: true);

            $kTrashedDenied = $this->encodeKey($table, $oTrashedDenied->id, $nonAdminReq);
            $kCross = $this->encodeKey($table, $oCrossTenant->id, $nonAdminReq);
            $kMissing = $this->encodeKey($table, 999999, $nonAdminReq);

            $deniedRes = $this->actingAs($nonAdmin)->postJson("{$uri}/ai/diagnose", [
                'mode' => 'action_eligibility',
                'action_key' => 'restore',
                'action_scope' => 'bulk',
                'row_keys' => [$kTrashedDenied],
            ])->assertOk();

            $missingRes = $this->actingAs($nonAdmin)->postJson("{$uri}/ai/diagnose", [
                'mode' => 'action_eligibility',
                'action_key' => 'restore',
                'action_scope' => 'bulk',
                'row_keys' => [$kMissing],
            ])->assertOk();

            $crossRes = $this->actingAs($nonAdmin)->postJson("{$uri}/ai/diagnose", [
                'mode' => 'action_eligibility',
                'action_key' => 'restore',
                'action_scope' => 'bulk',
                'row_keys' => [$kCross],
            ])->assertOk();

            $deniedRes->assertJsonPath('status', 'blocked')
                ->assertJsonPath('row_diagnostics.0.eligible', false)
                ->assertJsonPath('row_diagnostics.0.row_label', 'Row #1');
            $this->assertSame(['record_not_in_scope'], array_column($deniedRes->json('blockers'), 'category'));

            $content = (string) $deniedRes->getContent();
            $this->assertStringNotContainsString('ORD-2P-SECRET-TRASH', $content);
            $this->assertStringNotContainsString('Sarah Chen', $content);
            $this->assertStringNotContainsString('Only finance admins may restore', $content);

            $this->assertSame($normalize($missingRes->json()), $normalize($deniedRes->json()));
            $this->assertSame($normalize($crossRes->json()), $normalize($deniedRes->json()));
        }

        // Mixed batch [active, trashed_denied] vs [active, missing] must also match identically with zero leaks.
        $noTrashTable = app(TwoParamRestoreNoTrashTable::class);
        $kActive = $this->encodeKey($noTrashTable, $oActive->id, $nonAdminReq);
        $kDenied = $this->encodeKey($noTrashTable, $oTrashedDenied->id, $nonAdminReq);
        $kMissing = $this->encodeKey($noTrashTable, 999999, $nonAdminReq);

        $mixedDenied = $this->actingAs($nonAdmin)->postJson('/diag-2p-no-trash/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kActive, $kDenied],
        ])->assertOk();

        $mixedMissing = $this->actingAs($nonAdmin)->postJson('/diag-2p-no-trash/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kActive, $kMissing],
        ])->assertOk();

        $this->assertStringNotContainsString('ORD-2P-SECRET-TRASH', (string) $mixedDenied->getContent());
        $this->assertStringNotContainsString('Sarah Chen', (string) $mixedDenied->getContent());
        $this->assertStringNotContainsString('Only finance admins may restore', (string) $mixedDenied->getContent());
        $mixedDenied->assertJsonPath('row_diagnostics.1.row_label', 'Row #2');
        $this->assertSame($normalize($mixedMissing->json()), $normalize($mixedDenied->json()));

        // Positive controls: per-row allowed nonAdmin sees restorable trashed row; admin sees locked trashed row.
        $kRestorable = $this->encodeKey($noTrashTable, $oTrashedRestorable->id, $nonAdminReq);
        $this->actingAs($nonAdmin)->postJson('/diag-2p-no-trash/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kRestorable],
        ])->assertOk()
            ->assertJsonPath('status', 'eligible')
            ->assertJsonPath('row_diagnostics.0.eligible', true)
            ->assertJsonPath('row_diagnostics.0.row_label', 'ORD-2P-RESTORABLE');

        $kAdminDenied = $this->encodeKey($noTrashTable, $oTrashedDenied->id, $adminReq);
        $adminRes = $this->actingAs($admin)->postJson('/diag-2p-no-trash/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kAdminDenied],
        ])->assertOk();

        $adminRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('row_diagnostics.0.row_label', 'ORD-2P-SECRET-TRASH');
        $this->assertContains('row_locked', array_column($adminRes->json('blockers'), 'category'));

        $kAdminRestorable = $this->encodeKey($noTrashTable, $oTrashedRestorable->id, $adminReq);
        $this->actingAs($admin)->postJson('/diag-2p-no-trash/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'restore',
            'action_scope' => 'bulk',
            'row_keys' => [$kAdminRestorable],
        ])->assertOk()
            ->assertJsonPath('status', 'eligible')
            ->assertJsonPath('row_diagnostics.0.eligible', true)
            ->assertJsonPath('row_diagnostics.0.row_label', 'ORD-2P-RESTORABLE');
    }

    public function test_action_authorize_many_executes_once_zero_n_plus_one_and_handles_sparse_maps_safely(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $o1 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-AM-1', 'status' => 'pending', 'amount_cents' => 1000]);
        $o2 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-AM-2', 'status' => 'completed', 'amount_cents' => 1000]);
        $o3 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-AM-3', 'status' => 'pending', 'amount_cents' => 9000]);

        Route::table('/diag-action-authmany', ActionAuthorizeManyOrdersTable::class)->name('diag.action_authmany');
        $actor = new GenericUser(['id' => 60, 'team_id' => $teamA->id]);
        $req = Request::create('/');
        $req->setUserResolver(static fn () => $actor);

        $table = app(ActionAuthorizeManyOrdersTable::class);
        $k1 = $this->encodeKey($table, $o1->id, $req);
        $k2 = $this->encodeKey($table, $o2->id, $req);
        $k3 = $this->encodeKey($table, $o3->id, $req);

        // 1. Complete map [o1 => true, o2 => false, o3 => true] + policyAbility('update') denying o3 (>= 5000):
        // Action::authorizeMany MUST run strictly ONCE across all 3 rows (zero N+1!).
        ActionAuthorizeManyOrdersTable::$batchCalls = 0;
        ActionAuthorizeManyOrdersTable::$mapMode = 'mixed';

        $res = $this->actingAs($actor)->postJson('/diag-action-authmany/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'batch_refund',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2, $k3],
        ])->assertOk();

        $this->assertSame(1, ActionAuthorizeManyOrdersTable::$batchCalls);
        $res->assertJsonPath('status', 'blocked')
            ->assertJsonPath('row_diagnostics.0.eligible', true)
            ->assertJsonPath('row_diagnostics.1.eligible', false)
            ->assertJsonPath('row_diagnostics.2.eligible', false);
        $this->assertStringContainsString('High-value order requires CFO', (string) $res->getContent());

        // 2. Sparse map returning ONLY [o1 => true] (omitting o2 and o3):
        // Must NOT leak o1's true via reset(), and must STILL execute authorizeMany strictly ONCE!
        ActionAuthorizeManyOrdersTable::$batchCalls = 0;
        ActionAuthorizeManyOrdersTable::$mapMode = 'sparse';

        $sparseRes = $this->actingAs($actor)->postJson('/diag-action-authmany/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'batch_refund',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2, $k3],
        ])->assertOk();

        $this->assertSame(1, ActionAuthorizeManyOrdersTable::$batchCalls);
        $sparseRes->assertJsonPath('row_diagnostics.0.eligible', true)
            ->assertJsonPath('row_diagnostics.1.eligible', false)
            ->assertJsonPath('row_diagnostics.2.eligible', false);

        // 3. Empty map []: all rows fail closed, authorizeMany called ONCE!
        ActionAuthorizeManyOrdersTable::$batchCalls = 0;
        ActionAuthorizeManyOrdersTable::$mapMode = 'empty';

        $emptyRes = $this->actingAs($actor)->postJson('/diag-action-authmany/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'batch_refund',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2],
        ])->assertOk();

        $this->assertSame(1, ActionAuthorizeManyOrdersTable::$batchCalls);
        $emptyRes->assertJsonPath('row_diagnostics.0.eligible', false)
            ->assertJsonPath('row_diagnostics.1.eligible', false);

        // 4. TransitionAction with authorizeMany returning [o1 => true, o2 => true] still checks $fromStates with 1 batch call and no duplicate unauthorized noise!
        ActionAuthorizeManyOrdersTable::$transitionCalls = 0;
        $transRes = $this->actingAs($actor)->postJson('/diag-action-authmany/ai/diagnose', [
            'mode' => 'action_eligibility',
            'action_key' => 'batch_approve',
            'action_scope' => 'bulk',
            'row_keys' => [$k1, $k2],
        ])->assertOk();

        $this->assertSame(1, ActionAuthorizeManyOrdersTable::$transitionCalls);
        $transCats = array_column($transRes->json('blockers'), 'category');
        $this->assertContains('action_ineligible', $transCats);
        $this->assertNotContains('action_unauthorized_row', $transCats);
        $transRes->assertJsonPath('row_diagnostics.0.eligible', true)
            ->assertJsonPath('row_diagnostics.1.eligible', false);
    }
}

final class Mode2EligibilityOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->selection(
                static fn (SelectionConfig $s): SelectionConfig => $s
                    ->selectableWhen(static fn (Order $o): bool => $o->status !== 'archived', 'Archived orders cannot be selected.')
                    ->matchSelectedBy(['currency'], 'Selected orders must share the same currency.'),
            )
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            TextColumn::make('ssn')->attribute('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function bulkActions(): array
    {
        return [
            TransitionAction::make('approve', 'Approve Order')
                ->from('pending')
                ->to('approved'),
            BulkAction::make('masked_cohort_action', 'Masked Action')
                ->matchSelectedBy(['internal_secret']),
        ];
    }
}

final class Mode2OrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiDiagnostics(?GenericUser $user): bool
    {
        return true;
    }

    public function update(?GenericUser $user, ?Order $order = null): AccessResponse|bool
    {
        if ($order instanceof Order && $order->amount_cents >= 5000) {
            return AccessResponse::deny('High-value order requires CFO approval.');
        }

        return true;
    }
}

final class PolicyAndLockOrdersTable extends AbstractTable
{
    public static int $authorizeManyCalls = 0;

    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(Mode2OrderPolicy::class)
            ->lockOnEdit(ttlSeconds: 60, blockOtherEditors: true)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealLockHolders(true)
                    ->diagnosticsRevealPolicyMessages(false),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function authorizeMany(Collection $rows, Request $request): void
    {
        self::$authorizeManyCalls++;
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('refund', 'Refund')->policyAbility('update'),
        ];
    }
}

final class PolicyRevealOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(Mode2OrderPolicy::class)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealPolicyMessages(true),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('refund', 'Refund')->policyAbility('update'),
        ];
    }
}

final class AdvisoryLockAnonOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->lockOnEdit(ttlSeconds: 60, blockOtherEditors: false)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealLockHolders(false),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('refund', 'Refund'),
        ];
    }
}

final class Feat03BridgedBulkAction extends BulkAction
{
    private ?object $makerChecker = null;

    private ?object $approvalChain = null;

    public function withMakerChecker(object $guard): static
    {
        $this->makerChecker = $guard;

        return $this;
    }

    public function withApprovalChain(object $chain): static
    {
        $this->approvalChain = $chain;

        return $this;
    }

    public function getMakerChecker(): ?object
    {
        return $this->makerChecker;
    }

    public function getApprovalChain(): ?object
    {
        return $this->approvalChain;
    }
}

final class Feat03BridgedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->selection(static fn (SelectionConfig $s): SelectionConfig => $s->allowSelectAllMatching(false))
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->actions([
                RowAction::make('detail_refund', 'Detail Refund'),
            ]);
        });
    }

    public function bulkActions(): array
    {
        $makerGuard = new class
        {
            public function evaluate(Request $request, Order $row): object
            {
                if ($row->order_number === 'ORD-F03-SELF') {
                    return (object) [
                        'allowed' => false,
                        'reason' => 'You cannot approve a record you created (created_by).',
                        'violatedColumns' => ['created_by'],
                        'canBreakGlass' => false,
                    ];
                }

                return (object) ['allowed' => true];
            }
        };

        $breakGlassGuard = new class
        {
            public function evaluate(Request $request, Order $row): object
            {
                return (object) [
                    'allowed' => false,
                    'reason' => 'Segregation of duties requires break-glass justification.',
                    'violatedColumns' => ['submitted_by'],
                    'canBreakGlass' => true,
                ];
            }
        };

        $chain = new class
        {
            public function evaluateForRow(Order $row, Request $request): ?array
            {
                if ($row->order_number === 'ORD-F03-STAGE') {
                    return [
                        'status' => 'pending',
                        'stage_key' => 'finance_review',
                        'stage_label' => 'Finance Review',
                        'stage_index' => 2,
                        'total_stages' => 3,
                        'actor_authorized' => false,
                    ];
                }

                if ($row->order_number === 'ORD-F03-VOTED') {
                    return [
                        'status' => 'pending',
                        'stage_key' => 'manager_review',
                        'stage_label' => 'Manager Review',
                        'already_voted' => true,
                        'quorum_current' => 1,
                        'quorum_required' => 2,
                    ];
                }

                if ($row->order_number === 'ORD-F03-STATUS') {
                    return [
                        'status' => 'approved',
                        'stage_key' => 'final',
                    ];
                }

                return null;
            }
        };

        return [
            Feat03BridgedBulkAction::make('approve_f03', 'Approve F03')
                ->withMakerChecker($makerGuard)
                ->withApprovalChain($chain)
                ->authorize(static fn (Request $req, Order $row): bool => $row->order_number === 'ORD-F03-OK'),
            Feat03BridgedBulkAction::make('break_glass_f03', 'Break Glass')
                ->withMakerChecker($breakGlassGuard),
            CompareRowsAction::make('compare', 'Compare')
                ->minRows(2)
                ->maxRows(4),
        ];
    }
}

final class TrashedActionOraclePolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiDiagnostics(?GenericUser $user): bool
    {
        return true;
    }

    public function restore(?GenericUser $user): bool
    {
        return (bool) ($user?->is_admin ?? false);
    }
}

final class UnauthorizedTrashedActionOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(TrashedActionOraclePolicy::class)
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->actions([
                RowAction::make('detail_refund', 'Detail Refund'),
            ]);
        });
    }

    public function bulkActions(): array
    {
        return [
            ForceDeleteAction::make()
                ->authorize(static fn (Request $req): bool => (bool) ($req->user()?->is_admin ?? false)),
            RestoreAction::make()
                ->policyAbility('restore'),
        ];
    }
}

final class TrashedTableAuthManyDeniedTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function authorizeMany(Collection $rows, Request $request): void
    {
        throw new AuthorizationException('Denied by table authorizeMany.');
    }

    public function bulkActions(): array
    {
        return [
            RestoreAction::make(),
        ];
    }
}

final class ActionAuthorizeManyOrdersTable extends AbstractTable
{
    public static int $batchCalls = 0;

    public static int $transitionCalls = 0;

    public static string $mapMode = 'mixed';

    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(Mode2OrderPolicy::class)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealPolicyMessages(true),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('batch_refund', 'Batch Refund')
                ->policyAbility('update')
                ->authorizeMany(static function (Request $req, Collection $rows): array {
                    self::$batchCalls++;

                    if (self::$mapMode === 'empty') {
                        return [];
                    }

                    $map = [];
                    foreach ($rows as $row) {
                        if (self::$mapMode === 'sparse') {
                            if ($row->order_number === 'ORD-AM-1') {
                                $map[$row->id] = true;
                            }

                            continue;
                        }

                        $map[$row->id] = $row->order_number !== 'ORD-AM-2';
                    }

                    return $map;
                }),
            TransitionAction::make('batch_approve', 'Batch Approve')
                ->from('pending')
                ->to('approved')
                ->authorizeMany(static function (Request $req, Collection $rows): array {
                    self::$transitionCalls++;
                    $map = [];
                    foreach ($rows as $row) {
                        $map[$row->id] = true;
                    }

                    return $map;
                }),
        ];
    }
}

final class AuthorizeManyParityOrdersTable extends AbstractTable
{
    public static int $buildDetailCalls = 0;

    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->lockOnEdit(ttlSeconds: 60, blockOtherEditors: true)
            ->ai(AiConfig::make()->diagnostics(true)->diagnosticsRevealLockHolders(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function authorizeMany(Collection $rows, Request $request): void
    {
        foreach ($rows as $row) {
            if ($row instanceof Order && str_starts_with($row->order_number, 'ORD-DENIED')) {
                throw new AuthorizationException('Restricted batch access.');
            }
        }
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            self::$buildDetailCalls++;
            $detail->actions([
                RowAction::make('detail_refund', 'Detail Refund'),
            ]);
        });
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('approve_bulk', 'Approve Bulk'),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('approve_row', 'Approve Row'),
        ];
    }
}

final class TwoParamRestoreOrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiDiagnostics(?GenericUser $user): bool
    {
        return true;
    }

    public function restore(GenericUser $user, Order $order): AccessResponse|bool
    {
        if ((bool) ($user->is_admin ?? false) || $order->status === 'restorable') {
            return true;
        }

        return AccessResponse::deny('Only finance admins may restore restricted soft-deleted orders.');
    }
}

final class TwoParamRestoreNoTrashTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(TwoParamRestoreOrderPolicy::class)
            ->lockOnEdit(ttlSeconds: 60, blockOtherEditors: true)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealPolicyMessages(true)
                    ->diagnosticsRevealLockHolders(true),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function bulkActions(): array
    {
        return [
            RestoreAction::make(),
        ];
    }
}

final class TwoParamRestoreHiddenTrashTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(TwoParamRestoreOrderPolicy::class)
            ->lockOnEdit(ttlSeconds: 60, blockOtherEditors: true)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealPolicyMessages(true)
                    ->diagnosticsRevealLockHolders(true),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function filters(): array
    {
        return [TrashedFilter::make('trashed')->visible(false)];
    }

    public function bulkActions(): array
    {
        return [
            RestoreAction::make(),
        ];
    }
}

final class TwoParamRestoreExcludedTrashTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(TwoParamRestoreOrderPolicy::class)
            ->lockOnEdit(ttlSeconds: 60, blockOtherEditors: true)
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsRevealPolicyMessages(true)
                    ->diagnosticsRevealLockHolders(true)
                    ->excludeFilters(['trashed']),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function filters(): array
    {
        return [TrashedFilter::make('trashed')];
    }

    public function bulkActions(): array
    {
        return [
            RestoreAction::make(),
        ];
    }
}
