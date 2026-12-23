<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Support\ContainerConfig;

/**
 * Fluent opt-in configuration for per-table data-hygiene rules and row health badges.
 */
final class DataHygieneConfig
{
    /** @var list<HygieneRule> */
    private array $rules = [];

    private bool $showRowBadges = true;

    private int $maxScanRows;

    private bool|Closure|null $authorizeCallback = null;

    private bool|Closure|null $authorizeScanCallback = null;

    private function __construct()
    {
        $hardMaxScan = max(10, ContainerConfig::int('tabula.hygiene.hard_max_scan_rows', 10000, 10));
        $this->maxScanRows = max(10, min($hardMaxScan, ContainerConfig::int('tabula.hygiene.max_scan_rows', 2000, 10)));
    }

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  list<HygieneRule>  $rules
     */
    public function rules(array $rules): self
    {
        $normalized = [];
        $seen = [];

        foreach ($rules as $rule) {
            if (! $rule instanceof HygieneRule) {
                throw new InvalidArgumentException('rules() expects instances of '.HygieneRule::class.'.');
            }

            if (isset($seen[$rule->getKey()])) {
                throw new InvalidArgumentException("Hygiene rule key [{$rule->getKey()}] is already registered.");
            }

            $seen[$rule->getKey()] = true;
            $normalized[] = $rule;
        }

        $this->rules = $normalized;

        return $this;
    }

    public function showRowBadges(bool $show = true): self
    {
        $this->showRowBadges = $show;

        return $this;
    }

    public function maxScanRows(int $max = 2000): self
    {
        $hardMax = max(10, ContainerConfig::int('tabula.hygiene.hard_max_scan_rows', 10000, 10));
        $this->maxScanRows = max(10, min($hardMax, $max));

        return $this;
    }

    public function authorize(bool|Closure $callback): self
    {
        $this->authorizeCallback = $callback;

        return $this;
    }

    public function authorizeScan(bool|Closure $callback): self
    {
        $this->authorizeScanCallback = $callback;

        return $this;
    }

    /**
     * @return list<HygieneRule>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function showsRowBadges(): bool
    {
        return $this->showRowBadges;
    }

    public function getMaxScanRows(): int
    {
        return $this->maxScanRows;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->authorizeCallback !== null;
    }

    public function hasExplicitAuthorizeScan(): bool
    {
        return $this->authorizeScanCallback !== null;
    }

    public function getAuthorizeCallback(): bool|Closure|null
    {
        return $this->authorizeCallback;
    }

    public function getAuthorizeScanCallback(): bool|Closure|null
    {
        return $this->authorizeScanCallback;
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

    public function isScanAuthorized(Request $request): bool
    {
        if ($this->authorizeScanCallback === null) {
            return $this->isAuthorized($request);
        }

        if (is_bool($this->authorizeScanCallback)) {
            return $this->authorizeScanCallback;
        }

        return (bool) ($this->authorizeScanCallback)($request);
    }
}
