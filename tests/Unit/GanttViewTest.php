<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\GanttView;

enum UnitGanttSquad: string
{
    case Core = 'core';
    case Platform = 'platform';

    public function label(): string
    {
        return match ($this) {
            self::Core => 'Core Infra',
            self::Platform => 'Platform Ops',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Core => 'info',
            self::Platform => 'success',
        };
    }
}

final class GanttUnitWorker extends Model
{
    protected $table = 'gantt_unit_workers';

    protected $guarded = [];

    public $timestamps = false;
}

final class GanttUnitTask extends Model
{
    protected $table = 'gantt_unit_tasks';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(GanttUnitWorker::class, 'worker_id');
    }
}

final class GanttUnitTaskTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttUnitTask::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowGuestMutations();
    }
}

final class GanttUnitPolicyTaskTable extends AbstractTable
{
    public function query(): Builder
    {
        return GanttUnitTask::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('title'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(GanttUnitTaskPolicy::class);
    }
}

final class GanttUnitTaskPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function update(?GenericUser $user, GanttUnitTask $task): bool
    {
        return $user !== null && $task->title !== 'Locked Task';
    }
}

final class GanttViewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('gantt_unit_tasks');
        Schema::dropIfExists('gantt_unit_workers');

        Schema::create('gantt_unit_workers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('gantt_unit_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('worker_id')->nullable()->constrained('gantt_unit_workers')->nullOnDelete();
            $table->string('title');
            $table->string('worker_label')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('progress')->nullable();
            $table->float('effort_hours')->nullable();
            $table->string('predecessor_ids')->nullable();
            $table->json('metadata')->nullable();
        });
    }

    public function test_fluent_validation_rejects_invalid_period_snap_working_days_capacity_and_thresholds(): void
    {
        $cases = [
            ['defaultPeriod', static fn () => GanttView::make()->defaultPeriod('year')],
            ['allowedPeriods empty', static fn () => GanttView::make()->allowedPeriods([])],
            ['allowedPeriods invalid', static fn () => GanttView::make()->allowedPeriods(['day', 'year'])],
            ['snapUnit', static fn () => GanttView::make()->snapUnit('minute')],
            ['workingDays empty', static fn () => GanttView::make()->workingDays([])],
            ['workingDays out of range', static fn () => GanttView::make()->workingDays([0, 1])],
            ['workingDays > 7', static fn () => GanttView::make()->workingDays([1, 8])],
            ['workingDays non-int', static fn () => GanttView::make()->workingDays(['1'])],
            ['resourceCapacity invalid per', static fn () => GanttView::make()->resourceCapacity(8.0, 'month')],
            ['resourceCapacity zero', static fn () => GanttView::make()->resourceCapacity(0.0, 'day')],
            ['resourceCapacity negative', static fn () => GanttView::make()->resourceCapacity(-2.0, 'week')],
            ['overloadThresholds warning <= 0', static fn () => GanttView::make()->overloadThresholds(0.0, 1.0)],
            ['overloadThresholds danger < warning', static fn () => GanttView::make()->overloadThresholds(0.9, 0.8)],
            ['resources invalid enum string', static fn () => GanttView::make()->resources('NotAnEnumClass')],
        ];

        foreach ($cases as [$label, $factory]) {
            try {
                $factory();
                $this->fail("Expected InvalidArgumentException for [{$label}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_schema_serialization_defaults_resource_sources_and_octane_isolation(): void
    {
        $requestA = Request::create('/tasks?tenant=a', 'GET');
        $requestB = Request::create('/tasks?tenant=b', 'GET');
        $table = new GanttUnitTaskTable;
        $config = $table->resolveConfig();

        $defaultView = GanttView::make();
        $defaultSchema = $defaultView->toSchema($requestA, false, $table, $config);

        $this->assertSame('gantt', $defaultSchema['key']);
        $this->assertSame('Gantt', $defaultSchema['label']);
        $this->assertSame('gantt', $defaultSchema['icon']);
        $this->assertSame('tabula:view-gantt', $defaultSchema['component']);
        $this->assertFalse($defaultSchema['default']);
        $this->assertTrue($defaultSchema['date_paginated']);
        $this->assertSame('start_date', $defaultView->defaultSortColumn());
        $this->assertSame('asc', $defaultView->defaultSortDirection());
        $this->assertSame('month', $defaultView->getDefaultDatePeriod());

        $props = $defaultSchema['props'];
        $this->assertTrue($props['date_paginated']);
        $this->assertSame('start_date', $props['start_date_column']);
        $this->assertSame('end_date', $props['end_date_column']);
        $this->assertNull($props['resource_column']);
        $this->assertSame('Unassigned', $props['unassigned_label']);
        $this->assertFalse($props['allow_unassigned_reassign']);
        $this->assertTrue($props['collapsible_resources']);
        $this->assertFalse($props['default_collapsed_resources']);
        $this->assertSame([], $props['resources']);
        $this->assertSame('month', $props['default_period']);
        $this->assertSame(['day', 'week', 'month', 'quarter'], $props['allowed_periods']);
        $this->assertSame('day', $props['snap_unit']);
        $this->assertSame([1, 2, 3, 4, 5], $props['working_days']);
        $this->assertTrue($props['show_today_line']);
        $this->assertFalse($props['has_dependencies']);
        $this->assertNull($props['capacity']);
        $this->assertFalse($props['can_reschedule']);
        $this->assertFalse($props['can_resize']);
        $this->assertFalse($props['can_reassign']);

        // Enum resources + inferred BelongsTo resource_column + Closure capacity per request
        $enumView = GanttView::make()
            ->startDateColumn('starts_at')
            ->endDateColumn('ends_at')
            ->resourceRelation('worker', labelColumn: 'name', keyColumn: 'id')
            ->resources(UnitGanttSquad::class)
            ->effortColumn('effort_hours', 'pts')
            ->resourceCapacity(static fn (string $key, Request $req): ?float => $key === 'core' ? 12.0 : 8.0, per: 'week')
            ->overloadThresholds(0.75, 1.1)
            ->dependsOnColumn('predecessor_ids')
            ->workingDays(null)
            ->onReschedule(static fn (GanttUnitTask $t, CarbonImmutable $s): ComponentInteractionResult => ComponentInteractionResult::updated($t))
            ->resizeUsesReschedule();

        $enumProps = $enumView->toSchema($requestA, true, $table, $config)['props'];
        $this->assertSame('worker_id', $enumProps['resource_column']);
        $this->assertTrue($enumProps['has_dependencies']);
        $this->assertNull($enumProps['working_days']);
        $this->assertTrue($enumProps['can_reschedule']);
        $this->assertTrue($enumProps['can_resize']);
        $this->assertFalse($enumProps['can_reassign']);
        $this->assertSame('core', $enumProps['resources'][0]['key']);
        $this->assertSame('Core Infra', $enumProps['resources'][0]['label']);
        $this->assertSame(12.0, $enumProps['resources'][0]['capacity']);
        $this->assertSame('info', $enumProps['resources'][0]['tone']);
        $this->assertSame(8.0, $enumProps['resources'][1]['capacity']);
        $this->assertSame([
            'enabled' => true,
            'effort_column' => 'effort_hours',
            'unit' => 'pts',
            'default_capacity' => null,
            'per' => 'week',
            'warning_threshold' => 0.75,
            'danger_threshold' => 1.1,
        ], $enumProps['capacity']);

        // Request-scoped Closure resources evaluate cleanly per request without static cross-tenant caching
        $dynamicView = GanttView::make()->resources(static function (Request $req): array {
            return $req->query('tenant') === 'a'
                ? [42 => 'Ada Lovelace']
                : [['key' => '99', 'label' => 'Grace Hopper', 'capacity' => 6, 'group' => 'Ops']];
        });

        $resA = $dynamicView->resolveResources($requestA);
        $resB = $dynamicView->resolveResources($requestB);
        $this->assertSame('42', $resA[0]['key']);
        $this->assertSame('Ada Lovelace', $resA[0]['label']);
        $this->assertSame('99', $resB[0]['key']);
        $this->assertSame('Grace Hopper', $resB[0]['label']);
        $this->assertSame(6.0, $resB[0]['capacity']);
        $this->assertSame('Ops', $resB[0]['group']);
    }

    public function test_date_window_overlap_query_includes_spanning_tasks_milestones_json_paths_and_dst_transitions(): void
    {
        // Window: June 2026 in UTC
        GanttUnitTask::create(['title' => 'Inside', 'starts_at' => '2026-06-05 09:00:00', 'ends_at' => '2026-06-10 17:00:00']);
        GanttUnitTask::create(['title' => 'Starts Before Ends Inside', 'starts_at' => '2026-05-20 00:00:00', 'ends_at' => '2026-06-03 12:00:00']);
        GanttUnitTask::create(['title' => 'Starts Inside Ends After', 'starts_at' => '2026-06-28 00:00:00', 'ends_at' => '2026-07-05 12:00:00']);
        GanttUnitTask::create(['title' => 'Spans Entire Window', 'starts_at' => '2026-05-01 00:00:00', 'ends_at' => '2026-07-31 23:59:59']);
        GanttUnitTask::create(['title' => 'Milestone Inside', 'starts_at' => '2026-06-15 10:00:00', 'ends_at' => null]);
        GanttUnitTask::create(['title' => 'Open Before Window', 'starts_at' => '2026-05-15 10:00:00', 'ends_at' => null]);
        GanttUnitTask::create(['title' => 'Before Window', 'starts_at' => '2026-05-01 00:00:00', 'ends_at' => '2026-05-31 23:59:59']);
        GanttUnitTask::create(['title' => 'After Window', 'starts_at' => '2026-07-01 00:00:00', 'ends_at' => '2026-07-05 00:00:00']);

        $table = new GanttUnitTaskTable;
        $config = $table->resolveConfig();
        $gantt = GanttView::make()->startDateColumn('starts_at')->endDateColumn('ends_at');

        $ctx = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(mode: 'gantt', now: '2026-06-10T12:00:00Z', timezone: 'UTC'),
            request: Request::create('/tasks'),
        );

        $query = GanttUnitTask::query();
        DateWindowResolver::applyOverlapRangeToQuery($query, $ctx, $gantt, 'starts_at', 'ends_at');
        $matched = $query->orderBy('id')->pluck('title')->all();

        $this->assertSame([
            'Inside',
            'Starts Before Ends Inside',
            'Starts Inside Ends After',
            'Spans Entire Window',
            'Milestone Inside',
        ], $matched);

        // endColumn === null delegates directly to applyRangeToQuery()
        $singleColGantt = GanttView::make()->startDateColumn('starts_at')->endDateColumn(null);
        $singleQuery = GanttUnitTask::query();
        DateWindowResolver::applyOverlapRangeToQuery($singleQuery, $ctx, $singleColGantt, 'starts_at', null);
        $this->assertSame([
            'Inside',
            'Starts Inside Ends After',
            'Milestone Inside',
        ], $singleQuery->orderBy('id')->pluck('title')->all());

        // JSON path columns overlap filtering
        GanttUnitTask::query()->delete();
        GanttUnitTask::create([
            'title' => 'JSON Spanning',
            'metadata' => ['s' => '2026-05-25 00:00:00', 'e' => '2026-06-05 00:00:00'],
        ]);
        GanttUnitTask::create([
            'title' => 'JSON Milestone',
            'metadata' => ['s' => '2026-06-12 08:00:00', 'e' => null],
        ]);
        GanttUnitTask::create([
            'title' => 'JSON Outside',
            'metadata' => ['s' => '2026-05-01 00:00:00', 'e' => '2026-05-10 00:00:00'],
        ]);

        $jsonQuery = GanttUnitTask::query();
        DateWindowResolver::applyOverlapRangeToQuery($jsonQuery, $ctx, $gantt, 'metadata->s', 'metadata->e');
        $this->assertSame(['JSON Spanning', 'JSON Milestone'], $jsonQuery->orderBy('id')->pluck('title')->all());

        // DST transitions: America/New_York spring-forward (2026-03-08) & Europe/Berlin fall-back (2026-10-25)
        GanttUnitTask::query()->delete();
        // 2026-03-08 in NY starts at 05:00:00Z and ends at 2026-03-09 03:59:59Z (23h day!)
        GanttUnitTask::create(['title' => 'NY Pre-Midnight', 'starts_at' => '2026-03-08 04:59:59', 'ends_at' => '2026-03-08 04:59:59']);
        GanttUnitTask::create(['title' => 'NY Inside DST', 'starts_at' => '2026-03-09 03:30:00', 'ends_at' => '2026-03-09 03:59:59']);
        GanttUnitTask::create(['title' => 'NY Next Day', 'starts_at' => '2026-03-09 04:00:00', 'ends_at' => '2026-03-09 05:00:00']);

        $nyDayCtx = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(mode: 'gantt', timezone: 'America/New_York', dateStart: '2026-03-08', dateEnd: '2026-03-08', datePeriod: 'day'),
            request: Request::create('/tasks'),
        );
        $nyQuery = GanttUnitTask::query();
        DateWindowResolver::applyOverlapRangeToQuery($nyQuery, $nyDayCtx, $gantt, 'starts_at', 'ends_at');
        $this->assertSame(['NY Inside DST'], $nyQuery->pluck('title')->all());

        // Europe/Berlin fall-back 2026-10-25 (CEST +02 -> CET +01): starts 2026-10-24 22:00:00Z, ends 2026-10-25 22:59:59Z (25h day!)
        GanttUnitTask::query()->delete();
        GanttUnitTask::create(['title' => 'Berlin Late FallBack', 'starts_at' => '2026-10-25 22:30:00', 'ends_at' => '2026-10-25 22:59:59']);
        GanttUnitTask::create(['title' => 'Berlin Next Day', 'starts_at' => '2026-10-25 23:00:00', 'ends_at' => '2026-10-26 01:00:00']);

        $berlinCtx = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(mode: 'gantt', timezone: 'Europe/Berlin', dateStart: '2026-10-25', dateEnd: '2026-10-25', datePeriod: 'day'),
            request: Request::create('/tasks'),
        );
        $berlinQuery = GanttUnitTask::query();
        DateWindowResolver::applyOverlapRangeToQuery($berlinQuery, $berlinCtx, $gantt, 'starts_at', 'ends_at');
        $this->assertSame(['Berlin Late FallBack'], $berlinQuery->pluck('title')->all());
    }

    public function test_reflection_date_and_enum_coercion_for_reschedule_resize_and_reassign(): void
    {
        $task = GanttUnitTask::create(['title' => 'Deploy', 'starts_at' => '2026-06-01', 'ends_at' => '2026-06-03']);
        $request = Request::create('/tasks/set', 'POST');
        $request->attributes->set('tabula.timezone', 'America/New_York');

        // 4-param onReschedule expecting Request does NOT advertise resource acceptance
        $capturedWithReq = [];
        $viewFourReq = GanttView::make()->onReschedule(
            static function (GanttUnitTask $t, CarbonImmutable $start, ?CarbonImmutable $end, Request $req) use (&$capturedWithReq): ComponentInteractionResult {
                $capturedWithReq = [$start->timezoneName, $end?->toDateString(), $req];

                return ComponentInteractionResult::updated($t);
            },
        );
        $this->assertFalse($viewFourReq->rescheduleAcceptsResource());
        $viewFourReq->executeReschedule($task, '2026-06-05', '2026-06-08', 'ignored', $request);
        $this->assertSame(['America/New_York', '2026-06-08', $request], $capturedWithReq);

        // 5-param onReschedule coerces BackedEnum $resource and CarbonImmutable dates
        $capturedFive = [];
        $viewFive = GanttView::make()->onReschedule(
            static function (GanttUnitTask $t, CarbonImmutable $start, ?CarbonImmutable $end, ?UnitGanttSquad $squad, Request $req) use (&$capturedFive): ComponentInteractionResult {
                $capturedFive = [$start->toDateString(), $end?->toDateString(), $squad, $req];

                return ComponentInteractionResult::updated($t);
            },
        );
        $this->assertTrue($viewFive->rescheduleAcceptsResource());
        $viewFive->executeReschedule($task, '2026-06-10', '2026-06-12', 'platform', $request);
        $this->assertSame(['2026-06-10', '2026-06-12', UnitGanttSquad::Platform, $request], $capturedFive);

        // Nullable BackedEnum receives null when resource is ''
        $viewFive->executeReschedule($task, '2026-06-10', '2026-06-12', '', $request);
        $this->assertNull($capturedFive[2]);

        // onResize with 5 params receives edge & request
        $capturedResize = [];
        $viewResize = GanttView::make()->onResize(
            static function (GanttUnitTask $t, CarbonImmutable $start, string $end, string $edge, Request $req) use (&$capturedResize): ComponentInteractionResult {
                $capturedResize = [$start->toDateString(), $end, $edge, $req];

                return ComponentInteractionResult::updated($t);
            },
        );
        $viewResize->executeResize($task, '2026-06-02', '2026-06-09', 'start', $request);
        $this->assertSame(['2026-06-02', '2026-06-09', 'start', $request], $capturedResize);

        // resizeUsesReschedule delegates executeResize to onReschedule when onResize is unset
        $delegated = [];
        $viewDelegated = GanttView::make()
            ->onReschedule(static function (GanttUnitTask $t, string $start, ?string $end, ?string $res) use (&$delegated): ComponentInteractionResult {
                $delegated = [$start, $end, $res];

                return ComponentInteractionResult::updated($t);
            })
            ->resizeUsesReschedule();
        $viewDelegated->executeResize($task, '2026-06-04', '2026-06-11', 'end', $request);
        $this->assertSame(['2026-06-04', '2026-06-11', null], $delegated);

        // onReassign coerces BackedEnum + optional dates
        $capturedReassign = [];
        $viewReassign = GanttView::make()->onReassign(
            static function (GanttUnitTask $t, UnitGanttSquad $squad, ?CarbonImmutable $start, ?CarbonImmutable $end, Request $req) use (&$capturedReassign): ComponentInteractionResult {
                $capturedReassign = [$squad, $start?->toDateString(), $end?->toDateString(), $req];

                return ComponentInteractionResult::updated($t);
            },
        );
        $viewReassign->executeReassign($task, 'core', '2026-06-14', '2026-06-16', $request);
        $this->assertSame([UnitGanttSquad::Core, '2026-06-14', '2026-06-16', $request], $capturedReassign);
    }

    public function test_serialize_row_meta_computes_labels_milestones_progress_depends_on_parity_and_policy_flags(): void
    {
        $worker = GanttUnitWorker::create(['name' => 'Ada Lovelace']);
        $pred = GanttUnitTask::create(['title' => 'Pred', 'starts_at' => '2026-06-01', 'ends_at' => '2026-06-02']);
        $task = GanttUnitTask::create([
            'worker_id' => $worker->id,
            'title' => 'Open Task',
            'starts_at' => '2026-06-05 10:00:00',
            'ends_at' => '2026-06-05 18:00:00',
            'progress' => '125.456',
            'effort_hours' => 16.5,
            'predecessor_ids' => "{$pred->id}, invalid, ",
        ]);
        // Add self-loop & duplicate id to test stripping + deduplication
        $task->predecessor_ids = "{$pred->id}, {$task->id}, {$pred->id}";
        $task->save();
        $task->load('worker');

        $lockedTask = GanttUnitTask::create([
            'worker_id' => null,
            'title' => 'Locked Task',
            'starts_at' => '2026-06-06 10:00:00',
            'ends_at' => '2026-06-09 10:00:00',
            'progress' => 'not-a-number',
        ]);

        $encoder = $this->app->make(DeterministicEncryptedRowKeyEncoder::class);
        $table = new GanttUnitPolicyTaskTable;
        $config = $table->resolveConfig();
        $user = new GenericUser(['id' => 7]);
        $request = Request::create('/tasks', 'GET');
        $request->setUserResolver(static fn (): GenericUser => $user);

        $view = GanttView::make()
            ->startDateColumn('starts_at')
            ->endDateColumn('ends_at')
            ->resourceRelation('worker', labelColumn: 'name')
            ->unassignedLabel('Backlog')
            ->milestoneWhen(true)
            ->progressColumn('progress')
            ->effortColumn('effort_hours')
            ->dependsOnColumn('predecessor_ids')
            ->onReschedule(static fn (GanttUnitTask $t): ComponentInteractionResult => ComponentInteractionResult::updated($t))
            ->onResize(static fn (GanttUnitTask $t): ComponentInteractionResult => ComponentInteractionResult::updated($t))
            ->onReassign(static fn (GanttUnitTask $t): ComponentInteractionResult => ComponentInteractionResult::updated($t))
            ->authorizeReassign(false);

        $predEncoded = $encoder->encode($pred->id, $table->name(), '', null);
        $taskEncoded = $encoder->encode($task->id, $table->name(), '', null);

        $openMeta = $view->serializeRowMeta($task, $request, [
            'encoder' => $encoder,
            'tableScope' => $table->name(),
            'routeScope' => '',
            'actorScope' => null,
            'timezone' => 'UTC',
            'rowRawKey' => $task->id,
            'rowEncodedKey' => $taskEncoded,
        ], $table, $config);

        $this->assertSame((string) $worker->id, $openMeta['resource_key']);
        $this->assertSame('Ada Lovelace', $openMeta['resource_label']);
        $this->assertTrue($openMeta['is_milestone']);
        $this->assertSame(100.0, $openMeta['progress']);
        $this->assertSame(16.5, $openMeta['effort']);
        $this->assertSame([$predEncoded], $openMeta['depends_on']);
        $this->assertTrue($openMeta['can_reschedule']);
        $this->assertTrue($openMeta['can_resize']);
        $this->assertFalse($openMeta['can_reassign']);

        $lockedMeta = $view->serializeRowMeta($lockedTask, $request, [
            'encoder' => $encoder,
            'tableScope' => $table->name(),
            'routeScope' => '',
            'actorScope' => null,
            'timezone' => 'UTC',
            'rowRawKey' => $lockedTask->id,
            'rowEncodedKey' => $encoder->encode($lockedTask->id, $table->name(), '', null),
        ], $table, $config);

        $this->assertSame('', $lockedMeta['resource_key']);
        $this->assertSame('Backlog', $lockedMeta['resource_label']);
        $this->assertFalse($lockedMeta['is_milestone']);
        $this->assertNull($lockedMeta['progress']);
        $this->assertNull($lockedMeta['effort']);
        $this->assertSame([], $lockedMeta['depends_on']);
        $this->assertFalse($lockedMeta['can_reschedule']);
        $this->assertFalse($lockedMeta['can_resize']);
        $this->assertFalse($lockedMeta['can_reassign']);

        // JSON array string depends_on + Closure milestoneWhen + BelongsTo resource_key fallback + QueryBuilder overlap
        $jsonPred = GanttUnitTask::create(['title' => 'JSON Pred', 'starts_at' => '2026-06-01', 'ends_at' => '2026-06-02']);
        $jsonDepTask = GanttUnitTask::create([
            'title' => 'Closure Milestone',
            'starts_at' => '2026-06-04 00:00:00',
            'ends_at' => '2026-06-10 00:00:00',
            'worker_label' => 'Fallback Crew',
            'predecessor_ids' => json_encode([(string) $jsonPred->id, 'invalid']),
        ]);

        $closureView = GanttView::make()
            ->startDateColumn('starts_at')
            ->endDateColumn('ends_at')
            ->resourceColumn('worker_id', 'worker_label')
            ->milestoneWhen(static fn (GanttUnitTask $t): bool => $t->title === 'Closure Milestone')
            ->dependsOnColumn('predecessor_ids')
            ->authorizeReschedule(false)
            ->onReschedule(static fn (GanttUnitTask $t): ComponentInteractionResult => ComponentInteractionResult::updated($t))
            ->resizeUsesReschedule();

        $this->assertFalse($closureView->toSchema($request, false, $table, $config)['props']['can_resize']);

        $jsonDepMeta = $closureView->serializeRowMeta($jsonDepTask, $request, [
            'encoder' => $encoder,
            'tableScope' => $table->name(),
            'routeScope' => '',
            'actorScope' => null,
            'timezone' => 'UTC',
            'rowRawKey' => $jsonDepTask->id,
            'rowEncodedKey' => $encoder->encode($jsonDepTask->id, $table->name(), '', null),
        ], $table, $config);

        $this->assertTrue($jsonDepMeta['is_milestone']);
        $this->assertSame([$encoder->encode($jsonPred->id, $table->name(), '', null)], $jsonDepMeta['depends_on']);
        $this->assertFalse($jsonDepMeta['can_resize']);

        // String PK (e.g. UUID) preserves string type for depends_on parity on non-Model array rows
        $uuidView = GanttView::make()->dependsOnColumn('predecessor_ids');
        $uuidRow = ['id' => '007-alpha', 'starts_at' => '2026-06-05', 'ends_at' => '2026-06-06', 'predecessor_ids' => '001-pred, 007-alpha'];
        $uuidMeta = $uuidView->serializeRowMeta($uuidRow, $request, [
            'encoder' => $encoder,
            'tableScope' => $table->name(),
            'routeScope' => '',
            'actorScope' => null,
            'timezone' => 'UTC',
            'rowRawKey' => '007-alpha',
            'rowEncodedKey' => $encoder->encode('007-alpha', $table->name(), '', null),
        ], $table, $config);
        $this->assertSame([$encoder->encode('001-pred', $table->name(), '', null)], $uuidMeta['depends_on']);

        // Plain QueryBuilder overlap query support
        $baseQuery = DB::table('gantt_unit_tasks');
        DateWindowResolver::applyOverlapRangeToQuery(
            $baseQuery,
            new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(mode: 'gantt', now: '2026-06-05T00:00:00Z', timezone: 'UTC'),
                request: $request,
            ),
            $closureView,
            'starts_at',
            'ends_at',
        );
        $this->assertGreaterThanOrEqual(4, $baseQuery->count());

        // Explicit empty resources([]) returns empty allowlist (not null)
        $emptyResourcesView = GanttView::make()->resources([]);
        $this->assertSame([], $emptyResourcesView->allowedResourceTargets($request));
        $this->assertSame([''], $emptyResourcesView->allowUnassignedReassign()->allowedResourceTargets($request));
    }
}
