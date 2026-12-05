<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderCategory: string
{
    case Electronics = 'electronics';
    case Software = 'software';
    case Furniture = 'furniture';
    case Services = 'services';

    public function label(): string
    {
        return match ($this) {
            self::Electronics => 'Electronics',
            self::Software => 'Software',
            self::Furniture => 'Furniture',
            self::Services => 'Services',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            self::cases(),
        );
    }
}
