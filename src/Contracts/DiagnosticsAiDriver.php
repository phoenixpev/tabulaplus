<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiDiagnosticIntentDriverResponse;
use Tabula\Ai\DTO\AiDiagnosticIntentRequest;

/**
 * Optional capability interface for TableAiDriver implementations that extract
 * schema-constrained diagnostic intents (lookup clauses or target action keys)
 * from natural-language troubleshooting questions.
 */
interface DiagnosticsAiDriver extends TableAiDriver
{
    /**
     * Extract either safe searchable-column lookup predicates (Mode 1)
     * or a target action key / selection check (Mode 2) from a user prompt.
     */
    public function extractDiagnosticIntent(
        AiDiagnosticIntentRequest $request,
    ): AiDiagnosticIntentDriverResponse;
}
