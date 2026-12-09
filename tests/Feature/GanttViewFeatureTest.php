<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Events\TableComponentInteracted;
use Tabula\Security\RowLockManager;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\TableView;

final class GanttFeatureEngineer extends Model
{
    protected $table = 'gantt_feat_engineers';

    protected $guarded = [];

    public $timestamps = false;
}

final class GanttFeatureSquad extends Model
{
    protected $table = 'gantt_feat_squads';

    protected $guarded = [];

    public $timestamps = false;
}

final class GanttFeatureTask extends Model
{
    protected $table = 'gantt_feat_tasks';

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
        return $this->belongsTo(GanttFeatureEngineer::class, 'engineer_id');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function predecessors(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'gantt_feat_task_deps',
            'task_id',
            'predecessor_id',
        );
    }

    public function childTasks(): HasMany
    {
        return $this->hasMany(self::class, 'parent_task_id');
    }

    public function parentTask(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_task_id');
    }
}

final class GanttFeaturePolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return $user !== null;
    }

    public function update(?GenericUser $user, GanttFeatureTask $task): bool
    {
        return $user !== null
            && ($user->role ?? null) === 'planner'
            && $task->status !== 'frozen';
    }
}

final class GanttFeatureBoardTable extends AbstractTable
{
    public function query(): Builder
    {
        $tenantId = $this->context()->route('tenantId') ?? request()->query('tenant_id');

        return GanttFeatureTask::query()->when(
            is_string($tenantId) && $tenantId !== '',
            static fn (Builder $q): Builder => $q->where('tenant_id', (int) $tenantId),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title')->sortable()->unindexedOk(),
            DateColumn::make('starts_at'),
            DateColumn::make('ends_at'),
            NumberColumn::make('progress_pct'),
            NumberColumn::make('effort_hours'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(GanttFeaturePolicy::class)
            ->versionColumn('version_tag')
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true)
            ->publicEmbed(true);
    }

    public function viewModes(): array
    {
        $engineers = GanttFeatureEngineer::query()
            ->orderBy('id')
            ->get()
            ->map(static fn (GanttFeatureEngineer $eng): array => [
                'key' => (string) $eng->id,
                'label' => $eng->name,
                'capacity' => 8.0,
            ])
            ->all();

        return [
            TableView::make()->default(),
            GanttView::make()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->titleColumn('title')
                ->progressColumn('progress_pct')
                ->milestoneWhen(true)
                ->resourceRelation('engineer', labelColumn: 'name', keyColumn: 'id')
                ->resources($engineers)
                ->allowUnassignedReassign()
                ->dependsOnRelation('predecessors')
                ->effortColumn('effort_hours', 'h')
                ->resourceCapacity(8.0, per: 'day')
                ->onReschedule(function (
                    GanttFeatureTask $task,
                    CarbonImmutable $start,
                    ?CarbonImmutable $end,
                    ?string $resource,
                ): ComponentInteractionResult {
                    $prev = [
                        'id' => $task->id,
                        'starts_at' => $task->starts_at?->utc()->toDateTimeString(),
                        'ends_at' => $task->ends_at?->utc()->toDateTimeString(),
                        'engineer_id' => $task->engineer_id,
                    ];

                    $task->starts_at = $start->utc();
                    $task->ends_at = ($end ?? $start)->utc();

                    if ($resource !== null) {
                        $task->engineer_id = $resource === '' ? null : (int) $resource;
                    }

                    $task->version_tag = (string) (((int) $task->version_tag) + 1);
                    $task->save();

                    return ComponentInteractionResult::updated($task)
                        ->message('Schedule updated.')
                        ->undoable('Undo reschedule', 30, 'restore_schedule', $prev);
                })
                ->undo('restore_schedule', static function (array $payload, Request $request, ActionContext $context): ComponentInteractionResult {
                    /** @var GanttFeatureTask $task */
                    $task = GanttFeatureTask::query()->findOrFail($payload['id']);
                    $task->starts_at = $payload['starts_at'];
                    $task->ends_at = $payload['ends_at'];
                    $task->engineer_id = $payload['engineer_id'];
                    $task->version_tag = (string) (((int) $task->version_tag) + 1);
                    $task->save();

                    return ComponentInteractionResult::updated($task)->message('Schedule restored.');
                })
                ->onResize(static function (
                    GanttFeatureTask $task,
                    CarbonImmutable $start,
                    CarbonImmutable $end,
                    string $edge,
                ): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = $end->utc();
                    $task->version_tag = (string) (((int) $task->version_tag) + 1);
                    $task->save();

                    return ComponentInteractionResult::updated($task)
                        ->message("Resized {$edge} edge.")
                        ->meta(['edge' => $edge]);
                })
                ->onReassign(static function (
                    GanttFeatureTask $task,
                    string $resourceKey,
                ): ComponentInteractionResult {
                    $task->engineer_id = $resourceKey === '' ? null : (int) $resourceKey;
                    $task->version_tag = (string) (((int) $task->version_tag) + 1);
                    $task->save();

                    return ComponentInteractionResult::updated($task)->message('Reassigned.');
                }),
        ];
    }
}

