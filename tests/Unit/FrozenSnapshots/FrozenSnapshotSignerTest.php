<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Tabula\Events\FrozenSnapshotTamperDetected;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\FrozenSnapshots\Storage\ArrayFrozenSnapshotBlobStorage;
use Tabula\Tests\TestCase;

final class FrozenSnapshotSignerTest extends TestCase
{
    private function makeSigner(): FrozenSnapshotSigner
    {
        return new FrozenSnapshotSigner;
    }

    /**
     * @return array{0: FrozenSnapshotRecord, 1: ArrayFrozenSnapshotBlobStorage}
     */
    private function createSealedSnapshot(
        string $compression = 'gzip',
        int $rowCount = 2,
    ): array {
        $blobs = new ArrayFrozenSnapshotBlobStorage;
        $signer = $this->makeSigner();
        $lines = [
            FrozenSnapshotSigner::canonicalJson([
                '_idx' => 0,
                '_ref' => 'INV-100',
                '_row_fp' => $signer->rowFingerprint('invoices', 1),
                '_tone' => null,
                'cells' => ['invoice_number' => 'INV-100', 'total' => 100.5],
                '_component_props' => [],
                '_cell_meta' => [],
            ])."\n",
            FrozenSnapshotSigner::canonicalJson([
                '_idx' => 1,
                '_ref' => 'INV-101',
                '_row_fp' => $signer->rowFingerprint('invoices', 2),
                '_tone' => 'warning',
                'cells' => ['invoice_number' => 'INV-101', 'total' => 250.0],
                '_component_props' => [],
                '_cell_meta' => [],
            ])."\n",
        ];

        $rawNdjson = $rowCount === 0 ? '' : implode('', array_slice($lines, 0, $rowCount));
        $rowStreamHash = hash('sha256', $rawNdjson);
        $blobPayload = $compression === 'gzip' ? (string) gzencode($rawNdjson) : $rawNdjson;
        $blobSha256 = hash('sha256', $blobPayload);

        $stream = fopen('php://temp', 'w+b');
        $this->assertNotFalse($stream);
        fwrite($stream, $blobPayload);
        $blobs->writeStream('snapshots/test.ndjson', $stream);
        fclose($stream);

        $frozenAt = CarbonImmutable::parse('2026-09-30T23:59:59Z', 'UTC');
        $columnsManifest = [
            ['key' => 'invoice_number', 'label' => 'Invoice #', 'sortable' => true],
            ['key' => 'total', 'label' => 'Total', 'sortable' => true],
        ];
        $record = new FrozenSnapshotRecord(
            id: '01JQPZ5S9T8G2F3W4K5M6N7P8Q',
            tableName: 'invoices',
            tenantScope: 'tenant-1',
            scopeFingerprint: null,
            periodLabel: 'Q3 2026 Close',
            description: 'Month-end close ledger',
            status: FrozenSnapshotStatus::Ready,
            frozenAt: $frozenAt,
            queryState: ['search' => '', 'filters' => ['status' => 'posted']],
            schemaHash: str_repeat('a', 64),
            columnsFingerprint: hash('sha256', FrozenSnapshotSigner::canonicalJson($columnsManifest)),
            columnsManifest: $columnsManifest,
            summaryTotals: ['total' => [['key' => 'sum', 'label' => 'Total', 'value' => 350.5]]],
            rowCount: $rowCount,
            maskedMode: 'redacted',
            storageDisk: 'array',
            storagePath: 'snapshots/test.ndjson',
            compression: $compression,
            blobSizeBytes: strlen($blobPayload),
            blobSha256: $blobSha256,
            formatVersion: 1,
            rowStreamHash: $rowStreamHash,
        );

        return [$signer->seal($record), $blobs];
    }

    public function test_canonical_json_is_key_order_invariant_and_preserves_lists(): void
    {
        $a = [
            'z' => [10.0, 'alpha/beta', 'café'],
            'a' => [
                'nested_b' => 2,
                'nested_a' => 1,
            ],
        ];
        $b = [
            'a' => [
                'nested_a' => 1,
                'nested_b' => 2,
            ],
            'z' => [10.0, 'alpha/beta', 'café'],
        ];

        $jsonA = FrozenSnapshotSigner::canonicalJson($a);
        $jsonB = FrozenSnapshotSigner::canonicalJson($b);

        $this->assertSame($jsonA, $jsonB);
        $this->assertSame('{"a":{"nested_a":1,"nested_b":2},"z":[10.0,"alpha/beta","café"]}', $jsonA);
    }

