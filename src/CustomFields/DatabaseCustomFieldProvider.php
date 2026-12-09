<?php

declare(strict_types=1);

namespace Tabula\CustomFields;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Contracts\CustomFieldProvider;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\CustomFieldType;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Throwable;
use WeakMap;

/**
 * Optional database-backed CustomFieldProvider reading tabula_custom_fields with Octane-safe WeakMap request caching.
 */
final class DatabaseCustomFieldProvider implements CustomFieldProvider
{
    /** @var WeakMap<Request, array<string, list<CustomFieldDefinition>>>|null */
    private static ?WeakMap $requestCache = null;

    private readonly bool $hasExplicitRequireTenantScope;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly ?string $table = null,
        private readonly ?Closure $tenantResolver = null,
        private readonly ?bool $requireTenantScope = null,
        private readonly ?string $cacheStore = null,
        private readonly ?int $cacheTtlSeconds = null,
    ) {
        $this->hasExplicitRequireTenantScope = $requireTenantScope !== null;
    }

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

    public static function invalidate(string $tableName, ?string $tenantScope = null, ?string $store = null): void
    {
        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return;
        }

        self::resolveCacheRepository($store)->forget(self::laravelCacheKey($tableName, $tenantScope));
    }

    public function withScoping(?Closure $tenantResolver, bool $requireTenantScope, bool $forceRequireTenantScope = false): self
    {
        return new self(
            connection: $this->connection,
            table: $this->table,
            tenantResolver: $tenantResolver ?? $this->tenantResolver,
            requireTenantScope: ($forceRequireTenantScope || ! $this->hasExplicitRequireTenantScope)
                ? $requireTenantScope
                : $this->requireTenantScope,
            cacheStore: $this->cacheStore,
            cacheTtlSeconds: $this->cacheTtlSeconds,
        );
    }

    public function resolveTenantScope(Request $request): ?string
    {
        if ($this->tenantResolver !== null) {
            $normalized = ScalarNormalizer::toNullableString(($this->tenantResolver)($request));

            return $normalized !== null && $normalized !== '' ? $normalized : null;
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            return $container->make(PreferenceManager::class)->resolveTenantScope($request);
        }

        return (new PreferenceManager)->resolveTenantScope($request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return list<CustomFieldDefinition>
     */
    public function fieldsFor(AbstractTable $table, Request $request): array
    {
        $tenantScope = $this->resolveTenantScope($request);

        if ($this->shouldRequireTenantScope() && $tenantScope === null) {
            return [];
        }

        $tableName = $table->name();
        $cacheKey = implode("\0", [
            $this->tableName(),
            $this->connectionName() ?? '',
            $tableName,
            $tenantScope ?? '__null__',
        ]);

        self::$requestCache ??= new WeakMap;
        $bucket = self::$requestCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $definitions = $this->loadTenantDefinitions($tableName, $tenantScope);

        $bucket = self::$requestCache[$request] ?? [];
        $bucket[$cacheKey] = $definitions;
        self::$requestCache[$request] = $bucket;

        return $definitions;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function fingerprintFor(AbstractTable $table, Request $request): string
    {
        $tenantScope = $this->resolveTenantScope($request);

        if ($this->shouldRequireTenantScope() && $tenantScope === null) {
            return hash('sha256', 'unscoped_empty');
        }

        $definitions = $this->fieldsFor($table, $request);
        $parts = array_map(
            static fn (CustomFieldDefinition $def): string => $def->fingerprint(),
            $definitions,
        );

        return hash('sha256', ($tenantScope ?? '__null__').'|'.implode('|', $parts));
    }

    /**
     * @return list<CustomFieldDefinition>
     */
    private function loadTenantDefinitions(string $tableName, ?string $tenantScope): array
    {
        $ttl = $this->cacheTtlSeconds ?? ContainerConfig::int('tabula.custom_fields.cache_ttl_seconds', 0, 0);
        $container = Container::getInstance();

        if ($ttl > 0 && $container->bound('cache')) {
            $repo = self::resolveCacheRepository($this->cacheStore ?? ContainerConfig::nullableString('tabula.custom_fields.cache_store'));
            $key = self::laravelCacheKey($tableName, $tenantScope);
            $cached = $repo->get($key);

            if (is_array($cached)) {
                return array_values(array_filter(
                    $cached,
                    static fn (mixed $item): bool => $item instanceof CustomFieldDefinition,
                ));
            }

            $fresh = $this->queryActiveDefinitions($tableName, $tenantScope);
            $repo->put($key, $fresh, now()->addSeconds($ttl));

            return $fresh;
        }

        return $this->queryActiveDefinitions($tableName, $tenantScope);
    }

    /**
     * @return list<CustomFieldDefinition>
     */
    private function queryActiveDefinitions(string $tableName, ?string $tenantScope): array
    {
        $query = $this->db()->table($this->tableName())
            ->where('table_name', $tableName)
            ->where('is_active', true);
        $this->applyTenantScope($query, $tenantScope);

        $rows = $query->orderBy('position')->orderBy('key')->get();
        $maxOptions = ContainerConfig::int('tabula.custom_fields.max_options_per_field', 200, 1);
        $definitions = [];

        foreach ($rows as $row) {
            $type = CustomFieldType::tryFrom((string) ($row->type ?? ''));

            if ($type === null) {
                $this->logWarning('Tabula database custom field skipped due to unknown type.', [
                    'table' => $tableName,
                    'key' => $row->key ?? null,
                    'type' => $row->type ?? null,
                ]);

                continue;
            }

            $settings = $this->decodeJson($row->settings ?? null);
            $storage = $this->hydrateStorage(
                mode: (string) ($row->storage_mode ?? 'json'),
                target: (string) ($row->storage_target ?? ''),
                settings: $settings,
            );

            if ($storage === null) {
                $this->logWarning('Tabula database custom field skipped due to invalid storage descriptor.', [
                    'table' => $tableName,
                    'key' => $row->key ?? null,
                    'storage_mode' => $row->storage_mode ?? null,
                    'storage_target' => $row->storage_target ?? null,
                ]);

                continue;
            }

            $rawOptions = $this->decodeJson($row->options ?? null);

            if (count($rawOptions) > $maxOptions) {
                $rawOptions = array_slice($rawOptions, 0, $maxOptions, ! array_is_list($rawOptions));
            }

            $rawRules = $this->decodeJson($row->validation_rules ?? null);
            $defaultVal = $this->decodeJsonValue($row->default_value ?? null);

            $definitions[] = new CustomFieldDefinition(
                key: (string) $row->key,
                label: (string) $row->label,
                type: $type,
                storage: $storage,
                sortable: (bool) ($row->sortable ?? false),
                searchable: (bool) ($row->searchable ?? false),
                filterable: (bool) ($row->filterable ?? true),
                editable: (bool) ($row->editable ?? false),
                exportable: (bool) ($row->exportable ?? true),
                importable: (bool) ($row->importable ?? false),
                hiddenByDefault: (bool) ($row->hidden_by_default ?? false),
                required: (bool) ($row->required ?? false),
                defaultValue: $defaultVal,
                validationRules: array_values($rawRules),
                options: $rawOptions,
                currency: is_string($settings['currency'] ?? null) && $settings['currency'] !== '' ? $settings['currency'] : null,
                minorUnits: (bool) ($settings['minor_units'] ?? false),
                decimals: isset($settings['decimals']) && is_numeric($settings['decimals']) ? (int) $settings['decimals'] : 2,
                dateFormat: is_string($settings['date_format'] ?? null) && $settings['date_format'] !== '' ? $settings['date_format'] : null,
                description: is_string($settings['description'] ?? null) && $settings['description'] !== '' ? $settings['description'] : null,
                unit: is_string($settings['unit'] ?? null) && $settings['unit'] !== '' ? $settings['unit'] : null,
                position: (int) ($row->position ?? 0),
                trustedRules: false,
            );
        }

        return $definitions;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function hydrateStorage(string $mode, string $target, array $settings): ?CustomFieldStorage
    {
        try {
            if ($mode === CustomFieldStorage::MODE_JSON) {
                $parts = explode('->', $target, 2);

                if (count($parts) !== 2) {
                    return null;
                }

                return CustomFieldStorage::json($parts[0], $parts[1]);
            }

            if ($mode === CustomFieldStorage::MODE_EAV && $target !== '') {
                $keyCol = is_string($settings['eav_key_column'] ?? null) && $settings['eav_key_column'] !== ''
                    ? $settings['eav_key_column']
                    : 'field_key';
                $valCol = is_string($settings['eav_value_column'] ?? null) && $settings['eav_value_column'] !== ''
                    ? $settings['eav_value_column']
                    : 'value';
                $rawFieldId = ScalarNormalizer::toNullableString($settings['eav_field_id'] ?? null);
                $fieldId = ($rawFieldId !== null && $rawFieldId !== '') ? $rawFieldId : null;

                return CustomFieldStorage::eav($target, $keyCol, $valCol, $fieldId);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    /**
     * @return array<mixed>
     */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function decodeJsonValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    private function shouldRequireTenantScope(): bool
    {
        return $this->requireTenantScope ?? true;
    }

    private function tableName(): string
    {
        return $this->table ?? ContainerConfig::string('tabula.custom_fields.table', 'tabula_custom_fields');
    }

    private function connectionName(): ?string
    {
        return $this->connection ?? ContainerConfig::nullableString('tabula.custom_fields.connection');
    }

    private function db(): ConnectionInterface
    {
        return Container::getInstance()->make('db')->connection($this->connectionName());
    }

    private static function laravelCacheKey(string $tableName, ?string $tenantScope): string
    {
        return "tabula:cf:{$tableName}:".($tenantScope ?? '__null__');
    }

    private static function resolveCacheRepository(?string $store = null): CacheRepository
    {
        return ContainerConfig::cacheStore($store, 'tabula.custom_fields.cache_store');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        $container = Container::getInstance();

        if ($container->bound('log')) {
            $container->make('log')->warning($message, $context);
        }
    }
}
