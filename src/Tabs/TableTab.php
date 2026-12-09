<?php

declare(strict_types=1);

namespace Tabula\Tabs;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;

/**
 * Declarative quick-filter tab with optional single-query grouped count matching and tab-bound state defaults.
 */
class TableTab
{
    protected string $label;

    protected bool $isDefault = false;

    protected ?string $matchColumn = null;

    protected mixed $matchValue = null;

    protected bool $hasMatchValue = false;

    protected ?Closure $queryCallback = null;

    protected string $badgeTone = 'neutral';

    protected ?bool $withCounts = null;

    protected ?int $cacheCountsSeconds = null;

    protected bool $resetsFilters = false;

    /** @var list<string>|null */
    protected ?array $columns = null;

    /** @var list<array{column: string, direction: 'asc'|'desc'}>|null */
    protected ?array $sort = null;

    protected ?string $viewMode = null;

    protected bool|Closure $authorize = true;

    final protected function __construct(
        protected readonly string $key,
        ?string $label = null,
    ) {
        $this->label = $label ?? Str::headline($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public static function pendingMyApproval(
        ApprovalChain $chain,
        string $key = 'pending_my_approval',
        ?string $label = null,
    ): static {
        return self::make($key, $label ?? trans('tabula::tabula.approvals.pending_my_approval'))
            ->badgeTone('warning')
            ->withCounts(true)
            ->query(static function (Builder $query, TableQueryContext $context) use ($chain): void {
                ApprovalEngine::resolveInstance()->applyPendingMyApprovalFilter($query, $chain, $context->request);
            });
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function default(bool $default = true): static
    {
        $this->isDefault = $default;

        return $this;
    }

    public function matchesValue(string $column, mixed $value): static
    {
        $this->matchColumn = $column;
        $this->matchValue = ScalarNormalizer::enumValue($value);
        $this->hasMatchValue = true;

        return $this;
    }

    public function query(Closure $callback): static
    {
        $this->queryCallback = $callback;

        return $this;
    }

    public function badgeTone(string $tone): static
    {
        $this->badgeTone = $tone;

        return $this;
    }

    public function withCounts(bool $enabled = true): static
    {
        $this->withCounts = $enabled;

        return $this;
    }

    public function cacheCountsSeconds(?int $seconds): static
    {
        $this->cacheCountsSeconds = $seconds !== null ? max(0, $seconds) : null;

        return $this;
    }

    public function resetsFilters(bool $resets = true): static
    {
        $this->resetsFilters = $resets;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_values(array_map('strval', $columns));

        return $this;
    }

    public function sort(string $column, string $direction = 'asc'): static
    {
        $normalizedDir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $this->sort = [[
            'column' => $column,
            'direction' => $normalizedDir,
        ]];

        return $this;
    }

    public function viewMode(?string $mode): static
    {
        $this->viewMode = $mode;

        return $this;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function hasMatchesValue(): bool
    {
        return $this->hasMatchValue && $this->queryCallback === null;
    }

    public function getMatchColumn(): ?string
    {
        return $this->matchColumn;
    }

    public function getMatchValue(): mixed
    {
        return $this->matchValue;
    }

    public function getQueryCallback(): ?Closure
    {
        return $this->queryCallback;
    }

    public function getBadgeTone(): string
    {
        return $this->badgeTone;
    }

    public function getWithCounts(): ?bool
    {
        return $this->withCounts;
    }

    public function shouldIncludeInGroupedCounts(): bool
    {
        return $this->hasMatchesValue() && $this->withCounts !== false;
    }

    public function shouldComputeIndividualCount(): bool
    {
        return ! $this->hasMatchesValue() && $this->withCounts === true;
    }

    public function getCacheCountsSeconds(): ?int
    {
        return $this->cacheCountsSeconds;
    }

    public function shouldResetFilters(): bool
    {
        return $this->resetsFilters;
    }

    /**
     * @return list<string>|null
     */
    public function getColumns(): ?array
    {
        return $this->columns;
    }

    /**
     * @return list<array{column: string, direction: 'asc'|'desc'}>|null
     */
    public function getSort(): ?array
    {
        return $this->sort;
    }

    public function getViewMode(): ?string
    {
        return $this->viewMode;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function apply(Builder $query, TableQueryContext $context): void
    {
        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $context);

            return;
        }

        if (! $this->hasMatchValue || $this->matchColumn === null) {
            return;
        }

        if (JsonPathSql::isJsonPath($this->matchColumn)) {
            $expr = JsonPathSql::expression($query, $this->matchColumn);

            if ($this->matchValue === null) {
                $query->whereNull($expr);
            } else {
                $query->where($expr, '=', $this->matchValue);
            }

            return;
        }

        if (str_contains($this->matchColumn, '.')) {
            $pos = (int) strrpos($this->matchColumn, '.');
            $relation = substr($this->matchColumn, 0, $pos);
            $field = substr($this->matchColumn, $pos + 1);

            $query->whereHas($relation, function (Builder $relQuery) use ($field): void {
                $qualified = $relQuery->getModel()->qualifyColumn($field);

                if ($this->matchValue === null) {
                    $relQuery->whereNull($qualified);
                } else {
                    $relQuery->where($qualified, $this->matchValue);
                }
            });

            return;
        }

        $qualified = $query->getModel()->qualifyColumn($this->matchColumn);

        if ($this->matchValue === null) {
            $query->whereNull($qualified);
        } else {
            $query->where($qualified, $this->matchValue);
        }
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     badge_tone: string,
     *     defaults: array<string, mixed>|null,
     * }
     */
    public function toSchema(): array
    {
        $defaults = [];

        if ($this->columns !== null) {
            $defaults['columns'] = $this->columns;
        }

        if ($this->sort !== null) {
            $defaults['sort'] = $this->sort;
        }

        if ($this->viewMode !== null) {
            $defaults['view_mode'] = $this->viewMode;
        }

        if ($this->resetsFilters) {
            $defaults['resets_filters'] = true;
        }

        return [
            'key' => $this->key,
            'label' => $this->label,
            'badge_tone' => $this->badgeTone,
            'defaults' => $defaults === [] ? null : $defaults,
        ];
    }
}
