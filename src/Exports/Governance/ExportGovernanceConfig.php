<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Closure;

/**
 * Root fluent export governance configuration attached to ExportConfig::governance().
 */
final class ExportGovernanceConfig
{
    protected ?ExportReasonConfig $reason = null;

    /** @var array<string, ExportRedactionProfile> */
    protected array $redactionProfiles = [];

    protected Closure|string|null $redactionProfileResolver = null;

    protected ?ExportQuotaConfig $quota = null;

    protected ?ExportApprovalConfig $approval = null;

    protected bool $auditEnabled = true;

    protected ?string $auditStore = null;

    protected bool $auditIncludeFilterSnapshot = true;

    final protected function __construct() {}

    public static function make(): static
    {
        return new self;
    }

    public function reason(ExportReasonConfig $config): static
    {
        $this->reason = $config;

        return $this;
    }

    /**
     * @param  list<ExportRedactionProfile>|array<string, ExportRedactionProfile>  $profiles
     */
    public function redactionProfiles(array $profiles): static
    {
        $indexed = [];

        foreach ($profiles as $profile) {
            if ($profile instanceof ExportRedactionProfile) {
                $indexed[$profile->getName()] = $profile;
            }
        }

        $this->redactionProfiles = $indexed;

        return $this;
    }

    public function resolveRedactionProfile(Closure|string $resolver): static
    {
        $this->redactionProfileResolver = $resolver;

        return $this;
    }

    public function quota(ExportQuotaConfig $config): static
    {
        $this->quota = $config;

        return $this;
    }

    public function approval(ExportApprovalConfig $config): static
    {
        $this->approval = $config;

        return $this;
    }

    public function audit(
        bool $enabled = true,
        ?string $store = null,
        bool $includeFilterSnapshot = true,
    ): static {
        $this->auditEnabled = $enabled;
        $this->auditStore = $store;
        $this->auditIncludeFilterSnapshot = $includeFilterSnapshot;

        return $this;
    }

    public function getReason(): ?ExportReasonConfig
    {
        return $this->reason;
    }

    /**
     * @return array<string, ExportRedactionProfile>
     */
    public function getRedactionProfiles(): array
    {
        return $this->redactionProfiles;
    }

    public function getRedactionProfile(?string $name): ?ExportRedactionProfile
    {
        if ($name === null || $name === '') {
            return null;
        }

        return $this->redactionProfiles[$name] ?? null;
    }

    public function getRedactionProfileResolver(): Closure|string|null
    {
        return $this->redactionProfileResolver;
    }

    public function getQuota(): ?ExportQuotaConfig
    {
        return $this->quota;
    }

    public function getApproval(): ?ExportApprovalConfig
    {
        return $this->approval;
    }

    public function isAuditEnabled(): bool
    {
        return $this->auditEnabled;
    }

    public function getAuditStore(): ?string
    {
        if (! $this->auditEnabled) {
            return 'event_only';
        }

        return $this->auditStore;
    }

    public function shouldIncludeAuditFilterSnapshot(): bool
    {
        return $this->auditIncludeFilterSnapshot;
    }
}
