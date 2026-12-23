<?php

declare(strict_types=1);

namespace Tabula\Portals\DTO;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonException;

/**
 * Immutable partner portal grant record storing only a SHA-256 hash of the raw tb_pt_* token.
 */
final readonly class PartnerPortalGrantRecord
{
    /**
     * @param  array<string, mixed>  $routeParams
     * @param  array<string, mixed>  $scopeValues
     * @param  list<string>  $allowedColumns
     * @param  list<string>  $allowedEditableColumns
     * @param  list<string>  $allowedActions
     * @param  list<string>  $allowedExportFormats
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $tableClass,
        public string $routeNamePrefix,
        public array $routeParams,
        public ?string $tenantScope,
        public string $label,
        public ?string $recipientEmail,
        public string $tokenHash,
        public string $tokenPrefix,
        public array $scopeValues,
        public array $allowedColumns,
        public array $allowedEditableColumns,
        public array $allowedActions,
        public bool $allowAttachmentsView,
        public bool $allowAttachmentsUpload,
        public bool $allowAttachmentsDelete,
        public bool $allowCommentsView,
        public bool $allowCommentsCreate,
        public bool $allowExports,
        public array $allowedExportFormats,
        public bool $requireOtp,
        public ?int $maxUses,
        public int $useCount,
        public ?int $rateLimitPerMinute,
        public ?string $createdByActorId,
        public CarbonImmutable $expiresAt,
        public ?CarbonImmutable $revokedAt,
        public ?CarbonImmutable $lastAccessedAt,
        public array $metadata,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/', $this->tokenHash) !== 1) {
            throw new InvalidArgumentException('Partner portal grant tokenHash must be a 64-character lowercase SHA-256 hex digest.');
        }

        if ($this->id === '') {
            throw new InvalidArgumentException('Partner portal grant id must not be empty.');
        }

        if ($this->tableName === '') {
            throw new InvalidArgumentException('Partner portal grant tableName must not be empty.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'tableName' => $this->tableName,
            'tableClass' => $this->tableClass,
            'routeNamePrefix' => $this->routeNamePrefix,
            'tenantScope' => $this->tenantScope,
            'label' => $this->label,
            'recipientEmail' => $this->maskedEmail(),
            'tokenHash' => '[redacted]',
            'tokenPrefix' => $this->tokenPrefix,
            'scopeValues' => $this->scopeValues,
            'allowedColumns' => $this->allowedColumns,
            'allowedEditableColumns' => $this->allowedEditableColumns,
            'allowedActions' => $this->allowedActions,
            'requireOtp' => $this->requireOtp,
            'maxUses' => $this->maxUses,
            'useCount' => $this->useCount,
            'expiresAt' => $this->expiresAt->utc()->toIso8601String(),
            'revokedAt' => $this->revokedAt?->utc()->toIso8601String(),
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return $this->expiresAt->utc()->lte($clock);
    }

    public function isMaxUsesExceeded(): bool
    {
        return $this->maxUses !== null && $this->useCount >= $this->maxUses;
    }

    public function isActive(?CarbonImmutable $now = null): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired($now) && ! $this->isMaxUsesExceeded();
    }

    public function status(?CarbonImmutable $now = null): string
    {
        if ($this->isRevoked()) {
            return 'revoked';
        }

        if ($this->isExpired($now) || $this->isMaxUsesExceeded()) {
            return 'expired';
        }

        return 'active';
    }

    public function allowsColumn(string $column): bool
    {
        return in_array($column, $this->allowedColumns, true);
    }

    public function allowsEditableColumn(string $column): bool
    {
        return $this->allowsColumn($column) && in_array($column, $this->allowedEditableColumns, true);
    }

    public function allowsAction(string $actionKey): bool
    {
        return in_array($actionKey, $this->allowedActions, true);
    }

    public function allowsExportFormat(string $format): bool
    {
        if (! $this->allowExports) {
            return false;
        }

        return in_array(strtolower(trim($format)), $this->allowedExportFormats, true);
    }

    public function allowsAnyAttachments(): bool
    {
        return $this->allowAttachmentsView || $this->allowAttachmentsUpload || $this->allowAttachmentsDelete;
    }

    public function allowsAnyComments(): bool
    {
        return $this->allowCommentsView || $this->allowCommentsCreate;
    }

    public function maskedEmail(): ?string
    {
        if ($this->recipientEmail === null || $this->recipientEmail === '') {
            return null;
        }

        $atPos = strpos($this->recipientEmail, '@');

        if ($atPos === false || $atPos === 0) {
            return '***';
        }

        $local = substr($this->recipientEmail, 0, $atPos);
        $domain = substr($this->recipientEmail, $atPos + 1);

        if ($domain === '') {
            return '***';
        }

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    public function withRevokedAt(CarbonImmutable $revokedAt): self
    {
        return new self(
            id: $this->id,
            tableName: $this->tableName,
            tableClass: $this->tableClass,
            routeNamePrefix: $this->routeNamePrefix,
            routeParams: $this->routeParams,
            tenantScope: $this->tenantScope,
            label: $this->label,
            recipientEmail: $this->recipientEmail,
            tokenHash: $this->tokenHash,
            tokenPrefix: $this->tokenPrefix,
            scopeValues: $this->scopeValues,
            allowedColumns: $this->allowedColumns,
            allowedEditableColumns: $this->allowedEditableColumns,
            allowedActions: $this->allowedActions,
            allowAttachmentsView: $this->allowAttachmentsView,
            allowAttachmentsUpload: $this->allowAttachmentsUpload,
            allowAttachmentsDelete: $this->allowAttachmentsDelete,
            allowCommentsView: $this->allowCommentsView,
            allowCommentsCreate: $this->allowCommentsCreate,
            allowExports: $this->allowExports,
            allowedExportFormats: $this->allowedExportFormats,
            requireOtp: $this->requireOtp,
            maxUses: $this->maxUses,
            useCount: $this->useCount,
            rateLimitPerMinute: $this->rateLimitPerMinute,
            createdByActorId: $this->createdByActorId,
            expiresAt: $this->expiresAt,
            revokedAt: $this->revokedAt ?? $revokedAt->utc(),
            lastAccessedAt: $this->lastAccessedAt,
            metadata: $this->metadata,
            createdAt: $this->createdAt,
            updatedAt: $revokedAt->utc(),
        );
    }

    public function withAccessRecorded(CarbonImmutable $accessedAt, bool $incrementUseCount = false): self
    {
        $utc = $accessedAt->utc();

        return new self(
            id: $this->id,
            tableName: $this->tableName,
            tableClass: $this->tableClass,
            routeNamePrefix: $this->routeNamePrefix,
            routeParams: $this->routeParams,
            tenantScope: $this->tenantScope,
            label: $this->label,
            recipientEmail: $this->recipientEmail,
            tokenHash: $this->tokenHash,
            tokenPrefix: $this->tokenPrefix,
            scopeValues: $this->scopeValues,
            allowedColumns: $this->allowedColumns,
            allowedEditableColumns: $this->allowedEditableColumns,
            allowedActions: $this->allowedActions,
            allowAttachmentsView: $this->allowAttachmentsView,
            allowAttachmentsUpload: $this->allowAttachmentsUpload,
            allowAttachmentsDelete: $this->allowAttachmentsDelete,
            allowCommentsView: $this->allowCommentsView,
            allowCommentsCreate: $this->allowCommentsCreate,
            allowExports: $this->allowExports,
            allowedExportFormats: $this->allowedExportFormats,
            requireOtp: $this->requireOtp,
            maxUses: $this->maxUses,
            useCount: $incrementUseCount ? $this->useCount + 1 : $this->useCount,
            rateLimitPerMinute: $this->rateLimitPerMinute,
            createdByActorId: $this->createdByActorId,
            expiresAt: $this->expiresAt,
            revokedAt: $this->revokedAt,
            lastAccessedAt: $utc,
            metadata: $this->metadata,
            createdAt: $this->createdAt,
            updatedAt: $utc,
        );
    }

    /**
     * Serialized representation safe for cache or database persistence (never contains raw tokens).
     *
     * @return array<string, mixed>
     */
    public function toStorageArray(): array
    {
        return [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'table_class' => $this->tableClass,
            'route_name_prefix' => $this->routeNamePrefix,
            'route_params' => $this->routeParams,
            'tenant_scope' => $this->tenantScope,
            'label' => $this->label,
            'recipient_email' => $this->recipientEmail,
            'token_hash' => $this->tokenHash,
            'token_prefix' => $this->tokenPrefix,
            'scope_values' => $this->scopeValues,
            'allowed_columns' => $this->allowedColumns,
            'allowed_editable_columns' => $this->allowedEditableColumns,
            'allowed_actions' => $this->allowedActions,
            'allow_attachments_view' => $this->allowAttachmentsView,
            'allow_attachments_upload' => $this->allowAttachmentsUpload,
            'allow_attachments_delete' => $this->allowAttachmentsDelete,
            'allow_comments_view' => $this->allowCommentsView,
            'allow_comments_create' => $this->allowCommentsCreate,
            'allow_exports' => $this->allowExports,
            'allowed_export_formats' => $this->allowedExportFormats,
            'require_otp' => $this->requireOtp,
            'max_uses' => $this->maxUses,
            'use_count' => $this->useCount,
            'rate_limit_per_minute' => $this->rateLimitPerMinute,
            'created_by_actor_id' => $this->createdByActorId,
            'expires_at' => $this->expiresAt->utc()->toIso8601String(),
            'revoked_at' => $this->revokedAt?->utc()->toIso8601String(),
            'last_accessed_at' => $this->lastAccessedAt?->utc()->toIso8601String(),
            'metadata' => $this->metadata,
            'created_at' => $this->createdAt->utc()->toIso8601String(),
            'updated_at' => $this->updatedAt->utc()->toIso8601String(),
        ];
    }

    /**
     * Public admin summary representation matching PortalGrantSummary (excludes token_hash and raw tokens).
     *
     * @return array<string, mixed>
     */
    public function toSummaryArray(?CarbonImmutable $now = null): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'recipient_email' => $this->recipientEmail,
            'token_prefix' => $this->tokenPrefix,
            'scope_values' => $this->scopeValues,
            'allowed_columns' => $this->allowedColumns,
            'allowed_editable_columns' => $this->allowedEditableColumns,
            'allowed_actions' => $this->allowedActions,
            'allow_attachments_view' => $this->allowAttachmentsView,
            'allow_attachments_upload' => $this->allowAttachmentsUpload,
            'allow_attachments_delete' => $this->allowAttachmentsDelete,
            'allow_comments_view' => $this->allowCommentsView,
            'allow_comments_create' => $this->allowCommentsCreate,
            'allow_exports' => $this->allowExports,
            'allowed_export_formats' => $this->allowedExportFormats,
            'require_otp' => $this->requireOtp,
            'max_uses' => $this->maxUses,
            'use_count' => $this->useCount,
            'expires_at' => $this->expiresAt->utc()->toIso8601String(),
            'revoked_at' => $this->revokedAt?->utc()->toIso8601String(),
            'last_accessed_at' => $this->lastAccessedAt?->utc()->toIso8601String(),
            'created_at' => $this->createdAt->utc()->toIso8601String(),
            'status' => $this->status($now),
        ];
    }

    /**
     * @param  array<string, mixed>|object  $data
     */
    public static function fromStorage(array|object $data): self
    {
        $row = is_array($data) ? $data : (array) $data;

        $tenantScope = isset($row['tenant_scope']) && is_string($row['tenant_scope']) && $row['tenant_scope'] !== ''
            ? $row['tenant_scope']
            : null;
        $recipientEmail = isset($row['recipient_email']) && is_string($row['recipient_email']) && $row['recipient_email'] !== ''
            ? $row['recipient_email']
            : null;
        $createdByActorId = isset($row['created_by_actor_id']) && is_string($row['created_by_actor_id']) && $row['created_by_actor_id'] !== ''
            ? $row['created_by_actor_id']
            : null;
        $createdAt = self::parseTimestamp($row['created_at'] ?? null) ?? CarbonImmutable::now('UTC');
        $updatedAt = self::parseTimestamp($row['updated_at'] ?? null) ?? $createdAt;
        $expiresAt = self::parseTimestamp($row['expires_at'] ?? null) ?? $createdAt;

        return new self(
            id: (string) ($row['id'] ?? ''),
            tableName: (string) ($row['table_name'] ?? ''),
            tableClass: (string) ($row['table_class'] ?? ''),
            routeNamePrefix: (string) ($row['route_name_prefix'] ?? ''),
            routeParams: self::decodeAssocArray($row['route_params'] ?? null),
            tenantScope: $tenantScope,
            label: (string) ($row['label'] ?? ''),
            recipientEmail: $recipientEmail,
            tokenHash: (string) ($row['token_hash'] ?? ''),
            tokenPrefix: (string) ($row['token_prefix'] ?? ''),
            scopeValues: self::decodeAssocArray($row['scope_values'] ?? null),
            allowedColumns: self::decodeStringList($row['allowed_columns'] ?? null),
            allowedEditableColumns: self::decodeStringList($row['allowed_editable_columns'] ?? null),
            allowedActions: self::decodeStringList($row['allowed_actions'] ?? null),
            allowAttachmentsView: (bool) ($row['allow_attachments_view'] ?? false),
            allowAttachmentsUpload: (bool) ($row['allow_attachments_upload'] ?? false),
            allowAttachmentsDelete: (bool) ($row['allow_attachments_delete'] ?? false),
            allowCommentsView: (bool) ($row['allow_comments_view'] ?? false),
            allowCommentsCreate: (bool) ($row['allow_comments_create'] ?? false),
            allowExports: (bool) ($row['allow_exports'] ?? false),
            allowedExportFormats: self::decodeStringList($row['allowed_export_formats'] ?? null),
            requireOtp: (bool) ($row['require_otp'] ?? false),
            maxUses: isset($row['max_uses']) && $row['max_uses'] !== '' ? (int) $row['max_uses'] : null,
            useCount: max(0, (int) ($row['use_count'] ?? 0)),
            rateLimitPerMinute: isset($row['rate_limit_per_minute']) && $row['rate_limit_per_minute'] !== '' ? (int) $row['rate_limit_per_minute'] : null,
            createdByActorId: $createdByActorId,
            expiresAt: $expiresAt,
            revokedAt: self::parseTimestamp($row['revoked_at'] ?? null),
            lastAccessedAt: self::parseTimestamp($row['last_accessed_at'] ?? null),
            metadata: self::decodeAssocArray($row['metadata'] ?? null),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeAssocArray(mixed $value): array
    {
        if (is_array($value)) {
            $out = [];

            foreach ($value as $key => $item) {
                $out[(string) $key] = $item;
            }

            return $out;
        }

        if (is_string($value) && $value !== '') {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }

            if (is_array($decoded)) {
                $out = [];

                foreach ($decoded as $key => $item) {
                    $out[(string) $key] = $item;
                }

                return $out;
            }
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private static function decodeStringList(mixed $value): array
    {
        $items = null;

        if (is_array($value)) {
            $items = $value;
        } elseif (is_string($value) && $value !== '') {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                $items = is_array($decoded) ? $decoded : null;
            } catch (JsonException) {
                $items = null;
            }
        }

        if ($items === null) {
            return [];
        }

        $result = [];

        foreach ($items as $item) {
            if (is_string($item) && $item !== '') {
                $result[] = $item;
            }
        }

        return array_values(array_unique($result));
    }

    private static function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc();
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->utc();
    }
}
