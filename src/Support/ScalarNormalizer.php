<?php

declare(strict_types=1);

namespace Tabula\Support;

use BackedEnum;
use Stringable;
use UnitEnum;

/**
 * Shared enum, Stringable, and scalar normalization helpers.
 *
 * @internal
 */
final class ScalarNormalizer
{
    public static function enumValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value;
    }

    public static function toNullableString(mixed $value, bool $allowBool = true): ?string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_scalar($value) && ($allowBool || ! is_bool($value))) {
            return (string) $value;
        }

        return null;
    }

    public static function toString(mixed $value, bool $allowBool = true): string
    {
        return self::toNullableString($value, $allowBool) ?? '';
    }
}
