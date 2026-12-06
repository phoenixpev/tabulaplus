<?php

declare(strict_types=1);

namespace App\Tables\Actions;

use App\Models\Order;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Enums\ActionVariant;

/**
 * Reusable BulkAction subclass reassigning selected orders to a target Team transactionally.
 *
 * @extends BulkAction<Order>
 */
final class BulkReassignTeamAction extends BulkAction
{
    public static function make(string $key = 'bulk_reassign_team', ?string $label = 'Reassign Team'): static
    {
        return new self($key, $label);
    }

    protected function setUp(): void
    {
        $this
            ->icon('users')
            ->variant(ActionVariant::Secondary)
            ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
            ->transactional(true)
            ->fields([
                ActionField::select(
                    'team_id',
                    'Target Team',
                    static fn (): array => Team::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                        ->all(),
                )
                    ->required()
                    ->rules(['required', 'exists:teams,id']),
            ])
            ->handle(static function (Collection $rows, array $input): ActionResult {
                $teamId = (int) ($input['team_id'] ?? 0);
                $team = Team::query()->findOrFail($teamId);

                $count = DB::transaction(static function () use ($rows, $team): int {
                    $updated = 0;

                    foreach ($rows as $row) {
                        if (! $row instanceof Order) {
                            continue;
                        }

                        $row->forceFill(['team_id' => $team->id])->save();
                        $updated++;
                    }

                    return $updated;
                });

                return ActionResult::success("Reassigned {$count} order(s) to {$team->name}.")
                    ->clearSelection()
                    ->refreshTable();
            });
    }
}
