<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Enums\ActionVariant;
use Tabula\Events\ApprovalBreakGlassUsed;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Support\ScalarNormalizer;
use UnitEnum;

/**
 * State-machine transition action deriving per-row authorization, cohort/eligibility guards, and optional maker-checker checks.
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

    protected ?MakerCheckerGuard $makerChecker = null;

    protected bool $autoMatchCohort = false;

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Primary;

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);

            foreach ($models as $model) {
                if (! $model instanceof Model) {
                    continue;
                }

                $runForModel = function () use ($model, $input, $request, $context): void {
                    $locked = $this->makerChecker !== null
                        ? ($model->newQuery()->where($model->getQualifiedKeyName(), $model->getKey())->lockForUpdate()->first() ?? $model)
                        : $model;

                    if ($this->fromStates !== [] && ! $this->rowInFromStates($locked)) {
                        throw ApprovalConflictException::stateConflict($locked);
                    }

                    if ($this->makerChecker !== null) {
                        $mcResult = $this->makerChecker->evaluate($request, $locked);
                        $breakGlass = $this->makerChecker->enforceOrConsumeBreakGlass($input, $mcResult);

                        if ($breakGlass['used_break_glass']) {
                            event(new ApprovalBreakGlassUsed(
                                model: $locked,
                                actor: $request->user(),
                                reason: $breakGlass['reason'],
                                violatedColumns: $mcResult->violatedColumns,
                                actionKey: $this->key,
                                ipAddress: $request->ip(),
                            ));
                        }
                    }

                    $locked->forceFill([$this->transitionColumn => $this->toState]);

                    if ($this->noteAttribute !== '' && array_key_exists($this->noteFieldName, $input)) {
                        $locked->forceFill([$this->noteAttribute => $input[$this->noteFieldName]]);
                    }

                    if ($this->beforeSaveCallback !== null) {
                        ($this->beforeSaveCallback)($locked, $input, $request, $context);
                    }

                    $locked->save();
                    $model->setRawAttributes($locked->getAttributes(), true);

                    if ($this->afterTransitionCallback !== null) {
                        ($this->afterTransitionCallback)($locked, $input, $request, $context);
                    }
                };

                $conn = $model->getConnectionName();

                if ($this->makerChecker !== null && DB::connection($conn)->transactionLevel() === 0) {
                    DB::connection($conn)->transaction($runForModel);
                } else {
                    $runForModel();
                }
            }

            if ($target instanceof Collection) {
                return ActionResult::success("Transitioned {$models->count()} record(s) to {$this->toState}.")
                    ->clearSelection()
                    ->refreshTable();
            }

            $first = $models->first();

            if ($request->input('scope') === 'detail') {
                return ActionResult::success("Updated to {$this->toState}.")
                    ->refreshDetail();
            }

            return ActionResult::success("Updated to {$this->toState}.")
                ->refreshRow($first);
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

    public function makerChecker(?MakerCheckerGuard $guard): static
    {
        $this->makerChecker = $guard;

        return $this;
    }

    public function preventSelfApproval(?string $creatorColumn = 'created_by', ?string $modifierColumn = null): static
    {
        $this->makerChecker = MakerCheckerGuard::make()
            ->creatorColumn($creatorColumn)
            ->modifierColumn($modifierColumn);

        return $this;
    }

    public function getMakerChecker(): ?MakerCheckerGuard
    {
        return $this->makerChecker;
    }

    public function matchSelectedBy(array|Closure $columns, ?string $reason = null): static
    {
        $this->autoMatchCohort = false;

        return parent::matchSelectedBy($columns, $reason);
    }

    public function allowPartialFailures(bool $enabled = true): static
    {
        if ($enabled && $this->autoMatchCohort) {
            $this->matchColumns = [];
            $this->matchReason = null;
            $this->autoMatchCohort = false;
        }

        return parent::allowPartialFailures($enabled);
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

    /**
     * @return list<ActionField>
     */
    public function getFields(): array
    {
        return $this->appendBreakGlassFields($this->fields, $this->makerChecker);
    }

    public function isAuthorized(Request $request, mixed $row = null): bool
    {
        if (! parent::isAuthorized($request, $row)) {
            return false;
        }

        if ($row !== null && $this->fromStates !== [] && ! $this->rowInFromStates($row)) {
            return false;
        }

        if ($row !== null && $this->makerChecker !== null) {
            $mcResult = $this->makerChecker->evaluate($request, $row);

            if (! $mcResult->allowed && ! $mcResult->canBreakGlass) {
                return false;
            }
        }

        return true;
    }

    public function resolveDisabledReason(mixed $row, Request $request): ?string
    {
        $custom = parent::resolveDisabledReason($row, $request);

        if ($this->disabledReasonResolver !== null && $custom !== null) {
            return $custom;
        }

        if ($row !== null && $this->makerChecker !== null) {
            $mcResult = $this->makerChecker->evaluate($request, $row);

            if (! $mcResult->allowed && ! $mcResult->canBreakGlass) {
                return $mcResult->reason ?? trans('tabula::tabula.approvals.maker_checker_denied');
            }
        }

        return $custom;
    }

    public function resolveRowFailureReason(mixed $row, Request $request): array
    {
        if ($row !== null && $this->makerChecker !== null) {
            $mcResult = $this->makerChecker->evaluate($request, $row);

            if (! $mcResult->allowed && ! $mcResult->canBreakGlass) {
                return [
                    'code' => 'maker_checker_violation',
                    'message' => $mcResult->reason ?? trans('tabula::tabula.approvals.maker_checker_denied'),
                ];
            }
        }

        return parent::resolveRowFailureReason($row, $request);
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

            if (count($this->fromStates) === 1 && ! $this->allowsPartialFailures() && (! $this->hasCohortConstraint() || $this->autoMatchCohort)) {
                $this->matchColumns = [$this->transitionColumn];
                $this->matchReason = "All selected records must share the same {$this->transitionColumn}.";
                $this->autoMatchCohort = true;
            }
        }
    }

    protected function rowInFromStates(mixed $row): bool
    {
        return $this->rowMatchesFromStates($row, $this->transitionColumn, $this->fromStates);
    }

    /**
     * @param  list<ActionField>  $baseFields
     * @return list<ActionField>
     */
    protected function appendBreakGlassFields(
        array $baseFields,
        ?MakerCheckerGuard $guard,
        ?bool $requireReasonOverride = null,
        ?int $minReasonLengthOverride = null,
    ): array {
        if ($guard === null || ! $guard->hasBreakGlass()) {
            return $baseFields;
        }

        foreach ($baseFields as $existing) {
            if ($existing->getName() === 'break_glass') {
                return $baseFields;
            }
        }

        $checkbox = ActionField::checkbox('break_glass', 'Break-glass Override')
            ->default(false);

        $reason = ActionField::textarea('break_glass_reason', 'Break-glass Justification')
            ->visibleWhen('break_glass', 'truthy');

        $requireReason = $requireReasonOverride ?? $guard->requiresBreakGlassReason();
        $minLen = max(1, $minReasonLengthOverride ?? $guard->getMinBreakGlassReasonLength());

        if ($requireReason) {
            $reason->requiredWhen('break_glass', 'truthy')
                ->min($minLen)
                ->rules(['string', "min:{$minLen}", 'max:500']);
        } else {
            $reason->rules(['nullable', 'string', 'max:500']);
        }

        return [...$baseFields, $checkbox, $reason];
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
        return ScalarNormalizer::toString($state);
    }
}
