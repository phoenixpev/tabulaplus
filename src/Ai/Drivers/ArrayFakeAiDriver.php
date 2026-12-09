<?php

declare(strict_types=1);

namespace Tabula\Ai\Drivers;

use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationDriverResponse;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;
use Tabula\Contracts\OutlierInvestigationAiDriver;
use Tabula\Contracts\TableAiSimulationDriver;
use Throwable;

/**
 * Deterministic in-memory test double for TableAiDriver (including OutlierInvestigationAiDriver and TableAiSimulationDriver) with fluent stubbing, request recording, and privacy assertions.
 */
final class ArrayFakeAiDriver implements OutlierInvestigationAiDriver, TableAiSimulationDriver
{
    private AiQueryDriverResponse|Closure|null $queryResponder = null;

    private AiSummaryDriverResponse|Closure|null $summaryResponder = null;

    private AiImportAssistDriverResponse|Closure|null $importAssistResponder = null;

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
        $this->outlierResponder = null;
        $this->whatIfSimulationResponder = null;
        $this->globalFailure = null;
        $this->capabilityFailures = [];
        $this->recordedQueries = [];
        $this->recordedSummaries = [];
        $this->recordedImportAssists = [];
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
        Assert::assertNotEmpty($this->recordedSummaries, 'Expected at least one AI summary request to be recorded.');

        foreach ($this->recordedSummaries as $summaryRequest) {
            Assert::assertSame([], $summaryRequest->sampleRows, 'Expected zero raw sample rows to be sent to AI driver.');

            foreach ($summaryRequest->aggregates->groups as $group) {
                Assert::assertArrayNotHasKey('rows', $group, 'Expected group aggregates to never include raw rows.');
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

    public function assertResponseLocaleRequested(?string $expectedLocale): self
    {
        Assert::assertTrue(
            $this->recordedQueries !== [] || $this->recordedSummaries !== [] || $this->recordedImportAssists !== [],
            'Expected at least one AI request to be recorded.',
        );

        Assert::assertSame($expectedLocale, $this->lastRequestedResponseLocale);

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

        foreach ($this->recordedOutlierInvestigations as $req) {
            $schemas[] = $req->schema;
        }

        foreach ($this->recordedWhatIfSimulations as $req) {
            $schemas[] = $req->schema;
        }

        return $schemas;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeQueryResponse(array $data): AiQueryDriverResponse
    {
        $proposedState = array_key_exists('proposed_state', $data) && is_array($data['proposed_state'])
            ? $data['proposed_state']
            : $data;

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

        return new AiQueryDriverResponse(
            proposedState: $proposedState,
            explanation: $explanation,
            confidence: $confidence,
            ambiguities: $ambiguities,
            usage: $usage,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
            responseLocale: $responseLocale,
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
}
