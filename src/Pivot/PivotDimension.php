<?php

declare(strict_types=1);

namespace Tabula\Pivot;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Tabula\Enums\DateBucket;
use Tabula\Grouping\RowGroup;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use UnitEnum;

/**
 * Declarative row or column dimension specification for PivotView cross-tab matrices.
 */
class PivotDimension
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected string $column;

    protected ?string $jsonPath = null;

    protected ?DateBucket $dateBucket = null;

    /** @var class-string<UnitEnum>|null */
    protected ?string $enumClass = null;

    protected ?Closure $labelResolver = null;

    protected string $direction = 'asc';

    protected ?string $filterKey = null;

    protected bool|Closure $authorize = true;

    final protected function __construct(string $key, ?string $label = null, ?string $column = null)
    {
        self::assertValidKey($key);

        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
        $this->column = $column ?? $key;
    }

    public static function make(string $key, ?string $label = null, ?string $column = null): static
    {
        return new static($key, $label, $column);
    }

    public static function date(
        string $column,
        ?string $label = null,
        DateBucket $bucket = DateBucket::Month,
        ?string $key = null,
    ): static {
        $instance = new static($key ?? $column, $label ?? Str::headline($column), $column);
        $instance->dateBucket = $bucket;

        return $instance;
    }

    public static function fromRowGroup(RowGroup $group): static
    {
        $instance = new static($group->getKey(), $group->getLabel(), $group->getColumn());
        $jsonPath = $group->getJsonPath();

        if ($jsonPath !== null) {
            $instance->jsonPath($jsonPath);
        }

        $instance->dateBucket = $group->getDateBucket();
        $instance->enumClass = $group->getEnumClass();
        $instance->direction = $group->getDirection();
        $instance->labelResolver = static fn (mixed $rawKey): string => $group->formatGroupLabel($rawKey);
        $instance->authorize = static fn (Request $request): bool => $group->isAuthorized($request);

        return $instance;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->column = $normalized;

        return $this;
    }

    /**
     * @param  class-string<UnitEnum>  $enumClass
     */
    public function enum(string $enumClass): static
    {
        $this->enumClass = $enumClass;

        return $this;
    }

    public function labelResolver(Closure $fn): static
    {
        $this->labelResolver = $fn;

        return $this;
    }

    public function direction(string $dir = 'asc'): static
    {
        $this->direction = strtolower($dir) === 'desc' ? 'desc' : 'asc';

        return $this;
    }

    public function filterKey(?string $filterKey): static
    {
        $this->filterKey = $filterKey !== null && $filterKey !== '' ? $filterKey : null;

        return $this;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getJsonPath(): ?string
    {
        return $this->jsonPath;
    }

    public function getDateBucket(): ?DateBucket
    {
        return $this->dateBucket;
    }

    /**
     * @return class-string<UnitEnum>|null
     */
    public function getEnumClass(): ?string
    {
        return $this->enumClass;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    public function getFilterKey(): ?string
    {
        return $this->filterKey;
    }

    public function getLabelResolver(): ?Closure
    {
        return $this->labelResolver;
    }

    public function formatValueLabel(mixed $rawKey): string
    {
        $rawKey = ScalarNormalizer::enumValue($rawKey);

        if ($this->labelResolver !== null) {
            return (string) ($this->labelResolver)($rawKey);
        }

        if ($rawKey === null || $rawKey === '') {
            return 'Unassigned';
        }

        $strKey = (string) $rawKey;

        if ($this->dateBucket !== null) {
            return $this->dateBucket->formatLabel($strKey);
        }

        if ($this->enumClass !== null && enum_exists($this->enumClass)) {
            foreach ($this->enumClass::cases() as $case) {
                if (ScalarNormalizer::toString($case) === $strKey) {
                    return method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name);
                }
            }
        }

        return Str::headline($strKey);
    }

    /**
     * @param  list<'row'|'col'>  $axes
     * @param  array{filter_key: string, filter_type: string, date_bucket?: string}|null  $drillThrough
     * @return array{
     *     key: string,
     *     label: string,
     *     axes: list<'row'|'col'>,
     *     date_bucket: string|null,
     *     drill_through: array{filter_key: string, filter_type: string, date_bucket?: string}|null,
     * }
     */
    public function toSchema(array $axes, ?array $drillThrough = null): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'axes' => array_values($axes),
            'date_bucket' => $this->dateBucket?->value,
            'drill_through' => $drillThrough,
        ];
    }

    private static function assertValidKey(string $key): void
    {
        if ($key === '' || str_contains($key, ',')) {
            throw new InvalidArgumentException("PivotDimension key [{$key}] must be non-empty and cannot contain commas.");
        }
    }
}
