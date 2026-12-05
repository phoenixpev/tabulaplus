<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Built-in model replication preset cloning rows via Model::replicate($except).
 *
 * @template TRow of Model = Model
 *
 * @extends RowAction<TRow>
 */
class DuplicateAction extends RowAction
{
    /** @var list<string>|null */
    protected ?array $exceptAttributes = null;

    protected ?Closure $beforeSaveCallback = null;

    public static function make(string $key = 'duplicate', ?string $label = 'Duplicate'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->icon = 'document-duplicate';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            if (! $target instanceof Model) {
                return ActionResult::error('DuplicateAction requires a model instance.');
            }

            $replica = $target->replicate($this->exceptAttributes);

            if ($this->beforeSaveCallback !== null) {
                ($this->beforeSaveCallback)($replica, $target, $input, $request);
            }

            $replica->save();

            return ActionResult::success('Record duplicated.')
                ->refreshTable()
                ->meta(['duplicated_key' => $context->encodeRowKey($replica)]);
        });
    }

    /**
     * @param  list<string>  $attributes
     */
    public function except(array $attributes): static
    {
        $this->exceptAttributes = array_values($attributes);

        return $this;
    }

    public function beforeSave(Closure $callback): static
    {
        $this->beforeSaveCallback = $callback;

        return $this;
    }
}
