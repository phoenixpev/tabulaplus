<?php

declare(strict_types=1);

namespace Tabula\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched immediately whenever cryptographic integrity verification detects envelope, blob, or attestation tampering.
 */
final readonly class FrozenSnapshotTamperDetected
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public ?string $tenantScope,
        public ?string $actorId,
        public string $reason,
        public CarbonImmutable $detectedAt,
    ) {}
}
