<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Exceptions\AiProposalException;
use Tabula\Security\HmacSivCipher;
use Tabula\Support\ScalarNormalizer;

/**
 * Stateless HMAC-SIV cipher for short-lived, AAD-bound AI action confirmation & drift tokens (tb_ai_act_...).
 */
final class AiActionTokenCodec
{
    public const string TOKEN_PREFIX = 'tb_ai_act_';

    private const int MAX_TOKEN_LENGTH = 16384;

    private const string FORMAT_BINARY_CANDIDATES = "\x02";

    private readonly HmacSivCipher $cipher;

    /**
     * @param  list<string>  $previousKeys
     */
    public function __construct(
        ?string $key = null,
        array $previousKeys = [],
        string $previousKeysConfigPath = 'app.previous_keys',
    ) {
        $this->cipher = new HmacSivCipher(
            prefix: self::TOKEN_PREFIX,
            macInfo: 'tabula.ai_action.v1:mac',
            encInfo: 'tabula.ai_action.v1:enc',
            maxTokenLength: self::MAX_TOKEN_LENGTH,
            key: $key,
            previousKeys: $previousKeys,
            previousKeysConfigPath: $previousKeysConfigPath,
            exceptionFactory: static fn (string $code): AiProposalException => AiProposalException::invalidToken(reason: $code),
        );
    }

    /**
     * Encode and authenticate an AI action proposal payload into a tb_ai_act_... token.
     *
     * @param  array<string, mixed>  $payload
     */
    public function encode(array $payload): string
    {
        $now = CarbonImmutable::now('UTC')->getTimestamp();

        $normalized = $payload;
        $normalized['v'] = 1;
        $normalized['table'] = (string) ($payload['table'] ?? '');
        $normalized['route_scope'] = (string) ($payload['route_scope'] ?? '');
        $normalized['actor'] = (string) ($payload['actor'] ?? '');
        $normalized['tenant'] = is_string($payload['tenant'] ?? null) ? $payload['tenant'] : null;
        $normalized['scope'] = (string) ($payload['scope'] ?? '');
        $normalized['action'] = (string) ($payload['action'] ?? '');
        $normalized['iat'] = is_int($payload['iat'] ?? null) ? $payload['iat'] : $now;
        $normalized['exp'] = is_int($payload['exp'] ?? null) ? $payload['exp'] : ($now + 300);

        $aad = self::buildAad(
            actorId: $normalized['actor'],
            tenantScope: $normalized['tenant'],
            tableName: $normalized['table'],
            routeScope: $normalized['route_scope'],
            scope: $normalized['scope'],
            actionKey: $normalized['action'],
        );

        $plaintext = $this->packPlaintext($normalized);

        return $this->cipher->encrypt($plaintext, $aad);
    }

    /**
     * Decrypt, verify AAD + claims, and enforce TTL (or bounded refresh grace) for an explicit action & scope.
     *
     * @return array<string, mixed>
     */
    public function decode(
        string $token,
        string $actorId,
        ?string $tenantScope,
        string $tableName,
        string $routeScope,
        string $scope,
        string $actionKey,
        bool $allowRefreshGrace = false,
    ): array {
        $aad = self::buildAad($actorId, $tenantScope, $tableName, $routeScope, $scope, $actionKey);
        $plaintext = $this->cipher->decrypt($token, $aad);
        $payload = $this->unpackPlaintext($plaintext);

        if (($payload['v'] ?? null) !== 1
            || (string) ($payload['actor'] ?? '') !== $actorId
            || ($payload['tenant'] ?? null) !== $tenantScope
            || (string) ($payload['table'] ?? '') !== $tableName
            || (string) ($payload['route_scope'] ?? '') !== $routeScope
            || (string) ($payload['scope'] ?? '') !== $scope
            || (string) ($payload['action'] ?? '') !== $actionKey
        ) {
            throw AiProposalException::invalidToken(reason: 'claim_mismatch');
        }

        $iat = is_int($payload['iat'] ?? null) ? $payload['iat'] : null;
        $exp = is_int($payload['exp'] ?? null) ? $payload['exp'] : null;

        if ($iat === null || $exp === null) {
            throw AiProposalException::invalidToken(reason: 'missing_timestamps');
        }

        $now = CarbonImmutable::now('UTC')->getTimestamp();

        if ($now > $exp) {
            $ttl = max(30, $exp - $iat);
            $refreshDeadline = $exp + max(60, $ttl * 2);

            if (! $allowRefreshGrace || $now > $refreshDeadline) {
                throw AiProposalException::tokenExpired();
            }
        }

        return $payload;
    }

    /**
     * Resolve and verify a token against the current actor's authorized catalog when scope/action aren't in URL/body.
     *
     * @return array<string, mixed>
     */
    public function decodeForCatalog(
        string $token,
        string $actorId,
        ?string $tenantScope,
        string $tableName,
        string $routeScope,
        AiActionCatalog $catalog,
        bool $allowRefreshGrace = false,
    ): array {
        foreach ($catalog->actions as $descriptor) {
            try {
                return $this->decode(
                    token: $token,
                    actorId: $actorId,
                    tenantScope: $tenantScope,
                    tableName: $tableName,
                    routeScope: $routeScope,
                    scope: $descriptor->scope,
                    actionKey: $descriptor->key,
                    allowRefreshGrace: $allowRefreshGrace,
                );
            } catch (AiProposalException $e) {
                if ($e->errorCode === 'ai_action_expired') {
                    throw $e;
                }
            }
        }

        throw AiProposalException::invalidToken();
    }

    public static function buildAad(
        string $actorId,
        ?string $tenantScope,
        string $tableName,
        string $routeScope,
        string $scope,
        string $actionKey,
    ): string {
        return implode("\0", [
            $actorId,
            $tenantScope ?? '',
            $tableName,
            $routeScope,
            $scope,
            $actionKey,
        ]);
    }

