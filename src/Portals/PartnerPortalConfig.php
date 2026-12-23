<?php

declare(strict_types=1);

namespace Tabula\Portals;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Support\ContainerConfig;

/**
 * Per-table declarative configuration ceiling for scoped interactive partner portals.
 */
final class PartnerPortalConfig
{
    /** @var array<string, string> */
    private array $scopeColumns = [];

    private ?Closure $applyScopeUsing = null;

    private ?Closure $matchesRowUsing = null;

    /** @var list<string> */
    private array $allowedColumns = [];

    /** @var list<string> */
    private array $allowedEditableColumns = [];

    /** @var list<string> */
    private array $allowedActions = [];

    private bool $allowBulkActions = false;

    private bool $allowAttachmentsView = false;

    private bool $allowAttachmentsUpload = false;

    private bool $allowAttachmentsDelete = false;

    private bool $allowCommentsView = false;

    private bool $allowCommentsCreate = false;

    private bool $allowExports = false;

    /** @var list<string> */
    private array $allowedExportFormats = ['csv'];

    private bool $requireOtpByDefault = false;

    private bool $forceOtp = false;

    private int $defaultTtlDays = 14;

    private int $maxTtlDays = 90;

    private int $sessionTtlMinutes = 60;

    private int $otpTtlSeconds = 600;

    private int $otpMaxAttempts = 5;

    private int $otpResendCooldownSeconds = 60;

    private ?Closure $exposeScopeSummaryUsing = null;

    private bool|Closure $authorizeManage = true;

    private ?Closure $authorizeEditUsing = null;

    private ?Closure $authorizeActionUsing = null;

    private ?Closure $authorizeAttachmentUsing = null;

    private ?Closure $authorizeCommentUsing = null;

    private ?string $storeDriver = null;

    private function __construct()
    {
        $this->maxTtlDays = max(1, ContainerConfig::int('tabula.partner_portals.max_ttl_days', 90, 1));
        $defaultTtl = ContainerConfig::int('tabula.partner_portals.default_ttl_days', 14, 1);
        $this->defaultTtlDays = min($defaultTtl, $this->maxTtlDays);
        $this->sessionTtlMinutes = max(5, min(1440, ContainerConfig::int('tabula.partner_portals.default_session_ttl_minutes', 60, 5)));
        $this->otpTtlSeconds = max(60, min(1800, ContainerConfig::int('tabula.partner_portals.otp_ttl_seconds', 600, 60)));
        $this->otpMaxAttempts = max(1, min(20, ContainerConfig::int('tabula.partner_portals.otp_max_attempts', 5, 1)));
        $this->otpResendCooldownSeconds = max(10, min(600, ContainerConfig::int('tabula.partner_portals.otp_resend_cooldown_seconds', 60, 10)));
    }

    public static function make(): self
    {
        return new self;
    }

    public function scopeColumn(string $scopeKey, ?string $column = null): self
    {
        $normalizedKey = trim($scopeKey);

        if (preg_match('/^[a-zA-Z0-9_.-]+$/', $normalizedKey) !== 1) {
            throw new InvalidArgumentException("Invalid partner portal scope key [{$scopeKey}].");
        }

        $targetColumn = $column !== null ? trim($column) : $normalizedKey;

        if (preg_match('/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*$/', $targetColumn) !== 1) {
            throw new InvalidArgumentException("Invalid partner portal scope column [{$targetColumn}].");
        }

        $this->scopeColumns[$normalizedKey] = $targetColumn;

        return $this;
    }

    /**
     * @param  array<int|string, string>  $map
     */
    public function scopeColumns(array $map): self
    {
        foreach ($map as $key => $value) {
            if (is_int($key)) {
                $this->scopeColumn($value);
            } else {
                $this->scopeColumn($key, $value);
            }
        }

        return $this;
    }

    public function applyScopeUsing(Closure $callback): self
    {
        $this->applyScopeUsing = $callback;

        return $this;
    }

