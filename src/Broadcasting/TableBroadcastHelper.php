<?php

declare(strict_types=1);

namespace Tabula\Broadcasting;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Tabula\Exceptions\InvalidRowKeyException;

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
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            throw InvalidRowKeyException::missingApplicationKey();
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $hmacKey = $repo->get('tabula.security.hmac_key');
        $appKey = $repo->get('app.key');

        $raw = is_string($hmacKey) && $hmacKey !== ''
            ? $hmacKey
            : (is_string($appKey) && $appKey !== '' ? $appKey : null);

        if ($raw === null) {
            throw InvalidRowKeyException::missingApplicationKey();
        }

        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);

            if (! is_string($decoded) || $decoded === '') {
                throw InvalidRowKeyException::missingApplicationKey();
            }

            return $decoded;
        }

        return $raw;
    }
}
