<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageRequest;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Contracts\TableAiApprovalTriageDriver;
use Tabula\Exceptions\AiDriverUnavailableException;

/**
 * Default zero-dependency AI driver throwing AiDriverUnavailableException when no provider is configured.
 */
final class NullAiDriver implements TableAiApprovalTriageDriver
{
    public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function triageApprovals(AiApprovalTriageRequest $request): AiApprovalTriageDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }
}
