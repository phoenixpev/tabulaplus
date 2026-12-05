<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use JsonException;
use Tabula\Exceptions\InvalidScopeTokenException;

/**
 * Deterministic, non-expiring HMAC-SIV (AES-256-CTR) token encoding ordered parent->child sub-table scope chains.
 */
final class SubTableScopeToken
{
    private const string PREFIX = 'tb_sc_';

    private const int SIV_BYTES = 16;

    private const int MAX_TOKEN_LENGTH = 8192;

    /**
     * @param  list<string>  $previousKeys
     */
    public function __construct(
        private readonly ?string $key = null,
        private readonly array $previousKeys = [],
    ) {}

    /**
     * @param  list<array{type: string, key: string, row_key: string}>  $chain
     */
    public function encode(
        array $chain,
        string $rootTableName,
        string $routeScope = '',
        ?int $maxDepth = null,
    ): string {
        $resolvedMaxDepth = $maxDepth ?? $this->resolveMaxDepth();
        $normalized = $this->normalizeChain($chain, $resolvedMaxDepth);

        try {
            $plaintext = json_encode($normalized, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidScopeTokenException::malformed();
        }

        $masterKey = $this->resolvePrimaryKey();
        [$macKey, $encKey] = $this->deriveSubkeys($masterKey);

        $aad = $this->buildAssociatedData($rootTableName, $routeScope);
        $siv = substr(hash_hmac('sha256', $aad.$plaintext, $macKey, true), 0, self::SIV_BYTES);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-ctr', $encKey, OPENSSL_RAW_DATA, $siv);

        if ($ciphertext === false) {
            throw InvalidScopeTokenException::malformed();
        }

        $token = self::PREFIX.$this->base64UrlEncode($siv.$ciphertext);

        if (strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw InvalidScopeTokenException::malformed();
        }

        return $token;
    }

    /**
     * @return list<array{type: 'sub_table'|'table_modal', key: string, row_key: string}>
     */
    public function decode(
        string $token,
        string $rootTableName,
        string $routeScope = '',
        ?int $maxDepth = null,
    ): array {
        if (strlen($token) > self::MAX_TOKEN_LENGTH || preg_match('/^tb_sc_[A-Za-z0-9_-]+$/', $token) !== 1) {
            throw InvalidScopeTokenException::malformed();
        }

        $binary = $this->base64UrlDecode(substr($token, strlen(self::PREFIX)));

        if ($binary === null || strlen($binary) <= self::SIV_BYTES) {
            throw InvalidScopeTokenException::malformed();
        }

        $siv = substr($binary, 0, self::SIV_BYTES);
        $ciphertext = substr($binary, self::SIV_BYTES);
        $aad = $this->buildAssociatedData($rootTableName, $routeScope);
        $resolvedMaxDepth = $maxDepth ?? $this->resolveMaxDepth();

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

            try {
                $decoded = json_decode($plaintext, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw InvalidScopeTokenException::malformed();
            }

            if (! is_array($decoded)) {
                throw InvalidScopeTokenException::malformed();
            }

            return $this->normalizeChain($decoded, $resolvedMaxDepth);
        }

        throw InvalidScopeTokenException::verificationFailed();
    }

    /**
     * @param  array<mixed>  $chain
     * @return list<array{type: 'sub_table'|'table_modal', key: string, row_key: string}>
     */
    private function normalizeChain(array $chain, int $maxDepth): array
    {
        if ($chain === [] || ! array_is_list($chain)) {
            throw InvalidScopeTokenException::malformed();
        }

        if (count($chain) > $maxDepth) {
            throw InvalidScopeTokenException::maxNestingDepthExceeded($maxDepth);
        }

        $normalized = [];

        foreach ($chain as $link) {
            if (! is_array($link)) {
                throw InvalidScopeTokenException::malformed();
            }

            $type = $link['type'] ?? null;
            $key = $link['key'] ?? null;
            $rowKey = $link['row_key'] ?? null;

            if (! in_array($type, ['sub_table', 'table_modal'], true) || ! is_string($key) || $key === '' || ! is_string($rowKey)) {
                throw InvalidScopeTokenException::malformed();
            }

            if ($type === 'sub_table' && $rowKey === '') {
                throw InvalidScopeTokenException::malformed();
            }

            $normalized[] = [
                'type' => $type,
                'key' => $key,
                'row_key' => $rowKey,
            ];
        }

        return $normalized;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function deriveSubkeys(string $masterKey): array
    {
        return [
            hash_hkdf('sha256', $masterKey, 32, 'tabula-scope-mac-v1'),
            hash_hkdf('sha256', $masterKey, 32, 'tabula-scope-enc-v1'),
        ];
    }

    private function buildAssociatedData(string $rootTableName, string $routeScope): string
    {
        return pack('N', strlen($rootTableName))
            .$rootTableName
            .pack('N', strlen($routeScope))
            .$routeScope;
    }

    private function resolveMaxDepth(): int
    {
        $configured = $this->resolveConfig()?->get('tabula.expandable.max_nesting_depth', 2);

        return is_numeric($configured) ? max(1, (int) $configured) : 2;
    }

    private function resolvePrimaryKey(): string
    {
        $raw = $this->key ?? $this->resolveConfig()?->get('app.key');

        if (! is_string($raw) || $raw === '') {
            throw InvalidScopeTokenException::missingApplicationKey();
        }

        return $this->decodeKeyMaterial($raw) ?? throw InvalidScopeTokenException::missingApplicationKey();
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
