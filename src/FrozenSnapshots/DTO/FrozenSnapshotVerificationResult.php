<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\DTO;

use Carbon\CarbonImmutable;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;

/**
 * Cryptographic integrity check result for a frozen snapshot envelope, blob, and attestation chain.
 */
final readonly class FrozenSnapshotVerificationResult
{
    public function __construct(
        public FrozenSnapshotIntegrityStatus $status,
        public CarbonImmutable $checkedAt,
        public ?string $reason = null,
    ) {}

    public function isVerified(): bool
    {
        return $this->status === FrozenSnapshotIntegrityStatus::Verified;
    }

    /**
     * @return array{status: string, checked_at: string, reason: string|null}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'checked_at' => $this->checkedAt->utc()->toIso8601ZuluString(),
            'reason' => $this->reason,
        ];
    }
}
