<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;

/**
 * Immutable calendar-aligned window target used by AiTokenBudgetStore for reservation and metering.
 */
final readonly class AiTokenBudgetWindow
{
    public function __construct(
        public AiTokenBudgetScope $scope,
        public string $subjectKey,
        public string $windowKey,
        public CarbonImmutable $resetAt,
        public ?int $limit,
        public ?string $tenantId = null,
        public ?string $actorId = null,
    ) {}
}
