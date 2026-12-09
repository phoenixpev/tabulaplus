<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tabula\Actions\Concerns\InteractsWithApprovalSubmissionDriver;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Approvals\SubmissionDrivers\ChainApprovalSubmissionDriver;
use Tabula\Approvals\SubmissionDrivers\StatusTransitionSubmissionDriver;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Enums\ActionVariant;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Support\ScalarNormalizer;
use UnitEnum;

/**
 * Companion recall/withdrawal action allowing the submitter (or authorized actor) to cancel a pending approval submission.
 *
 * @template TRow of Model = Model
 *
 * @extends TransitionAction<TRow>
 */
class WithdrawApprovalAction extends TransitionAction
{
    use InteractsWithApprovalSubmissionDriver;

    protected string $withdrawToStatus = 'draft';

    protected ?Closure $beforeWithdrawCallback = null;

    protected ?Closure $afterWithdrawCallback = null;

    public static function make(string $key = 'withdraw_approval', ?string $label = 'Withdraw Submission'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Secondary;
        $this->icon = 'arrow-uturn-left';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);
            $lastResult = null;

            foreach ($models as $model) {
                if (! $model instanceof Model) {
                    continue;
                }

                $lastResult = $this->executeSingleWithdrawal($model, $input, $request);
            }

            if ($target instanceof Collection) {
                return ActionResult::success("Withdrew {$models->count()} submission(s).")
                    ->clearSelection()
                    ->refreshTable();
            }

            $meta = $lastResult !== null
                ? ['approval_submission' => $lastResult->toMetaArray($this->resolveDriverName())]
                : [];

            $actionResult = ActionResult::success($lastResult?->message ?? 'Submission withdrawn.')
                ->meta($meta);

