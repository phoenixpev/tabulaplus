<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Events\TableAiProposalApplied;
use Tabula\Events\TableAiProposalRejected;
use Tabula\Events\TableAiProposalUndone;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Manages short-lived, privacy-redacted proposal context registry and outcome telemetry dispatch (FEAT-48).
 */
final class AiProposalFeedbackService
{
    public function __construct(
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?ActorResolver $actorResolver = null,
    ) {}

    public function isEnabled(): bool
    {
        $config = ContainerConfig::config();

        return $config !== null
            && $config->get('tabula.ai.telemetry.enabled', false) === true
            && $config->get('tabula.ai.telemetry.feedback', false) === true;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function remember(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $capability,
        string $driver,
        ?string $model,
        ?string $modelTier,
        string $promptHash,
        string $proposalId,
        ?string $prefillKind = null,
    ): void {
        if (! $this->isEnabled() || strlen($proposalId) !== 26 || ! Str::isUlid($proposalId)) {
            return;
        }

        $cache = $this->resolveCacheRepository($aiConfig);

        if ($cache === null) {
            return;
        }

        $actorId = $this->resolveActorResolver()->resolve($request);
        $tenantId = $this->resolveTenantScope($aiConfig, $request);
        $ttlMinutes = max(5, min(1440, ContainerConfig::int('tabula.ai.telemetry.feedback_ttl_minutes', 30)));
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addMinutes($ttlMinutes);

        $context = [
            'v' => 1,
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => $capability,
            'prefill_kind' => $prefillKind,
            'driver' => $driver,
            'model' => $model,
            'model_tier' => $modelTier,
            'prompt_hash' => $promptHash,
            'actor_hash' => hash('sha256', $actorId),
            'tenant_hash' => $tenantId !== null ? hash('sha256', $tenantId) : null,
            'route_scope_hash' => hash('sha256', $table->context()->scopeToken() ?? ''),
            'issued_at' => $now->getTimestamp(),
            'expires_at' => $expiresAt->getTimestamp(),
        ];

        $cache->put($this->cacheKey($proposalId), $context, $expiresAt);
    }

    /**
     * Verify + consume a proposal_id and dispatch the matching outcome event.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  'applied'|'undone'|'discarded'  $outcome
     * @return bool false when the id is unknown, expired, or belongs to another actor/tenant
     */
    public function recordOutcome(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $proposalId,
        string $outcome,
    ): bool {
        if (! $this->isEnabled()
            || ! in_array($outcome, ['applied', 'undone', 'discarded'], true)
            || strlen($proposalId) !== 26
            || ! Str::isUlid($proposalId)
        ) {
            return false;
        }

        $cache = $this->resolveCacheRepository($aiConfig);

        if ($cache === null) {
            return false;
        }

        $key = $this->cacheKey($proposalId);
        $context = $cache->get($key);

        if (! is_array($context) || ($context['v'] ?? null) !== 1) {
            return false;
        }

        if (($context['table_class'] ?? null) !== $table::class) {
            return false;
        }

        $actorId = $this->resolveActorResolver()->resolve($request);
        $storedActorHash = $context['actor_hash'] ?? null;

        if (! is_string($storedActorHash) || ! hash_equals($storedActorHash, hash('sha256', $actorId))) {
            return false;
        }

        $tenantId = $this->resolveTenantScope($aiConfig, $request);
        $expectedTenantHash = $tenantId !== null ? hash('sha256', $tenantId) : null;
        $storedTenantHash = $context['tenant_hash'] ?? null;

        if ($expectedTenantHash === null) {
            if ($storedTenantHash !== null) {
                return false;
            }
        } elseif (! is_string($storedTenantHash) || ! hash_equals($storedTenantHash, $expectedTenantHash)) {
            return false;
        }

        $storedScopeHash = $context['route_scope_hash'] ?? null;

        if (! is_string($storedScopeHash)
            || ! hash_equals($storedScopeHash, hash('sha256', $table->context()->scopeToken() ?? ''))
        ) {
            return false;
        }

        $capability = is_string($context['capability'] ?? null) ? $context['capability'] : '';
        $prefillKind = is_string($context['prefill_kind'] ?? null) && $context['prefill_kind'] !== ''
            ? $context['prefill_kind']
            : null;
        $tableConfig = $table->resolveConfig();

        $authorized = match (true) {
            $capability === 'action_propose' => PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $tableConfig, $request)
                || PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $tableConfig, $request),
            $capability === 'chart_composer' => AiChartCapabilityGate::isEnabled($table, $tableConfig, $aiConfig, $request),
            $capability === 'query' && $prefillKind !== null => PolicyResolver::authorizeAi($aiConfig, 'query', $table, $tableConfig, $request)
                || (in_array($prefillKind, ['export', 'schedule', 'alert'], true)
                    && PolicyResolver::authorizeAi($aiConfig, "{$prefillKind}_prefill", $table, $tableConfig, $request)),
            default => $capability !== '' && PolicyResolver::authorizeAi($aiConfig, $capability, $table, $tableConfig, $request),
        };

