<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Enums\ActionVariant;

/**
 * Schema-driven header modal creation preset.
 *
 * @template TRow of Model = Model
 *
 * @extends HeaderAction<TRow>
 */
class CreateAction extends HeaderAction
{
    /** @var class-string<Model>|null */
    protected ?string $modelClass = null;

    protected ?Closure $createUsingCallback = null;

    public static function make(string $key = 'create', ?string $label = 'Create'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Primary;
        $this->icon = 'plus';

        $this->handle(function (array $input, Request $request, ActionContext $context): ActionResult {
            if ($this->createUsingCallback !== null) {
                $created = ($this->createUsingCallback)($input, $request, $context);

                if ($created instanceof ActionResult) {
                    return $created;
                }

                return ActionResult::success('Record created.')
                    ->refreshTable()
                    ->meta($created instanceof Model ? ['created_key' => $context->encodeRowKey($created)] : []);
            }

            $modelClass = $this->modelClass ?? $context->table->query()->getModel()::class;
            /** @var Model $model */
            $model = new $modelClass;
            $model->forceFill($input)->save();

            return ActionResult::success('Record created.')
                ->refreshTable()
                ->meta(['created_key' => $context->encodeRowKey($model)]);
        });
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function model(string $modelClass): static
    {
        $this->modelClass = $modelClass;

        return $this;
    }

    public function createUsing(Closure $callback): static
    {
        $this->createUsingCallback = $callback;

        return $this;
    }
}
