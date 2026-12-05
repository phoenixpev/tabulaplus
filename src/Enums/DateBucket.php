<?php

declare(strict_types=1);

namespace Tabula\Enums;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Calendar bucket granularities for server-side row grouping, timelines, and chart series.
 */
enum DateBucket: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';

    /**
     * Compile a portable, NULL-safe SQL expression grouping a timestamp expression by this bucket.
     */
    public function sqlExpression(string $driver, string $wrappedExpression): string
    {
        $expr = match ($driver) {
            'pgsql' => match ($this) {
                self::Day => "TO_CHAR({$wrappedExpression}, 'YYYY-MM-DD')",
                self::Week => "TO_CHAR({$wrappedExpression}, 'IYYY-\"W\"IW')",
                self::Month => "TO_CHAR({$wrappedExpression}, 'YYYY-MM')",
                self::Quarter => "TO_CHAR({$wrappedExpression}, 'YYYY-\"Q\"Q')",
                self::Year => "TO_CHAR({$wrappedExpression}, 'YYYY')",
            },
            'mysql', 'mariadb' => match ($this) {
                self::Day => "DATE_FORMAT({$wrappedExpression}, '%Y-%m-%d')",
                self::Week => "DATE_FORMAT({$wrappedExpression}, '%x-W%v')",
                self::Month => "DATE_FORMAT({$wrappedExpression}, '%Y-%m')",
                self::Quarter => "CONCAT(YEAR({$wrappedExpression}), '-Q', QUARTER({$wrappedExpression}))",
                self::Year => "DATE_FORMAT({$wrappedExpression}, '%Y')",
            },
            default => match ($this) {
                self::Day => "strftime('%Y-%m-%d', {$wrappedExpression})",
                self::Week => "printf('%s-W%02d', strftime('%Y', date({$wrappedExpression}, '-6 days', 'weekday 1', '+3 days')), (CAST(strftime('%j', date({$wrappedExpression}, '-6 days', 'weekday 1', '+3 days')) AS INTEGER) - 1) / 7 + 1)",
                self::Month => "strftime('%Y-%m', {$wrappedExpression})",
                self::Quarter => "strftime('%Y', {$wrappedExpression}) || '-Q' || ((CAST(strftime('%m', {$wrappedExpression}) AS INTEGER) - 1) / 3 + 1)",
                self::Year => "strftime('%Y', {$wrappedExpression})",
            },
        };

        return "CASE WHEN {$wrappedExpression} IS NULL THEN NULL ELSE {$expr} END";
    }

    /**
     * Format a Carbon date into the canonical sortable bucket key matching sqlExpression().
     */
    public function formatKey(CarbonImmutable $date): string
    {
        return match ($this) {
            self::Day => $date->format('Y-m-d'),
            self::Week => $date->format('o-\WW'),
            self::Month => $date->format('Y-m'),
            self::Quarter => sprintf('%s-Q%d', $date->format('Y'), $date->quarter),
            self::Year => $date->format('Y'),
        };
    }

    /**
     * Format a bucket key into a human-friendly label.
     */
    public function formatLabel(string $bucketKey): string
    {
        if ($bucketKey === '' || $bucketKey === '__TABULA_NULL__') {
            return 'Unassigned';
        }

        try {
            return match ($this) {
                self::Day => CarbonImmutable::createFromFormat('!Y-m-d', $bucketKey, 'UTC')?->format('M j, Y') ?? $bucketKey,
                self::Month => CarbonImmutable::createFromFormat('!Y-m', $bucketKey, 'UTC')?->format('M Y') ?? $bucketKey,
                self::Quarter => preg_match('/^(\d{4})-Q([1-4])$/', $bucketKey, $matches) === 1
                    ? "Q{$matches[2]} {$matches[1]}"
                    : $bucketKey,
                default => $bucketKey,
            };
        } catch (Throwable) {
            return $bucketKey;
        }
    }
}
