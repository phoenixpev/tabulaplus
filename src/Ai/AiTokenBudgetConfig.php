<?php

declare(strict_types=1);

namespace Tabula\Ai;

use DateTimeZone;
use InvalidArgumentException;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Fluent per-table and global configuration for opt-in AI token budgets, weighting, and reservation tuning.
 */
class AiTokenBudgetConfig
{
    protected bool $enabled = true;

    protected ?int $userDailyLimit = null;

    protected ?int $userMonthlyLimit = null;

    protected ?int $tenantDailyLimit = null;

    protected ?int $tenantMonthlyLimit = null;

    protected ?int $warningThresholdPercent = 80;

    protected ?string $store = null;

    protected string $timezone = 'UTC';

    protected bool $reserveEstimatedTokens = true;

    protected int $minReserveTokens = 256;

    protected int $reservationTtlSeconds = 120;

    protected int $charsPerToken = 4;

    protected string $weightingMode = 'total';

    protected float $inputWeight = 1.0;

    protected float $outputWeight = 1.0;

    protected float $thoughtWeight = 1.0;

    protected float $cachedWeight = 0.25;

    protected string $missingTenantBehavior = 'reject';

    final protected function __construct(bool $enabled = true, bool $hydrateLimits = false)
    {
        $this->enabled = $enabled;

        $repo = ContainerConfig::config();

        if ($repo !== null) {
            $timezone = $repo->get('tabula.ai.token_budgets.timezone');

            if (is_string($timezone) && trim($timezone) !== '') {
                try {
                    new DateTimeZone(trim($timezone));
                    $this->timezone = trim($timezone);
                } catch (Throwable) {
                    // Preserve UTC default when global config carries an invalid timezone string.
                }
            }

            if ($repo->has('tabula.ai.token_budgets.warning_threshold_percent')) {
                $threshold = $repo->get('tabula.ai.token_budgets.warning_threshold_percent');

                if ($threshold === null || $threshold === false || $threshold === '') {
                    $this->warningThresholdPercent = null;
                } elseif (is_numeric($threshold)) {
                    $intThreshold = (int) $threshold;
                    $this->warningThresholdPercent = $intThreshold <= 0
                        ? null
                        : min(99, max(1, $intThreshold));
                }
            }

            $reserve = $repo->get('tabula.ai.token_budgets.reserve_estimated_tokens');

            if (is_bool($reserve)) {
                $this->reserveEstimatedTokens = $reserve;
            }

            $minReserve = $repo->get('tabula.ai.token_budgets.min_reserve_tokens');

            if (is_numeric($minReserve)) {
                $this->minReserveTokens = max(0, (int) $minReserve);
            }

            $ttl = $repo->get('tabula.ai.token_budgets.reservation_ttl_seconds');

            if (is_numeric($ttl)) {
                $this->reservationTtlSeconds = max(15, min(600, (int) $ttl));
            }

            $charsPerToken = $repo->get('tabula.ai.token_budgets.chars_per_token');

            if (is_numeric($charsPerToken)) {
                $this->charsPerToken = max(1, (int) $charsPerToken);
            }

            $weighting = $repo->get('tabula.ai.token_budgets.weighting');

            if (is_array($weighting)) {
                $mode = strtolower(trim((string) ($weighting['mode'] ?? 'total')));
                $this->weightingMode = $mode === 'weighted' ? 'weighted' : 'total';

                if (is_numeric($weighting['input_weight'] ?? null)) {
                    $this->inputWeight = max(0.0, (float) $weighting['input_weight']);
                }

                if (is_numeric($weighting['output_weight'] ?? null)) {
                    $this->outputWeight = max(0.0, (float) $weighting['output_weight']);
                }

                if (is_numeric($weighting['thought_weight'] ?? null)) {
                    $this->thoughtWeight = max(0.0, (float) $weighting['thought_weight']);
                }

                if (is_numeric($weighting['cached_weight'] ?? null)) {
                    $this->cachedWeight = max(0.0, (float) $weighting['cached_weight']);
                }
            }

            $missingTenant = strtolower(trim((string) $repo->get('tabula.ai.token_budgets.missing_tenant_behavior', 'reject')));

            if (in_array($missingTenant, ['reject', 'skip'], true)) {
                $this->missingTenantBehavior = $missingTenant;
            }

            if ($hydrateLimits) {
                $this->enabled = (bool) $repo->get('tabula.ai.token_budgets.enabled', false);
                $limits = $repo->get('tabula.ai.token_budgets.limits');

                if (is_array($limits)) {
                    $this->userDailyLimit = $this->hydrateLimit($limits['user_daily'] ?? null);
                    $this->userMonthlyLimit = $this->hydrateLimit($limits['user_monthly'] ?? null);
                    $this->tenantDailyLimit = $this->hydrateLimit($limits['tenant_daily'] ?? null);
                    $this->tenantMonthlyLimit = $this->hydrateLimit($limits['tenant_monthly'] ?? null);
                }
            }
        }
    }

    public static function make(bool $enabled = true): static
    {
        return new static(enabled: $enabled, hydrateLimits: false);
    }

    public static function fromConfig(): static
    {
        return new static(enabled: false, hydrateLimits: true);
    }

    public static function disabled(): static
    {
        return new static(enabled: false, hydrateLimits: false);
    }

    public function enabled(bool $enabled = true): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function userDaily(?int $tokens): static
    {
        $this->userDailyLimit = $this->validateLimit($tokens, 'user_daily');

        return $this;
    }

    public function userMonthly(?int $tokens): static
    {
        $this->userMonthlyLimit = $this->validateLimit($tokens, 'user_monthly');

        return $this;
    }

