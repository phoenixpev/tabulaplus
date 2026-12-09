<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tabula\Ai\DTO\AiActionDriverResponse;
use Tabula\Ai\DTO\AiActionRequest;
use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiBatchEditRequest;
use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiFormattingRequest;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiFormulaRequest;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationDriverResponse;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiQuickCreateDriverResponse;
use Tabula\Ai\DTO\AiQuickCreateRequest;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\DTO\AiSavedViewRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;
use Tabula\Contracts\ConditionalFormattingAiDriver;
use Tabula\Contracts\OutlierInvestigationAiDriver;
use Tabula\Contracts\SupportsAiQuickCreate;
use Tabula\Contracts\SupportsAiSavedViews;
use Tabula\Contracts\TableAiActionDriver;
use Tabula\Contracts\TableAiBatchEditDriver;
use Tabula\Contracts\TableAiDriver;
use Tabula\Contracts\TableAiFormulaDriver;
use Tabula\Contracts\TableAiSimulationDriver;
use Throwable;

/**
 * Deterministic in-memory test double for TableAiDriver and extension driver contracts with fluent stubbing, request recording, and privacy assertions.
 */
final class ArrayFakeAiDriver implements ConditionalFormattingAiDriver, OutlierInvestigationAiDriver, SupportsAiQuickCreate, SupportsAiSavedViews, TableAiActionDriver, TableAiBatchEditDriver, TableAiDriver, TableAiFormulaDriver, TableAiSimulationDriver
{
    private AiQueryDriverResponse|Closure|null $queryResponder = null;

    private AiSummaryDriverResponse|Closure|null $summaryResponder = null;

    private AiImportAssistDriverResponse|Closure|null $importAssistResponder = null;

    private AiActionDriverResponse|Closure|null $actionResponder = null;

    private AiBatchEditDriverResponse|Closure|null $batchEditResponder = null;

    private AiFormattingDriverResponse|Closure|null $formattingResponder = null;

    private AiFormulaDriverResponse|Closure|null $formulaResponder = null;

    private AiSavedViewDriverResponse|Closure|null $savedViewResponder = null;

    private AiQuickCreateDriverResponse|Closure|null $quickCreateResponder = null;

    private AiOutlierInvestigationDriverResponse|Closure|null $outlierResponder = null;

    private AiWhatIfSimulationDriverResponse|Closure|null $whatIfSimulationResponder = null;

    private ?Throwable $globalFailure = null;

    /** @var array<string, Throwable> */
    private array $capabilityFailures = [];

    /** @var list<AiQueryRequest> */
    private array $recordedQueries = [];

    /** @var list<AiSummaryRequest> */
    private array $recordedSummaries = [];

    /** @var list<AiImportAssistRequest> */
    private array $recordedImportAssists = [];

    /** @var list<AiActionRequest> */
    private array $recordedActions = [];

    /** @var list<AiBatchEditRequest> */
    private array $recordedBatchEdits = [];

    /** @var list<AiFormattingRequest> */
    private array $recordedFormattings = [];

    /** @var list<AiFormulaRequest> */
    private array $recordedFormulas = [];

    /** @var list<AiSavedViewRequest> */
    private array $recordedSavedViews = [];

    /** @var list<AiQuickCreateRequest> */
    private array $recordedQuickCreates = [];

    private ?string $lastRequestedResponseLocale = null;

    /** @var list<AiOutlierInvestigationRequest> */
    private array $recordedOutlierInvestigations = [];

    /** @var list<AiWhatIfSimulationRequest> */
    private array $recordedWhatIfSimulations = [];

