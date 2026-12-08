<?php

declare(strict_types=1);

namespace Tabula\Security;

use Tabula\Contracts\RowKeyEncoder;
use Tabula\Exceptions\InvalidRowKeyException;

/**
 * Deterministic HMAC-SIV over AES-256-CTR row key encoder bound to table, route scope, and optional actor scope.
 */
final class DeterministicEncryptedRowKeyEncoder implements RowKeyEncoder
{
    private const string PREFIX = 'tb1_';

    private const int MAX_TOKEN_LENGTH = 128;

    private readonly HmacSivCipher $cipher;

    private ?string $lastTableName = null;

    private ?string $lastRouteScope = null;

    private ?string $lastActorScope = null;

    private ?string $lastAad = null;

    /**
     * @param  list<string>  $previousKeys
     */
    public function __construct(
        ?string $key = null,
        array $previousKeys = [],
    ) {
        $this->cipher = new HmacSivCipher(
            prefix: self::PREFIX,
            macInfo: 'tabula-row-key-mac-v1',
            encInfo: 'tabula-row-key-enc-v1',
            maxTokenLength: self::MAX_TOKEN_LENGTH,
            key: $key,
            previousKeys: $previousKeys,
            previousKeysConfigPath: 'app.previous_keys',
            exceptionFactory: static fn (string $code): InvalidRowKeyException => match ($code) {
                'missing_key' => InvalidRowKeyException::missingApplicationKey(),
                'exceeds_max_length' => InvalidRowKeyException::exceedsMaxLength(),
                'verification_failed' => InvalidRowKeyException::verificationFailed(),
                default => InvalidRowKeyException::malformed(),
            },
        );
    }

    public function encode(
        string|int $rawKey,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string {
        $tag = is_int($rawKey) ? 'i' : 's';
        $plaintext = $tag.(string) $rawKey;

        if ($plaintext === 's') {
            throw InvalidRowKeyException::malformed();
        }

        return $this->cipher->encrypt(
            $plaintext,
            $this->buildAssociatedData($tableName, $routeScope, $actorScope),
        );
    }

    public function decode(
        string $token,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string|int {
        $plaintext = $this->cipher->decrypt(
            $token,
            $this->buildAssociatedData($tableName, $routeScope, $actorScope),
        );

        return $this->decodePlaintext($plaintext);
    }

    private function decodePlaintext(string $plaintext): string|int
    {
        $tag = $plaintext[0];
        $raw = substr($plaintext, 1);

        if ($tag === 'i') {
            if ($raw === '0' || (preg_match('/^-?[1-9][0-9]*$/', $raw) === 1 && filter_var($raw, FILTER_VALIDATE_INT) !== false)) {
                return (int) $raw;
            }

            throw InvalidRowKeyException::malformed();
        }

        if ($tag === 's' && $raw !== '') {
            return $raw;
        }

        throw InvalidRowKeyException::malformed();
    }

    private function buildAssociatedData(string $tableName, string $routeScope, ?string $actorScope): string
    {
        if (
            $this->lastAad !== null
            && $this->lastTableName === $tableName
            && $this->lastRouteScope === $routeScope
            && $this->lastActorScope === $actorScope
        ) {
            return $this->lastAad;
        }

        $aad = pack('N', strlen($tableName))
            .$tableName
            .pack('N', strlen($routeScope))
            .$routeScope
            .($actorScope === null
                ? "\x00"
                : "\x01".pack('N', strlen($actorScope)).$actorScope);

        $this->lastTableName = $tableName;
        $this->lastRouteScope = $routeScope;
        $this->lastActorScope = $actorScope;

        return $this->lastAad = $aad;
    }
}
