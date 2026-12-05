<?php

declare(strict_types=1);

namespace Tabula\Contracts;

interface RowKeyEncoder
{
    public function encode(
        string|int $rawKey,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string;

    public function decode(
        string $token,
        string $tableName,
        string $routeScope = '',
        ?string $actorScope = null,
    ): string|int;
}
