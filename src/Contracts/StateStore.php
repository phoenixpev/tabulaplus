<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;

/**
 * Pluggable query-state persistence driver contract (URL, session, database, or custom).
 */
interface StateStore
{
    /**
     * @return array<string, mixed>|null
     */
    public function get(Request $request, string $tableName): ?array;

    /**
     * @param  array<string, mixed>  $state
     */
    public function put(Request $request, string $tableName, array $state): void;

    public function forget(Request $request, string $tableName): void;
}
