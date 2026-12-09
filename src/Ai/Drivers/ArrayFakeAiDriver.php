<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\TableAiDriver;
use Throwable;

/**
 * Deterministic in-memory test double for TableAiDriver with fluent stubbing, request recording, and privacy assertions.
 */
final class ArrayFakeAiDriver implements TableAiDriver
{
    private AiQueryDriverResponse|Closure|null $queryResponder = null;

    private AiSummaryDriverResponse|Closure|null $summaryResponder = null;

    private AiImportAssistDriverResponse|Closure|null $importAssistResponder = null;

    private ?Throwable $globalFailure = null;

    /** @var array<string, Throwable> */
    private array $capabilityFailures = [];

    /** @var list<AiQueryRequest> */
    private array $recordedQueries = [];

    /** @var list<AiSummaryRequest> */
    private array $recordedSummaries = [];

    /** @var list<AiImportAssistRequest> */
    private array $recordedImportAssists = [];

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
        $this->globalFailure = null;
        $this->capabilityFailures = [];
        $this->recordedQueries = [];
        $this->recordedSummaries = [];
        $this->recordedImportAssists = [];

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

    public function assertNoRowDataSent(): self
    {
        Assert::assertNotEmpty($this->recordedSummaries, 'Expected at least one AI summary request to be recorded.');

        foreach ($this->recordedSummaries as $summaryRequest) {
            Assert::assertSame([], $summaryRequest->sampleRows, 'Expected zero raw sample rows to be sent to AI driver.');

            foreach ($summaryRequest->aggregates->groups as $group) {
                Assert::assertArrayNotHasKey('rows', $group, 'Expected group aggregates to never include raw rows.');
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
}
