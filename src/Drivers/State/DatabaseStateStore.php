<?php

declare(strict_types=1);

namespace Tabula\Drivers\State;

use Illuminate\Http\Request;
use Tabula\Contracts\StateStore;
use Tabula\Drivers\DatabaseScopedRecordStore;
use Tabula\Drivers\Preferences\PreferenceManager;

/**
 * Database-backed query state persistence driver scoped by owner and optional tenant_scope, auto-disabled for guests.
 */
final class DatabaseStateStore implements StateStore
{
    private readonly DatabaseScopedRecordStore $records;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_user_states',
        private readonly ?PreferenceManager $preferences = null,
    ) {
        $this->records = new DatabaseScopedRecordStore($this->table, 'state', $this->connection);
    }

    public function get(Request $request, string $tableName): ?array
    {
        $row = $this->records->getRecord($request, $tableName, $this->resolveTenantScope($request));

        if ($row === null) {
            return null;
        }

        $raw = $row->state ?? null;

        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
        } else {
            return null;
        }

        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        unset($decoded['now']);

        return $decoded;
    }

    public function put(Request $request, string $tableName, array $state): void
    {
        $sanitized = $state;
        unset($sanitized['now']);

        $encoded = json_encode($sanitized, JSON_THROW_ON_ERROR);
        $attributes = ['state' => $encoded];

        $this->records->upsertRecord(
            $request,
            $tableName,
            $this->resolveTenantScope($request),
            $attributes,
            $attributes,
        );
    }

    public function forget(Request $request, string $tableName): void
    {
        $this->records->deleteRecord($request, $tableName, $this->resolveTenantScope($request));
    }

    private function resolveTenantScope(Request $request): ?string
    {
        return ($this->preferences ?? new PreferenceManager)->resolveTenantScope($request);
    }
}