    public function test_seals_and_verifies_gzip_and_uncompressed_and_empty_blobs(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        foreach (['gzip', 'none'] as $compression) {
            foreach ([2, 0] as $rowCount) {
                [$sealed, $blobs] = $this->createSealedSnapshot($compression, $rowCount);
                $result = $this->makeSigner()->verify($sealed, $blobs, verifyRowStream: true);

                $this->assertSame(
                    FrozenSnapshotIntegrityStatus::Verified,
                    $result->status,
                    "Failed verifying compression={$compression}, rows={$rowCount}: ".($result->reason ?? 'none'),
                );
                $this->assertNull($result->reason);
                $this->assertSame('app-primary', $sealed->signingKeyId);
            }
        }
    }

    public function test_supports_explicit_keyring_and_app_previous_keys_rotation(): void
    {
        $key2026 = 'base64:'.base64_encode(random_bytes(32));
        $key2027 = 'base64:'.base64_encode(random_bytes(32));

        config()->set('tabula.frozen_snapshots.signing.keys', [
            'k2026' => $key2026,
            'k2027' => $key2027,
        ]);
        config()->set('tabula.frozen_snapshots.signing.active_key_id', 'k2026');

        [$sealed, $blobs] = $this->createSealedSnapshot();
        $this->assertSame('k2026', $sealed->signingKeyId);

        // Rotate active signing key to k2027; old k2026 snapshot must remain verifiable.
        config()->set('tabula.frozen_snapshots.signing.active_key_id', 'k2027');
        $signer = $this->makeSigner();
        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $signer->verify($sealed, $blobs)->status);

        // Remove k2026 -> snapshot becomes unverifiable with signing_key_missing.
        config()->set('tabula.frozen_snapshots.signing.keys', [
            'k2027' => $key2027,
        ]);
        $missingKeyResult = $signer->verify($sealed, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Unverifiable, $missingKeyResult->status);
        $this->assertSame('signing_key_missing', $missingKeyResult->reason);

        // Verify fallback to app.previous_keys (app-previous-0) when explicit signing.keys is empty.
        $oldAppKey = 'base64:'.base64_encode(random_bytes(32));
        $newAppKey = 'base64:'.base64_encode(random_bytes(32));
        config()->set('tabula.frozen_snapshots.signing.keys', []);
        config()->set('tabula.frozen_snapshots.signing.active_key_id', null);
        config()->set('app.key', $oldAppKey);
        [$appSealed, $appBlobs] = $this->createSealedSnapshot();

        config()->set('app.key', $newAppKey);
        config()->set('app.previous_keys', [$oldAppKey]);

