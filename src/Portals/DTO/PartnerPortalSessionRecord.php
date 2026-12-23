<?php

declare(strict_types=1);

namespace Tabula\Portals\DTO;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Immutable partner portal session record storing only a SHA-256 hash of the raw tb_ps_* cookie token.
 */
final readonly class PartnerPortalSessionRecord
{
    public function __construct(
        public string $id,
        public string $grantId,
        public string $sessionTokenHash,
        public ?string $ipHash,
        public ?string $userAgentHash,
        public CarbonImmutable $expiresAt,
        public ?CarbonImmutable $revokedAt,
        public ?CarbonImmutable $lastSeenAt,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/', $this->sessionTokenHash) !== 1) {
            throw new InvalidArgumentException('Partner portal sessionTokenHash must be a 64-character lowercase SHA-256 hex digest.');
        }

        if ($this->id === '') {
            throw new InvalidArgumentException('Partner portal session id must not be empty.');
        }

        if ($this->grantId === '') {
            throw new InvalidArgumentException('Partner portal session grantId must not be empty.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'grantId' => $this->grantId,
            'sessionTokenHash' => '[redacted]',
            'ipHash' => $this->ipHash,
            'userAgentHash' => $this->userAgentHash,
            'expiresAt' => $this->expiresAt->utc()->toIso8601String(),
            'revokedAt' => $this->revokedAt?->utc()->toIso8601String(),
            'lastSeenAt' => $this->lastSeenAt?->utc()->toIso8601String(),
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return $this->expiresAt->utc()->lte($clock);
    }

    public function isActive(?CarbonImmutable $now = null): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired($now);
    }

    public function withRevokedAt(CarbonImmutable $revokedAt): self
    {
        return new self(
            id: $this->id,
            grantId: $this->grantId,
            sessionTokenHash: $this->sessionTokenHash,
            ipHash: $this->ipHash,
            userAgentHash: $this->userAgentHash,
            expiresAt: $this->expiresAt,
            revokedAt: $this->revokedAt ?? $revokedAt->utc(),
            lastSeenAt: $this->lastSeenAt,
            createdAt: $this->createdAt,
            updatedAt: $revokedAt->utc(),
        );
    }

    public function withLastSeenAt(CarbonImmutable $seenAt): self
    {
        $utc = $seenAt->utc();

        return new self(
            id: $this->id,
            grantId: $this->grantId,
            sessionTokenHash: $this->sessionTokenHash,
            ipHash: $this->ipHash,
            userAgentHash: $this->userAgentHash,
            expiresAt: $this->expiresAt,
            revokedAt: $this->revokedAt,
            lastSeenAt: $utc,
            createdAt: $this->createdAt,
            updatedAt: $utc,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toStorageArray(): array
    {
        return [
            'id' => $this->id,
            'grant_id' => $this->grantId,
            'session_token_hash' => $this->sessionTokenHash,
            'ip_hash' => $this->ipHash,
            'user_agent_hash' => $this->userAgentHash,
            'expires_at' => $this->expiresAt->utc()->toIso8601String(),
            'revoked_at' => $this->revokedAt?->utc()->toIso8601String(),
            'last_seen_at' => $this->lastSeenAt?->utc()->toIso8601String(),
            'created_at' => $this->createdAt->utc()->toIso8601String(),
            'updated_at' => $this->updatedAt->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|object  $data
     */
    public static function fromStorage(array|object $data): self
    {
        $row = is_array($data) ? $data : (array) $data;

        $ipHash = isset($row['ip_hash']) && is_string($row['ip_hash']) && $row['ip_hash'] !== ''
            ? $row['ip_hash']
            : null;
        $userAgentHash = isset($row['user_agent_hash']) && is_string($row['user_agent_hash']) && $row['user_agent_hash'] !== ''
            ? $row['user_agent_hash']
            : null;
        $createdAt = self::parseTimestamp($row['created_at'] ?? null) ?? CarbonImmutable::now('UTC');
        $updatedAt = self::parseTimestamp($row['updated_at'] ?? null) ?? $createdAt;
        $expiresAt = self::parseTimestamp($row['expires_at'] ?? null) ?? $createdAt;

        return new self(
            id: (string) ($row['id'] ?? ''),
            grantId: (string) ($row['grant_id'] ?? ''),
            sessionTokenHash: (string) ($row['session_token_hash'] ?? ''),
            ipHash: $ipHash,
            userAgentHash: $userAgentHash,
            expiresAt: $expiresAt,
            revokedAt: self::parseTimestamp($row['revoked_at'] ?? null),
            lastSeenAt: self::parseTimestamp($row['last_seen_at'] ?? null),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    private static function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc();
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->utc();
    }
}
