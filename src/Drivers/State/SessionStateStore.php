<?php

declare(strict_types=1);

namespace Tabula\Drivers\State;

use Illuminate\Http\Request;
use Tabula\Contracts\StateStore;

/**
 * Session-backed query state persistence driver respecting the persist_page configuration flag.
 */
final class SessionStateStore implements StateStore
{
    public function __construct(
        private readonly string $keyPrefix = 'tabula.state',
        private readonly bool $persistPage = false,
    ) {}

    public function get(Request $request, string $tableName): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $stored = $request->session()->get($this->sessionKey($tableName));

        if (! is_array($stored) || $stored === []) {
            return null;
        }

        if (! $this->persistPage) {
            unset($stored['page'], $stored['cursor']);
        }

        unset($stored['now']);

        return $stored !== [] ? $stored : null;
    }

    public function put(Request $request, string $tableName, array $state): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $sanitized = $state;

        if (! $this->persistPage) {
            unset($sanitized['page'], $sanitized['cursor']);
        }

        unset($sanitized['now']);

        $request->session()->put($this->sessionKey($tableName), $sanitized);
    }

    public function forget(Request $request, string $tableName): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget($this->sessionKey($tableName));
    }

    private function sessionKey(string $tableName): string
    {
        return "{$this->keyPrefix}.{$tableName}";
    }
}
