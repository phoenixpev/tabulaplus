<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Malware / security scan lifecycle states for row attachments.
 */
enum AttachmentScanStatus: string
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Quarantined = 'quarantined';
    case Failed = 'failed';
}