    /**
     * @param  AiQueryDriverResponse|Closure(AiQueryRequest): (AiQueryDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithQuery(AiQueryDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['query']);
        $this->globalFailure = null;

        if ($response instanceof AiQueryDriverResponse || $response instanceof Closure) {
            $this->queryResponder = $response;

            return $this;
        }

        $this->queryResponder = $this->normalizeQueryResponse($response);

        return $this;
    }

    /**
     * @param  AiSummaryDriverResponse|Closure(AiSummaryRequest): (AiSummaryDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithSummary(AiSummaryDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['summarize']);
        $this->globalFailure = null;

        if ($response instanceof AiSummaryDriverResponse || $response instanceof Closure) {
            $this->summaryResponder = $response;

            return $this;
        }

        $this->summaryResponder = $this->normalizeSummaryResponse($response);

        return $this;
    }

    /**
     * @param  AiImportAssistDriverResponse|Closure(AiImportAssistRequest): (AiImportAssistDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithImportAssist(AiImportAssistDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['import_assist']);
        $this->globalFailure = null;

        if ($response instanceof AiImportAssistDriverResponse || $response instanceof Closure) {
            $this->importAssistResponder = $response;

            return $this;
        }

        $this->importAssistResponder = $this->normalizeImportAssistResponse($response);

        return $this;
    }

    /**
     * @param  AiActionDriverResponse|Closure(AiActionRequest): (AiActionDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function fakeActionResponse(AiActionDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['action_propose']);
        $this->globalFailure = null;

        if ($response instanceof AiActionDriverResponse || $response instanceof Closure) {
            $this->actionResponder = $response;

            return $this;
        }

        $this->actionResponder = $this->normalizeActionResponse($response);

        return $this;
    }

    /**
     * @param  AiBatchEditDriverResponse|Closure(AiBatchEditRequest): (AiBatchEditDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithBatchEdits(AiBatchEditDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['batch_edits']);
        $this->globalFailure = null;

        if ($response instanceof AiBatchEditDriverResponse || $response instanceof Closure) {
            $this->batchEditResponder = $response;

            return $this;
        }

        $this->batchEditResponder = $this->normalizeBatchEditResponse($response);

        return $this;
    }

    /**
     * @param  AiFormattingDriverResponse|Closure(AiFormattingRequest): (AiFormattingDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithFormatting(AiFormattingDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['conditional_formatting']);
        $this->globalFailure = null;

        if ($response instanceof AiFormattingDriverResponse || $response instanceof Closure) {
            $this->formattingResponder = $response;

            return $this;
        }

        $this->formattingResponder = $this->normalizeFormattingResponse($response);

        return $this;
    }

    /**
     * @param  AiFormulaDriverResponse|Closure(AiFormulaRequest): (AiFormulaDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithFormula(AiFormulaDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['formula_columns']);
        $this->globalFailure = null;

        if ($response instanceof AiFormulaDriverResponse || $response instanceof Closure) {
            $this->formulaResponder = $response;

            return $this;
        }

        $this->formulaResponder = $this->normalizeFormulaResponse($response);

        return $this;
    }

    /**
     * @param  AiSavedViewDriverResponse|Closure(AiSavedViewRequest): (AiSavedViewDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithSavedView(AiSavedViewDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['saved_views']);
        $this->globalFailure = null;

        if ($response instanceof AiSavedViewDriverResponse || $response instanceof Closure) {
            $this->savedViewResponder = $response;

            return $this;
        }

        $this->savedViewResponder = $this->normalizeSavedViewResponse($response);

        return $this;
    }

    /**
     * @param  AiOutlierInvestigationDriverResponse|Closure(AiOutlierInvestigationRequest): (AiOutlierInvestigationDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithOutlierInvestigation(AiOutlierInvestigationDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['outlier_investigation']);
        $this->globalFailure = null;

        if ($response instanceof AiOutlierInvestigationDriverResponse || $response instanceof Closure) {
            $this->outlierResponder = $response;

            return $this;
        }

        $this->outlierResponder = $this->normalizeOutlierInvestigationResponse($response);

        return $this;
    }

    /**
     * @param  AiQuickCreateDriverResponse|Closure(AiQuickCreateRequest): (AiQuickCreateDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithQuickCreate(AiQuickCreateDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['quick_create']);
        $this->globalFailure = null;

        if ($response instanceof AiQuickCreateDriverResponse || $response instanceof Closure) {
            $this->quickCreateResponder = $response;

            return $this;
        }

        $this->quickCreateResponder = $this->normalizeQuickCreateResponse($response);

        return $this;
    }

    /**
     * @param  AiWhatIfSimulationDriverResponse|Closure(AiWhatIfSimulationRequest): (AiWhatIfSimulationDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithWhatIfSimulation(AiWhatIfSimulationDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['what_if_simulation']);
        $this->globalFailure = null;

        if ($response instanceof AiWhatIfSimulationDriverResponse || $response instanceof Closure) {
            $this->whatIfSimulationResponder = $response;

            return $this;
        }

        $this->whatIfSimulationResponder = $this->normalizeWhatIfSimulationResponse($response);

        return $this;
    }

    public function failWith(Throwable|string $exception, ?string $capability = null): self
    {
        $throwable = is_string($exception) ? new RuntimeException($exception) : $exception;

        if ($capability === null || $capability === '') {
            $this->globalFailure = $throwable;

            return $this;
        }

        $this->capabilityFailures[$capability] = $throwable;

        return $this;
    }

    public function reset(): self
    {
        $this->queryResponder = null;
        $this->summaryResponder = null;
        $this->importAssistResponder = null;
        $this->actionResponder = null;
        $this->batchEditResponder = null;
        $this->formattingResponder = null;
        $this->formulaResponder = null;
        $this->savedViewResponder = null;
        $this->quickCreateResponder = null;
        $this->outlierResponder = null;
        $this->whatIfSimulationResponder = null;
        $this->globalFailure = null;
        $this->capabilityFailures = [];
        $this->recordedQueries = [];
        $this->recordedSummaries = [];
        $this->recordedImportAssists = [];
        $this->recordedActions = [];
        $this->recordedBatchEdits = [];
        $this->recordedFormattings = [];
        $this->recordedFormulas = [];
        $this->recordedSavedViews = [];
        $this->recordedQuickCreates = [];
        $this->lastRequestedResponseLocale = null;
        $this->recordedOutlierInvestigations = [];
        $this->recordedWhatIfSimulations = [];

        return $this;
    }

    public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
    {
        $this->recordedQueries[] = $request;
        $this->lastRequestedResponseLocale = $request->responseLocale;
        $this->throwIfFailing('query');

        if ($this->queryResponder instanceof Closure) {
            $result = ($this->queryResponder)($request);

            return $result instanceof AiQueryDriverResponse
                ? $result
                : $this->normalizeQueryResponse(is_array($result) ? $result : []);
        }

        if ($this->queryResponder instanceof AiQueryDriverResponse) {
            return $this->queryResponder;
        }

        return new AiQueryDriverResponse(
            proposedState: [],
            explanation: 'No query proposal configured.',
            confidence: 0.0,
        );
    }

    public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
    {
        $this->recordedSummaries[] = $request;
        $this->lastRequestedResponseLocale = $request->responseLocale;
        $this->throwIfFailing('summarize');

        if ($this->summaryResponder instanceof Closure) {
            $result = ($this->summaryResponder)($request);

            return $result instanceof AiSummaryDriverResponse
                ? $result
                : $this->normalizeSummaryResponse(is_array($result) ? $result : []);
        }

        if ($this->summaryResponder instanceof AiSummaryDriverResponse) {
            return $this->summaryResponder;
        }

        return new AiSummaryDriverResponse(
            headline: 'Summary generated from aggregates.',
            bullets: [],
        );
    }

    public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
    {
        $this->recordedImportAssists[] = $request;
        $this->lastRequestedResponseLocale = $request->responseLocale;
        $this->throwIfFailing('import_assist');

        if ($this->importAssistResponder instanceof Closure) {
            $result = ($this->importAssistResponder)($request);

            return $result instanceof AiImportAssistDriverResponse
                ? $result
                : $this->normalizeImportAssistResponse(is_array($result) ? $result : []);
        }

        if ($this->importAssistResponder instanceof AiImportAssistDriverResponse) {
            return $this->importAssistResponder;
        }

        return new AiImportAssistDriverResponse(suggestions: []);
    }

    public function proposeAction(AiActionRequest $request): AiActionDriverResponse
    {
        $this->recordedActions[] = $request;
        $this->throwIfFailing('action_propose');

        if ($this->actionResponder instanceof Closure) {
            $result = ($this->actionResponder)($request);

            return $result instanceof AiActionDriverResponse
                ? $result
                : $this->normalizeActionResponse(is_array($result) ? $result : []);
        }

        if ($this->actionResponder instanceof AiActionDriverResponse) {
            return $this->actionResponder;
        }

        return new AiActionDriverResponse(
            actionKey: '',
            scope: 'bulk',
            targetMode: 'query',
            targetQuery: null,
            inputValues: [],
            explanation: 'No action proposal configured.',
            confidence: 0.0,
        );
    }

    public function proposeBatchEdits(AiBatchEditRequest $request): AiBatchEditDriverResponse
    {
        $this->recordedBatchEdits[] = $request;
        $this->throwIfFailing('batch_edits');

        if ($this->batchEditResponder instanceof Closure) {
            $result = ($this->batchEditResponder)($request);

            return $result instanceof AiBatchEditDriverResponse
                ? $result
                : $this->normalizeBatchEditResponse(is_array($result) ? $result : []);
        }

        if ($this->batchEditResponder instanceof AiBatchEditDriverResponse) {
            return $this->batchEditResponder;
        }

        return new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: [],
            edits: [],
            explanation: 'No batch edit proposal configured.',
            confidence: 0.0,
        );
    }

    public function proposeFormattingRules(AiFormattingRequest $request): AiFormattingDriverResponse
    {
        $this->recordedFormattings[] = $request;
        $this->throwIfFailing('conditional_formatting');

        if ($this->formattingResponder instanceof Closure) {
            $result = ($this->formattingResponder)($request);

            return $result instanceof AiFormattingDriverResponse
                ? $result
                : $this->normalizeFormattingResponse(is_array($result) ? $result : []);
        }

        if ($this->formattingResponder instanceof AiFormattingDriverResponse) {
            return $this->formattingResponder;
        }

        return new AiFormattingDriverResponse(
            proposedRules: [],
            explanation: 'No formatting proposal configured.',
            confidence: 0.0,
        );
    }

    public function authorFormula(AiFormulaRequest $request): AiFormulaDriverResponse
    {
        $this->recordedFormulas[] = $request;
        $this->throwIfFailing('formula_columns');

        if ($this->formulaResponder instanceof Closure) {
            $result = ($this->formulaResponder)($request);

            return $result instanceof AiFormulaDriverResponse
                ? $result
                : $this->normalizeFormulaResponse(is_array($result) ? $result : []);
        }

        if ($this->formulaResponder instanceof AiFormulaDriverResponse) {
            return $this->formulaResponder;
        }

        return new AiFormulaDriverResponse(
            label: 'Formula',
            expression: '0',
            format: 'number',
            decimals: 0,
            currencyCode: null,
            prefix: null,
            suffix: null,
            sqlSortable: false,
            explanation: 'No formula proposal configured.',
            confidence: 0.0,
        );
    }

    public function proposeSavedView(AiSavedViewRequest $request): AiSavedViewDriverResponse
    {
        $this->recordedSavedViews[] = $request;
        $this->throwIfFailing('saved_views');

        if ($this->savedViewResponder instanceof Closure) {
            $result = ($this->savedViewResponder)($request);

            return $result instanceof AiSavedViewDriverResponse
                ? $result
                : $this->normalizeSavedViewResponse(is_array($result) ? $result : []);
        }

        if ($this->savedViewResponder instanceof AiSavedViewDriverResponse) {
            return $this->savedViewResponder;
        }

        return new AiSavedViewDriverResponse(
            operation: 'create',
            explanation: 'No saved view proposal configured.',
            confidence: 0.0,
        );
    }

    public function extractQuickCreateFields(AiQuickCreateRequest $request): AiQuickCreateDriverResponse
    {
        $this->recordedQuickCreates[] = $request;
        $this->throwIfFailing('quick_create');

        if ($this->quickCreateResponder instanceof Closure) {
            $result = ($this->quickCreateResponder)($request);

            return $result instanceof AiQuickCreateDriverResponse
                ? $result
                : $this->normalizeQuickCreateResponse(is_array($result) ? $result : []);
        }

        if ($this->quickCreateResponder instanceof AiQuickCreateDriverResponse) {
            return $this->quickCreateResponder;
        }

        return new AiQuickCreateDriverResponse(
            extractedValues: [],
            explanation: 'No quick-create proposal configured.',
            confidence: 0.0,
        );
    }

    public function investigateOutliers(AiOutlierInvestigationRequest $request): AiOutlierInvestigationDriverResponse
    {
        $this->recordedOutlierInvestigations[] = $request;
        $this->throwIfFailing('outlier_investigation');

        if ($this->outlierResponder instanceof Closure) {
            $result = ($this->outlierResponder)($request);

            return $result instanceof AiOutlierInvestigationDriverResponse
                ? $result
                : $this->normalizeOutlierInvestigationResponse(is_array($result) ? $result : []);
        }

        if ($this->outlierResponder instanceof AiOutlierInvestigationDriverResponse) {
            return $this->outlierResponder;
        }

        return new AiOutlierInvestigationDriverResponse(
            status: 'clean',
            summary: 'No outliers configured.',
            cards: [],
        );
    }

    public function proposeWhatIfSimulation(AiWhatIfSimulationRequest $request): AiWhatIfSimulationDriverResponse
    {
        $this->recordedWhatIfSimulations[] = $request;
        $this->throwIfFailing('what_if_simulation');

        if ($this->whatIfSimulationResponder instanceof Closure) {
            $result = ($this->whatIfSimulationResponder)($request);

            return $result instanceof AiWhatIfSimulationDriverResponse
                ? $result
                : $this->normalizeWhatIfSimulationResponse(is_array($result) ? $result : []);
        }

        if ($this->whatIfSimulationResponder instanceof AiWhatIfSimulationDriverResponse) {
            return $this->whatIfSimulationResponder;
        }

        $firstCol = $request->catalog->columns[0]->key ?? '';

        return new AiWhatIfSimulationDriverResponse(
            targetColumn: $firstCol,
            operation: 'discount_percent',
            value: 10,
            scenarioLabel: 'No simulation proposal configured.',
            explanation: 'No simulation proposal configured.',
            confidence: 0.0,
        );
    }

    /**
     * @return list<AiQueryRequest>
     */
    public function recordedQueries(): array
    {
        return $this->recordedQueries;
    }

