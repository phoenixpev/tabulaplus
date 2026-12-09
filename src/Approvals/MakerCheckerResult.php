<?php

declare(strict_types=1);

namespace Tabula\Approvals;

/**
 * Immutable outcome of evaluating a MakerCheckerGuard against a request actor and row.
 */
final readonly class MakerCheckerResult
{
    /**
     * @param  list<string>  $violatedColumns
     * @param  list<string>  $matchedMakerIds
     */
    public function __construct(
        public bool $allowed,
        public array $violatedColumns = [],
        public ?string $reason = null,
        public bool $canBreakGlass = false,
        public bool $requireBreakGlassReason = true,
        public int $minBreakGlassReasonLength = 10,
        public ?string $actorId = null,
        public array $matchedMakerIds = [],
    ) {}
}
