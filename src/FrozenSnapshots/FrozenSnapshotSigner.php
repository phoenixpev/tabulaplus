<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Events\FrozenSnapshotTamperDetected;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotVerificationResult;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\Security\ActorResolver;
use Tabula\Security\HmacSivCipher;
use WeakMap;

/**
 * Cryptographic sealing and verification engine using canonical JSON, SHA-256 digests, and HKDF HMAC-SHA256 signatures with key-ID rotation.
 */
final class FrozenSnapshotSigner
{
    private const int MAX_CACHE_ENTRIES = 32;

    /** @var WeakMap<Request, array<string, FrozenSnapshotVerificationResult>>|null */
    private static ?WeakMap $verificationCache = null;

    /** @var array<string, string> */
    private static array $subkeyCache = [];

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$verificationCache === null) {
            return;
        }

        if ($request === null) {
            self::$verificationCache = null;

            return;
        }

        unset(self::$verificationCache[$request]);
    }

    /**
     * Deterministic recursive key-sorted canonical JSON serialization.
     *
     * @param  array<mixed>  $data
     */
    public static function canonicalJson(array $data): string
    {
        $canonical = self::canonicalizeValue($data);

        return json_encode(
            $canonical,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );
    }

    public function activeKeyId(): string
    {
        $configured = $this->resolveConfig()?->get('tabula.frozen_snapshots.signing.active_key_id');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return 'app-primary';
    }

    public function rowFingerprint(string $tableName, string|int $rawKey, ?string $keyId = null): string
    {
        $resolvedKeyId = $keyId !== null && $keyId !== '' ? $keyId : $this->activeKeyId();
        $masterKey = $this->resolveKeyMaterial($resolvedKeyId)
            ?? throw new RuntimeException("Frozen snapshot signing key [{$resolvedKeyId}] is missing or empty.");

        $subkey = $this->deriveSubkey($masterKey, "tabula:frozen-snapshot:rowfp:v1:{$resolvedKeyId}");

        return hash_hmac('sha256', $tableName."\0".(string) $rawKey, $subkey);
    }

    public function seal(FrozenSnapshotRecord $record): FrozenSnapshotRecord
    {
        $keyId = $this->activeKeyId();
        $masterKey = $this->resolveKeyMaterial($keyId)
            ?? throw new RuntimeException("Frozen snapshot signing key [{$keyId}] is missing or empty.");

        $contentHash = $this->computeContentHash($record);
        $envelopeKey = $this->deriveSubkey($masterKey, "tabula:frozen-snapshot:envelope:v1:{$keyId}");
        $signature = hash_hmac('sha256', $contentHash, $envelopeKey);

        return $record->with([
            'contentHash' => $contentHash,
            'signingKeyId' => $keyId,
            'signature' => $signature,
        ]);
    }

    public function signAttestation(
        FrozenSnapshotRecord $record,
        string $signOffId,
        string $signerId,
        ?string $signerType,
        string $signerName,
        ?string $signOffRole,
        ?string $attestationNote,
        CarbonImmutable $signedAt,
        ?string $previousSignature,
    ): FrozenSnapshotSignOff {
        $keyId = $this->activeKeyId();
        $masterKey = $this->resolveKeyMaterial($keyId)
            ?? throw new RuntimeException("Frozen snapshot signing key [{$keyId}] is missing or empty.");

        $normalizedSignedAt = $signedAt->utc()->startOfSecond();
        $contentHash = $record->contentHash ?? $this->computeContentHash($record);
        $signOff = new FrozenSnapshotSignOff(
            id: $signOffId,
            signerId: $signerId,
            signerType: $signerType,
            signerName: $signerName,
            signOffRole: $signOffRole,
            attestationNote: $attestationNote,
            signedAt: $normalizedSignedAt,
            signingKeyId: $keyId,
            previousSignature: $previousSignature,
            attestationSignature: '',
        );

        $attestationSignature = $this->computeAttestationSignature(
            snapshotId: $record->id,
            contentHash: $contentHash,
            signOff: $signOff,
            masterKey: $masterKey,
        );

        return new FrozenSnapshotSignOff(
            id: $signOff->id,
            signerId: $signOff->signerId,
            signerType: $signOff->signerType,
            signerName: $signOff->signerName,
            signOffRole: $signOff->signOffRole,
            attestationNote: $signOff->attestationNote,
            signedAt: $signOff->signedAt,
            signingKeyId: $signOff->signingKeyId,
            previousSignature: $signOff->previousSignature,
            attestationSignature: $attestationSignature,
        );
    }

    public function verify(
        FrozenSnapshotRecord $record,
        FrozenSnapshotBlobStorage $blobs,
        bool $verifyRowStream = true,
        ?Request $request = null,
    ): FrozenSnapshotVerificationResult {
        if ($request !== null) {
            self::$verificationCache ??= new WeakMap;
            $bucket = self::$verificationCache[$request] ?? [];
            $lastSignOffSig = $record->signOffs !== []
                ? $record->signOffs[count($record->signOffs) - 1]->attestationSignature
                : '';
            $cacheKey = implode('|', [
                $record->id,
                $verifyRowStream ? '1' : '0',
                (string) spl_object_id($blobs),
                (string) ($record->contentHash ?? ''),
                (string) ($record->signature ?? ''),
                $record->status->value,
                (string) $record->requiredSignOffs,
                (string) count($record->signOffs),
                $lastSignOffSig,
                hash('sha256', self::canonicalJson($record->columnsManifest)),
                (string) ($record->updatedAt?->getTimestamp() ?? ''),
            ]);

            if (isset($bucket[$cacheKey])) {
                return $bucket[$cacheKey];
            }

            $result = $this->performVerification($record, $blobs, $verifyRowStream, $request);
            $bucket[$cacheKey] = $result;
            self::$verificationCache[$request] = $bucket;

            return $result;
        }

        return $this->performVerification($record, $blobs, $verifyRowStream, null);
    }

    public function computeContentHash(FrozenSnapshotRecord $record): string
    {
        $envelope = [
            'format_version' => $record->formatVersion,
            'snapshot_id' => $record->id,
            'tenant_scope' => $record->tenantScope,
            'scope_fingerprint' => $record->scopeFingerprint,
            'table_name' => $record->tableName,
            'period_label' => $record->periodLabel,
            'description' => $record->description,
            'frozen_at' => $record->frozenAt->utc()->toIso8601ZuluString(),
            'query_state' => $record->queryState,
            'schema_hash' => $record->schemaHash,
            'columns_fingerprint' => $record->columnsFingerprint,
            'summary_totals' => $record->summaryTotals,
            'row_count' => $record->rowCount,
            'row_stream_hash' => $record->rowStreamHash,
            'masked_mode' => $record->maskedMode,
            'created_by_actor_id' => $record->createdByActorId,
            'created_by_type' => $record->createdByType,
            'created_by_id' => $record->createdById,
            'required_sign_offs' => $record->requiredSignOffs,
            'is_permanently_locked' => $record->isPermanentlyLocked,
            'locked_until' => $record->lockedUntil?->utc()->toIso8601ZuluString(),
        ];

        return hash('sha256', self::canonicalJson($envelope));
    }

    private function performVerification(
        FrozenSnapshotRecord $record,
        FrozenSnapshotBlobStorage $blobs,
        bool $verifyRowStream,
        ?Request $request,
    ): FrozenSnapshotVerificationResult {
        $checkedAt = CarbonImmutable::now('UTC');

        if ($record->contentHash === null || $record->signature === null || $record->signingKeyId === null) {
            return new FrozenSnapshotVerificationResult(
                status: FrozenSnapshotIntegrityStatus::Unverifiable,
                checkedAt: $checkedAt,
                reason: 'snapshot_not_sealed',
            );
        }

        $expectedContentHash = $this->computeContentHash($record);

        if (! hash_equals($record->contentHash, $expectedContentHash)) {
            return $this->tampered($record, 'envelope_signature_mismatch', $checkedAt, $request);
        }

        $masterKey = $this->resolveKeyMaterial($record->signingKeyId);

        if ($masterKey === null) {
            return new FrozenSnapshotVerificationResult(
                status: FrozenSnapshotIntegrityStatus::Unverifiable,
                checkedAt: $checkedAt,
                reason: 'signing_key_missing',
            );
        }

        $envelopeKey = $this->deriveSubkey($masterKey, "tabula:frozen-snapshot:envelope:v1:{$record->signingKeyId}");
        $expectedSignature = hash_hmac('sha256', $expectedContentHash, $envelopeKey);

        if (! hash_equals($record->signature, $expectedSignature)) {
            return $this->tampered($record, 'envelope_signature_mismatch', $checkedAt, $request);
        }

        $actualColumnsFingerprint = hash('sha256', self::canonicalJson($record->columnsManifest));

        if (! hash_equals($record->columnsFingerprint, $actualColumnsFingerprint)) {
            return $this->tampered($record, 'columns_manifest_mismatch', $checkedAt, $request);
        }

        if (! $blobs->exists($record->storagePath)) {
            return new FrozenSnapshotVerificationResult(
                status: FrozenSnapshotIntegrityStatus::Unverifiable,
                checkedAt: $checkedAt,
                reason: 'blob_missing',
            );
        }

        $stream = $blobs->readStream($record->storagePath);

        if (! is_resource($stream)) {
            return new FrozenSnapshotVerificationResult(
                status: FrozenSnapshotIntegrityStatus::Unverifiable,
                checkedAt: $checkedAt,
                reason: 'blob_missing',
            );
        }

        $blobCheck = $this->verifyBlobStream($stream, $record, $verifyRowStream);

        if ($blobCheck !== null) {
            return $this->tampered($record, $blobCheck, $checkedAt, $request);
        }

        $expectedPreviousSig = null;

        foreach ($record->signOffs as $signOff) {
            if ($signOff->previousSignature !== $expectedPreviousSig) {
                return $this->tampered($record, 'attestation_chain_mismatch', $checkedAt, $request);
            }

            $signOffMasterKey = $this->resolveKeyMaterial($signOff->signingKeyId);

            if ($signOffMasterKey === null) {
                return new FrozenSnapshotVerificationResult(
                    status: FrozenSnapshotIntegrityStatus::Unverifiable,
                    checkedAt: $checkedAt,
                    reason: 'signing_key_missing',
                );
            }

            $expectedAttestationSig = $this->computeAttestationSignature(
                snapshotId: $record->id,
                contentHash: $expectedContentHash,
                signOff: $signOff,
                masterKey: $signOffMasterKey,
            );

            if (! hash_equals($signOff->attestationSignature, $expectedAttestationSig)) {
                return $this->tampered($record, 'attestation_chain_mismatch', $checkedAt, $request);
            }

            $expectedPreviousSig = $signOff->attestationSignature;
        }

        if ($record->status === FrozenSnapshotStatus::SignedOff && count($record->signOffs) < $record->requiredSignOffs) {
            return $this->tampered($record, 'sign_off_quorum_mismatch', $checkedAt, $request);
        }

        if ($record->status === FrozenSnapshotStatus::PartiallySigned && $record->signOffs === []) {
            return $this->tampered($record, 'sign_off_quorum_mismatch', $checkedAt, $request);
        }

        if ($record->status === FrozenSnapshotStatus::Ready && $record->signOffs !== []) {
            return $this->tampered($record, 'sign_off_quorum_mismatch', $checkedAt, $request);
        }

        return new FrozenSnapshotVerificationResult(
            status: FrozenSnapshotIntegrityStatus::Verified,
            checkedAt: $checkedAt,
            reason: null,
        );
    }

    /**
     * @param  resource  $stream
     */
    private function verifyBlobStream(mixed $stream, FrozenSnapshotRecord $record, bool $verifyRowStream): ?string
    {
        $blobHashCtx = hash_init('sha256');
        $rowStreamHashCtx = $verifyRowStream ? hash_init('sha256') : null;
        $inflateCtx = ($verifyRowStream && $record->compression === 'gzip') ? inflate_init(ZLIB_ENCODING_GZIP) : null;
        $inflateFailed = false;
        $lineCount = 0;
        $trailingNonEmpty = false;

        try {
            if ($inflateCtx === false) {
                $inflateFailed = true;
            }

            while (! feof($stream)) {
                $chunk = fread($stream, 65536);

                if ($chunk === false) {
                    return 'blob_hash_mismatch';
                }

                if ($chunk === '') {
                    continue;
                }

                hash_update($blobHashCtx, $chunk);

                if (! $verifyRowStream || $rowStreamHashCtx === null) {
                    continue;
                }

                if ($record->compression === 'gzip') {
                    if ($inflateCtx !== null && $inflateCtx !== false && ! $inflateFailed) {
                        $decompressed = @inflate_add($inflateCtx, $chunk, ZLIB_NO_FLUSH);

                        if ($decompressed === false) {
                            $inflateFailed = true;
                        } elseif ($decompressed !== '') {
                            hash_update($rowStreamHashCtx, $decompressed);
                            $lineCount += substr_count($decompressed, "\n");
                            $trailingNonEmpty = ! str_ends_with($decompressed, "\n");
                        }
                    }
                } else {
                    hash_update($rowStreamHashCtx, $chunk);
                    $lineCount += substr_count($chunk, "\n");
                    $trailingNonEmpty = ! str_ends_with($chunk, "\n");
                }
            }

            if ($verifyRowStream && $rowStreamHashCtx !== null && $record->compression === 'gzip' && $inflateCtx !== null && $inflateCtx !== false && ! $inflateFailed) {
                $finalChunk = @inflate_add($inflateCtx, '', ZLIB_FINISH);

                if ($finalChunk === false) {
                    $inflateFailed = true;
                } elseif ($finalChunk !== '') {
                    hash_update($rowStreamHashCtx, $finalChunk);
                    $lineCount += substr_count($finalChunk, "\n");
                    $trailingNonEmpty = ! str_ends_with($finalChunk, "\n");
                }
            }
        } finally {
            fclose($stream);
        }

        $actualBlobSha256 = hash_final($blobHashCtx);

        if ($record->blobSha256 === null || ! hash_equals($record->blobSha256, $actualBlobSha256)) {
            return 'blob_hash_mismatch';
        }

        if (! $verifyRowStream || $rowStreamHashCtx === null) {
            return null;
        }

        if ($inflateFailed) {
            return 'row_stream_hash_mismatch';
        }

        $actualRowStreamHash = hash_final($rowStreamHashCtx);

        if ($record->rowStreamHash === null || ! hash_equals($record->rowStreamHash, $actualRowStreamHash)) {
            return 'row_stream_hash_mismatch';
        }

        if ($trailingNonEmpty) {
            $lineCount++;
        }

        if ($lineCount !== $record->rowCount) {
            return 'row_count_mismatch';
        }

        return null;
    }

    private function computeAttestationSignature(
        string $snapshotId,
        string $contentHash,
        FrozenSnapshotSignOff $signOff,
        string $masterKey,
    ): string {
        $payload = [
            $snapshotId,
            $contentHash,
            $signOff->id,
            $signOff->signerId,
            $signOff->signOffRole,
            $signOff->attestationNote,
            $signOff->signedAt->utc()->toIso8601ZuluString(),
            $signOff->previousSignature,
        ];

        $macKey = $this->deriveSubkey($masterKey, "tabula:frozen-snapshot:signoff:v1:{$signOff->signingKeyId}");

        return hash_hmac('sha256', self::canonicalJson($payload), $macKey);
    }

    private function tampered(
        FrozenSnapshotRecord $record,
        string $reason,
        CarbonImmutable $checkedAt,
        ?Request $request,
    ): FrozenSnapshotVerificationResult {
        $actorId = $request !== null ? (new ActorResolver)->resolve($request) : null;
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch(new FrozenSnapshotTamperDetected(
                tableName: $record->tableName,
                snapshotId: $record->id,
                tenantScope: $record->tenantScope,
                actorId: $actorId,
                reason: $reason,
                detectedAt: $checkedAt,
            ));
        }

        return new FrozenSnapshotVerificationResult(
            status: FrozenSnapshotIntegrityStatus::Tampered,
            checkedAt: $checkedAt,
            reason: $reason,
        );
    }

    private function resolveKeyMaterial(string $keyId): ?string
    {
        $keyring = $this->resolveKeyring();
        $raw = $keyring[$keyId] ?? null;

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return HmacSivCipher::decodeKeyMaterial($raw);
    }

    /**
     * @return array<string, string>
     */
    private function resolveKeyring(): array
    {
        $config = $this->resolveConfig();

        if ($config === null) {
            return [];
        }

        $configuredKeys = $config->get('tabula.frozen_snapshots.signing.keys', []);
        $keyring = [];

        if (is_array($configuredKeys)) {
            foreach ($configuredKeys as $id => $value) {
                if (is_string($id) && $id !== '' && is_string($value) && $value !== '') {
                    $keyring[$id] = $value;
                }
            }
        }

        if ($keyring !== []) {
            return $keyring;
        }

        $appKey = $config->get('app.key');

        if (is_string($appKey) && $appKey !== '') {
            $keyring['app-primary'] = $appKey;
        }

        $previousKeys = $config->get('app.previous_keys', []);

        if (is_string($previousKeys)) {
            $previousKeys = $previousKeys === '' ? [] : array_map('trim', explode(',', $previousKeys));
        }

        if (is_array($previousKeys)) {
            $index = 0;

            foreach ($previousKeys as $prev) {
                if (is_string($prev) && $prev !== '') {
                    $keyring["app-previous-{$index}"] = $prev;
                    $index++;
                }
            }
        }

        return $keyring;
    }

    private function deriveSubkey(string $masterKey, string $info): string
    {
        $cacheKey = $info."\0".$masterKey;

        if (isset(self::$subkeyCache[$cacheKey])) {
            return self::$subkeyCache[$cacheKey];
        }

        if (count(self::$subkeyCache) >= self::MAX_CACHE_ENTRIES) {
            $oldest = array_key_first(self::$subkeyCache);

            if ($oldest !== null) {
                unset(self::$subkeyCache[$oldest]);
            }
        }

        return self::$subkeyCache[$cacheKey] = hash_hkdf('sha256', $masterKey, 32, $info);
    }

    private static function canonicalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalizeValue(...), $value);
        }

        $normalized = [];

        foreach ($value as $k => $v) {
            $normalized[(string) $k] = self::canonicalizeValue($v);
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $config = $container->make('config');

        return $config instanceof ConfigRepository ? $config : null;
    }
}
