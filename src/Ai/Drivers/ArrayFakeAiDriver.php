<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tabula\Ai\DTO\AiDiagnosticIntentDriverResponse;
use Tabula\Ai\DTO\AiDiagnosticIntentRequest;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\DiagnosticsAiDriver;
use Throwable;

/**
 * Deterministic in-memory test double for TableAiDriver and DiagnosticsAiDriver with fluent stubbing, request recording, and privacy assertions.
 */
final class ArrayFakeAiDriver implements DiagnosticsAiDriver
{
    private AiQueryDriverResponse|Closure|null $queryResponder = null;

    private AiSummaryDriverResponse|Closure|null $summaryResponder = null;

    private AiImportAssistDriverResponse|Closure|null $importAssistResponder = null;

    private AiDiagnosticIntentDriverResponse|Closure|null $diagnosticResponder = null;

    /** @var list<AiDiagnosticIntentDriverResponse|Closure> */
    private array $diagnosticQueue = [];

    private ?Throwable $globalFailure = null;

    /** @var array<string, Throwable> */
    private array $capabilityFailures = [];

    /** @var list<AiQueryRequest> */
    private array $recordedQueries = [];

    /** @var list<AiSummaryRequest> */
    private array $recordedSummaries = [];

    /** @var list<AiImportAssistRequest> */
    private array $recordedImportAssists = [];

    /** @var list<AiDiagnosticIntentRequest> */
    private array $recordedDiagnostics = [];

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
     * @param  AiDiagnosticIntentDriverResponse|Closure(AiDiagnosticIntentRequest): (AiDiagnosticIntentDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithDiagnostics(AiDiagnosticIntentDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['diagnostics']);
        $this->globalFailure = null;
        $this->diagnosticQueue = [];

        if ($response instanceof AiDiagnosticIntentDriverResponse || $response instanceof Closure) {
            $this->diagnosticResponder = $response;

            return $this;
        }

        $this->diagnosticResponder = $this->normalizeDiagnosticResponse($response);

        return $this;
    }

    /**
     * @param  AiDiagnosticIntentDriverResponse|Closure(AiDiagnosticIntentRequest): (AiDiagnosticIntentDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function queueDiagnosticIntent(AiDiagnosticIntentDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['diagnostics']);
        $this->globalFailure = null;

        if ($response instanceof AiDiagnosticIntentDriverResponse || $response instanceof Closure) {
            $this->diagnosticQueue[] = $response;

            return $this;
        }

        $this->diagnosticQueue[] = $this->normalizeDiagnosticResponse($response);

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
        $this->diagnosticResponder = null;
        $this->diagnosticQueue = [];
        $this->globalFailure = null;
        $this->capabilityFailures = [];
        $this->recordedQueries = [];
        $this->recordedSummaries = [];
        $this->recordedImportAssists = [];
        $this->recordedDiagnostics = [];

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

    public function extractDiagnosticIntent(AiDiagnosticIntentRequest $request): AiDiagnosticIntentDriverResponse
    {
        $this->recordedDiagnostics[] = $request;
        $this->throwIfFailing('diagnostics');

        if ($this->diagnosticQueue !== []) {
            $queued = array_shift($this->diagnosticQueue);

            if ($queued instanceof Closure) {
                $result = $queued($request);

                return $result instanceof AiDiagnosticIntentDriverResponse
                    ? $result
                    : $this->normalizeDiagnosticResponse(is_array($result) ? $result : []);
            }

            if ($queued instanceof AiDiagnosticIntentDriverResponse) {
                return $queued;
            }
        }

        if ($this->diagnosticResponder instanceof Closure) {
            $result = ($this->diagnosticResponder)($request);

            return $result instanceof AiDiagnosticIntentDriverResponse
                ? $result
                : $this->normalizeDiagnosticResponse(is_array($result) ? $result : []);
        }

        if ($this->diagnosticResponder instanceof AiDiagnosticIntentDriverResponse) {
            return $this->diagnosticResponder;
        }

        return new AiDiagnosticIntentDriverResponse(
            mode: $request->requestedMode ?? 'missing_record',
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
     * @return list<AiDiagnosticIntentRequest>
     */
    public function recordedDiagnostics(): array
    {
        return $this->recordedDiagnostics;
    }

