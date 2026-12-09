<?php

declare(strict_types=1);

namespace Tabula\CustomFields;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\Contracts\CustomFieldProvider;

/**
 * Fluent configuration for tenant custom fields, storage allowlists, editing permissions, and integrations.
 */
final class CustomFieldsConfig
{
    /** @var class-string<CustomFieldProvider>|CustomFieldProvider|null */
    private string|CustomFieldProvider|null $provider = null;

    private string $keyPrefix = '';

    /** @var list<string> */
    private array $allowedJsonColumns = [];

    /** @var list<string> */
    private array $allowedEavRelations = [];

    private Closure|bool|null $authorizeEdit = null;

    private bool $includeInSearch = true;

    private bool $includeInImports = true;

    private bool $includeInExports = true;

    private ?string $columnGroupLabel = null;

    private ?string $columnGroupKey = null;

    private ?int $maxFields = null;

    private ?Closure $tenantResolver = null;

    private bool $requireTenantScope = true;

    private bool $explicitRequireTenantScope = false;

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  class-string<CustomFieldProvider>|CustomFieldProvider|null  $provider
     */
    public function provider(string|CustomFieldProvider|null $provider): self
    {
        $this->provider = $provider;

        return $this;
    }

    /**
     * @return class-string<CustomFieldProvider>|CustomFieldProvider|null
     */
    public function getProvider(): string|CustomFieldProvider|null
    {
        return $this->provider;
    }

    public function keyPrefix(string $prefix): self
    {
        $this->keyPrefix = $prefix;

        return $this;
    }

    public function getKeyPrefix(): string
    {
        return $this->keyPrefix;
    }

    /**
     * @param  list<string>  $columns
     */
    public function allowedJsonColumns(array $columns): self
    {
        $this->allowedJsonColumns = array_values(array_unique(array_filter(
            array_map('strval', $columns),
            static fn (string $c): bool => $c !== '',
        )));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAllowedJsonColumns(): array
    {
        return $this->allowedJsonColumns;
    }

    /**
     * @param  list<string>  $relations
     */
    public function allowedEavRelations(array $relations): self
    {
        $this->allowedEavRelations = array_values(array_unique(array_filter(
            array_map('strval', $relations),
            static fn (string $r): bool => $r !== '',
        )));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAllowedEavRelations(): array
    {
        return $this->allowedEavRelations;
    }

    public function authorizeEdit(Closure|bool $authorize = true): self
    {
        $this->authorizeEdit = $authorize;

        return $this;
    }

    public function hasExplicitAuthorizeEdit(): bool
    {
        return $this->authorizeEdit !== null;
    }

    public function canEdit(Request $request, mixed $row, CustomFieldDefinition $field): bool
    {
        if ($this->authorizeEdit === null) {
            return true;
        }

        if ($this->authorizeEdit instanceof Closure) {
            return (bool) ($this->authorizeEdit)($request, $row, $field);
        }

        return $this->authorizeEdit;
    }

    public function includeInSearch(bool $enabled = true): self
    {
        $this->includeInSearch = $enabled;

        return $this;
    }

    public function shouldIncludeInSearch(): bool
    {
        return $this->includeInSearch;
    }

    public function includeInImports(bool $enabled = true): self
    {
        $this->includeInImports = $enabled;

        return $this;
    }

    public function shouldIncludeInImports(): bool
    {
        return $this->includeInImports;
    }

    public function includeInExports(bool $enabled = true): self
    {
        $this->includeInExports = $enabled;

        return $this;
    }

    public function shouldIncludeInExports(): bool
    {
        return $this->includeInExports;
    }

    public function columnGroup(?string $label, ?string $key = null): self
    {
        $trimmed = $label !== null ? trim($label) : null;
        $this->columnGroupLabel = $trimmed !== '' ? $trimmed : null;
        $this->columnGroupKey = $key !== null && trim($key) !== '' ? trim($key) : null;

        return $this;
    }

    public function getColumnGroupLabel(): ?string
    {
        return $this->columnGroupLabel;
    }

    public function getColumnGroupKey(): ?string
    {
        return $this->columnGroupKey;
    }

    public function maxFields(?int $max): self
    {
        $this->maxFields = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function getMaxFields(): int
    {
        $globalMax = self::configInt('tabula.custom_fields.max_fields_per_table', 50);

        if ($this->maxFields === null) {
            return max(1, $globalMax);
        }

        return min($this->maxFields, max(1, $globalMax));
    }

    public function tenantResolver(?Closure $resolver): self
    {
        $this->tenantResolver = $resolver;

        return $this;
    }

    public function getTenantResolver(): ?Closure
    {
        return $this->tenantResolver;
    }

    public function requireTenantScope(bool $required = true): self
    {
        $this->requireTenantScope = $required;
        $this->explicitRequireTenantScope = true;

        return $this;
    }

    public function requiresTenantScope(): bool
    {
        return $this->requireTenantScope;
    }

    public function hasExplicitRequireTenantScope(): bool
    {
        return $this->explicitRequireTenantScope;
    }

    private static function configInt(string $key, int $default): int
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return $default;
        }

        $val = $container->make('config')->get($key);

        return is_numeric($val) ? (int) $val : $default;
    }
}
