<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Exceptions\InvalidRowKeyException;

/**
 * Deterministic HMAC-SIV over AES-256-CTR row key encoder bound to table, route scope, and optional actor scope.
 */
final class DeterministicEncryptedRowKeyEncoder implements RowKeyEncoder
{
    private const string PREFIX = 'tb1_';

    private const int MAX_TOKEN_LENGTH = 128;

    private const int SIV_BYTES = 16;

    /**
     * @param  list<string>  $previousKeys
     */
    public function __construct(
        private readonly ?string $key = null,
        private readonly array $previousKeys = [],
    ) {}

    public function encode(
        string|int $rawKey,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string {
        $masterKey = $this->resolvePrimaryKey();
        [$macKey, $encKey] = $this->deriveSubkeys($masterKey);

        $tag = is_int($rawKey) ? 'i' : 's';
        $plaintext = $tag.(string) $rawKey;

        if ($plaintext === 's') {
            throw InvalidRowKeyException::malformed();
        }

        $aad = $this->buildAssociatedData($tableName, $routeScope, $actorScope);
        $siv = substr(hash_hmac('sha256', $aad.$plaintext, $macKey, true), 0, self::SIV_BYTES);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-ctr', $encKey, OPENSSL_RAW_DATA, $siv);

        if ($ciphertext === false) {
            throw InvalidRowKeyException::malformed();
        }

        $token = self::PREFIX.$this->base64UrlEncode($siv.$ciphertext);

        if (strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw InvalidRowKeyException::exceedsMaxLength();
        }

        return $token;
    }

    public function decode(
        string $token,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string|int {
        if (strlen($token) > self::MAX_TOKEN_LENGTH || preg_match('/^tb1_[A-Za-z0-9_-]+$/', $token) !== 1) {
            throw InvalidRowKeyException::malformed();
        }

        $binary = $this->base64UrlDecode(substr($token, strlen(self::PREFIX)));

        if ($binary === null || strlen($binary) <= self::SIV_BYTES) {
            throw InvalidRowKeyException::malformed();
        }

        $siv = substr($binary, 0, self::SIV_BYTES);
        $ciphertext = substr($binary, self::SIV_BYTES);
        $aad = $this->buildAssociatedData($tableName, $routeScope, $actorScope);

        foreach ($this->resolveCandidateKeys() as $masterKey) {
            [$macKey, $encKey] = $this->deriveSubkeys($masterKey);
            $plaintext = openssl_decrypt($ciphertext, 'aes-256-ctr', $encKey, OPENSSL_RAW_DATA, $siv);

            if ($plaintext === false || $plaintext === '') {
                continue;
            }

            $expectedSiv = substr(hash_hmac('sha256', $aad.$plaintext, $macKey, true), 0, self::SIV_BYTES);

            if (! hash_equals($siv, $expectedSiv)) {
                continue;
            }

            return $this->decodePlaintext($plaintext);
        }

        throw InvalidRowKeyException::verificationFailed();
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

    /**
     * @return array{0: string, 1: string}
     */
    private function deriveSubkeys(string $masterKey): array
    {
        return [
            hash_hkdf('sha256', $masterKey, 32, 'tabula-row-key-mac-v1'),
            hash_hkdf('sha256', $masterKey, 32, 'tabula-row-key-enc-v1'),
        ];
    }

    private function buildAssociatedData(string $tableName, string $routeScope, ?string $actorScope): string
    {
        return pack('N', strlen($tableName))
            .$tableName
            .pack('N', strlen($routeScope))
            .$routeScope
            .($actorScope === null
                ? "\x00"
                : "\x01".pack('N', strlen($actorScope)).$actorScope);
    }

    private function resolvePrimaryKey(): string
    {
        $raw = $this->key ?? $this->resolveConfig()?->get('app.key');

        if (! is_string($raw) || $raw === '') {
            throw InvalidRowKeyException::missingApplicationKey();
        }

        return $this->decodeKeyMaterial($raw) ?? throw InvalidRowKeyException::missingApplicationKey();
    }

    /**
     * @return list<string>
     */
    private function resolveCandidateKeys(): array
    {
        $config = $this->resolveConfig();
        $candidates = [];

        $primary = $this->key ?? $config?->get('app.key');

        if (is_string($primary) && $primary !== '') {
            $decoded = $this->decodeKeyMaterial($primary);

            if ($decoded !== null) {
                $candidates[] = $decoded;
            }
        }

        $previous = $this->previousKeys !== [] ? $this->previousKeys : $config?->get('app.previous_keys', []);

        if (is_string($previous)) {
            $previous = $previous === '' ? [] : array_map('trim', explode(',', $previous));
        }

        if (is_array($previous)) {
            foreach ($previous as $item) {
                if (! is_string($item) || $item === '') {
                    continue;
                }

                $decoded = $this->decodeKeyMaterial($item);

                if ($decoded !== null) {
                    $candidates[] = $decoded;
                }
            }
        }

        return $candidates;
    }

    private function decodeKeyMaterial(string $key): ?string
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        return $key !== '' ? $key : null;
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        $mod = strlen($encoded) % 4;

        if ($mod === 1) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/');

        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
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
