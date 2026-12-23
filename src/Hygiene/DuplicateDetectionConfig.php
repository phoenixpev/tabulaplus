<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Support\ContainerConfig;

/**
 * Fluent opt-in configuration for per-table duplicate candidate detection and cluster review.
 */
final class DuplicateDetectionConfig
{
    /** @var list<DuplicateMatchRule> */
    private array $rules = [];

    private float $minScore = 0.85;

    private int $maxScanRows;

    private int $maxClusters;

    private int $maxClusterSize;

    private int $maxBlockSize;

    private int $windowSize;

    /** @var list<string> */
    private array $previewColumns = [];

    private ?Closure $displayLabelResolver = null;

    private ?string $mergeActionKey = null;

    private bool $usePgTrgm = false;

    private bool|Closure|null $authorizeCallback = null;

    private bool|Closure|null $authorizeDismissCallback = null;

    private function __construct()
    {
        $hardMaxScan = max(10, ContainerConfig::int('tabula.hygiene.hard_max_scan_rows', 10000, 10));
        $hardMaxClusters = max(1, ContainerConfig::int('tabula.hygiene.hard_max_clusters', 200, 1));

        $this->maxScanRows = max(10, min($hardMaxScan, ContainerConfig::int('tabula.hygiene.max_scan_rows', 2000, 10)));
        $this->maxClusters = max(1, min($hardMaxClusters, ContainerConfig::int('tabula.hygiene.max_clusters', 50, 1)));
        $this->maxClusterSize = max(
            MergeRecordsAction::MIN_ALLOWED_ROWS,
            min(MergeRecordsAction::MAX_ALLOWED_ROWS, ContainerConfig::int('tabula.hygiene.max_cluster_size', MergeRecordsAction::MAX_ALLOWED_ROWS, MergeRecordsAction::MIN_ALLOWED_ROWS)),
        );
        $this->maxBlockSize = max(5, min(200, ContainerConfig::int('tabula.hygiene.max_block_size', 50, 5)));
        $this->windowSize = max(2, min(200, ContainerConfig::int('tabula.hygiene.sorted_neighborhood_window', 20, 2)));
    }

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  list<DuplicateMatchRule>  $rules
     */
    public function rules(array $rules): self
    {
        $normalized = [];
        $seen = [];

        foreach ($rules as $rule) {
            if (! $rule instanceof DuplicateMatchRule) {
                throw new InvalidArgumentException('rules() expects instances of '.DuplicateMatchRule::class.'.');
            }

            if (isset($seen[$rule->key])) {
                throw new InvalidArgumentException("Duplicate match rule key [{$rule->key}] is already registered.");
            }

            $seen[$rule->key] = true;
            $normalized[] = $rule;
        }

        $this->rules = $normalized;

        return $this;
    }

    public function minScore(float $score = 0.85): self
    {
        $safe = is_finite($score) ? $score : 0.85;
        $this->minScore = max(0.50, min(1.00, $safe));

        return $this;
    }

    public function maxScanRows(int $max = 2000): self
    {
        $hardMax = max(10, ContainerConfig::int('tabula.hygiene.hard_max_scan_rows', 10000, 10));
        $this->maxScanRows = max(10, min($hardMax, $max));

        return $this;
    }

    public function maxClusters(int $max = 50): self
    {
        $hardMax = max(1, ContainerConfig::int('tabula.hygiene.hard_max_clusters', 200, 1));
        $this->maxClusters = max(1, min($hardMax, $max));

        return $this;
    }

    public function maxClusterSize(int $max = MergeRecordsAction::MAX_ALLOWED_ROWS): self
    {
        $this->maxClusterSize = max(MergeRecordsAction::MIN_ALLOWED_ROWS, min(MergeRecordsAction::MAX_ALLOWED_ROWS, $max));

        return $this;
    }

    public function maxBlockSize(int $max = 50): self
    {
        $this->maxBlockSize = max(5, min(200, $max));

        return $this;
    }

    public function windowSize(int $window = 20): self
    {
        $this->windowSize = max(2, min(200, $window));

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function previewColumns(array $columns): self
    {
        $normalized = [];

        foreach ($columns as $column) {
            if (! is_string($column) || trim($column) === '') {
                continue;
            }

            $trimmed = trim($column);

            if (! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->previewColumns = $normalized;

        return $this;
    }

    public function displayLabelUsing(Closure $callback): self
    {
        $this->displayLabelResolver = $callback;

        return $this;
    }

    public function mergeAction(?string $actionKey): self
    {
        $trimmed = $actionKey !== null ? trim($actionKey) : '';
        $this->mergeActionKey = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function usePgTrgm(bool $enabled = false): self
    {
        $this->usePgTrgm = $enabled;

        return $this;
    }

    public function authorize(bool|Closure $callback): self
    {
        $this->authorizeCallback = $callback;

        return $this;
    }

    public function authorizeDismiss(bool|Closure $callback): self
    {
        $this->authorizeDismissCallback = $callback;

        return $this;
    }

    /**
     * @return list<DuplicateMatchRule>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function getMinScore(): float
    {
        return $this->minScore;
    }

    public function getMaxScanRows(): int
    {
        return $this->maxScanRows;
    }

    public function getMaxClusters(): int
    {
        return $this->maxClusters;
    }

    public function getMaxClusterSize(): int
    {
        return $this->maxClusterSize;
    }

    public function getMaxBlockSize(): int
    {
        return $this->maxBlockSize;
    }

    public function getWindowSize(): int
    {
        return $this->windowSize;
    }

    /**
     * @return list<string>
     */
    public function getPreviewColumns(): array
    {
        return $this->previewColumns;
    }

    public function getDisplayLabelResolver(): ?Closure
    {
        return $this->displayLabelResolver;
    }

    public function getMergeActionKey(): ?string
    {
        return $this->mergeActionKey;
    }

    public function usesPgTrgm(): bool
    {
        return $this->usePgTrgm;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->authorizeCallback !== null;
    }

    public function hasExplicitAuthorizeDismiss(): bool
    {
        return $this->authorizeDismissCallback !== null;
    }

    public function getAuthorizeCallback(): bool|Closure|null
    {
        return $this->authorizeCallback;
    }

    public function getAuthorizeDismissCallback(): bool|Closure|null
    {
        return $this->authorizeDismissCallback;
    }

    public function isAuthorized(Request $request): bool
    {
        if ($this->authorizeCallback === null) {
            return true;
        }

        if (is_bool($this->authorizeCallback)) {
            return $this->authorizeCallback;
        }

        return (bool) ($this->authorizeCallback)($request);
    }

    public function isDismissAuthorized(Request $request): bool
    {
        if ($this->authorizeDismissCallback === null) {
            return $this->isAuthorized($request);
        }

        if (is_bool($this->authorizeDismissCallback)) {
            return $this->authorizeDismissCallback;
        }

        return (bool) ($this->authorizeDismissCallback)($request);
    }
}
