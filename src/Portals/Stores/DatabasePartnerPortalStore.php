<?php

declare(strict_types=1);

namespace Tabula\Portals\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;
use Tabula\Support\ContainerConfig;

/**
 * SQL PartnerPortalStore backed by tabula_partner_portals and tabula_partner_portal_sessions.
 */
final class DatabasePartnerPortalStore implements PartnerPortalStore
{
    private readonly ?string $connection;

    private readonly string $grantsTable;

    private readonly string $sessionsTable;

    public function __construct(
        ?string $connection = null,
        ?string $grantsTable = null,
        ?string $sessionsTable = null,
    ) {
        $resolvedConnection = $connection ?? ContainerConfig::nullableString('tabula.partner_portals.drivers.database.connection');
        $this->connection = ($resolvedConnection !== null && $resolvedConnection !== '') ? $resolvedConnection : null;
        $this->grantsTable = ($grantsTable !== null && $grantsTable !== '')
            ? $grantsTable
            : ContainerConfig::string('tabula.partner_portals.drivers.database.grants_table', 'tabula_partner_portals');
        $this->sessionsTable = ($sessionsTable !== null && $sessionsTable !== '')
            ? $sessionsTable
            : ContainerConfig::string('tabula.partner_portals.drivers.database.sessions_table', 'tabula_partner_portal_sessions');
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function getConnectionName(): ?string
    {
        return $this->connection;
    }

    public function getGrantsTable(): string
    {
        return $this->grantsTable;
    }

    public function getSessionsTable(): string
    {
        return $this->sessionsTable;
    }

    public function createGrant(PartnerPortalGrantRecord $grant): PartnerPortalGrantRecord
    {
        $this->db()->table($this->grantsTable)->insert([
            'id' => $grant->id,
            'table_name' => $grant->tableName,
            'table_class' => $grant->tableClass,
            'route_name_prefix' => $grant->routeNamePrefix,
            'route_params' => $grant->routeParams !== [] ? json_encode($grant->routeParams, JSON_THROW_ON_ERROR) : null,
            'tenant_scope' => $grant->tenantScope !== '' ? $grant->tenantScope : null,
            'label' => $grant->label,
            'recipient_email' => $grant->recipientEmail,
            'token_hash' => $grant->tokenHash,
            'token_prefix' => $grant->tokenPrefix,
            'scope_values' => json_encode($grant->scopeValues, JSON_THROW_ON_ERROR),
            'allowed_columns' => json_encode($grant->allowedColumns, JSON_THROW_ON_ERROR),
            'allowed_editable_columns' => json_encode($grant->allowedEditableColumns, JSON_THROW_ON_ERROR),
            'allowed_actions' => json_encode($grant->allowedActions, JSON_THROW_ON_ERROR),
            'allow_attachments_view' => $grant->allowAttachmentsView,
            'allow_attachments_upload' => $grant->allowAttachmentsUpload,
            'allow_attachments_delete' => $grant->allowAttachmentsDelete,
            'allow_comments_view' => $grant->allowCommentsView,
            'allow_comments_create' => $grant->allowCommentsCreate,
            'allow_exports' => $grant->allowExports,
            'allowed_export_formats' => json_encode($grant->allowedExportFormats, JSON_THROW_ON_ERROR),
            'require_otp' => $grant->requireOtp,
            'max_uses' => $grant->maxUses,
            'use_count' => $grant->useCount,
            'rate_limit_per_minute' => $grant->rateLimitPerMinute,
            'created_by_actor_id' => $grant->createdByActorId,
            'expires_at' => $this->formatTimestamp($grant->expiresAt),
            'revoked_at' => $grant->revokedAt !== null ? $this->formatTimestamp($grant->revokedAt) : null,
            'last_accessed_at' => $grant->lastAccessedAt !== null ? $this->formatTimestamp($grant->lastAccessedAt) : null,
            'metadata' => $grant->metadata !== [] ? json_encode($grant->metadata, JSON_THROW_ON_ERROR) : null,
            'created_at' => $this->formatTimestamp($grant->createdAt),
            'updated_at' => $this->formatTimestamp($grant->updatedAt),
        ]);

        return $grant;
    }

    public function findGrantById(string $id): ?PartnerPortalGrantRecord
    {
        if ($id === '') {
            return null;
        }

        $row = $this->db()->table($this->grantsTable)->where('id', $id)->first();

        return $row !== null ? PartnerPortalGrantRecord::fromStorage($row) : null;
    }

    public function findGrantByTokenHash(string $tokenHash): ?PartnerPortalGrantRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/', $tokenHash) !== 1) {
            return null;
        }

        $row = $this->db()->table($this->grantsTable)->where('token_hash', $tokenHash)->first();

