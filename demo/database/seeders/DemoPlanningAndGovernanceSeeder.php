<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\PlanningTask;
use App\Models\Team;
use App\Models\User;
use App\Tables\AutomationOrdersTable;
use App\Tables\DynamicSchemaOrdersTable;
use App\Tables\GovernanceOrdersTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\Prompts\AiPromptParameter;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Automations\ScheduleCadence;
use Tabula\Columns\Column;
use Tabula\Enums\AlertOperator;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Exports\Governance\ExportAuditContext;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Query\TableExecutionContext;
use Tabula\TableBuilder;

/**
 * Deterministically and idempotently seeds demo showcase records for FEAT-01..08,
 * FEAT-10..11, and FEAT-12..35 without mutating existing core record counts.
 */
final class DemoPlanningAndGovernanceSeeder extends Seeder
{
    public function run(): void
    {
        $anchor = CarbonImmutable::parse('2026-12-04 18:00:00 UTC');

        $teams = Team::query()->orderBy('id')->get();
        $admin = User::query()->where('email', 'admin@tabula.test')->first();
        $manager = User::query()->where('email', 'manager@tabula.test')->first();
        $viewer = User::query()->where('email', 'viewer@tabula.test')->first();

        if ($teams->isEmpty() || ! $admin instanceof User || ! $manager instanceof User || ! $viewer instanceof User) {
            return;
        }

        $this->seedOrderCustomFieldMetadata();
        $this->seedPlanningTasks($teams->all(), [$admin, $manager, $viewer], $anchor);
        $this->seedExportGovernanceRecords($admin, $manager, $viewer, $anchor);
        $this->seedMultiStageApprovals($admin, $manager, $viewer, $anchor);
        $this->seedSchedulesAndAlerts($admin, $anchor);
        $this->seedCustomFieldsAndFormulas($admin, $anchor);
        $this->seedAiPromptLibrary($admin, $anchor);
        $this->seedAiTokenUsage($admin);
    }

    private function seedOrderCustomFieldMetadata(): void
    {
        $riskTiers = ['low', 'medium', 'high'];

        $orders = Order::query()
            ->orderBy('order_number')
            ->limit(30)
            ->get();

        foreach ($orders as $index => $order) {
            /** @var array<string, mixed> $existing */
            $existing = is_array($order->metadata) ? $order->metadata : [];

            $merged = [
                ...$existing,
                'po_reference' => 'PO-2026-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                'risk_tier' => $riskTiers[$index % 3],
                'vip_priority' => ($index % 4) === 0,
            ];

            if ($merged !== $existing) {
                $order->forceFill(['metadata' => $merged])->save();
            }
        }
    }