    /**
     * Build a canonical AAD route+sub-table scope binding independent of bind_row_keys_to_route_scope.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function resolveTableRouteScope(AbstractTable $table): string
    {
        $context = $table->context();
        $params = $context->routeParameters();
        $scopeChain = $context->scopeChain();
        $scopeToken = $context->scopeToken();

        if ($params === [] && $scopeChain === [] && ($scopeToken === null || $scopeToken === '')) {
            return '';
        }

        $normalizedParams = [];

        foreach ($params as $key => $value) {
            $normalizedParams[(string) $key] = self::normalizeRouteScopeValue($value);
        }

        ksort($normalizedParams);

        return hash('sha256', json_encode([
            'route' => $normalizedParams,
            'scope_chain' => $scopeChain !== [] ? $scopeChain : $scopeToken,
        ], JSON_THROW_ON_ERROR));
    }

    private static function normalizeRouteScopeValue(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = self::normalizeRouteScopeValue($v);
            }

            return $out;
        }

        return ScalarNormalizer::enumValue($value);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function packPlaintext(array $payload): string
    {
        $candidates = is_array($payload['row_candidates'] ?? null) ? $payload['row_candidates'] : [];
        $binaryCandidates = '';

        if ($candidates !== [] && $this->canBinaryPackCandidates($candidates)) {
            $copy = $payload;
            $copy['row_candidates'] = [];
            $count = count($candidates);
            $chunks = [pack('N', $count)];

            foreach ($candidates as $idDigest => $fingerprint) {
                $idBytes = hex2bin($idDigest);
                $fpBytes = hex2bin($fingerprint);

                if ($idBytes === false || $fpBytes === false) {
                    $binaryCandidates = '';

                    break;
                }

                $chunks[] = $idBytes.pack('C', strlen($fpBytes)).$fpBytes;
            }

            $binaryCandidates = implode('', $chunks);
            $metaJson = $this->encodeJson($copy);
        } else {
            $metaJson = $this->encodeJson($payload);
        }

        if ($binaryCandidates !== '') {
            $compressedMeta = function_exists('gzdeflate') ? (gzdeflate($metaJson, 6) ?: $metaJson) : $metaJson;
            $flag = $compressedMeta !== $metaJson ? "\x01" : "\x00";

            return self::FORMAT_BINARY_CANDIDATES.$flag.pack('N', strlen($compressedMeta)).$compressedMeta.$binaryCandidates;
        }

        if (strlen($metaJson) > 1024 && function_exists('gzdeflate')) {
            $compressed = gzdeflate($metaJson, 6);

            if (is_string($compressed) && strlen($compressed) + 6 < strlen($metaJson)) {
                return self::FORMAT_BINARY_CANDIDATES."\x01".pack('N', strlen($compressed)).$compressed;
            }
        }

        return $metaJson;
    }

    /**
     * @return array<string, mixed>
     */
    private function unpackPlaintext(string $plaintext): array
    {
        if (str_starts_with($plaintext, '{')) {
            return $this->decodeJson($plaintext);
        }

        if (! str_starts_with($plaintext, self::FORMAT_BINARY_CANDIDATES) || strlen($plaintext) < 6) {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        $flag = $plaintext[1];
        $metaLenData = unpack('Nlen', substr($plaintext, 2, 4));
        $metaLen = is_array($metaLenData) ? (int) ($metaLenData['len'] ?? 0) : 0;

        if ($metaLen <= 0 || strlen($plaintext) < 6 + $metaLen) {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        $metaSlice = substr($plaintext, 6, $metaLen);
        $metaJson = $flag === "\x01"
            ? (function_exists('gzinflate') ? gzinflate($metaSlice) : false)
            : $metaSlice;

        if (! is_string($metaJson) || $metaJson === '') {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        $decoded = $this->decodeJson($metaJson);
        $offset = 6 + $metaLen;

        if ($offset < strlen($plaintext)) {
            if (strlen($plaintext) < $offset + 4) {
                throw AiProposalException::invalidToken(reason: 'malformed');
            }

            $countData = unpack('Ncnt', substr($plaintext, $offset, 4));
            $count = is_array($countData) ? (int) ($countData['cnt'] ?? 0) : 0;
            $pos = $offset + 4;
            $candidates = [];

            for ($i = 0; $i < $count; $i++) {
                if (strlen($plaintext) < $pos + 33) {
                    throw AiProposalException::invalidToken(reason: 'malformed');
                }

                $idHex = bin2hex(substr($plaintext, $pos, 32));
                $pos += 32;
                $fpLen = ord($plaintext[$pos]);
                $pos += 1;

                if ($fpLen <= 0 || strlen($plaintext) < $pos + $fpLen) {
                    throw AiProposalException::invalidToken(reason: 'malformed');
                }

                $candidates[$idHex] = bin2hex(substr($plaintext, $pos, $fpLen));
                $pos += $fpLen;
            }

            if ($pos !== strlen($plaintext)) {
                throw AiProposalException::invalidToken(reason: 'malformed');
            }

            $decoded['row_candidates'] = $candidates;
        }

        return $decoded;
    }

    /**
     * @param  array<mixed>  $candidates
     */
    private function canBinaryPackCandidates(array $candidates): bool
    {
        foreach ($candidates as $key => $val) {
            if (! is_string($key)
                || strlen($key) !== 64
                || ! ctype_xdigit($key)
                || ! is_string($val)
                || $val === ''
                || strlen($val) > 64
                || (strlen($val) % 2) !== 0
                || ! ctype_xdigit($val)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encodeJson(array $payload): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw AiProposalException::invalidToken(reason: 'encode_failed');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
