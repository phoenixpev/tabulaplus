<?php

declare(strict_types=1);

namespace Tabula\Ai\Enums;

/**
 * Closed status enum for read-only AI dry-run impact previews.
 */
enum AiImpactPreviewStatus: string
{
    case Ready = 'ready';
    case Redacted = 'redacted';
    case Timeout = 'timeout';
    case Unavailable = 'unavailable';
}
