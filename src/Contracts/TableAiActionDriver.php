<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiActionDriverResponse;
use Tabula\Ai\DTO\AiActionRequest;

/**
 * Companion contract for AI drivers supporting schema-constrained row and bulk action proposals.
 * Extends TableAiDriver to guarantee 100% backwards compatibility with existing driver implementations.
 */
interface TableAiActionDriver extends TableAiDriver
{
    /**
     * Propose a single allowlisted row or bulk action, target selection/query mode, and pre-filled input values.
     * Implementations MUST NEVER execute mutations or expect raw row data.
     */
    public function proposeAction(AiActionRequest $request): AiActionDriverResponse;
}
