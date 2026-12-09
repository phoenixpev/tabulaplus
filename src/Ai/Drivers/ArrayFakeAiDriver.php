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
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\ConditionalFormattingAiDriver;
use Tabula\Contracts\TableAiActionDriver;
use Tabula\Contracts\TableAiBatchEditDriver;
use Tabula\Contracts\TableAiFormulaDriver;
use Throwable;

/**
 * Deterministic in-memory test double for TableAiDriver, TableAiActionDriver, TableAiBatchEditDriver, ConditionalFormattingAiDriver, and TableAiFormulaDriver with fluent stubbing, request recording, and privacy assertions.
 */
final class ArrayFakeAiDriver implements ConditionalFormattingAiDriver, TableAiActionDriver, TableAiBatchEditDriver, TableAiFormulaDriver
{
    private AiQueryDriverResponse|Closure|null $queryResponder = null;

    private AiSummaryDriverResponse|Closure|null $summaryResponder = null;

    private AiImportAssistDriverResponse|Closure|null $importAssistResponder = null;

    private AiActionDriverResponse|Closure|null $actionResponder = null;

    private AiBatchEditDriverResponse|Closure|null $batchEditResponder = null;

    private AiFormattingDriverResponse|Closure|null $formattingResponder = null;

    private AiFormulaDriverResponse|Closure|null $formulaResponder = null;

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
        $this->globalFailure = null;
        $this->capabilityFailures = [];
        $this->recordedQueries = [];
        $this->recordedSummaries = [];
        $this->recordedImportAssists = [];
        $this->recordedActions = [];
        $this->recordedBatchEdits = [];
        $this->recordedFormattings = [];
        $this->recordedFormulas = [];

        return $this;
    }

    public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
    {
        $this->recordedQueries[] = $request;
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

        return new AiSummaryDriverResponse(
            headline: is_string($data['headline'] ?? null) ? $data['headline'] : 'Executive Summary',
            bullets: $bullets,
            anomalies: $anomalies,
            suggestedFollowUps: $followUps,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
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
}
