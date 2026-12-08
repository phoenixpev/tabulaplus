<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use JsonException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Security\HmacSivCipher;

/**
 * Deterministic, non-expiring HMAC-SIV (AES-256-CTR) token encoding ordered parent->child sub-table scope chains.
 */
final class SubTableScopeToken
{
    private const string PREFIX = 'tb_sc_';

    private const int MAX_TOKEN_LENGTH = 8192;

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
            macInfo: 'tabula-scope-mac-v1',
            encInfo: 'tabula-scope-enc-v1',
            maxTokenLength: self::MAX_TOKEN_LENGTH,
            key: $key,
            previousKeys: $previousKeys,
            previousKeysConfigPath: 'app.previous_keys',
            exceptionFactory: static fn (string $code): InvalidScopeTokenException => match ($code) {
                'missing_key' => InvalidScopeTokenException::missingApplicationKey(),
                'verification_failed' => InvalidScopeTokenException::verificationFailed(),
                default => InvalidScopeTokenException::malformed(),
            },
        );
    }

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

        return $this->cipher->encrypt(
            $plaintext,
            $this->buildAssociatedData($rootTableName, $routeScope),
        );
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
        $plaintext = $this->cipher->decrypt(
            $token,
            $this->buildAssociatedData($rootTableName, $routeScope),
        );
        $resolvedMaxDepth = $maxDepth ?? $this->resolveMaxDepth();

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