            return $request->input('scope') === 'detail'
                ? $actionResult->refreshDetail()
                : $actionResult->refreshRow($models->first());
        });
    }

    public function chain(?ApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        if ($chain !== null) {
            $this->transitionColumn = $chain->getStatusColumn();

            if ($this->fromStates === []) {
                $this->from($chain->getPendingStatus());
            }
        }

        return $this;
    }

    public function withdrawTo(string|BackedEnum|UnitEnum $status): static
    {
        $this->withdrawToStatus = ScalarNormalizer::toString($status);

        return $this;
    }

    public function requireReason(bool $required = false, string $label = 'Withdrawal Reason'): static
    {
        $field = ActionField::textarea('reason', $label);

        if ($required) {
            $field->required()->rules(['required', 'string', 'max:500']);
        } else {
            $field->rules(['nullable', 'string', 'max:500']);
        }

        $filtered = array_values(array_filter(
            $this->fields,
            static fn (ActionField $existing): bool => $existing->getName() !== 'reason',
        ));
        $this->fields = [...$filtered, $field];

        return $this;
    }

    public function beforeWithdraw(Closure $callback): static
    {
        $this->beforeWithdrawCallback = $callback;

        return $this;
    }

    public function afterWithdraw(Closure $callback): static
    {
        $this->afterWithdrawCallback = $callback;

        return $this;
    }

    public function validateInput(array $rawInput, Request $request, ?array $validateOnly = null): array
    {
        $validated = parent::validateInput($rawInput, $request, $validateOnly);

        if ($this->getFields() === [] && array_key_exists('reason', $rawInput)) {
            $v = Validator::make(['reason' => $rawInput['reason']], [
                'reason' => ['nullable', 'string', 'max:500'],
            ]);

            if ($v->fails()) {
                throw ValidationException::withMessages(['input.reason' => $v->errors()->get('reason')]);
            }

            $validated['reason'] = $v->validated()['reason'] ?? null;
        }

        return $validated;
    }

    public function isRowEligible(mixed $row, Request $request): bool
    {
        if (! $this->resolveActiveDriver()->supportsWithdraw()) {
            return false;
        }

        if (! parent::isRowEligible($row, $request)) {
            return false;
        }

        if ($this->approvalChain !== null && $row instanceof Model) {
            $existing = ApprovalEngine::resolveInstance()->findRequest($this->approvalChain, $row, $request);

            return $existing !== null && $existing->status === ApprovalStatus::Pending;
        }

        return true;
    }

    public function isAuthorized(Request $request, mixed $row = null): bool
    {
        if (! $this->resolveActiveDriver()->supportsWithdraw()) {
            return false;
        }

        if (! parent::isAuthorized($request, $row)) {
            return false;
        }

        if ($row === null) {
            return $request->user() !== null || $this->hasExplicitAuthorize();
        }

        if ($row instanceof Model && $this->approvalChain !== null) {
            $existing = ApprovalEngine::resolveInstance()->findRequest($this->approvalChain, $row, $request);

            if ($existing === null || $existing->status !== ApprovalStatus::Pending) {
                return false;
            }
        }

        if (! $this->hasExplicitAuthorize() && $row instanceof Model) {
            return $this->isCurrentUserSubmitter($request, $row);
        }

        return true;
    }

    private function isCurrentUserSubmitter(Request $request, Model $row, ?ApprovalRequestData $existing = null): bool
    {
        $user = $request->user();

        if ($user === null) {
            return false;
        }

        $actorId = ScalarNormalizer::toNullableString($user->getAuthIdentifier(), allowBool: false);

        if ($actorId === null || $actorId === '') {
            return false;
        }

        $actorType = $user instanceof Model ? $user->getMorphClass() : $user::class;

        if ($this->approvalChain !== null) {
            $existing ??= ApprovalEngine::resolveInstance()->findRequest($this->approvalChain, $row, $request);

            if ($existing !== null && $existing->submittedById !== null) {
                if ($existing->submittedByType !== null && $existing->submittedByType !== '' && $actorType !== $existing->submittedByType) {
                    return false;
                }

                return $actorId === $existing->submittedById;
            }
        }

        $col = $this->submittedByColumn ?? 'submitted_by';
        $rawSubmitter = data_get($row, $col);

        if ($rawSubmitter !== null) {
            $submitterId = ScalarNormalizer::toNullableString($rawSubmitter, allowBool: false);

            return $submitterId !== null && $submitterId !== '' && $actorId === $submitterId;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function executeSingleWithdrawal(Model $model, array $input, Request $request): ApprovalSubmissionResult
    {
        $driver = $this->resolveActiveDriver();

        if (! $driver->supportsWithdraw()) {
            throw ApprovalSubmissionException::ineligible('Withdrawal is not supported by the active submission driver.');
        }

        $driverName = $this->resolveDriverName();
        $engine = ApprovalEngine::resolveInstance();
        $tenantScope = $engine->resolveTenantScope($request, $this->approvalChain);
        $cfg = array_merge(
            $this->approvalChain?->getSubmissionDriverOptions() ?? [],
            $this->driverOptions,
            [
                'status_column' => $this->transitionColumn,
                'withdraw_to_status' => $this->withdrawToStatus,
            ],
        );

        if ($this->toState !== '') {
            $cfg['withdraw_to_status'] = $this->toState;
        }

        if ($this->fromStates !== []) {
            $cfg['to_status'] = $this->fromStates[0];
        }

        return $this->executeWithSubmissionDriver(
            model: $model,
            driver: $driver,
            claimPrefix: 'tabula:approval-withdraw',
            lockConflictMessage: 'Approval withdrawal is already in progress.',
            txFailureMessage: 'Withdrawal failed.',
            externalFailureMessage: 'External withdrawal failed.',
            prepare: fn (Model $locked): string => $this->prepareWithdrawal($locked, $input, $request, $engine, $tenantScope),
            invokeDriver: fn (Model $snapshot, string $idempotencyKey): ApprovalSubmissionResult => $driver->withdraw(
                $this->makeSubmissionContext($snapshot, $request, $input, $tenantScope, $idempotencyKey, $cfg),
            ),
            validateResult: null,
            reverifyUnderLock: function (Model $fresh) use ($request, $engine, $tenantScope): void {
                $this->assertCanWithdrawUnderLock($fresh, $request, $engine, $tenantScope);
            },
            finalize: fn (
                Model $locked,
                ApprovalSubmissionResult $driverResult,
                ?string $validatedUrl,
                string $idempotencyKey,
            ): ApprovalSubmissionResult => $this->finalizeWithdrawal(
                target: $model,
                locked: $locked,
                driver: $driver,
                driverName: $driverName,
                driverResult: $driverResult,
                input: $input,
                request: $request,
                engine: $engine,
                tenantScope: $tenantScope,
                idempotencyKey: $idempotencyKey,
                cfg: $cfg,
            ),
        );
    }

    private function assertCanWithdrawUnderLock(
        Model $locked,
        Request $request,
        ApprovalEngine $engine,
        ?string $tenantScope,
    ): ?ApprovalRequestData {
        if ($this->fromStates !== [] && ! $this->rowInFromStates($locked)) {
            throw ApprovalConflictException::stateConflict($locked);
        }

        $lockedReq = null;

        if ($this->approvalChain !== null) {
            $lockedReq = $engine->resolveStore($this->approvalChain)->findForModel(
                $this->approvalChain,
                $locked,
                $tenantScope,
                lockForUpdate: true,
            );

            if ($lockedReq === null || $lockedReq->status !== ApprovalStatus::Pending) {
                throw ApprovalSubmissionException::ineligible(trans('tabula::tabula.approvals.cannot_withdraw'));
            }
        }

        if ($this->hasExplicitAuthorize()) {
            if (! $this->isExplicitlyAuthorized($request, $locked)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        } elseif (! $this->isCurrentUserSubmitter($request, $locked, $lockedReq)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        return $lockedReq;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function prepareWithdrawal(
        Model $locked,
        array $input,
        Request $request,
        ApprovalEngine $engine,
        ?string $tenantScope,
    ): string {
        $lockedReq = $this->assertCanWithdrawUnderLock($locked, $request, $engine, $tenantScope);

        if ($this->beforeWithdrawCallback !== null) {
            ($this->beforeWithdrawCallback)($locked, $input, $request);
        }

        $attempt = $lockedReq?->submissionAttempt ?? 1;

        return ApprovalEngine::resolveIdempotencyKey($locked, $request, $tenantScope, 'withdraw', $attempt);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $cfg
     */
    private function finalizeWithdrawal(
        Model $target,
        Model $locked,
        ApprovalSubmissionDriver $driver,
        string $driverName,
        ApprovalSubmissionResult $driverResult,
        array $input,
        Request $request,
        ApprovalEngine $engine,
        ?string $tenantScope,
        string $idempotencyKey,
        array $cfg,
    ): ApprovalSubmissionResult {
        $effectiveDriverName = $driverResult->driverName ?? $driverName;

        if ($driverResult->status === 'skipped') {
            $finalResult = $driverResult;
        } elseif ($driver instanceof ChainApprovalSubmissionDriver) {
            $finalResult = $driverResult;
        } elseif ($this->approvalChain !== null) {
            $chainResult = $engine->withdraw($this->makeSubmissionContext(
                $locked,
                $request,
                $input,
                $tenantScope,
                $idempotencyKey,
                $cfg,
            ));

            $finalResult = ApprovalSubmissionResult::withdrawn(
                message: $driverResult->message ?? $chainResult->message,
                driverName: $effectiveDriverName,
                submissionAttempt: $chainResult->submissionAttempt,
                approvalRequest: $chainResult->approvalRequest,
                meta: $driverResult->meta,
            );
        } else {
            if (! $driver instanceof StatusTransitionSubmissionDriver) {
                $targetStatus = $this->toState !== '' ? $this->toState : $this->withdrawToStatus;
                $locked->forceFill([$this->transitionColumn => $targetStatus]);
                $locked->save();

                $reason = isset($input['reason']) && is_string($input['reason']) && trim($input['reason']) !== ''
                    ? trim($input['reason'])
                    : null;

                ApprovalEngine::dispatchWithdrawnEvent(
                    model: $locked,
                    driver: $effectiveDriverName,
                    submissionAttempt: $driverResult->submissionAttempt ?? 1,
                    actor: $request->user(),
                    reason: $reason,
                    tenantScope: $tenantScope,
                );
            }

            $finalResult = $driverResult;
        }

        $target->setRawAttributes($locked->getAttributes(), true);

        if ($this->afterWithdrawCallback !== null) {
            ($this->afterWithdrawCallback)($locked, $finalResult, $request);
        }

        return $finalResult;
    }
}
