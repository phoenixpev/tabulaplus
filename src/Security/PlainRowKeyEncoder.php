<?php

declare(strict_types=1);

namespace Tabula\Security;

use Tabula\Contracts\RowKeyEncoder;
use Tabula\Exceptions\InvalidRowKeyException;

/**
 * Opt-out plain row key encoder preserving integer vs string primary key types on decode.
 */
final class PlainRowKeyEncoder implements RowKeyEncoder
{
    public function encode(
        string|int $rawKey,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string {
        $encoded = (string) $rawKey;

        if ($encoded === '') {
            throw InvalidRowKeyException::malformed();
        }

        return $encoded;
    }

    public function decode(
        string $token,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string|int {
        if ($token === '') {
            throw InvalidRowKeyException::malformed();
        }

        if ($token === '0' || (preg_match('/^-?[1-9][0-9]*$/', $token) === 1 && filter_var($token, FILTER_VALIDATE_INT) !== false)) {
            return (int) $token;
        }

        return $token;
    }
}
