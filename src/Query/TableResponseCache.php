<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Cache\TaggableStore;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\Security\ActorResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Throwable;

/**
 * Full-payload GET/hydration cache with schema/state/actor keys, tag support, and universal epoch invalidation.
 */
final class TableResponseCache
{
    public function __construct(
        private readonly ActorResolver $actorResolver,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    public static function flushIfConfigured(AbstractTable $table, TableConfig $config): void
    {
        $container = Container::getInstance();

        if (! $container->bound(self::class) && ! $container->bound('cache')) {
            return;
        }

        $instance = $container->bound(self::class)
            ? $container->make(self::class)
            : new self(
                $container->make(ActorResolver::class),
                $container->bound(PreferenceManager::class) ? $container->make(PreferenceManager::class) : null,
            );

        $instance->flush($table->name(), $config->getCacheTags(), $config->getCacheStore());
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  callable(): array<string, mixed>  $producer
     * @return array<string, mixed>
     */
    public function rememberPayload(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        string $schemaHash,
        bool $includeSchema,
        callable $producer,
    ): array {
        if (! $config->usesResponseCache()) {
            return $producer();
        }

        if ($table->resolvePrefill($request)?->rows !== null) {
            return $producer();
        }

        $repo = $this->resolveCacheRepository($config->getCacheStore());
        $minSignedAttachmentTtl = $this->resolveMinSignedAttachmentTtl($table, $config, $request);
        $cacheKey = $this->buildKey($table, $config, $state, $request, $schemaHash, $includeSchema, $repo, $minSignedAttachmentTtl !== null);
        $bypass = TableQueryEngine::shouldBypassReadConnection($request, $table, $config);
        $tags = $config->getCacheTags();
        $tagged = $this->resolveTaggedRepository($repo, $tags);

        if (! $bypass) {
            $cached = $tagged->get($cacheKey);

            if (is_array($cached)) {
                return $cached;
            }
        }

        $payload = $producer();
        $ttl = max(1, $config->getCacheTtlSeconds());

        if ($minSignedAttachmentTtl !== null) {
            $ttl = min($ttl, max(1, intdiv($minSignedAttachmentTtl, 2)));
        }

        $fxMeta = $payload['meta']['fx'] ?? null;

        if (is_array($fxMeta) && ($fxMeta['active'] ?? false) === true) {
            $fxCacheEnabled = ContainerConfig::bool('tabula.fx.cache.enabled', true);
            $fxCacheTtl = ContainerConfig::int('tabula.fx.cache.ttl_seconds', 3600, 0);

            if (! $fxCacheEnabled || $fxCacheTtl <= 0) {
                return $payload;
            }

            $isStale = ($fxMeta['stale'] ?? false) === true;

            if ($isStale) {
                $staleCap = min(30, $fxCacheTtl);
                $ttl = min($ttl, max(1, $staleCap));
            } else {
                $ttl = min($ttl, $fxCacheTtl);
            }
        }

        $tagged->put($cacheKey, $payload, now()->addSeconds($ttl));

        return $payload;
    }

    /**
     * @param  list<string>  $tags
     */
    public function flush(string $tableName, array $tags = [], ?string $store = null): void
    {
        $repo = $this->resolveCacheRepository($store);
        $repo->forever($this->epochKey($tableName), (string) Str::ulid());

        if ($tags !== [] && $repo->getStore() instanceof TaggableStore) {
            $repo->tags($tags)->flush();
        }

        QueryCacheBuffer::flushTable($tableName, $store);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function buildKey(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        string $schemaHash,
        bool $includeSchema,
        CacheRepository $repo,
        bool $forceVaryByActor = false,
    ): string {
        $epochKey = $this->epochKey($table->name());
        $epoch = $repo->get($epochKey);

        if (! is_string($epoch) || $epoch === '') {
            $epoch = '1';
        }

        $stateArr = $state->toArray();

        if (! $request->query->has('now')) {
            $stateArr['now'] = '';
        }

        $actorPart = 'shared';

        if ($config->cacheVariesByUser() || $forceVaryByActor) {
            $user = $request->user();
            $actorPart = $user !== null
                ? 'user:'.$user->getAuthIdentifier()
                : ($request->hasSession() ? 'session:'.$request->session()->getId() : $this->actorResolver->resolve($request));
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        $components = [
            'table' => $table->name(),
            'class' => $table::class,
            'epoch' => $epoch,
            'schema_hash' => $schemaHash,
            'include_schema' => $includeSchema,
            'if_none_match' => $request->header('If-None-Match-Schema'),
            'include' => $request->query('include'),
            'include_charts' => $request->query('include_charts'),
            'highlight' => $request->query('highlight'),
            'open' => $request->query('open'),
            'range_offset' => $state->rangeOffset,
            'range_limit' => $state->rangeLimit,
            'state' => $stateArr,
            'actor' => $actorPart,
            'tenant' => $this->resolveTenantScope($request),
            'builder_fingerprint' => $builder->schemaFingerprint(),
            'plugin_tenant_scopes' => $builder->tenantScopeTokens(),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prefill' => $table->resolvePrefill($request)?->cacheFingerprint(),
            'fx' => $this->resolveFxCacheFingerprint($config, $state, $request),
            'locale' => app()->getLocale(),
        ];

        $prefix = $this->resolvePrefix();

        return $prefix.':'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveFxCacheFingerprint(TableConfig $config, TableQueryState $state, Request $request): ?array
    {
        $fxConfig = $config->getFxConfig();

        if ($fxConfig === null || ! $fxConfig->isAuthorized($request)) {
            return null;
        }

        $container = Container::getInstance();
        $tabula = $container->bound(TabulaManager::class) ? $container->make(TabulaManager::class) : null;
        $fake = $tabula instanceof TabulaManager ? $tabula->fakeFxProvider() : null;
        $providerFingerprint = null;

        if ($fake !== null) {
            try {
                $serializedFake = serialize($fake);
            } catch (Throwable) {
                $serializedFake = $fake::class.':'.spl_object_id($fake);
            }

            $providerFingerprint = 'fake:'.sha1($serializedFake);
        } else {
            $override = $fxConfig->getProvider();

            if ($override instanceof StaticFxRateProvider) {
                $providerFingerprint = 'static_obj:'.sha1(serialize($override));
            } elseif (is_object($override)) {
                $providerFingerprint = $override::class;
            } elseif (is_string($override) && $override !== '') {
                $providerFingerprint = $override;
            } else {
                $driverName = ContainerConfig::string('tabula.fx.driver', 'null');
                $driverCfg = ContainerConfig::get("tabula.fx.drivers.{$driverName}", []);
                $providerFingerprint = $driverName.':'.sha1((string) json_encode($driverCfg));
            }
        }

        return [
            'active_currency' => $state->currency ?? $fxConfig->getReportingCurrency(),
            'rate_mode' => $fxConfig->getRateMode()->value,
            'fallback_behavior' => $fxConfig->getFallbackBehavior()->value,
            'fx_column' => $fxConfig->getFxColumn(),
            'date_column' => $fxConfig->getDateColumn(),
            'allow_native' => $fxConfig->allowsNative(),
            'provider' => $providerFingerprint,
            'cache_ttl' => ContainerConfig::int('tabula.fx.cache.ttl_seconds', 3600, 0),
        ];
    }

    private function epochKey(string $tableName): string
    {
        return $this->resolvePrefix().":epoch:{$tableName}";
    }

    /**
     * @param  list<string>  $tags
     */
    private function resolveTaggedRepository(CacheRepository $repo, array $tags): CacheRepository
    {
        if ($tags !== [] && $repo->getStore() instanceof TaggableStore) {
            return $repo->tags($tags);
        }

        return $repo;
    }

    private function resolveCacheRepository(?string $store): CacheRepository
    {
        return ContainerConfig::cacheStore($store, 'tabula.cache.store');
    }

    private function resolvePrefix(): string
    {
        return ContainerConfig::string('tabula.cache.prefix', 'tabula:cache');
    }

    /**
     * Resolve the minimum signed URL TTL (in seconds) across visible AttachmentCell columns, or null if none.
     *
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveMinSignedAttachmentTtl(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): ?int {
        $tableAttConfig = $config->getAttachmentConfig();

        if ($tableAttConfig !== null && ! $tableAttConfig->isEnabled()) {
            return null;
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $minTtl = null;

        foreach ($builder->columns() as $col) {
            if (! $col->isVisible($request)) {
                continue;
            }

            $comp = $col->getComponent();

            if (! $comp instanceof AttachmentCell) {
                continue;
            }

            $ttl = $comp->getSignedUrlTtlSeconds($tableAttConfig);
            $minTtl = $minTtl === null ? $ttl : min($minTtl, $ttl);
        }

        return $minTtl;
    }

    private function resolveTenantScope(Request $request): ?string
    {
        return $this->resolvePreferenceManager()->resolveTenantScope($request);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
    }
}
