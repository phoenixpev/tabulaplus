<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PlanningTask;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class DemoPlanningShowcaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_planning_page_renders_tree_gantt_and_table_modes_with_nav(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Planning.vue'));

        $this->get('/demo/planning')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Planning', shouldExist: $shouldExist)
                ->has('demoNav', 23)
                ->where('demoNav.20', [
                    'key' => 'planning',
                    'label' => 'TreeGrid & Gantt',
                    'href' => '/demo/planning',
                    'milestone' => 'PLAN',
                    'description' => 'Hierarchical TreeGrid Rollups & Interactive Resource Gantt Planning',
                    'status' => 'live',
                    'active' => true,
                ])
                ->where('planningWbsTable.schema.name', 'planning_wbs')
                ->where('planningWbsTable.schema.inertia_prop', 'planningWbsTable')
                ->has('planningWbsTable.schema.view_modes', 3)
                ->has('planningWbsTable.data', 4),
            );
    }

    public function test_feat05_tree_grid_lazy_children_rollups_and_reparenting(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $treeData = $this->getJson('/demo/planning/data?mode=tree')
            ->assertOk();

        $rootWbs1 = collect($treeData->json('data'))->firstWhere('cells.wbs_code', 'WBS-1');
        $this->assertIsArray($rootWbs1);
        $rootKey = (string) $rootWbs1['_key'];

        // Lazy children endpoint returns workstreams under WBS-1 without lazy loading queries
        $childrenRes = $this->getJson('/demo/planning/tree/'.urlencode($rootKey).'/children')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $wsCodes = array_map(
            static fn (array $row): mixed => $row['cells']['wbs_code'],
            $childrenRes->json('data'),
        );
        $this->assertEqualsCanonicalizing(['WBS-1.1', 'WBS-1.2'], $wsCodes);

        // Fetch leaf task under WBS-1.1 and target parent WBS-2.1
        $ws11Key = (string) collect($childrenRes->json('data'))->firstWhere('cells.wbs_code', 'WBS-1.1')['_key'];
        $ws11Children = $this->getJson('/demo/planning/tree/'.urlencode($ws11Key).'/children')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $leafKey = (string) collect($ws11Children->json('data'))->firstWhere('cells.wbs_code', 'WBS-1.1.3')['_key'];

        $rootWbs2 = collect($treeData->json('data'))->firstWhere('cells.wbs_code', 'WBS-2');
        $wbs2Children = $this->getJson('/demo/planning/tree/'.urlencode((string) $rootWbs2['_key']).'/children')
            ->assertOk();
        $ws21Key = (string) collect($wbs2Children->json('data'))->firstWhere('cells.wbs_code', 'WBS-2.1')['_key'];

        // Viewer cannot reparent row
        $this->actingAs($viewer)
            ->postJson('/demo/planning/set', [
                'operation' => 'reparent_row',
                'row_key' => $leafKey,
                'target_parent_key' => $ws21Key,
                'position' => 'inside',
            ])
            ->assertForbidden();

        // Manager reparents WBS-1.1.3 under WBS-2.1
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'reparent_row',
                'row_key' => $leafKey,
                'target_parent_key' => $ws21Key,
                'position' => 'inside',
            ])
            ->assertOk();

        $movedTask = PlanningTask::query()->where('wbs_code', 'WBS-1.1.3')->firstOrFail();
        $targetWs21 = PlanningTask::query()->where('wbs_code', 'WBS-2.1')->firstOrFail();
        $this->assertSame($targetWs21->id, $movedTask->parent_id);
    }

    public function test_feat07_gantt_view_dependencies_capacity_reschedule_resize_and_reassign(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $ganttRes = $this->getJson('/demo/planning/data?mode=gantt&per_page=25')
            ->assertOk();
        $this->assertGreaterThanOrEqual(15, (int) $ganttRes->json('meta.total'));

        $rows = collect($ganttRes->json('data'));
        $milestone = $rows->firstWhere('cells.wbs_code', 'WBS-4.2.M');
        $this->assertIsArray($milestone);
        $this->assertTrue((bool) ($milestone['meta']['gantt']['is_milestone'] ?? false));

        $targetRow = $rows->firstWhere('cells.wbs_code', 'WBS-2.1.2');
        $this->assertIsArray($targetRow);
        $this->assertNotEmpty($targetRow['meta']['gantt']['depends_on'] ?? []);

        $targetKey = (string) $targetRow['_key'];
        $task = PlanningTask::query()->where('wbs_code', 'WBS-2.1.2')->firstOrFail();
        $newStart = CarbonImmutable::parse('2026-12-08 09:00:00 UTC')->toIso8601ZuluString();
        $newEnd = CarbonImmutable::parse('2026-12-12 18:00:00 UTC')->toIso8601ZuluString();

        // Viewer forbidden from Gantt reschedule
        $this->actingAs($viewer)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'reschedule',
                'payload' => [
                    'start_date' => $newStart,
                    'end_date' => $newEnd,
                ],
            ])
            ->assertForbidden();

        // Manager reschedules
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'reschedule',
                'payload' => [
                    'start_date' => $newStart,
                    'end_date' => $newEnd,
                ],
            ])
            ->assertOk();

        $this->assertSame('2026-12-08', $task->fresh()?->starts_at->format('Y-m-d'));
        $this->assertSame('2026-12-12', $task->fresh()?->ends_at->format('Y-m-d'));

        // Manager resizes end edge
        $extendedEnd = CarbonImmutable::parse('2026-12-15 18:00:00 UTC')->toIso8601ZuluString();
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'resize',
                'payload' => [
                    'start_date' => $newStart,
                    'end_date' => $extendedEnd,
                    'edge' => 'end',
                ],
            ])
            ->assertOk();

        $this->assertSame('2026-12-15', $task->fresh()?->ends_at->format('Y-m-d'));

        // Manager reassigns to another team
        $otherTeam = Team::query()->where('id', '!=', $task->team_id)->orderBy('id')->firstOrFail();
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'reassign',
                'payload' => [
                    'resource' => (string) $otherTeam->id,
                ],
            ])
            ->assertOk();

        $this->assertSame($otherTeam->id, $task->fresh()?->team_id);
    }

    public function test_feat05_tree_grid_cycle_prevention_invalid_targets_search_filter_rollups_and_reparent_undo(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $treeData = $this->getJson('/demo/planning/data?mode=tree')->assertOk();
        $rootWbs1 = collect($treeData->json('data'))->firstWhere('cells.wbs_code', 'WBS-1');
        $this->assertIsArray($rootWbs1);
        $rootKey = (string) $rootWbs1['_key'];

        // Parent rollups appear on root initiative
        $this->assertArrayHasKey('rollups', $rootWbs1['_tree']);
        $this->assertArrayHasKey('budget_cents', $rootWbs1['_tree']['rollups']);

        // Search & filter in tree mode run without N+1 lazy loading violations
        $this->getJson('/demo/planning/data?mode=tree&search=Milestone')
            ->assertOk()
            ->assertJsonFragment(['wbs_code' => 'WBS-1.2.M']);

        $this->getJson('/demo/planning/data?mode=tree&'.http_build_query(['filters' => ['status' => 'completed']]))
            ->assertOk();

        // Fetch workstream WBS-1.1 and leaf WBS-1.1.3
        $childrenRes = $this->getJson('/demo/planning/tree/'.urlencode($rootKey).'/children')->assertOk();
        $ws11Key = (string) collect($childrenRes->json('data'))->firstWhere('cells.wbs_code', 'WBS-1.1')['_key'];
        $ws11Children = $this->getJson('/demo/planning/tree/'.urlencode($ws11Key).'/children')->assertOk();
        $leafKey = (string) collect($ws11Children->json('data'))->firstWhere('cells.wbs_code', 'WBS-1.1.3')['_key'];

        // Cycle prevention: reparenting WBS-1 into itself or into its own child WBS-1.1 returns 422 tree_cycle_detected
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'reparent_row',
                'row_key' => $rootKey,
                'target_parent_key' => $rootKey,
                'position' => 'inside',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_cycle_detected');

        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'reparent_row',
                'row_key' => $rootKey,
                'target_parent_key' => $ws11Key,
                'position' => 'inside',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'tree_cycle_detected');

        // Tampered target parent key fails authorization cleanly
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'reparent_row',
                'row_key' => $leafKey,
                'target_parent_key' => 'tb1_tampered_key',
                'position' => 'inside',
            ])
            ->assertForbidden();

        // Reparent WBS-1.1.3 under WBS-2, verify undo token restores WBS-1.1, and Viewer cannot execute Manager's undo
        $rootWbs2Key = (string) collect($treeData->json('data'))->firstWhere('cells.wbs_code', 'WBS-2')['_key'];
        $reparentRes = $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'reparent_row',
                'row_key' => $leafKey,
                'target_parent_key' => $rootWbs2Key,
                'position' => 'inside',
            ])
            ->assertOk();

        $undoToken = (string) ($reparentRes->json('undo.token') ?? '');
        $this->assertNotSame('', $undoToken);

        $ws11 = PlanningTask::query()->where('wbs_code', 'WBS-1.1')->firstOrFail();
        $wbs2 = PlanningTask::query()->where('wbs_code', 'WBS-2')->firstOrFail();
        $this->assertSame($wbs2->id, PlanningTask::query()->where('wbs_code', 'WBS-1.1.3')->value('parent_id'));

        $this->actingAs($viewer)
            ->postJson('/demo/planning/action', [
                'scope' => 'undo',
                'token' => $undoToken,
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson('/demo/planning/action', [
                'scope' => 'undo',
                'token' => $undoToken,
            ])
            ->assertOk();

        $this->assertSame($ws11->id, PlanningTask::query()->where('wbs_code', 'WBS-1.1.3')->value('parent_id'));
    }

    public function test_feat07_gantt_rejects_inverted_dates_invalid_edge_unknown_resource_and_supports_zoom_and_table_mode(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $ganttRes = $this->getJson('/demo/planning/data?mode=gantt&per_page=25')->assertOk();
        $targetRow = collect($ganttRes->json('data'))->firstWhere('cells.wbs_code', 'WBS-2.1.2');
        $this->assertIsArray($targetRow);
        $targetKey = (string) $targetRow['_key'];

        // Inverted dates (end < start) fail 422 on reschedule and resize
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'reschedule',
                'payload' => [
                    'start_date' => '2026-12-20T00:00:00Z',
                    'end_date' => '2026-12-10T00:00:00Z',
                ],
            ])
            ->assertStatus(422);

        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'resize',
                'payload' => [
                    'start_date' => '2026-12-10T00:00:00Z',
                    'end_date' => '2026-12-15T00:00:00Z',
                    'edge' => 'middle',
                ],
            ])
            ->assertStatus(422);

        // Unknown / non-existent resource team ID should be rejected with 422 instead of throwing SQL FK 500
        DB::statement('PRAGMA foreign_keys = ON');
        $this->actingAs($manager)
            ->postJson('/demo/planning/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'row_key' => $targetKey,
                'action' => 'reassign',
                'payload' => [
                    'resource' => '999999',
                ],
            ])
            ->assertStatus(422);

        // Allowed zoom windows & flat table mode sorting execute without N+1 errors
        foreach (['day', 'week', 'month', 'quarter'] as $period) {
            $this->getJson('/demo/planning/data?mode=gantt&per_page=25&date_period='.$period)
                ->assertOk();
        }

        $this->getJson('/demo/planning/data?mode=table&sort=budget_cents&direction=desc')
            ->assertOk()
            ->assertJsonPath('meta.total', 24);
    }
}
