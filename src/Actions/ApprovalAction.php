<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Tabula\Enums\ActionVariant;
use UnitEnum;

/**
 * Composite workflow preset built on TransitionAction supporting Approve/Reject decisions with mandatory rejection reason and requester notifications.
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

    protected function setUp(): void
    {
        $this->variant = ActionVariant::Primary;
        $this->icon = 'check-badge';

        $this->fields([
            ActionField::select('decision', 'Decision', [
                'approve' => 'Approve',
                'reject' => 'Reject',
            ])->required()->default('approve'),
            ActionField::textarea('reason', 'Rejection Reason')
                ->visibleWhen('decision', 'reject')
                ->requiredWhen('decision', 'reject')
                ->rules(['nullable', 'string', 'max:500']),
        ]);

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $decision = strtolower((string) ($input['decision'] ?? 'approve'));
            $isRejected = $decision === 'reject';
            $nextState = $isRejected ? $this->rejectState : $this->approveState;
            $reason = isset($input['reason']) && is_string($input['reason']) ? $input['reason'] : null;

            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);

            foreach ($models as $model) {
                if (! $model instanceof Model) {
                    continue;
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

                $model->forceFill($updates);

                if ($this->beforeSaveCallback !== null) {
                    ($this->beforeSaveCallback)($model, $input, $request, $context);
                }

                $model->save();

                if ($this->auditCallback !== null) {
                    ($this->auditCallback)($model, $decision, $reason, $request, $context);
                }

                $this->dispatchDecisionNotification($model, $decision, $reason, $request);
            }

            $verb = $isRejected ? 'Rejected' : 'Approved';

            if ($target instanceof Collection) {
                return ActionResult::success("{$verb} {$models->count()} record(s).")
                    ->clearSelection()
                    ->refreshTable();
            }

            return ActionResult::success("{$verb} successfully.")
                ->refreshRow($models->first());
        });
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
