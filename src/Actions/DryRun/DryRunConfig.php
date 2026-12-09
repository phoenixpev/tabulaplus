<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

use Closure;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;

/**
 * Opt-in configuration builder for BulkAction dry-run impact previews and TOCTOU continuity.
 */
final class DryRunConfig
{
    /** @var array<int|string, Summarizer|list<Summarizer>|DryRunImpact>|Closure|null */
    private array|Closure|null $impacts = null;

    private ?Closure $evaluator = null;

    /** @var list<array{predicate: Closure, reason: string|Closure, code: ?string}> */
    private array $skipPredicates = [];

    /** @var list<array{predicate: Closure, message: string|Closure, code: string}> */
    private array $warnPredicates = [];

    /** @var list<array{predicate: Closure, message: string|Closure, code: string}> */
    private array $blockPredicates = [];

    private bool $livePreview = false;

    private int $livePreviewDebounceMs = 300;

    private ?bool $autoPreview = null;

    private bool $requirePreview = false;

    private ?string $previewLabel = null;

    private ?int $sampleLimit = null;

    /** @var list<string>|null */
    private ?array $sampleColumns = null;

    private ?int $maxEvaluatedRows = null;

    private ?int $tokenTtlSeconds = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<int|string, Summarizer|list<Summarizer>|DryRunImpact>|Closure(DryRunContext): (list<DryRunImpact>|DryRunResult)  $metrics
     */
    public function impact(array|Closure $metrics): self
    {
        $this->impacts = $metrics;

        return $this;
    }

    /**
     * @param  Closure(DryRunContext): DryRunResult  $callback
     */
    public function evaluator(Closure $callback): self
    {
        $this->evaluator = $callback;

        return $this;
    }

    public function skipWhen(Closure $predicate, string|Closure $reason, ?string $code = null): self
    {
        $this->skipPredicates[] = [
            'predicate' => $predicate,
            'reason' => $reason,
            'code' => $code,
        ];

        return $this;
    }

    public function warnWhen(Closure $predicate, string|Closure $message, string $code = 'warning'): self
    {
        $this->warnPredicates[] = [
            'predicate' => $predicate,
            'message' => $message,
            'code' => $code !== '' ? $code : 'warning',
        ];

        return $this;
    }

    public function blockWhen(Closure $predicate, string|Closure $message, string $code = 'blocked'): self
    {
        $this->blockPredicates[] = [
            'predicate' => $predicate,
            'message' => $message,
            'code' => $code !== '' ? $code : 'blocked',
        ];

        return $this;
    }

    public function livePreview(bool $enabled = true, int $debounceMs = 300): self
    {
        $this->livePreview = $enabled;
        $this->livePreviewDebounceMs = max(0, min(5000, $debounceMs));

        return $this;
    }

    public function autoPreview(bool $enabled = true): self
    {
        $this->autoPreview = $enabled;

        return $this;
    }

    public function requirePreview(bool $required = true): self
    {
        $this->requirePreview = $required;

        return $this;
    }

    public function previewLabel(?string $label): self
    {
        $this->previewLabel = $label;

        return $this;
    }

