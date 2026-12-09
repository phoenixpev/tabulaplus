<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Enums\ActionVariant;
use Tabula\Events\ApprovalBreakGlassUsed;
use Tabula\Exceptions\ApprovalConflictException;
use UnitEnum;

/**
 * Composite workflow preset supporting single-step Approve/Reject transitions and multi-stage ApprovalChain orchestration.
 *
 * @template TRow of Model = Model
 *
 * @extends TransitionAction<TRow>
 */
class ApprovalAction extends TransitionAction
{
    protected string $approveState = 'approved';

    protected string $rejectState = 'rejected';

    protected ?string $reasonColumn = null;

    protected ?string $reviewedByColumn = null;

    protected ?string $reviewedAtColumn = null;

    protected Closure|string|null $notificationClass = null;

    protected ?Closure $recipientResolver = null;

    protected ?Closure $auditCallback = null;

    protected ?ApprovalChain $approvalChain = null;

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Primary;
        $this->icon = 'check-badge';

        $this->fields($this->buildBaseFields(chain: null, includeReturn: false, requireCommentOnReject: true, requireCommentOnApprove: false));

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $decisionRaw = strtolower((string) ($input['decision'] ?? 'approve'));
            $reason = isset($input['reason']) && is_string($input['reason']) ? $input['reason'] : null;

            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);

            if ($this->approvalChain !== null) {
                $engine = ApprovalEngine::resolveInstance();
                $decisionEnum = match ($decisionRaw) {
                    'reject' => ApprovalDecision::Reject,
                    'return' => ApprovalDecision::Return,
                    default => ApprovalDecision::Approve,
                };

                $lastOutcome = null;

                foreach ($models as $model) {
                    if (! $model instanceof Model) {
                        continue;
                    }

                    $outcome = $engine->recordDecision(
                        chain: $this->approvalChain,
                        model: $model,
                        decision: $decisionEnum,
                        request: $request,
                        input: $input,
                        actionColumns: [
                            'reason_column' => $this->reasonColumn,
                            'reviewed_by_column' => $this->reviewedByColumn,
                            'reviewed_at_column' => $this->reviewedAtColumn,
                        ],
                        actionKey: $this->key,
                        extraGuard: $this->makerChecker,
                    );

                    if ($this->beforeSaveCallback !== null) {
                        ($this->beforeSaveCallback)($outcome->model, $input, $request, $context);
                    }

                    if ($this->auditCallback !== null) {
                        ($this->auditCallback)($outcome->model, $decisionRaw, $reason, $request, $context);
                    }

                    $this->dispatchDecisionNotification($outcome->model, $decisionRaw, $reason, $request);
                    $lastOutcome = $outcome;
                }

                if ($target instanceof Collection) {
                    $verb = match ($decisionRaw) {
                        'reject' => 'Rejected',
                        'return' => 'Returned',
                        default => 'Approved',
                    };

                    return ActionResult::success("{$verb} {$models->count()} record(s).")
                        ->clearSelection()
                        ->refreshTable();
                }

                $message = $lastOutcome?->message ?? 'Approval updated.';
                $result = ActionResult::success($message)
                    ->meta([
                        'approval' => $lastOutcome !== null ? [
                            'outcome' => $lastOutcome->outcome,
                            'stage_key' => $lastOutcome->nextStageKey,
                            'status' => $lastOutcome->request->status->value,
                        ] : null,
                    ]);

                return $request->input('scope') === 'detail'
                    ? $result->refreshDetail()
                    : $result->refreshRow($lastOutcome?->model ?? $models->first());
            }

            // Single-step BC path (optional standalone MakerCheckerGuard)
            $isRejected = $decisionRaw === 'reject';
            $nextState = $isRejected ? $this->rejectState : $this->approveState;

            foreach ($models as $model) {
                if (! $model instanceof Model) {
                    continue;
                }

                $runForModel = function () use ($model, $input, $request, $context, $isRejected, $nextState, $decisionRaw, $reason): void {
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

                    $updates = [$this->transitionColumn => $nextState];

                    if ($isRejected && $this->reasonColumn !== null && $reason !== null) {
                        $updates[$this->reasonColumn] = $reason;
                    }

                    if ($this->reviewedByColumn !== null && $request->user() !== null) {
                        $updates[$this->reviewedByColumn] = $request->user()->getAuthIdentifier();
                    }

                    if ($this->reviewedAtColumn !== null) {
                        $updates[$this->reviewedAtColumn] = now();
                    }

                    $locked->forceFill($updates);

                    if ($this->beforeSaveCallback !== null) {
                        ($this->beforeSaveCallback)($locked, $input, $request, $context);
                    }

                    $locked->save();
                    $model->setRawAttributes($locked->getAttributes(), true);

                    if ($this->auditCallback !== null) {
                        ($this->auditCallback)($locked, $decisionRaw, $reason, $request, $context);
                    }

                    $this->dispatchDecisionNotification($locked, $decisionRaw, $reason, $request);
                };

                $conn = $model->getConnectionName();

                if ($this->makerChecker !== null && DB::connection($conn)->transactionLevel() === 0) {
                    DB::connection($conn)->transaction($runForModel);
                } else {
                    $runForModel();
                }
            }

            $verb = $isRejected ? 'Rejected' : 'Approved';

            if ($target instanceof Collection) {
                return ActionResult::success("{$verb} {$models->count()} record(s).")
                    ->clearSelection()
                    ->refreshTable();
            }

            if ($request->input('scope') === 'detail') {
                return ActionResult::success("{$verb} successfully.")
                    ->refreshDetail();
            }

            return ActionResult::success("{$verb} successfully.")
                ->refreshRow($models->first());
        });
    }

    public function chain(?ApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        if ($chain !== null) {
            $this->transitionColumn = $chain->getStatusColumn();
        }

        return $this;
    }

    public function getChain(): ?ApprovalChain
    {
        return $this->approvalChain;
    }

    public function approveTo(string|int|BackedEnum|UnitEnum $state): static
    {
        $this->approveState = $this->normalizeStateValue($state);

        return $this;
    }

    public function rejectTo(string|int|BackedEnum|UnitEnum $state): static
    {
        $this->rejectState = $this->normalizeStateValue($state);

        return $this;
    }

    public function reasonColumn(?string $column): static
    {
        $this->reasonColumn = $column;

        return $this;
    }

    public function reviewedByColumn(?string $column): static
    {
        $this->reviewedByColumn = $column;

        return $this;
    }

    public function reviewedAtColumn(?string $column): static
    {
        $this->reviewedAtColumn = $column;

        return $this;
    }

    /**
     * @param  class-string|Closure(mixed, string, ?string, Request): object  $notification
     */
    public function notify(Closure|string $notification, ?Closure $recipientResolver = null): static
    {
        $this->notificationClass = $notification;
        $this->recipientResolver = $recipientResolver;

        return $this;
    }

    public function audit(Closure $callback): static
    {
        $this->auditCallback = $callback;

        return $this;
    }

    public function getFields(): array
    {
        if ($this->approvalChain === null) {
            return $this->appendBreakGlassFields($this->fields, $this->makerChecker);
        }

        $requireRejectComment = false;
        $requireApproveComment = true;
        $stages = $this->approvalChain->getStages();

        foreach ($stages as $stage) {
            if ($stage->requiresCommentOnReject()) {
                $requireRejectComment = true;
            }

            if (! $stage->requiresCommentOnApprove()) {
                $requireApproveComment = false;
            }
        }

        if ($stages === []) {
            $requireApproveComment = false;
            $requireRejectComment = true;
        }

        $base = $this->buildBaseFields(
            chain: $this->approvalChain,
            includeReturn: $this->approvalChain->hasAnyReturnableStage(),
            requireCommentOnReject: $requireRejectComment,
            requireCommentOnApprove: $requireApproveComment,
        );

        return $this->appendEffectiveBreakGlassFields($base);
    }

    public function validateInputForRow(array $rawInput, Request $request, mixed $row = null, ?array $validateOnly = null): array
    {
        if ($this->approvalChain === null || ! $row instanceof Model) {
            return parent::validateInputForRow($rawInput, $request, $row, $validateOnly);
        }

        $fields = $this->resolveFieldsForRow($row, $request);

        return ActionField::validateFields(
            fields: $fields,
            rawInput: $rawInput,
            request: $request,
            errorPrefix: 'input',
            validateOnly: $validateOnly,
        );
    }

    public function toSchemaForRow(mixed $row, Request $request, bool $forBulk = false): array
    {
        $schema = $this->toSchema($request, $forBulk);

        if ($this->approvalChain === null || ! $row instanceof Model || $forBulk) {
            return $schema;
        }

        $fields = $this->resolveFieldsForRow($row, $request, narrowBreakGlass: true);
        $schema['fields'] = array_map(
            static fn (ActionField $field): array => $field->toSchema($request),
            $fields,
        );

        return $schema;
    }

    public function isRowEligible(mixed $row, Request $request): bool
    {
        if (! parent::isRowEligible($row, $request)) {
            return false;
        }

        if ($this->approvalChain !== null && $row instanceof Model) {
            $eval = ApprovalEngine::resolveInstance()->evaluateActorState(
                $this->approvalChain,
                $row,
                $request,
                extraGuard: $this->makerChecker,
            );

            return $eval['request'] !== null && $eval['request']->status === ApprovalStatus::Pending;
        }

        return true;
    }

    public function isAuthorized(Request $request, mixed $row = null): bool
    {
        if ($this->approvalChain === null) {
            return parent::isAuthorized($request, $row);
        }

        if (! Action::isAuthorized($request, $row)) {
            return false;
        }

        if ($row !== null && $this->fromStates !== [] && ! $this->rowInFromStates($row)) {
            return false;
        }

        if ($row instanceof Model) {
            $eval = ApprovalEngine::resolveInstance()->evaluateActorState(
                $this->approvalChain,
                $row,
                $request,
                extraGuard: $this->makerChecker,
            );

            return $eval['can_act'];
        }

        return true;
    }

    public function resolveDisabledReason(mixed $row, Request $request): ?string
    {
        if ($this->approvalChain !== null && $row instanceof Model) {
            if ($this->disabledReasonResolver !== null) {
                $custom = parent::resolveDisabledReason($row, $request);

                if ($custom !== null) {
                    return $custom;
                }
            }

            $failure = $this->resolveRowFailureReason($row, $request);

            return $failure['message'];
        }

        return parent::resolveDisabledReason($row, $request);
    }

    public function resolveRowFailureReason(mixed $row, Request $request): array
    {
        if ($this->approvalChain !== null && $row instanceof Model) {
            $eval = ApprovalEngine::resolveInstance()->evaluateActorState(
                $this->approvalChain,
                $row,
                $request,
                extraGuard: $this->makerChecker,
            );

            if ($eval['request'] === null || $eval['request']->status !== ApprovalStatus::Pending) {
                return [
                    'code' => 'already_decided',
                    'message' => trans('tabula::tabula.approvals.already_decided'),
                ];
            }

            if ($eval['already_voted']) {
                return [
                    'code' => 'already_decided',
                    'message' => trans('tabula::tabula.approvals.already_decided'),
                ];
            }

            if ($eval['maker_blocked'] && ! $eval['can_break_glass']) {
                return [
                    'code' => 'maker_checker_violation',
                    'message' => $eval['maker_result']?->reason ?? trans('tabula::tabula.approvals.maker_checker_denied'),
                ];
            }

            if (! $eval['stage_authorized']) {
                return [
                    'code' => 'stage_unauthorized',
                    'message' => trans('tabula::tabula.approvals.stage_unauthorized'),
                ];
            }

            return [
                'code' => 'ineligible',
                'message' => $this->getIneligibleReason($row, $request),
            ];
        }

        return parent::resolveRowFailureReason($row, $request);
    }

    /**
     * @return list<ActionField>
     */
    private function resolveFieldsForRow(Model $row, Request $request, bool $narrowBreakGlass = false): array
    {
        if ($this->approvalChain === null) {
            return $this->getFields();
        }

        $eval = ApprovalEngine::resolveInstance()->evaluateActorState(
            $this->approvalChain,
            $row,
            $request,
            extraGuard: $this->makerChecker,
        );
        $activeStage = $eval['active_stage'];
        $includeReturn = false;

        if ($activeStage !== null && $activeStage->allowsReturn()) {
            $idx = $this->approvalChain->getStageIndex($activeStage->getKey()) ?? 0;
            $includeReturn = $idx > 0 || $activeStage->getReturnToStageKey() !== null;
        }

        $base = $this->buildBaseFields(
            chain: $this->approvalChain,
            includeReturn: $includeReturn,
            requireCommentOnReject: $activeStage?->requiresCommentOnReject() ?? true,
            requireCommentOnApprove: $activeStage?->requiresCommentOnApprove() ?? false,
        );

        if ($narrowBreakGlass && ! $eval['can_break_glass']) {
            return $base;
        }

        return $this->appendEffectiveBreakGlassFields($base);
    }

    /**
     * @return list<ActionField>
     */
    private function buildBaseFields(
        ?ApprovalChain $chain,
        bool $includeReturn,
        bool $requireCommentOnReject,
        bool $requireCommentOnApprove,
    ): array {
        $options = [
            'approve' => 'Approve',
            'reject' => 'Reject',
        ];

        if ($includeReturn) {
            $options['return'] = 'Return to previous stage';
        }

        $reason = ActionField::textarea('reason', $chain !== null ? 'Comment / Reason' : 'Rejection Reason')
            ->rules(['nullable', 'string', 'max:500']);

        if ($chain === null) {
            $reason->visibleWhen('decision', 'reject')
                ->requiredWhen('decision', 'reject');
        } elseif ($requireCommentOnApprove && $requireCommentOnReject) {
            $reason->required();
        } elseif ($requireCommentOnReject) {
            if ($includeReturn) {
                $reason->requiredWhen('decision', 'in', ['reject', 'return']);
            } else {
                $reason->requiredWhen('decision', 'reject');
            }
        } elseif ($requireCommentOnApprove) {
            $reason->requiredWhen('decision', 'approve');
        }

        return [
            ActionField::select('decision', 'Decision', $options)
                ->required()
                ->default('approve'),
            $reason,
        ];
    }

    /**
     * @param  list<ActionField>  $baseFields
     * @return list<ActionField>
     */
    private function appendEffectiveBreakGlassFields(array $baseFields): array
    {
        $chainGuard = $this->approvalChain?->getMakerChecker();
        $actionGuard = $this->makerChecker;
        $bgGuards = array_values(array_filter(
            [$chainGuard, $actionGuard !== $chainGuard ? $actionGuard : null],
            static fn (?MakerCheckerGuard $g): bool => $g !== null && $g->hasBreakGlass(),
        ));

        if ($bgGuards === []) {
            return $baseFields;
        }

        $requireReason = false;
        $minLength = 1;

        foreach ($bgGuards as $bgGuard) {
            if ($bgGuard->requiresBreakGlassReason()) {
                $requireReason = true;
                $minLength = max($minLength, $bgGuard->getMinBreakGlassReasonLength());
            }
        }

        return $this->appendBreakGlassFields($baseFields, $bgGuards[0], $requireReason, $minLength);
    }

    private function dispatchDecisionNotification(Model $model, string $decision, ?string $reason, Request $request): void
    {
        if ($this->notificationClass === null) {
            return;
        }

        $recipient = $this->recipientResolver !== null
            ? ($this->recipientResolver)($model, $request)
            : $model;

        if ($recipient === null) {
            return;
        }

        $notification = $this->notificationClass instanceof Closure
            ? ($this->notificationClass)($model, $decision, $reason, $request)
            : Container::getInstance()->make($this->notificationClass, [
                'model' => $model,
                'decision' => $decision,
                'reason' => $reason,
            ]);

        Notification::send($recipient, $notification);
    }
}
