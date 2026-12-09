<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

/**
 * Enumerates the four calendar-aligned AI token budget enforcement and metering windows.
 */
enum AiTokenBudgetScope: string
{
    case UserDaily = 'user_daily';
    case UserMonthly = 'user_monthly';
    case TenantDaily = 'tenant_daily';
    case TenantMonthly = 'tenant_monthly';

    /**
     * Canonical priority order for pre-flight limit breach evaluation.
     *
     * @return list<self>
     */
    public static function priorityOrder(): array
    {
        return [
            self::UserDaily,
            self::UserMonthly,
            self::TenantDaily,
            self::TenantMonthly,
        ];
    }

    public function subjectType(): string
    {
        return match ($this) {
            self::UserDaily, self::UserMonthly => 'user',
            self::TenantDaily, self::TenantMonthly => 'tenant',
        };
    }

    public function windowType(): string
    {
        return match ($this) {
            self::UserDaily, self::TenantDaily => 'daily',
            self::UserMonthly, self::TenantMonthly => 'monthly',
        };
    }

    public function isTenantScope(): bool
    {
        return $this === self::TenantDaily || $this === self::TenantMonthly;
    }

    /**
     * Evaluate whether a window's budget cap is breached for the given estimated reservation.
     */
    public static function isBreached(?int $limit, int $usedTokens, int $reservedTokens, int $estimatedTokens): bool
    {
        if ($limit === null) {
            return false;
        }

        if ($limit <= 0) {
            return true;
        }

        if ($estimatedTokens <= 0) {
            return ($usedTokens + $reservedTokens) >= $limit;
        }

        return ($usedTokens + $reservedTokens + $estimatedTokens) > $limit;
    }

    /**
     * Sort windows in canonical breach-evaluation priority order.
     *
     * @param  list<AiTokenBudgetWindow>  $windows
     * @return list<AiTokenBudgetWindow>
     */
    public static function sortWindowsByPriority(array $windows): array
    {
        $priority = array_flip(array_map(
            static fn (self $scope): string => $scope->value,
            self::priorityOrder(),
        ));

        usort(
            $windows,
            static fn (AiTokenBudgetWindow $a, AiTokenBudgetWindow $b): int => ($priority[$a->scope->value] ?? 99) <=> ($priority[$b->scope->value] ?? 99),
        );

        return $windows;
    }
}
