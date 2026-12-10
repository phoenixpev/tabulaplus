<?php

declare(strict_types=1);

namespace Tabula\Comparison;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\DatePreset;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Query\TableQueryContext;
use Tabula\Support\ContainerConfig;

/**
 * Declarative per-table configuration for the opt-in Period-over-Period Comparison Overlay.
 */
class PeriodComparisonConfig
{
    protected ?string $dateColumn = null;

    protected ?string $dateFilterKey = null;

    /** @var list<ComparisonMode> */
    protected array $allowedModes = [
        ComparisonMode::PreviousPeriod,
        ComparisonMode::MonthOverMonth,
        ComparisonMode::QuarterOverQuarter,
        ComparisonMode::YearOverYear,
        ComparisonMode::Custom,
    ];

    protected ComparisonMode $defaultMode = ComparisonMode::Off;

    protected ?DatePreset $defaultWindow = null;

    protected ComparisonPolarity $defaultPolarity = ComparisonPolarity::HigherIsBetter;

    protected ComparisonFormat $defaultFormat = ComparisonFormat::DeltaAndPercent;

    protected ZeroBaselineBehavior $zeroBaselineBehavior = ZeroBaselineBehavior::Na;

    protected float $infinityCapPercent;

    protected bool $compareSummaries = true;

    protected bool $compareGroups = true;

    protected int $sparklineBuckets = 0;

    protected ?int $customOffsetDays = null;

    protected int $maxWindowDays;

    protected ?string $rowKeyColumn = null;

    protected ?Closure $rowKeyResolver = null;

    protected ?Closure $rowAggregateQuery = null;

    protected bool $allowInEmbeds = false;

    protected bool|Closure $authorize = true;

    final protected function __construct()
    {
        $hardMax = ContainerConfig::int('tabula.period_comparison.hard_max_window_days', 1096, 1);
        $configuredMax = ContainerConfig::int('tabula.period_comparison.max_window_days', 366, 1);

        $this->maxWindowDays = min($hardMax, max(1, $configuredMax));
        $rawCap = ContainerConfig::get('tabula.period_comparison.default_infinity_cap_percent', 999.9);
        $this->infinityCapPercent = max(1.0, is_numeric($rawCap) ? abs((float) $rawCap) : 999.9);
    }

    public static function make(): static
    {
        return new static;
    }

    public function dateColumn(?string $column): static
    {
        $trimmed = $column !== null ? trim($column) : null;
        $this->dateColumn = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function dateFilterKey(?string $filterKey): static
    {
        $trimmed = $filterKey !== null ? trim($filterKey) : null;
        $this->dateFilterKey = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    /**
     * @param  list<ComparisonMode|string>  $modes
     */
    public function allowedModes(array $modes): static
    {
        $resolved = [];
        $seen = [];

        foreach ($modes as $mode) {
            $enum = $mode instanceof ComparisonMode
                ? $mode
                : ComparisonMode::tryFrom(strtolower(trim((string) $mode)));

            if ($enum === null) {
                throw new InvalidArgumentException(sprintf('Invalid comparison mode [%s].', (string) $mode));
            }

            if ($enum === ComparisonMode::Off || isset($seen[$enum->value])) {
                continue;
            }

            $seen[$enum->value] = true;
            $resolved[] = $enum;
        }

        $this->allowedModes = $resolved;

        return $this;
    }

    public function defaultMode(ComparisonMode|string $mode): static
    {
        if (is_string($mode)) {
            $parsed = ComparisonMode::tryFrom(strtolower(trim($mode)));

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid default comparison mode [{$mode}].");
            }

            $this->defaultMode = $parsed;
        } else {
            $this->defaultMode = $mode;
        }

        return $this;
    }

    public function defaultWindow(?DatePreset $preset): static
    {
        $this->defaultWindow = $preset;

        return $this;
    }

    public function defaultPolarity(ComparisonPolarity|string $polarity): static
    {
        if (is_string($polarity)) {
            $parsed = ComparisonPolarity::tryFrom(strtolower(trim($polarity)));

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid comparison polarity [{$polarity}].");
            }

            $this->defaultPolarity = $parsed;
        } else {
            $this->defaultPolarity = $polarity;
        }

        return $this;
    }

    public function defaultFormat(ComparisonFormat|string $format): static
    {
        if (is_string($format)) {
            $parsed = ComparisonFormat::tryFrom(strtolower(trim($format)));

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid comparison format [{$format}].");
            }

            $this->defaultFormat = $parsed;
        } else {
            $this->defaultFormat = $format;
        }

