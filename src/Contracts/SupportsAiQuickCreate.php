<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiQuickCreateDriverResponse;
use Tabula\Ai\DTO\AiQuickCreateRequest;

/**
 * Optional capability interface for TableAiDriver implementations that support
 * schema-constrained Quick-Create pre-fill extraction from unstructured text (FEAT-20).
 */
interface SupportsAiQuickCreate
{
    /**
     * Extract structured QuickCreateField candidate values from an unstructured user snippet.
     * Implementations MUST NOT persist or create records.
     */
    public function extractQuickCreateFields(AiQuickCreateRequest $request): AiQuickCreateDriverResponse;
}
