<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;

/**
 * Pluggable AI assistant adapter contract for natural-language querying, aggregate summarization, and import mapping.
 */
interface TableAiDriver
{
    /**
     * Translate a natural-language user prompt into a schema-constrained TableQueryState patch.
     */
    public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse;

    /**
     * Produce an executive brief and anomaly callouts from server-computed aggregates.
     */
    public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse;

    /**
     * Suggest confidence-scored header-to-ImportColumn mappings and normalization hints.
     */
    public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse;
}