    /**
     * @param  list<Team>  $teams
     * @param  list<User>  $users
     */
    private function seedPlanningTasks(array $teams, array $users, CarbonImmutable $anchor): void
    {
        if (! Schema::hasTable('demo_planning_tasks')) {
            return;
        }

        $teamCount = count($teams);
        $orderIds = Order::query()->orderBy('order_number')->limit(8)->pluck('id')->all();
        [$admin, $manager, $viewer] = $users;

        $roots = [
            [
                'wbs_code' => 'WBS-1',
                'title' => 'Q4 Fulfillment Platform Modernization',
                'phase' => 'initiative',
                'priority' => 'critical',
                'status' => 'in_progress',
                'team_id' => $teams[0]->id,
                'assignee_id' => $admin->id,
                'order_id' => $orderIds[0] ?? null,
                'progress_percent' => 65,
                'estimated_hours' => 116.0,
                'actual_hours' => 78.0,
                'budget_cents' => 450000,
                'sort_order' => 10,
                'starts_at' => $anchor->subDays(14),
                'ends_at' => $anchor->addDays(14),
            ],
            [
                'wbs_code' => 'WBS-2',
                'title' => 'Multi-Stage Finance Approvals Rollout',
                'phase' => 'initiative',
                'priority' => 'high',
                'status' => 'in_progress',
                'team_id' => $teams[1 % $teamCount]->id,
                'assignee_id' => $manager->id,
                'order_id' => $orderIds[1] ?? null,
                'progress_percent' => 58,
                'estimated_hours' => 72.0,
                'actual_hours' => 44.0,
                'budget_cents' => 310000,
                'sort_order' => 20,
                'starts_at' => $anchor->subDays(10),
                'ends_at' => $anchor->addDays(16),
            ],
            [
                'wbs_code' => 'WBS-3',
                'title' => 'Global Warehouse Gantt Allocation',
                'phase' => 'initiative',
                'priority' => 'medium',
                'status' => 'planned',
                'team_id' => $teams[2 % $teamCount]->id,
                'assignee_id' => $viewer->id,
                'order_id' => $orderIds[2] ?? null,
                'progress_percent' => 35,
                'estimated_hours' => 84.0,
                'actual_hours' => 28.0,
                'budget_cents' => 275000,
                'sort_order' => 30,
                'starts_at' => $anchor->subDays(5),
                'ends_at' => $anchor->addDays(21),
            ],
            [
                'wbs_code' => 'WBS-4',
                'title' => 'Self-Service BI & AI Copilot',
                'phase' => 'initiative',
                'priority' => 'high',
                'status' => 'in_progress',
                'team_id' => $teams[3 % $teamCount]->id,
                'assignee_id' => $admin->id,
                'order_id' => $orderIds[3] ?? null,
                'progress_percent' => 80,
                'estimated_hours' => 48.0,
                'actual_hours' => 38.0,
                'budget_cents' => 195000,
                'sort_order' => 40,
                'starts_at' => $anchor->subDays(12),
                'ends_at' => $anchor->addDays(10),
            ],
        ];

        $rootModels = [];

        foreach ($roots as $rootData) {
            $rootModels[$rootData['wbs_code']] = PlanningTask::query()->updateOrCreate(
                ['wbs_code' => $rootData['wbs_code']],
                [
                    ...$rootData,
                    'parent_id' => null,
                    'depends_on_id' => null,
                    'is_milestone' => false,
                    'notes' => 'Initiative envelope with TreeGrid child budget and hour rollups.',
                ],
            );
        }

        $workstreams = [
            ['wbs_code' => 'WBS-1.1', 'parent' => 'WBS-1', 'title' => 'Core Data Pipeline', 'phase' => 'workstream', 'priority' => 'critical', 'status' => 'in_progress', 'team_id' => $teams[0]->id, 'assignee_id' => $admin->id, 'progress_percent' => 62, 'estimated_hours' => 84.0, 'actual_hours' => 54.0, 'budget_cents' => 280000, 'sort_order' => 11, 'starts_at' => $anchor->subDays(14), 'ends_at' => $anchor->addDays(7)],
            ['wbs_code' => 'WBS-1.2', 'parent' => 'WBS-1', 'title' => 'Governance & Audit Gate', 'phase' => 'workstream', 'priority' => 'high', 'status' => 'completed', 'team_id' => $teams[1 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 100, 'estimated_hours' => 32.0, 'actual_hours' => 24.0, 'budget_cents' => 170000, 'sort_order' => 12, 'starts_at' => $anchor->subDays(10), 'ends_at' => $anchor->addDays(4)],
            ['wbs_code' => 'WBS-2.1', 'parent' => 'WBS-2', 'title' => 'Approval Routing Engine', 'phase' => 'workstream', 'priority' => 'high', 'status' => 'in_progress', 'team_id' => $teams[1 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 78, 'estimated_hours' => 42.0, 'actual_hours' => 32.0, 'budget_cents' => 185000, 'sort_order' => 21, 'starts_at' => $anchor->subDays(10), 'ends_at' => $anchor->addDays(8)],
            ['wbs_code' => 'WBS-2.2', 'parent' => 'WBS-2', 'title' => 'Executive Triage Playbook', 'phase' => 'workstream', 'priority' => 'medium', 'status' => 'in_progress', 'team_id' => $teams[0]->id, 'assignee_id' => $admin->id, 'progress_percent' => 40, 'estimated_hours' => 30.0, 'actual_hours' => 12.0, 'budget_cents' => 125000, 'sort_order' => 22, 'starts_at' => $anchor->subDays(2), 'ends_at' => $anchor->addDays(16)],
            ['wbs_code' => 'WBS-3.1', 'parent' => 'WBS-3', 'title' => 'Regional Hub Capacity', 'phase' => 'workstream', 'priority' => 'high', 'status' => 'in_progress', 'team_id' => $teams[2 % $teamCount]->id, 'assignee_id' => $viewer->id, 'progress_percent' => 45, 'estimated_hours' => 56.0, 'actual_hours' => 22.0, 'budget_cents' => 175000, 'sort_order' => 31, 'starts_at' => $anchor->subDays(5), 'ends_at' => $anchor->addDays(12)],
            ['wbs_code' => 'WBS-3.2', 'parent' => 'WBS-3', 'title' => 'Carrier EDI Cutover', 'phase' => 'workstream', 'priority' => 'medium', 'status' => 'planned', 'team_id' => $teams[2 % $teamCount]->id, 'assignee_id' => $viewer->id, 'progress_percent' => 15, 'estimated_hours' => 28.0, 'actual_hours' => 6.0, 'budget_cents' => 100000, 'sort_order' => 32, 'starts_at' => $anchor->addDays(2), 'ends_at' => $anchor->addDays(21)],
            ['wbs_code' => 'WBS-4.1', 'parent' => 'WBS-4', 'title' => 'Formula & Custom Fields', 'phase' => 'workstream', 'priority' => 'high', 'status' => 'completed', 'team_id' => $teams[3 % $teamCount]->id, 'assignee_id' => $admin->id, 'progress_percent' => 100, 'estimated_hours' => 24.0, 'actual_hours' => 20.0, 'budget_cents' => 110000, 'sort_order' => 41, 'starts_at' => $anchor->subDays(12), 'ends_at' => $anchor->subDays(1)],
            ['wbs_code' => 'WBS-4.2', 'parent' => 'WBS-4', 'title' => 'Prompt Library & Budgets', 'phase' => 'workstream', 'priority' => 'high', 'status' => 'in_progress', 'team_id' => $teams[3 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 60, 'estimated_hours' => 24.0, 'actual_hours' => 18.0, 'budget_cents' => 85000, 'sort_order' => 42, 'starts_at' => $anchor->subDays(4), 'ends_at' => $anchor->addDays(10)],
        ];

        $workstreamModels = [];

        foreach ($workstreams as $wsData) {
            $parentCode = $wsData['parent'];
            unset($wsData['parent']);

            $workstreamModels[$wsData['wbs_code']] = PlanningTask::query()->updateOrCreate(
                ['wbs_code' => $wsData['wbs_code']],
                [
                    ...$wsData,
                    'parent_id' => $rootModels[$parentCode]->id,
                    'depends_on_id' => null,
                    'order_id' => null,
                    'is_milestone' => false,
                    'notes' => "Workstream under {$parentCode}.",
                ],
            );
        }

        // 10 leaf tasks + 2 milestones = 12 leaves (24 total tasks; Team 1 intentionally exceeds 40h/week capacity).
        $leaves = [
            ['wbs_code' => 'WBS-1.1.1', 'parent' => 'WBS-1.1', 'depends_on' => null, 'title' => 'Schema Introspection & Indexing', 'phase' => 'foundation', 'priority' => 'critical', 'status' => 'completed', 'is_milestone' => false, 'team_id' => $teams[0]->id, 'assignee_id' => $admin->id, 'progress_percent' => 100, 'estimated_hours' => 24.0, 'actual_hours' => 22.0, 'budget_cents' => 90000, 'sort_order' => 111, 'starts_at' => $anchor->subDays(14), 'ends_at' => $anchor->subDays(7)],
            ['wbs_code' => 'WBS-1.1.2', 'parent' => 'WBS-1.1', 'depends_on' => 'WBS-1.1.1', 'title' => 'Query Rollup & Tree Compiler', 'phase' => 'delivery', 'priority' => 'critical', 'status' => 'in_progress', 'is_milestone' => false, 'team_id' => $teams[0]->id, 'assignee_id' => $admin->id, 'progress_percent' => 70, 'estimated_hours' => 32.0, 'actual_hours' => 24.0, 'budget_cents' => 110000, 'sort_order' => 112, 'starts_at' => $anchor->subDays(6), 'ends_at' => $anchor->addDays(1)],
            ['wbs_code' => 'WBS-1.1.3', 'parent' => 'WBS-1.1', 'depends_on' => 'WBS-1.1.2', 'title' => 'Export Streaming Connector', 'phase' => 'delivery', 'priority' => 'high', 'status' => 'planned', 'is_milestone' => false, 'team_id' => $teams[0]->id, 'assignee_id' => $manager->id, 'progress_percent' => 15, 'estimated_hours' => 28.0, 'actual_hours' => 8.0, 'budget_cents' => 80000, 'sort_order' => 113, 'starts_at' => $anchor->subDays(3), 'ends_at' => $anchor->addDays(5)],
            ['wbs_code' => 'WBS-1.2.1', 'parent' => 'WBS-1.2', 'depends_on' => null, 'title' => 'DLP Redaction Profiles', 'phase' => 'foundation', 'priority' => 'high', 'status' => 'completed', 'is_milestone' => false, 'team_id' => $teams[1 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 100, 'estimated_hours' => 24.0, 'actual_hours' => 20.0, 'budget_cents' => 120000, 'sort_order' => 121, 'starts_at' => $anchor->subDays(10), 'ends_at' => $anchor->subDays(2)],
            ['wbs_code' => 'WBS-1.2.M', 'parent' => 'WBS-1.2', 'depends_on' => 'WBS-1.2.1', 'title' => 'Security & DLP Sign-Off Milestone', 'phase' => 'milestone', 'priority' => 'critical', 'status' => 'completed', 'is_milestone' => true, 'team_id' => $teams[1 % $teamCount]->id, 'assignee_id' => $admin->id, 'progress_percent' => 100, 'estimated_hours' => 8.0, 'actual_hours' => 4.0, 'budget_cents' => 50000, 'sort_order' => 122, 'starts_at' => $anchor, 'ends_at' => $anchor],
            ['wbs_code' => 'WBS-2.1.1', 'parent' => 'WBS-2.1', 'depends_on' => null, 'title' => 'Two-Stage Maker-Checker Rules', 'phase' => 'foundation', 'priority' => 'high', 'status' => 'completed', 'is_milestone' => false, 'team_id' => $teams[1 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 100, 'estimated_hours' => 22.0, 'actual_hours' => 18.0, 'budget_cents' => 95000, 'sort_order' => 211, 'starts_at' => $anchor->subDays(10), 'ends_at' => $anchor->subDays(3)],
            ['wbs_code' => 'WBS-2.1.2', 'parent' => 'WBS-2.1', 'depends_on' => 'WBS-2.1.1', 'title' => 'SLA Escalation Scheduler', 'phase' => 'delivery', 'priority' => 'high', 'status' => 'in_progress', 'is_milestone' => false, 'team_id' => $teams[1 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 55, 'estimated_hours' => 20.0, 'actual_hours' => 14.0, 'budget_cents' => 90000, 'sort_order' => 212, 'starts_at' => $anchor->subDays(2), 'ends_at' => $anchor->addDays(8)],
            ['wbs_code' => 'WBS-2.2.1', 'parent' => 'WBS-2.2', 'depends_on' => 'WBS-2.1.2', 'title' => 'Exception Queue Overload Triage', 'phase' => 'delivery', 'priority' => 'medium', 'status' => 'in_progress', 'is_milestone' => false, 'team_id' => $teams[0]->id, 'assignee_id' => $admin->id, 'progress_percent' => 40, 'estimated_hours' => 30.0, 'actual_hours' => 12.0, 'budget_cents' => 125000, 'sort_order' => 221, 'starts_at' => $anchor->subDays(2), 'ends_at' => $anchor->addDays(6)],
            ['wbs_code' => 'WBS-3.1.1', 'parent' => 'WBS-3.1', 'depends_on' => null, 'title' => 'EMEA Hub Dock Calibration', 'phase' => 'delivery', 'priority' => 'high', 'status' => 'in_progress', 'is_milestone' => false, 'team_id' => $teams[2 % $teamCount]->id, 'assignee_id' => $viewer->id, 'progress_percent' => 60, 'estimated_hours' => 30.0, 'actual_hours' => 16.0, 'budget_cents' => 95000, 'sort_order' => 311, 'starts_at' => $anchor->subDays(5), 'ends_at' => $anchor->addDays(4)],
            ['wbs_code' => 'WBS-3.1.2', 'parent' => 'WBS-3.1', 'depends_on' => 'WBS-3.1.1', 'title' => 'APAC Slot Capacity Tuning', 'phase' => 'delivery', 'priority' => 'medium', 'status' => 'planned', 'is_milestone' => false, 'team_id' => $teams[2 % $teamCount]->id, 'assignee_id' => $viewer->id, 'progress_percent' => 20, 'estimated_hours' => 26.0, 'actual_hours' => 6.0, 'budget_cents' => 80000, 'sort_order' => 312, 'starts_at' => $anchor->addDays(4), 'ends_at' => $anchor->addDays(12)],
            ['wbs_code' => 'WBS-4.1.1', 'parent' => 'WBS-4.1', 'depends_on' => null, 'title' => 'Custom Metadata Schema Rules', 'phase' => 'foundation', 'priority' => 'high', 'status' => 'completed', 'is_milestone' => false, 'team_id' => $teams[3 % $teamCount]->id, 'assignee_id' => $admin->id, 'progress_percent' => 100, 'estimated_hours' => 24.0, 'actual_hours' => 20.0, 'budget_cents' => 110000, 'sort_order' => 411, 'starts_at' => $anchor->subDays(12), 'ends_at' => $anchor->subDays(1)],
            ['wbs_code' => 'WBS-4.2.M', 'parent' => 'WBS-4.2', 'depends_on' => 'WBS-4.1.1', 'title' => 'Enterprise AI GA Launch Milestone', 'phase' => 'milestone', 'priority' => 'critical', 'status' => 'planned', 'is_milestone' => true, 'team_id' => $teams[3 % $teamCount]->id, 'assignee_id' => $manager->id, 'progress_percent' => 60, 'estimated_hours' => 24.0, 'actual_hours' => 18.0, 'budget_cents' => 85000, 'sort_order' => 421, 'starts_at' => $anchor->addDays(7), 'ends_at' => $anchor->addDays(7)],
        ];

        $leafModels = [];

        foreach ($leaves as $idx => $leafData) {
            $parentCode = $leafData['parent'];
            $dependsOnCode = $leafData['depends_on'];
            unset($leafData['parent'], $leafData['depends_on']);

            $dependsOnId = null;

            if ($dependsOnCode !== null && isset($leafModels[$dependsOnCode])) {
                $dependsOnId = $leafModels[$dependsOnCode]->id;
            }

            $leafModels[$leafData['wbs_code']] = PlanningTask::query()->updateOrCreate(
                ['wbs_code' => $leafData['wbs_code']],
                [
                    ...$leafData,
                    'parent_id' => $workstreamModels[$parentCode]->id,
                    'depends_on_id' => $dependsOnId,
                    'order_id' => $orderIds[$idx % max(1, count($orderIds))] ?? null,
                    'notes' => $leafData['is_milestone'] ? 'Target launch milestone.' : 'Execution task.',
                ],
            );
        }
    }

    private function seedExportGovernanceRecords(User $admin, User $manager, User $viewer, CarbonImmutable $anchor): void
    {
        $pendingExportId = '01J0000000EXPA0PRV00000001';
        $approvedExportId = '01J0000000EXPA0PRV00000002';

        $audits = [
            [
                'id' => '01J0000000EXPA0D1T00000001',
                'fingerprint' => hash('sha256', 'demo-audit-01'),
                'table_class' => GovernanceOrdersTable::class,
                'table_name' => 'governance_orders',
                'tenant_scope' => null,
                'actor_id' => 'user:'.$viewer->id,
                'actor_type' => User::class,
                'actor_identifier' => $viewer->email,
                'ip_address' => '127.0.0.1',
                'user_agent_hash' => hash('sha256', 'demo-browser'),
                'format' => 'csv',
                'scope' => 'filtered',
                'mode' => 'pending_approval',
                'status' => 'pending',
                'row_count' => 120,
                'columns' => json_encode(['order_number', 'customer_name', 'customer_email', 'amount_cents', 'status'], JSON_THROW_ON_ERROR),
                'redaction_profile' => 'standard',
                'redacted_columns' => json_encode(['customer_email' => 'mask', 'customer.tax_id' => 'omit'], JSON_THROW_ON_ERROR),
                'filter_snapshot' => json_encode(['status' => 'pending'], JSON_THROW_ON_ERROR),
                'reason_code' => 'customer_support',
                'reason_note' => 'Q4 billing reconciliation export above threshold',
                'approval_status' => ExportApprovalStatus::Pending->value,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => null,
                'download_count' => 0,
                'last_downloaded_at' => null,
                'completed_at' => null,
                'created_at' => $anchor->subHours(6)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(6)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => '01J0000000EXPA0D1T00000002',
                'fingerprint' => hash('sha256', 'demo-audit-02'),
                'table_class' => GovernanceOrdersTable::class,
                'table_name' => 'governance_orders',
                'tenant_scope' => null,
                'actor_id' => 'user:'.$manager->id,
                'actor_type' => User::class,
                'actor_identifier' => $manager->email,
                'ip_address' => '127.0.0.1',
                'user_agent_hash' => hash('sha256', 'demo-browser'),
                'format' => 'xlsx',
                'scope' => 'filtered',
                'mode' => 'sync',
                'status' => 'completed',
                'row_count' => 18,
                'columns' => json_encode(['order_number', 'customer_name', 'customer_email', 'amount_cents'], JSON_THROW_ON_ERROR),
                'redaction_profile' => 'standard',
                'redacted_columns' => json_encode(['customer_email' => 'mask'], JSON_THROW_ON_ERROR),
                'filter_snapshot' => json_encode(['category' => 'software'], JSON_THROW_ON_ERROR),
                'reason_code' => 'finance_close',
                'reason_note' => 'Weekly SaaS accruals check',
                'approval_status' => ExportApprovalStatus::NotRequired->value,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => null,
                'download_count' => 2,
                'last_downloaded_at' => $anchor->subHours(17)->format('Y-m-d H:i:s'),
                'completed_at' => $anchor->subHours(18)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subHours(18)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(17)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => '01J0000000EXPA0D1T00000003',
                'fingerprint' => hash('sha256', 'demo-audit-03'),
                'table_class' => GovernanceOrdersTable::class,
                'table_name' => 'governance_orders',
                'tenant_scope' => null,
                'actor_id' => 'user:'.$admin->id,
                'actor_type' => User::class,
                'actor_identifier' => $admin->email,
                'ip_address' => '127.0.0.1',
                'user_agent_hash' => hash('sha256', 'demo-browser'),
                'format' => 'csv',
                'scope' => 'filtered',
                'mode' => 'sync',
                'status' => 'completed',
                'row_count' => 45,
                'columns' => json_encode(['order_number', 'customer_name', 'customer_email', 'customer.tax_id', 'amount_cents'], JSON_THROW_ON_ERROR),
                'redaction_profile' => 'privileged',
                'redacted_columns' => json_encode([], JSON_THROW_ON_ERROR),
                'filter_snapshot' => json_encode([], JSON_THROW_ON_ERROR),
                'reason_code' => 'compliance_audit',
                'reason_note' => 'Annual SOC2 ledger verification',
                'approval_status' => ExportApprovalStatus::Approved->value,
                'approved_by' => 'user:'.$manager->id,
                'approved_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
                'rejection_reason' => null,
                'download_count' => 1,
                'last_downloaded_at' => $anchor->subHours(23)->format('Y-m-d H:i:s'),
                'completed_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(23)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => '01J0000000EXPA0D1T00000004',
                'fingerprint' => hash('sha256', 'demo-audit-04'),
                'table_class' => GovernanceOrdersTable::class,
                'table_name' => 'governance_orders',
                'tenant_scope' => null,
                'actor_id' => 'user:'.$viewer->id,
                'actor_type' => User::class,
                'actor_identifier' => $viewer->email,
                'ip_address' => '127.0.0.1',
                'user_agent_hash' => hash('sha256', 'demo-browser'),
                'format' => 'xlsx',
                'scope' => 'selected',
                'mode' => 'sync',
                'status' => 'completed',
                'row_count' => 12,
                'columns' => json_encode(['order_number', 'customer_name', 'status', 'amount_cents'], JSON_THROW_ON_ERROR),
                'redaction_profile' => 'standard',
                'redacted_columns' => json_encode(['customer_email' => 'mask', 'customer.tax_id' => 'omit'], JSON_THROW_ON_ERROR),
                'filter_snapshot' => json_encode(['team_id' => '1'], JSON_THROW_ON_ERROR),
                'reason_code' => 'operations_review',
                'reason_note' => 'Regional hub fulfillment sample',
                'approval_status' => ExportApprovalStatus::NotRequired->value,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => null,
                'download_count' => 1,
                'last_downloaded_at' => $anchor->subDays(2)->format('Y-m-d H:i:s'),
                'completed_at' => $anchor->subDays(2)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDays(2)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subDays(2)->format('Y-m-d H:i:s'),
            ],
        ];

        foreach ($audits as $row) {
            DB::table('tabula_export_audits')->updateOrInsert(['id' => $row['id']], $row);
        }

        if (DB::table('tabula_export_approvals')->where('id', $pendingExportId)->doesntExist()) {
            $viewerRequest = Request::create('/demo/governance/export', 'POST');
            $viewerRequest->setUserResolver(static fn (): User => $viewer);

            $govTable = app(GovernanceOrdersTable::class);
            $govConfig = $govTable->resolveConfig();
            $govExport = $govTable->export();
            $evaluator = app(ExportGovernanceEvaluator::class);
            $governance = $evaluator->resolveConfig($govExport, $govTable);
            $govBuilder = TableBuilder::resolve($govTable, $govConfig, $viewerRequest);
            $visibleColumns = array_values(array_filter(
                $govBuilder->columns(),
                static fn (Column $c): bool => $c->isVisible($viewerRequest),
            ));
            $columnKeys = ['order_number', 'customer_name', 'customer_email', 'amount_cents', 'status'];
            $redactionPlan = $governance !== null
                ? $evaluator->resolveRedactionPlan($visibleColumns, $columnKeys, $governance, $viewerRequest, $govBuilder->columns())
                : null;

            $executionContext = new TableExecutionContext(
                tableClass: GovernanceOrdersTable::class,
                userId: $viewer->id,
                userClass: User::class,
                guard: null,
                routeParams: [],
                parents: [],
                locale: 'en',
                timezone: 'UTC',
                queryState: [
                    'filters' => ['status' => 'pending'],
                    'sort' => [['column' => 'ordered_at', 'direction' => 'desc']],
                    'now' => $anchor->toIso8601ZuluString(),
                    'timezone' => 'UTC',
                ],
                urlParamPrefix: 'gov_orders',
                routeNamePrefix: 'demo.governance',
                scopeChain: [],
                actorId: 'user:'.$viewer->id,
                ip: '127.0.0.1',
                tenantScope: null,
            );

            $auditContext = new ExportAuditContext(
                exportId: $pendingExportId,
                fingerprint: hash('sha256', 'demo-approval-pending-01'),
                tableClass: GovernanceOrdersTable::class,
                tableName: 'governance_orders',
                tenantScope: null,
                actorId: 'user:'.$viewer->id,
                actorType: User::class,
                actorIdentifier: $viewer->email,
                ip: '127.0.0.1',
                userAgentHash: hash('sha256', 'demo-browser'),
                format: 'csv',
                scope: 'filtered',
                mode: 'pending_approval',
                rowCount: 120,
                columns: $columnKeys,
                redactionProfile: 'standard',
                redactedColumns: ['customer_email' => 'mask', 'customer.tax_id' => 'omit'],
                activeFilters: ['status' => 'pending'],
                search: '',
                tab: null,
                reasonCode: 'customer_support',
                reasonNote: 'Q4 billing reconciliation export above threshold',
                approvalStatus: ExportApprovalStatus::Pending->value,
                auditStore: 'database',
            );

            $pendingEnvelope = [
                'execution_context' => $executionContext,
                'redaction_plan' => $redactionPlan,
                'audit_context' => $auditContext,
                'scope' => 'filtered',
                'column_keys' => $columnKeys,
                'raw_ids' => [],
                'excluded_ids' => [],
                'filename' => 'tabula-governance-orders',
                'metadata_header' => [],
                'watermark' => null,
                'password' => null,
                'sanitize_formulas' => true,
                'chunk_size' => 1000,
                'queue_connection' => null,
                'queue' => null,
                'xlsx_layout' => null,
                'formatting_rules' => [],
            ];

            $pendingPayload = [
                'table_class' => GovernanceOrdersTable::class,
                'route_name_prefix' => 'demo.governance',
                'route_scope' => '',
                'parent_scope' => '',
                'envelope' => $pendingEnvelope,
            ];

            DB::table('tabula_export_approvals')->insert([
                'id' => $pendingExportId,
                'table_name' => 'governance_orders',
                'tenant_scope' => null,
                'owner_id' => 'user:'.$viewer->id,
                'status' => ExportApprovalStatus::Pending->value,
                'row_count' => 120,
                'format' => 'csv',
                'reason_code' => 'customer_support',
                'reason_note' => 'Q4 billing reconciliation export above 25-row threshold',
                'payload' => Crypt::encryptString(serialize($pendingPayload)),
                'decided_by' => null,
                'decision_note' => null,
                'decided_at' => null,
                'expires_at' => $anchor->addDays(365)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subHours(6)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(6)->format('Y-m-d H:i:s'),
            ]);
        }

        if (DB::table('tabula_export_approvals')->where('id', $approvedExportId)->doesntExist()) {
            $approvedPayload = [
                'table_class' => GovernanceOrdersTable::class,
                'route_name_prefix' => 'demo.governance',
                'route_scope' => '',
                'parent_scope' => '',
                'envelope' => [],
            ];

            DB::table('tabula_export_approvals')->insert([
                'id' => $approvedExportId,
                'table_name' => 'governance_orders',
                'tenant_scope' => null,
                'owner_id' => 'user:'.$admin->id,
                'status' => ExportApprovalStatus::Approved->value,
                'row_count' => 45,
                'format' => 'csv',
                'reason_code' => 'compliance_audit',
                'reason_note' => 'Annual SOC2 ledger verification',
                'payload' => Crypt::encryptString(serialize($approvedPayload)),
                'decided_by' => 'user:'.$manager->id,
                'decision_note' => 'Verified SOC2 audit ticket ID and privileged scope.',
                'decided_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
                'expires_at' => $anchor->addDays(365)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDay()->subHour()->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
            ]);
        }

        $quotaEvents = [
            [
                'id' => '01J0000000EXPQ00TA00000001',
                'table_name' => 'governance_orders',
                'actor_id' => 'user:'.$manager->id,
                'tenant_scope' => null,
                'row_count' => 18,
                'status' => 'committed',
                'expires_at' => $anchor->addDays(45)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subHours(18)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(18)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => '01J0000000EXPQ00TA00000002',
                'table_name' => 'governance_orders',
                'actor_id' => 'user:'.$admin->id,
                'tenant_scope' => null,
                'row_count' => 45,
                'status' => 'committed',
                'expires_at' => $anchor->addDays(45)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
            ],
        ];

        foreach ($quotaEvents as $event) {
            DB::table('tabula_export_quota_events')->updateOrInsert(['id' => $event['id']], $event);
        }
    }

    private function seedMultiStageApprovals(User $admin, User $manager, User $viewer, CarbonImmutable $anchor): void
    {
        $pendingOrders = Order::query()
            ->where('status', OrderStatus::Pending)
            ->orderBy('order_number')
            ->limit(4)
            ->get();

        $completedOrder = Order::query()
            ->where('status', OrderStatus::Completed)
            ->orderBy('order_number')
            ->first();

        $cancelledOrder = Order::query()
            ->where('status', OrderStatus::Cancelled)
            ->orderBy('order_number')
            ->first();

        if ($pendingOrders->count() < 4 || ! $completedOrder instanceof Order || ! $cancelledOrder instanceof Order) {
            return;
        }

        $requests = [
            // 2 pending stage 1 (manager_review) submitted by viewer (one overdue SLA)
            [
                'id' => '01J0000000APPRREQ000000001',
                'subject_id' => (string) $pendingOrders[0]->id,
                'status' => 'pending',
                'current_stage_key' => 'manager_review',
                'maker' => $viewer,
                'note' => 'Customer requested multi-year discount review.',
                'submitted_at' => $anchor->subHours(30),
                'stage_started_at' => $anchor->subHours(30),
                'stage_due_at' => $anchor->subHours(6),
                'completed_at' => null,
                'steps' => [],
            ],
            [
                'id' => '01J0000000APPRREQ000000002',
                'subject_id' => (string) $pendingOrders[1]->id,
                'status' => 'pending',
                'current_stage_key' => 'manager_review',
                'maker' => $viewer,
                'note' => 'Strategic bundle exception awaiting regional manager.',
                'submitted_at' => $anchor->subHours(4),
                'stage_started_at' => $anchor->subHours(4),
                'stage_due_at' => $anchor->addDays(30),
                'completed_at' => null,
                'steps' => [],
            ],
            // 2 pending stage 2 (finance_director) submitted by manager (with stage 1 approved by admin)
            [
                'id' => '01J0000000APPRREQ000000003',
                'subject_id' => (string) $pendingOrders[2]->id,
                'status' => 'pending',
                'current_stage_key' => 'finance_director',
                'maker' => $manager,
                'note' => 'Enterprise PO terms extended to Net-60.',
                'submitted_at' => $anchor->subHours(20),
                'stage_started_at' => $anchor->subHours(10),
                'stage_due_at' => $anchor->addDays(30),
                'completed_at' => null,
                'steps' => [
                    [
                        'id' => '01J0000000APPRSTP000000001',
                        'stage_key' => 'manager_review',
                        'stage_label' => 'Manager Review',
                        'decision' => 'approve',
                        'actor' => $admin,
                        'comment' => 'Commercial terms verified at Stage 1.',
                        'decided_at' => $anchor->subHours(10),
                    ],
                ],
            ],
            [
                'id' => '01J0000000APPRREQ000000004',
                'subject_id' => (string) $pendingOrders[3]->id,
                'status' => 'pending',
                'current_stage_key' => 'finance_director',
                'maker' => $manager,
                'note' => 'Volume tier override for Q4 renewal.',
                'submitted_at' => $anchor->subHours(12),
                'stage_started_at' => $anchor->subHours(5),
                'stage_due_at' => $anchor->addDays(30),
                'completed_at' => null,
                'steps' => [
                    [
                        'id' => '01J0000000APPRSTP000000002',
                        'stage_key' => 'manager_review',
                        'stage_label' => 'Manager Review',
                        'decision' => 'approve',
                        'actor' => $admin,
                        'comment' => 'Margin floor intact; escalated to Finance Director.',
                        'decided_at' => $anchor->subHours(5),
                    ],
                ],
            ],
            // 1 approved completed order (both stages passed)
            [
                'id' => '01J0000000APPRREQ000000005',
                'subject_id' => (string) $completedOrder->id,
                'status' => 'approved',
                'current_stage_key' => null,
                'maker' => $viewer,
                'note' => 'Approved Q4 software license commitment.',
                'submitted_at' => $anchor->subDays(3),
                'stage_started_at' => $anchor->subDays(2),
                'stage_due_at' => null,
                'completed_at' => $anchor->subDays(2),
                'steps' => [
                    [
                        'id' => '01J0000000APPRSTP000000003',
                        'stage_key' => 'manager_review',
                        'stage_label' => 'Manager Review',
                        'decision' => 'approve',
                        'actor' => $manager,
                        'comment' => 'Approved regional quota match.',
                        'decided_at' => $anchor->subDays(3)->addHours(4),
                    ],
                    [
                        'id' => '01J0000000APPRSTP000000004',
                        'stage_key' => 'finance_director',
                        'stage_label' => 'Finance Director',
                        'decision' => 'approve',
                        'actor' => $admin,
                        'comment' => 'Final finance sign-off granted.',
                        'decided_at' => $anchor->subDays(2),
                    ],
                ],
            ],
            // 1 rejected cancelled order
            [
                'id' => '01J0000000APPRREQ000000006',
                'subject_id' => (string) $cancelledOrder->id,
                'status' => 'rejected',
                'current_stage_key' => null,
                'maker' => $viewer,
                'note' => 'Requested 45% exception discount without VP sponsor.',
                'submitted_at' => $anchor->subDays(4),
                'stage_started_at' => $anchor->subDays(4),
                'stage_due_at' => null,
                'completed_at' => $anchor->subDays(4)->addHours(3),
                'steps' => [
                    [
                        'id' => '01J0000000APPRSTP000000005',
                        'stage_key' => 'manager_review',
                        'stage_label' => 'Manager Review',
                        'decision' => 'reject',
                        'actor' => $manager,
                        'comment' => 'Discount exceeds policy threshold without executive sponsor.',
                        'decided_at' => $anchor->subDays(4)->addHours(3),
                    ],
                ],
            ],
        ];

        foreach ($requests as $req) {
            /** @var User $maker */
            $maker = $req['maker'];
            /** @var CarbonImmutable $submittedAt */
            $submittedAt = $req['submitted_at'];
            /** @var CarbonImmutable $stageStartedAt */
            $stageStartedAt = $req['stage_started_at'];
            /** @var CarbonImmutable|null $stageDueAt */
            $stageDueAt = $req['stage_due_at'];
            /** @var CarbonImmutable|null $completedAt */
            $completedAt = $req['completed_at'];

            DB::table('tabula_approval_requests')->updateOrInsert(
                ['id' => $req['id']],
                [
                    'id' => $req['id'],
                    'chain_key' => 'order_discount_approval',
                    'subject_type' => Order::class,
                    'subject_id' => $req['subject_id'],
                    'tenant_scope' => '__global__',
                    'status' => $req['status'],
                    'submission_attempt' => 1,
                    'current_stage_key' => $req['current_stage_key'],
                    'stage_attempt' => 1,
                    'quorum_current' => 0,
                    'quorum_required' => 1,
                    'maker_type' => User::class,
                    'maker_id' => (string) $maker->id,
                    'submitted_by_type' => User::class,
                    'submitted_by_id' => (string) $maker->id,
                    'submitted_by_label' => $maker->name,
                    'submitted_at' => $submittedAt->format('Y-m-d H:i:s'),
                    'submission_note' => $req['note'],
                    'stage_started_at' => $stageStartedAt->format('Y-m-d H:i:s'),
                    'stage_due_at' => $stageDueAt?->format('Y-m-d H:i:s'),
                    'completed_at' => $completedAt?->format('Y-m-d H:i:s'),
                    'version' => 1,
                    'meta' => json_encode(['source' => 'demo_seeder'], JSON_THROW_ON_ERROR),
                    'created_at' => $submittedAt->format('Y-m-d H:i:s'),
                    'updated_at' => ($completedAt ?? $submittedAt)->format('Y-m-d H:i:s'),
                ],
            );

            foreach ($req['steps'] as $step) {
                /** @var User $actor */
                $actor = $step['actor'];
                /** @var CarbonImmutable $decidedAt */
                $decidedAt = $step['decided_at'];

                DB::table('tabula_approval_steps')->updateOrInsert(
                    ['id' => $step['id']],
                    [
                        'id' => $step['id'],
                        'approval_request_id' => $req['id'],
                        'submission_attempt' => 1,
                        'stage_key' => $step['stage_key'],
                        'stage_label' => $step['stage_label'],
                        'stage_attempt' => 1,
                        'decision' => $step['decision'],
                        'actor_type' => User::class,
                        'actor_id' => (string) $actor->id,
                        'actor_label' => $actor->name,
                        'is_break_glass' => false,
                        'comment' => $step['comment'],
                        'ip_address' => '127.0.0.1',
                        'decided_at' => $decidedAt->format('Y-m-d H:i:s'),
                        'created_at' => $decidedAt->format('Y-m-d H:i:s'),
                        'updated_at' => $decidedAt->format('Y-m-d H:i:s'),
                    ],
                );
            }
        }
    }

    private function seedSchedulesAndAlerts(User $admin, CarbonImmutable $anchor): void
    {
        $daily = new ScheduleCadence(ScheduleCadencePreset::Daily, hour: 8, minute: 0);
        $weekdays = new ScheduleCadence(ScheduleCadencePreset::Weekdays, hour: 9, minute: 30);

        $schedules = [
            [
                'id' => '01J0000000SCHEDEXP00000001',
                'table_name' => AutomationOrdersTable::TABLE_NAME,
                'table_class' => AutomationOrdersTable::class,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'tenant_scope' => null,
                'saved_view_id' => null,
                'schema_version' => 1,
                'name' => 'Daily Ops Ledger CSV',
                'format' => 'csv',
                'columns' => json_encode(['order_number', 'customer_name', 'status', 'amount_cents', 'ordered_at'], JSON_THROW_ON_ERROR),
                'state' => json_encode(['filters' => ['status' => OrderStatus::Processing->value]], JSON_THROW_ON_ERROR),
                'execution_meta' => json_encode(['timezone' => 'UTC', 'locale' => 'en'], JSON_THROW_ON_ERROR),
                'cadence_preset' => $daily->preset->value,
                'cadence_config' => json_encode($daily->toArray(), JSON_THROW_ON_ERROR),
                'cron_expression' => $daily->toCronExpression(),
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => json_encode(['ops-digest@tabula.test'], JSON_THROW_ON_ERROR),
                'is_enabled' => true,
                'status' => 'active',
                'consecutive_failures' => 0,
                'last_run_at' => $anchor->subHours(10)->format('Y-m-d H:i:s'),
                'last_status' => 'completed',
                'next_run_at' => $daily->computeNextRunAt($anchor)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDays(5)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(10)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => '01J0000000SCHEDEXP00000002',
                'table_name' => AutomationOrdersTable::TABLE_NAME,
                'table_class' => AutomationOrdersTable::class,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'tenant_scope' => null,
                'saved_view_id' => null,
                'schema_version' => 1,
                'name' => 'Weekday VIP & Formula Workbook',
                'format' => 'xlsx',
                'columns' => json_encode(['order_number', 'customer_name', 'category', 'status', 'amount_cents', 'ordered_at'], JSON_THROW_ON_ERROR),
                'state' => json_encode(['sort' => ['amount_cents' => 'desc']], JSON_THROW_ON_ERROR),
                'execution_meta' => json_encode(['timezone' => 'UTC', 'locale' => 'en'], JSON_THROW_ON_ERROR),
                'cadence_preset' => $weekdays->preset->value,
                'cadence_config' => json_encode($weekdays->toArray(), JSON_THROW_ON_ERROR),
                'cron_expression' => $weekdays->toCronExpression(),
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => json_encode(['finance-team@tabula.test'], JSON_THROW_ON_ERROR),
                'is_enabled' => true,
                'status' => 'active',
                'consecutive_failures' => 0,
                'last_run_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
                'last_status' => 'completed',
                'next_run_at' => $weekdays->computeNextRunAt($anchor)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDays(3)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subDay()->format('Y-m-d H:i:s'),
            ],
        ];

        foreach ($schedules as $sched) {
            DB::table('tabula_scheduled_exports')->updateOrInsert(['id' => $sched['id']], $sched);
        }

        $hourly = new ScheduleCadence(ScheduleCadencePreset::Hourly, hour: null, minute: 15);

        $alerts = [
            [
                'id' => '01J0000000TBLALERT00000001',
                'table_name' => AutomationOrdersTable::TABLE_NAME,
                'table_class' => AutomationOrdersTable::class,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'tenant_scope' => null,
                'saved_view_id' => null,
                'schema_version' => 1,
                'name' => 'High Active Order Backlog Alert',
                'state' => json_encode(['filters' => ['status' => OrderStatus::Pending->value]], JSON_THROW_ON_ERROR),
                'execution_meta' => json_encode(['timezone' => 'UTC', 'locale' => 'en'], JSON_THROW_ON_ERROR),
                'metric_key' => 'row_count',
                'operator' => AlertOperator::Gte->value,
                'threshold' => 50,
                'only_on_state_change' => true,
                'notify_on_recovery' => true,
                'cooldown_minutes' => 60,
                'cadence_preset' => $hourly->preset->value,
                'cadence_config' => json_encode($hourly->toArray(), JSON_THROW_ON_ERROR),
                'cron_expression' => $hourly->toCronExpression(),
                'timezone' => 'UTC',
                'channel' => 'mail',
                'recipients' => json_encode(['ops-alerts@tabula.test'], JSON_THROW_ON_ERROR),
                'is_enabled' => true,
                'status' => 'active',
                'is_in_alert_state' => true,
                'last_value' => 62,
                'consecutive_failures' => 0,
                'last_evaluated_at' => $anchor->subHours(1)->format('Y-m-d H:i:s'),
                'last_triggered_at' => $anchor->subHours(2)->format('Y-m-d H:i:s'),
                'next_run_at' => $hourly->computeNextRunAt($anchor)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDays(4)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(1)->format('Y-m-d H:i:s'),
            ],
            [
                'id' => '01J0000000TBLALERT00000002',
                'table_name' => AutomationOrdersTable::TABLE_NAME,
                'table_class' => AutomationOrdersTable::class,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'tenant_scope' => null,
                'saved_view_id' => null,
                'schema_version' => 1,
                'name' => 'Revenue Volume Spike Watch',
                'state' => json_encode([], JSON_THROW_ON_ERROR),
                'execution_meta' => json_encode(['timezone' => 'UTC', 'locale' => 'en'], JSON_THROW_ON_ERROR),
                'metric_key' => 'sum:amount_cents',
                'operator' => AlertOperator::Gt->value,
                'threshold' => 10000000,
                'only_on_state_change' => true,
                'notify_on_recovery' => false,
                'cooldown_minutes' => 120,
                'cadence_preset' => $daily->preset->value,
                'cadence_config' => json_encode($daily->toArray(), JSON_THROW_ON_ERROR),
                'cron_expression' => $daily->toCronExpression(),
                'timezone' => 'UTC',
                'channel' => 'notification',
                'recipients' => json_encode(['finance-alerts@tabula.test'], JSON_THROW_ON_ERROR),
                'is_enabled' => true,
                'status' => 'active',
                'is_in_alert_state' => false,
                'last_value' => 7850000,
                'consecutive_failures' => 0,
                'last_evaluated_at' => $anchor->subHours(4)->format('Y-m-d H:i:s'),
                'last_triggered_at' => null,
                'next_run_at' => $daily->computeNextRunAt($anchor)->format('Y-m-d H:i:s'),
                'created_at' => $anchor->subDays(4)->format('Y-m-d H:i:s'),
                'updated_at' => $anchor->subHours(4)->format('Y-m-d H:i:s'),
            ],
        ];

        foreach ($alerts as $alert) {
            DB::table('tabula_table_alerts')->updateOrInsert(['id' => $alert['id']], $alert);
        }

        $runs = [
            ['id' => '01J0000000ALERTRUN00000001', 'alert_id' => '01J0000000TBLALERT00000001', 'table_name' => AutomationOrdersTable::TABLE_NAME, 'tenant_scope' => null, 'outcome' => 'ok', 'value' => 48, 'previous_value' => 45, 'error' => null, 'evaluated_at' => $anchor->subHours(3)->format('Y-m-d H:i:s')],
            ['id' => '01J0000000ALERTRUN00000002', 'alert_id' => '01J0000000TBLALERT00000001', 'table_name' => AutomationOrdersTable::TABLE_NAME, 'tenant_scope' => null, 'outcome' => 'triggered', 'value' => 61, 'previous_value' => 48, 'error' => null, 'evaluated_at' => $anchor->subHours(2)->format('Y-m-d H:i:s')],
            ['id' => '01J0000000ALERTRUN00000003', 'alert_id' => '01J0000000TBLALERT00000001', 'table_name' => AutomationOrdersTable::TABLE_NAME, 'tenant_scope' => null, 'outcome' => 'ok', 'value' => 62, 'previous_value' => 61, 'error' => null, 'evaluated_at' => $anchor->subHour()->format('Y-m-d H:i:s')],
            ['id' => '01J0000000ALERTRUN00000004', 'alert_id' => '01J0000000TBLALERT00000002', 'table_name' => AutomationOrdersTable::TABLE_NAME, 'tenant_scope' => null, 'outcome' => 'ok', 'value' => 7850000, 'previous_value' => 7640000, 'error' => null, 'evaluated_at' => $anchor->subHours(4)->format('Y-m-d H:i:s')],
        ];

        foreach ($runs as $run) {
            DB::table('tabula_alert_runs')->updateOrInsert(['id' => $run['id']], $run);
        }
    }

    private function seedCustomFieldsAndFormulas(User $admin, CarbonImmutable $anchor): void
    {
        $ts = $anchor->subDays(2)->format('Y-m-d H:i:s');

        $customFields = [
            [
                'id' => '01J0000000CFIELD0000000001',
                'table_name' => DynamicSchemaOrdersTable::TABLE_NAME,
                'tenant_scope' => null,
                'key' => 'po_reference',
                'label' => 'PO Reference',
                'type' => 'text',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->po_reference',
                'sortable' => true,
                'searchable' => true,
                'filterable' => true,
                'editable' => true,
                'exportable' => true,
                'importable' => false,
                'hidden_by_default' => false,
                'required' => false,
                'default_value' => json_encode(null),
                'validation_rules' => json_encode(['nullable', 'string', 'max:64']),
                'options' => json_encode([]),
                'settings' => json_encode([]),
                'position' => 1,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
            [
                'id' => '01J0000000CFIELD0000000002',
                'table_name' => DynamicSchemaOrdersTable::TABLE_NAME,
                'tenant_scope' => null,
                'key' => 'risk_tier',
                'label' => 'Risk Tier',
                'type' => 'select',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->risk_tier',
                'sortable' => true,
                'searchable' => false,
                'filterable' => true,
                'editable' => true,
                'exportable' => true,
                'importable' => false,
                'hidden_by_default' => false,
                'required' => false,
                'default_value' => json_encode('low'),
                'validation_rules' => json_encode(['nullable', 'in:low,medium,high']),
                'options' => json_encode([
                    ['value' => 'low', 'label' => 'Low Risk', 'tone' => 'success'],
                    ['value' => 'medium', 'label' => 'Medium Risk', 'tone' => 'warning'],
                    ['value' => 'high', 'label' => 'High Risk', 'tone' => 'danger'],
                ], JSON_THROW_ON_ERROR),
                'settings' => json_encode([]),
                'position' => 2,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
            [
                'id' => '01J0000000CFIELD0000000003',
                'table_name' => DynamicSchemaOrdersTable::TABLE_NAME,
                'tenant_scope' => null,
                'key' => 'vip_priority',
                'label' => 'VIP Priority',
                'type' => 'boolean',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->vip_priority',
                'sortable' => true,
                'searchable' => false,
                'filterable' => true,
                'editable' => true,
                'exportable' => true,
                'importable' => false,
                'hidden_by_default' => false,
                'required' => false,
                'default_value' => json_encode(false),
                'validation_rules' => json_encode(['boolean']),
                'options' => json_encode([]),
                'settings' => json_encode([]),
                'position' => 3,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
        ];

        foreach ($customFields as $cf) {
            DB::table('tabula_custom_fields')->updateOrInsert(['id' => $cf['id']], $cf);
        }

        $formulas = [
            [
                'id' => '01J0000000FRMCOL0000000001',
                'table_name' => DynamicSchemaOrdersTable::TABLE_NAME,
                'tenant_scope' => null,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'is_shared' => true,
                'key' => 'avg_item_value',
                'label' => 'Avg Unit Value',
                'expression' => 'ROUND((amount_cents / 100) / MAX(items_count, 1), 2)',
                'format' => 'currency',
                'format_options' => json_encode(['currency' => 'USD', 'decimals' => 2, 'in_cents' => false], JSON_THROW_ON_ERROR),
                'sql_sortable' => true,
                'position' => 1,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
            [
                'id' => '01J0000000FRMCOL0000000002',
                'table_name' => DynamicSchemaOrdersTable::TABLE_NAME,
                'tenant_scope' => null,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'is_shared' => true,
                'key' => 'priority_score',
                'label' => 'Priority Score',
                'expression' => 'ROUND((amount_cents / 1000) + (items_count * 5), 1)',
                'format' => 'number',
                'format_options' => json_encode(['decimals' => 1, 'suffix' => ' pts'], JSON_THROW_ON_ERROR),
                'sql_sortable' => true,
                'position' => 2,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
            [
                'id' => '01J0000000FRMCOL0000000003',
                'table_name' => 'ai_assistant_showcase',
                'tenant_scope' => null,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'is_shared' => true,
                'key' => 'unit_ticket_usd',
                'label' => 'Unit Ticket',
                'expression' => 'ROUND((amount_cents / 100) / MAX(items_count, 1), 2)',
                'format' => 'currency',
                'format_options' => json_encode(['currency' => 'USD', 'decimals' => 2, 'in_cents' => false], JSON_THROW_ON_ERROR),
                'sql_sortable' => true,
                'position' => 1,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
            [
                'id' => '01J0000000FRMCOL0000000004',
                'table_name' => 'ai_assistant_showcase',
                'tenant_scope' => null,
                'owner_type' => User::class,
                'owner_id' => (string) $admin->id,
                'is_shared' => true,
                'key' => 'margin_estimate',
                'label' => 'Est. Margin (28%)',
                'expression' => 'ROUND((amount_cents * 0.28) / 100, 2)',
                'format' => 'currency',
                'format_options' => json_encode(['currency' => 'USD', 'decimals' => 2, 'in_cents' => false], JSON_THROW_ON_ERROR),
                'sql_sortable' => true,
                'position' => 2,
                'is_active' => true,
                'created_at' => $ts,
                'updated_at' => $ts,
            ],
        ];

        foreach ($formulas as $formula) {
            DB::table('tabula_formula_columns')->updateOrInsert(['id' => $formula['id']], $formula);
        }
    }

    private function seedAiPromptLibrary(User $admin, CarbonImmutable $anchor): void
    {
        $ts = $anchor->subDay()->format('Y-m-d H:i:s');

        $t1 = AiPromptTemplate::make('high_risk_pending', 'Pending Backlog Above Floor')
            ->description('Find pending orders exceeding a dollar floor')
            ->category('Operations')
            ->target('query')
            ->template('Show {status} orders in {category} over ${min_amount} sorted by amount descending')
            ->parameters([
                AiPromptParameter::enum('status', 'Status', OrderStatus::values())->default(OrderStatus::Pending->value),
                AiPromptParameter::enum('category', 'Category', ['all', 'electronics', 'software', 'furniture', 'services'])->default('electronics'),
                AiPromptParameter::number('min_amount', 'Minimum USD')->default(500)->min(50),
            ])
            ->pinned();

        $t2 = AiPromptTemplate::make('currency_mix_summary', 'Currency Mix Executive Summary')
            ->description('Summarize revenue distribution across USD and EUR')
            ->category('Finance')
            ->target('summarize')
            ->template('Summarize {currency} order performance and flag outliers')
            ->parameters([
                AiPromptParameter::enum('currency', 'Currency', ['USD', 'EUR', 'GBP'])->default('USD'),
            ])
            ->pinned();

        $t3 = AiPromptTemplate::make('recent_cancellations', 'Cancellation Audit Window')
            ->description('Inspect recently cancelled orders within N days')
            ->category('Governance')
            ->target('query')
            ->template('Show cancelled orders from the last {days} days sorted newest first')
            ->parameters([
                AiPromptParameter::number('days', 'Lookback Days')->default(30)->min(1)->max(365),
            ]);

        $t4 = AiPromptTemplate::make('team_volume_leaderboard', 'Team Volume Leaderboard')
            ->description('Group revenue by customer segment and status')
            ->category('Executive')
            ->target('summarize')
            ->template('Group {status} orders by team and highlight the top {limit} segments')
            ->parameters([
                AiPromptParameter::enum('status', 'Status', OrderStatus::values())->default(OrderStatus::Completed->value),
                AiPromptParameter::number('limit', 'Top N')->default(5)->min(1)->max(20),
            ]);

        $rows = [
            [
                'id' => '01J0000000A1PRMPT000000001',
                'dto' => $t1->toTemplateData(),
            ],
            [
                'id' => '01J0000000A1PRMPT000000002',
                'dto' => $t2->toTemplateData(),
            ],
            [
                'id' => '01J0000000A1PRMPT000000003',
                'dto' => $t3->toTemplateData(),
            ],
            [
                'id' => '01J0000000A1PRMPT000000004',
                'dto' => $t4->toTemplateData(),
            ],
        ];

        foreach ($rows as $row) {
            $dto = $row['dto'];

            DB::table('tabula_ai_prompt_templates')->updateOrInsert(
                ['id' => $row['id']],
                [
                    'id' => $row['id'],
                    'table_name' => 'ai_assistant_showcase',
                    'owner_type' => User::class,
                    'owner_id' => (string) $admin->id,
                    'owner_name' => $admin->name,
                    'tenant_scope' => null,
                    'scope' => 'team',
                    'target' => $dto->target,
                    'title' => $dto->title,
                    'description' => $dto->description,
                    'category' => $dto->category,
                    'merge_mode' => 'merge',
                    'template' => $dto->template,
                    'parameters' => json_encode($dto->parameters, JSON_THROW_ON_ERROR),
                    'is_pinned' => $dto->isPinned,
                    'visible_to_roles' => null,
                    'shared_with_users' => null,
                    'shared_with_teams' => null,
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ],
            );
        }
    }

    private function seedAiTokenUsage(User $admin): void
    {
        if (! Schema::hasTable('tabula_ai_token_usage')) {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        $tenantId = 'team:'.$admin->team_id;
        $actorId = 'user:'.$admin->id;

        $config = AiTokenBudgetConfig::make(true)
            ->userDaily(250_000)
            ->userMonthly(2_000_000)
            ->tenantDaily(1_000_000)
            ->tenantMonthly(10_000_000)
            ->warningThreshold(80)
            ->store('database')
            ->missingTenantBehavior('skip')
            ->weighted(1.0, 1.0, 1.0, 0.25);

        /** @var AiTokenBudgetEnforcer $enforcer */
        $enforcer = app(AiTokenBudgetEnforcer::class);
        $windows = $enforcer->buildWindows($config, $actorId, $tenantId, $now);

        $usagePresets = [
            'user_daily' => ['id' => '01J0000000A1B0DGET00000001', 'billable' => 14250, 'prompt' => 9800, 'completion' => 4450, 'requests' => 9],
            'user_monthly' => ['id' => '01J0000000A1B0DGET00000002', 'billable' => 86400, 'prompt' => 59200, 'completion' => 27200, 'requests' => 52],
            'tenant_daily' => ['id' => '01J0000000A1B0DGET00000003', 'billable' => 38900, 'prompt' => 26400, 'completion' => 12500, 'requests' => 24],
            'tenant_monthly' => ['id' => '01J0000000A1B0DGET00000004', 'billable' => 245000, 'prompt' => 168000, 'completion' => 77000, 'requests' => 148],
        ];

        $timestamp = $now->format('Y-m-d H:i:s');

        foreach ($windows as $window) {
            $preset = $usagePresets[$window->scope->value] ?? null;

            if ($preset === null) {
                continue;
            }

            $isTenant = $window->scope->isTenantScope();

            DB::table('tabula_ai_token_usage')
                ->where('scope_type', $window->scope->subjectType())
                ->where('subject_key', $window->subjectKey)
                ->where('window_type', $window->scope->windowType())
                ->where('window_key', $window->windowKey)
                ->where('id', '!=', $preset['id'])
                ->delete();

            DB::table('tabula_ai_token_usage')->updateOrInsert(
                ['id' => $preset['id']],
                [
                    'id' => $preset['id'],
                    'scope_type' => $window->scope->subjectType(),
                    'subject_key' => $window->subjectKey,
                    'tenant_id' => $tenantId,
                    'actor_id' => $isTenant ? null : $actorId,
                    'window_type' => $window->scope->windowType(),
                    'window_key' => $window->windowKey,
                    'window_resets_at' => $window->resetAt->format('Y-m-d H:i:s'),
                    'billable_tokens' => $preset['billable'],
                    'reserved_tokens' => 0,
                    'prompt_tokens' => $preset['prompt'],
                    'completion_tokens' => $preset['completion'],
                    'total_tokens' => $preset['billable'],
                    'thought_tokens' => 0,
                    'cached_tokens' => 1200,
                    'request_count' => $preset['requests'],
                    'active_reservations' => json_encode([], JSON_THROW_ON_ERROR),
                    'threshold_notified_percent' => null,
                    'threshold_notified_at' => null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ],
            );
        }
    }
}