    /**
     * @return list<AiSummaryRequest>
     */
    public function recordedSummaries(): array
    {
        return $this->recordedSummaries;
    }

    /**
     * @return list<AiImportAssistRequest>
     */
    public function recordedImportAssists(): array
    {
        return $this->recordedImportAssists;
    }

    /**
     * @return list<AiActionRequest>
     */
    public function actionRequests(): array
    {
        return $this->recordedActions;
    }

    /**
     * @return list<AiBatchEditRequest>
     */
    public function recordedBatchEdits(): array
    {
        return $this->recordedBatchEdits;
    }

    /**
     * @return list<AiFormattingRequest>
     */
    public function recordedFormattingRequests(): array
    {
        return $this->recordedFormattings;
    }

    /**
     * @return list<AiFormulaRequest>
     */
    public function recordedFormulas(): array
    {
        return $this->recordedFormulas;
    }

    /**
     * @return list<AiSavedViewRequest>
     */
    public function recordedSavedViews(): array
    {
        return $this->recordedSavedViews;
    }

    /**
     * @return list<AiQuickCreateRequest>
     */
    public function recordedQuickCreates(): array
    {
        return $this->recordedQuickCreates;
    }

    /**
     * @return list<AiOutlierInvestigationRequest>
     */
    public function recordedOutlierInvestigations(): array
    {
        return $this->recordedOutlierInvestigations;
    }

    /**
     * @return list<AiWhatIfSimulationRequest>
     */
    public function recordedWhatIfSimulations(): array
    {
        return $this->recordedWhatIfSimulations;
    }

    public function lastQueryRequest(): ?AiQueryRequest
    {
        return $this->recordedQueries === [] ? null : $this->recordedQueries[array_key_last($this->recordedQueries)];
    }

    public function lastSummaryRequest(): ?AiSummaryRequest
    {
        return $this->recordedSummaries === [] ? null : $this->recordedSummaries[array_key_last($this->recordedSummaries)];
    }

    public function lastImportAssistRequest(): ?AiImportAssistRequest
    {
        return $this->recordedImportAssists === [] ? null : $this->recordedImportAssists[array_key_last($this->recordedImportAssists)];
    }

    public function lastBatchEditRequest(): ?AiBatchEditRequest
    {
        return $this->recordedBatchEdits === [] ? null : $this->recordedBatchEdits[array_key_last($this->recordedBatchEdits)];
    }

    public function assertBatchEditRequested(int $times = 1): self
    {
        Assert::assertCount($times, $this->recordedBatchEdits, "Expected [{$times}] AI batch-edit request(s) to be recorded.");

        return $this;
    }

    public function assertBatchEditSchemaExcludesColumn(string $columnKey): self
    {
        Assert::assertNotEmpty($this->recordedBatchEdits, 'Expected at least one AI batch-edit request to be recorded.');

        foreach ($this->recordedBatchEdits as $batchRequest) {
            foreach ($batchRequest->schema->columns as $col) {
                Assert::assertNotSame($columnKey, $col['key'] ?? null, "Column [{$columnKey}] must be excluded from AI batch-edit schema.");
            }

            Assert::assertNotContains($columnKey, $batchRequest->schema->sortableColumns, "Sortable column [{$columnKey}] must be excluded from AI batch-edit schema.");

            foreach ($batchRequest->editableColumns as $editableColumn) {
                Assert::assertNotSame($columnKey, $editableColumn->key, "Column [{$columnKey}] must be excluded from AI editable_columns.");
            }
        }

        return $this;
    }

    public function lastFormattingRequest(): ?AiFormattingRequest
    {
        return $this->recordedFormattings === [] ? null : $this->recordedFormattings[array_key_last($this->recordedFormattings)];
    }

