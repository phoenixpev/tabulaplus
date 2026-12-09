<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Lifecycle statuses for self-service scheduled exports and threshold alerts.
 */
enum AutomationStatus: string
{
    case Active = 'active';
    case PausedUser = 'paused_user';
    case PausedUnauthorized = 'paused_unauthorized';
    case PausedFailed = 'paused_failed';
}
