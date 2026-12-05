<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Enums\ActionVariant;
use UnitEnum;

/**
 * State-machine transition action deriving per-row authorization and bulk cohort/eligibility guards from valid `from` states.
 *
 * @template TRow of Model = Model
 *
 * @extends Action<TRow>
 */
class TransitionAction extends Action
{
    protected string $transitionColumn = 'status';

    /** @var list<string> */
    protected array $fromStates = [];

    protected string $toState = '';

    protected ?Closure $beforeSaveCallback = null;

    protected ?Closure $afterTransitionCallback = null;

    protected bool $includeNoteField = false;

    protected bool $noteRequired = false;

    protected string $noteFieldName = 'note';

    protected string $noteAttribute = '';

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Primary;

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);

            foreach ($models as $model) {
                if (! $model instanceof Model) {
                    continue;
                }

                $model->forceFill([$this->transitionColumn => $this->toState]);

                if ($this->noteAttribute !== '' && array_key_exists($this->noteFieldName, $input)) {
                    $model->forceFill([$this->noteAttribute => $input[$this->noteFieldName]]);
                }

                if ($this->beforeSaveCallback !== null) {
                    ($this->beforeSaveCallback)($model, $input, $request, $context);
                }

                $model->save();

                if ($this->afterTransitionCallback !== null) {
                    ($this->afterTransitionCallback)($model, $input, $request, $context);
                }
            }

            if ($target instanceof Collection) {
                return ActionResult::success("Transitioned {$models->count()} record(s) to {$this->toState}.")
                    ->clearSelection()
                    ->refreshTable();
            }

            return ActionResult::success("Updated to {$this->toState}.")
                ->refreshRow($models->first());
        });
    }

    public function column(string $column): static
    {
        $this->transitionColumn = $column;
        $this->syncStateConstraints();

        return $this;
    }

    /**
     * @param  list<string|int|BackedEnum|UnitEnum>|string|int|BackedEnum|UnitEnum  $states
     */
    public function from(array|string|int|BackedEnum|UnitEnum $states): static
    {
        $list = is_array($states) ? $states : [$states];
        $this->fromStates = array_values(array_map($this->normalizeStateValue(...), $list));
        $this->syncStateConstraints();

        return $this;
    }

    public function to(string|int|BackedEnum|UnitEnum $state): static
    {
        $this->toState = $this->normalizeStateValue($state);

        return $this;
    }

    public function note(
        bool $required = false,
        string $fieldName = 'note',
        string $label = 'Note',
        string $attribute = '',
    ): static {
        $this->includeNoteField = true;
        $this->noteRequired = $required;
        $this->noteFieldName = $fieldName;
        $this->noteAttribute = $attribute;

        $field = ActionField::textarea($fieldName, $label);

        if ($required) {
            $field->required()->rules(['required', 'string', 'max:500']);
        } else {
            $field->rules(['nullable', 'string', 'max:500']);
        }

        $this->fields = array_values(array_merge($this->fields, [$field]));

        return $this;
    }

    public function beforeSave(Closure $callback): static
    {
        $this->beforeSaveCallback = $callback;

        return $this;
    }

    public function afterTransition(Closure $callback): static
    {
        $this->afterTransitionCallback = $callback;

        return $this;
    }

    public function isAuthorized(Request $request, mixed $row = null): bool
    {
        if (! parent::isAuthorized($request, $row)) {
            return false;
        }

        if ($row !== null && $this->fromStates !== []) {
            return $this->rowInFromStates($row);
        }

        return true;
    }

    protected function syncStateConstraints(): void
    {
        if ($this->fromStates !== []) {
            $from = $this->fromStates;
            $col = $this->transitionColumn;

            $this->eligibleWhen(
                fn (mixed $row): bool => $this->rowMatchesFromStates($row, $col, $from),
                sprintf('Only records with %s in [%s] are eligible.', $col, implode(', ', $from)),
            );

            if (count($this->fromStates) === 1) {
                $this->matchSelectedBy([$this->transitionColumn], "All selected records must share the same {$this->transitionColumn}.");
            }
        }
    }

    protected function rowInFromStates(mixed $row): bool
    {
        return $this->rowMatchesFromStates($row, $this->transitionColumn, $this->fromStates);
    }

    /**
     * @param  list<string>  $fromStates
     */
    private function rowMatchesFromStates(mixed $row, string $column, array $fromStates): bool
    {
        $raw = data_get($row, $column);

        if ($raw === null) {
            return false;
        }

        return in_array($this->normalizeStateValue($raw), $fromStates, true);
    }

    protected function normalizeStateValue(mixed $state): string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        if ($state instanceof UnitEnum) {
            return $state->name;
        }

        return (string) $state;
    }
}
