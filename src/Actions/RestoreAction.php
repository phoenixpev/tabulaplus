<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Enums\ActionVariant;

/**
 * Built-in SoftDeletes restore preset for row and bulk actions.
 *
 * @template TRow of Model = Model
 *
 * @extends BulkAction<TRow>
 */
class RestoreAction extends BulkAction
{
    public static function make(string $key = 'restore', ?string $label = 'Restore'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Secondary;
        $this->icon = 'arrow-uturn-left';
        $this->authorize = static fn (Request $request, mixed $row = null): bool => $row === null
            || ! method_exists($row, 'trashed')
            || (bool) $row->trashed();

        $this->eligibleWhen(
            static fn (mixed $row): bool => ! method_exists($row, 'trashed') || (bool) $row->trashed(),
            'Only deleted records can be restored.',
        );

        $this->handle(static function (mixed $target): ActionResult {
            if ($target instanceof Collection) {
                $target->each(static fn (Model $model) => method_exists($model, 'restore') ? $model->restore() : null);

                return ActionResult::success("Restored {$target->count()} records.")
                    ->clearSelection()
                    ->refreshTable();
            }

            if ($target instanceof Model && method_exists($target, 'restore')) {
                $target->restore();
            }

            return ActionResult::success('Record restored.')->refreshTable();
        });
    }

    public function includesTrashed(): bool
    {
        return true;
    }
}
