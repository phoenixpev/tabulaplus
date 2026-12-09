<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\ContainerConfig;

/**
 * Fluent dual-control export approval gate configuration.
 */
final class ExportApprovalConfig
{
    protected ?int $rowThreshold = null;

    protected bool $whenSensitiveColumns = false;

    protected bool $whenUnmaskedSensitiveColumns = false;

    protected bool|Closure $requireWhen = false;

    protected bool|Closure|string $authorizeApprover = false;

    protected bool $disallowSelfApproval = true;

    protected bool $requireRejectionReason = false;

    protected ?int $ttlMinutes = null;

    protected ?Closure $approverResolver = null;

    protected ?string $approverNotificationClass = null;

    protected ?string $requesterNotificationClass = null;

    final protected function __construct() {}

    public static function make(): static
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $config = new self;

        if (isset($data['row_threshold']) && is_numeric($data['row_threshold'])) {
            $config->rowThreshold((int) $data['row_threshold']);
        }

        if (array_key_exists('when_sensitive_columns', $data)) {
            $config->whenSensitiveColumns((bool) $data['when_sensitive_columns']);
        }

        if (array_key_exists('when_unmasked_sensitive_columns', $data)) {
            $config->whenUnmaskedSensitiveColumns((bool) $data['when_unmasked_sensitive_columns']);
        }

        if (isset($data['require_when']) && ($data['require_when'] instanceof Closure || is_bool($data['require_when']))) {
            $config->requireWhen($data['require_when']);
        }

        if (isset($data['authorize_approver']) && ($data['authorize_approver'] instanceof Closure || is_bool($data['authorize_approver']) || is_string($data['authorize_approver']))) {
            $config->authorizeApprover($data['authorize_approver']);
        }

        if (array_key_exists('disallow_self_approval', $data)) {
            $config->disallowSelfApproval((bool) $data['disallow_self_approval']);
        }

        if (array_key_exists('require_rejection_reason', $data)) {
            $config->requireRejectionReason((bool) $data['require_rejection_reason']);
        }

        if (isset($data['ttl_minutes']) && is_numeric($data['ttl_minutes'])) {
            $config->ttlMinutes((int) $data['ttl_minutes']);
        }

        return $config;
    }

    public function rowThreshold(?int $threshold): static
    {
        $this->rowThreshold = $threshold !== null ? max(0, $threshold) : null;

        return $this;
    }

    public function whenSensitiveColumns(bool $require = true): static
    {
        $this->whenSensitiveColumns = $require;

        return $this;
    }

    public function whenUnmaskedSensitiveColumns(bool $require = true): static
    {
        $this->whenUnmaskedSensitiveColumns = $require;

        return $this;
    }

    public function requireWhen(bool|Closure $callback): static
    {
        $this->requireWhen = $callback;

        return $this;
    }

    public function authorizeApprover(bool|Closure|string $callbackOrAbility): static
    {
        $this->authorizeApprover = $callbackOrAbility;

        return $this;
    }

    public function disallowSelfApproval(bool $disallow = true): static
    {
        $this->disallowSelfApproval = $disallow;

        return $this;
    }

    public function requireRejectionReason(bool $require = true): static
    {
        $this->requireRejectionReason = $require;

        return $this;
    }

    public function ttlMinutes(?int $minutes): static
    {
        $this->ttlMinutes = $minutes !== null ? max(1, $minutes) : null;

        return $this;
    }

    public function notifyApprovers(Closure $resolver, string $notification): static
    {
        $this->approverResolver = $resolver;
        $this->approverNotificationClass = $notification;

        return $this;
    }

    public function notifyRequester(?string $notification = null): static
    {
        $this->requesterNotificationClass = $notification !== '' ? $notification : null;

        return $this;
    }

    public function getRowThreshold(): ?int
    {
        return $this->rowThreshold;
    }

    public function triggersOnSensitiveColumns(): bool
    {
        return $this->whenSensitiveColumns;
    }

    public function triggersOnUnmaskedSensitiveColumns(): bool
    {
        return $this->whenUnmaskedSensitiveColumns;
    }

    public function disallowsSelfApproval(): bool
    {
        return $this->disallowSelfApproval;
    }

    public function requiresRejectionReason(): bool
    {
        return $this->requireRejectionReason;
    }

    public function resolveTtlMinutes(): int
    {
        return $this->ttlMinutes ?? ContainerConfig::int('tabula.exports.governance.approval_ttl_minutes', 1440, min: 1);
    }

    public function getApproverResolver(): ?Closure
    {
        return $this->approverResolver;
    }

    public function getApproverNotificationClass(): ?string
    {
        return $this->approverNotificationClass;
    }

    public function getRequesterNotificationClass(): ?string
    {
        return $this->requesterNotificationClass;
    }

    /**
     * @param  list<string>  $columnKeys
     */
    public function evaluateCustomTrigger(Request $request, int $rowCount, array $columnKeys): bool
    {
        if (is_bool($this->requireWhen)) {
            return $this->requireWhen;
        }

        $reflection = new ReflectionFunction($this->requireWhen);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->requireWhen)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'int') {
            return (bool) ($this->requireWhen)($rowCount, $columnKeys, $request);
        }

        return (bool) ($this->requireWhen)($request, $rowCount, $columnKeys);
    }

    public function isApproverAuthorized(Request $request): bool
    {
        if (is_bool($this->authorizeApprover)) {
            return $this->authorizeApprover;
        }

        if (is_string($this->authorizeApprover)) {
            return Gate::forUser($request->user())->allows($this->authorizeApprover);
        }

        $reflection = new ReflectionFunction($this->authorizeApprover);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->authorizeApprover)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) ($this->authorizeApprover)($request->user(), $request);
        }

        return (bool) ($this->authorizeApprover)($request);
    }

    /**
     * @return array{
     *     enabled: bool,
     *     row_threshold: int|null,
     *     triggers_on_sensitive_columns: bool,
     *     triggers_on_unmasked_columns: bool,
     *     ttl_minutes: int,
     * }
     */
    public function toSchemaHints(): array
    {
        return [
            'enabled' => true,
            'row_threshold' => $this->rowThreshold,
            'triggers_on_sensitive_columns' => $this->whenSensitiveColumns,
            'triggers_on_unmasked_columns' => $this->whenUnmaskedSensitiveColumns,
            'ttl_minutes' => $this->resolveTtlMinutes(),
        ];
    }
}
