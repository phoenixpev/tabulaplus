<?php

declare(strict_types=1);

namespace Tabula\Comparison;

use InvalidArgumentException;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\ZeroBaselineBehavior;

/**
 * Per-column or per-summarizer override for variance polarity, display format, zero-baseline policy, and sparklines.
 */
class ColumnComparisonRule
{
    private const array VALID_AGGREGATES = ['sum', 'avg', 'count', 'min', 'max'];

    protected bool $enabled = true;

    protected ?ComparisonPolarity $polarity = null;

    protected ?ComparisonFormat $format = null;

    protected ?ZeroBaselineBehavior $zeroBaseline = null;

    protected ?bool $sparkline = null;

    protected ?string $aggregate = null;

    final public function __construct(
        bool $enabled = true,
        ComparisonPolarity|string|null $polarity = null,
        ComparisonFormat|string|null $format = null,
        ZeroBaselineBehavior|string|null $zeroBaseline = null,
        ?bool $sparkline = null,
        ?string $aggregate = null,
    ) {
        $this->enabled = $enabled;
        $this->polarity($polarity);
        $this->format($format);
        $this->zeroBaseline($zeroBaseline);
        $this->sparkline = $sparkline;
        $this->aggregate($aggregate);
    }

    public static function make(
        bool $enabled = true,
        ComparisonPolarity|string|null $polarity = null,
        ComparisonFormat|string|null $format = null,
        ZeroBaselineBehavior|string|null $zeroBaseline = null,
        ?bool $sparkline = null,
        ?string $aggregate = null,
    ): static {
        return new static($enabled, $polarity, $format, $zeroBaseline, $sparkline, $aggregate);
    }

    public function enabled(bool $enabled = true): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function polarity(ComparisonPolarity|string|null $polarity): static
    {
        if (is_string($polarity)) {
            $parsed = ComparisonPolarity::tryFrom($polarity);

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid comparison polarity [{$polarity}].");
            }

            $this->polarity = $parsed;
        } else {
            $this->polarity = $polarity;
        }

        return $this;
    }

    public function format(ComparisonFormat|string|null $format): static
    {
        if (is_string($format)) {
            $parsed = ComparisonFormat::tryFrom($format);

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid comparison format [{$format}].");
            }

            $this->format = $parsed;
        } else {
            $this->format = $format;
        }

        return $this;
    }

    public function zeroBaseline(ZeroBaselineBehavior|string|null $behavior): static
    {
        if (is_string($behavior)) {
            $parsed = ZeroBaselineBehavior::tryFrom($behavior);

            if ($parsed === null) {
                throw new InvalidArgumentException("Invalid zero-baseline behavior [{$behavior}].");
            }

            $this->zeroBaseline = $parsed;
        } else {
            $this->zeroBaseline = $behavior;
        }

        return $this;
    }

    public function sparkline(?bool $enabled = true): static
    {
        $this->sparkline = $enabled;

        return $this;
    }

    public function aggregate(?string $aggregate): static
    {
        if ($aggregate === null) {
            $this->aggregate = null;

            return $this;
        }

        $normalized = strtolower(trim($aggregate));

        if ($normalized === 'average') {
            $normalized = 'avg';
        }

        if (! in_array($normalized, self::VALID_AGGREGATES, true)) {
            throw new InvalidArgumentException("Unsupported comparison aggregate [{$aggregate}]. Expected one of: sum, avg, count, min, max.");
        }

        $this->aggregate = $normalized;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getPolarity(?PeriodComparisonConfig $defaults = null): ComparisonPolarity
    {
        return $this->polarity ?? $defaults?->getDefaultPolarity() ?? ComparisonPolarity::HigherIsBetter;
    }

    public function getRawPolarity(): ?ComparisonPolarity
    {
        return $this->polarity;
    }

    public function getFormat(?PeriodComparisonConfig $defaults = null): ComparisonFormat
    {
        return $this->format ?? $defaults?->getDefaultFormat() ?? ComparisonFormat::DeltaAndPercent;
    }

    public function getRawFormat(): ?ComparisonFormat
    {
        return $this->format;
    }

    public function getZeroBaseline(?PeriodComparisonConfig $defaults = null): ZeroBaselineBehavior
    {
        return $this->zeroBaseline ?? $defaults?->getZeroBaselineBehavior() ?? ZeroBaselineBehavior::Na;
    }

    public function getRawZeroBaseline(): ?ZeroBaselineBehavior
    {
        return $this->zeroBaseline;
    }

    public function usesSparkline(?PeriodComparisonConfig $defaults = null): bool
    {
        return $this->sparkline ?? (($defaults?->getSparklineBuckets() ?? 0) >= 4);
    }

    public function getRawSparkline(): ?bool
    {
        return $this->sparkline;
    }

    public function getAggregate(): ?string
    {
        return $this->aggregate;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     polarity: string,
     *     format: string,
     *     zero_baseline: string,
     *     sparkline: bool,
     * }
     */
    public function toSchema(?PeriodComparisonConfig $defaults = null): array
    {
        return [
            'enabled' => $this->enabled,
            'polarity' => $this->getPolarity($defaults)->value,
            'format' => $this->getFormat($defaults)->value,
            'zero_baseline' => $this->getZeroBaseline($defaults)->value,
            'sparkline' => $this->usesSparkline($defaults),
        ];
    }
}
