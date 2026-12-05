<?php

declare(strict_types=1);

namespace Tabula\Drivers\State;

use Illuminate\Http\Request;
use Tabula\Contracts\StateStore;

/**
 * Default URL-only query state driver (no server-side state persistence).
 */
final class UrlStateStore implements StateStore
{
    public function get(Request $request, string $tableName): ?array
    {
        return null;
    }

    public function put(Request $request, string $tableName, array $state): void {}

    public function forget(Request $request, string $tableName): void {}
}
