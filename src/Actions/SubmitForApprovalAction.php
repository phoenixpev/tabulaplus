<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tabula\Actions\Concerns\InteractsWithApprovalSubmissionDriver;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionManager;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Approvals\SubmissionDrivers\ChainApprovalSubmissionDriver;
use Tabula\Approvals\SubmissionDrivers\StatusTransitionSubmissionDriver;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Enums\ActionVariant;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Support\ScalarNormalizer;

/**
 * First-class opt-in "Submit for Approval" action backed by a swappable ApprovalSubmissionDriver.
 *
 * @template TRow of Model = Model
 *
 * @extends TransitionAction<TRow>
 */
class SubmitForApprovalAction extends TransitionAction
{
    use InteractsWithApprovalSubmissionDriver;

    protected ?string $submittedAtColumn = null;

    protected ?string $noteColumn = null;

    protected bool $allowResubmit = true;

    protected ?Closure $beforeSubmitCallback = null;

    protected ?Closure $afterSubmitCallback = null;

    protected Closure|string|null $notificationClass = null;

    protected ?Closure $recipientResolver = null;

    protected ?string $externalIdColumn = null;

    protected ?string $externalUrlColumn = null;

    protected ?string $externalDriverColumn = null;

    public static function make(string $key = 'submit_approval', ?string $label = 'Submit for Approval'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Primary;
        $this->icon = 'paper-airplane';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);

            $lastResult = null;

            foreach ($models as $model) {
                if (! $model instanceof Model) {
                    continue;
                }

                $lastResult = $this->executeSingleSubmission($model, $input, $request);
            }

            if ($target instanceof Collection) {
                return ActionResult::success("Submitted {$models->count()} record(s) for approval.")
                    ->clearSelection()
                    ->refreshTable();
            }

            $meta = $lastResult !== null
                ? ['approval_submission' => $lastResult->toMetaArray($this->resolveDriverName())]
                : [];

            $actionResult = ActionResult::success($lastResult?->message ?? 'Submitted for approval.')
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

