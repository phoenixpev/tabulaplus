<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Visibility scope of an import mapping profile.
 */
enum ImportProfileVisibility: string
{
    case Personal = 'personal';
    case Team = 'team';
    case Preset = 'preset';
}
