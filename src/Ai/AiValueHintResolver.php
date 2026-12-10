<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;
use WeakMap;

/**
 * Resolves bounded, privacy-safe distinct value hints for eligible categorical and opt-in text columns.
 */
final class AiValueHintResolver
{
    public const int HARD_MAX_COLUMNS = 6;

    public const int MAX_VALUE_LENGTH = 80;

    /** @var WeakMap<Request, array<string, list<string>>>|null */
    private static ?WeakMap $requestCache = null;

    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestCache = null;

            return;
        }

        unset(self::$requestCache[$request]);
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, true>  $excludedColumns
     */
    public static function isEligibleColumn(
        Column $column,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
        Request $request,
    ): bool {
        if (! $column->isVisible($request)) {
            return false;
        }

        $component = $column->getComponent();

        if ($component instanceof MaskedTextCell || $column->isSensitive()) {
            return false;
        }

        $colKey = $column->getKey();
        $attr = $column->getAttribute();
        $jsonPath = $column->getJsonPath();

        if (isset($sensitiveKeys[$colKey])
            || isset($sensitiveKeys[$attr])
            || isset($excludedColumns[$colKey])
            || isset($excludedColumns[$attr])
            || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($attr, $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveAttributes)
        ) {
            return false;
        }

        if ($column instanceof ComputedColumn || $column->isRelationAggregate() || $column->isSubqueryAlias()) {
            return false;
        }

        if ($column->getValueResolver() !== null || $column->usesDotRelation() || $column->hasJsonPath()) {
            return false;
        }

        $isAllowedComponent = $component instanceof EnumCell
            || ($component instanceof SelectCell && ! $component->isMultiple())
            || $component::class === TextCell::class
            || $component::class === TruncatedTextCell::class;

        if (! $isAllowedComponent) {
            return false;
        }

        return self::extractDeclaredOptions($column, $request) !== [] || $column->allowsAiValueHints();
    }

    /**
     * @param  Column<mixed>  $column
     * @return list<string>
     */
    public static function extractDeclaredOptions(Column $column, Request $request): array
    {
        $component = $column->getComponent();

        if ($component instanceof EnumCell) {
            $props = $component->schemaProps($request);
            $labels = is_array($props['labels'] ?? null) ? $props['labels'] : [];

            return array_values(array_map('strval', array_keys($labels)));
        }

        if ($component instanceof SelectCell && ! $component->isMultiple()) {
            $props = $component->schemaProps($request);
            $options = is_array($props['options'] ?? null) ? $props['options'] : [];
            $values = [];

            foreach ($options as $option) {
                if (is_array($option) && array_key_exists('value', $option) && is_scalar($option['value'])) {
                    $values[] = (string) $option['value'];
                }
            }

            return $values;
        }

        return [];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $candidates
     * @return array<string, list<string>>
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        array $candidates,
        TableBuilder $builder,
        Request $request,
    ): array {
        if (! $aiConfig->allowsValueHints() || $candidates === []) {
            return [];
        }

        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_fill_keys($aiConfig->getExcludedColumns(), true);

        $max = max(1, min(20, $aiConfig->getMaxValueHints()));
        $minOcc = max(1, min(5, $aiConfig->getValueHintMinOccurrences()));
        $ttl = max(0, min(86400, $aiConfig->getValueHintCacheTtlSeconds()));
        $locale = app()->getLocale();
        $tenantScope = $this->resolveTenantScope($request);
        $routeParamsJson = json_encode($table->context()->routeParameters(), JSON_THROW_ON_ERROR);
        $user = $request->user();
        $rawActorId = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? $user->getAuthIdentifier()
            : null;
        $actorId = is_scalar($rawActorId) && (string) $rawActorId !== ''
            ? (string) $rawActorId
            : 'guest';
        $actorKey = $user !== null
            ? $user::class.':'.$actorId
            : 'guest';

        $cacheStore = $ttl > 0
            ? (ContainerConfig::optionalCacheStore($aiConfig->getCacheStore(), 'tabula.ai.cache_store')
                ?? ContainerConfig::optionalCacheStore(null, 'tabula.cache.store'))
            : null;

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $baseQuery = null;
        $hints = [];
        $acceptedCount = 0;

        foreach ($candidates as $column) {
            if ($acceptedCount >= self::HARD_MAX_COLUMNS) {
                break;
            }

            if (! self::isEligibleColumn($column, $sensitiveKeys, $sensitiveAttributes, $excludedColumns, $request)) {
                continue;
            }

            $acceptedCount++;
            $colKey = $column->getKey();
            $declared = self::extractDeclaredOptions($column, $request);

            if ($declared !== []) {
                $sanitizedDeclared = $this->sanitizeValues($declared, $max);

                if ($sanitizedDeclared !== []) {
                    $hints[$colKey] = $sanitizedDeclared;
                }

                continue;
            }

            if (! $column->allowsAiValueHints() || $table->dataSource() !== null) {
                continue;
            }

            $cacheKey = 'tabula:ai:vh:'.sha1(implode('|', [
                $table::class,
                $table->name(),
                $tenantScope ?? '',
                (string) ($table->context()->scopeToken() ?? ''),
                $routeParamsJson,
                $actorKey,
                $colKey,
                $locale,
                (string) $max,
                (string) $minOcc,
            ]));

            if ($ttl > 0) {
                if ($cacheStore !== null) {
                    $cached = $cacheStore->get($cacheKey);

                    if (is_array($cached)) {
                        $normalizedCached = $this->sanitizeValues($cached, $max);

                        if ($normalizedCached !== []) {
                            $hints[$colKey] = $normalizedCached;
                        }

                        continue;
                    }
                } else {
                    self::$requestCache ??= new WeakMap;
                    $bucket = self::$requestCache[$request] ?? [];

                    if (array_key_exists($cacheKey, $bucket)) {
                        if ($bucket[$cacheKey] !== []) {
                            $hints[$colKey] = $bucket[$cacheKey];
                        }

                        continue;
                    }
                }
            }

            $probedValues = [];

            try {
                if ($baseQuery === null) {
                    $context = new TableQueryContext(
                        table: $table,
                        config: $config,
                        state: new TableQueryState(
                            now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                            timezone: $config->resolveTimezone($request),
                        ),
                        request: $request,
                        visibleColumns: $visibleColumns,
                        visibleFilters: [],
                        endpoint: 'ai_schema',
                    );

                    $baseQuery = $this->engine->buildScopedQuery(
                        context: $context,
                        forListing: false,
                        applyTab: false,
                        applySearchAndFilters: false,
                    );
                }

                $probe = clone $baseQuery;
                $attr = $column->getAttribute();
                $model = $probe->getModel();
                $qualifiedCol = str_contains($attr, '.') ? $attr : $model->qualifyColumn($attr);
                $wrappedCol = $probe->getQuery()->getGrammar()->wrap($qualifiedCol);

                $probe->getQuery()->columns = null;
                $probe->getQuery()->setBindings([], 'select');
                $probe->getQuery()->orders = null;
                $probe->getQuery()->setBindings([], 'order');
                $probe->getQuery()->limit = null;
                $probe->getQuery()->offset = null;

                $probe->selectRaw("{$wrappedCol} as tabula_vh_val")
                    ->whereNotNull($qualifiedCol)
                    ->groupBy($qualifiedCol);

                if ($minOcc > 1) {
                    $probe->havingRaw('COUNT(*) >= ?', [$minOcc]);
                }

                $probe->orderBy($qualifiedCol)->limit($max + 1);

                $rows = $probe->toBase()->get();

                if ($rows->count() <= $max) {
                    $rawValues = [];

                    foreach ($rows as $row) {
                        if (is_object($row) && property_exists($row, 'tabula_vh_val')) {
                            $rawValues[] = $row->tabula_vh_val;
                        } elseif (is_array($row) && array_key_exists('tabula_vh_val', $row)) {
                            $rawValues[] = $row['tabula_vh_val'];
                        }
                    }

                    $probedValues = $this->sanitizeValues($rawValues, $max);
                }
            } catch (Throwable) {
                continue;
            }

            if ($ttl > 0) {
                if ($cacheStore !== null) {
                    $cacheStore->put($cacheKey, $probedValues, now()->addSeconds($ttl));
                } else {
                    self::$requestCache ??= new WeakMap;
                    $bucket = self::$requestCache[$request] ?? [];
                    $bucket[$cacheKey] = $probedValues;
                    self::$requestCache[$request] = $bucket;
                }
            }

            if ($probedValues !== []) {
                $hints[$colKey] = $probedValues;
            }
        }

        return $hints;
    }

    /**
     * @param  array<mixed>  $rawValues
     * @return list<string>
     */
    private function sanitizeValues(array $rawValues, int $max): array
    {
        $values = [];

        foreach ($rawValues as $raw) {
            if (! is_scalar($raw) || is_bool($raw)) {
                continue;
            }

            $clean = Bcp47Locale::stripUnsafeBidiAndControl((string) $raw);
            $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $clean);
            $clean = trim($clean);

            if ($clean === '' || mb_strlen($clean) > self::MAX_VALUE_LENGTH) {
                continue;
            }

            if (! in_array($clean, $values, true)) {
                $values[] = $clean;
            }

            if (count($values) >= $max) {
                break;
            }
        }

        return $values;
    }

    private function resolveTenantScope(Request $request): ?string
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager->resolveTenantScope($request);
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            return $container->make(PreferenceManager::class)->resolveTenantScope($request);
        }

        return null;
    }
}
