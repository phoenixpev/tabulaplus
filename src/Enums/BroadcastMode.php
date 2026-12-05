<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Live Broadcast update handling modes for Echo/Reverb table subscriptions.
 */
enum BroadcastMode: string
{
    case Banner = 'banner';
    case AutoRefresh = 'auto_refresh';
    case PatchRow = 'patch_row';
}
