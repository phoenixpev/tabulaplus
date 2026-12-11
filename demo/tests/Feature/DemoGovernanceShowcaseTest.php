<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Tables\GovernanceApprovalsTable;
use App\Tables\GovernanceOrdersTable;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\AbstractTable;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

final class DemoGovernanceShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_governance_page_renders_tables_nav_and_seeded_telemetry(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Governance.vue'));
        $approvalsShouldExist = is_file(resource_path('js/Pages/Demo/Approvals.vue'));

        $this->get('/demo/governance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Governance', shouldExist: $shouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.30', [
                    'key' => 'governance',
                    'group' => 'enterprise-gov',
                    'label' => 'Export Governance & Dry-Run',
                    'href' => '/demo/governance',
                    'description' => 'DLP watermarks, export quotas & bulk action dry-run',
                    'active' => true,
                ])
                ->where('governanceOrdersTable.schema.name', 'governance_orders')
                ->where('governanceOrdersTable.schema.inertia_prop', 'governanceOrdersTable')
                ->where('governanceOrdersTable.schema.url_param_prefix', 'gov_orders')
                ->has('exportTelemetry.export_audits', 4)
                ->has('exportTelemetry.export_approvals', 2)
                ->where('exportTelemetry.quota_events_count', 2),
            );

        $this->get('/demo/approvals')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Approvals', shouldExist: $approvalsShouldExist)
                ->where('demoNav.31', [
                    'key' => 'approvals',
                    'group' => 'enterprise-gov',
                    'label' => 'Multi-Stage Approvals',
                    'href' => '/demo/approvals',
                    'description' => 'Multi-stage approval chains, SLA escalations & sign-offs',
                    'active' => true,
                ])
                ->where('governanceApprovalsTable.schema.name', 'governance_approvals')
                ->where('governanceApprovalsTable.schema.inertia_prop', 'governanceApprovalsTable')
                ->where('governanceApprovalsTable.schema.url_param_prefix', 'gov_approvals')
                ->has('approvalTelemetry.approval_requests', 6),
            );
    }

    public function test_feat01_export_governance_dlp_redaction_reason_and_approvals_workflow(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);
        Queue::fake();

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $dataRes = $this->actingAs($viewer)->getJson('/demo/governance/data')->assertOk();
        $selectedKeys = [
            (string) $dataRes->json('data.0._key'),
            (string) $dataRes->json('data.1._key'),
        ];

        // 1. Export without required reason fails 422; compliance preset requires detailed note
        $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => $selectedKeys,
            ])
            ->assertStatus(422);

        $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => $selectedKeys,
                'reason_code' => 'compliance_audit',
                'reason_note' => '',
            ])
            ->assertStatus(422);

        // 2. Requesting omitted DLP column fails validation; standard export masks email & omits Tax ID
        $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => $selectedKeys,
                'columns' => ['order_number', 'customer_name', 'customer_email', 'customer.tax_id', 'status'],
                'reason_code' => 'customer_support',
                'reason_note' => 'Trying to include omitted tax id column',
            ])
            ->assertStatus(422);

        $firstOrder = Order::query()
            ->with('customer')
            ->where('order_number', (string) $dataRes->json('data.0.cells.order_number'))
            ->firstOrFail();

        $csvRes = $this->actingAs($viewer)
            ->post('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => $selectedKeys,
                'columns' => ['order_number', 'customer_name', 'customer_email', 'status'],
                'reason_code' => 'customer_support',
                'reason_note' => 'Reviewing two escalated customer invoices',
            ])
            ->assertOk();

        $csvBody = $csvRes->streamedContent();
        $this->assertStringContainsString($firstOrder->order_number, $csvBody);
        $this->assertStringContainsString('Redaction Profile', $csvBody);
        $this->assertStringNotContainsString($firstOrder->customer_email, $csvBody);
        $this->assertStringNotContainsString((string) $firstOrder->customer?->tax_id, $csvBody);

        // 3. Large filtered export (>= 25 rows) triggers 202 pending_approval
        $pendingExport = $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'reason_code' => 'finance_close',
                'reason_note' => 'Full quarterly pipeline export check',
            ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending_approval');

        $pendingExportId = (string) $pendingExport->json('export_id');
        $this->assertNotSame('', $pendingExportId);
        $this->assertDatabaseHas('tabula_export_approvals', [
            'id' => $pendingExportId,
            'status' => 'pending_approval',
        ]);

        // 4. Viewer cannot self-approve own export (403); Manager approves
        $this->actingAs($viewer)
            ->postJson("/demo/governance/export/{$pendingExportId}/approve", [
                'note' => 'Attempting self approval',
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson("/demo/governance/export/{$pendingExportId}/approve", [
                'note' => 'Approved quarterly close export',
            ])
            ->assertOk();

        $this->assertDatabaseHas('tabula_export_approvals', [
            'id' => $pendingExportId,
            'status' => 'approved',
        ]);

        // 5. Reject workflow on seeded pending export requires reason when configured
        $this->actingAs($manager)
            ->postJson('/demo/governance/export/01J0000000EXPA0PRV00000001/reject', [
                'reason' => '',
            ])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->postJson('/demo/governance/export/01J0000000EXPA0PRV00000001/reject', [
                'reason' => 'Superseded by updated close dataset',
            ])
            ->assertOk();

        $this->assertDatabaseHas('tabula_export_approvals', [
            'id' => '01J0000000EXPA0PRV00000001',
            'status' => 'rejected',
        ]);
    }

    public function test_feat02_bulk_dry_run_preview_skip_warnings_and_impact_token_commit(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $pendingOrder = Order::query()->where('status', OrderStatus::Pending)->orderBy('id')->firstOrFail();
        $cancelledOrder = Order::query()->where('status', OrderStatus::Cancelled)->orderBy('id')->firstOrFail();

        $pendingBefore = $pendingOrder->amount_cents;
        $cancelledBefore = $cancelledOrder->amount_cents;

        // Fetch encoded row keys via TableTesting helper or controller
        $pendingKey = $this->encodeKeyFor(GovernanceOrdersTable::class, $pendingOrder, $manager);
        $cancelledKey = $this->encodeKeyFor(GovernanceOrdersTable::class, $cancelledOrder, $manager);

        // Viewer is forbidden from previewing mutating bulk action
        $this->actingAs($viewer)
            ->postJson('/demo/governance/action/preview', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$pendingKey],
                'input' => ['discount_pct' => 20],
            ])
            ->assertForbidden();

        // Manager previews dry-run impact: cancelled order is skipped, 20% triggers warning
        $preview = $this->actingAs($manager)
            ->postJson('/demo/governance/action/preview', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$pendingKey, $cancelledKey],
                'input' => ['discount_pct' => 20],
            ])
            ->assertOk()
            ->assertJsonPath('eligible_count', 1)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('can_execute', true);

        $impactToken = (string) $preview->json('impact_token');
        $this->assertNotSame('', $impactToken);
        $this->assertNotEmpty($preview->json('warnings'));

        // Committing without valid dry-run impact_token is blocked (422)
        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$pendingKey, $cancelledKey],
                'input' => ['discount_pct' => 20],
            ])
            ->assertStatus(422);

        // Committing with impact_token executes and leaves DB updated only on eligible order
        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$pendingKey, $cancelledKey],
                'input' => ['discount_pct' => 20],
                'impact_token' => $impactToken,
            ])
            ->assertOk();

        $this->assertSame(
            max(100, (int) round($pendingBefore * 0.80)),
            $pendingOrder->fresh()?->amount_cents,
        );
        $this->assertSame($cancelledBefore, $cancelledOrder->fresh()?->amount_cents);
    }

    public function test_feat03_multi_stage_approval_chain_maker_checker_and_withdraw_workflow(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $orders = Order::query()
            ->where('status', OrderStatus::Processing)
            ->orderBy('id')
            ->limit(2)
            ->get();
        $this->assertCount(2, $orders);

        [$firstOrder, $secondOrder] = [$orders[0], $orders[1]];

        // 1. Viewer submits first order into order_discount_approval chain -> stage 1 manager_review
        $this->actingAs($viewer);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('submit_approval', $firstOrder)
            ->assertActionSucceeded();

        $this->assertSame(OrderStatus::Pending, $firstOrder->fresh()?->status);
        $requestRow = DB::table('tabula_approval_requests')
            ->where('chain_key', 'order_discount_approval')
            ->where('subject_id', (string) $firstOrder->id)
            ->first();
        $this->assertNotNull($requestRow);
        $this->assertSame('pending', $requestRow->status);
        $this->assertSame('manager_review', $requestRow->current_stage_key);

        // 2. Maker-checker: Viewer cannot approve own submission
        $this->actingAs($viewer);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $firstOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Self-approve check',
            ])
            ->assertForbidden();

        // 3. Stage 1: Manager approves -> advances to Stage 2 finance_director
        $this->actingAs($manager);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $firstOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Stage 1 margin validated',
            ])
            ->assertActionSucceeded();

        $afterStage1 = DB::table('tabula_approval_requests')->where('id', $requestRow->id)->first();
        $this->assertSame('finance_director', $afterStage1?->current_stage_key);

        // 4. Manager cannot approve Stage 2 (Admin only) -> Admin completes chain
        $this->actingAs($manager);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $firstOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Should be forbidden for manager',
            ])
            ->assertForbidden();

        $this->actingAs($admin);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $firstOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Final finance sign-off',
            ])
            ->assertActionSucceeded();

        $this->assertSame(OrderStatus::Completed, $firstOrder->fresh()?->status);
        $afterStage2 = DB::table('tabula_approval_requests')->where('id', $requestRow->id)->first();
        $this->assertSame('approved', $afterStage2?->status);

        // 5. Submit + Withdraw flow restores Processing status
        $this->actingAs($viewer);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('submit_approval', $secondOrder)
            ->assertActionSucceeded();
        $this->assertSame(OrderStatus::Pending, $secondOrder->fresh()?->status);

        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('withdraw_approval', $secondOrder->fresh())
            ->assertActionSucceeded();
        $this->assertSame(OrderStatus::Processing, $secondOrder->fresh()?->status);
    }

    public function test_feat01_guest_denied_quota_enforced_unmasked_admin_requires_manager_approval_and_conflicts_handled(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);
        Queue::fake();

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        // Guest cannot export or decide approvals
        $this->postJson('/demo/governance/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'reason_code' => 'customer_support',
            'reason_note' => 'Guest attempting governance export',
        ])->assertForbidden();

        $this->postJson('/demo/governance/export/01J0000000EXPA0PRV00000001/approve', ['note' => 'Guest approve'])
            ->assertForbidden();
        $this->postJson('/demo/governance/export/01J0000000EXPA0PRV00000001/reject', ['reason' => 'Guest reject'])
            ->assertForbidden();

        // Invalid reason_code and short reason_note (<8 chars) fail validation (422)
        $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'reason_code' => 'not_a_valid_preset',
                'reason_note' => 'Valid length note here',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason_code']);

        $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'reason_code' => 'customer_support',
                'reason_note' => 'short',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason_note']);

        // Admin exporting just 2 rows with unmasked customer.tax_id still hits whenUnmaskedSensitiveColumns -> 202 pending_approval
        $adminData = $this->actingAs($admin)->getJson('/demo/governance/data')->assertOk();
        $twoKeys = [
            (string) $adminData->json('data.0._key'),
            (string) $adminData->json('data.1._key'),
        ];

        $adminUnmasked = $this->actingAs($admin)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => $twoKeys,
                'columns' => ['order_number', 'customer_name', 'customer.tax_id', 'status'],
                'reason_code' => 'compliance_audit',
                'reason_note' => 'Audit sampling of two orders including unmasked Tax ID',
            ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending_approval');

        $adminExportId = (string) $adminUnmasked->json('export_id');

        // Admin cannot self-approve own unmasked export; Manager can approve it
        $this->actingAs($admin)
            ->postJson("/demo/governance/export/{$adminExportId}/approve", ['note' => 'Self approve attempt'])
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson("/demo/governance/export/{$adminExportId}/approve", ['note' => 'Verified compliance ticket'])
            ->assertOk();

        // Re-approving or rejecting an already-approved export returns 409 Conflict
        $this->actingAs($manager)
            ->postJson('/demo/governance/export/01J0000000EXPA0PRV00000002/approve', ['note' => 'Double approve'])
            ->assertStatus(409);

        $this->actingAs($manager)
            ->postJson('/demo/governance/export/01J0000000EXPA0PRV00000002/reject', ['reason' => 'Too late to reject'])
            ->assertStatus(409);

        // Actor quota enforcement: 25 committed jobs/day blocks the 26th job with 429 Retry-After
        $nowStr = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $expiresStr = CarbonImmutable::now('UTC')->addDays(2)->format('Y-m-d H:i:s');
        $quotaRows = [];
        for ($i = 0; $i < 25; $i++) {
            $quotaRows[] = [
                'id' => (string) Str::ulid(),
                'table_name' => 'governance_orders',
                'actor_id' => 'user:'.$viewer->id,
                'tenant_scope' => null,
                'row_count' => 1,
                'status' => 'committed',
                'expires_at' => $expiresStr,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }
        DB::table('tabula_export_quota_events')->insert($quotaRows);

        $this->actingAs($viewer)
            ->postJson('/demo/governance/export', [
                'format' => 'csv',
                'scope' => 'selected',
                'keys' => [$this->encodeKeyFor(GovernanceOrdersTable::class, Order::query()->firstOrFail(), $viewer)],
                'columns' => ['order_number', 'status'],
                'reason_code' => 'customer_support',
                'reason_note' => 'Should be blocked by per-actor daily job quota',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'export_quota_exceeded');
    }

    public function test_feat01_approving_seeded_pending_export_executes_cleanly_on_sync_queue(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        // Mirrors clicking "Approve Export" in Governance.vue on the seeded pending export without Queue::fake()
        $this->actingAs($manager)
            ->postJson('/demo/governance/export/01J0000000EXPA0PRV00000001/approve', [
                'note' => 'Approved via live sync queue check',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('approval.status', 'approved');

        $this->assertDatabaseHas('tabula_export_approvals', [
            'id' => '01J0000000EXPA0PRV00000001',
            'status' => 'approved',
        ]);
    }

    public function test_feat02_bulk_dry_run_blocks_oversized_batch_tampered_replayed_tokens_and_out_of_range_input(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $pendingOrders = Order::query()->where('status', OrderStatus::Pending)->orderBy('id')->limit(2)->get();
        $this->assertCount(2, $pendingOrders);

        $key1 = $this->encodeKeyFor(GovernanceOrdersTable::class, $pendingOrders[0], $manager);
        $key2 = $this->encodeKeyFor(GovernanceOrdersTable::class, $pendingOrders[1], $manager);

        // 1. Out-of-bounds discount_pct fails validation (422)
        $this->actingAs($manager)
            ->postJson('/demo/governance/action/preview', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$key1],
                'input' => ['discount_pct' => 50],
            ])
            ->assertStatus(422);

        // 2. Selecting all matching (>150 eligible orders) triggers blockWhen -> can_execute=false & blocks commit
        $blockedPreview = $this->actingAs($manager)
            ->postJson('/demo/governance/action/preview', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'select_all_matching' => true,
                'input' => ['discount_pct' => 5],
            ])
            ->assertOk()
            ->assertJsonPath('can_execute', false);

        $this->assertNotEmpty($blockedPreview->json('blockers'));
        $this->assertSame('batch_too_large', $blockedPreview->json('blockers.0.code'));
        $blockedToken = (string) ($blockedPreview->json('impact_token') ?? '');

        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'select_all_matching' => true,
                'input' => ['discount_pct' => 5],
                'impact_token' => $blockedToken !== '' ? $blockedToken : 'invalid-token',
            ])
            ->assertStatus(422);

        // 3. Impact token bound to input & keys: tampering discount_pct or keys fails 422
        $validPreview = $this->actingAs($manager)
            ->postJson('/demo/governance/action/preview', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$key1],
                'input' => ['discount_pct' => 5],
            ])
            ->assertOk()
            ->assertJsonPath('can_execute', true);

        $validToken = (string) $validPreview->json('impact_token');

        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$key1],
                'input' => ['discount_pct' => 25],
                'impact_token' => $validToken,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'preview_stale');

        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$key1, $key2],
                'input' => ['discount_pct' => 5],
                'impact_token' => $validToken,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift');

        // 4. Valid commit succeeds once; replaying the consumed impact_token fails 409 Conflict
        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$key1],
                'input' => ['discount_pct' => 5],
                'impact_token' => $validToken,
            ])
            ->assertOk();

        $this->actingAs($manager)
            ->postJson('/demo/governance/action', [
                'scope' => 'bulk',
                'action' => 'bulk_reprice_high_value',
                'keys' => [$key1],
                'input' => ['discount_pct' => 5],
                'impact_token' => $validToken,
            ])
            ->assertStatus(409);
    }

    public function test_feat03_approval_chain_rejects_invalid_states_manager_self_approval_supports_stage2_return_and_reject(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $processingOrder = Order::query()->where('status', OrderStatus::Processing)->orderBy('id')->firstOrFail();
        $completedOrder = Order::query()->where('status', OrderStatus::Completed)->orderBy('id')->firstOrFail();

        // Guest cannot submit, withdraw, or review
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('submit_approval', $processingOrder)
            ->assertForbidden();

        // Submitting an order not in from_states (Processing/Cancelled) fails 422
        $this->actingAs($viewer);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('submit_approval', $completedOrder)
            ->assertUnprocessable();

        // Manager submits -> Stage 1 maker-checker prevents Manager from self-approving Stage 1 (403)
        $this->actingAs($manager);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('submit_approval', $processingOrder)
            ->assertActionSucceeded();

        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $processingOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Manager self approval attempt',
            ])
            ->assertForbidden();

        // Admin approves Stage 1 -> advances to Stage 2 finance_director
        $this->actingAs($admin);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $processingOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Admin approves Stage 1',
            ])
            ->assertActionSucceeded();

        // Stage 2 reject without reason fails 422 (requireCommentOnReject)
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $processingOrder->fresh(), [
                'decision' => 'reject',
                'reason' => '',
            ])
            ->assertUnprocessable();

        // Stage 2 return sends request back to Stage 1 manager_review (allowReturnToPrevious)
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $processingOrder->fresh(), [
                'decision' => 'return',
                'reason' => 'Need revised commercial terms before Finance sign-off',
            ])
            ->assertActionSucceeded();

        $returnedReq = DB::table('tabula_approval_requests')
            ->where('chain_key', 'order_discount_approval')
            ->where('subject_id', (string) $processingOrder->id)
            ->first();
        $this->assertSame('manager_review', $returnedReq?->current_stage_key);

        // Re-advance Stage 1 -> Stage 2 reject marks request rejected & Order Cancelled
        $this->actingAs($admin);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $processingOrder->fresh(), [
                'decision' => 'approve',
                'reason' => 'Re-reviewed Stage 1',
            ])
            ->assertActionSucceeded();

        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('review_approval', $processingOrder->fresh(), [
                'decision' => 'reject',
                'reason' => 'Discount policy ceiling exceeded',
            ])
            ->assertActionSucceeded();

        $this->assertSame(OrderStatus::Cancelled, $processingOrder->fresh()?->status);
        $this->assertDatabaseHas('tabula_approval_requests', [
            'id' => $returnedReq?->id,
            'status' => 'rejected',
        ]);
    }

    public function test_feat03_viewer_and_non_submitters_cannot_withdraw_another_users_pending_approval_request(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();

        $managerRequest = DB::table('tabula_approval_requests')
            ->where('id', '01J0000000APPRREQ000000003')
            ->first();
        $this->assertNotNull($managerRequest);
        $this->assertSame((string) $manager->id, (string) $managerRequest->submitted_by_id);

        $managerPendingOrder = Order::query()->findOrFail((int) $managerRequest->subject_id);
        $this->assertSame(OrderStatus::Pending, $managerPendingOrder->status);

        // Guest cannot withdraw any approval request (403)
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('withdraw_approval', $managerPendingOrder)
            ->assertForbidden();

        // Viewer cannot withdraw Manager's pending approval request (403) via direct HTTP POST
        $managerData = $this->actingAs($viewer)
            ->getJson('/demo/governance/approvals?'.http_build_query([
                'gov_approvals' => ['search' => $managerPendingOrder->order_number],
            ]))
            ->assertOk();

        $matchingRow = collect($managerData->json('data') ?? [])
            ->firstWhere('cells.order_number', $managerPendingOrder->order_number);
        $this->assertNotNull($matchingRow);
        $this->assertNotContains('withdraw_approval', $matchingRow['_actions'] ?? []);

        $this->actingAs($viewer)
            ->postJson('/demo/governance/approvals/action', [
                'scope' => 'row',
                'action' => 'withdraw_approval',
                'row_key' => (string) $matchingRow['_key'],
                'input' => [],
            ])
            ->assertForbidden();

        // Viewer CAN still see withdraw_approval on their own submitted pending request (01J0000000APPRREQ000000001)
        $viewerOwnReq = DB::table('tabula_approval_requests')
            ->where('id', '01J0000000APPRREQ000000001')
            ->first();
        $this->assertNotNull($viewerOwnReq);
        $viewerOwnOrder = Order::query()->findOrFail((int) $viewerOwnReq->subject_id);
        $viewerOwnData = $this->actingAs($viewer)
            ->getJson('/demo/governance/approvals?'.http_build_query([
                'gov_approvals' => ['search' => $viewerOwnOrder->order_number],
            ]))
            ->assertOk();
        $viewerOwnRow = collect($viewerOwnData->json('data') ?? [])
            ->firstWhere('cells.order_number', $viewerOwnOrder->order_number);
        $this->assertNotNull($viewerOwnRow);
        $this->assertContains('withdraw_approval', $viewerOwnRow['_actions'] ?? []);

        // Admin (also not the submitter) cannot withdraw Manager's pending approval request (403)
        $this->actingAs($admin);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('withdraw_approval', $managerPendingOrder)
            ->assertForbidden();

        $this->assertSame(OrderStatus::Pending, $managerPendingOrder->fresh()?->status);
        $this->assertDatabaseHas('tabula_approval_requests', [
            'id' => '01J0000000APPRREQ000000003',
            'status' => 'pending',
        ]);

        // Manager (the submitter) can withdraw their own pending request cleanly
        $this->actingAs($manager);
        $this->table(GovernanceApprovalsTable::class)
            ->rowAction('withdraw_approval', $managerPendingOrder)
            ->assertActionSucceeded();

        $this->assertSame(OrderStatus::Processing, $managerPendingOrder->fresh()?->status);
        $this->assertDatabaseHas('tabula_approval_requests', [
            'id' => '01J0000000APPRREQ000000003',
            'status' => 'cancelled',
        ]);
    }

    /**
     * @param  class-string<AbstractTable<Order>>  $tableClass
     */
    private function encodeKeyFor(string $tableClass, Order $order, User $actingUser): string
    {
        $res = $this->actingAs($actingUser)
            ->getJson('/demo/governance/data?'.http_build_query(['gov_orders' => ['search' => $order->order_number]]))
            ->assertOk();

        foreach ($res->json('data') ?? [] as $row) {
            if (($row['cells']['order_number'] ?? null) === $order->order_number) {
                return (string) $row['_key'];
            }
        }

        $this->fail("Could not resolve encoded row key for {$order->order_number} in {$tableClass}.");
    }
}
