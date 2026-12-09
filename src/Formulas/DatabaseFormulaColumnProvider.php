<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Contracts\FormulaColumnProvider;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exceptions\FormulaSecurityException;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use WeakMap;

/**
 * Optional database-backed FormulaColumnProvider persisted in tabula_formula_columns with WeakMap request deduplication.
 */
final class DatabaseFormulaColumnProvider implements FormulaColumnProvider
{
    /** @var WeakMap<Request, array<string, list<FormulaColumnDefinition>>>|null */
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
     * @return list<FormulaColumnDefinition>
     */
    public function formulasFor(AbstractTable $table, Request $request): array
    {
        $tenantScope = $this->resolveTenantScope($request);

        if ($this->shouldRequireTenantScope() && $tenantScope === null) {
            return [];
        }

        $owner = $this->resolveOwner($request);
        $tableName = $table->name();
        $cacheKey = implode("\0", [
            $this->tableName(),
            $this->connectionName() ?? '',
            $tableName,
            $tenantScope ?? '__null__',
            $owner !== null ? "{$owner[0]}:{$owner[1]}" : 'guest',
        ]);

        self::$requestCache ??= new WeakMap;
        $bucket = self::$requestCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $allTenantRows = $this->loadTenantDefinitions($tableName, $tenantScope);
        $visible = [];

        foreach ($allTenantRows as $definition) {
            if ($definition->isShared) {
                $visible[] = $definition;

                continue;
            }

            if ($owner !== null && $definition->ownerType === $owner[0] && $definition->ownerId === $owner[1]) {
                $visible[] = $definition;
            }
        }

        $bucket = self::$requestCache[$request] ?? [];
        $bucket[$cacheKey] = $visible;
        self::$requestCache[$request] = $bucket;

        return $visible;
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

        $definitions = $this->formulasFor($table, $request);
        $parts = array_map(
            static fn (FormulaColumnDefinition $def): string => $def->fingerprint(),
            $definitions,
        );

        return hash('sha256', ($tenantScope ?? '__null__').'|'.implode('|', $parts));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function create(AbstractTable $table, Request $request, FormulaColumnDefinition $definition): FormulaColumnDefinition
    {
        $tenantScope = $this->resolveTenantScope($request);

        if ($this->shouldRequireTenantScope() && $tenantScope === null) {
            throw new FormulaSecurityException(
                'A tenant scope is required to persist formula columns.',
                diagnosticCode: 'tenant_scope_required',
            );
        }

        $owner = $this->resolveOwner($request);
        $tableName = $table->name();
        $id = ($definition->id !== null && $definition->id !== '') ? $definition->id : (string) Str::ulid();
        $now = now();
        $nowIso = $now->toIso8601String();
        $formatOptions = $this->encodeFormatOptions($definition);

        $this->db()->transaction(function () use ($id, $tableName, $tenantScope, $owner, $definition, $formatOptions, $now): void {
            $dupQuery = $this->db()->table($this->tableName())
                ->where('table_name', $tableName)
                ->where('key', $definition->key);
            $this->applyTenantScope($dupQuery, $tenantScope);

            if ($dupQuery->exists()) {
                throw ValidationException::withMessages([
                    'key' => ["Formula key [{$definition->key}] already exists on this table."],
                ]);
            }

            $this->db()->table($this->tableName())->insert([
                'id' => $id,
                'table_name' => $tableName,
                'tenant_scope' => $tenantScope,
                'owner_type' => $owner[0] ?? $definition->ownerType,
                'owner_id' => $owner[1] ?? $definition->ownerId,
                'is_shared' => $definition->isShared,
                'key' => $definition->key,
                'label' => $definition->label,
                'expression' => $definition->expression,
                'format' => $definition->format,
                'format_options' => $formatOptions,
                'sql_sortable' => $definition->sqlSortable,
                'position' => $definition->position,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        self::flushRequestCache($request);
        self::invalidate($tableName, $tenantScope, $this->cacheStore);

        return new FormulaColumnDefinition(
            id: $id,
            key: $definition->key,
            label: $definition->label,
            expression: $definition->expression,
            format: $definition->format,
            decimals: $definition->decimals,
            currency: $definition->currency,
            suffix: $definition->suffix,
            dateFormat: $definition->dateFormat,
            sqlSortable: $definition->sqlSortable,
            ownerType: $owner[0] ?? $definition->ownerType,
            ownerId: $owner[1] ?? $definition->ownerId,
            isShared: $definition->isShared,
            position: $definition->position,
            updatedAt: $nowIso,
            inCents: $definition->inCents,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function update(AbstractTable $table, Request $request, string $id, FormulaColumnDefinition $definition): FormulaColumnDefinition
    {
        $tenantScope = $this->resolveTenantScope($request);

        if ($this->shouldRequireTenantScope() && $tenantScope === null) {
            throw new FormulaSecurityException(
                'A tenant scope is required to update formula columns.',
                diagnosticCode: 'tenant_scope_required',
            );
        }

        $tableName = $table->name();
        $now = now();
        $nowIso = $now->toIso8601String();
        $formatOptions = $this->encodeFormatOptions($definition);

        $existingRow = $this->db()->transaction(function () use ($id, $tableName, $tenantScope, $definition, $formatOptions, $now): object {
            $find = $this->db()->table($this->tableName())
                ->where('table_name', $tableName)
                ->where('id', $id);
            $this->applyTenantScope($find, $tenantScope);

            $row = $find->first();

            if ($row === null) {
                throw new NotFoundHttpException("Formula column [{$id}] not found.");
            }

            $dup = $this->db()->table($this->tableName())
                ->where('table_name', $tableName)
                ->where('key', $definition->key)
                ->where('id', '!=', $id);
            $this->applyTenantScope($dup, $tenantScope);

            if ($dup->exists()) {
                throw ValidationException::withMessages([
                    'key' => ["Formula key [{$definition->key}] already exists on this table."],
                ]);
            }

            $update = $this->db()->table($this->tableName())
                ->where('table_name', $tableName)
                ->where('id', $id);
            $this->applyTenantScope($update, $tenantScope);

            $update->update([
                'label' => $definition->label,
                'expression' => $definition->expression,
                'format' => $definition->format,
                'format_options' => $formatOptions,
                'sql_sortable' => $definition->sqlSortable,
                'updated_at' => $now,
            ]);

            return $row;
        });

        self::flushRequestCache($request);
        self::invalidate($tableName, $tenantScope, $this->cacheStore);

        return new FormulaColumnDefinition(
            id: $id,
            key: (string) $existingRow->key,
            label: $definition->label,
            expression: $definition->expression,
            format: $definition->format,
            decimals: $definition->decimals,
            currency: $definition->currency,
            suffix: $definition->suffix,
            dateFormat: $definition->dateFormat,
            sqlSortable: $definition->sqlSortable,
            ownerType: $existingRow->owner_type !== null ? (string) $existingRow->owner_type : null,
            ownerId: $existingRow->owner_id !== null ? (string) $existingRow->owner_id : null,
            isShared: (bool) ($existingRow->is_shared ?? true),
            position: (int) ($existingRow->position ?? 0),
            updatedAt: $nowIso,
            inCents: $definition->inCents,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function delete(AbstractTable $table, Request $request, string $id): void
    {
        $tenantScope = $this->resolveTenantScope($request);

        if ($this->shouldRequireTenantScope() && $tenantScope === null) {
            throw new FormulaSecurityException(
                'A tenant scope is required to delete formula columns.',
                diagnosticCode: 'tenant_scope_required',
            );
        }

        $tableName = $table->name();
        $query = $this->db()->table($this->tableName())
            ->where('table_name', $tableName)
            ->where('id', $id);
        $this->applyTenantScope($query, $tenantScope);

        $deleted = $query->delete();

        if ($deleted === 0) {
            throw new NotFoundHttpException("Formula column [{$id}] not found.");
        }

        self::flushRequestCache($request);
        self::invalidate($tableName, $tenantScope, $this->cacheStore);
    }

    /**
     * @return list<FormulaColumnDefinition>
     */
    private function loadTenantDefinitions(string $tableName, ?string $tenantScope): array
    {
        $ttl = $this->cacheTtlSeconds ?? ContainerConfig::int('tabula.formulas.cache_ttl_seconds', 0, 0);
        $container = Container::getInstance();

        if ($ttl > 0 && $container->bound('cache')) {
            $repo = self::resolveCacheRepository($this->cacheStore ?? ContainerConfig::nullableString('tabula.formulas.cache_store'));
            $key = self::laravelCacheKey($tableName, $tenantScope);
            $cached = $repo->get($key);

            if (is_array($cached)) {
                return array_values(array_filter(
                    $cached,
                    static fn (mixed $item): bool => $item instanceof FormulaColumnDefinition,
                ));
            }

            $fresh = $this->queryActiveDefinitions($tableName, $tenantScope);
            $repo->put($key, $fresh, now()->addSeconds($ttl));

            return $fresh;
        }

        return $this->queryActiveDefinitions($tableName, $tenantScope);
    }

    /**
     * @return list<FormulaColumnDefinition>
     */
    private function queryActiveDefinitions(string $tableName, ?string $tenantScope): array
    {
        $query = $this->db()->table($this->tableName())
            ->where('table_name', $tableName)
            ->where('is_active', true);
        $this->applyTenantScope($query, $tenantScope);

        $rows = $query->orderBy('position')->orderBy('key')->get();
        $definitions = [];

        foreach ($rows as $row) {
            $options = $this->decodeJson($row->format_options ?? null);
            $updatedAt = $row->updated_at ?? null;

            $definitions[] = new FormulaColumnDefinition(
                id: (string) $row->id,
                key: (string) $row->key,
                label: (string) $row->label,
                expression: (string) $row->expression,
                format: is_string($row->format ?? null) ? $row->format : 'number',
                decimals: isset($options['decimals']) && is_numeric($options['decimals']) ? (int) $options['decimals'] : null,
                currency: is_string($options['currency'] ?? null) && $options['currency'] !== '' ? $options['currency'] : null,
                suffix: is_string($options['suffix'] ?? null) && $options['suffix'] !== '' ? $options['suffix'] : null,
                dateFormat: is_string($options['date_format'] ?? null) && $options['date_format'] !== '' ? $options['date_format'] : null,
                sqlSortable: (bool) ($row->sql_sortable ?? false),
                ownerType: $row->owner_type !== null ? (string) $row->owner_type : null,
                ownerId: $row->owner_id !== null ? (string) $row->owner_id : null,
                isShared: (bool) ($row->is_shared ?? true),
                position: (int) ($row->position ?? 0),
                updatedAt: $updatedAt instanceof DateTimeInterface
                    ? $updatedAt->format(DateTimeInterface::ATOM)
                    : (is_string($updatedAt) ? $updatedAt : null),
                inCents: (bool) ($options['in_cents'] ?? false),
            );
        }

        return $definitions;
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
     * @return array{0: string, 1: string}|null
     */
    private function resolveOwner(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $identifier = $user->getAuthIdentifier();

        if (! is_scalar($identifier) || (string) $identifier === '') {
            return null;
        }

        return [$ownerType, (string) $identifier];
    }

    private function encodeFormatOptions(FormulaColumnDefinition $definition): ?string
    {
        $payload = [];

        if ($definition->decimals !== null) {
            $payload['decimals'] = $definition->decimals;
        }

        if ($definition->currency !== null && $definition->currency !== '') {
            $payload['currency'] = $definition->currency;
        }

        if ($definition->suffix !== null && $definition->suffix !== '') {
            $payload['suffix'] = $definition->suffix;
        }

        if ($definition->dateFormat !== null && $definition->dateFormat !== '') {
            $payload['date_format'] = $definition->dateFormat;
        }

        if ($definition->inCents) {
            $payload['in_cents'] = true;
        }

        return $payload !== [] ? json_encode($payload, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @return array<string, mixed>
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

    private function shouldRequireTenantScope(): bool
    {
        return $this->requireTenantScope ?? true;
    }

    private function tableName(): string
    {
        return $this->table ?? ContainerConfig::string('tabula.formulas.table', 'tabula_formula_columns');
    }

    private function connectionName(): ?string
    {
        return $this->connection ?? ContainerConfig::nullableString('tabula.formulas.connection');
    }

    private function db(): ConnectionInterface
    {
        return Container::getInstance()->make('db')->connection($this->connectionName());
    }

    private static function laravelCacheKey(string $tableName, ?string $tenantScope): string
    {
        return "tabula:formulas:{$tableName}:".($tenantScope ?? '__null__');
    }

    private static function resolveCacheRepository(?string $store = null): CacheRepository
    {
        return ContainerConfig::cacheStore($store, 'tabula.formulas.cache_store');
    }
}
