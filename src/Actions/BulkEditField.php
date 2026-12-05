<?php

declare(strict_types=1);

namespace Tabula\Actions;

/**
 * Field definition for declarative BulkEditAction forms.
 */
class BulkEditField extends ActionField
{
    public static function boolean(string $name, ?string $label = null): static
    {
        return static::checkbox($name, $label);
    }
}
