<?php

declare(strict_types=1);

namespace Tabula\Security;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use RuntimeException;
use Throwable;

/**
 * Shared HMAC-SIV (AES-256-CTR + 16-byte SIV) cipher with bounded static key-decode and HKDF subkey caches.
 *
 * @internal
 */
final class HmacSivCipher
{
    private const int SIV_BYTES = 16;

    private const int MAX_CACHE_ENTRIES = 32;

    /** @var array<string, array{0: string, 1: string}> */
    private static array $subkeyCache = [];

    /** @var array<string, ?string> */
    private static array $decodedKeyCache = [];

    /**
     * @param  list<string>  $previousKeys
     * @param  ?Closure(string): Throwable  $exceptionFactory
     */
    public function __construct(
        private readonly string $prefix,
        private readonly string $macInfo,
        private readonly string $encInfo,
        private readonly int $maxTokenLength,
        private readonly ?string $key = null,
        private readonly array $previousKeys = [],
        private readonly string $previousKeysConfigPath = 'app.previous_keys',
        private readonly ?Closure $exceptionFactory = null,
    ) {}

    public function encrypt(string $plaintext, string $aad): string
    {
        $masterKey = $this->resolvePrimaryKey();
        [$macKey, $encKey] = $this->deriveSubkeys($masterKey);

        $siv = substr(hash_hmac('sha256', $aad.$plaintext, $macKey, true), 0, self::SIV_BYTES);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-ctr', $encKey, OPENSSL_RAW_DATA, $siv);

        if ($ciphertext === false) {
            throw $this->makeException('malformed');
        }

        $token = $this->prefix.self::base64UrlEncode($siv.$ciphertext);

        if (strlen($token) > $this->maxTokenLength) {
            throw $this->makeException('exceeds_max_length');
        }

        return $token;
    }

    public function decrypt(string $token, string $aad): string
    {
        if (strlen($token) > $this->maxTokenLength || ! str_starts_with($token, $this->prefix)) {
            throw $this->makeException('malformed');
        }

        $payload = substr($token, strlen($this->prefix));

        if ($payload === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $payload) !== 1) {
            throw $this->makeException('malformed');
        }

        $binary = self::base64UrlDecode($payload);

        if ($binary === null || strlen($binary) <= self::SIV_BYTES) {
            throw $this->makeException('malformed');
        }

        $siv = substr($binary, 0, self::SIV_BYTES);
        $ciphertext = substr($binary, self::SIV_BYTES);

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

            return $plaintext;
        }

        throw $this->makeException('verification_failed');
    }

    public static function decodeKeyMaterial(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }

        if (array_key_exists($raw, self::$decodedKeyCache)) {
            return self::$decodedKeyCache[$raw];
        }

        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            $result = is_string($decoded) && $decoded !== '' ? $decoded : null;
        } else {
            $result = $raw;
        }

        if (count(self::$decodedKeyCache) >= self::MAX_CACHE_ENTRIES) {
            $oldestKey = array_key_first(self::$decodedKeyCache);

            if ($oldestKey !== null) {
                unset(self::$decodedKeyCache[$oldestKey]);
            }
        }

        self::$decodedKeyCache[$raw] = $result;

        return $result;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function deriveSubkeys(string $masterKey): array
    {
        $cacheKey = "{$this->macInfo}\0{$this->encInfo}\0{$masterKey}";

        if (isset(self::$subkeyCache[$cacheKey])) {
            return self::$subkeyCache[$cacheKey];
        }

        $pair = [
            hash_hkdf('sha256', $masterKey, 32, $this->macInfo),
            hash_hkdf('sha256', $masterKey, 32, $this->encInfo),
        ];

        if (count(self::$subkeyCache) >= self::MAX_CACHE_ENTRIES) {
            $oldestKey = array_key_first(self::$subkeyCache);

            if ($oldestKey !== null) {
                unset(self::$subkeyCache[$oldestKey]);
            }
        }

        return self::$subkeyCache[$cacheKey] = $pair;
    }

    private function resolvePrimaryKey(): string
    {
        $raw = $this->key ?? $this->resolveConfig()?->get('app.key');

        if (! is_string($raw) || $raw === '') {
            throw $this->makeException('missing_key');
        }

        return self::decodeKeyMaterial($raw) ?? throw $this->makeException('missing_key');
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
            $decoded = self::decodeKeyMaterial($primary);

            if ($decoded !== null) {
                $candidates[] = $decoded;
            }
        }

        $previous = $this->previousKeys !== [] ? $this->previousKeys : $config?->get($this->previousKeysConfigPath, []);

        if (is_string($previous)) {
            $previous = $previous === '' ? [] : array_map('trim', explode(',', $previous));
        }

        if (is_array($previous)) {
            foreach ($previous as $item) {
                if (! is_string($item) || $item === '') {
                    continue;
                }

                $decoded = self::decodeKeyMaterial($item);

                if ($decoded !== null) {
                    $candidates[] = $decoded;
                }
            }
        }

        return $candidates;
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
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

    private function makeException(string $code): Throwable
    {
        if ($this->exceptionFactory !== null) {
            return ($this->exceptionFactory)($code);
        }

        return new RuntimeException("HmacSivCipher error [{$code}].");
    }
}
