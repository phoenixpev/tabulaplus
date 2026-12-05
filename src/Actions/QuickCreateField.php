<?php

declare(strict_types=1);

namespace Tabula\Actions;

/**
 * Field definition for inline QuickCreateConfig rows.
 */
class QuickCreateField extends ActionField
{
    public static function money(string $name, ?string $label = null): static
    {
        return new static($name, 'number', $label);
    }
}