    public function matchesRowUsing(Closure $callback): self
    {
        $this->matchesRowUsing = $callback;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function allowedColumns(array $columns): self
    {
        $this->allowedColumns = self::normalizeStringList($columns);

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function allowedEditableColumns(array $columns): self
    {
        $this->allowedEditableColumns = self::normalizeStringList($columns);

        return $this;
    }

    /**
     * @param  list<string>  $actionKeys
     */
    public function allowedActions(array $actionKeys): self
    {
        $this->allowedActions = self::normalizeStringList($actionKeys);

        return $this;
    }

    public function allowBulkActions(bool $allow = false): self
    {
        $this->allowBulkActions = $allow;

        return $this;
    }

    public function allowAttachments(bool $view = false, bool $upload = false, bool $delete = false): self
    {
        $this->allowAttachmentsView = $view;
        $this->allowAttachmentsUpload = $upload;
        $this->allowAttachmentsDelete = $delete;

        return $this;
    }

    public function allowComments(bool $view = false, bool $create = false): self
    {
        $this->allowCommentsView = $view;
        $this->allowCommentsCreate = $create;

        return $this;
    }

    /**
     * @param  list<string>  $formats
     */
    public function allowExports(bool $allow = false, array $formats = ['csv']): self
    {
        $this->allowExports = $allow;
        $normalized = [];

        foreach ($formats as $format) {
            $item = strtolower(trim($format));

            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        $this->allowedExportFormats = array_values(array_unique($normalized));

        return $this;
    }

    public function requireOtpByDefault(bool $require = false): self
    {
        $this->requireOtpByDefault = $require;

        return $this;
    }

    public function forceOtp(bool $force = false): self
    {
        $this->forceOtp = $force;

        return $this;
    }

    public function defaultTtlDays(int $days = 14): self
    {
        if ($days < 1) {
            throw new InvalidArgumentException('Partner portal defaultTtlDays must be at least 1.');
        }

        $this->defaultTtlDays = $days;

        return $this;
    }

    public function maxTtlDays(int $days = 90): self
    {
        if ($days < 1) {
            throw new InvalidArgumentException('Partner portal maxTtlDays must be at least 1.');
        }

        $this->maxTtlDays = $days;

        return $this;
    }

    public function sessionTtlMinutes(int $minutes = 60): self
    {
        $this->sessionTtlMinutes = max(5, min(1440, $minutes));

        return $this;
    }

    public function otpTtlSeconds(int $seconds = 600): self
    {
        $this->otpTtlSeconds = max(60, min(1800, $seconds));

        return $this;
    }

    public function otpMaxAttempts(int $attempts = 5): self
    {
        $this->otpMaxAttempts = max(1, min(20, $attempts));

        return $this;
    }

    public function otpResendCooldownSeconds(int $seconds = 60): self
    {
        $this->otpResendCooldownSeconds = max(10, min(600, $seconds));

        return $this;
    }

    public function exposeScopeSummaryUsing(?Closure $formatter): self
    {
        $this->exposeScopeSummaryUsing = $formatter;

        return $this;
    }

    public function authorizeManage(bool|Closure $callback): self
    {
        $this->authorizeManage = $callback;

        return $this;
    }

    public function authorizeEditUsing(?Closure $callback): self
    {
        $this->authorizeEditUsing = $callback;

        return $this;
    }

    public function authorizeActionUsing(?Closure $callback): self
    {
        $this->authorizeActionUsing = $callback;

        return $this;
    }

    public function authorizeAttachmentUsing(?Closure $callback): self
    {
        $this->authorizeAttachmentUsing = $callback;

        return $this;
    }

    public function authorizeCommentUsing(?Closure $callback): self
    {
        $this->authorizeCommentUsing = $callback;

        return $this;
    }

    public function store(?string $driver): self
    {
        $this->storeDriver = is_string($driver) && trim($driver) !== '' ? trim($driver) : null;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getScopeColumns(): array
    {
        return $this->scopeColumns;
    }

    public function hasScopeKey(string $scopeKey): bool
    {
        return array_key_exists($scopeKey, $this->scopeColumns);
    }

    public function getScopeColumn(string $scopeKey): ?string
    {
        return $this->scopeColumns[$scopeKey] ?? null;
    }

    public function getApplyScopeUsing(): ?Closure
    {
        return $this->applyScopeUsing;
    }

    public function getMatchesRowUsing(): ?Closure
    {
        return $this->matchesRowUsing;
    }

    /**
     * @return list<string>
     */
    public function getAllowedColumns(): array
    {
        return $this->allowedColumns;
    }

    /**
     * @return list<string>
     */
    public function getAllowedEditableColumns(): array
    {
        return array_values(array_intersect($this->allowedEditableColumns, $this->allowedColumns));
    }

    /**
     * @return list<string>
     */
    public function getAllowedActions(): array
    {
        return $this->allowedActions;
    }

    public function allowsBulkActions(): bool
    {
        return $this->allowBulkActions;
    }

    public function allowsAttachmentsView(): bool
    {
        return $this->allowAttachmentsView;
    }

    public function allowsAttachmentsUpload(): bool
    {
        return $this->allowAttachmentsUpload;
    }

    public function allowsAttachmentsDelete(): bool
    {
        return $this->allowAttachmentsDelete;
    }

    public function allowsCommentsView(): bool
    {
        return $this->allowCommentsView;
    }

    public function allowsCommentsCreate(): bool
    {
        return $this->allowCommentsCreate;
    }

    public function allowsExports(): bool
    {
        return $this->allowExports;
    }

    /**
     * @return list<string>
     */
    public function getAllowedExportFormats(): array
    {
        return $this->allowedExportFormats;
    }

    public function requiresOtpByDefault(): bool
    {
        return $this->forceOtp || $this->requireOtpByDefault;
    }

    public function forcesOtp(): bool
    {
        return $this->forceOtp;
    }

    public function getDefaultTtlDays(): int
    {
        return min($this->defaultTtlDays, $this->maxTtlDays);
    }

    public function getMaxTtlDays(): int
    {
        return $this->maxTtlDays;
    }

    public function getSessionTtlMinutes(): int
    {
        return $this->sessionTtlMinutes;
    }

    public function getOtpTtlSeconds(): int
    {
        return $this->otpTtlSeconds;
    }

    public function getOtpMaxAttempts(): int
    {
        return $this->otpMaxAttempts;
    }

    public function getOtpResendCooldownSeconds(): int
    {
        return $this->otpResendCooldownSeconds;
    }

    public function getExposeScopeSummaryUsing(): ?Closure
    {
        return $this->exposeScopeSummaryUsing;
    }

    public function getStoreDriver(): ?string
    {
        return $this->storeDriver;
    }

    public function canManage(Request $request): bool
    {
        if (is_bool($this->authorizeManage)) {
            return $this->authorizeManage;
        }

        return (bool) ($this->authorizeManage)($request);
    }

    public function canEditRow(mixed $row, PartnerPortalGrantRecord $grant, Request $request): bool
    {
        if ($this->authorizeEditUsing === null) {
            return true;
        }

        return (bool) ($this->authorizeEditUsing)($row, $grant, $request);
    }

    public function canRunActionOnRow(mixed $row, PartnerPortalGrantRecord $grant, Request $request): bool
    {
        if ($this->authorizeActionUsing === null) {
            return true;
        }

        return (bool) ($this->authorizeActionUsing)($row, $grant, $request);
    }

    public function canAccessAttachment(mixed $row, PartnerPortalGrantRecord $grant, Request $request): bool
    {
        if ($this->authorizeAttachmentUsing === null) {
            return true;
        }

        return (bool) ($this->authorizeAttachmentUsing)($row, $grant, $request);
    }

    public function canAccessComment(mixed $row, PartnerPortalGrantRecord $grant, Request $request): bool
    {
        if ($this->authorizeCommentUsing === null) {
            return true;
        }

        return (bool) ($this->authorizeCommentUsing)($row, $grant, $request);
    }

    /**
     * @param  array<string, mixed>  $scopeValues
     */
    public function formatScopeSummary(array $scopeValues, PartnerPortalGrantRecord $grant): ?string
    {
        if ($this->exposeScopeSummaryUsing === null) {
            return null;
        }

        $summary = ($this->exposeScopeSummaryUsing)($scopeValues, $grant);

        return is_string($summary) && trim($summary) !== '' ? trim($summary) : null;
    }

    /**
     * Schema metadata matching TablePartnerPortalSchema.
     *
     * @return array<string, mixed>
     */
    public function toSchema(PartnerPortalGrantRecord $grant): array
    {
        return [
            'enabled' => true,
            'label' => $grant->label,
            'expires_at' => $grant->expiresAt->utc()->toIso8601String(),
            'scope_summary' => $this->formatScopeSummary($grant->scopeValues, $grant),
            'require_otp' => $grant->requireOtp,
            'allow_comments' => ($grant->allowCommentsView && $this->allowCommentsView)
                || ($grant->allowCommentsCreate && $this->allowCommentsCreate),
            'allow_attachments' => ($grant->allowAttachmentsView && $this->allowAttachmentsView)
                || ($grant->allowAttachmentsUpload && $this->allowAttachmentsUpload)
                || ($grant->allowAttachmentsDelete && $this->allowAttachmentsDelete),
            'allow_exports' => $grant->allowExports && $this->allowExports,
        ];
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private static function normalizeStringList(array $items): array
    {
        $normalized = [];

        foreach ($items as $item) {
            $trimmed = trim($item);

            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }
}
