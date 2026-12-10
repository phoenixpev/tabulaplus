<?php

declare(strict_types=1);

namespace Tabula\Query;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tabula\AbstractTable;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Sorting\SortClause;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableConfig;
use Tabula\TableContext;
use UnitEnum;

/**
 * Serializable execution snapshot rehydrating table, context, locale, timezone, and user resolver inside queued jobs without mutating global Auth.
 */
final readonly class TableExecutionContext
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  class-string|null  $userClass
     * @param  array<string, mixed>  $routeParams
     * @param  array<string, mixed>  $parents
     * @param  array<string, mixed>  $queryState
     * @param  list<array<string, mixed>>  $scopeChain
     */
    public function __construct(
        public string $tableClass,
        public string|int|null $userId,
        public ?string $userClass,
        public ?string $guard,
        public array $routeParams,
        public array $parents,
        public string $locale,
        public string $timezone,
        public array $queryState,
        public ?string $urlParamPrefix,
        public ?string $routeNamePrefix,
        public array $scopeChain,
        public string $actorId,
        public ?string $ip = null,
        public ?string $scopeToken = null,
        public ?string $rootTableClass = null,
        public ?string $rootRoutePrefix = null,
        public ?string $tenantScope = null,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $scopeChain
     */
    public static function capture(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        string $actorId,
        array $scopeChain = [],
    ): self {
        $user = $request->user();
        $userId = null;
        $userClass = null;

        if ($user instanceof Authenticatable) {
            $rawId = $user->getAuthIdentifier();

            if (is_int($rawId) || is_string($rawId)) {
                $userId = $rawId;
            }

            if ($user instanceof Model) {
                $userClass = $user::class;
            } elseif ($userId !== null) {
                $userClass = GenericUser::class;
            }
        }

        $container = Container::getInstance();
        $preferences = $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;

        return new self(
            tableClass: $table::class,
            userId: $userId,
            userClass: $userClass,
            guard: null,
            routeParams: self::serializeContextBag($table->context()->routeParameters()),
            parents: self::serializeContextBag($table->context()->parents()),
            locale: app()->getLocale(),
            timezone: $state->timezone,
            queryState: $state->toArray(),
            urlParamPrefix: $config->getUrlParamPrefix(),
            routeNamePrefix: $config->getRouteNamePrefix(),
            scopeChain: $scopeChain !== [] ? $scopeChain : $table->context()->scopeChain(),
            actorId: $actorId,
            ip: $request->ip(),
            scopeToken: $table->context()->scopeToken(),
            rootTableClass: $table->context()->rootTableClass(),
            rootRoutePrefix: $table->context()->rootRoutePrefix(),
            tenantScope: $preferences->resolveTenantScope($request),
        );
    }

    /**
     * Rehydrate a fresh AbstractTable, Request (with non-global user resolver), TableQueryState, and TableConfig.
     *
     * @return array{
     *     table: AbstractTable<mixed>,
     *     request: Request,
     *     state: TableQueryState,
     *     config: TableConfig,
     * }
     */
    public function rehydrate(): array
    {
        $container = Container::getInstance();

        if ($this->locale !== '') {
            app()->setLocale($this->locale);
        }

        $tenancyInitializer = ContainerConfig::get('tabula.queue.tenancy_initializer');

        if ($tenancyInitializer instanceof Closure) {
            $tenancyInitializer($this);
        } elseif (is_string($tenancyInitializer) && $tenancyInitializer !== '') {
            $instance = $container->make($tenancyInitializer);

            if (is_callable($instance)) {
                $instance($this);
            }
        } elseif (is_callable($tenancyInitializer)) {
            $tenancyInitializer($this);
        }

        $request = Request::create('/', 'POST', server: [
            'REMOTE_ADDR' => $this->ip ?? '127.0.0.1',
        ]);

        $missingModels = [];
        $deserializedRouteParams = self::deserializeContextBag($this->routeParams, $missingModels);

        if ($deserializedRouteParams !== []) {
            $syntheticRoute = new Route('POST', '/_tabula/worker', static fn (): null => null);
            $syntheticRoute->bind($request);

            foreach ($deserializedRouteParams as $paramKey => $paramValue) {
                $syntheticRoute->setParameter((string) $paramKey, $paramValue);
            }

            $request->setRouteResolver(static fn (): Route => $syntheticRoute);
        }

        if ($this->userId !== null && $this->userClass !== null) {
            if ($this->userClass === GenericUser::class) {
                $user = new GenericUser(['id' => $this->userId]);
                $request->setUserResolver(static fn (): GenericUser => $user);
            } else {
                $resolvedClass = Relation::getMorphedModel($this->userClass) ?? $this->userClass;

                if (is_string($resolvedClass) && class_exists($resolvedClass) && is_subclass_of($resolvedClass, Model::class)) {
                    $user = $resolvedClass::find($this->userId);

                    if ($user !== null) {
                        $request->setUserResolver(static fn (): mixed => $user);
                    }
                }
            }
        }

        /** @var list<array{type: string, key: string, row_key: string}> $normalizedChain */
        $normalizedChain = $this->scopeChain;

        $tableContext = new TableContext(
            routeParameters: $deserializedRouteParams,
            parents: self::deserializeContextBag($this->parents, $missingModels),
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $normalizedChain,
        );

        if ($missingModels !== []) {
            $request->attributes->set('tabula.missing_serialized_models', true);
        }

        /** @var AbstractTable<mixed> $table */
        $table = $container->make($this->tableClass)->withContext($tableContext);

        if ($this->urlParamPrefix !== null) {
            $table = $table->withUrlPrefix($this->urlParamPrefix);
        }

        if ($this->routeNamePrefix !== null) {
            $table = $table->forRoutePrefix($this->routeNamePrefix);
        }

        $state = $this->rehydrateQueryState();
        $config = $table->resolveConfig();

        return [
            'table' => $table,
            'request' => $request,
            'state' => $state,
            'config' => $config,
        ];
    }

    public function finalizeTenancy(): void
    {
        $tenancyFinalizer = ContainerConfig::get('tabula.queue.tenancy_finalizer');

        if ($tenancyFinalizer instanceof Closure) {
            $tenancyFinalizer($this);
        } elseif (is_string($tenancyFinalizer) && $tenancyFinalizer !== '') {
            $instance = Container::getInstance()->make($tenancyFinalizer);

            if (is_callable($instance)) {
                $instance($this);
            }
        } elseif (is_callable($tenancyFinalizer)) {
            $tenancyFinalizer($this);
        }
    }

    private function rehydrateQueryState(): TableQueryState
    {
        $raw = $this->queryState;
        $sorts = [];

        if (isset($raw['sort']) && is_array($raw['sort'])) {
            foreach ($raw['sort'] as $entry) {
                if (is_array($entry) && is_string($entry['column'] ?? null)) {
                    $sorts[] = new SortClause(
                        $entry['column'],
                        is_string($entry['direction'] ?? null) ? $entry['direction'] : 'asc',
                    );
                }
            }
        }

        return new TableQueryState(
            page: (int) ($raw['page'] ?? 1),
            cursor: is_string($raw['cursor'] ?? null) ? $raw['cursor'] : null,
            perPage: (int) ($raw['per_page'] ?? 10),
            sort: $sorts,
            search: is_string($raw['search'] ?? null) ? $raw['search'] : '',
            filters: is_array($raw['filters'] ?? null) ? $raw['filters'] : [],
            tab: is_string($raw['tab'] ?? null) ? $raw['tab'] : null,
            filterPresets: is_array($raw['filter_presets'] ?? null) ? array_values(array_map('strval', $raw['filter_presets'])) : [],
            groupBy: is_string($raw['group_by'] ?? null) ? $raw['group_by'] : null,
            view: is_string($raw['view'] ?? null) ? $raw['view'] : null,
            mode: is_string($raw['mode'] ?? null) ? $raw['mode'] : 'table',
            now: is_string($raw['now'] ?? null) ? $raw['now'] : '',
            timezone: is_string($raw['timezone'] ?? null) && $raw['timezone'] !== '' ? $raw['timezone'] : $this->timezone,
            dateStart: is_string($raw['date_start'] ?? null) && $raw['date_start'] !== '' ? $raw['date_start'] : null,
            dateEnd: is_string($raw['date_end'] ?? null) && $raw['date_end'] !== '' ? $raw['date_end'] : null,
            datePeriod: is_string($raw['date_period'] ?? null) && $raw['date_period'] !== '' ? $raw['date_period'] : null,
            compare: is_string($raw['compare'] ?? null) && trim($raw['compare']) !== '' ? strtolower(trim($raw['compare'])) : null,
            compareStart: is_string($raw['compare_start'] ?? null) && trim($raw['compare_start']) !== '' ? trim($raw['compare_start']) : null,
            compareEnd: is_string($raw['compare_end'] ?? null) && trim($raw['compare_end']) !== '' ? trim($raw['compare_end']) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $bag
     * @return array<string, mixed>
     */
    private static function serializeContextBag(array $bag): array
    {
        $serialized = [];

        foreach ($bag as $key => $value) {
            if ($value instanceof Model) {
                $serialized[(string) $key] = [
                    '__tabula_model' => $value::class,
                    'key' => $value->getKey(),
                ];
            } elseif ($value instanceof UnitEnum) {
                $serialized[(string) $key] = ScalarNormalizer::enumValue($value);
            } elseif (is_scalar($value) || $value === null || is_array($value)) {
                $serialized[(string) $key] = $value;
            }
        }

        return $serialized;
    }

    /**
     * @param  array<string, mixed>  $bag
     * @param  list<string>  $missing
     * @return array<string, mixed>
     */
    private static function deserializeContextBag(array $bag, array &$missing = []): array
    {
        $deserialized = [];

        foreach ($bag as $key => $value) {
            if (is_array($value) && array_key_exists('__tabula_model', $value)) {
                $modelClass = $value['__tabula_model'];
                $modelKey = $value['key'] ?? null;
                $resolved = null;

                if (
                    is_string($modelClass)
                    && $modelClass !== ''
                    && class_exists($modelClass)
                    && is_subclass_of($modelClass, Model::class)
                    && (is_int($modelKey) || (is_string($modelKey) && $modelKey !== ''))
                ) {
                    $resolved = $modelClass::find($modelKey);
                }

                if (! $resolved instanceof Model) {
                    $missing[] = (string) $key;
                    $deserialized[$key] = null;
                } else {
                    $deserialized[$key] = $resolved;
                }
            } else {
                $deserialized[$key] = $value;
            }
        }

        return $deserialized;
    }
}