        // Re-mapped snapshot recorded signingKeyId='app-primary', so with rotated primary key it fails envelope unless key ID matched 'app-previous-0'.
        $movedToPrev = $appSealed->with(['signingKeyId' => 'app-previous-0']);
        // Re-sign under app-previous-0 explicitly to verify app-previous-N decoding works via HKDF key ID isolation.
        config()->set('tabula.frozen_snapshots.signing.keys', ['app-previous-0' => $oldAppKey]);
        config()->set('tabula.frozen_snapshots.signing.active_key_id', 'app-previous-0');
        $reSignedPrev = $signer->seal($movedToPrev);
        config()->set('tabula.frozen_snapshots.signing.keys', []);
        config()->set('tabula.frozen_snapshots.signing.active_key_id', null);

        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $signer->verify($reSignedPrev, $appBlobs)->status);
    }

    public function test_detects_missing_blob_corrupt_blob_and_envelope_tampering_and_dispatches_event(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Event::fake([FrozenSnapshotTamperDetected::class]);

        [$sealed, $blobs] = $this->createSealedSnapshot();
        $signer = $this->makeSigner();

        // Envelope field tampering (periodLabel / summaryTotals) -> Tampered + event.
        $tamperedLabel = $sealed->with(['periodLabel' => 'Q3 Altered']);
        $resLabel = $signer->verify($tamperedLabel, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $resLabel->status);
        $this->assertSame('envelope_signature_mismatch', $resLabel->reason);

        $tamperedSummary = $sealed->with(['summaryTotals' => ['total' => [['key' => 'sum', 'value' => 999999]]]]);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($tamperedSummary, $blobs)->status);

        // Unsealed record -> Unverifiable.
        $unsealed = $sealed->with(['signature' => null]);
        $resUnsealed = $signer->verify($unsealed, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Unverifiable, $resUnsealed->status);
        $this->assertSame('snapshot_not_sealed', $resUnsealed->reason);

        // Corrupt blob bytes -> Tampered.
        $blobs->corruptBlob($sealed->storagePath);
        $resCorrupt = $signer->verify($sealed, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $resCorrupt->status);
        $this->assertSame('blob_hash_mismatch', $resCorrupt->reason);

        // Missing blob -> Unverifiable (not Tampered).
        $blobs->delete($sealed->storagePath);
        $resMissing = $signer->verify($sealed, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Unverifiable, $resMissing->status);
        $this->assertSame('blob_missing', $resMissing->reason);

        Event::assertDispatched(FrozenSnapshotTamperDetected::class, 3);
    }

    public function test_sign_off_attestation_hmac_chain_detects_edits_and_reordering(): void
    {
        $k1 = 'base64:'.base64_encode(random_bytes(32));
        $k2 = 'base64:'.base64_encode(random_bytes(32));
        config()->set('tabula.frozen_snapshots.signing.keys', ['k1' => $k1, 'k2' => $k2]);
        config()->set('tabula.frozen_snapshots.signing.active_key_id', 'k1');

        [$sealedBase, $blobs] = $this->createSealedSnapshot();
        $signer = $this->makeSigner();
        $sealed = $signer->seal($sealedBase->with(['requiredSignOffs' => 2]));

        $sign1 = $signer->signAttestation(
            record: $sealed,
            signOffId: '01J1',
            signerId: 'user:10',
            signerType: 'User',
            signerName: 'Controller',
            signOffRole: 'controller',
            attestationNote: 'GL tied out',
            signedAt: CarbonImmutable::parse('2026-10-01T09:00:00Z', 'UTC'),
            previousSignature: null,
        );

        config()->set('tabula.frozen_snapshots.signing.active_key_id', 'k2');
        $sign2 = $signer->signAttestation(
            record: $sealed,
            signOffId: '01J2',
            signerId: 'user:20',
            signerType: 'User',
            signerName: 'CFO',
            signOffRole: 'cfo',
            attestationNote: 'Final CFO sign-off',
            signedAt: CarbonImmutable::parse('2026-10-01T10:00:00Z', 'UTC'),
            previousSignature: $sign1->attestationSignature,
        );

        $signedRecord = $sealed->with([
            'status' => FrozenSnapshotStatus::SignedOff,
            'signOffs' => [$sign1, $sign2],
        ]);

        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $signer->verify($signedRecord, $blobs)->status);

        // Alter attestation note -> Tampered.
        $editedSign1 = new FrozenSnapshotSignOff(
            id: $sign1->id,
            signerId: $sign1->signerId,
            signerType: $sign1->signerType,
            signerName: $sign1->signerName,
            signOffRole: $sign1->signOffRole,
            attestationNote: 'Tampered note',
            signedAt: $sign1->signedAt,
            signingKeyId: $sign1->signingKeyId,
            previousSignature: $sign1->previousSignature,
            attestationSignature: $sign1->attestationSignature,
        );

        $tamperedNoteRecord = $signedRecord->with(['signOffs' => [$editedSign1, $sign2]]);
        $resNote = $signer->verify($tamperedNoteRecord, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $resNote->status);
        $this->assertSame('attestation_chain_mismatch', $resNote->reason);

        // Reorder attestations -> Tampered.
        $reorderedRecord = $signedRecord->with(['signOffs' => [$sign2, $sign1]]);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($reorderedRecord, $blobs)->status);
    }

    public function test_request_weakmap_memoization_and_flush_behaviour(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Event::fake([FrozenSnapshotTamperDetected::class]);

        [$sealed, $blobs] = $this->createSealedSnapshot();
        $signer = $this->makeSigner();
        $blobs->corruptBlob($sealed->storagePath);

        $req1 = Request::create('/invoices/frozen-snapshots/'.$sealed->id);
        $req2 = Request::create('/invoices/frozen-snapshots/'.$sealed->id);

        // Same request memoizes the verification result and only emits event once.
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($sealed, $blobs, true, $req1)->status);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($sealed, $blobs, true, $req1)->status);
        Event::assertDispatched(FrozenSnapshotTamperDetected::class, 1);

        // Flushing req1 or using req2 re-runs verification.
        FrozenSnapshotSigner::flushRequestCache($req1);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($sealed, $blobs, true, $req1)->status);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($sealed, $blobs, true, $req2)->status);
        Event::assertDispatched(FrozenSnapshotTamperDetected::class, 3);
    }

    public function test_detects_columns_manifest_creator_and_quorum_status_tampering(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Event::fake([FrozenSnapshotTamperDetected::class]);

        [$sealed, $blobs] = $this->createSealedSnapshot();
        $signer = $this->makeSigner();

        // 1. Mutating columns_manifest directly without touching columns_fingerprint -> columns_manifest_mismatch.
        $tamperedManifest = $sealed->with([
            'columnsManifest' => [
                ['key' => 'invoice_number', 'label' => 'Altered Label', 'sortable' => true],
                ['key' => 'total', 'label' => 'Total', 'sortable' => true, 'masked' => false],
            ],
        ]);
        $manifestRes = $signer->verify($tamperedManifest, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $manifestRes->status);
        $this->assertSame('columns_manifest_mismatch', $manifestRes->reason);

        // 2. Clearing/mutating creator identity or required_sign_offs -> envelope_signature_mismatch.
        $sealedWithCreator = $signer->seal($sealed->with([
            'createdByActorId' => 'user:1',
            'createdByType' => 'User',
            'createdById' => '1',
            'requiredSignOffs' => 2,
        ]));
        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $signer->verify($sealedWithCreator, $blobs)->status);

        $clearedCreator = $sealedWithCreator->with(['createdById' => null, 'createdByActorId' => null]);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($clearedCreator, $blobs)->status);
        $this->assertSame('envelope_signature_mismatch', $signer->verify($clearedCreator, $blobs)->reason);

        $loweredQuorum = $sealedWithCreator->with(['requiredSignOffs' => 1]);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $signer->verify($loweredQuorum, $blobs)->status);

        // 3. Forging status=signed_off without meeting required_sign_offs -> sign_off_quorum_mismatch.
        $forgedSignedOff = $sealedWithCreator->with(['status' => FrozenSnapshotStatus::SignedOff]);
        $quorumRes = $signer->verify($forgedSignedOff, $blobs);
        $this->assertSame(FrozenSnapshotIntegrityStatus::Tampered, $quorumRes->status);
        $this->assertSame('sign_off_quorum_mismatch', $quorumRes->reason);

        // 4. Forging status=partially_signed with zero attestations -> sign_off_quorum_mismatch.
        $forgedPartial = $sealedWithCreator->with(['status' => FrozenSnapshotStatus::PartiallySigned]);
        $this->assertSame('sign_off_quorum_mismatch', $signer->verify($forgedPartial, $blobs)->reason);

        // 5. Forging status=ready when attestations are present -> sign_off_quorum_mismatch.
        $att = $signer->signAttestation(
            record: $sealedWithCreator,
            signOffId: '01JTEST',
            signerId: 'user:2',
            signerType: 'User',
            signerName: 'Checker',
            signOffRole: 'controller',
            attestationNote: null,
            signedAt: CarbonImmutable::parse('2026-10-01T00:00:00Z', 'UTC'),
            previousSignature: null,
        );
        $forgedReady = $sealedWithCreator->with([
            'status' => FrozenSnapshotStatus::Ready,
            'signOffs' => [$att],
        ]);
        $this->assertSame('sign_off_quorum_mismatch', $signer->verify($forgedReady, $blobs)->reason);
    }
}
