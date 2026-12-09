<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Events\TableAiBudgetExceeded;
use Tabula\Events\TableAiTokenBudgetThresholdReached;
use Tabula\Events\TableAiTokenUsageRecorded;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TabulaManager;

/**
 * Orchestrates opt-in AI token budget resolution, tenant isolation, atomic pre-flight reservation,
 * post-call usage reconciliation, fallback estimation, and observability/billing events.
 */
final class AiTokenBudgetEnforcer
{
    public function __construct(
        private readonly AiTokenBudgetManager $budgetManager,
        private readonly AiTokenEstimator $estimator,
        private readonly ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    public function resolveConfig(AiConfig $aiConfig, Request $request): ?AiTokenBudgetConfig
    {
        $configured = $aiConfig->getTokenBudget();

        if ($configured instanceof Closure) {
            $configured = $this->evaluateRequestCallback($configured, $request);
        }

        if ($configured === false) {
            return null;
        }

        if ($configured instanceof AiTokenBudgetConfig) {
            return $configured->isEnabled() ? $configured : null;
        }

        if ($configured === true) {
            return AiTokenBudgetConfig::fromConfig()->enabled(true);
        }

        if (! ContainerConfig::bool('tabula.ai.token_budgets.enabled', false)) {
            return null;
        }

        $global = AiTokenBudgetConfig::fromConfig();

        return $global->isEnabled() ? $global : null;
    }

    public function resolveTenantId(AiConfig $aiConfig, Request $request): ?string
    {
        $tableResolver = $aiConfig->getTenantResolver();

        if ($tableResolver !== null) {
            return $this->normalizeTenantId($this->invokeTenantResolver($tableResolver, $request));
        }

        $managerResolver = $this->resolveTabulaManager()->tenantResolver();

        if ($managerResolver !== null) {
            return $this->normalizeTenantId($this->invokeTenantResolver($managerResolver, $request));
        }

        $configResolver = ContainerConfig::get('tabula.ai.token_budgets.tenant_resolver');

        if ($configResolver !== null && (! is_string($configResolver) || trim($configResolver) !== '')) {
            return $this->normalizeTenantId($this->invokeTenantResolver($configResolver, $request));
        }

        return $this->normalizeTenantId($this->resolvePreferenceManager()->resolveTenantScope($request));
    }

    /**
     * @return list<AiTokenBudgetWindow>
     *
     * @throws AuthorizationException
     */
    public function buildWindows(
        AiTokenBudgetConfig $budgetConfig,
        string $actorId,
        ?string $tenantId,
        CarbonImmutable $now,
    ): array {
        if ($budgetConfig->hasTenantLimit() && $tenantId === null && $budgetConfig->getMissingTenantBehavior() === 'reject') {
            $this->logMissingTenantWarning($actorId);

            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $localNow = $now->setTimezone($budgetConfig->getTimezone());
        $dailyKey = $localNow->format('Y-m-d');
        $dailyResetAt = $localNow->startOfDay()->addDay()->utc();
        $monthlyKey = $localNow->format('Y-m');
        $monthlyResetAt = $localNow->startOfMonth()->addMonth()->utc();

        $sanitizedActorId = $this->sanitizeIdentifier($actorId);
        $userSubjectKey = $this->userSubjectKey($sanitizedActorId, $tenantId);

        $windows = [
            new AiTokenBudgetWindow(
                scope: AiTokenBudgetScope::UserDaily,
                subjectKey: $userSubjectKey,
                windowKey: $dailyKey,
                resetAt: $dailyResetAt,
                limit: $budgetConfig->getUserDailyLimit(),
                tenantId: $tenantId,
                actorId: $sanitizedActorId,
            ),
            new AiTokenBudgetWindow(
                scope: AiTokenBudgetScope::UserMonthly,
                subjectKey: $userSubjectKey,
                windowKey: $monthlyKey,
                resetAt: $monthlyResetAt,
                limit: $budgetConfig->getUserMonthlyLimit(),
                tenantId: $tenantId,
                actorId: $sanitizedActorId,
            ),
        ];

        if ($tenantId !== null) {
            $tenantSubjectKey = $this->tenantSubjectKey($tenantId);
            $windows[] = new AiTokenBudgetWindow(
                scope: AiTokenBudgetScope::TenantDaily,
                subjectKey: $tenantSubjectKey,
                windowKey: $dailyKey,
                resetAt: $dailyResetAt,
                limit: $budgetConfig->getTenantDailyLimit(),
                tenantId: $tenantId,
                actorId: null,
            );
            $windows[] = new AiTokenBudgetWindow(
                scope: AiTokenBudgetScope::TenantMonthly,
                subjectKey: $tenantSubjectKey,
                windowKey: $monthlyKey,
                resetAt: $monthlyResetAt,
                limit: $budgetConfig->getTenantMonthlyLimit(),
                tenantId: $tenantId,
                actorId: null,
            );
        }

        return $windows;
    }

    /**
     * Fast-path pre-check used when response caching is disabled to avoid expensive SQL aggregate queries on exhausted budgets.
     *
     * @param  AbstractTable<mixed>  $table
     *
     * @throws AiTokenBudgetExceededException
     * @throws AuthorizationException
     */
    public function ensureNotExhausted(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $capability,
        string $driverName,
        ?string $model,
        string $actorId,
    ): void {
        $budgetConfig = $this->resolveConfig($aiConfig, $request);

        if ($budgetConfig === null) {
            return;
        }

        $tenantId = $this->resolveTenantId($aiConfig, $request);
        $now = CarbonImmutable::now('UTC');
        $windows = $this->buildWindows($budgetConfig, $actorId, $tenantId, $now);

        if (! $budgetConfig->hasAnyLimit()) {
            return;
        }

        $store = $this->budgetManager->driver($budgetConfig->getStore());

        foreach (AiTokenBudgetScope::sortWindowsByPriority($windows) as $window) {
            if ($window->limit === null) {
                continue;
            }

            $snapshot = $store->snapshot($window, $now);

            if ($window->limit <= 0 || ($snapshot->usedTokens + $snapshot->reservedTokens) >= $window->limit) {
                $retryAfter = max(1, (int) ($window->resetAt->getTimestamp() - $now->getTimestamp()));

                $this->dispatchObservabilityEvent(new TableAiBudgetExceeded(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    capability: $capability,
                    driver: $driverName,
                    model: $model,
                    actorId: $actorId,
                    tenantId: $tenantId,
                    scope: $window->scope,
                    windowKey: $window->windowKey,
                    resetAt: $window->resetAt,
                    retryAfter: $retryAfter,
                    usedTokens: $snapshot->usedTokens,
                    reservedTokens: $snapshot->reservedTokens,
                    limitTokens: $window->limit,
                    estimatedRequestTokens: 0,
                    user: $request->user(),
                ));

                throw AiTokenBudgetExceededException::forScope(
                    scope: $window->scope,
                    resetAt: $window->resetAt,
                    retryAfter: $retryAfter,
                    provider: $driverName,
                    model: $model,
                );
            }
        }
    }

    /**
     * Atomically reserve estimated tokens across all applicable budget windows or throw HTTP 429.
     *
     * @param  AbstractTable<mixed>  $table
     *
     * @throws AiTokenBudgetExceededException
     * @throws AuthorizationException
     */
    public function reserveOrFail(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $capability,
        string $driverName,
        ?string $model,
        string $actorId,
        mixed $requestPayload,
    ): ?ActiveTokenBudgetReservation {
        $budgetConfig = $this->resolveConfig($aiConfig, $request);

        if ($budgetConfig === null) {
            return null;
        }

        $tenantId = $this->resolveTenantId($aiConfig, $request);
        $now = CarbonImmutable::now('UTC');
        $windows = $this->buildWindows($budgetConfig, $actorId, $tenantId, $now);

        $estimatedTokens = $budgetConfig->shouldReserveEstimatedTokens()
            ? $this->estimator->estimateInputTokens(
                payload: $requestPayload,
                charsPerToken: $budgetConfig->getCharsPerToken(),
                minReserve: $budgetConfig->getMinReserveTokens(),
            )
            : 0;

        $store = $this->budgetManager->driver($budgetConfig->getStore());
        $reservation = $store->reserve(
            windows: $windows,
            estimatedTokens: $estimatedTokens,
            reservationTtlSeconds: $budgetConfig->getReservationTtlSeconds(),
            now: $now,
        );

        if (! $reservation->admitted) {
            $exceededScope = $reservation->exceededScope ?? AiTokenBudgetScope::UserDaily;
            $matchedWindow = $this->findWindowByScope($windows, $exceededScope);
            $exceededSnapshot = $reservation->exceededSnapshot;

            $resetAt = $exceededSnapshot?->resetAt ?? $matchedWindow?->resetAt ?? $now->addDay();
            $windowKey = $exceededSnapshot?->windowKey ?? $matchedWindow?->windowKey ?? $now->format('Y-m-d');
            $limitTokens = $exceededSnapshot?->limitTokens ?? $matchedWindow?->limit ?? 0;
            $retryAfter = max(1, (int) ($resetAt->getTimestamp() - $now->getTimestamp()));

            $this->dispatchObservabilityEvent(new TableAiBudgetExceeded(
                tableClass: $table::class,
                tableName: $table->name(),
                capability: $capability,
                driver: $driverName,
                model: $model,
                actorId: $actorId,
                tenantId: $tenantId,
                scope: $exceededScope,
                windowKey: $windowKey,
                resetAt: $resetAt,
                retryAfter: $retryAfter,
                usedTokens: $exceededSnapshot?->usedTokens ?? 0,
                reservedTokens: $exceededSnapshot?->reservedTokens ?? 0,
                limitTokens: $limitTokens,
                estimatedRequestTokens: $estimatedTokens,
                user: $request->user(),
            ));

            throw AiTokenBudgetExceededException::forScope(
                scope: $exceededScope,
                resetAt: $resetAt,
                retryAfter: $retryAfter,
                provider: $driverName,
                model: $model,
            );
        }

        return new ActiveTokenBudgetReservation(
            store: $store,
            config: $budgetConfig,
            reservation: $reservation,
            actorId: $actorId,
            tenantId: $tenantId,
            tableClass: $table::class,
            tableName: $table->name(),
            capability: $capability,
            driverName: $driverName,
            model: $model,
            user: $request->user(),
        );
    }

    public function reconcile(
        ActiveTokenBudgetReservation $active,
        ?AiTokenUsage $driverUsage,
        mixed $inputPayload,
        mixed $outputPayload,
        ?string $actualModel = null,
    ): AiTokenUsage {
        $usage = $driverUsage ?? $this->estimator->estimateFallbackUsage(
            inputPayload: $inputPayload,
            outputPayload: $outputPayload,
            charsPerToken: $active->config->getCharsPerToken(),
        );

        $billableTokens = $usage->billableTokens($active->config);
        $now = CarbonImmutable::now('UTC');
        $resolvedModel = $actualModel ?? $active->model;

        $snapshots = $active->store->reconcile(
            reservation: $active->reservation,
            usage: $usage,
            billableTokens: $billableTokens,
            now: $now,
            context: [
                'table_name' => $active->tableName,
                'capability' => $active->capability,
                'driver' => $active->driverName,
                'model' => $resolvedModel,
                'actor_id' => $active->actorId,
                'tenant_id' => $active->tenantId,
            ],
        );

        $this->dispatchObservabilityEvent(new TableAiTokenUsageRecorded(
            tableClass: $active->tableClass,
            tableName: $active->tableName,
            capability: $active->capability,
            driver: $active->driverName,
            model: $resolvedModel,
            actorId: $active->actorId,
            tenantId: $active->tenantId,
            promptTokens: $usage->inputTokens,
            completionTokens: $usage->outputTokens,
            totalTokens: $usage->totalTokens,
            thoughtTokens: $usage->thoughtTokens,
            cachedTokens: $usage->cachedTokens,
            billableTokens: $billableTokens,
            estimated: $usage->estimated,
            estimatedCostUsd: $usage->estimatedCostUsd,
            snapshots: $snapshots,
            user: $active->user,
        ));

        $threshold = $active->config->getWarningThresholdPercent();

        if ($threshold !== null) {
            $windowsByScope = [];

            foreach ($active->reservation->windows as $window) {
                $windowsByScope[$window->scope->value] = $window;
            }

            foreach ($snapshots as $snapshot) {
                if ($snapshot->limitTokens === null || $snapshot->limitTokens <= 0) {
                    continue;
                }

                $percentUsed = $snapshot->percentUsed();

                if ($percentUsed === null || $percentUsed < $threshold) {
                    continue;
                }

                $window = $windowsByScope[$snapshot->scope->value] ?? null;

                if ($window === null) {
                    continue;
                }

                if ($active->store->markThresholdNotifiedIfUnset($window, $threshold, $now)) {
                    $this->dispatchObservabilityEvent(new TableAiTokenBudgetThresholdReached(
                        tableClass: $active->tableClass,
                        tableName: $active->tableName,
                        capability: $active->capability,
                        actorId: $active->actorId,
                        tenantId: $active->tenantId,
                        scope: $snapshot->scope,
                        windowKey: $snapshot->windowKey,
                        resetAt: $snapshot->resetAt,
                        thresholdPercent: $threshold,
                        percentUsed: $percentUsed,
                        usedTokens: $snapshot->usedTokens,
                        limitTokens: $snapshot->limitTokens,
                        user: $active->user,
                    ));
                }
            }
        }

        return $usage;
    }

    public function release(ActiveTokenBudgetReservation $active): void
    {
        $active->store->release($active->reservation, CarbonImmutable::now('UTC'));
    }

    private function userSubjectKey(string $actorId, ?string $tenantId): string
    {
        return 'user:'.hash('sha256', json_encode(['tenant' => $tenantId, 'actor' => $actorId], JSON_THROW_ON_ERROR));
    }

    private function tenantSubjectKey(string $tenantId): string
    {
        return 'tenant:'.hash('sha256', $tenantId);
    }

    private function sanitizeIdentifier(string $identifier): string
    {
        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $identifier));

        return mb_substr($cleaned, 0, 128);
    }