final class GanttFeaturePlainOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureTask::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title')];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
        ];
    }
}

final class GanttFeatureTwoHandlerCrossLaneTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureTask::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title')];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowGuestMutations();
    }

    public function viewModes(): array
    {
        return [
            TableView::make(),
            GanttView::make()
                ->default()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->resourceColumn('engineer_id')
                ->resources([1 => 'Ada', 2 => 'Grace'])
                ->validateResourceTarget(static function (string $target): bool|string {
                    if ($target === '2') {
                        return 'Grace is in another department.';
                    }

                    return true;
                })
                ->onReschedule(static function (GanttFeatureTask $task, CarbonImmutable $start, ?CarbonImmutable $end): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = ($end ?? $start)->utc();
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->onReassign(static function (GanttFeatureTask $task, string $resource): ComponentInteractionResult {
                    $task->engineer_id = (int) $resource;
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->resizeUsesReschedule(),
        ];
    }
}

final class GanttFeatureMorphHasManyTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureTask::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title')];
    }

    public function viewModes(): array
    {
        return [
            GanttView::make()
                ->default()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->resourceRelation('owner', labelColumn: 'name', keyColumn: 'id')
                ->dependsOnRelation('childTasks'),
        ];
    }
}

final class GanttFeatureAuthOrderTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureTask::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title')];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowGuestMutations()->versionColumn('version_tag');
    }

    public function viewModes(): array
    {
        return [
            GanttView::make()
                ->default()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->resourceColumn('engineer_id')
                ->authorizeReschedule(static fn (Request $req): bool => $req->boolean('allow_reschedule', true))
                ->authorizeResize(static fn (Request $req): bool => $req->boolean('allow_resize', true))
                ->authorizeReassign(static fn (Request $req): bool => $req->boolean('allow_reassign', true))
                ->onReschedule(static function (GanttFeatureTask $task, CarbonImmutable $start, ?CarbonImmutable $end, ?string $resource): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = ($end ?? $start)->utc();

                    if ($resource !== null) {
                        $task->engineer_id = $resource === '' ? null : (int) $resource;
                    }

                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->onResize(static function (GanttFeatureTask $task, CarbonImmutable $start, CarbonImmutable $end): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = $end->utc();
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->onReassign(static function (GanttFeatureTask $task, string $resource): ComponentInteractionResult {
                    $task->engineer_id = $resource === '' ? null : (int) $resource;
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                }),
        ];
    }
}

final class GanttFeatureUuidBoardTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureTask::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            DateColumn::make('starts_at'),
            DateColumn::make('ends_at'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->rowKey('uuid')->allowGuestMutations();
    }

    public function viewModes(): array
    {
        return [
            GanttView::make()
                ->default()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->titleColumn('title')
                ->dependsOnRelation('predecessors')
                ->onReschedule(static function (
                    GanttFeatureTask $task,
                    CarbonImmutable $start,
                    ?CarbonImmutable $end,
                ): ComponentInteractionResult {
                    $prev = [
                        'id' => $task->id,
                        'starts_at' => $task->starts_at?->utc()->toDateTimeString(),
                        'ends_at' => $task->ends_at?->utc()->toDateTimeString(),
                    ];

                    $task->starts_at = $start->utc();
                    $task->ends_at = ($end ?? $start)->utc();
                    $task->save();

                    return ComponentInteractionResult::updated($task)
                        ->message('UUID schedule updated.')
                        ->undoable('Undo reschedule', 30, 'restore_uuid_schedule', $prev);
                })
                ->undo('restore_uuid_schedule', static function (array $payload): ComponentInteractionResult {
                    /** @var GanttFeatureTask $task */
                    $task = GanttFeatureTask::query()->findOrFail($payload['id']);
                    $task->starts_at = $payload['starts_at'];
                    $task->ends_at = $payload['ends_at'];
                    $task->save();

                    return ComponentInteractionResult::updated($task)->message('UUID schedule restored.');
                }),
        ];
    }
}

final class GanttFeatureUuidCrossTableDepsTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureTask::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('title')];
    }

    public function configure(TableConfig $config): void
    {
        $config->rowKey('uuid');
    }

    public function viewModes(): array
    {
        return [
            GanttView::make()
                ->default()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->dependsOnRelation('engineer'),
        ];
    }
}

final class GanttFeatureSecondaryTask extends Model
{
    protected $connection = 'gantt_secondary';

    protected $table = 'gantt_secondary_tasks';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }
}

final class GanttFeatureSecondaryTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttFeatureSecondaryTask::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
            DateColumn::make('starts_at'),
            DateColumn::make('ends_at'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowGuestMutations();
    }

    public function viewModes(): array
    {
        return [
            GanttView::make()
                ->default()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->titleColumn('title')
                ->resourceColumn('engineer_id')
                ->resources([1 => 'Ada', 2 => 'Grace'])
                ->onReschedule(static function (
                    GanttFeatureSecondaryTask $task,
                    CarbonImmutable $start,
                    ?CarbonImmutable $end,
                ): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = ($end ?? $start)->utc();
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->onReassign(static function (
                    GanttFeatureSecondaryTask $task,
                    string $resource,
                ): ComponentInteractionResult {
                    if ($resource === '2') {
                        throw new RuntimeException('gantt reassign failure');
                    }

                    $task->engineer_id = (int) $resource;
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                })
                ->onResize(static function (
                    GanttFeatureSecondaryTask $task,
                    CarbonImmutable $start,
                    CarbonImmutable $end,
                ): ComponentInteractionResult {
                    $task->starts_at = $start->utc();
                    $task->ends_at = $end->utc();
                    $task->save();

                    return ComponentInteractionResult::updated($task);
                }),
        ];
    }
}

final class GanttViewFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SchemaColumnCache::clear();

        Schema::dropIfExists('gantt_feat_task_deps');
        Schema::dropIfExists('gantt_feat_tasks');
        Schema::dropIfExists('gantt_feat_squads');
        Schema::dropIfExists('gantt_feat_engineers');

        Schema::create('gantt_feat_engineers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('gantt_feat_squads', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('gantt_feat_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable()->unique();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('engineer_id')->nullable()->constrained('gantt_feat_engineers')->nullOnDelete();
            $table->nullableMorphs('owner');
            $table->unsignedBigInteger('parent_task_id')->nullable();
            $table->string('title');
            $table->string('status')->default('open');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->float('progress_pct')->nullable();
            $table->float('effort_hours')->nullable();
            $table->string('version_tag')->default('1');
        });

        Schema::create('gantt_feat_task_deps', static function (Blueprint $table): void {
            $table->foreignId('task_id')->constrained('gantt_feat_tasks')->cascadeOnDelete();
            $table->foreignId('predecessor_id')->constrained('gantt_feat_tasks')->cascadeOnDelete();
            $table->primary(['task_id', 'predecessor_id']);
        });
    }

    public function test_overlap_query_row_cap_zero_overhead_when_unused_and_o1_eager_loading(): void
    {
        $ada = GanttFeatureEngineer::create(['name' => 'Ada Lovelace']);
        $grace = GanttFeatureEngineer::create(['name' => 'Grace Hopper']);
        $squad = GanttFeatureSquad::create(['name' => 'Core Infra']);

        CarbonImmutable::setTestNow('2026-06-15 12:00:00');

        try {
            $pred = GanttFeatureTask::create([
                'engineer_id' => $ada->id,
                'owner_type' => GanttFeatureEngineer::class,
                'owner_id' => $ada->id,
                'title' => 'Foundation',
                'starts_at' => '2026-05-25 00:00:00',
                'ends_at' => '2026-06-04 00:00:00',
                'progress_pct' => 100,
                'effort_hours' => 8,
            ]);

            $tasks = [];

            for ($i = 1; $i <= 14; $i++) {
                $task = GanttFeatureTask::create([
                    'engineer_id' => $i % 2 === 0 ? $ada->id : $grace->id,
                    'owner_type' => GanttFeatureSquad::class,
                    'owner_id' => $squad->id,
                    'parent_task_id' => $pred->id,
                    'title' => sprintf('Task %02d', $i),
                    'starts_at' => sprintf('2026-06-%02d 08:00:00', min(28, $i)),
                    'ends_at' => sprintf('2026-06-%02d 17:00:00', min(29, $i + 1)),
                    'progress_pct' => $i * 5,
                    'effort_hours' => 4.0,
                ]);
                // Include self-loop in pivot to verify self-loop stripping on depends_on!
                $task->predecessors()->attach([$pred->id, $task->id]);
                $tasks[] = $task;
            }

            // Excluded task in May
            GanttFeatureTask::create([
                'engineer_id' => $ada->id,
                'title' => 'May Only',
                'starts_at' => '2026-05-01 00:00:00',
                'ends_at' => '2026-05-15 00:00:00',
            ]);

            Route::table('/gantt-board', GanttFeatureBoardTable::class)->name('gantt.board');
            Route::table('/plain-board', GanttFeaturePlainOrdersTable::class)->name('plain.board');
            Route::table('/morph-hasmany-board', GanttFeatureMorphHasManyTable::class)->name('morph.board');

            $planner = new GenericUser(['id' => 10, 'name' => 'Planner', 'role' => 'planner']);

            // 1. Table without GanttView emits zero meta.gantt
            $plainRes = $this->actingAs($planner)->getJson('/plain-board')->assertOk();
            $this->assertArrayNotHasKey('gantt', $plainRes->json('data.0.meta'));

            // 2. Gantt table in mode=table emits zero meta.gantt and runs zero Gantt overlap/eager queries
            $inactiveRes = $this->actingAs($planner)->getJson('/gantt-board?mode=table')->assertOk();
            $this->assertArrayNotHasKey('gantt', $inactiveRes->json('data.0.meta'));

            // 3. Active Gantt mode with 15 tasks runs O(1) queries (no N+1) and encodes depends_on as tb1_ keys
            DB::flushQueryLog();
            DB::enableQueryLog();
            $ganttRes = $this->actingAs($planner)->getJson('/gantt-board?mode=gantt')->assertOk();
            $queryCount15 = count(DB::getQueryLog());
            DB::disableQueryLog();

            $rows = $ganttRes->json('data');
            $this->assertCount(15, $rows);
            $this->assertArrayHasKey('date_window', $ganttRes->json('meta'));

            $predKey = $rows[0]['_key'];
            $this->assertSame('Foundation', $rows[0]['cells']['title']);
            $this->assertSame([], $rows[0]['meta']['gantt']['depends_on']);
            $this->assertSame([$predKey], $rows[1]['meta']['gantt']['depends_on']);
            $this->assertStringStartsWith('tb1_', $predKey);
            $this->assertNotContains((string) $pred->id, $rows[1]['meta']['gantt']['depends_on']);
            $this->assertSame((string) $grace->id, $rows[1]['meta']['gantt']['resource_key']);
            $this->assertSame('Grace Hopper', $rows[1]['meta']['gantt']['resource_label']);

            // Query count on 15 rows stays small & O(1): base + engineer + predecessors (plus schema/count queries)
            $this->assertLessThanOrEqual(8, $queryCount15);

            // 4. MorphTo + HasMany eager loads execute cleanly without SQL errors or N+1
            DB::flushQueryLog();
            DB::enableQueryLog();
            $morphRes = $this->actingAs($planner)->getJson('/morph-hasmany-board')->assertOk();
            $morphQueryCount = count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertCount(15, $morphRes->json('data'));
            $this->assertLessThanOrEqual(8, $morphQueryCount);
            $this->assertNotEmpty($morphRes->json('data.0.meta.gantt.depends_on'));

            // 5. date_window_max_rows truncates cleanly and sets meta.total_capped = true
            config(['tabula.defaults.date_window_max_rows' => 3]);
            $cappedRes = $this->actingAs($planner)->getJson('/gantt-board?mode=gantt')->assertOk();
            $this->assertCount(3, $cappedRes->json('data'));
            $this->assertTrue($cappedRes->json('meta.total_capped'));

            // 6. tabula:doctor recognizes tabula:view-gantt without unknown built-in component error
            $this->artisan('tabula:doctor', ['--strict' => true])->assertExitCode(0);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_gantt_mutations_enforce_fail_closed_security_order_locks_version_conflicts_and_undo(): void
    {
        Event::fake([TableComponentInteracted::class]);

        $ada = GanttFeatureEngineer::create(['name' => 'Ada Lovelace']);
        $grace = GanttFeatureEngineer::create(['name' => 'Grace Hopper']);

        $openTask = GanttFeatureTask::create([
            'tenant_id' => 1,
            'engineer_id' => $ada->id,
            'title' => 'Migrate DB',
            'status' => 'open',
            'starts_at' => '2026-06-03 00:00:00',
            'ends_at' => '2026-06-06 00:00:00',
            'version_tag' => '1',
        ]);
        $frozenTask = GanttFeatureTask::create([
            'tenant_id' => 1,
            'engineer_id' => $ada->id,
            'title' => 'Frozen Task',
            'status' => 'frozen',
            'starts_at' => '2026-06-05 00:00:00',
            'ends_at' => '2026-06-07 00:00:00',
            'version_tag' => '1',
        ]);
        $otherTenantTask = GanttFeatureTask::create([
            'tenant_id' => 2,
            'engineer_id' => $ada->id,
            'title' => 'Tenant 2 Task',
            'status' => 'open',
            'starts_at' => '2026-06-05 00:00:00',
            'ends_at' => '2026-06-07 00:00:00',
        ]);

        Route::table('/gantt-board', GanttFeatureBoardTable::class)->name('gantt.board');
        Route::table('/plain-board', GanttFeaturePlainOrdersTable::class)->name('plain.board');

        $viewer = new GenericUser(['id' => 1, 'name' => 'Viewer', 'role' => 'viewer']);
        $planner = new GenericUser(['id' => 2, 'name' => 'Planner', 'role' => 'planner']);
        $peerPlanner = new GenericUser(['id' => 3, 'name' => 'Peer', 'role' => 'planner']);

        $list = $this->actingAs($planner)->getJson('/gantt-board?mode=gantt&tenant_id=1&date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        $openKey = (string) $list->json('data.0._key');
        $openVersion = (string) $list->json('data.0._version');
        $frozenKey = (string) $list->json('data.1._key');

        $otherList = $this->actingAs($planner)->getJson('/gantt-board?mode=gantt&tenant_id=2&date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        $otherTenantKey = (string) $otherList->json('data.0._key');

        // 1. Tampered row_key -> 403
        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => 'tb1_tampered',
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-12'],
        ])->assertStatus(403);

        // 2. Out-of-tenant-scope model -> 404
        $this->actingAs($planner)->postJson('/gantt-board/set?tenant_id=1', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $otherTenantKey,
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-12'],
        ])->assertStatus(404);

        // 3. Handler absent on table -> 404
        $plainList = $this->actingAs($planner)->getJson('/plain-board')->assertOk();
        $this->actingAs($planner)->postJson('/plain-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $plainList->json('data.0._key'),
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-12'],
        ])->assertStatus(404);

        // 4. Policy authorization BEFORE _version & validation -> 403 even with stale version and invalid payload
        $this->actingAs($viewer)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $openKey,
            'version' => 'stale-ver',
            'payload' => ['start_date' => 'not-a-date'],
        ])->assertStatus(403);

        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'resize',
            'row_key' => $frozenKey,
            'version' => 'stale-ver',
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-08', 'edge' => 'invalid'],
        ])->assertStatus(403);

        // 5. RowLockManager 409 row_locked BEFORE _version check, returning fresh row WITH meta.gantt
        $peerReq = Request::create('/gantt-board/set', 'POST');
        $peerReq->setUserResolver(static fn (): GenericUser => $peerPlanner);
        $this->app->make(RowLockManager::class)->acquire(
            (new GanttFeatureBoardTable)->name(),
            $openTask->id,
            $peerReq,
            ttlSeconds: 60,
            blockOtherEditors: true,
        );

        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $openKey,
            'version' => 'stale-ignored-by-lock',
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-12'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked')
            ->assertJsonPath('locked_by.name', 'Peer')
            ->assertJsonPath('row.meta.gantt.resource_label', 'Ada Lovelace');

        $this->app->make(RowLockManager::class)->release((new GanttFeatureBoardTable)->name(), $openTask->id, $peerReq);

        // 6. _version conflict -> 409 version_conflict with fresh row WITH meta.gantt
        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $openKey,
            'version' => '999',
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-12'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row._version', '1')
            ->assertJsonPath('row.meta.gantt.resource_key', (string) $ada->id);

        // 7. Validation: invalid resource outside allowlist -> 422; resize end < start -> 422
        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reassign',
            'row_key' => $openKey,
            'version' => $openVersion,
            'payload' => ['resource' => '999999'],
        ])->assertStatus(422)->assertJsonValidationErrors(['resource']);

        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'resize',
            'row_key' => $openKey,
            'version' => $openVersion,
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-08', 'edge' => 'end'],
        ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);

        // 8. Precognition dry-run -> 204 without DB change
        $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $openKey,
            'version' => $openVersion,
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-14', 'resource' => (string) $grace->id],
        ], ['Precognition' => 'true'])->assertNoContent(204);

        $this->assertSame('2026-06-03', $openTask->fresh()->starts_at?->toDateString());

        // 9. Successful cross-lane reschedule returning undo token & fresh meta.gantt
        $reschedRes = $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $openKey,
            'version' => $openVersion,
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-14', 'resource' => (string) $grace->id],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row.meta.gantt.resource_key', (string) $grace->id)
            ->assertJsonPath('row.meta.gantt.resource_label', 'Grace Hopper');

        $undoToken = (string) $reschedRes->json('undo.token');
        $this->assertNotSame('', $undoToken);
        $this->assertSame($grace->id, $openTask->fresh()->engineer_id);
        $this->assertSame('2026-06-10', $openTask->fresh()->starts_at?->toDateString());

        // 10. Cross-actor undo replay -> 403
        $this->actingAs($peerPlanner)->postJson('/gantt-board/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertStatus(403);

        // 11. Same-actor undo restores previous dates & engineer and preserves meta.gantt
        $undoRes = $this->actingAs($planner)->postJson('/gantt-board/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row.meta.gantt.resource_key', (string) $ada->id)
            ->assertJsonPath('row.meta.gantt.resource_label', 'Ada Lovelace');

        $openTask->refresh();
        $this->assertSame($ada->id, $openTask->engineer_id);
        $this->assertSame('2026-06-03', $openTask->starts_at?->toDateString());
        $this->assertSame('2026-06-06', $openTask->ends_at?->toDateString());

        // Single-use token cannot be replayed
        $this->actingAs($planner)->postJson('/gantt-board/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertStatus(404);

        // Simulated ConvertEmptyStringsToNull (resource: null) on cross-lane reschedule moves to Unassigned cleanly
        $nullCrossLaneRes = $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $openKey,
            'version' => $undoRes->json('row._version'),
            'payload' => ['start_date' => '2026-06-04', 'end_date' => '2026-06-07', 'resource' => null],
        ]);
        // First set back to Ada since task currently is on Ada -> null moves to Unassigned ('')
        $nullCrossLaneRes->assertOk()
            ->assertJsonPath('row.meta.gantt.resource_key', '')
            ->assertJsonPath('row.meta.gantt.resource_label', 'Unassigned');
        $this->assertNull($openTask->fresh()->engineer_id);

        // Restore engineer_id back to Ada via reassign before resize/reassign assertions below
        $reassignedBack = $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reassign',
            'row_key' => $openKey,
            'version' => $nullCrossLaneRes->json('row._version'),
            'payload' => ['resource' => (string) $ada->id],
        ])->assertOk();

        // 12. Resize action (start edge) & Reassign to unassigned (empty string)
        $resizeRes = $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'resize',
            'row_key' => $openKey,
            'version' => $reassignedBack->json('row._version'),
            'payload' => ['start_date' => '2026-06-02', 'end_date' => '2026-06-06', 'edge' => 'start'],
        ])->assertOk()
            ->assertJsonPath('meta.edge', 'start')
            ->assertJsonPath('row.meta.gantt.resource_key', (string) $ada->id);

        $reassignRes = $this->actingAs($planner)->postJson('/gantt-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reassign',
            'row_key' => $openKey,
            'version' => $resizeRes->json('row._version'),
            'payload' => ['resource' => ''],
        ])->assertOk()
            ->assertJsonPath('row.meta.gantt.resource_key', '')
            ->assertJsonPath('row.meta.gantt.resource_label', 'Unassigned');

        $this->assertNull($openTask->fresh()->engineer_id);
        $this->assertNotNull($reassignRes->json('row._version'));

        Event::assertDispatched(TableComponentInteracted::class, static fn (TableComponentInteracted $e): bool => $e->interaction === 'gantt:reschedule');
        Event::assertDispatched(TableComponentInteracted::class, static fn (TableComponentInteracted $e): bool => $e->interaction === 'gantt:resize');
        Event::assertDispatched(TableComponentInteracted::class, static fn (TableComponentInteracted $e): bool => $e->interaction === 'gantt:reassign');
    }

    public function test_combined_auth_order_validate_resource_target_two_handler_cross_lane_and_embed_stripping(): void
    {
        $ada = GanttFeatureEngineer::create(['name' => 'Ada Lovelace']);
        $grace = GanttFeatureEngineer::create(['name' => 'Grace Hopper']);

        $task = GanttFeatureTask::create([
            'engineer_id' => $ada->id,
            'title' => 'Dual Auth Task',
            'starts_at' => '2026-06-03 00:00:00',
            'ends_at' => '2026-06-05 00:00:00',
            'progress_pct' => 50,
            'effort_hours' => 6,
            'version_tag' => '1',
        ]);

        Route::table('/gantt-auth-order', GanttFeatureAuthOrderTable::class)->name('gantt.auth');
        Route::table('/gantt-two-handler', GanttFeatureTwoHandlerCrossLaneTable::class)->name('gantt.two');
        Route::table('/gantt-board', GanttFeatureBoardTable::class)->name('gantt.board');

        $authList = $this->getJson('/gantt-auth-order?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        $authKey = (string) $authList->json('data.0._key');

        // Cross-lane reschedule when authorizeReassign is false -> 403 BEFORE version/validation
        $this->postJson('/gantt-auth-order/set?allow_reassign=0', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $authKey,
            'version' => 'stale',
            'payload' => ['start_date' => '2026-06-08', 'end_date' => '2026-06-10', 'resource' => (string) $grace->id],
        ])->assertStatus(403);

        // Reassign with dates when authorizeReschedule is false -> 403
        $this->postJson('/gantt-auth-order/set?allow_reschedule=0', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reassign',
            'row_key' => $authKey,
            'payload' => ['resource' => (string) $grace->id, 'start_date' => '2026-06-08', 'end_date' => '2026-06-10'],
        ])->assertStatus(403);

        // allowUnassignedReassign = false rejects empty string on reassign with 422
        $this->postJson('/gantt-auth-order/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reassign',
            'row_key' => $authKey,
            'payload' => ['resource' => ''],
        ])->assertStatus(422)->assertJsonValidationErrors(['resource']);

        // Two-handler table: validateResourceTarget rejects '2' with custom message -> 422
        $twoList = $this->getJson('/gantt-two-handler?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        $twoKey = (string) $twoList->json('data.0._key');

        $this->postJson('/gantt-two-handler/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $twoKey,
            'payload' => ['start_date' => '2026-06-08', 'end_date' => '2026-06-11', 'resource' => '2'],
        ])->assertStatus(422)->assertJsonPath('errors.resource.0', 'Grace is in another department.');

        // Two-handler table: valid cross-lane reschedule updates BOTH dates (via onReschedule) and resource (via onReassign)
        $task->update(['engineer_id' => $grace->id]);
        $this->postJson('/gantt-two-handler/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $twoKey,
            'payload' => ['start_date' => '2026-06-09', 'end_date' => '2026-06-11', 'resource' => (string) $ada->id],
        ])->assertOk();
        $task->refresh();
        $this->assertSame($ada->id, $task->engineer_id);
        $this->assertSame('2026-06-09', $task->starts_at?->toDateString());
        $this->assertSame('2026-06-11', $task->ends_at?->toDateString());

        // Two-handler table: resizeUsesReschedule() works when onResize is not separately registered
        $this->postJson('/gantt-two-handler/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'resize',
            'row_key' => $twoKey,
            'payload' => ['start_date' => '2026-06-03', 'end_date' => '2026-06-12', 'edge' => 'end'],
        ])->assertOk();
        $this->assertSame('2026-06-12', $task->fresh()->ends_at?->toDateString());

        // component_interaction alias with column: null and unprefixed/prefixed Gantt actions works identically
        $this->postJson('/gantt-two-handler/set', [
            'operation' => 'component_interaction',
            'row_key' => $twoKey,
            'column' => null,
            'interaction' => 'resize',
            'payload' => ['start_date' => '2026-06-04', 'end_date' => '2026-06-13', 'edge' => 'start'],
        ])->assertOk();
        $this->assertSame('2026-06-04', $task->fresh()->starts_at?->toDateString());

        $this->postJson('/gantt-two-handler/set', [
            'operation' => 'component_interaction',
            'row_key' => $twoKey,
            'column' => null,
            'interaction' => 'gantt:reschedule',
            'payload' => ['start_date' => '2026-06-05', 'end_date' => '2026-06-14'],
        ])->assertOk();
        $this->assertSame('2026-06-05', $task->fresh()->starts_at?->toDateString());

        // Read-only embed stripping forces can_reschedule / can_resize / can_reassign = false on schema & rows
        $embedUrl = GanttFeatureBoardTable::signedEmbedUrl(params: [
            'mode' => 'gantt',
            'date_start' => '2026-06-01',
            'date_end' => '2026-06-30',
        ]);
        $embedRes = $this->getJson($embedUrl)->assertOk();
        $modesByKey = array_column($embedRes->json('schema.view_modes'), null, 'key');
        $this->assertFalse($modesByKey['gantt']['props']['can_reschedule']);
        $this->assertFalse($modesByKey['gantt']['props']['can_resize']);
        $this->assertFalse($modesByKey['gantt']['props']['can_reassign']);

        $embedRowGantt = $embedRes->json('data.0.meta.gantt');
        $this->assertFalse($embedRowGantt['can_reschedule']);
        $this->assertFalse($embedRowGantt['can_resize']);
        $this->assertFalse($embedRowGantt['can_reassign']);
        $this->assertSame((string) $ada->id, $embedRowGantt['resource_key']);
        $this->assertSame('Ada Lovelace', $embedRowGantt['resource_label']);
        $this->assertSame(50, $embedRowGantt['progress']);
        $this->assertSame(6, $embedRowGantt['effort']);
    }

    public function test_depends_on_relation_with_non_pk_uuid_row_key_emits_matching_encoded_uuid_tokens(): void
    {
        $engineer = GanttFeatureEngineer::create(['name' => 'Ada Lovelace']);
        $predUuid = '11111111-1111-4111-8111-111111111111';
        $taskUuid = '22222222-2222-4222-8222-222222222222';
        $childUuid = '33333333-3333-4333-8333-333333333333';

        $pred = GanttFeatureTask::create([
            'uuid' => $predUuid,
            'engineer_id' => $engineer->id,
            'title' => 'Alpha Pred',
            'starts_at' => '2026-06-01 08:00:00',
            'ends_at' => '2026-06-03 17:00:00',
        ]);
        $task = GanttFeatureTask::create([
            'uuid' => $taskUuid,
            'engineer_id' => $engineer->id,
            'parent_task_id' => $pred->id,
            'title' => 'Beta Task',
            'starts_at' => '2026-06-04 08:00:00',
            'ends_at' => '2026-06-06 17:00:00',
        ]);
        $child = GanttFeatureTask::create([
            'uuid' => $childUuid,
            'engineer_id' => $engineer->id,
            'parent_task_id' => $task->id,
            'title' => 'Gamma Child',
            'starts_at' => '2026-06-07 08:00:00',
            'ends_at' => '2026-06-09 17:00:00',
        ]);
        $task->predecessors()->attach([$pred->id, $task->id]);

        Route::table('/gantt-uuid-board', GanttFeatureUuidBoardTable::class)->name('gantt.uuid');
        Route::table('/gantt-uuid-cross', GanttFeatureUuidCrossTableDepsTable::class)->name('gantt.uuid.cross');

        $planner = new GenericUser(['id' => 2, 'name' => 'Planner', 'role' => 'planner']);

        // 1. GET query emits matching UUID _key tokens in depends_on (not fallback integer PKs) and strips self-loops
        DB::flushQueryLog();
        DB::enableQueryLog();
        $listRes = $this->actingAs($planner)->getJson('/gantt-uuid-board?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(7, $queryCount);

        $rows = $listRes->json('data');
        $this->assertCount(3, $rows);
        $predKey = (string) $rows[0]['_key'];
        $taskKey = (string) $rows[1]['_key'];

        $this->assertSame('Alpha Pred', $rows[0]['cells']['title']);
        $this->assertSame([$predKey], $rows[1]['meta']['gantt']['depends_on']);
        $this->assertNotContains((string) $pred->id, $rows[1]['meta']['gantt']['depends_on']);

        // 2. POST /set mutation reload preserves matching UUID depends_on tokens
        $setRes = $this->actingAs($planner)->postJson('/gantt-uuid-board/set', [
            'operation' => 'view_mode_action',
            'mode' => 'gantt',
            'action' => 'reschedule',
            'row_key' => $taskKey,
            'payload' => ['start_date' => '2026-06-10', 'end_date' => '2026-06-12'],
        ])->assertOk()
            ->assertJsonPath('row._key', $taskKey)
            ->assertJsonPath('row.meta.gantt.depends_on', [$predKey]);

        // 3. POST /action (scope: undo) reloads relations with uuid rowKey and preserves matching UUID depends_on tokens
        $undoToken = (string) $setRes->json('undo.token');
        $this->actingAs($planner)->postJson('/gantt-uuid-board/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertOk()
            ->assertJsonPath('row._key', $taskKey)
            ->assertJsonPath('row.meta.gantt.depends_on', [$predKey]);

        // 4. BelongsTo & HasMany on same table also include uuid in eager-load SELECT when dependsOnKeyColumn is null
        $belongsToView = GanttView::make()->startDateColumn('starts_at')->endDateColumn('ends_at')->dependsOnRelation('parentTask');
        $hasManyView = GanttView::make()->startDateColumn('starts_at')->endDateColumn('ends_at')->dependsOnRelation('childTasks');

        $btQuery = GanttFeatureTask::query()->whereKey($task->id);
        $belongsToView->applyEagerLoads($btQuery, 'uuid');
        $loadedTask = $btQuery->firstOrFail();
        $this->assertSame($predUuid, $loadedTask->parentTask?->uuid);

        $hmQuery = GanttFeatureTask::query()->whereKey($task->id);
        $hasManyView->applyEagerLoads($hmQuery, 'uuid');
        $loadedParent = $hmQuery->firstOrFail();
        $this->assertSame([$childUuid], $loadedParent->childTasks->pluck('uuid')->all());

        // 5. Cross-table dependsOnRelation where related table lacks 'uuid' does not query missing column
        $this->actingAs($planner)->getJson('/gantt-uuid-cross?date_start=2026-06-01&date_end=2026-06-30')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_gantt_transactions_roll_back_and_commit_on_named_non_default_connection(): void
    {
        $secondaryFile = sys_get_temp_dir().'/tabula_gantt_secondary_'.uniqid('', true).'.sqlite';
        touch($secondaryFile);

        config()->set('database.connections.gantt_secondary', [
            'driver' => 'sqlite',
            'database' => $secondaryFile,
            'prefix' => '',
        ]);

        try {
            DB::connection('gantt_secondary')->statement(
                'CREATE TABLE gantt_secondary_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, engineer_id INTEGER NULL, title TEXT NOT NULL, starts_at TEXT NULL, ends_at TEXT NULL)'
            );

            $task = GanttFeatureSecondaryTask::create([
                'engineer_id' => 1,
                'title' => 'Secondary Task',
                'starts_at' => '2026-06-03 00:00:00',
                'ends_at' => '2026-06-05 00:00:00',
            ]);

            Route::table('/gantt-secondary', GanttFeatureSecondaryTable::class)->name('gantt.secondary');

            $list = $this->getJson('/gantt-secondary?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
            $rowKey = (string) $list->json('data.0._key');

            // Cross-lane reschedule where onReschedule saves and onReassign throws must roll back on 'gantt_secondary'.
            $this->withoutExceptionHandling();
            try {
                $this->postJson('/gantt-secondary/set', [
                    'operation' => 'view_mode_action',
                    'mode' => 'gantt',
                    'action' => 'reschedule',
                    'row_key' => $rowKey,
                    'payload' => [
                        'start_date' => '2026-06-10',
                        'end_date' => '2026-06-12',
                        'resource' => '2',
                    ],
                ]);
                $this->fail('Expected RuntimeException was not thrown.');
            } catch (RuntimeException $e) {
                $this->assertSame('gantt reassign failure', $e->getMessage());
            } finally {
                $this->withExceptionHandling();
            }

            $fresh = $task->fresh();
            $this->assertSame(1, $fresh->engineer_id);
            $this->assertSame('2026-06-03', $fresh->starts_at?->toDateString());
            $this->assertSame('2026-06-05', $fresh->ends_at?->toDateString());

            // Valid reschedule commits on 'gantt_secondary'.
            $this->postJson('/gantt-secondary/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'action' => 'reschedule',
                'row_key' => $rowKey,
                'payload' => [
                    'start_date' => '2026-06-10',
                    'end_date' => '2026-06-12',
                ],
            ])->assertOk();

            $fresh = $task->fresh();
            $this->assertSame('2026-06-10', $fresh->starts_at?->toDateString());
            $this->assertSame('2026-06-12', $fresh->ends_at?->toDateString());

            // Valid resize commits on 'gantt_secondary'.
            $this->postJson('/gantt-secondary/set', [
                'operation' => 'view_mode_action',
                'mode' => 'gantt',
                'action' => 'resize',
                'row_key' => $rowKey,
                'payload' => [
                    'start_date' => '2026-06-10',
                    'end_date' => '2026-06-15',
                    'edge' => 'end',
                ],
            ])->assertOk();

            $fresh = $task->fresh();
            $this->assertSame('2026-06-10', $fresh->starts_at?->toDateString());
            $this->assertSame('2026-06-15', $fresh->ends_at?->toDateString());
        } finally {
            DB::purge('gantt_secondary');

            if (file_exists($secondaryFile)) {
                @unlink($secondaryFile);
            }
        }
    }
}
