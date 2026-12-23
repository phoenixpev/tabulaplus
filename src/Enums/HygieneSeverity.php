<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Severity level assigned to a data-hygiene rule and its detected issues.
 */
enum HygieneSeverity: string
{
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';

    public function rank(): int
    {
        return match ($this) {
            self::Info => 1,
            self::Warning => 2,
            self::Error => 3,
        };
    }

    public static function max(self $a, self $b): self
    {
        return $b->rank() > $a->rank() ? $b : $a;
    }
}