    public function assertFormattingColumnExcluded(string $columnKey): self
    {
        Assert::assertNotEmpty($this->recordedFormattings, 'Expected at least one AI formatting request to be recorded.');

        foreach ($this->recordedFormattings as $req) {
            foreach ($req->schema->fields as $field) {
                Assert::assertNotSame($columnKey, $field['key'] ?? null, "Column [{$columnKey}] must be excluded from AI formatting schema.");
            }

            $outputSchema = $req->schema->toOutputJsonSchema($req->maxProposedRules);
            $ruleProps = $outputSchema['properties']['proposed_rules']['items']['properties'] ?? [];
            $targetEnum = $ruleProps['target_column']['enum'] ?? [];

            if (is_array($targetEnum)) {
                Assert::assertNotContains($columnKey, $targetEnum, "Column [{$columnKey}] must be excluded from formatting output target_column enum.");
            }

            foreach ($req->existingRules as $existing) {
                Assert::assertNotSame($columnKey, $existing['target_column'] ?? null, "Column [{$columnKey}] must be excluded from existing formatting rule summaries.");
            }
        }

        return $this;
    }

    public function lastFormulaRequest(): ?AiFormulaRequest
    {
        return $this->recordedFormulas === [] ? null : $this->recordedFormulas[array_key_last($this->recordedFormulas)];
    }

    public function assertFormulaRequested(int $times = 1): self
    {
        Assert::assertCount(
            $times,
            $this->recordedFormulas,
            sprintf('Expected %d AI formula request(s), recorded %d.', $times, count($this->recordedFormulas)),
        );

        return $this;
    }

    public function assertFormulaSchemaNeverContainsColumn(string $columnKey): self
    {
        Assert::assertNotEmpty($this->recordedFormulas, 'Expected at least one AI formula request to be recorded.');

        foreach ($this->recordedFormulas as $formulaRequest) {
            $refCols = $formulaRequest->schema->formulaSchema['referenceable_columns'] ?? [];

            foreach ($refCols as $col) {
                Assert::assertNotSame(
                    $columnKey,
                    $col['key'] ?? null,
                    "Column [{$columnKey}] must be excluded from AI formula referenceable_columns."
                );
            }

            foreach ($formulaRequest->schema->columns as $col) {
                Assert::assertNotSame($columnKey, $col['key'] ?? null, "Column [{$columnKey}] must be excluded from AI schema.");
            }

            Assert::assertNotContains($columnKey, $formulaRequest->schema->sortableColumns, "Sortable column [{$columnKey}] must be excluded from AI schema.");
        }

        return $this;
    }

    public function assertFormulaRequestContainsNoRowData(): self
    {
        Assert::assertNotEmpty($this->recordedFormulas, 'Expected at least one AI formula request to be recorded.');

        foreach ($this->recordedFormulas as $formulaRequest) {
            Assert::assertFalse(property_exists($formulaRequest, 'sampleRows'), 'AiFormulaRequest must never define a sampleRows property.');
            Assert::assertFalse(property_exists($formulaRequest, 'rows'), 'AiFormulaRequest must never define a rows property.');
            $serialized = $formulaRequest->toArray();
            Assert::assertArrayNotHasKey('sample_rows', $serialized, 'AiFormulaRequest payload must never include sample_rows.');
            Assert::assertArrayNotHasKey('rows', $serialized, 'AiFormulaRequest payload must never include rows.');
        }

        return $this;
    }

    public function lastSavedViewRequest(): ?AiSavedViewRequest
    {
        return $this->recordedSavedViews === [] ? null : $this->recordedSavedViews[array_key_last($this->recordedSavedViews)];
    }

    public function assertSavedViewProposed(int $times = 1): self
    {
        Assert::assertCount($times, $this->recordedSavedViews, "Expected {$times} saved view AI proposal request(s) to be recorded.");

        return $this;
    }

    public function assertNoSensitiveColumnInSavedViewContext(string $columnKey): self
    {
        Assert::assertNotEmpty($this->recordedSavedViews, 'Expected at least one AI saved view request to be recorded.');

        foreach ($this->recordedSavedViews as $savedViewRequest) {
            foreach ($savedViewRequest->schema->columns as $col) {
                Assert::assertNotSame($columnKey, $col['key'] ?? null, "Column [{$columnKey}] must be excluded from AI saved-view schema.");
            }

            Assert::assertNotContains($columnKey, $savedViewRequest->schema->sortableColumns, "Sortable column [{$columnKey}] must be excluded from AI saved-view schema.");

            $uiCols = is_array($savedViewRequest->currentUiState['columns'] ?? null)
                ? $savedViewRequest->currentUiState['columns']
                : [];
            $this->assertColumnAbsentFromColumnState($columnKey, $uiCols, 'currentUiState');

            $activeState = is_array($savedViewRequest->viewContext->activeViewState)
                ? $savedViewRequest->viewContext->activeViewState
                : [];
            $activeCols = is_array($activeState['columns'] ?? null) ? $activeState['columns'] : [];
            $this->assertColumnAbsentFromColumnState($columnKey, $activeCols, 'activeViewState');

            if (is_array($activeState['filters'] ?? null)) {
                Assert::assertArrayNotHasKey($columnKey, $activeState['filters'], "Filter [{$columnKey}] must be excluded from activeViewState.");
            }

            if ($savedViewRequest->viewContext->pinnableColumns !== null) {
                Assert::assertNotContains($columnKey, $savedViewRequest->viewContext->pinnableColumns, "Pinnable column [{$columnKey}] must be excluded from AI saved-view context.");
            }
        }

        return $this;
    }

    public function lastQuickCreateRequest(): ?AiQuickCreateRequest
    {
        return $this->recordedQuickCreates === [] ? null : $this->recordedQuickCreates[array_key_last($this->recordedQuickCreates)];
    }

    public function lastOutlierInvestigationRequest(): ?AiOutlierInvestigationRequest
    {
        return $this->recordedOutlierInvestigations === []
            ? null
            : $this->recordedOutlierInvestigations[array_key_last($this->recordedOutlierInvestigations)];
    }

    public function lastWhatIfSimulationRequest(): ?AiWhatIfSimulationRequest
    {
        return $this->recordedWhatIfSimulations === [] ? null : $this->recordedWhatIfSimulations[array_key_last($this->recordedWhatIfSimulations)];
    }

    public function assertNoRowDataSent(): self
    {
        Assert::assertTrue(
            $this->recordedSummaries !== [] || $this->recordedBatchEdits !== [],
            'Expected at least one AI summary or batch-edit request to be recorded.',
        );

        foreach ($this->recordedSummaries as $summaryRequest) {
            Assert::assertSame([], $summaryRequest->sampleRows, 'Expected zero raw sample rows to be sent to AI driver.');

            foreach ($summaryRequest->aggregates->groups as $group) {
                Assert::assertArrayNotHasKey('rows', $group, 'Expected group aggregates to never include raw rows.');
            }
        }

        foreach ($this->recordedBatchEdits as $batchRequest) {
            $payload = $batchRequest->toArray();

            foreach (['rows', 'row_keys', 'selected_row_keys', 'sample_rows', 'data'] as $forbiddenKey) {
                Assert::assertArrayNotHasKey($forbiddenKey, $payload, "Expected zero [{$forbiddenKey}] data to be sent in AI batch-edit request.");
                Assert::assertArrayNotHasKey($forbiddenKey, $batchRequest->currentState, "Expected zero [{$forbiddenKey}] data in AI batch-edit currentState.");
            }

            foreach ($batchRequest->editableColumns as $editableCol) {
                $colArr = $editableCol->toArray();
                Assert::assertArrayNotHasKey('rows', $colArr);
                Assert::assertArrayNotHasKey('row_key', $colArr);
                Assert::assertArrayNotHasKey('current_value', $colArr);
            }
        }

        return $this;
    }