    private function normalizeTenantId(mixed $value): ?string
    {
        $stringValue = ScalarNormalizer::toNullableString($value, allowBool: false);

        if ($stringValue === null) {
            return null;
        }

        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $stringValue));

        if ($cleaned === '') {
            return null;
        }

        return mb_substr($cleaned, 0, 128);
    }

    private function invokeTenantResolver(mixed $resolver, Request $request): mixed
    {
        if ($resolver instanceof Closure) {
            return $this->evaluateRequestCallback($resolver, $request);
        }

        if (is_string($resolver) && trim($resolver) !== '') {
            $instance = Container::getInstance()->make(trim($resolver));

            if ($instance instanceof Closure) {
                return $this->evaluateRequestCallback($instance, $request);
            }

            return is_callable($instance) ? $instance($request) : null;
        }

        return is_callable($resolver) ? $resolver($request) : null;
    }

    private function evaluateRequestCallback(Closure $callback, Request $request): mixed
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return $callback();
        }

        $firstType = $params[0]->getType();

        if (count($params) >= 2) {
            if ($firstType instanceof ReflectionNamedType && ($firstType->getName() === Request::class || is_a($request, $firstType->getName()))) {
                return $callback($request, $request->user());
            }

            return $callback($request->user(), $request);
        }

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return $callback($request->user(), $request);
        }

        if ($firstType === null && $params[0]->getName() === 'user') {
            return $callback($request->user());
        }

        return $callback($request);
    }

    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     */
    private function findWindowByScope(array $windows, AiTokenBudgetScope $scope): ?AiTokenBudgetWindow
    {
        foreach ($windows as $window) {
            if ($window->scope === $scope) {
                return $window;
            }
        }

        return null;
    }

    private function resolveTabulaManager(): TabulaManager
    {
        if ($this->tabula !== null) {
            return $this->tabula;
        }

        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : new TabulaManager($container);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager($this->resolveTabulaManager());
    }

    private function dispatchObservabilityEvent(object $event): void
    {
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();

        if ($configRepo === null || ! $container->bound('events')) {
            return;
        }

        if ($configRepo->get('tabula.observability.events', true) !== true) {
            return;
        }

        $container->make('events')->dispatch($event);
    }

    private function logMissingTenantWarning(string $actorId): void
    {
        $container = Container::getInstance();

        if (! $container->bound('log')) {
            return;
        }

        $channel = ContainerConfig::nullableString('tabula.observability.log_channel');
        $logger = $channel !== null ? Log::channel($channel) : Log::getFacadeRoot();

        $logger?->warning('Tabula AI token budget rejected request because a tenant limit is configured but tenant resolution returned null.', [
            'actor_hash' => hash('sha256', $actorId),
        ]);
    }
}