    public function sampleLimit(int $limit = 5): self
    {
        $hardMax = ContainerConfig::int('tabula.actions.dry_run.hard_max_sample_limit', 25, min: 0);
        $this->sampleLimit = max(0, min($hardMax, $limit));

        return $this;
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function sampleColumns(?array $columns): self
    {
        $this->sampleColumns = $columns !== null
            ? array_values(array_map('strval', $columns))
            : null;

        return $this;
    }

    public function maxEvaluatedRows(int $max = 2000): self
    {
        $hardMax = ContainerConfig::int('tabula.actions.dry_run.hard_max_evaluated_rows', 10000, min: 1);
        $this->maxEvaluatedRows = max(1, min($hardMax, $max));

        return $this;
    }

    public function tokenTtlSeconds(int $seconds = 300): self
    {
        $this->tokenTtlSeconds = max(30, min(3600, $seconds));

        return $this;
    }

    public function hasImpact(): bool
    {
        return $this->impacts !== null;
    }

    /**
     * @return array<int|string, Summarizer|list<Summarizer>|DryRunImpact>|Closure|null
     */
    public function getImpacts(): array|Closure|null
    {
        return $this->impacts;
    }

    public function copyImpactFrom(self $other): self
    {
        $this->impacts = $other->impacts;

        return $this;
    }

    public function hasEvaluator(): bool
    {
        return $this->evaluator !== null;
    }

    public function getEvaluator(): ?Closure
    {
        return $this->evaluator;
    }

    public function hasSkipPredicates(): bool
    {
        return $this->skipPredicates !== [];
    }

    /**
     * @return list<array{predicate: Closure, reason: string|Closure, code: ?string}>
     */
    public function getSkipPredicates(): array
    {
        return $this->skipPredicates;
    }

    /**
     * @return list<array{predicate: Closure, message: string|Closure, code: string}>
     */
    public function getWarnPredicates(): array
    {
        return $this->warnPredicates;
    }

    /**
     * @return list<array{predicate: Closure, message: string|Closure, code: string}>
     */
    public function getBlockPredicates(): array
    {
        return $this->blockPredicates;
    }

    public function isLivePreview(): bool
    {
        return $this->livePreview;
    }

    public function getLivePreviewDebounceMs(): int
    {
        return $this->livePreviewDebounceMs;
    }

    public function requiresPreview(): bool
    {
        return $this->requirePreview;
    }

    public function getPreviewLabel(): ?string
    {
        return $this->previewLabel;
    }

    public function getSampleLimit(): int
    {
        $hardMax = ContainerConfig::int('tabula.actions.dry_run.hard_max_sample_limit', 25, min: 0);
        $raw = $this->sampleLimit ?? ContainerConfig::int('tabula.actions.dry_run.default_sample_limit', 5, min: 0);

        return max(0, min($hardMax, $raw));
    }

    /**
     * @return list<string>|null
     */
    public function getSampleColumns(): ?array
    {
        return $this->sampleColumns;
    }

    public function getMaxEvaluatedRows(): int
    {
        $hardMax = ContainerConfig::int('tabula.actions.dry_run.hard_max_evaluated_rows', 10000, min: 1);
        $raw = $this->maxEvaluatedRows ?? ContainerConfig::int('tabula.actions.dry_run.max_evaluated_rows', 2000, min: 1);

        return max(1, min($hardMax, $raw));
    }

    public function getTokenTtlSeconds(): int
    {
        $raw = $this->tokenTtlSeconds ?? ContainerConfig::int('tabula.actions.dry_run.token_ttl_seconds', 300, min: 30);

        return max(30, min(3600, $raw));
    }

    /**
     * @return array{
     *     enabled: true,
     *     auto_preview: bool,
     *     live_preview: bool,
     *     live_preview_debounce_ms: int,
     *     require_preview: bool,
     *     skip_ineligible: bool,
     *     preview_label?: string,
     * }
     */
    public function toSchema(
        bool $hasRequiredUnfilledFields = false,
        bool $hasFields = false,
        bool $skipIneligible = false,
    ): array {
        $resolvedAutoPreview = match (true) {
            $hasRequiredUnfilledFields => false,
            $this->autoPreview !== null => $this->autoPreview,
            default => ! $hasFields,
        };

        $schema = [
            'enabled' => true,
            'auto_preview' => $resolvedAutoPreview,
            'live_preview' => $this->livePreview,
            'live_preview_debounce_ms' => $this->livePreviewDebounceMs,
            'require_preview' => $this->requirePreview,
            'skip_ineligible' => $skipIneligible,
        ];

        if ($this->previewLabel !== null) {
            $schema['preview_label'] = $this->previewLabel;
        }

        return $schema;
    }
}
