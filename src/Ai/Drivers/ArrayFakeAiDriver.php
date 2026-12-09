<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageRequest;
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
use Tabula\Contracts\TableAiApprovalTriageDriver;
use Throwable;

/**
 * Deterministic in-memory test double for TableAiDriver, TableAiApprovalTriageDriver, and DiagnosticsAiDriver with fluent stubbing, request recording, and privacy assertions.
 */
final class ArrayFakeAiDriver implements DiagnosticsAiDriver, TableAiApprovalTriageDriver
{
    private AiQueryDriverResponse|Closure|null $queryResponder = null;

    private AiSummaryDriverResponse|Closure|null $summaryResponder = null;

    private AiImportAssistDriverResponse|Closure|null $importAssistResponder = null;

    private AiApprovalTriageDriverResponse|Closure|null $approvalTriageResponder = null;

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

    /** @var list<AiApprovalTriageRequest> */
    private array $recordedApprovalTriages = [];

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
     * @param  AiApprovalTriageDriverResponse|Closure(AiApprovalTriageRequest): (AiApprovalTriageDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function respondWithApprovalTriage(AiApprovalTriageDriverResponse|Closure|array $response): self
    {
        unset($this->capabilityFailures['approval_triage']);
        $this->globalFailure = null;

        if ($response instanceof AiApprovalTriageDriverResponse || $response instanceof Closure) {
            $this->approvalTriageResponder = $response;

            return $this;
        }

        $this->approvalTriageResponder = $this->normalizeApprovalTriageResponse($response);

        return $this;
    }

    /**
     * @param  AiApprovalTriageDriverResponse|Closure(AiApprovalTriageRequest): (AiApprovalTriageDriverResponse|array<string, mixed>)|array<string, mixed>  $response
     */
    public function fakeApprovalTriageResponse(AiApprovalTriageDriverResponse|Closure|array $response): self
    {
        return $this->respondWithApprovalTriage($response);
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
        $this->approvalTriageResponder = null;
        $this->diagnosticResponder = null;
        $this->diagnosticQueue = [];
        $this->globalFailure = null;
        $this->capabilityFailures = [];
        $this->recordedQueries = [];
        $this->recordedSummaries = [];
        $this->recordedImportAssists = [];
        $this->recordedApprovalTriages = [];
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

    public function triageApprovals(AiApprovalTriageRequest $request): AiApprovalTriageDriverResponse
    {
        $this->recordedApprovalTriages[] = $request;
        $this->throwIfFailing('approval_triage');

        if ($this->approvalTriageResponder instanceof Closure) {
            $result = ($this->approvalTriageResponder)($request);

            return $result instanceof AiApprovalTriageDriverResponse
                ? $result
                : $this->normalizeApprovalTriageResponse(is_array($result) ? $result : []);
        }

        if ($this->approvalTriageResponder instanceof AiApprovalTriageDriverResponse) {
            return $this->approvalTriageResponder;
        }

        $pending = $request->snapshot->pendingMyApproval;
        $overdue = $request->snapshot->overdueSlaCount;
        $headline = $pending === 0
            ? 'No approvals are currently waiting on your action.'
            : ($overdue > 0
                ? "{$overdue} overdue approval(s) and {$pending} total item(s) awaiting your review."
                : "{$pending} approval item(s) awaiting your review.");

        return new AiApprovalTriageDriverResponse(
            headline: $headline,
            bullets: [],
        );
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
     * @return list<AiApprovalTriageRequest>
     */
    public function recordedApprovalTriages(): array
    {
        return $this->recordedApprovalTriages;
    }

    /**
     * @return list<AiApprovalTriageRequest>
     */
    public function approvalTriageRequests(): array
    {
        return $this->recordedApprovalTriages;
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

    public function lastApprovalTriageRequest(): ?AiApprovalTriageRequest
    {
        return $this->recordedApprovalTriages === [] ? null : $this->recordedApprovalTriages[array_key_last($this->recordedApprovalTriages)];
    }

    public function lastDiagnosticRequest(): ?AiDiagnosticIntentRequest
    {
        return $this->recordedDiagnostics === [] ? null : $this->recordedDiagnostics[array_key_last($this->recordedDiagnostics)];
    }

    /**
     * @param  list<string>  $forbiddenSubstrings
     */
    public function assertNoPiiSentInApprovalTriage(array $forbiddenSubstrings = []): self
    {
        Assert::assertNotEmpty($this->recordedApprovalTriages, 'Expected at least one AI approval triage request to be recorded.');

        foreach ($this->recordedApprovalTriages as $triageRequest) {
            $payload = $triageRequest->toArray();
            Assert::assertArrayNotHasKey('sample_rows', $payload, 'Expected approval triage request to never include sample_rows.');

            $stateSummary = $payload['active_state_summary'] ?? [];
            if (is_array($stateSummary)) {
                Assert::assertArrayNotHasKey('search', $stateSummary, 'Expected free-text search to be redacted from approval triage request.');
            }

            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            Assert::assertStringNotContainsString('tb1_', $json, 'Expected zero encoded row keys in approval triage request.');

            foreach ($forbiddenSubstrings as $secret) {
                if ($secret !== '') {
                    Assert::assertStringNotContainsStringIgnoringCase($secret, $json, "Forbidden PII substring [{$secret}] leaked into approval triage request.");
                }
            }
        }

        return $this;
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

    /**
     * @param  list<string>  $forbiddenSubstrings
     */
    public function assertNoRowKeysOrPiiSent(array $forbiddenSubstrings = []): self
    {
        Assert::assertNotEmpty($this->recordedQueries, 'Expected at least one AI query request to be recorded.');

        foreach ($this->recordedQueries as $queryRequest) {
            $schemaArray = $queryRequest->schema->toArray();
            $outputSchema = $queryRequest->schema->toOutputJsonSchema();

            foreach (['rows', 'data', 'row', 'target', 'primary_key', 'row_key'] as $forbiddenKey) {
                Assert::assertArrayNotHasKey($forbiddenKey, $schemaArray, "AI schema must never expose [{$forbiddenKey}].");
            }

            $encoded = json_encode([
                'schema' => $schemaArray,
                'output_schema' => $outputSchema,
                'current_state' => $queryRequest->currentState,
            ], JSON_THROW_ON_ERROR);

            Assert::assertStringNotContainsString('tb1_', $encoded, 'Row key tokens (tb1_*) must never be sent to the AI driver.');

            foreach ($forbiddenSubstrings as $needle) {
                if ($needle !== '') {
                    Assert::assertStringNotContainsString($needle, $encoded, "Forbidden PII/row substring [{$needle}] leaked to AI driver.");
                }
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

        foreach ($this->recordedApprovalTriages as $req) {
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

        if (array_key_exists('proposed_state', $data)) {
            $proposedState = is_array($data['proposed_state']) ? $data['proposed_state'] : [];
        } else {
            $proposedState = array_diff_key($data, array_flip([
                'row_drill_down',
                'chart_proposal',
                'chartProposal',
                'explanation',
                'confidence',
                'ambiguities',
                'usage',
                'model',
            ]));
        }

        $explanation = is_string($data['explanation'] ?? null)
            ? $data['explanation']
            : 'Applied requested table filters.';

        $confidence = is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : 1.0;

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($data['ambiguities'] ?? null)
            ? array_values(array_map('strval', $data['ambiguities']))
            : [];

        $usage = $this->normalizeUsage($data['usage'] ?? null);

        /** @var array<string, mixed>|null $proposedRowDrillDown */
        $proposedRowDrillDown = array_key_exists('row_drill_down', $data) && is_array($data['row_drill_down'])
            ? $data['row_drill_down']
            : null;

        return new AiQueryDriverResponse(
            proposedState: $proposedState,
            explanation: $explanation,
            confidence: $confidence,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
            proposedRowDrillDown: $proposedRowDrillDown,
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

        $usage = $this->normalizeUsage($data['usage'] ?? null);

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

        $usage = $this->normalizeUsage($data['usage'] ?? null);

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
    private function normalizeApprovalTriageResponse(array $data): AiApprovalTriageDriverResponse
    {
        /** @var list<string> $bullets */
        $bullets = is_array($data['bullets'] ?? null)
            ? array_values(array_map('strval', $data['bullets']))
            : [];

        /** @var list<array<string, mixed>> $priorityCallouts */
        $priorityCallouts = is_array($data['priority_callouts'] ?? null)
            ? array_values(array_filter($data['priority_callouts'], 'is_array'))
            : [];

        /** @var list<array<string, mixed>> $filterChips */
        $filterChips = is_array($data['filter_chips'] ?? null)
            ? array_values(array_filter($data['filter_chips'], 'is_array'))
            : [];

        $usage = $this->normalizeUsage($data['usage'] ?? null);

        return new AiApprovalTriageDriverResponse(
            headline: is_string($data['headline'] ?? null) ? $data['headline'] : 'Approval Queue Triage',
            bullets: $bullets,
            priorityCallouts: $priorityCallouts,
            filterChips: $filterChips,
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

        $usage = $this->normalizeUsage($data['usage'] ?? null);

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

    private function normalizeUsage(mixed $raw): ?AiTokenUsage
    {
        if ($raw instanceof AiTokenUsage) {
            return $raw;
        }

        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $input = is_numeric($raw['input_tokens'] ?? null)
            ? max(0, (int) $raw['input_tokens'])
            : (is_numeric($raw['prompt_tokens'] ?? null) ? max(0, (int) $raw['prompt_tokens']) : 0);

        $output = is_numeric($raw['output_tokens'] ?? null)
            ? max(0, (int) $raw['output_tokens'])
            : (is_numeric($raw['completion_tokens'] ?? null) ? max(0, (int) $raw['completion_tokens']) : 0);

        $thought = is_numeric($raw['thought_tokens'] ?? null)
            ? max(0, (int) $raw['thought_tokens'])
            : 0;

        $cached = is_numeric($raw['cached_tokens'] ?? null)
            ? max(0, (int) $raw['cached_tokens'])
            : 0;

        $total = is_numeric($raw['total_tokens'] ?? null)
            ? max(0, (int) $raw['total_tokens'])
            : ($input + $output + $thought);

        $cost = is_numeric($raw['estimated_cost_usd'] ?? null)
            ? (float) $raw['estimated_cost_usd']
            : null;

        return new AiTokenUsage(
            inputTokens: $input,
            outputTokens: $output,
            totalTokens: $total,
            estimatedCostUsd: $cost,
            thoughtTokens: $thought,
            cachedTokens: $cached,
            estimated: (bool) ($raw['estimated'] ?? false),
        );
    }
}
