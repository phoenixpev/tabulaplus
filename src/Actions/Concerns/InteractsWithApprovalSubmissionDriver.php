<?php

declare(strict_types=1);

namespace Tabula\Actions\Concerns;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionManager;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Shared approval submission driver resolution, context construction, and transactional / 3-phase claim execution.
 */
trait InteractsWithApprovalSubmissionDriver
{
    protected string|ApprovalSubmissionDriver|null $submissionDriver = null;

    /** @var array<string, mixed> */
    protected array $driverOptions = [];

    protected ?ApprovalChain $approvalChain = null;

    protected ?string $submittedByColumn = null;

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(string|ApprovalSubmissionDriver $driver, array $options = []): static
    {
        $this->submissionDriver = $driver;
        $this->driverOptions = $options;

        return $this;
    }

    public function getChain(): ?ApprovalChain
    {
        return $this->approvalChain;
    }

    public function submittedByColumn(?string $column): static
    {
        $this->submittedByColumn = $column;

        return $this;
    }

    public function isTransactional(): bool
    {
        return $this->transactional && $this->resolveActiveDriver()->isTransactional();
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveDriverOptions(): array
    {
        return [];
    }

    protected function resolveActiveDriver(): ApprovalSubmissionDriver
    {
        $source = $this->submissionDriver ?? $this->approvalChain?->getSubmissionDriver();

        if ($source instanceof ApprovalSubmissionDriver) {
            return $source;
        }

        $options = array_merge(
            $this->approvalChain?->getSubmissionDriverOptions() ?? [],
            $this->driverOptions,
            $this->resolveDriverOptions(),
        );

        return $this->resolveSubmissionManager()->driver(is_string($source) ? $source : null, $options);
    }

    protected function resolveDriverName(): string
    {
        $source = $this->submissionDriver ?? $this->approvalChain?->getSubmissionDriver();

        if ($source instanceof ApprovalSubmissionDriver) {
            return class_basename($source);
        }

        if (is_string($source) && $source !== '') {
            return $source;
        }

        return ContainerConfig::string('tabula.approvals.submission_driver', 'chain');
    }

    protected function resolveSubmissionManager(): ApprovalSubmissionManager
    {
        $container = Container::getInstance();

        return $container->bound(ApprovalSubmissionManager::class)
            ? $container->make(ApprovalSubmissionManager::class)
            : new ApprovalSubmissionManager;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $driverConfig
     */
    protected function makeSubmissionContext(
        Model $model,
        Request $request,
        array $input,
        ?string $tenantScope,
        string $idempotencyKey,
        array $driverConfig,
    ): ApprovalSubmissionContext {
        return new ApprovalSubmissionContext(
            model: $model,
            request: $request,
            actor: $request->user(),
            input: $input,
            chain: $this->approvalChain,
            tenantScope: $tenantScope,
            idempotencyKey: $idempotencyKey,
            config: $driverConfig,
        );
    }

    /**
     * @param  Closure(Model): string  $prepare
     * @param  Closure(Model, string): ApprovalSubmissionResult  $invokeDriver
     * @param  (Closure(ApprovalSubmissionResult): ?string)|null  $validateResult
     * @param  Closure(Model): void  $reverifyUnderLock
     * @param  Closure(Model, ApprovalSubmissionResult, ?string, string): ApprovalSubmissionResult  $finalize
     */
    protected function executeWithSubmissionDriver(
        Model $model,
        ApprovalSubmissionDriver $driver,
        string $claimPrefix,
        string $lockConflictMessage,
        string $txFailureMessage,
        string $externalFailureMessage,
        Closure $prepare,
        Closure $invokeDriver,
        ?Closure $validateResult,
        Closure $reverifyUnderLock,
        Closure $finalize,
    ): ApprovalSubmissionResult {
        $conn = $model->getConnectionName();

        if ($driver->isTransactional()) {
            $run = function () use (
                $model,
                $prepare,
                $invokeDriver,
                $validateResult,
                $txFailureMessage,
                $finalize,
            ): ApprovalSubmissionResult {
                $locked = $this->lockModelForSubmission($model);
                $idempotencyKey = $prepare($locked);
                $driverResult = $invokeDriver($locked, $idempotencyKey);
                $validatedUrl = $validateResult !== null ? $validateResult($driverResult) : null;

                if (! $driverResult->ok) {
                    throw ApprovalSubmissionException::externalDriverError($driverResult->message ?? $txFailureMessage);
                }

                return $finalize($locked, $driverResult, $validatedUrl, $idempotencyKey);
            };

            return DB::connection($conn)->transactionLevel() === 0
                ? DB::connection($conn)->transaction($run)
                : $run();
        }

        $lock = null;
        $idempotencyKey = '';
        $lockedSnapshot = null;

        // Phase 1: Short TX locking row, verifying eligibility, and acquiring atomic cache claim lock
        DB::connection($conn)->transaction(function () use (
            $model,
            $claimPrefix,
            $lockConflictMessage,
            $prepare,
            &$lock,
            &$idempotencyKey,
            &$lockedSnapshot,
        ): void {
            $locked = $this->lockModelForSubmission($model);
            $idempotencyKey = $prepare($locked);
            $claimKey = sprintf(
                '%s:%s:%s',
                $claimPrefix,
                $locked->getTable(),
                (string) $locked->getKey(),
            );

            $store = ContainerConfig::cacheStore()->getStore();

            if ($store instanceof LockProvider) {
                $candidateLock = $store->lock($claimKey, 30);

                if (! $candidateLock->get()) {
                    throw ApprovalConflictException::stateConflict($locked, $lockConflictMessage);
                }

                $lock = $candidateLock;
            }

            $lockedSnapshot = $locked;
        });

        try {
            // Phase 2: Outbound external network call strictly outside any DB transaction
            try {
                $driverResult = $invokeDriver($lockedSnapshot ?? $model, $idempotencyKey);
            } catch (ApprovalSubmissionException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw ApprovalSubmissionException::externalDriverError($e->getMessage(), $e);
            }

            $validatedUrl = $validateResult !== null ? $validateResult($driverResult) : null;

            if (! $driverResult->ok) {
                throw ApprovalSubmissionException::externalDriverError($driverResult->message ?? $externalFailureMessage);
            }

            // Phase 3: Short TX re-locking row, re-verifying state under lock, and persisting local changes
            return DB::connection($conn)->transaction(function () use (
                $model,
                $driverResult,
                $validatedUrl,
                $idempotencyKey,
                $reverifyUnderLock,
                $finalize,
            ): ApprovalSubmissionResult {
                $fresh = $this->lockModelForSubmission($model);
                $reverifyUnderLock($fresh);

                return $finalize($fresh, $driverResult, $validatedUrl, $idempotencyKey);
            });
        } finally {
            $lock?->release();
        }
    }

    private function lockModelForSubmission(Model $model): Model
    {
        $locked = $model->newQuery()
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->lockForUpdate()
            ->first();

        if (! $locked instanceof Model) {
            throw ApprovalConflictException::stateConflict(null);
        }

        return $locked;
    }
}
