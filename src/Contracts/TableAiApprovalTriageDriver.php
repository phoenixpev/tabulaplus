<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageRequest;

/**
 * Optional companion interface for AI drivers supporting actor-scoped, PII-free approval queue triage.
 * Extends TableAiDriver to maintain 100% backwards compatibility with existing custom drivers.
 */
interface TableAiApprovalTriageDriver extends TableAiDriver
{
    /**
     * Produce a grounded triage brief, priority callouts, and candidate filter chips
     * strictly from server-computed approval queue aggregates (zero raw PII).
     */
    public function triageApprovals(AiApprovalTriageRequest $request): AiApprovalTriageDriverResponse;
}
