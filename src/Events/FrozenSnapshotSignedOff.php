<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an authorized signer appends an HMAC-chained sign-off attestation to a frozen snapshot.
 */
final readonly class FrozenSnapshotSignedOff
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $snapshotId,
        public string $periodLabel,
        public ?string $tenantScope,
        public string $signerId,
        public ?string $signOffRole,
        public string $status,
        public int $signOffCount,
        public int $requiredSignOffs,
    ) {}
}
