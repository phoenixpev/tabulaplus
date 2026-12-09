<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunContext;
use Tabula\Actions\DryRun\DryRunImpact;
use Tabula\Actions\DryRun\DryRunResult;
use Tabula\Summaries\Summarizer;

/**
 * Bulk selection action placement wrapper with cohort, eligibility, chunking, queue, and opt-in dry-run controls.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Action<TRow>
 */
class BulkAction extends Action
{
    protected ?DryRunConfig $dryRunConfig = null;

    protected bool $dryRunEnabled = false;

    protected bool $skipIneligibleRows = false;

    /**
     * @param  bool|Closure(DryRunContext): DryRunResult|DryRunConfig  $config
     */
    public function dryRun(bool|Closure|DryRunConfig $config = true): static
    {
        if ($config === false) {
            $this->dryRunEnabled = false;

            return $this;
        }

        if ($config === true) {
            $this->dryRunEnabled = true;
            $this->dryRunConfig ??= DryRunConfig::make();

            return $this;
        }

        if ($config instanceof Closure) {
            $this->dryRunEnabled = true;
            $base = $this->dryRunConfig !== null ? clone $this->dryRunConfig : DryRunConfig::make();
            $this->dryRunConfig = $base->evaluator($config);

            return $this;
        }

        $merged = clone $config;

        if ($this->dryRunConfig !== null && $this->dryRunConfig->hasImpact() && ! $merged->hasImpact()) {
            $merged->copyImpactFrom($this->dryRunConfig);
        }

        $this->dryRunEnabled = true;
        $this->dryRunConfig = $merged;

        return $this;
    }

    /**
     * @param  array<int|string, Summarizer|list<Summarizer>|DryRunImpact>|Closure(DryRunContext): (list<DryRunImpact>|DryRunResult)  $metrics
     */
    public function previewImpact(array|Closure $metrics): static
    {
        $this->dryRunEnabled = true;
        $base = $this->dryRunConfig !== null ? clone $this->dryRunConfig : DryRunConfig::make();
        $this->dryRunConfig = $base->impact($metrics);

        return $this;
    }

    public function skipIneligible(bool $enabled = true): static
    {
        $this->skipIneligibleRows = $enabled;

        return $this;
    }

    public function hasDryRun(): bool
    {
        return $this->dryRunEnabled && $this->dryRunConfig !== null;
    }

    public function getDryRunConfig(): ?DryRunConfig
    {
        return $this->dryRunEnabled ? $this->dryRunConfig : null;
    }

    public function skipsIneligible(): bool
    {
        return $this->skipIneligibleRows;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request, bool $forBulk = false): array
    {
        $schema = parent::toSchema($request, $forBulk);

        if ($forBulk && $this->hasDryRun() && $this->dryRunConfig !== null) {
            $schema['dry_run'] = $this->dryRunConfig->toSchema(
                hasRequiredUnfilledFields: $this->hasRequiredUnfilledFields(),
                hasFields: $this->fields !== [],
                skipIneligible: $this->skipIneligibleRows,
            );
        }

        return $schema;
    }

    protected function hasRequiredUnfilledFields(): bool
    {
        $defaultValues = [];

        foreach ($this->fields as $field) {
            if ($field->hasDefault()) {
                $defaultValues[$field->getName()] = $field->getDefault();
            }
        }

        foreach ($this->fields as $field) {
            if (! $field->isVisible($defaultValues)) {
                continue;
            }

            $default = $field->getDefault();
            $hasFilledDefault = $field->hasDefault()
                && $default !== null
                && $default !== ''
                && $default !== [];

            if ($hasFilledDefault) {
                continue;
            }

            if (
                $field->isRequired()
                || ($field->hasRequiredCondition() && $field->isRequiredFor($defaultValues))
                || $field->hasRequiredRule()
            ) {
                return true;
            }
        }

        return false;
    }
}
