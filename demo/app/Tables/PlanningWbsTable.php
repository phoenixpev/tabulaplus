<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\PlanningTask;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\Aggregate;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tree\TreeRollup;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TreeGridView;

/**
 * Showcases FEAT-05 (Hierarchical Tree-Grid with rollups & reparenting)
 * and FEAT-07 (Resource Planning & Interactive Gantt View with milestones, dependencies & capacity).
 *
 * @extends AbstractTable<PlanningTask>
 */
final class PlanningWbsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'planning_wbs';
    }

    /**
     * @return Builder<PlanningTask>
     */
    public function query(): Builder
    {
        return PlanningTask::query()->with([
            'parent',
            'children',
            'children.team',
            'children.assignee',
            'children.dependsOn',
            'dependsOn',
            'team',
            'assignee',
        ]);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->inertiaPropName('planningWbsTable')
            ->routeNamePrefix('demo.planning')
            ->defaultPerPage(25)
            ->perPageOptions([10, 25, 50])
            ->allowGuestMutations(false)
            ->allowRowSelection(true, allowSelectAllMatching: false);
    }

    public function search(): SearchConfig
    {
        return SearchConfig::make()
            ->columns(['wbs_code', 'title', 'phase'])
            ->minLength(1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('wbs_code', 'WBS')
                ->sortable()
                ->component(CodeCell::make()),

            TextColumn::make('title', 'Workstream / Task')
                ->sortable()
                ->searchable(),

            BadgeColumn::make('phase', 'Phase')
                ->sortable()
                ->component(
                    BadgeCell::make()
                        ->labels([
                            'initiative' => 'Initiative',
                            'workstream' => 'Workstream',
                            'foundation' => 'Foundation',
                            'delivery' => 'Delivery',
                            'milestone' => 'Milestone',
                        ])
                        ->colors([
                            'initiative' => 'info',
                            'workstream' => 'neutral',
                            'foundation' => 'warning',
                            'delivery' => 'success',
                            'milestone' => 'danger',
                        ]),
                ),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    BadgeCell::make()
                        ->labels([
                            'completed' => 'Completed',
                            'in_progress' => 'In Progress',
                            'planned' => 'Planned',
                            'blocked' => 'Blocked',
                        ])
                        ->colors([
                            'completed' => 'success',
                            'in_progress' => 'info',
                            'planned' => 'neutral',
                            'blocked' => 'danger',
                        ]),
                ),

            TextColumn::make('team.name', 'Resource Team')
                ->sortable(),

            TextColumn::make('assignee.name', 'Assignee')
                ->sortable(),

            NumberColumn::make('progress_percent', 'Progress %')
                ->sortable(),

            NumberColumn::make('estimated_hours', 'Est. Hours')
                ->sortable(),

            NumberColumn::make('actual_hours', 'Actual Hours')
                ->sortable(),

            MoneyColumn::make('budget_cents', 'Budget')
                ->inCents()
                ->currency('USD')
                ->sortable(),

            DateColumn::make('starts_at', 'Start')
                ->sortable()
                ->format('date'),

            DateColumn::make('ends_at', 'Due')
                ->sortable()
                ->defaultSort('asc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options([
                    'completed' => 'Completed',
                    'in_progress' => 'In Progress',
                    'planned' => 'Planned',
                    'blocked' => 'Blocked',
                ]),

            SelectFilter::make('phase', 'Phase')
                ->options([
                    'initiative' => 'Initiative',
                    'workstream' => 'Workstream',
                    'foundation' => 'Foundation',
                    'delivery' => 'Delivery',
                    'milestone' => 'Milestone',
                ]),

            SelectFilter::make('team_id', 'Resource Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),

            SelectFilter::make('assignee_id', 'Assignee')
                ->options(static fn (): array => User::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),
        ];
    }

    public function viewModes(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TreeGridView::make()
                ->parentColumn('parent_id')
                ->childrenRelation('children')
                ->lazy(25)
                ->defaultExpandedDepth(1)
                ->rollups([
                    'budget_cents' => TreeRollup::make(Aggregate::Sum),
                    'estimated_hours' => TreeRollup::make(Aggregate::Sum),
                    'actual_hours' => TreeRollup::make(Aggregate::Sum),
                    'progress_percent' => TreeRollup::make(Aggregate::Avg),
                ])
                ->authorizeReparent($canMutate)
                ->reparentable(
                    static function (PlanningTask $task, ?PlanningTask $targetParent): ComponentInteractionResult {
                        $task->update([
                            'parent_id' => $targetParent?->id,
                        ]);

                        return ComponentInteractionResult::updated(
                            $task->fresh(['parent', 'children', 'dependsOn', 'team', 'assignee']),
                        );
                    },
                    transactional: true,
                )
                ->allowUndo(true, 30)
                ->default(),

            GanttView::make()
                ->startDateColumn('starts_at')
                ->endDateColumn('ends_at')
                ->titleColumn('title')
                ->subtitleColumn('wbs_code')
                ->progressColumn('progress_percent')
                ->milestoneWhen(static fn (PlanningTask $task): bool => $task->is_milestone)
                ->resourceColumn('team_id', 'team.name')
                ->dependsOnColumn('depends_on_id')
                ->effortColumn('estimated_hours', 'h')
                ->resourceCapacity(40.0, 'week')
                ->overloadThresholds(0.85, 1.0)
                ->defaultPeriod('week')
                ->allowedPeriods(['day', 'week', 'month', 'quarter'])
                ->authorizeReschedule($canMutate)
                ->onReschedule(static function (PlanningTask $task, CarbonImmutable $start, ?CarbonImmutable $end): ComponentInteractionResult {
                    $task->update([
                        'starts_at' => $start,
                        'ends_at' => $end ?? $start,
                    ]);

                    return ComponentInteractionResult::updated(
                        $task->fresh(['parent', 'children', 'dependsOn', 'team', 'assignee']),
                    );
                })
                ->authorizeResize($canMutate)
                ->onResize(static function (PlanningTask $task, CarbonImmutable $start, CarbonImmutable $end): ComponentInteractionResult {
                    $task->update([
                        'starts_at' => $start,
                        'ends_at' => $end,
                    ]);

                    return ComponentInteractionResult::updated(
                        $task->fresh(['parent', 'children', 'dependsOn', 'team', 'assignee']),
                    );
                })
                ->validateResourceTarget(static function (string $resource): bool|string {
                    if ($resource === '' || ! ctype_digit($resource)) {
                        return 'Selected resource team is invalid.';
                    }

                    return Team::query()->whereKey((int) $resource)->exists()
                        ? true
                        : 'Selected resource team does not exist.';
                })
                ->authorizeReassign($canMutate)
                ->onReassign(static function (PlanningTask $task, string|int|null $teamId, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): ComponentInteractionResult {
                    $resolvedTeamId = $teamId !== null && $teamId !== '' && is_numeric($teamId) ? (int) $teamId : null;

                    if ($resolvedTeamId === null || ! Team::query()->whereKey($resolvedTeamId)->exists()) {
                        throw ValidationException::withMessages([
                            'resource' => ['Selected resource team does not exist.'],
                        ]);
                    }

                    $updates = ['team_id' => $resolvedTeamId];

                    if ($start !== null) {
                        $updates['starts_at'] = $start;
                    }

                    if ($end !== null) {
                        $updates['ends_at'] = $end;
                    }

                    $task->update($updates);

                    return ComponentInteractionResult::updated(
                        $task->fresh(['parent', 'children', 'dependsOn', 'team', 'assignee']),
                    );
                }),

            TableView::make(),
        ];
    }
}
