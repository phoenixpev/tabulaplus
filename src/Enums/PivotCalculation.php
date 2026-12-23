<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Display calculation modes supported by PivotView cross-tab matrices.
 */
enum PivotCalculation: string
{
    case Value = 'value';
    case PercentOfRow = 'pct_row';
    case PercentOfColumn = 'pct_col';
    case PercentOfGrandTotal = 'pct_grand_total';

    public function label(): string
    {
        return match ($this) {
            self::Value => 'Values',
            self::PercentOfRow => '% of row',
            self::PercentOfColumn => '% of column',
            self::PercentOfGrandTotal => '% of grand total',
        };
    }

    public function isPercentage(): bool
    {
        return $this !== self::Value;
    }
}
