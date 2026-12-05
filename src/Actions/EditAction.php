<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use UnitEnum;

/**
 * Schema-driven row edit modal preset hydrating current model values on GET action.modal.
 *
 * @template TRow of Model = Model
 *
 * @extends RowAction<TRow>
 */
class EditAction extends RowAction
{
    protected ?Closure $saveUsingCallback = null;

    protected ?Closure $fillUsingCallback = null;

    public static function make(string $key = 'edit', ?string $label = 'Edit'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->icon = 'pencil';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            if (! $target instanceof Model) {
                return ActionResult::error('EditAction requires a model instance.');
            }

            if ($this->saveUsingCallback !== null) {
                $result = ($this->saveUsingCallback)($target, $input, $request, $context);

                if ($result instanceof ActionResult) {
                    return $result;
                }
            } else {
                $target->forceFill($input)->save();
            }

            return ActionResult::success('Record updated.')->refreshRow($target->fresh() ?? $target);
        });
    }

    public function saveUsing(Closure $callback): static
    {
        $this->saveUsingCallback = $callback;

        return $this;
    }

    public function fillUsing(Closure $callback): static
    {
        $this->fillUsingCallback = $callback;

        return $this;
    }

    public function resolveModalProps(Request $request, mixed $row = null): array
    {
        if ($this->fillUsingCallback !== null) {
            $values = ($this->fillUsingCallback)($row, $request);

            return ['values' => is_array($values) ? $values : []];
        }

        $values = [];

        if ($row !== null) {
            foreach ($this->fields as $field) {
                $name = $field->getName();
                $raw = data_get($row, $name);

                if ($raw instanceof BackedEnum) {
                    $raw = $raw->value;
                } elseif ($raw instanceof UnitEnum) {
                    $raw = $raw->name;
                } elseif ($raw instanceof DateTimeInterface) {
                    $raw = $raw->format('Y-m-d');
                }

                $values[$name] = $raw;
            }
        }

        return ['values' => $values];
    }
}
