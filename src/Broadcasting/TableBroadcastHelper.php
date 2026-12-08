<?php

declare(strict_types=1);

namespace Tabula\Broadcasting;

use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Security\HmacSivCipher;
use Tabula\Support\ContainerConfig;

/**
 * Computes deterministic, teammate-shared HMAC row references (_ref) for BroadcastMode::PatchRow matching.
 */
final class TableBroadcastHelper
{
    public static function encodeRef(string $tableName, string|int $rawRowId): string
    {
        $key = self::resolveKey();
        $digest = hash_hmac('sha256', $tableName.'|'.(string) $rawRowId, $key, true);
        $encoded = rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');

        return substr($encoded, 0, 22);
    }

    private static function resolveKey(): string
    {
        $config = ContainerConfig::config();

        if ($config === null) {
            throw InvalidRowKeyException::missingApplicationKey();
        }

        $hmacKey = $config->get('tabula.security.hmac_key');
        $appKey = $config->get('app.key');

        $raw = is_string($hmacKey) && $hmacKey !== ''
            ? $hmacKey
            : (is_string($appKey) && $appKey !== '' ? $appKey : null);

        if ($raw === null) {
            throw InvalidRowKeyException::missingApplicationKey();
        }

        return HmacSivCipher::decodeKeyMaterial($raw) ?? throw InvalidRowKeyException::missingApplicationKey();
    }
}