    public function tenantDaily(?int $tokens): static
    {
        $this->tenantDailyLimit = $this->validateLimit($tokens, 'tenant_daily');

        return $this;
    }

    public function tenantMonthly(?int $tokens): static
    {
        $this->tenantMonthlyLimit = $this->validateLimit($tokens, 'tenant_monthly');

        return $this;
    }

    public function warningThreshold(?int $percent): static
    {
        if ($percent !== null && ($percent < 1 || $percent > 99)) {
            throw new InvalidArgumentException('AI token budget warningThreshold must be null or between 1 and 99.');
        }

        $this->warningThresholdPercent = $percent;

        return $this;
    }

    public function store(?string $store): static
    {
        $this->store = is_string($store) && trim($store) !== '' ? strtolower(trim($store)) : null;

        return $this;
    }

    public function timezone(string $timezone): static
    {
        $trimmed = trim($timezone);

        if ($trimmed === '') {
            throw new InvalidArgumentException('AI token budget timezone must not be empty.');
        }

        try {
            new DateTimeZone($trimmed);
        } catch (Throwable $e) {
            throw new InvalidArgumentException("Invalid AI token budget timezone [{$timezone}].", 0, $e);
        }

        $this->timezone = $trimmed;

        return $this;
    }

    public function reserveEstimatedTokens(
        bool $enabled = true,
        int $minReserveTokens = 256,
        int $reservationTtlSeconds = 120,
    ): static {
        $this->reserveEstimatedTokens = $enabled;
        $this->minReserveTokens = max(0, $minReserveTokens);
        $this->reservationTtlSeconds = max(15, min(600, $reservationTtlSeconds));

        return $this;
    }

    public function charsPerToken(int $chars = 4): static
    {
        $this->charsPerToken = max(1, $chars);

        return $this;
    }

    public function totalWeighting(): static
    {
        $this->weightingMode = 'total';

        return $this;
    }

    public function weighted(
        float $input = 1.0,
        float $output = 1.0,
        float $thought = 1.0,
        float $cached = 0.25,
    ): static {
        foreach (['input' => $input, 'output' => $output, 'thought' => $thought, 'cached' => $cached] as $name => $weight) {
            if (! is_finite($weight) || $weight < 0.0) {
                throw new InvalidArgumentException("AI token budget {$name} weight must be a finite number >= 0.");
            }
        }

        $this->weightingMode = 'weighted';
        $this->inputWeight = $input;
        $this->outputWeight = $output;
        $this->thoughtWeight = $thought;
        $this->cachedWeight = $cached;

        return $this;
    }

    public function missingTenantBehavior(string $behavior = 'reject'): static
    {
        $normalized = strtolower(trim($behavior));

        if (! in_array($normalized, ['reject', 'skip'], true)) {
            throw new InvalidArgumentException("Invalid missingTenantBehavior [{$behavior}]. Expected 'reject' or 'skip'.");
        }

        $this->missingTenantBehavior = $normalized;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getUserDailyLimit(): ?int
    {
        return $this->userDailyLimit;
    }

    public function getUserMonthlyLimit(): ?int
    {
        return $this->userMonthlyLimit;
    }

    public function getTenantDailyLimit(): ?int
    {
        return $this->tenantDailyLimit;
    }

    public function getTenantMonthlyLimit(): ?int
    {
        return $this->tenantMonthlyLimit;
    }

    public function limitForScope(AiTokenBudgetScope $scope): ?int
    {
        return match ($scope) {
            AiTokenBudgetScope::UserDaily => $this->userDailyLimit,
            AiTokenBudgetScope::UserMonthly => $this->userMonthlyLimit,
            AiTokenBudgetScope::TenantDaily => $this->tenantDailyLimit,
            AiTokenBudgetScope::TenantMonthly => $this->tenantMonthlyLimit,
        };
    }

    public function hasAnyLimit(): bool
    {
        return $this->userDailyLimit !== null
            || $this->userMonthlyLimit !== null
            || $this->tenantDailyLimit !== null
            || $this->tenantMonthlyLimit !== null;
    }

    public function hasTenantLimit(): bool
    {
        return $this->tenantDailyLimit !== null || $this->tenantMonthlyLimit !== null;
    }

    public function getWarningThresholdPercent(): ?int
    {
        return $this->warningThresholdPercent;
    }

    public function getStore(): ?string
    {
        return $this->store;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function shouldReserveEstimatedTokens(): bool
    {
        return $this->reserveEstimatedTokens;
    }

    public function getMinReserveTokens(): int
    {
        return $this->minReserveTokens;
    }

    public function getReservationTtlSeconds(): int
    {
        return $this->reservationTtlSeconds;
    }

    public function getCharsPerToken(): int
    {
        return $this->charsPerToken;
    }

    public function getWeightingMode(): string
    {
        return $this->weightingMode;
    }

    public function getInputWeight(): float
    {
        return $this->inputWeight;
    }

    public function getOutputWeight(): float
    {
        return $this->outputWeight;
    }

    public function getThoughtWeight(): float
    {
        return $this->thoughtWeight;
    }

    public function getCachedWeight(): float
    {
        return $this->cachedWeight;
    }

    public function getMissingTenantBehavior(): string
    {
        return $this->missingTenantBehavior;
    }

    private function validateLimit(?int $tokens, string $scopeName): ?int
    {
        if ($tokens === null) {
            return null;
        }

        if ($tokens < 0) {
            throw new InvalidArgumentException("AI token budget limit for [{$scopeName}] must be null or >= 0.");
        }

        return $tokens;
    }

    private function hydrateLimit(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $parsed = (int) $value;

        return $parsed >= 0 ? $parsed : null;
    }
}