            if ($this->toState === '') {
                $this->to($chain->getPendingStatus());
            }
        }

        return $this;
    }

    public function submittedAtColumn(?string $column): static
    {
        $this->submittedAtColumn = $column;

        return $this;
    }

    public function noteColumn(?string $column): static
    {
        $this->noteColumn = $column;

        return $this;
    }

    public function requireNote(bool $required = false, string $label = 'Submission Note'): static
    {
        $field = ActionField::textarea('note', $label);

        if ($required) {
            $field->required()->rules(['required', 'string', 'max:1000']);
        } else {
            $field->rules(['nullable', 'string', 'max:1000']);
        }

        $filtered = array_values(array_filter(
            $this->fields,
            static fn (ActionField $existing): bool => $existing->getName() !== 'note',
        ));
        $this->fields = [...$filtered, $field];

        return $this;
    }

    public function allowResubmit(bool $allow = true): static
    {
        $this->allowResubmit = $allow;

        return $this;
    }

    public function beforeSubmit(Closure $callback): static
    {
        $this->beforeSubmitCallback = $callback;

        return $this;
    }

    public function afterSubmit(Closure $callback): static
    {
        $this->afterSubmitCallback = $callback;

        return $this;
    }

    /**
     * @param  class-string|Closure(mixed, ApprovalSubmissionResult, Request): object  $notification
     */
    public function notify(Closure|string $notification, ?Closure $recipientResolver = null): static
    {
        $this->notificationClass = $notification;
        $this->recipientResolver = $recipientResolver;

        return $this;
    }

    public function externalReferenceColumns(
        ?string $idColumn = null,
        ?string $urlColumn = null,
        ?string $driverColumn = null,
    ): static {
        $this->externalIdColumn = $idColumn;
        $this->externalUrlColumn = $urlColumn;
        $this->externalDriverColumn = $driverColumn;

        return $this;
    }

    public function validateInput(array $rawInput, Request $request, ?array $validateOnly = null): array
    {
        $validated = parent::validateInput($rawInput, $request, $validateOnly);

        if ($this->getFields() === [] && array_key_exists('note', $rawInput)) {
            $v = Validator::make(['note' => $rawInput['note']], [
                'note' => ['nullable', 'string', 'max:1000'],
            ]);

            if ($v->fails()) {
                throw ValidationException::withMessages(['input.note' => $v->errors()->get('note')]);
            }

            $validated['note'] = $v->validated()['note'] ?? null;
        }

        return $validated;
    }

    public function isRowEligible(mixed $row, Request $request): bool
    {
        if (! parent::isRowEligible($row, $request)) {
            return false;
        }

        if ($row instanceof Model) {
            return $this->resolveActiveDriver()->canSubmit($row, $request, $this->approvalChain);
        }

        return true;
    }

    public function isAuthorized(Request $request, mixed $row = null): bool
    {
        if (
            $request->user() === null
            && ! $this->hasExplicitAuthorize()
            && ($this->submittedByColumn !== null || $this->approvalChain !== null)
        ) {
            return false;
        }

        if (! parent::isAuthorized($request, $row)) {
            return false;
        }

        if ($row instanceof Model && ! $this->resolveActiveDriver()->canSubmit($row, $request, $this->approvalChain)) {
            return false;
        }

        return true;
    }

    public function resolveRowFailureReason(mixed $row, Request $request): array
    {
        if ($row instanceof Model) {
            if ($this->approvalChain !== null) {
                $existing = ApprovalEngine::resolveInstance()->findRequest($this->approvalChain, $row, $request);

                if ($existing !== null && $existing->status === ApprovalStatus::Pending) {
                    return [
                        'code' => 'already_submitted',
                        'message' => trans('tabula::tabula.approvals.already_submitted'),
                    ];
                }
            }

            $currentStatus = ScalarNormalizer::toString(data_get($row, $this->transitionColumn), allowBool: false);

            if ($this->toState !== '' && $currentStatus === $this->toState) {
                return [
                    'code' => 'already_submitted',
                    'message' => trans('tabula::tabula.approvals.already_submitted'),
                ];
            }
        }

        return parent::resolveRowFailureReason($row, $request);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function executeSingleSubmission(
        Model $model,
        array $input,
        Request $request,
    ): ApprovalSubmissionResult {
        $driver = $this->resolveActiveDriver();
        $driverName = $this->resolveDriverName();
        $engine = ApprovalEngine::resolveInstance();
        $tenantScope = $engine->resolveTenantScope($request, $this->approvalChain);
        $driverConfig = $this->buildDriverConfig();

        return $this->executeWithSubmissionDriver(
            model: $model,
            driver: $driver,
            claimPrefix: 'tabula:approval-submit',
            lockConflictMessage: 'Approval submission is already in progress.',
            txFailureMessage: 'Submission failed.',
            externalFailureMessage: 'External submission failed.',
            prepare: fn (Model $locked): string => $this->prepareSubmission($locked, $input, $request, $driver, $engine, $tenantScope),
            invokeDriver: fn (Model $snapshot, string $idempotencyKey): ApprovalSubmissionResult => $driver->submit(
                $this->makeSubmissionContext($snapshot, $request, $input, $tenantScope, $idempotencyKey, $driverConfig),
            ),
            validateResult: static fn (ApprovalSubmissionResult $driverResult): ?string => ApprovalSubmissionManager::validateExternalUrl($driverResult->externalUrl),
            reverifyUnderLock: function (Model $fresh) use ($engine, $request, $driver): void {
                if ($this->approvalChain !== null) {
                    $engine->invalidateCache($this->approvalChain, $fresh, $request);
                }

                $this->assertSubmitEligibility($fresh, $request, $driver);
            },
            finalize: fn (
                Model $locked,
                ApprovalSubmissionResult $driverResult,
                ?string $validatedUrl,
                string $idempotencyKey,
            ): ApprovalSubmissionResult => $this->finalizeSubmission(
                target: $model,
                locked: $locked,
                driver: $driver,
                driverName: $driverName,
                driverResult: $driverResult,
                validatedUrl: $validatedUrl,
                input: $input,
                request: $request,
                engine: $engine,
                tenantScope: $tenantScope,
                idempotencyKey: $idempotencyKey,
                driverConfig: $driverConfig,
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function prepareSubmission(
        Model $locked,
        array $input,
        Request $request,
        ApprovalSubmissionDriver $driver,
        ApprovalEngine $engine,
        ?string $tenantScope,
    ): string {
        $this->assertSubmitEligibility($locked, $request, $driver);

        if ($this->beforeSubmitCallback !== null) {
            ($this->beforeSubmitCallback)($locked, $input, $request);
        }

        $nextAttempt = 1;

        if ($this->approvalChain !== null) {
            $existingReq = $engine->findRequest($this->approvalChain, $locked, $request);
            $nextAttempt = $existingReq !== null ? $existingReq->submissionAttempt + 1 : 1;
        }

        return ApprovalEngine::resolveIdempotencyKey($locked, $request, $tenantScope, 'submit', $nextAttempt);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $driverConfig
     */
    private function finalizeSubmission(
        Model $target,
        Model $locked,
        ApprovalSubmissionDriver $driver,
        string $driverName,
        ApprovalSubmissionResult $driverResult,
        ?string $validatedUrl,
        array $input,
        Request $request,
        ApprovalEngine $engine,
        ?string $tenantScope,
        string $idempotencyKey,
        array $driverConfig,
    ): ApprovalSubmissionResult {
        $effectiveDriverName = $driverResult->driverName ?? $driverName;

        if ($driverResult->status === 'skipped') {
            $finalResult = $driverResult;
        } elseif ($driver instanceof ChainApprovalSubmissionDriver) {
            $finalResult = $driverResult;
        } elseif ($this->approvalChain !== null) {
            $chainContext = new ApprovalSubmissionContext(
                model: $locked,
                request: $request,
                actor: $request->user(),
                input: $input,
                chain: $this->approvalChain,
                tenantScope: $tenantScope,
                idempotencyKey: $idempotencyKey,
                config: array_merge($driverConfig, [
                    'external_driver' => $effectiveDriverName,
                    'external_reference_id' => $driverResult->externalId,
                    'external_reference_url' => $validatedUrl,
                    'skip_from_state_check' => true,
                ]),
            );

            $chainResult = $engine->submit($chainContext);
            $finalResult = new ApprovalSubmissionResult(
                ok: true,
                status: $chainResult->status,
                message: $driverResult->message ?? $chainResult->message,
                driverName: $effectiveDriverName,
                submissionAttempt: $chainResult->submissionAttempt,
                externalId: $driverResult->externalId,
                externalUrl: $validatedUrl,
                approvalRequest: $chainResult->approvalRequest,
                meta: $driverResult->meta,
            );
        } else {
            $now = CarbonImmutable::now('UTC');
            $actor = $request->user();
            $actorId = $actor !== null && method_exists($actor, 'getAuthIdentifier')
                ? ScalarNormalizer::toNullableString($actor->getAuthIdentifier(), allowBool: false)
                : null;
            $note = isset($input['note']) && is_string($input['note']) && trim($input['note']) !== ''
                ? trim($input['note'])
                : null;
            $alreadyStampedByDriver = $driver instanceof StatusTransitionSubmissionDriver;

            $updates = ApprovalEngine::collectSubmissionColumnUpdates(
                model: $locked,
                config: $driverConfig,
                actorId: $actorId,
                now: $now,
                note: $note,
                externalDriver: $effectiveDriverName,
                externalId: $driverResult->externalId,
                externalUrl: $validatedUrl,
                statusColumn: $this->transitionColumn,
                targetStatus: $this->toState !== '' ? $this->toState : null,
                includeSubmissionColumns: ! $alreadyStampedByDriver,
            );

            if ($updates !== []) {
                $locked->forceFill($updates);
                $locked->save();
            }

            if (! $alreadyStampedByDriver) {
                ApprovalEngine::dispatchSubmissionEvent(
                    model: $locked,
                    driver: $effectiveDriverName,
                    submissionAttempt: $driverResult->submissionAttempt ?? 1,
                    actor: $actor,
                    externalId: $driverResult->externalId,
                    externalUrl: $validatedUrl,
                    note: $note,
                    tenantScope: $tenantScope,
                );
            }

            $finalResult = new ApprovalSubmissionResult(
                ok: true,
                status: $driverResult->status,
                message: $driverResult->message ?? 'Submitted for approval.',
                driverName: $effectiveDriverName,
                submissionAttempt: $driverResult->submissionAttempt ?? 1,
                externalId: $driverResult->externalId,
                externalUrl: $validatedUrl,
                meta: $driverResult->meta,
            );
        }

        $target->setRawAttributes($locked->getAttributes(), true);

        if ($this->afterSubmitCallback !== null) {
            ($this->afterSubmitCallback)($locked, $finalResult, $request);
        }

        $this->dispatchSubmissionNotification($locked, $finalResult, $request);

        return $finalResult;
    }

    private function assertSubmitEligibility(Model $locked, Request $request, ApprovalSubmissionDriver $driver): void
    {
        if ($this->fromStates !== [] && ! $this->rowInFromStates($locked)) {
            $current = ScalarNormalizer::toString(data_get($locked, $this->transitionColumn), allowBool: false);

            if ($this->toState !== '' && $current === $this->toState) {
                throw ApprovalSubmissionException::alreadySubmitted();
            }

            throw ApprovalSubmissionException::ineligible($this->getIneligibleReason($locked, $request));
        }

        if (! $driver->canSubmit($locked, $request, $this->approvalChain)) {
            throw ApprovalSubmissionException::alreadySubmitted();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveDriverOptions(): array
    {
        $options = [
            'status_column' => $this->transitionColumn,
            'allow_resubmit' => $this->allowResubmit,
        ];

        if ($this->fromStates !== []) {
            $options['from_states'] = $this->fromStates;
        }

        if ($this->toState !== '') {
            $options['to_status'] = $this->toState;
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDriverConfig(): array
    {
        $cfg = [
            'status_column' => $this->transitionColumn,
            'allow_resubmit' => $this->allowResubmit,
        ];

        if ($this->fromStates !== []) {
            $cfg['from_states'] = $this->fromStates;
        }

        if ($this->toState !== '') {
            $cfg['to_status'] = $this->toState;
        }

        if ($this->submittedByColumn !== null) {
            $cfg['submitted_by_column'] = $this->submittedByColumn;
        }

        if ($this->submittedAtColumn !== null) {
            $cfg['submitted_at_column'] = $this->submittedAtColumn;
        }

        if ($this->noteColumn !== null) {
            $cfg['note_column'] = $this->noteColumn;
        }

        if ($this->externalIdColumn !== null) {
            $cfg['external_id_column'] = $this->externalIdColumn;
        }

        if ($this->externalUrlColumn !== null) {
            $cfg['external_url_column'] = $this->externalUrlColumn;
        }

        if ($this->externalDriverColumn !== null) {
            $cfg['external_driver_column'] = $this->externalDriverColumn;
        }

        return array_merge($this->approvalChain?->getSubmissionDriverOptions() ?? [], $this->driverOptions, $cfg);
    }

    private function dispatchSubmissionNotification(Model $model, ApprovalSubmissionResult $result, Request $request): void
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
            ? ($this->notificationClass)($model, $result, $request)
            : Container::getInstance()->make($this->notificationClass, [
                'model' => $model,
                'result' => $result,
            ]);

        Notification::send($recipient, $notification);
    }
}
