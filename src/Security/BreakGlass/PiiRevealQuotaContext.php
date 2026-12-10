<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

/**
 * Immutable scope and quota window inputs passed to PiiRevealRateLimiter drivers.
 */
final readonly class PiiRevealQuotaContext
{
    public function __construct(
        public string $actorId,
        public ?string $tenantId,
        public string $tableName,
        public string $columnKey,
        public int $maxReveals,
        public int $decaySeconds,
        public string $scope = 'user_table',
    ) {}

    public function subjectKey(): string
    {
        $tenantPart = $this->tenantId ?? '_';

        return match ($this->scope) {
            'user' => "user|{$tenantPart}|{$this->actorId}",
            'user_column' => "user_column|{$tenantPart}|{$this->actorId}|{$this->tableName}|{$this->columnKey}",
            'table' => "table|{$tenantPart}|{$this->tableName}",
            'tenant' => 'tenant|'.($this->tenantId ?? $this->actorId),
            'tenant_table' => 'tenant_table|'.($this->tenantId ?? $this->actorId)."|{$this->tableName}",
            'global' => 'global',
            default => "user_table|{$tenantPart}|{$this->actorId}|{$this->tableName}",
        };
    }
}