        return $this;
    }

    public function zeroBaselineBehavior(ZeroBaselineBehavior|string $behavior, float $infinityCapPercent = 999.9): static
    {
        if (is_string($behavior)) {
            $parsed = ZeroBaselineBehavior::tryFrom(strtolower(trim($behavior)));

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid zero-baseline behavior [{$behavior}].");
            }

            $this->zeroBaselineBehavior = $parsed;
        } else {
            $this->zeroBaselineBehavior = $behavior;
        }

        $this->infinityCapPercent = max(1.0, abs($infinityCapPercent));

        return $this;
    }

    public function compareSummaries(bool $enabled = true): static
    {
        $this->compareSummaries = $enabled;

        return $this;
    }

    public function compareGroups(bool $enabled = true): static
    {
        $this->compareGroups = $enabled;

        return $this;
    }

    public function sparklineBuckets(int $buckets): static
    {
        if ($buckets <= 0) {
            $this->sparklineBuckets = 0;

            return $this;
        }

        $hardMax = min(14, ContainerConfig::int('tabula.period_comparison.max_sparkline_buckets', 14, 4));
        $this->sparklineBuckets = max(4, min($hardMax, $buckets));

        return $this;
    }

    public function customOffsetDays(?int $days): static
    {
        if ($days !== null && $days < 1) {
            throw new InvalidArgumentException('customOffsetDays must be at least 1 calendar day when provided.');
        }

        $this->customOffsetDays = $days;

        return $this;
    }

    public function maxWindowDays(int $days): static
    {
        $hardMax = ContainerConfig::int('tabula.period_comparison.hard_max_window_days', 1096, 1);
        $this->maxWindowDays = max(1, min($hardMax, $days));

        return $this;
    }

    /**
     * Opt entity-level tables into per-row prior-period metric matching via a single bounded WHERE IN batch.
     *
     * @param  (Closure(mixed): (int|string|null))|null  $rowKeyResolver
     * @param  (Closure(object, list<int|string>, TableQueryContext): array<string, array<string, int|float|null>>)|null  $aggregateQuery
     */
    public function rowKeyMatcher(
        string $column,
        ?Closure $rowKeyResolver = null,
        ?Closure $aggregateQuery = null,
    ): static {
        $trimmed = trim($column);

        if ($trimmed === '') {
            throw new InvalidArgumentException('rowKeyMatcher column must not be empty.');
        }

        $this->rowKeyColumn = $trimmed;
        $this->rowKeyResolver = $rowKeyResolver;
        $this->rowAggregateQuery = $aggregateQuery;

        return $this;
    }

    public function allowInEmbeds(bool $allow = false): static
    {
        $this->allowInEmbeds = $allow;

        return $this;
    }

    /**
     * @param  bool|Closure(Request): bool  $callback
     */
    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if ($this->authorize instanceof Closure) {
            return (bool) ($this->authorize)($request);
        }

        return $this->authorize;
    }

    public function getDateColumn(): ?string
    {
        return $this->dateColumn;
    }

    public function getDateFilterKey(): ?string
    {
        return $this->dateFilterKey;
    }

    /**
     * @return list<ComparisonMode>
     */
    public function getAllowedModes(): array
    {
        return $this->allowedModes;
    }

    /**
     * @return list<string>
     */
    public function getAllowedModeValues(): array
    {
        return array_map(
            static fn (ComparisonMode $mode): string => $mode->value,
            $this->allowedModes,
        );
    }

    public function allowsMode(ComparisonMode|string $mode): bool
    {
        $value = $mode instanceof ComparisonMode ? $mode->value : strtolower(trim($mode));

        if ($value === ComparisonMode::Off->value) {
            return true;
        }

        return in_array($value, $this->getAllowedModeValues(), true);
    }

    public function getDefaultMode(): ComparisonMode
    {
        return $this->defaultMode;
    }

    public function getDefaultWindow(): ?DatePreset
    {
        return $this->defaultWindow;
    }

    public function getDefaultPolarity(): ComparisonPolarity
    {
        return $this->defaultPolarity;
    }

    public function getDefaultFormat(): ComparisonFormat
    {
        return $this->defaultFormat;
    }

    public function getZeroBaselineBehavior(): ZeroBaselineBehavior
    {
        return $this->zeroBaselineBehavior;
    }

    public function getInfinityCapPercent(): float
    {
        return $this->infinityCapPercent;
    }

    public function shouldCompareSummaries(): bool
    {
        return $this->compareSummaries;
    }

    public function shouldCompareGroups(): bool
    {
        return $this->compareGroups;
    }

    public function getSparklineBuckets(): int
    {
        return $this->sparklineBuckets;
    }

    public function getCustomOffsetDays(): ?int
    {
        return $this->customOffsetDays;
    }

    public function getMaxWindowDays(): int
    {
        return $this->maxWindowDays;
    }

    public function hasRowKeyMatcher(): bool
    {
        return $this->rowKeyColumn !== null && $this->rowKeyColumn !== '';
    }

    public function getRowKeyColumn(): ?string
    {
        return $this->rowKeyColumn;
    }

    public function getRowKeyResolver(): ?Closure
    {
        return $this->rowKeyResolver;
    }

    public function getRowAggregateQuery(): ?Closure
    {
        return $this->rowAggregateQuery;
    }

    public function allowsInEmbeds(): bool
    {
        return $this->allowInEmbeds;
    }

    /**
     * @return array{
     *     enabled: true,
     *     date_column: string|null,
     *     date_filter_key: string|null,
     *     allowed_modes: list<string>,
     *     default_mode: string,
     *     default_polarity: string,
     *     default_format: string,
     *     zero_baseline_behavior: string,
     *     infinity_cap_percent: float,
     *     compare_summaries: bool,
     *     compare_groups: bool,
     *     row_comparison_enabled: bool,
     *     sparkline_buckets: int,
     *     max_window_days: int,
     *     allow_custom_range: bool,
     * }
     */
    public function toSchema(Request $request): array
    {
        $allowedModeValues = $this->getAllowedModeValues();

        return [
            'enabled' => true,
            'date_column' => $this->dateColumn,
            'date_filter_key' => $this->dateFilterKey,
            'allowed_modes' => $allowedModeValues,
            'default_mode' => $this->defaultMode->value,
            'default_polarity' => $this->defaultPolarity->value,
            'default_format' => $this->defaultFormat->value,
            'zero_baseline_behavior' => $this->zeroBaselineBehavior->value,
            'infinity_cap_percent' => $this->infinityCapPercent,
            'compare_summaries' => $this->compareSummaries,
            'compare_groups' => $this->compareGroups,
            'row_comparison_enabled' => $this->hasRowKeyMatcher(),
            'sparkline_buckets' => $this->sparklineBuckets,
            'max_window_days' => $this->maxWindowDays,
            'allow_custom_range' => in_array(ComparisonMode::Custom->value, $allowedModeValues, true),
        ];
    }
}