    public function assertNoRowDataOrKeysSent(): self
    {
        Assert::assertNotEmpty($this->recordedQueries, 'Expected at least one AI query request to be recorded.');

        foreach ($this->recordedQueries as $queryRequest) {
            $schemaArray = $queryRequest->schema->toArray();
            $jsonSchema = $queryRequest->schema->toOutputJsonSchema();

            $this->assertArrayHasNoRowPayloadsOrTokens($schemaArray, 'schema');
            $this->assertArrayHasNoRowPayloadsOrTokens($jsonSchema, 'output_json_schema');
            $this->assertArrayHasNoRowPayloadsOrTokens($queryRequest->currentState, 'current_state');

            if ($queryRequest->currentUiState !== []) {
                $this->assertArrayHasNoRowPayloadsOrTokens($queryRequest->currentUiState, 'current_ui_state');
            }
        }

        return $this;
    }

    public function assertNoImportSampleValuesSent(): self
    {
        Assert::assertNotEmpty($this->recordedImportAssists, 'Expected at least one AI import assist request to be recorded.');

        foreach ($this->recordedImportAssists as $importRequest) {
            Assert::assertSame([], $importRequest->sampleValuesByHeader, 'Expected zero CSV/XLSX sample cell values to be sent to AI driver.');
        }

        return $this;
    }

    /**
     * @param  list<string>  $forbiddenSubstrings
     */
    public function assertOutlierProfileHasNoRawText(array $forbiddenSubstrings = []): self
    {
        Assert::assertNotEmpty($this->recordedOutlierInvestigations, 'Expected at least one AI outlier investigation request to be recorded.');

        foreach ($this->recordedOutlierInvestigations as $investigationRequest) {
            foreach ($investigationRequest->profile->columns as $col) {
                if ($col->kind === 'string') {
                    Assert::assertNull($col->min, "String column [{$col->key}] must never expose min values to AI driver.");
                    Assert::assertNull($col->max, "String column [{$col->key}] must never expose max values to AI driver.");
                    Assert::assertSame([], $col->enumCounts, "String column [{$col->key}] must never expose enum counts to AI driver.");
                }
            }

            if ($investigationRequest->profile->aggregates !== null) {
                foreach ($investigationRequest->profile->aggregates->groups as $group) {
                    Assert::assertArrayNotHasKey('rows', $group, 'Expected fallback group aggregates to never include raw rows.');
                }
            }

            if ($forbiddenSubstrings !== []) {
                $serialized = json_encode($investigationRequest->toArray(), JSON_THROW_ON_ERROR);

                foreach ($forbiddenSubstrings as $needle) {
                    if ($needle !== '') {
                        Assert::assertStringNotContainsString(
                            $needle,
                            $serialized,
                            "Sensitive or raw string [{$needle}] must never appear in outlier investigation request payload.",
                        );
                    }
                }
            }
        }

        return $this;
    }

    public function assertNoRowDataInWhatIfRequests(): self
    {
        Assert::assertNotEmpty($this->recordedWhatIfSimulations, 'Expected at least one AI What-If simulation request to be recorded.');

        foreach ($this->recordedWhatIfSimulations as $simRequest) {
            $payload = $simRequest->toArray();
            Assert::assertArrayNotHasKey('sample_rows', $payload);
            Assert::assertArrayNotHasKey('rows', $payload);
            Assert::assertArrayNotHasKey('aggregates', $payload);
            Assert::assertArrayNotHasKey('sample_rows', $simRequest->currentState);
            Assert::assertArrayNotHasKey('rows', $simRequest->currentState);
            Assert::assertArrayNotHasKey('data', $simRequest->currentState);
        }

        return $this;
    }

    public function assertColumnExcludedFromWhatIfCatalog(string $columnKey): self
    {
        Assert::assertNotEmpty($this->recordedWhatIfSimulations, 'Expected at least one AI What-If simulation request to be recorded.');

        foreach ($this->recordedWhatIfSimulations as $simRequest) {
            Assert::assertNull(
                $simRequest->catalog->findColumn($columnKey),
                "Column [{$columnKey}] must be excluded from AI What-If catalog.",
            );
        }

        return $this;
    }

    public function assertColumnExcludedFromSchema(string $columnKey): self
    {
        $schemas = $this->recordedSchemas();
        Assert::assertNotEmpty($schemas, 'Expected at least one AI query or summary request to be recorded.');

        foreach ($schemas as $schema) {
            foreach ($schema->columns as $col) {
                Assert::assertNotSame($columnKey, $col['key'] ?? null, "Column [{$columnKey}] must be excluded from AI schema.");
            }

            Assert::assertNotContains($columnKey, $schema->sortableColumns, "Sortable column [{$columnKey}] must be excluded from AI schema.");
            Assert::assertNotContains($columnKey, $schema->orderableColumns, "Orderable column [{$columnKey}] must be excluded from AI schema.");
            Assert::assertNotContains($columnKey, $schema->pinnableColumns, "Pinnable column [{$columnKey}] must be excluded from AI schema.");

            foreach ($schema->toggleableColumns as $toggleableCol) {
                Assert::assertNotSame($columnKey, $toggleableCol['key'] ?? null, "Column [{$columnKey}] must be excluded from AI schema toggleableColumns.");
            }

            foreach ($schema->columnSets as $set) {
                Assert::assertNotContains($columnKey, $set['columns'], "Column [{$columnKey}] must be excluded from AI schema columnSet [{$set['key']}].");
            }
        }

        return $this;
    }

    public function assertColumnNotExposedInSchema(string $columnKey): self
    {
        return $this->assertColumnExcludedFromSchema($columnKey);
    }

    public function assertFilterExcludedFromSchema(string $filterKey): self
    {
        $schemas = $this->recordedSchemas();
        Assert::assertNotEmpty($schemas, 'Expected at least one AI query or summary request to be recorded.');

        foreach ($schemas as $schema) {
            foreach ($schema->filters as $filter) {
                Assert::assertNotSame($filterKey, $filter['key'] ?? null, "Filter [{$filterKey}] must be excluded from AI schema.");
            }
        }

        return $this;
    }

    public function assertNoRowKeysOrPiiSent(): self
    {
        Assert::assertNotEmpty($this->recordedQueries, 'Expected at least one AI query request to be recorded.');

        foreach ($this->recordedQueries as $queryRequest) {
            $payload = $queryRequest->toArray();
            Assert::assertArrayNotHasKey('pinned_rows', $payload, 'Client pinned_rows tokens must never be sent to AI driver.');
            Assert::assertArrayNotHasKey('rows', $payload, 'Row records must never be sent to AI driver.');
            Assert::assertArrayNotHasKey('pinned_rows', $queryRequest->currentState, 'Client pinned_rows must never leak into currentState.');
            Assert::assertArrayNotHasKey('rows', $queryRequest->currentState, 'Raw rows must never leak into currentState.');

            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
            Assert::assertStringNotContainsString('tb1_', $encoded, 'HMAC-SIV row key token leaked into AI query request.');

            foreach ($queryRequest->schema->columns as $column) {
                Assert::assertNotSame('masked', $column['type'] ?? null, 'Masked column must not appear in AI schema.');
            }
        }

        return $this;
    }