    /**
     * @return list<AiDiagnosticIntentRequest>
     */
    public function recordedDiagnosticRequests(): array
    {
        return $this->recordedDiagnostics;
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

    public function lastDiagnosticRequest(): ?AiDiagnosticIntentRequest
    {
        return $this->recordedDiagnostics === [] ? null : $this->recordedDiagnostics[array_key_last($this->recordedDiagnostics)];
    }

    public function assertNoRowDataSent(): self
    {
        Assert::assertTrue(
            $this->recordedSummaries !== [] || $this->recordedDiagnostics !== [],
            'Expected at least one AI summary or diagnostic request to be recorded.',
        );

        foreach ($this->recordedSummaries as $summaryRequest) {
            Assert::assertSame([], $summaryRequest->sampleRows, 'Expected zero raw sample rows to be sent to AI driver.');

            foreach ($summaryRequest->aggregates->groups as $group) {
                Assert::assertArrayNotHasKey('rows', $group, 'Expected group aggregates to never include raw rows.');
            }
        }

        foreach ($this->recordedDiagnostics as $diagRequest) {
            $payload = $diagRequest->toArray();

            foreach (['rows', 'sample_rows', 'row_data', 'records'] as $forbiddenKey) {
                Assert::assertArrayNotHasKey($forbiddenKey, $payload, "Diagnostic request must never contain [{$forbiddenKey}].");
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
        }

        return $this;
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

    public function assertChartColumnExcludedFromSchema(string $columnKey): self
    {
        $schemas = $this->recordedSchemas();
        Assert::assertNotEmpty($schemas, 'Expected at least one AI query or summary request to be recorded.');

        foreach ($schemas as $schema) {
            foreach ($schema->chartDimensions as $dimension) {
                Assert::assertNotSame($columnKey, $dimension['key'] ?? null, "Chart dimension [{$columnKey}] must be excluded from AI schema.");
            }

            foreach ($schema->chartMetrics as $metric) {
                Assert::assertNotSame($columnKey, $metric['key'] ?? null, "Chart metric [{$columnKey}] must be excluded from AI schema.");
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

        foreach ($this->recordedDiagnostics as $req) {
            $schemas[] = $req->schema;
        }

        return $schemas;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeQueryResponse(array $data): AiQueryDriverResponse
    {
        $rawChartProposal = $data['chart_proposal'] ?? ($data['chartProposal'] ?? null);
        /** @var array<string, mixed>|null $chartProposal */
        $chartProposal = is_array($rawChartProposal) ? $rawChartProposal : null;

        if (array_key_exists('proposed_state', $data) && is_array($data['proposed_state'])) {
            $proposedState = $data['proposed_state'];
        } else {
            $proposedState = $data;
            unset(
                $proposedState['explanation'],
                $proposedState['confidence'],
                $proposedState['ambiguities'],
                $proposedState['usage'],
                $proposedState['model'],
                $proposedState['chart_proposal'],
                $proposedState['chartProposal'],
            );
        }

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
            chartProposal: $chartProposal,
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
    private function normalizeDiagnosticResponse(array $data): AiDiagnosticIntentDriverResponse
    {
        $lookup = [];

        if (is_array($data['lookup'] ?? null)) {
            foreach ($data['lookup'] as $clause) {
                if (! is_array($clause)) {
                    continue;
                }

                $col = is_string($clause['column'] ?? null) ? trim($clause['column']) : '';
                $op = is_string($clause['operator'] ?? null) ? strtolower(trim($clause['operator'])) : 'eq';
                $val = is_scalar($clause['value'] ?? null) ? trim((string) $clause['value']) : '';

                if ($col !== '' && $val !== '') {
                    $lookup[] = [
                        'column' => $col,
                        'operator' => in_array($op, ['eq', 'contains', 'starts_with'], true) ? $op : 'eq',
                        'value' => $val,
                    ];
                }
            }
        }

        $usage = ($data['usage'] ?? null) instanceof AiTokenUsage ? $data['usage'] : null;

        return new AiDiagnosticIntentDriverResponse(
            mode: is_string($data['mode'] ?? null) ? $data['mode'] : 'missing_record',
            lookup: $lookup,
            actionKey: is_string($data['action_key'] ?? null) && $data['action_key'] !== '' ? $data['action_key'] : null,
            actionScope: is_string($data['action_scope'] ?? null) && $data['action_scope'] !== '' ? $data['action_scope'] : null,
            confidence: is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
        );
    }
}
