<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Enums\ActionVariant;

/**
 * Built-in delete preset supporting single-row and bulk deletion with optional SoftDeletes undo.
 *
 * @template TRow of Model = Model
 *
 * @extends BulkAction<TRow>
 */
class DeleteAction extends BulkAction
{
    protected bool $enableUndo = false;

    protected int $undoTtlSeconds = 30;

    protected string $undoLabel = 'Undo';

    public static function make(string $key = 'delete', ?string $label = 'Delete'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Danger;
        $this->icon = 'trash';
        $this->confirm = ActionConfirm::make(
            'Delete record?',
            'This action may remove the selected records.',
            trans('tabula::tabula.actions.confirm'),
            trans('tabula::tabula.actions.cancel'),
        );

        $this->undo('restore_deleted', function (array $payload, Request $request, ActionContext $context): ActionResult {
            /** @var list<string> $keys */
            $keys = array_values(array_map('strval', (array) ($payload['keys'] ?? [])));
            $models = $context->resolveRows($keys, withTrashed: true);
            $models->each(static fn (Model $model) => method_exists($model, 'restore') ? $model->restore() : null);

            return ActionResult::success('Restored deleted records.')->refreshTable();
        });

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            if ($target instanceof Collection) {
                $first = $target->first();
                $usesSoftDeletes = $first instanceof Model && in_array(SoftDeletes::class, class_uses_recursive($first), true);
                $keys = [];

                foreach ($target as $item) {
                    if ($item instanceof Model) {
                        if ($this->enableUndo && $usesSoftDeletes) {
                            $keys[] = $context->encodeRowKey($item);
                        }

                        $item->delete();
                    }
                }

                $count = $target->count();
                $result = ActionResult::success("Deleted {$count} records.")
                    ->clearSelection()
                    ->refreshTable();

                if ($this->enableUndo && $usesSoftDeletes && $keys !== []) {
                    $result->undoable($this->undoLabel, $this->undoTtlSeconds, 'restore_deleted', ['keys' => $keys]);
                }

                return $result;
            }

            if ($target instanceof Model) {
                $usesSoftDeletes = in_array(SoftDeletes::class, class_uses_recursive($target), true);
                $encodedKey = ($this->enableUndo && $usesSoftDeletes) ? $context->encodeRowKey($target) : null;
                $target->delete();

                $result = ActionResult::success('Record deleted.')->refreshTable();

                if ($encodedKey !== null) {
                    $result->undoable($this->undoLabel, $this->undoTtlSeconds, 'restore_deleted', ['keys' => [$encodedKey]]);
                }

                return $result;
            }

            return ActionResult::success();
        });
    }

    public function undoable(bool $enabled = true, int $ttlSeconds = 30, string $label = 'Undo'): static
    {
        $this->enableUndo = $enabled;
        $this->undoTtlSeconds = max(1, $ttlSeconds);
        $this->undoLabel = $label;

        return $this;
    }
}
