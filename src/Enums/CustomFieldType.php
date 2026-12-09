<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Supported tenant-defined custom field value types.
 */
enum CustomFieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Money = 'money';
    case Boolean = 'boolean';
    case Date = 'date';
    case Select = 'select';
    case MultiSelect = 'multiselect';
}
