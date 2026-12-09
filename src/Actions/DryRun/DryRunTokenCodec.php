<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

use Carbon\CarbonImmutable;
use JsonException;
use Tabula\Exceptions\InvalidDryRunTokenException;
use Tabula\Security\HmacSivCipher;

/**
 * Stateless HMAC-SIV (AES-256-CTR) codec for short-lived, actor- and tenant-bound tb_dr_... dry-run impact tokens.
 */
final class DryRunTokenCodec
{
    private const string PREFIX = 'tb_dr_';

    private const int MAX_TOKEN_LENGTH = 4096;

    private const array EVALUATION_MODES = ['sql_exact', 'row_scan_exact', 'row_scan_capped'];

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
            macInfo: 'tabula-dryrun-mac-v1',
            encInfo: 'tabula-dryrun-enc-v1',
            maxTokenLength: self::MAX_TOKEN_LENGTH,
            key: $key,
            previousKeys: $previousKeys,
            previousKeysConfigPath: 'app.previous_keys',
            exceptionFactory: static fn (string $code): InvalidDryRunTokenException => match ($code) {
                'missing_key' => InvalidDryRunTokenException::missingApplicationKey(),
                'verification_failed' => InvalidDryRunTokenException::verificationFailed(),
                default => InvalidDryRunTokenException::malformed(),
            },
        );
    }

    public function encode(
        string $actorId,
        string $tenantScope,
        string $tableName,
        string $routeScope,
        string $actionKey,
        int $eligibleCount,
        string $selectionHash,
        string $inputHash,
        string $stateHash,
        bool $canExecute = true,
        bool $isSampled = false,
        string $evaluationMode = 'sql_exact',
        int $ttlSeconds = 300,
    ): string {
        $now = CarbonImmutable::now('UTC');
        $ttl = max(1, $ttlSeconds);

        $claims = [
            'v' => 1,
            'iat' => $now->getTimestamp(),
            'exp' => $now->addSeconds($ttl)->getTimestamp(),
            'eligible_count' => max(0, $eligibleCount),
            'selection_hash' => $selectionHash,
            'input_hash' => $inputHash,
            'state_hash' => $stateHash,
            'can_execute' => $canExecute,
            'is_sampled' => $isSampled,
            'evaluation_mode' => in_array($evaluationMode, self::EVALUATION_MODES, true) ? $evaluationMode : 'sql_exact',
        ];

        try {
            $plaintext = json_encode($claims, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidDryRunTokenException::malformed();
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
     *     eligible_count: int,
     *     selection_hash: string,
     *     input_hash: string,
     *     state_hash: string,
     *     can_execute: bool,
     *     is_sampled: bool,
     *     evaluation_mode: string,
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
            throw InvalidDryRunTokenException::malformed();
        }

        if (! is_array($decoded)) {
            throw InvalidDryRunTokenException::malformed();
        }

        $version = $decoded['v'] ?? null;
        $iat = $decoded['iat'] ?? null;
        $exp = $decoded['exp'] ?? null;
        $eligibleCount = $decoded['eligible_count'] ?? null;
        $selectionHash = $decoded['selection_hash'] ?? null;
        $inputHash = $decoded['input_hash'] ?? null;
        $stateHash = $decoded['state_hash'] ?? null;
        $canExecute = $decoded['can_execute'] ?? null;
        $isSampled = $decoded['is_sampled'] ?? null;
        $evaluationMode = $decoded['evaluation_mode'] ?? null;

        if (
            $version !== 1
            || ! is_int($iat)
            || ! is_int($exp)
            || ! is_int($eligibleCount)
            || $eligibleCount < 0
            || ! is_string($selectionHash)
            || $selectionHash === ''
            || ! is_string($inputHash)
            || $inputHash === ''
            || ! is_string($stateHash)
            || $stateHash === ''
            || ! is_bool($canExecute)
            || ! is_bool($isSampled)
            || ! is_string($evaluationMode)
            || ! in_array($evaluationMode, self::EVALUATION_MODES, true)
        ) {
            throw InvalidDryRunTokenException::malformed();
        }

        $claims = [
            'v' => $version,
            'iat' => $iat,
            'exp' => $exp,
            'eligible_count' => $eligibleCount,
            'selection_hash' => $selectionHash,
            'input_hash' => $inputHash,
            'state_hash' => $stateHash,
            'can_execute' => $canExecute,
            'is_sampled' => $isSampled,
            'evaluation_mode' => $evaluationMode,
        ];

        $nowTimestamp = CarbonImmutable::now('UTC')->getTimestamp();

        if ($nowTimestamp >= $exp) {
            throw InvalidDryRunTokenException::expired($claims);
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