    public function assertQuickCreateFieldExcluded(string $fieldName): self
    {
        Assert::assertNotEmpty($this->recordedQuickCreates, 'Expected at least one AI quick-create request to be recorded.');

        foreach ($this->recordedQuickCreates as $req) {
            foreach ($req->schema->fields as $field) {
                Assert::assertNotSame($fieldName, $field['name'] ?? null, "Quick-create field [{$fieldName}] must be excluded from AI schema.");
            }

            Assert::assertArrayNotHasKey($fieldName, $req->existingValues, "Excluded quick-create field [{$fieldName}] must not appear in existing_values.");
        }

        return $this;
    }

    public function assertHistoryTurnCount(int $expectedCount): self
    {
        $last = $this->lastQueryRequest();
        Assert::assertNotNull($last, 'Expected at least one AI query request to be recorded.');
        Assert::assertCount($expectedCount, $last->history, "Expected {$expectedCount} history turns on last AI query request.");

        return $this;
    }

    public function assertNoHistorySent(): self
    {
        foreach ($this->recordedQueries as $queryRequest) {
            Assert::assertSame([], $queryRequest->history, 'Expected zero conversation history turns to be sent to AI driver.');
        }

        return $this;
    }

    public function assertQuickCreateSchemaDoesNotContain(string $needle): self
    {
        Assert::assertNotEmpty($this->recordedQuickCreates, 'Expected at least one AI quick-create request to be recorded.');

        foreach ($this->recordedQuickCreates as $req) {
            $schemaJson = json_encode([
                'schema' => $req->schema->toArray(),
                'output_schema' => $req->schema->toOutputJsonSchema(),
            ], JSON_THROW_ON_ERROR);

            Assert::assertStringNotContainsString($needle, $schemaJson, "Quick-create AI schema must not contain [{$needle}].");
        }

        return $this;
    }

    public function assertResponseLocaleRequested(?string $expectedLocale): self
    {
        Assert::assertTrue(
            $this->recordedQueries !== [] || $this->recordedSummaries !== [] || $this->recordedImportAssists !== [],
            'Expected at least one AI request to be recorded.',
        );

        Assert::assertSame($expectedLocale, $this->lastRequestedResponseLocale);

        return $this;
    }

    public function assertPrefillCapabilityExcluded(string $kind): self
    {
        Assert::assertNotEmpty($this->recordedQueries, 'Expected at least one AI query request to be recorded.');

        foreach ($this->recordedQueries as $req) {
            match ($kind) {
                'export' => Assert::assertNull($req->schema->exportPrefillSchema, 'Expected export prefill schema to be excluded.'),
                'schedule' => Assert::assertNull($req->schema->schedulePrefillSchema, 'Expected schedule prefill schema to be excluded.'),
                'alert' => Assert::assertNull($req->schema->alertPrefillSchema, 'Expected alert prefill schema to be excluded.'),
                default => Assert::fail("Unknown prefill capability [{$kind}]."),
            };

            $outputSchema = $req->schema->toOutputJsonSchema();
            $branches = $outputSchema['properties']['prefill']['oneOf'] ?? [];

            foreach ($branches as $branch) {
                if (is_array($branch)) {
                    $branchKind = $branch['properties']['kind']['const'] ?? null;
                    Assert::assertNotSame($kind, $branchKind, "Expected [{$kind}] prefill branch to be omitted from output JSON schema.");
                }
            }
        }

        return $this;
    }

    public function assertNoDlpReasonInPrefillSchema(): self
    {
        Assert::assertNotEmpty($this->recordedQueries, 'Expected at least one AI query request to be recorded.');

        foreach ($this->recordedQueries as $req) {
            if ($req->schema->exportPrefillSchema !== null) {
                foreach (['reason', 'reason_code', 'reason_note', 'reasons'] as $forbiddenKey) {
                    Assert::assertArrayNotHasKey(
                        $forbiddenKey,
                        $req->schema->exportPrefillSchema,
                        "Expected export prefill schema to never expose DLP field [{$forbiddenKey}].",
                    );
                }
            }

            $outputSchema = $req->schema->toOutputJsonSchema();
            $branches = $outputSchema['properties']['prefill']['oneOf'] ?? [];

            foreach ($branches as $branch) {
                if (is_array($branch) && ($branch['properties']['kind']['const'] ?? null) === 'export') {
                    $exportProps = is_array($branch['properties'] ?? null) ? $branch['properties'] : [];
                    foreach (['reason', 'reason_code', 'reason_note'] as $forbiddenProp) {
                        Assert::assertArrayNotHasKey(
                            $forbiddenProp,
                            $exportProps,
                            "Expected export JSON schema branch to never expose DLP field [{$forbiddenProp}].",
                        );
                    }
                }
            }
        }

        return $this;
    }

    public function assertEnumSynonymsNotExposedForFilter(string $filterKey): self
    {
        $schemas = $this->recordedSchemas();
        Assert::assertNotEmpty($schemas, 'Expected at least one AI query or summary request to be recorded.');

        foreach ($schemas as $schema) {
            foreach ($schema->filters as $filter) {
                if (($filter['key'] ?? null) !== $filterKey) {
                    continue;
                }

                foreach (is_array($filter['options'] ?? null) ? $filter['options'] : [] as $option) {
                    if (is_array($option)) {
                        Assert::assertArrayNotHasKey('synonyms', $option, "Filter [{$filterKey}] must not expose enum synonyms.");
                    }
                }
            }
        }

        return $this;
    }

    public function assertLastQuerySchemaHasViewMode(string $key, ?string $expectedType = null): self
    {
        $last = $this->lastQueryRequest();
        Assert::assertNotNull($last, 'Expected at least one AI query request to be recorded.');

        $matched = null;

        foreach ($last->schema->viewModes as $mode) {
            if (($mode['key'] ?? null) === $key) {
                $matched = $mode;

                break;
            }
        }

        Assert::assertNotNull($matched, "Expected view mode [{$key}] to be present in last AI query schema.");

        if ($expectedType !== null) {
            Assert::assertSame($expectedType, $matched['type'] ?? null, "Expected view mode [{$key}] to have type [{$expectedType}].");
        }

        return $this;
    }

    public function assertLastQuerySchemaExcludesViewMode(string $key): self
    {
        $last = $this->lastQueryRequest();
        Assert::assertNotNull($last, 'Expected at least one AI query request to be recorded.');

        foreach ($last->schema->viewModes as $mode) {
            Assert::assertNotSame($key, $mode['key'] ?? null, "View mode [{$key}] must be excluded from AI schema.");
        }

        return $this;
    }

    private function throwIfFailing(string $capability): void
    {
        if (isset($this->capabilityFailures[$capability])) {
            throw $this->capabilityFailures[$capability];
        }

        if ($this->globalFailure !== null) {
            throw $this->globalFailure;
        }
    }

