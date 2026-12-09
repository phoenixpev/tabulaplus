<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Scalar and period-over-period delta comparison operators for table threshold alerts.
 */
enum AlertOperator: string
{
    case Gt = 'gt';
    case Gte = 'gte';
    case Lt = 'lt';
    case Lte = 'lte';
    case Eq = 'eq';
    case Neq = 'neq';
    case DeltaGt = 'delta_gt';
    case DeltaLt = 'delta_lt';
    case DeltaPctGt = 'delta_pct_gt';
    case DeltaPctLt = 'delta_pct_lt';

    public function isDelta(): bool
    {
        return match ($this) {
            self::DeltaGt, self::DeltaLt, self::DeltaPctGt, self::DeltaPctLt => true,
            default => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function scalars(): array
    {
        return [
            self::Gt,
            self::Gte,
            self::Lt,
            self::Lte,
            self::Eq,
            self::Neq,
        ];
    }

    /**
     * @return list<self>
     */
    public static function deltas(): array
    {
        return [
            self::DeltaGt,
            self::DeltaLt,
            self::DeltaPctGt,
            self::DeltaPctLt,
        ];
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }

    public function label(): string
    {
        return match ($this) {
            self::Gt => '>',
            self::Gte => '>=',
            self::Lt => '<',
            self::Lte => '<=',
            self::Eq => '=',
            self::Neq => '!=',
            self::DeltaGt => 'delta >',
            self::DeltaLt => 'delta <',
            self::DeltaPctGt => 'delta % >',
            self::DeltaPctLt => 'delta % <',
        };
    }
}
