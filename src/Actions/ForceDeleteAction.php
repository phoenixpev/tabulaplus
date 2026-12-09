<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Tabula\Enums\ActionVariant;

/**
 * Built-in permanent force-delete preset for row and bulk actions.
 *
 * @template TRow of Model = Model
 *
 * @extends BulkAction<TRow>
 */
class ForceDeleteAction extends BulkAction
{
    public static function make(string $key = 'force_delete', ?string $label = 'Force Delete'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Danger;
        $this->aiRequiresDangerAck = true;
        $this->aiDangerConfirmPhrase = 'DELETE';
        $this->icon = 'trash';
        $this->confirm = ActionConfirm::make(
            'Permanently delete?',
            'This record will be permanently destroyed and cannot be restored.',
            trans('tabula::tabula.actions.confirm'),
            trans('tabula::tabula.actions.cancel'),
        );

        $this->handle(static function (mixed $target): ActionResult {
            if ($target instanceof Collection) {
                $target->each(static fn (Model $model) => $model->forceDelete());

                return ActionResult::success("Permanently deleted {$target->count()} records.")
                    ->clearSelection()
                    ->refreshTable();
            }

            if ($target instanceof Model) {
                $target->forceDelete();
            }

            return ActionResult::success('Record permanently deleted.')->refreshTable();
        });
    }

    public function includesTrashed(): bool
    {
        return true;
    }
}
