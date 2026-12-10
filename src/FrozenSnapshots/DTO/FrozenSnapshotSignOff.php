<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\DTO;

use Carbon\CarbonImmutable;

/**
 * Immutable HMAC-chained sign-off attestation entry recorded on a frozen snapshot.
 */
final readonly class FrozenSnapshotSignOff
{
    public function __construct(
        public string $id,
        public string $signerId,
        public ?string $signerType,
        public string $signerName,
        public ?string $signOffRole,
        public ?string $attestationNote,
        public CarbonImmutable $signedAt,
        public string $signingKeyId,
        public ?string $previousSignature,
        public string $attestationSignature,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            signerId: (string) ($data['signer_id'] ?? ''),
            signerType: is_string($data['signer_type'] ?? null) && $data['signer_type'] !== '' ? $data['signer_type'] : null,
            signerName: (string) ($data['signer_name'] ?? ''),
            signOffRole: is_string($data['sign_off_role'] ?? null) && $data['sign_off_role'] !== '' ? $data['sign_off_role'] : null,
            attestationNote: is_string($data['attestation_note'] ?? null) && $data['attestation_note'] !== '' ? $data['attestation_note'] : null,
            signedAt: CarbonImmutable::parse((string) ($data['signed_at'] ?? 'now'), 'UTC')->utc()->startOfSecond(),
            signingKeyId: (string) ($data['signing_key_id'] ?? ''),
            previousSignature: is_string($data['previous_signature'] ?? null) && $data['previous_signature'] !== '' ? $data['previous_signature'] : null,
            attestationSignature: (string) ($data['attestation_signature'] ?? ''),
        );
    }

    /**
     * Full persistence structure stored in sign_offs JSON column.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'signer_id' => $this->signerId,
            'signer_type' => $this->signerType,
            'signer_name' => $this->signerName,
            'sign_off_role' => $this->signOffRole,
            'attestation_note' => $this->attestationNote,
            'signed_at' => $this->signedAt->utc()->toIso8601ZuluString(),
            'signing_key_id' => $this->signingKeyId,
            'previous_signature' => $this->previousSignature,
            'attestation_signature' => $this->attestationSignature,
        ];
    }

    /**
     * Redacted public summary structure returned over HTTP.
     *
     * @return array{
     *     id: string,
     *     signer_name: string,
     *     sign_off_role: string|null,
     *     attestation_note: string|null,
     *     signed_at: string,
     * }
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'signer_name' => $this->signerName,
            'sign_off_role' => $this->signOffRole,
            'attestation_note' => $this->attestationNote,
            'signed_at' => $this->signedAt->utc()->toIso8601ZuluString(),
        ];
    }
}
