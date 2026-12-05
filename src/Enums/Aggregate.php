<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * SQL/in-memory aggregate functions supported by ChartSeries, KanbanView, and GroupSummaryResolver.
 */
enum Aggregate: string
{
    case Sum = 'sum';
    case Avg = 'avg';
    case Min = 'min';
    case Max = 'max';
    case Count = 'count';

    public function sqlFunction(): string
    {
        return match ($this) {
            self::Sum => 'SUM',
            self::Avg => 'AVG',
            self::Min => 'MIN',
            self::Max => 'MAX',
            self::Count => 'COUNT',
        };
    }
}
