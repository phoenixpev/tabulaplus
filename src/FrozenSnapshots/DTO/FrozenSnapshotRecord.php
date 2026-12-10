<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\DTO;

use Carbon\CarbonImmutable;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;

/**
 * Immutable metadata record representing a period-close frozen dataset snapshot.
 */
final readonly class FrozenSnapshotRecord
{
    /**
     * @param  array<string, mixed>  $queryState
     * @param  list<array<string, mixed>>  $columnsManifest
     * @param  array<string, mixed>  $summaryTotals
     * @param  list<FrozenSnapshotSignOff>  $signOffs
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public ?string $tenantScope,
        public ?string $scopeFingerprint,
        public string $periodLabel,
        public ?string $description,
        public FrozenSnapshotStatus $status,
        public CarbonImmutable $frozenAt,
        public array $queryState,
        public string $schemaHash,
        public string $columnsFingerprint,
        public array $columnsManifest,
        public array $summaryTotals,
        public int $rowCount,
        public string $maskedMode,
        public string $storageDisk,
        public string $storagePath,
        public string $compression,
        public int $blobSizeBytes,
        public ?string $blobSha256,
        public int $formatVersion = 1,
        public ?string $rowStreamHash = null,
        public ?string $contentHash = null,
        public ?string $signingKeyId = null,
        public ?string $signature = null,
        public ?string $createdByActorId = null,
        public ?string $createdByType = null,
        public ?string $createdById = null,
        public ?string $createdByName = null,
        public int $requiredSignOffs = 1,
        public array $signOffs = [],
        public ?CarbonImmutable $signedOffAt = null,
        public bool $isPermanentlyLocked = false,
        public ?CarbonImmutable $lockedUntil = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?string $errorMessage = null,
        public ?CarbonImmutable $createdAt = null,
        public ?CarbonImmutable $updatedAt = null,
    ) {}

    public function isLocked(?CarbonImmutable $now = null): bool
    {
        if ($this->isPermanentlyLocked) {
            return true;
        }

        if ($this->lockedUntil === null) {
            return false;
        }

        $ref = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return $this->lockedUntil->utc()->gt($ref);
    }

    /**
     * Return a new immutable copy with overridden properties.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides): self
    {
        return new self(
            id: array_key_exists('id', $overrides) ? (string) $overrides['id'] : $this->id,
            tableName: array_key_exists('tableName', $overrides) ? (string) $overrides['tableName'] : $this->tableName,
            tenantScope: array_key_exists('tenantScope', $overrides) ? $overrides['tenantScope'] : $this->tenantScope,
            scopeFingerprint: array_key_exists('scopeFingerprint', $overrides) ? $overrides['scopeFingerprint'] : $this->scopeFingerprint,
            periodLabel: array_key_exists('periodLabel', $overrides) ? (string) $overrides['periodLabel'] : $this->periodLabel,
            description: array_key_exists('description', $overrides) ? $overrides['description'] : $this->description,
            status: array_key_exists('status', $overrides) ? $overrides['status'] : $this->status,
            frozenAt: array_key_exists('frozenAt', $overrides) ? $overrides['frozenAt'] : $this->frozenAt,
            queryState: array_key_exists('queryState', $overrides) ? $overrides['queryState'] : $this->queryState,
            schemaHash: array_key_exists('schemaHash', $overrides) ? (string) $overrides['schemaHash'] : $this->schemaHash,
            columnsFingerprint: array_key_exists('columnsFingerprint', $overrides) ? (string) $overrides['columnsFingerprint'] : $this->columnsFingerprint,
            columnsManifest: array_key_exists('columnsManifest', $overrides) ? $overrides['columnsManifest'] : $this->columnsManifest,
            summaryTotals: array_key_exists('summaryTotals', $overrides) ? $overrides['summaryTotals'] : $this->summaryTotals,
            rowCount: array_key_exists('rowCount', $overrides) ? (int) $overrides['rowCount'] : $this->rowCount,
            maskedMode: array_key_exists('maskedMode', $overrides) ? (string) $overrides['maskedMode'] : $this->maskedMode,
            storageDisk: array_key_exists('storageDisk', $overrides) ? (string) $overrides['storageDisk'] : $this->storageDisk,
            storagePath: array_key_exists('storagePath', $overrides) ? (string) $overrides['storagePath'] : $this->storagePath,
            compression: array_key_exists('compression', $overrides) ? (string) $overrides['compression'] : $this->compression,
            blobSizeBytes: array_key_exists('blobSizeBytes', $overrides) ? (int) $overrides['blobSizeBytes'] : $this->blobSizeBytes,
            blobSha256: array_key_exists('blobSha256', $overrides) ? $overrides['blobSha256'] : $this->blobSha256,
            formatVersion: array_key_exists('formatVersion', $overrides) ? (int) $overrides['formatVersion'] : $this->formatVersion,
            rowStreamHash: array_key_exists('rowStreamHash', $overrides) ? $overrides['rowStreamHash'] : $this->rowStreamHash,
            contentHash: array_key_exists('contentHash', $overrides) ? $overrides['contentHash'] : $this->contentHash,
            signingKeyId: array_key_exists('signingKeyId', $overrides) ? $overrides['signingKeyId'] : $this->signingKeyId,
            signature: array_key_exists('signature', $overrides) ? $overrides['signature'] : $this->signature,
            createdByActorId: array_key_exists('createdByActorId', $overrides) ? $overrides['createdByActorId'] : $this->createdByActorId,
            createdByType: array_key_exists('createdByType', $overrides) ? $overrides['createdByType'] : $this->createdByType,
            createdById: array_key_exists('createdById', $overrides) ? $overrides['createdById'] : $this->createdById,
            createdByName: array_key_exists('createdByName', $overrides) ? $overrides['createdByName'] : $this->createdByName,
            requiredSignOffs: array_key_exists('requiredSignOffs', $overrides) ? (int) $overrides['requiredSignOffs'] : $this->requiredSignOffs,
            signOffs: array_key_exists('signOffs', $overrides) ? $overrides['signOffs'] : $this->signOffs,
            signedOffAt: array_key_exists('signedOffAt', $overrides) ? $overrides['signedOffAt'] : $this->signedOffAt,
            isPermanentlyLocked: array_key_exists('isPermanentlyLocked', $overrides) ? (bool) $overrides['isPermanentlyLocked'] : $this->isPermanentlyLocked,
            lockedUntil: array_key_exists('lockedUntil', $overrides) ? $overrides['lockedUntil'] : $this->lockedUntil,
            expiresAt: array_key_exists('expiresAt', $overrides) ? $overrides['expiresAt'] : $this->expiresAt,
            errorMessage: array_key_exists('errorMessage', $overrides) ? $overrides['errorMessage'] : $this->errorMessage,
            createdAt: array_key_exists('createdAt', $overrides) ? $overrides['createdAt'] : $this->createdAt,
            updatedAt: array_key_exists('updatedAt', $overrides) ? $overrides['updatedAt'] : $this->updatedAt,
        );
    }

    /**
     * Serialize public summary payload while stripping internal storage paths, actor IDs, and full MAC signatures.
     *
     * @return array<string, mixed>
     */
    public function toSummaryArray(
        bool $canSignOff,
        bool $canDelete,
        bool $includeQueryState = false,
        ?CarbonImmutable $now = null,
    ): array {
        $locked = $this->isLocked($now);
        $summary = [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'period_label' => $this->periodLabel,
            'description' => $this->description,
            'status' => $this->status->value,
            'frozen_at' => $this->frozenAt->utc()->toIso8601ZuluString(),
            'row_count' => $this->rowCount,
            'blob_size_bytes' => $this->blobSizeBytes,
            'compression' => $this->compression,
            'masked_mode' => $this->maskedMode,
            'content_hash' => $this->contentHash,
            'signing_key_id' => $this->signingKeyId,
            'signature_fingerprint' => $this->signature !== null && $this->signature !== ''
                ? substr($this->signature, 0, 16)
                : null,
            'created_by_name' => $this->createdByName,
            'required_sign_offs' => $this->requiredSignOffs,
            'sign_offs' => array_map(
                static fn (FrozenSnapshotSignOff $signOff): array => $signOff->toPublicArray(),
                $this->signOffs,
            ),
            'signed_off_at' => $this->signedOffAt?->utc()->toIso8601ZuluString(),
            'is_permanently_locked' => $this->isPermanentlyLocked,
            'locked_until' => $this->lockedUntil?->utc()->toIso8601ZuluString(),
            'is_locked' => $locked,
            'can_sign_off' => $canSignOff && $this->status->isSignable(),
            'can_delete' => $canDelete && ! $locked,
            'error_message' => $this->errorMessage,
        ];

        if ($includeQueryState) {
            $summary['query_state'] = $this->queryState;
        }

        return $summary;
    }

    /**
     * Validate invariants and return an updated immutable copy with the appended sign-off attestation.
     */
    public function withAppendedSignOff(
        FrozenSnapshotSignOff $signOff,
        bool $distinctRoles = false,
        bool $allowAdditionalSignOffs = true,
        ?CarbonImmutable $now = null,
    ): self {
        if (! $this->status->isSignable()) {
            throw FrozenSnapshotConflictException::notReady($this->status);
        }

        if (! $allowAdditionalSignOffs && $this->status === FrozenSnapshotStatus::SignedOff) {
            throw FrozenSnapshotConflictException::signOffClosed();
        }

        $expectedPrevious = $this->signOffs !== []
            ? $this->signOffs[count($this->signOffs) - 1]->attestationSignature
            : null;

        if ($signOff->previousSignature !== $expectedPrevious) {
            throw FrozenSnapshotConflictException::concurrentSignOffConflict();
        }

        foreach ($this->signOffs as $existing) {
            if ($existing->signerId === $signOff->signerId) {
                throw FrozenSnapshotConflictException::duplicateSignOff();
            }

            if ($distinctRoles && $signOff->signOffRole !== null && $existing->signOffRole === $signOff->signOffRole) {
                throw FrozenSnapshotConflictException::duplicateSignOffRole($signOff->signOffRole);
            }
        }

        $signOffs = $this->signOffs;
        $signOffs[] = $signOff;

        $computedStatus = ($this->status === FrozenSnapshotStatus::SignedOff || count($signOffs) >= $this->requiredSignOffs)
            ? FrozenSnapshotStatus::SignedOff
            : FrozenSnapshotStatus::PartiallySigned;

        $signedOffAt = $this->signedOffAt;

        if ($computedStatus === FrozenSnapshotStatus::SignedOff && $signedOffAt === null) {
            $signedOffAt = $signOff->signedAt;
        }

        return $this->with([
            'status' => $computedStatus,
            'signOffs' => $signOffs,
            'signedOffAt' => $signedOffAt,
            'updatedAt' => $now ?? CarbonImmutable::now('UTC')->startOfSecond(),
        ]);
    }
}
