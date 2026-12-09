<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\SubmitForApprovalAction;
use Tabula\Actions\WithdrawApprovalAction;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Support\ScalarNormalizer;
use UnitEnum;

/**
 * Declarative multi-stage approval chain configuration combining stages, persistence store, maker-checker guard, and delegation.
 */
final class ApprovalChain
{
    private ?string $storeDriver = null;

    /** @var array<string, mixed> */
    private array $storeOptions = [];

    private string|ApprovalSubmissionDriver|null $submissionDriver = null;

    /** @var array<string, mixed> */
    private array $submissionDriverOptions = [];

    /** @var list<ApprovalStage> */
    private array $stages = [];

    /** @var array<string, ApprovalStage> */
    private array $stagesByKey = [];

    private string $statusColumn = 'status';

    private string $pendingStatus = 'pending';

    private string $approvedStatus = 'approved';

    private string $rejectedStatus = 'rejected';

    private string $cancelledStatus = 'cancelled';

    private RejectionBehavior $rejectionBehavior = RejectionBehavior::RejectRequest;

    private ?string $returnToStageKey = null;

    private ?MakerCheckerGuard $makerChecker = null;

    private ?Closure $delegateResolver = null;

    private ?Closure $delegatorsForUserResolver = null;

    private ?Closure $actorLabelResolver = null;

    private ?Closure $beforeAdvanceCallback = null;

    private ?Closure $afterCompleteCallback = null;

    private ?Closure $afterRejectCallback = null;

    private function __construct(
        private readonly string $key,
    ) {}

