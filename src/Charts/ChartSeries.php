<?php

declare(strict_types=1);

namespace Tabula\Charts;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use UnitEnum;

/**
 * Declarative chart strip series specification for reactive Bar, Line, Area, and Donut charts.
 */
class ChartSeries
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected ChartType $type = ChartType::Bar;

    protected ?string $groupColumn = null;

    protected ?string $jsonPath = null;

    protected ?DateBucket $dateBucket = null;

    /** @var class-string<UnitEnum>|null */
    protected ?string $enumClass = null;

    protected Aggregate $aggregate = Aggregate::Count;

    protected ?string $aggregateColumn = null;

    protected ?string $moneyCurrency = null;

    protected ?int $maxBuckets = null;

    protected ?Closure $labelResolver = null;

    protected bool|Closure $authorize = true;

    protected bool $crossFilterable = false;

    protected ?string $filterKey = null;

    protected ?Closure $filterTransform = null;

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public function type(ChartType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function groupBy(string $column): static
    {
        $this->groupColumn = $column;
        $this->dateBucket = null;
        $this->enumClass = null;

        return $this;
    }

    public function groupByDate(string $column, DateBucket $bucket = DateBucket::Day): static
    {
        $this->groupColumn = $column;
        $this->dateBucket = $bucket;
        $this->enumClass = null;

        return $this;
    }

    /**
     * @param  class-string<UnitEnum>  $enumClass
     */
    public function groupByEnum(string $column, string $enumClass): static
    {
        $this->groupColumn = $column;
        $this->enumClass = $enumClass;
        $this->dateBucket = null;

        return $this;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->groupColumn = $normalized;

        return $this;
    }

    public function aggregate(Aggregate $aggregate, ?string $column = null): static
    {
        $this->aggregate = $aggregate;
        $this->aggregateColumn = $column;

        return $this;
    }

    public function formatAsMoney(string $currency = 'USD'): static
    {
        $this->moneyCurrency = strtoupper(trim($currency));

        return $this;
    }

    public function maxBuckets(?int $max): static
    {
        $this->maxBuckets = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function labelResolver(Closure $resolver): static
    {
        $this->labelResolver = $resolver;

        return $this;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    public function crossFilterable(bool $enabled = true): static
    {
        $this->crossFilterable = $enabled;

        return $this;
    }

    public function filterBy(?string $filterKey, ?Closure $transform = null): static
    {
        $normalized = $filterKey !== null && $filterKey !== '' ? $filterKey : null;
        $this->filterKey = $normalized;
        $this->filterTransform = $normalized !== null ? $transform : null;
        $this->crossFilterable = $normalized !== null;

        return $this;
    }

    public function isCrossFilterable(): bool
    {
        return $this->crossFilterable;
    }

    public function getFilterKey(): ?string
    {
        return $this->filterKey;
    }

    public function getFilterTransform(): ?Closure
    {
        return $this->filterTransform;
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

    public function getType(): ChartType
    {
        return $this->type;
    }

    public function getGroupColumn(): ?string
    {
        return $this->groupColumn;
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

    public function getAggregate(): Aggregate
    {
        return $this->aggregate;
    }

    public function getAggregateColumn(): ?string
    {
        return $this->aggregateColumn;
    }

    public function getMoneyCurrency(): ?string
    {
        return $this->moneyCurrency;
    }

    public function getMaxBuckets(): ?int
    {
        return $this->maxBuckets;
    }

    public static function normalizeBucketKey(mixed $rawKey): string
    {
        $rawKey = ScalarNormalizer::enumValue($rawKey);

        if ($rawKey === null) {
            return '';
        }

        if (is_bool($rawKey)) {
            return $rawKey ? '1' : '0';
        }

        return (string) $rawKey;
    }

    /**
     * @return array{label: string, tone: string|null}
     */
    public function resolveBucketPresentation(mixed $rawKey): array
    {
        $rawKey = ScalarNormalizer::enumValue($rawKey);

        $strKey = self::normalizeBucketKey($rawKey);
        $tone = null;

        if ($this->enumClass !== null && enum_exists($this->enumClass)) {
            foreach ($this->enumClass::cases() as $case) {
                $caseVal = ScalarNormalizer::toString($case);

                if ($caseVal === $strKey) {
                    $label = method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name);

                    if (method_exists($case, 'tone')) {
                        $rawTone = $case->tone();
                        $tone = $rawTone instanceof BackedEnum ? ScalarNormalizer::toString($rawTone) : (is_string($rawTone) ? $rawTone : null);
                    }

                    if ($this->labelResolver !== null) {
                        $label = (string) ($this->labelResolver)($rawKey);
                    }

                    return ['label' => $label, 'tone' => $tone];
                }
            }
        }

        if ($this->labelResolver !== null) {
            return ['label' => (string) ($this->labelResolver)($rawKey), 'tone' => null];
        }

        if ($rawKey === null || $strKey === '') {
            return ['label' => 'Unassigned', 'tone' => null];
        }

        $label = $this->dateBucket !== null
            ? $this->dateBucket->formatLabel($strKey)
            : Str::headline($strKey);

        return ['label' => $label !== '' ? $label : $strKey, 'tone' => null];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildMeta(): array
    {
        $meta = [
            'aggregate' => $this->aggregate->value,
            'aggregate_column' => $this->aggregateColumn,
            'group_by' => $this->groupColumn,
            'bucket' => $this->dateBucket?->value,
        ];

        if ($this->moneyCurrency !== null) {
            $meta['format'] = 'money';
            $meta['currency'] = $this->moneyCurrency;
            $meta['exponent'] = Iso4217::exponent($this->moneyCurrency);
        }

        return $meta;
    }
}
