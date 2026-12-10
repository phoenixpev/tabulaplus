<?php

declare(strict_types=1);

namespace Tabula\Summaries;

use Tabula\Comparison\ColumnComparisonRule;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\ZeroBaselineBehavior;

/**
 * Base declarative summary metric definition for column footers and selection totals.
 */
abstract class Summarizer
{
    protected string $key;

    protected string $label;

    protected SummaryScope $scope = SummaryScope::Filtered;

    protected bool $groupByCurrency = false;

    protected ?ColumnComparisonRule $comparisonRule = null;

    protected bool $comparisonExcluded = false;

    public function __construct(?string $label = null)
    {
        $this->key = $this->aggregateName();
        $this->label = $label ?? ucfirst($this->key);
    }

    public static function make(?string $label = null): static
    {
        return new static($label);
    }

    abstract public function aggregateName(): string;

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function scope(SummaryScope $scope): static
    {
        $this->scope = $scope;

        return $this;
    }

    public function groupByCurrency(bool $enabled = true): static
    {
        $this->groupByCurrency = $enabled;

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

    public function getScope(): SummaryScope
    {
        return $this->scope;
    }

    public function isGroupByCurrency(): bool
    {
        return $this->groupByCurrency;
    }

    public function comparison(
        bool|ColumnComparisonRule $enabled = true,
        ComparisonPolarity|string|null $polarity = null,
        ComparisonFormat|string|null $format = null,
        ZeroBaselineBehavior|string|null $zeroBaseline = null,
        ?bool $sparkline = null,
    ): static {
        if ($enabled === false) {
            $this->comparisonRule = null;
            $this->comparisonExcluded = true;

            return $this;
        }

        if ($enabled instanceof ColumnComparisonRule) {
            $this->comparisonRule = $enabled;
            $this->comparisonExcluded = ! $enabled->isEnabled();

            return $this;
        }

        $this->comparisonRule = ColumnComparisonRule::make(
            enabled: true,
            polarity: $polarity,
            format: $format,
            zeroBaseline: $zeroBaseline,
            sparkline: $sparkline,
        );
        $this->comparisonExcluded = false;

        return $this;
    }

    public function getComparisonRule(): ?ColumnComparisonRule
    {
        return $this->comparisonRule;
    }

    public function isComparisonExcluded(): bool
    {
        return $this->comparisonExcluded;
    }
}
