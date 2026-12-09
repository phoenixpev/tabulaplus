<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\Contracts\FormulaColumnProvider;

/**
 * Fluent configuration for tenant/user-managed formula columns, permissions, SQL compilation, and column allowlisting.
 */
final class FormulaColumnsConfig
{
    /** @var class-string<FormulaColumnProvider>|FormulaColumnProvider|null */
    private string|FormulaColumnProvider|null $provider = null;

    private Closure|bool $authorizeManage = false;

    private bool $allowSqlCompilation = false;

    /** @var list<string>|null */
    private ?array $allowedReferenceColumns = null;

    /** @var list<string> */
    private array $excludedColumns = [];

    private ?int $maxColumns = null;

    private string $keyPrefix = 'formula_';

    private ?Closure $tenantResolver = null;

    private bool $requireTenantScope = true;

    private bool $explicitRequireTenantScope = false;

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  class-string<FormulaColumnProvider>|FormulaColumnProvider|null  $provider
     */
    public function provider(string|FormulaColumnProvider|null $provider): self
    {
        $this->provider = $provider;

        return $this;
    }

    /**
     * @return class-string<FormulaColumnProvider>|FormulaColumnProvider|null
     */
    public function getProvider(): string|FormulaColumnProvider|null
    {
        return $this->provider;
    }

    public function authorizeManage(Closure|bool $authorize = true): self
    {
        $this->authorizeManage = $authorize;

        return $this;
    }

    public function canManage(Request $request): bool
    {
        if ($this->authorizeManage instanceof Closure) {
            return (bool) ($this->authorizeManage)($request);
        }

        return $this->authorizeManage;
    }

    public function allowSqlCompilation(bool $enabled = true): self
    {
        $this->allowSqlCompilation = $enabled;

        return $this;
    }

    public function allowsSqlCompilation(): bool
    {
        return $this->allowSqlCompilation;
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function allowReferenceColumns(?array $columns): self
    {
        $this->allowedReferenceColumns = $columns === null
            ? null
            : array_values(array_map('strval', $columns));

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getAllowedReferenceColumns(): ?array
    {
        return $this->allowedReferenceColumns;
    }

    /**
     * @param  list<string>  $columns
     */
    public function excludeColumns(array $columns): self
    {
        $this->excludedColumns = array_values(array_map('strval', $columns));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExcludedColumns(): array
    {
        return $this->excludedColumns;
    }

    public function maxColumns(?int $max): self
    {
        $this->maxColumns = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function getMaxColumns(): int
    {
        $globalMax = self::configInt('tabula.formulas.max_columns_per_table', 10);

        if ($this->maxColumns === null) {
            return max(1, $globalMax);
        }

        return min($this->maxColumns, max(1, $globalMax));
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
