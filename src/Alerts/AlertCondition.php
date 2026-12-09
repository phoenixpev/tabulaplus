<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Illuminate\Validation\ValidationException;
use Tabula\Enums\AlertOperator;

/**
 * Validated threshold or delta alert condition with zero-baseline and zero-division-safe evaluation.
 */
final readonly class AlertCondition
{
    public function __construct(
        public string $metric,
        public AlertOperator $operator,
        public float $threshold,
        public bool $onlyOnStateChange = true,
        public bool $notifyOnRecovery = false,
        public int $cooldownMinutes = 60,
    ) {}

    /**
     * Validate raw request condition input against table AlertConfig rules.
     *
     * @param  list<string>  $allowedMetrics
     * @param  list<AlertOperator>  $allowedOperators
     */
    public static function validateInput(
        mixed $input,
        array $allowedMetrics,
        array $allowedOperators,
        bool $allowRecoveryNotification,
        int $minCooldownMinutes,
        int $defaultCooldownMinutes,
    ): self {
        if (! is_array($input)) {
            throw ValidationException::withMessages([
                'condition' => ['Please provide a valid alert condition.'],
            ]);
        }

        $metric = $input['metric'] ?? null;

        if (! is_string($metric) || $metric === '' || ! in_array($metric, $allowedMetrics, true)) {
            throw ValidationException::withMessages([
                'condition.metric' => ['Please select a valid alert metric.'],
            ]);
        }

        $rawOperator = $input['operator'] ?? null;
        $operator = is_string($rawOperator) ? AlertOperator::tryFrom($rawOperator) : null;

        if ($operator === null || ! in_array($operator, $allowedOperators, true)) {
            throw ValidationException::withMessages([
                'condition.operator' => ['Please select an allowed comparison operator.'],
            ]);
        }

        $rawThreshold = $input['threshold'] ?? null;

        if (is_bool($rawThreshold) || (! is_int($rawThreshold) && ! is_float($rawThreshold) && ! (is_string($rawThreshold) && is_numeric($rawThreshold)))) {
            throw ValidationException::withMessages([
                'condition.threshold' => ['Threshold must be a valid number.'],
            ]);
        }

        $threshold = (float) $rawThreshold;

        if (! is_finite($threshold)) {
            throw ValidationException::withMessages([
                'condition.threshold' => ['Threshold must be a finite number.'],
            ]);
        }

        $onlyOnStateChange = self::parseNullableBool(
            $input['only_on_state_change'] ?? null,
            array_key_exists('only_on_state_change', $input),
            default: true,
            field: 'condition.only_on_state_change',
        );

        $notifyOnRecovery = self::parseNullableBool(
            $input['notify_on_recovery'] ?? null,
            array_key_exists('notify_on_recovery', $input),
            default: false,
            field: 'condition.notify_on_recovery',
        );

        if ($notifyOnRecovery && ! $allowRecoveryNotification) {
            throw ValidationException::withMessages([
                'condition.notify_on_recovery' => ['Recovery notifications are disabled for this table.'],
            ]);
        }

        if (array_key_exists('cooldown_minutes', $input) && $input['cooldown_minutes'] !== null) {
            $rawCooldown = $input['cooldown_minutes'];

            if (is_bool($rawCooldown) || (! is_int($rawCooldown) && ! (is_string($rawCooldown) && preg_match('/^-?\d+$/', trim($rawCooldown)) === 1))) {
                throw ValidationException::withMessages([
                    'condition.cooldown_minutes' => ['Cooldown must be a whole number of minutes.'],
                ]);
            }

            $cooldownMinutes = (int) $rawCooldown;

            if ($cooldownMinutes < $minCooldownMinutes || $cooldownMinutes > 10080) {
                throw ValidationException::withMessages([
                    'condition.cooldown_minutes' => ["Cooldown must be between {$minCooldownMinutes} and 10080 minutes."],
                ]);
            }
        } else {
            $cooldownMinutes = max($minCooldownMinutes, $defaultCooldownMinutes);
        }

        return new self(
            metric: $metric,
            operator: $operator,
            threshold: $threshold,
            onlyOnStateChange: $onlyOnStateChange,
            notifyOnRecovery: $notifyOnRecovery,
            cooldownMinutes: $cooldownMinutes,
        );
    }

    /**
     * Evaluate the condition against current and previous values without throwing on null or zero baselines.
     *
     * @return array{triggered: bool, requires_baseline: bool}
     */
    public function evaluate(int|float|null $currentValue, int|float|null $previousValue = null): array
    {
        if ($this->operator->isDelta()) {
            if ($previousValue === null) {
                return ['triggered' => false, 'requires_baseline' => true];
            }

            if ($currentValue === null) {
                return ['triggered' => false, 'requires_baseline' => false];
            }

            $current = (float) $currentValue;
            $previous = (float) $previousValue;

            $triggered = match ($this->operator) {
                AlertOperator::DeltaGt => ($current - $previous) > $this->threshold,
                AlertOperator::DeltaLt => ($current - $previous) < $this->threshold,
                AlertOperator::DeltaPctGt => $this->evaluateDeltaPct($current, $previous, gt: true),
                AlertOperator::DeltaPctLt => $this->evaluateDeltaPct($current, $previous, gt: false),
                default => false,
            };

            return ['triggered' => $triggered, 'requires_baseline' => false];
        }

        if ($currentValue === null) {
            return ['triggered' => false, 'requires_baseline' => false];
        }

        $current = (float) $currentValue;

        $triggered = match ($this->operator) {
            AlertOperator::Gt => $current > $this->threshold,
            AlertOperator::Gte => $current >= $this->threshold,
            AlertOperator::Lt => $current < $this->threshold,
            AlertOperator::Lte => $current <= $this->threshold,
            AlertOperator::Eq => abs($current - $this->threshold) < 1e-9,
            AlertOperator::Neq => abs($current - $this->threshold) >= 1e-9,
            default => false,
        };

        return ['triggered' => $triggered, 'requires_baseline' => false];
    }

    public function isMet(int|float|null $currentValue, int|float|null $previousValue = null): bool
    {
        return $this->evaluate($currentValue, $previousValue)['triggered'];
    }

    /**
     * @return array{
     *     metric: string,
     *     operator: string,
     *     threshold: float,
     *     only_on_state_change: bool,
     *     notify_on_recovery: bool,
     *     cooldown_minutes: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'metric' => $this->metric,
            'operator' => $this->operator->value,
            'threshold' => $this->threshold,
            'only_on_state_change' => $this->onlyOnStateChange,
            'notify_on_recovery' => $this->notifyOnRecovery,
            'cooldown_minutes' => $this->cooldownMinutes,
        ];
    }

    private function evaluateDeltaPct(float $current, float $previous, bool $gt): bool
    {
        if (abs($previous) == 0.0) {
            if ($current == 0.0) {
                $pct = 0.0;
            } else {
                return false;
            }
        } else {
            $pct = (($current - $previous) / abs($previous)) * 100.0;
        }

        return $gt ? $pct > $this->threshold : $pct < $this->threshold;
    }

    private static function parseNullableBool(mixed $value, bool $present, bool $default, string $field): bool
    {
        if (! $present || $value === null) {
            return $default;
        }

        $parsed = is_scalar($value)
            ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        if ($parsed === null) {
            throw ValidationException::withMessages([
                $field => ['Please choose yes or no.'],
            ]);
        }

        return $parsed;
    }
}