        if (! $authorized) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $now = CarbonImmutable::now('UTC');
        $ttlMinutes = max(5, min(1440, ContainerConfig::int('tabula.ai.telemetry.feedback_ttl_minutes', 30)));
        $expiresAt = is_numeric($context['expires_at'] ?? null)
            ? CarbonImmutable::createFromTimestamp((int) $context['expires_at'], 'UTC')
            : $now->addMinutes($ttlMinutes);

        if (! $expiresAt->greaterThan($now)) {
            $expiresAt = $now->addMinutes($ttlMinutes);
        }

        $appliedKey = "{$key}:applied";
        $consumed = match ($outcome) {
            'applied' => $cache->add($appliedKey, 1, $expiresAt),
            'discarded' => $cache->add($appliedKey, 1, $expiresAt) && $cache->forget($key),
            'undone' => $cache->forget($key),
        };

        if (! $consumed) {
            return false;
        }

        if ($outcome === 'undone') {
            $cache->forget($appliedKey);
        }

        $issuedAt = is_numeric($context['issued_at'] ?? null) ? (int) $context['issued_at'] : $now->getTimestamp();
        $latencyMs = (float) max(0, $now->getTimestamp() - $issuedAt) * 1000.0;

        $container = Container::getInstance();

        if ($container->bound('events')) {
            $tableName = is_string($context['table_name'] ?? null) ? $context['table_name'] : $table->name();
            $driver = is_string($context['driver'] ?? null) ? $context['driver'] : 'null';
            $model = is_string($context['model'] ?? null) ? $context['model'] : null;
            $modelTier = is_string($context['model_tier'] ?? null) ? $context['model_tier'] : null;
            $promptHash = is_string($context['prompt_hash'] ?? null) ? $context['prompt_hash'] : '';

            $eventClass = match ($outcome) {
                'applied' => TableAiProposalApplied::class,
                'undone' => TableAiProposalUndone::class,
                'discarded' => TableAiProposalRejected::class,
            };

            $container->make('events')->dispatch(new $eventClass(
                tableClass: $table::class,
                tableName: $tableName,
                capability: $capability,
                driver: $driver,
                model: $model,
                modelTier: $modelTier,
                actorId: $actorId,
                tenantId: $tenantId,
                promptHash: $promptHash,
                proposalId: $proposalId,
                outcome: $outcome,
                latencyMs: $latencyMs,
                user: $request->user(),
            ));
        }

        return true;
    }

    public function resolveTenantScope(AiConfig $aiConfig, Request $request): ?string
    {
        return AiTenantResolver::resolve($aiConfig, $request, $this->resolveTabulaManager(), $this->resolvePreferenceManager());
    }

    public function resolveCacheRepository(AiConfig $aiConfig): ?CacheRepository
    {
        $storeName = ContainerConfig::nullableString('tabula.ai.telemetry.cache_store')
            ?? $aiConfig->getCacheStore()
            ?? ContainerConfig::nullableString('tabula.ai.cache_store')
            ?? ContainerConfig::nullableString('tabula.cache.store');

        return ContainerConfig::optionalCacheStore($storeName);
    }

    public function cacheKey(string $proposalId): string
    {
        return 'tabula:ai:feedback:v1:'.hash('sha256', $proposalId);
    }

    private function resolveActorResolver(): ActorResolver
    {
        if ($this->actorResolver !== null) {
            return $this->actorResolver;
        }

        $container = Container::getInstance();

        return $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;
    }

    private function resolvePreferenceManager(): ?PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : null;
    }

    private function resolveTabulaManager(): ?TabulaManager
    {
        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : null;
    }
}
