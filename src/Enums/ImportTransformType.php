<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Closed allowlist of safe, deterministic, zero-eval cell transform operations for import mapping profiles.
 */
enum ImportTransformType: string
{
    case Trim = 'trim';
    case Lowercase = 'lowercase';
    case Uppercase = 'uppercase';
    case Titlecase = 'titlecase';
    case RegexReplace = 'regex_replace';
    case DefaultIfEmpty = 'default_if_empty';
    case ParseNumber = 'parse_number';
    case ParseBoolean = 'parse_boolean';
    case FormatDate = 'format_date';
    case MapValues = 'map_values';
    case SplitDelimiter = 'split_delimiter';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $type): string => $type->value,
            self::cases(),
        );
    }
}
