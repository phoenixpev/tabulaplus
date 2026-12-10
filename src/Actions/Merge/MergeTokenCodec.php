<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

use Carbon\CarbonImmutable;
use JsonException;
use Tabula\Exceptions\InvalidMergeTokenException;
use Tabula\Security\HmacSivCipher;

/**
 * Stateless HMAC-SIV (AES-256-CTR) codec for short-lived, actor- and tenant-bound tb_mrg_... merge preview tokens.
 */
final class MergeTokenCodec
{
    private const string PREFIX = 'tb_mrg_';

    private const int MAX_TOKEN_LENGTH = 4096;

    private readonly HmacSivCipher $cipher;

    /**
     * @param  list<string>  $previousKeys
     */
    public function __construct(
        ?string $key = null,
        array $previousKeys = [],
    ) {
        $this->cipher = new HmacSivCipher(
            prefix: self::PREFIX,
            macInfo: 'tabula-merge-mac-v1',
            encInfo: 'tabula-merge-enc-v1',
            maxTokenLength: self::MAX_TOKEN_LENGTH,
            key: $key,
            previousKeys: $previousKeys,
            previousKeysConfigPath: 'app.previous_keys',
            exceptionFactory: static fn (string $code): InvalidMergeTokenException => match ($code) {
                'missing_key' => InvalidMergeTokenException::missingApplicationKey(),
                'verification_failed' => InvalidMergeTokenException::verificationFailed(),
                default => InvalidMergeTokenException::malformed(),
            },
        );
    }

    public function encode(
        string $actorId,
        string $tenantScope,
        string $tableName,
        string $routeScope,
        string $actionKey,
        string $keysHash,
        string $masterId,
        string $fieldChoicesHash,
        string $stateHash,
        bool $canCommit = true,
        bool $requiresApproval = false,
        int $ttlSeconds = 300,
    ): string {
        $now = CarbonImmutable::now('UTC');
        $ttl = max(1, $ttlSeconds);

        $claims = [
            'v' => 1,
            'iat' => $now->getTimestamp(),
            'exp' => $now->addSeconds($ttl)->getTimestamp(),
            'keys_hash' => $keysHash,
            'master_id' => $masterId,
            'field_choices_hash' => $fieldChoicesHash,
            'state_hash' => $stateHash,
            'can_commit' => $canCommit,
            'requires_approval' => $requiresApproval,
        ];

        try {
            $plaintext = json_encode($claims, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidMergeTokenException::malformed();
        }

        return $this->cipher->encrypt(
            $plaintext,
            $this->buildAssociatedData($actorId, $tenantScope, $tableName, $routeScope, $actionKey),
        );
    }

    /**
     * @return array{
     *     v: int,
     *     iat: int,
     *     exp: int,
     *     keys_hash: string,
     *     master_id: string,
     *     field_choices_hash: string,
     *     state_hash: string,
     *     can_commit: bool,
     *     requires_approval: bool,
     * }
     */
    public function decode(
        string $token,
        string $actorId,
        string $tenantScope,
        string $tableName,
        string $routeScope,
        string $actionKey,
    ): array {
        $plaintext = $this->cipher->decrypt(
            $token,
            $this->buildAssociatedData($actorId, $tenantScope, $tableName, $routeScope, $actionKey),
        );

        try {
            $decoded = json_decode($plaintext, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidMergeTokenException::malformed();
        }

        if (! is_array($decoded)) {
            throw InvalidMergeTokenException::malformed();
        }

        $version = $decoded['v'] ?? null;
        $iat = $decoded['iat'] ?? null;
        $exp = $decoded['exp'] ?? null;
        $keysHash = $decoded['keys_hash'] ?? null;
        $masterId = $decoded['master_id'] ?? null;
        $fieldChoicesHash = $decoded['field_choices_hash'] ?? null;
        $stateHash = $decoded['state_hash'] ?? null;
        $canCommit = $decoded['can_commit'] ?? null;
        $requiresApproval = $decoded['requires_approval'] ?? null;

        if (
            $version !== 1
            || ! is_int($iat)
            || ! is_int($exp)
            || ! is_string($keysHash)
            || $keysHash === ''
            || ! is_string($masterId)
            || $masterId === ''
            || ! is_string($fieldChoicesHash)
            || $fieldChoicesHash === ''
            || ! is_string($stateHash)
            || $stateHash === ''
            || ! is_bool($canCommit)
            || ! is_bool($requiresApproval)
        ) {
            throw InvalidMergeTokenException::malformed();
        }

        $claims = [
            'v' => $version,
            'iat' => $iat,
            'exp' => $exp,
            'keys_hash' => $keysHash,
            'master_id' => $masterId,
            'field_choices_hash' => $fieldChoicesHash,
            'state_hash' => $stateHash,
            'can_commit' => $canCommit,
            'requires_approval' => $requiresApproval,
        ];

        $nowTimestamp = CarbonImmutable::now('UTC')->getTimestamp();

        if ($nowTimestamp >= $exp) {
            throw InvalidMergeTokenException::expired($claims);
        }

        return $claims;
    }

    private function buildAssociatedData(
        string $actorId,
        string $tenantScope,
        string $tableName,
        string $routeScope,
        string $actionKey,
    ): string {
        $aad = '';

        foreach ([$actorId, $tenantScope, $tableName, $routeScope, $actionKey] as $part) {
            $aad .= pack('N', strlen($part)).$part;
        }

        return $aad;
    }
}
