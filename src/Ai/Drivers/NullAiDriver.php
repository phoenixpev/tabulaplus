<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Tabula\Ai\DTO\AiActionDriverResponse;
use Tabula\Ai\DTO\AiActionRequest;
use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageRequest;
use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiBatchEditRequest;
use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiFormattingRequest;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiFormulaRequest;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;
use Tabula\Contracts\ConditionalFormattingAiDriver;
use Tabula\Contracts\TableAiActionDriver;
use Tabula\Contracts\TableAiApprovalTriageDriver;
use Tabula\Contracts\TableAiBatchEditDriver;
use Tabula\Contracts\TableAiFormulaDriver;
use Tabula\Contracts\TableAiSimulationDriver;
use Tabula\Exceptions\AiDriverUnavailableException;

/**
 * Default zero-dependency AI driver throwing AiDriverUnavailableException when no provider is configured.
 */
final class NullAiDriver implements ConditionalFormattingAiDriver, TableAiActionDriver, TableAiApprovalTriageDriver, TableAiBatchEditDriver, TableAiFormulaDriver, TableAiSimulationDriver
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

    public function proposeAction(AiActionRequest $request): AiActionDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null', reason: 'unconfigured_driver');
    }

    public function proposeBatchEdits(AiBatchEditRequest $request): AiBatchEditDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function proposeFormattingRules(AiFormattingRequest $request): AiFormattingDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function authorFormula(AiFormulaRequest $request): AiFormulaDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function proposeWhatIfSimulation(AiWhatIfSimulationRequest $request): AiWhatIfSimulationDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }

    public function triageApprovals(AiApprovalTriageRequest $request): AiApprovalTriageDriverResponse
    {
        throw AiDriverUnavailableException::unconfigured('null');
    }
}