        return $row !== null ? PartnerPortalGrantRecord::fromStorage($row) : null;
    }

    public function listGrantsForTable(string $tableName, ?string $tenantScope = null): array
    {
        $query = $this->db()->table($this->grantsTable)->where('table_name', $tableName);

        if ($tenantScope === null || $tenantScope === '') {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $items = [];

        foreach ($rows as $row) {
            $items[] = PartnerPortalGrantRecord::fromStorage($row);
        }

        return $items;
    }

    public function revokeGrant(string $id, CarbonImmutable $revokedAt): int
    {
        $ts = $this->formatTimestamp($revokedAt);

        return $this->db()->transaction(function () use ($id, $ts): int {
            $this->db()->table($this->grantsTable)
                ->where('id', $id)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $ts,
                    'updated_at' => $ts,
                ]);

            return $this->db()->table($this->sessionsTable)
                ->where('grant_id', $id)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => $ts,
                    'updated_at' => $ts,
                ]);
        });
    }

    public function recordGrantAccess(string $id, CarbonImmutable $accessedAt): void
    {
        $ts = $this->formatTimestamp($accessedAt);

        $this->db()->table($this->grantsTable)
            ->where('id', $id)
            ->update([
                'last_accessed_at' => $ts,
                'updated_at' => $ts,
            ]);
    }

    public function tryConsumeGrantUse(string $id, CarbonImmutable $accessedAt): bool
    {
        $ts = $this->formatTimestamp($accessedAt);

        $affected = $this->db()->table($this->grantsTable)
            ->where('id', $id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $ts)
            ->where(static function (QueryBuilder $query): void {
                $query->whereNull('max_uses')
                    ->orWhereColumn('use_count', '<', 'max_uses');
            })
            ->update([
                'use_count' => $this->db()->raw('use_count + 1'),
                'last_accessed_at' => $ts,
                'updated_at' => $ts,
            ]);

        return $affected > 0;
    }

    public function createSession(PartnerPortalSessionRecord $session): PartnerPortalSessionRecord
    {
        $this->db()->table($this->sessionsTable)->insert([
            'id' => $session->id,
            'grant_id' => $session->grantId,
            'session_token_hash' => $session->sessionTokenHash,
            'ip_hash' => $session->ipHash,
            'user_agent_hash' => $session->userAgentHash,
            'expires_at' => $this->formatTimestamp($session->expiresAt),
            'revoked_at' => $session->revokedAt !== null ? $this->formatTimestamp($session->revokedAt) : null,
            'last_seen_at' => $session->lastSeenAt !== null ? $this->formatTimestamp($session->lastSeenAt) : null,
            'created_at' => $this->formatTimestamp($session->createdAt),
            'updated_at' => $this->formatTimestamp($session->updatedAt),
        ]);

        return $session;
    }

    public function findSessionByTokenHash(string $sessionTokenHash): ?PartnerPortalSessionRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sessionTokenHash) !== 1) {
            return null;
        }

        $row = $this->db()->table($this->sessionsTable)
            ->where('session_token_hash', $sessionTokenHash)
            ->first();

        return $row !== null ? PartnerPortalSessionRecord::fromStorage($row) : null;
    }

    public function touchSession(string $sessionId, CarbonImmutable $seenAt): void
    {
        $ts = $this->formatTimestamp($seenAt);

        $this->db()->table($this->sessionsTable)
            ->where('id', $sessionId)
            ->whereNull('revoked_at')
            ->update([
                'last_seen_at' => $ts,
                'updated_at' => $ts,
            ]);
    }

    public function revokeSession(string $sessionId, CarbonImmutable $revokedAt): void
    {
        $ts = $this->formatTimestamp($revokedAt);

        $this->db()->table($this->sessionsTable)
            ->where('id', $sessionId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $ts,
                'updated_at' => $ts,
            ]);
    }

    public function revokeAllSessionsForGrant(string $grantId, CarbonImmutable $revokedAt): int
    {
        $ts = $this->formatTimestamp($revokedAt);

        return $this->db()->table($this->sessionsTable)
            ->where('grant_id', $grantId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $ts,
                'updated_at' => $ts,
            ]);
    }

    public function prune(CarbonImmutable $grantCutoff, CarbonImmutable $sessionCutoff): array
    {
        $grantCutoffSql = $this->formatTimestamp($grantCutoff);
        $sessionCutoffSql = $this->formatTimestamp($sessionCutoff);

        return $this->db()->transaction(function () use ($grantCutoffSql, $sessionCutoffSql): array {
            $prunedSessions = $this->db()->table($this->sessionsTable)
                ->where(static function (QueryBuilder $query) use ($sessionCutoffSql): void {
                    $query->where('expires_at', '<=', $sessionCutoffSql)
                        ->orWhere(static function (QueryBuilder $revoked) use ($sessionCutoffSql): void {
                            $revoked->whereNotNull('revoked_at')
                                ->where('revoked_at', '<=', $sessionCutoffSql);
                        });
                })
                ->delete();

            $grantIds = $this->db()->table($this->grantsTable)
                ->where(static function (QueryBuilder $query) use ($grantCutoffSql): void {
                    $query->where('expires_at', '<=', $grantCutoffSql)
                        ->orWhere(static function (QueryBuilder $revoked) use ($grantCutoffSql): void {
                            $revoked->whereNotNull('revoked_at')
                                ->where('revoked_at', '<=', $grantCutoffSql);
                        });
                })
                ->pluck('id')
                ->all();

            $prunedGrants = 0;

            if ($grantIds !== []) {
                $stringIds = array_map(static fn (mixed $id): string => (string) $id, $grantIds);

                foreach (array_chunk($stringIds, 500) as $chunk) {
                    $prunedSessions += $this->db()->table($this->sessionsTable)
                        ->whereIn('grant_id', $chunk)
                        ->delete();
                    $prunedGrants += $this->db()->table($this->grantsTable)
                        ->whereIn('id', $chunk)
                        ->delete();
                }
            }

            return [
                'grants' => $prunedGrants,
                'sessions' => $prunedSessions,
            ];
        });
    }

    private function formatTimestamp(CarbonImmutable $timestamp): string
    {
        return $timestamp->utc()->format('Y-m-d H:i:s');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