    /**
     * @return list<AiTableSchema>
     */
    private function recordedSchemas(): array
    {
        $schemas = [];

        foreach ($this->recordedQueries as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedSummaries as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedActions as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedBatchEdits as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedSavedViews as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedOutlierInvestigations as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedWhatIfSimulations as $req) {
            $schemas[] = $req->schema;
        }

        return $schemas;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertArrayHasNoRowPayloadsOrTokens(array $data, string $context): void
    {
        $forbiddenKeys = ['rows', 'sample_rows', 'row_keys', 'selected_keys', 'primary_keys', 'cells'];

        foreach ($data as $key => $value) {
            $strKey = (string) $key;

            Assert::assertNotContains(
                $strKey,
                $forbiddenKeys,
                "Expected {$context} to never contain raw row payload key [{$strKey}].",
            );
            Assert::assertFalse(
                str_contains($strKey, 'tb1_'),
                "Expected {$context} key [{$strKey}] to never contain encrypted row keys.",
            );

            if (is_string($value)) {
                Assert::assertFalse(
                    str_contains($value, 'tb1_'),
                    "Expected {$context}.{$strKey} to never contain encrypted tb1_ row keys.",
                );
            } elseif (is_array($value)) {
                $this->assertArrayHasNoRowPayloadsOrTokens($value, "{$context}.{$strKey}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeQueryResponse(array $data): AiQueryDriverResponse
    {
        $rawUiPatch = $data['ui_patch'] ?? $data['uiPatch'] ?? null;
        /** @var array<string, mixed> $uiPatch */
        $uiPatch = is_array($rawUiPatch) ? $rawUiPatch : [];

        if (array_key_exists('proposed_state', $data) && is_array($data['proposed_state'])) {
            $proposedState = $data['proposed_state'];
        } else {
            $proposedState = array_diff_key($data, array_flip([
                'proposed_state',
                'ui_patch',
                'uiPatch',
                'row_pinning',
                'proposed_row_pinning',
                'compare_rows',
                'prefill',
                'proposed_prefill',
                'response_locale',
                'responseLocale',
                'explanation',
                'confidence',
                'ambiguities',
                'usage',
                'model',
            ]));
        }

        $proposedRowPinning = null;

        if (array_key_exists('row_pinning', $data) && is_array($data['row_pinning'])) {
            $proposedRowPinning = $data['row_pinning'];
        } elseif (array_key_exists('proposed_row_pinning', $data) && is_array($data['proposed_row_pinning'])) {
            $proposedRowPinning = $data['proposed_row_pinning'];
        }

        /** @var array<string, mixed>|null $proposedCompareRows */
        $proposedCompareRows = is_array($data['compare_rows'] ?? null)
            && ($data['compare_rows'] === [] || ! array_is_list($data['compare_rows']))
                ? $data['compare_rows']
                : null;

        $explanation = is_string($data['explanation'] ?? null)
            ? $data['explanation']
            : 'Applied requested table filters.';

        $confidence = is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0;

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;
        $responseLocale = is_string($data['response_locale'] ?? null)
            ? $data['response_locale']
            : (is_string($data['responseLocale'] ?? null) ? $data['responseLocale'] : null);

        $rawPrefill = $data['prefill'] ?? $data['proposed_prefill'] ?? null;
        $proposedPrefill = is_array($rawPrefill) ? $rawPrefill : null;

        return new AiQueryDriverResponse(
            proposedState: $proposedState,
            explanation: $explanation,
            confidence: $confidence,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
            uiPatch: $uiPatch,
            proposedRowPinning: $proposedRowPinning,
            proposedCompareRows: $proposedCompareRows,
            responseLocale: $responseLocale,
            proposedPrefill: $proposedPrefill,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeSummaryResponse(array $data): AiSummaryDriverResponse
    {
        /** @var list<string> $bullets */
        $bullets = is_array($data['bullets'] ?? null)
            ? array_values(array_map('strval', $data['bullets']))
            : [];

        /** @var list<array{severity: string, title: string, detail: string, metric?: string|null}> $anomalies */
        $anomalies = is_array($data['anomalies'] ?? null)
            ? array_values(array_filter($data['anomalies'], 'is_array'))
            : [];

        /** @var list<string> $followUps */
        $followUps = is_array($data['suggested_follow_ups'] ?? null)
            ? array_values(array_map('strval', $data['suggested_follow_ups']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;
        $responseLocale = is_string($data['response_locale'] ?? null)
            ? $data['response_locale']
            : (is_string($data['responseLocale'] ?? null) ? $data['responseLocale'] : null);

        return new AiSummaryDriverResponse(
            headline: is_string($data['headline'] ?? null) ? $data['headline'] : 'Executive Summary',
            bullets: $bullets,
            anomalies: $anomalies,
            suggestedFollowUps: $followUps,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
            responseLocale: $responseLocale,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeImportAssistResponse(array $data): AiImportAssistDriverResponse
    {
        /** @var list<array{column_key: string, suggested_header: ?string, confidence: float, reason: string, source?: string}> $suggestions */
        $suggestions = is_array($data['suggestions'] ?? null)
            ? array_values(array_filter($data['suggestions'], 'is_array'))
            : [];

        /** @var list<array{column_key: string, header: string, kind: string, description: string, example_before?: string|null, example_after?: string|null, value_map?: array<string, string>}> $normalizations */
        $normalizations = is_array($data['normalizations'] ?? null)
            ? array_values(array_filter($data['normalizations'], 'is_array'))
            : [];

        /** @var list<string> $warnings */
        $warnings = is_array($data['warnings'] ?? null)
            ? array_values(array_map('strval', $data['warnings']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiImportAssistDriverResponse(
            suggestions: $suggestions,
            normalizations: $normalizations,
            warnings: $warnings,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeActionResponse(array $data): AiActionDriverResponse
    {
        $targetQuery = is_array($data['target_query'] ?? null) ? $data['target_query'] : null;
        /** @var array<string, mixed> $inputValues */
        $inputValues = is_array($data['input_values'] ?? null) ? $data['input_values'] : [];

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];
        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiActionDriverResponse(
            actionKey: is_scalar($data['action_key'] ?? null) ? (string) $data['action_key'] : '',
            scope: is_scalar($data['scope'] ?? null) ? (string) $data['scope'] : 'bulk',
            targetMode: is_scalar($data['target_mode'] ?? null) ? (string) $data['target_mode'] : 'query',
            targetQuery: $targetQuery,
            inputValues: $inputValues,
            explanation: is_string($data['explanation'] ?? null) ? $data['explanation'] : 'Proposed action for human confirmation.',
            confidence: is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeSavedViewResponse(array $data): AiSavedViewDriverResponse
    {
        $statePatch = is_array($data['state_patch'] ?? null)
            ? $data['state_patch']
            : (is_array($data['proposed_state'] ?? null) ? $data['proposed_state'] : []);
        $uiPatch = is_array($data['ui_patch'] ?? null) ? $data['ui_patch'] : [];

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiSavedViewDriverResponse(
            operation: is_string($data['operation'] ?? null) ? $data['operation'] : 'create',
            targetViewId: is_string($data['target_view_id'] ?? null) ? $data['target_view_id'] : null,
            name: is_string($data['name'] ?? null) ? $data['name'] : null,
            group: is_string($data['group'] ?? null) ? $data['group'] : null,
            isShared: array_key_exists('is_shared', $data) && $data['is_shared'] !== null ? (bool) $data['is_shared'] : null,
            isDefault: array_key_exists('is_default', $data) && $data['is_default'] !== null ? (bool) $data['is_default'] : null,
            isPinned: array_key_exists('is_pinned', $data) && $data['is_pinned'] !== null ? (bool) $data['is_pinned'] : null,
            isLocked: array_key_exists('is_locked', $data) && $data['is_locked'] !== null ? (bool) $data['is_locked'] : null,
            statePatch: $statePatch,
            uiPatch: $uiPatch,
            explanation: is_string($data['explanation'] ?? null) ? $data['explanation'] : 'Proposed saved view.',
            confidence: is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeBatchEditResponse(array $data): AiBatchEditDriverResponse
    {
        $targetScope = is_string($data['target_scope'] ?? null) ? $data['target_scope'] : 'query';
        /** @var array<string, mixed> $targetQuery */
        $targetQuery = is_array($data['target_query'] ?? null) ? $data['target_query'] : [];
        /** @var list<array{column_key: string, interaction: string, value: mixed}> $edits */
        $edits = is_array($data['edits'] ?? null)
            ? array_values(array_filter($data['edits'], 'is_array'))
            : [];
        $explanation = is_string($data['explanation'] ?? null)
            ? $data['explanation']
            : 'Staged requested cell edits for review.';
        $confidence = is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0;
        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];
        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiBatchEditDriverResponse(
            targetScope: $targetScope,
            targetQuery: $targetQuery,
            edits: $edits,
            explanation: $explanation,
            confidence: $confidence,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeOutlierInvestigationResponse(array $data): AiOutlierInvestigationDriverResponse
    {
        /** @var list<array<string, mixed>> $cards */
        $cards = is_array($data['cards'] ?? null)
            ? array_values(array_filter($data['cards'], 'is_array'))
            : [];

        $rawStatus = is_string($data['status'] ?? null)
            ? strtolower(trim($data['status']))
            : ($cards === [] ? 'clean' : 'findings');
        $status = $rawStatus === 'clean' ? 'clean' : 'findings';

        $summary = is_string($data['summary'] ?? null)
            ? $data['summary']
            : ($status === 'clean' ? 'No outliers detected.' : 'Detected potential data-quality anomalies.');

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiOutlierInvestigationDriverResponse(
            status: $status,
            summary: $summary,
            cards: $cards,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeFormattingResponse(array $data): AiFormattingDriverResponse
    {
        $rawRules = array_key_exists('proposed_rules', $data) && is_array($data['proposed_rules'])
            ? $data['proposed_rules']
            : (array_is_list($data) ? $data : []);

        /** @var list<array<string, mixed>> $proposedRules */
        $proposedRules = array_values(array_filter($rawRules, 'is_array'));

        $explanation = is_string($data['explanation'] ?? null)
            ? $data['explanation']
            : 'Proposed conditional formatting rules.';

        $confidence = is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0;

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiFormattingDriverResponse(
            proposedRules: $proposedRules,
            explanation: $explanation,
            confidence: $confidence,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeFormulaResponse(array $data): AiFormulaDriverResponse
    {
        $decimals = $data['decimals'] ?? null;
        $currencyCode = $data['currency_code'] ?? ($data['currencyCode'] ?? null);
        $prefix = $data['prefix'] ?? null;
        $suffix = $data['suffix'] ?? null;
        $sqlSortable = $data['sql_sortable'] ?? ($data['sqlSortable'] ?? false);

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiFormulaDriverResponse(
            label: is_string($data['label'] ?? null) ? $data['label'] : 'Formula',
            expression: is_string($data['expression'] ?? null) ? $data['expression'] : '0',
            format: is_string($data['format'] ?? null) ? $data['format'] : 'number',
            decimals: is_int($decimals) ? $decimals : (is_numeric($decimals) ? (int) $decimals : null),
            currencyCode: is_string($currencyCode) ? $currencyCode : null,
            prefix: is_string($prefix) ? $prefix : null,
            suffix: is_string($suffix) ? $suffix : null,
            sqlSortable: (bool) $sqlSortable,
            explanation: is_string($data['explanation'] ?? null) ? $data['explanation'] : 'Formula generated by AI.',
            confidence: is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeWhatIfSimulationResponse(array $data): AiWhatIfSimulationDriverResponse
    {
        $rawVal = $data['value'] ?? 10;
        $value = is_int($rawVal) || is_float($rawVal) ? $rawVal : (is_numeric($rawVal) ? (float) $rawVal : 10);

        $rawClampMin = $data['clamp_min'] ?? null;
        $clampMin = $rawClampMin === null
            ? null
            : (is_int($rawClampMin) || is_float($rawClampMin) ? $rawClampMin : (is_numeric($rawClampMin) ? (float) $rawClampMin : null));

        $rawClampMax = $data['clamp_max'] ?? null;
        $clampMax = $rawClampMax === null
            ? null
            : (is_int($rawClampMax) || is_float($rawClampMax) ? $rawClampMax : (is_numeric($rawClampMax) ? (float) $rawClampMax : null));

        /** @var array<string, mixed> $scopePatch */
        $scopePatch = is_array($data['scope_patch'] ?? null) ? $data['scope_patch'] : [];

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiWhatIfSimulationDriverResponse(
            targetColumn: is_string($data['target_column'] ?? null) ? $data['target_column'] : '',
            operation: is_string($data['operation'] ?? null) ? $data['operation'] : 'discount_percent',
            value: $value,
            clampMin: $clampMin,
            clampMax: $clampMax,
            scopeApplication: is_string($data['scope_application'] ?? null) ? $data['scope_application'] : 'active_view',
            scopePatch: $scopePatch,
            groupBy: is_string($data['group_by'] ?? null) ? $data['group_by'] : null,
            scenarioLabel: is_string($data['scenario_label'] ?? null) ? $data['scenario_label'] : '',
            explanation: is_string($data['explanation'] ?? null) ? $data['explanation'] : 'Simulated scenario.',
            confidence: is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeQuickCreateResponse(array $data): AiQuickCreateDriverResponse
    {
        $extractedValues = match (true) {
            array_key_exists('extracted_values', $data) && is_array($data['extracted_values']) => $data['extracted_values'],
            array_key_exists('values', $data) && is_array($data['values']) => $data['values'],
            array_key_exists('extracted', $data) && is_array($data['extracted']) => $data['extracted'],
            default => $data,
        };

        /** @var array<string, array{confidence?: float, source_excerpt?: ?string, warning?: ?string}> $fieldMeta */
        $fieldMeta = is_array($data['field_meta'] ?? null)
            ? array_filter($data['field_meta'], 'is_array')
            : [];

        $explanation = is_string($data['explanation'] ?? null)
            ? $data['explanation']
            : 'Extracted quick-create fields from snippet.';

        $confidence = is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0;

        /** @var list<string> $warnings */
        $warnings = is_array($data['warnings'] ?? null)
            ? array_values(array_map('strval', $data['warnings']))
            : [];

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiQuickCreateDriverResponse(
            extractedValues: $extractedValues,
            fieldMeta: $fieldMeta,
            explanation: $explanation,
            confidence: $confidence,
            warnings: $warnings,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function assertColumnAbsentFromColumnState(string $columnKey, array $columns, string $contextLabel): void
    {
        foreach (['visible', 'order'] as $listKey) {
            if (is_array($columns[$listKey] ?? null)) {
                Assert::assertNotContains($columnKey, $columns[$listKey], "Column [{$columnKey}] must be excluded from {$contextLabel}.columns.{$listKey}.");
            }
        }

        if (is_array($columns['pinned'] ?? null)) {
            foreach (['left', 'right'] as $side) {
                if (is_array($columns['pinned'][$side] ?? null)) {
                    Assert::assertNotContains($columnKey, $columns['pinned'][$side], "Column [{$columnKey}] must be excluded from {$contextLabel}.columns.pinned.{$side}.");
                }
            }
        }

        if (is_array($columns['widths'] ?? null)) {
            Assert::assertArrayNotHasKey($columnKey, $columns['widths'], "Column [{$columnKey}] must be excluded from {$contextLabel}.columns.widths.");
        }
    }
}
