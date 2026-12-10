<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Enums;

/**
 * Runtime cryptographic verification outcome for a frozen snapshot envelope and blob.
 */
enum FrozenSnapshotIntegrityStatus: string
{
    case Verified = 'verified';
    case Tampered = 'tampered';
    case Unverifiable = 'unverifiable';
}
