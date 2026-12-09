<?php

declare(strict_types=1);

namespace Tabula\Ai\Triage;

use Carbon\CarbonImmutable;
use JsonException;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Security\HmacSivCipher;

/**
 * Stateless HMAC-SIV codec for short-lived, AAD-bound tb_ai_trg_... approval triage handoff tokens.
 */
final class AiTriageHandoffTokenCodec
{
    public const string PREFIX = 'tb_ai_trg_';

    private const string MAC_INFO = 'tabula-ai-triage-handoff-mac-v1';

    private const string ENC_INFO = 'tabula-ai-triage-handoff-enc-v1';

    private const int MAX_TOKEN_LENGTH = 2048;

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
            macInfo: self::MAC_INFO,
            encInfo: self::ENC_INFO,
            maxTokenLength: self::MAX_TOKEN_LENGTH,
            key: $key,
            previousKeys: $previousKeys,
            previousKeysConfigPath: 'app.previous_keys',
            exceptionFactory: static fn (string $code): InvalidAiTriageHandoffTokenException => match ($code) {
                'missing_key' => InvalidAiTriageHandoffTokenException::missingApplicationKey(),
                'malformed', 'exceeds_max_length' => InvalidAiTriageHandoffTokenException::malformed(),
                default => InvalidAiTriageHandoffTokenException::verificationFailed(),
            },
        );
    }

    /**
     * @param  array<string, mixed>  $targetQuery
     */
    public function encode(
        string $actorId,
        ?string $tenantScope,
        string $tableName,
        string $routeScope,
        string $chainKey,
        string $actionKey,
        array $targetQuery,
        int $ttlSeconds = 300,
    ): string {
        $clampedTtl = max(30, min(900, $ttlSeconds));
        $expiresAt = CarbonImmutable::now('UTC')->getTimestamp() + $clampedTtl;

        $payload = [
            'v' => 1,
            'exp' => $expiresAt,
            'action_key' => $actionKey,
            'scope' => 'bulk',
            'target_query_hash' => self::hashTargetQuery($targetQuery),
            'chain_key' => $chainKey,
        ];

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidAiTriageHandoffTokenException::malformed();
        }

        $aad = self::buildAad($actorId, $tenantScope, $tableName, $routeScope, $chainKey, $actionKey);

        return $this->cipher->encrypt($json, $aad);
    }

    /**
     * @param  array<string, mixed>  $targetQuery
     * @return array{v: int, exp: int, action_key: string, scope: 'bulk', target_query_hash: string, chain_key: string}
     */
    public function decodeAndVerify(
        string $token,
        string $actorId,
        ?string $tenantScope,
        string $tableName,
        string $routeScope,
        string $chainKey,
        string $actionKey,
        array $targetQuery,
    ): array {
        $aad = self::buildAad($actorId, $tenantScope, $tableName, $routeScope, $chainKey, $actionKey);
        $plaintext = $this->cipher->decrypt($token, $aad);

        try {
            $decoded = json_decode($plaintext, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidAiTriageHandoffTokenException::malformed();
        }

        if (! is_array($decoded)
            || ($decoded['v'] ?? null) !== 1
            || ! is_int($decoded['exp'] ?? null)
            || ($decoded['action_key'] ?? null) !== $actionKey
            || ($decoded['chain_key'] ?? null) !== $chainKey
            || ($decoded['scope'] ?? null) !== 'bulk'
            || ! is_string($decoded['target_query_hash'] ?? null)
        ) {
            throw InvalidAiTriageHandoffTokenException::verificationFailed();
        }

        if ($decoded['exp'] < CarbonImmutable::now('UTC')->getTimestamp()) {
            throw InvalidAiTriageHandoffTokenException::expired();
        }

        $expectedHash = self::hashTargetQuery($targetQuery);

        if (! hash_equals($decoded['target_query_hash'], $expectedHash)) {
            throw InvalidAiTriageHandoffTokenException::queryMismatch();
        }

        return [
            'v' => 1,
            'exp' => $decoded['exp'],
            'action_key' => $decoded['action_key'],
            'scope' => 'bulk',
            'target_query_hash' => $decoded['target_query_hash'],
            'chain_key' => $decoded['chain_key'],
        ];
    }

    /**
     * @param  array<string, mixed>  $targetQuery
     */
    public static function hashTargetQuery(array $targetQuery): string
    {
        $canonical = self::canonicalizeValue($targetQuery);

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    private static function buildAad(
        string $actorId,
        ?string $tenantScope,
        string $tableName,
        string $routeScope,
        string $chainKey,
        string $actionKey,
    ): string {
        $normalizedTenant = ($tenantScope !== null && $tenantScope !== '') ? $tenantScope : '__global__';

        return implode("\0", [
            $actorId,
            $normalizedTenant,
            $tableName,
            $routeScope,
            $chainKey,
            $actionKey,
        ]);
    }

    private static function canonicalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalizeValue(...), $value);
        }

        $sorted = [];
        $keys = array_keys($value);
        sort($keys, SORT_STRING);

        foreach ($keys as $key) {
            $sorted[(string) $key] = self::canonicalizeValue($value[$key]);
        }

        return $sorted;
    }
}