    public static function make(string $key): self
    {
        return new self($key);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function store(string $driver, array $options = []): self
    {
        $this->storeDriver = $driver;
        $this->storeOptions = $options;

        return $this;
    }

    public function getStoreDriver(): ?string
    {
        return $this->storeDriver;
    }

    /**
     * @return array<string, mixed>
     */
    public function getStoreOptions(): array
    {
        return $this->storeOptions;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function submissionDriver(string|ApprovalSubmissionDriver $driver, array $options = []): self
    {
        $this->submissionDriver = $driver;
        $this->submissionDriverOptions = $options;

        return $this;
    }

    public function getSubmissionDriver(): string|ApprovalSubmissionDriver|null
    {
        return $this->submissionDriver;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSubmissionDriverOptions(): array
    {
        return $this->submissionDriverOptions;
    }

    /**
     * @param  list<ApprovalStage>  $stages
     */
    public function stages(array $stages): self
    {
        $this->stages = [];
        $this->stagesByKey = [];

        foreach ($stages as $stage) {
            if (! $stage instanceof ApprovalStage) {
                throw new InvalidArgumentException('All approval chain stages must be instances of '.ApprovalStage::class);
            }

            $key = $stage->getKey();

            if (isset($this->stagesByKey[$key])) {
                throw new InvalidArgumentException("Duplicate approval stage key [{$key}] in chain [{$this->key}].");
            }

            $this->stages[] = $stage;
            $this->stagesByKey[$key] = $stage;
        }

        return $this;
    }

    /**
     * @return list<ApprovalStage>
     */
    public function getStages(): array
    {
        return $this->stages;
    }

    public function getStage(string $stageKey): ?ApprovalStage
    {
        return $this->stagesByKey[$stageKey] ?? null;
    }

    public function getStageIndex(string $stageKey): ?int
    {
        foreach ($this->stages as $index => $stage) {
            if ($stage->getKey() === $stageKey) {
                return $index;
            }
        }

        return null;
    }

    public function hasAnyReturnableStage(): bool
    {
        foreach ($this->stages as $index => $stage) {
            if ($stage->allowsReturn() && ($index > 0 || $stage->getReturnToStageKey() !== null)) {
                return true;
            }
        }

        return false;
    }

    public function statusColumn(string $column = 'status'): self
    {
        $this->statusColumn = $column;

        return $this;
    }

    public function getStatusColumn(): string
    {
        return $this->statusColumn;
    }

    public function pendingStatus(string|BackedEnum|UnitEnum $status): self
    {
        $this->pendingStatus = ScalarNormalizer::toString($status);

        return $this;
    }

    public function getPendingStatus(): string
    {
        return $this->pendingStatus;
    }

    public function approvedStatus(string|BackedEnum|UnitEnum $status): self
    {
        $this->approvedStatus = ScalarNormalizer::toString($status);

        return $this;
    }

    public function getApprovedStatus(): string
    {
        return $this->approvedStatus;
    }

    public function rejectedStatus(string|BackedEnum|UnitEnum $status): self
    {
        $this->rejectedStatus = ScalarNormalizer::toString($status);

        return $this;
    }

    public function getRejectedStatus(): string
    {
        return $this->rejectedStatus;
    }

    public function cancelledStatus(string|BackedEnum|UnitEnum $status): self
    {
        $this->cancelledStatus = ScalarNormalizer::toString($status);

        return $this;
    }

    public function getCancelledStatus(): string
    {
        return $this->cancelledStatus;
    }

    public function onReject(RejectionBehavior $behavior, ?string $returnToStageKey = null): self
    {
        $this->rejectionBehavior = $behavior;
        $this->returnToStageKey = $returnToStageKey;

        return $this;
    }

    public function getRejectionBehavior(): RejectionBehavior
    {
        return $this->rejectionBehavior;
    }

    public function getReturnToStageKey(): ?string
    {
        return $this->returnToStageKey;
    }

    public function makerChecker(?MakerCheckerGuard $guard): self
    {
        $this->makerChecker = $guard;

        return $this;
    }

    public function getMakerChecker(): ?MakerCheckerGuard
    {
        return $this->makerChecker;
    }

    public function preventSelfApproval(?string $creatorColumn = 'created_by', ?string $modifierColumn = null): self
    {
        $this->makerChecker = MakerCheckerGuard::make()
            ->creatorColumn($creatorColumn)
            ->modifierColumn($modifierColumn);

        return $this;
    }

    /**
     * @param  Closure(Request, mixed, ApprovalStage): ?DelegationResolution  $resolver
     */
    public function delegateResolver(Closure $resolver): self
    {
        $this->delegateResolver = $resolver;

        return $this;
    }

    public function getDelegateResolver(): ?Closure
    {
        return $this->delegateResolver;
    }

    /**
     * @param  Closure(Request, ApprovalStage): list<mixed>  $resolver
     */
    public function delegatorsForUser(Closure $resolver): self
    {
        $this->delegatorsForUserResolver = $resolver;

        return $this;
    }

    public function getDelegatorsForUserResolver(): ?Closure
    {
        return $this->delegatorsForUserResolver;
    }

    /**
     * @param  Closure(mixed): ?string  $resolver
     */
    public function actorLabelResolver(Closure $resolver): self
    {
        $this->actorLabelResolver = $resolver;

        return $this;
    }

    public function resolveActorLabel(mixed $user): ?string
    {
        if ($user === null) {
            return null;
        }

        if ($this->actorLabelResolver !== null) {
            $label = ($this->actorLabelResolver)($user);

            return is_string($label) && $label !== '' ? $label : null;
        }

        $name = data_get($user, 'name') ?? data_get($user, 'email');

        if (is_string($name) && $name !== '') {
            return $name;
        }

        if (method_exists($user, 'getAuthIdentifier')) {
            $id = $user->getAuthIdentifier();

            return is_scalar($id) ? (string) $id : null;
        }

        return null;
    }

    public function beforeAdvance(Closure $callback): self
    {
        $this->beforeAdvanceCallback = $callback;

        return $this;
    }

    public function getBeforeAdvanceCallback(): ?Closure
    {
        return $this->beforeAdvanceCallback;
    }

    public function afterComplete(Closure $callback): self
    {
        $this->afterCompleteCallback = $callback;

        return $this;
    }

    public function getAfterCompleteCallback(): ?Closure
    {
        return $this->afterCompleteCallback;
    }

    public function afterReject(Closure $callback): self
    {
        $this->afterRejectCallback = $callback;

        return $this;
    }

    public function getAfterRejectCallback(): ?Closure
    {
        return $this->afterRejectCallback;
    }

    public function toAction(string $key = 'review_approval', ?string $label = null): ApprovalAction
    {
        return ApprovalAction::make($key, $label ?? 'Review Approval')
            ->chain($this);
    }

    public function toSubmitAction(string $key = 'submit_approval', ?string $label = 'Submit for Approval'): SubmitForApprovalAction
    {
        return SubmitForApprovalAction::make($key, $label)
            ->chain($this);
    }

    public function toWithdrawAction(string $key = 'withdraw_approval', ?string $label = 'Withdraw Submission'): WithdrawApprovalAction
    {
        return WithdrawApprovalAction::make($key, $label)
            ->chain($this);
    }
}
