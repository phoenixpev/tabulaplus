<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\Aggregate;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;
use Tabula\Tree\TreeRollup;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\TreeGridView;

final class CoexistEngineer extends Model
{
    protected $table = 'coexist_engineers';

    protected $guarded = [];

    public $timestamps = false;
}

final class CoexistTask extends Model
{
    protected $table = 'coexist_tasks';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    public function engineer(): BelongsTo
    {
        return $this->belongsTo(CoexistEngineer::class, 'engineer_id');
    }
}

final class CoexistTaskPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user = null, ?CoexistTask $task = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user = null, ?CoexistTask $task = null): bool
    {
        return $user !== null && ($user->role ?? null) === 'planner';
    }
}

final class CoexistTaskTable extends AbstractTable
{
    public function query(): Builder
    {
        return CoexistTask::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(CoexistTaskPolicy::class)
            ->publicEmbed(true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title')->sortable()->unindexedOk(),
            DateColumn::make('starts_at'),
            DateColumn::make('ends_at'),
            NumberColumn::make('effort_hours'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TreeGridView::make()
                ->default()
                ->lazy()
                ->parentColumn('parent_id')
                ->orderColumn('sort_order')
                ->reparentable(true)
                ->rollups([
                    'effort_hours' => TreeRollup::make(Aggregate::Sum)->selfAndDescendants(),
                ])
                ->allowUndo(true),
            GanttView::make()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->titleColumn('title')
                ->effortColumn('effort_hours', 'h')
                ->resourceRelation('engineer', labelColumn: 'name', keyColumn: 'id')
                ->onReschedule(static function (
                    CoexistTask $task,
                    CarbonImmutable $start,
                    ?CarbonImmutable $end,
                ): ComponentInteractionResult {
                    $prev = [
                        'id' => $task->id,
                        'starts_at' => $task->starts_at?->utc()->toDateTimeString(),
                        'ends_at' => $task->ends_at?->utc()->toDateTimeString(),
                        'effort_hours' => $task->effort_hours,
                    ];

                    $task->starts_at = $start->utc();
                    $task->ends_at = ($end ?? $start)->utc();
                    $task->effort_hours += 4;
                    $task->save();

                    return ComponentInteractionResult::updated($task)
                        ->message('Schedule updated.')
                        ->undoable('Undo reschedule', 30, 'restore_schedule', $prev);
                })
                ->undo('restore_schedule', static function (array $payload, Request $request, ActionContext $context): ComponentInteractionResult {
                    /** @var CoexistTask $task */
                    $task = CoexistTask::query()->findOrFail($payload['id']);
                    $task->starts_at = $payload['starts_at'];
                    $task->ends_at = $payload['ends_at'];
                    $task->effort_hours = $payload['effort_hours'];
                    $task->save();

                    return ComponentInteractionResult::updated($task)->message('Schedule restored.');
                })
                ->onResize(static function (
                    CoexistTask $task,
                    CarbonImmutable $start,
                    CarbonImmutable $end,
                ): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = $end->utc();
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->onReassign(static function (
                    CoexistTask $task,
                    string $resourceKey,
                ): ComponentInteractionResult {
                    $task->engineer_id = $resourceKey === '' ? null : (int) $resourceKey;
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                }),
        ];
    }
}

final class TreeAndGanttCoexistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SchemaColumnCache::clear();

        Schema::dropIfExists('coexist_tasks');
        Schema::dropIfExists('coexist_engineers');

        Schema::create('coexist_engineers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('coexist_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->foreignId('engineer_id')->nullable()->constrained('coexist_engineers')->nullOnDelete();
            $table->string('title');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->integer('effort_hours')->default(0);
            $table->integer('sort_order')->default(0);
        });
    }

    public function test_tree_and_gantt_coexist_across_mutations_undo_embeds_doctor_and_translations(): void
    {
        $ada = CoexistEngineer::create(['name' => 'Ada']);
        $parent = CoexistTask::create([
            'parent_id' => null,
            'engineer_id' => $ada->id,
            'title' => 'Parent Epic',
            'starts_at' => '2026-06-01 00:00:00',
            'ends_at' => '2026-06-10 00:00:00',
            'effort_hours' => 10,
            'sort_order' => 1,
        ]);
        $secondRoot = CoexistTask::create([
            'parent_id' => null,
            'engineer_id' => $ada->id,
            'title' => 'Second Epic',
            'starts_at' => '2026-06-02 00:00:00',
            'ends_at' => '2026-06-05 00:00:00',
            'effort_hours' => 5,
            'sort_order' => 2,
        ]);
        $child = CoexistTask::create([
            'parent_id' => $parent->id,
            'engineer_id' => $ada->id,
            'title' => 'Child Task',
            'starts_at' => '2026-06-03 00:00:00',
            'ends_at' => '2026-06-04 00:00:00',
            'effort_hours' => 6,
            'sort_order' => 1,
        ]);

        Route::table('/coexist-tasks', CoexistTaskTable::class)->name('coexist.tasks');

        $planner = new GenericUser(['id' => 1, 'name' => 'Planner', 'role' => 'planner']);

        // 1. Both lang groups exist cleanly after merge.
        $this->assertNotSame('tabula::tabula.tree.expand_row', trans('tabula::tabula.tree.expand_row'));
        $this->assertNotSame('tabula::tabula.gantt.unassigned', trans('tabula::tabula.gantt.unassigned'));

        // 2. DoctorCommand recognizes both tabula:view-tree and tabula:view-gantt in --strict mode.
        $this->artisan('tabula:doctor', ['--strict' => true])->assertExitCode(0);

        // 3. Gantt view fetch + reschedule mutation returns meta.gantt AND ancestor affected_rows rollup update.
        $ganttList = $this->actingAs($planner)
            ->getJson('/coexist-tasks?mode=gantt&date_start=2026-06-01&date_end=2026-06-30')
            ->assertOk();

        $byTitle = [];

        foreach ($ganttList->json('data') as $row) {
            $byTitle[$row['cells']['title']] = $row;
        }

        $parentKey = (string) $byTitle['Parent Epic']['_key'];
        $secondRootKey = (string) $byTitle['Second Epic']['_key'];
        $childKey = (string) $byTitle['Child Task']['_key'];

        $reschedule = $this->actingAs($planner)->postJson('/coexist-tasks/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $childKey,
            'payload' => [
                'start_date' => '2026-06-06',
                'end_date' => '2026-06-08',
            ],
        ])->assertOk();

        $reschedule->assertJsonPath('ok', true)
            ->assertJsonPath('row._key', $childKey)
            ->assertJsonPath('row.meta.gantt.resource_key', (string) $ada->id)
            ->assertJsonPath('row.meta.gantt.resource_label', 'Ada')
            ->assertJsonPath('row.meta.gantt.effort', 10)
            ->assertJsonPath('row.meta.gantt.can_reschedule', true)
            ->assertJsonPath('affected_rows.0._key', $parentKey)
            ->assertJsonPath('affected_rows.0._tree.rollups.effort_hours.value', 20);

        $this->assertSame('2026-06-06', $child->fresh()->starts_at?->toDateString());
        $this->assertSame('2026-06-08', $child->fresh()->ends_at?->toDateString());

        // 4. Gantt undo via POST /action returns meta.gantt (not overridden by TreeGridView branch).
        $ganttUndoToken = (string) $reschedule->json('undo.token');
        $this->assertNotSame('', $ganttUndoToken);

        $ganttUndo = $this->actingAs($planner)->postJson('/coexist-tasks/action', [
            'scope' => 'undo',
            'token' => $ganttUndoToken,
        ])->assertOk();

        $ganttUndo->assertJsonPath('ok', true)
            ->assertJsonPath('row._key', $childKey)
            ->assertJsonPath('row.meta.gantt.resource_key', (string) $ada->id)
            ->assertJsonPath('row.meta.gantt.resource_label', 'Ada')
            ->assertJsonPath('row.meta.gantt.effort', 6)
            ->assertJsonPath('row.meta.gantt.can_reschedule', true);

        $this->assertSame('2026-06-03', $child->fresh()->starts_at?->toDateString());
        $this->assertSame('2026-06-04', $child->fresh()->ends_at?->toDateString());

        // 5. Tree reparent + tree:reparent undo returns _tree metadata on the same coexistence table.
        $reparent = $this->actingAs($planner)->postJson('/coexist-tasks/set', [
            'operation' => 'reparent_row',
            'row_key' => $childKey,
            'target_parent_key' => $secondRootKey,
            'position' => 'inside',
        ])->assertOk();

        $reparent->assertJsonPath('ok', true)
            ->assertJsonPath('row._tree.parent_key', $secondRootKey);

        $treeUndoToken = (string) $reparent->json('undo.token');
        $this->assertNotSame('', $treeUndoToken);

        $treeUndo = $this->actingAs($planner)->postJson('/coexist-tasks/action', [
            'scope' => 'undo',
            'token' => $treeUndoToken,
        ])->assertOk();

        $treeUndo->assertJsonPath('ok', true)
            ->assertJsonPath('row._tree.parent_key', $parentKey);
        $this->assertSame($parent->id, $child->fresh()->parent_id);

        // 6. Read-only embed strips BOTH tree and gantt capabilities on schema & rows.
        $ganttEmbedUrl = CoexistTaskTable::signedEmbedUrl(params: [
            'mode' => 'gantt',
            'date_start' => '2026-06-01',
            'date_end' => '2026-06-30',
        ]);
        $ganttEmbed = $this->getJson($ganttEmbedUrl)->assertOk();
        $modesByKey = array_column($ganttEmbed->json('schema.view_modes'), null, 'key');
        $this->assertFalse($modesByKey['tree']['props']['can_reparent']);
        $this->assertFalse($modesByKey['gantt']['props']['can_reschedule']);
        $this->assertFalse($modesByKey['gantt']['props']['can_resize']);
        $this->assertFalse($modesByKey['gantt']['props']['can_reassign']);
        $this->assertFalse($ganttEmbed->json('data.0.meta.gantt.can_reschedule'));
        $this->assertFalse($ganttEmbed->json('data.0.meta.gantt.can_resize'));
        $this->assertFalse($ganttEmbed->json('data.0.meta.gantt.can_reassign'));

        $treeEmbedUrl = CoexistTaskTable::signedEmbedUrl(params: [
            'mode' => 'tree',
        ]);
        $treeEmbed = $this->getJson($treeEmbedUrl)->assertOk();
        $this->assertFalse($treeEmbed->json('data.0._tree.can_reparent'));
    }
}
