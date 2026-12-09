<?php

declare(strict_types=1);

namespace Tabula\Ai\Enums;

/**
 * Closed-world unary and bounded mathematical operations allowed in AI What-If simulations.
 */
enum AiWhatIfOperation: string
{
    case DiscountPercent = 'discount_percent';
    case MarkupPercent = 'markup_percent';
    case MultiplyPercent = 'multiply_percent';
    case AddConstant = 'add_constant';
    case SetConstant = 'set_constant';
    case CapMax = 'cap_max';
    case FloorMin = 'floor_min';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $op): string => $op->value, self::cases());
    }

    public function usesDisplayUnitConversion(): bool
    {
        return match ($this) {
            self::AddConstant, self::SetConstant, self::CapMax, self::FloorMin => true,
            self::DiscountPercent, self::MarkupPercent, self::MultiplyPercent => false,
        };
    }

    public function isPercentBased(): bool
    {
        return ! $this->usesDisplayUnitConversion();
    }
}
