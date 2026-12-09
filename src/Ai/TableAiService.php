<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageRequest;
use Tabula\Ai\DTO\AiApprovalTriageResult;
use Tabula\Ai\DTO\AiApprovalTriageSnapshot;
use Tabula\Ai\DTO\AiChartProposal;
use Tabula\Ai\DTO\AiDiagnosticIntentDriverResponse;
use Tabula\Ai\DTO\AiDiagnosticIntentRequest;
use Tabula\Ai\DTO\AiDiagnosticResult;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiRowDrillDownProposal;
use Tabula\Ai\DTO\AiRowDrillDownRule;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\DTO\ResolvedApprovalTriageContext;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Ai\Triage\AiApprovalPromptThresholdParser;
use Tabula\Ai\Triage\AiApprovalTriageAggregator;
use Tabula\Ai\Triage\AiApprovalTriageValidator;
use Tabula\Ai\Triage\AiTriageHandoffTokenCodec;
use Tabula\Contracts\DiagnosticsAiDriver;
use Tabula\Contracts\TableAiApprovalTriageDriver;
use Tabula\Contracts\TableAiDriver;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportPreviewService;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Sorting\SortClause;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Orchestrates schema sanitization, prompt hygiene, actor/tenant-isolated caching,
 * daily quotas, driver invocation, strict proposal validation, and audit events.
 */
final class TableAiService
{
    /** @var list<string> */
    private const array NORMALIZATION_KINDS = [
        'trim',
        'lowercase',
        'uppercase',
        'date_format',
        'currency_strip',
        'boolean_map',
        'enum_map',
        'custom',
    ];

    public function __construct(
        private readonly AiManager $aiManager,
        private readonly AiSchemaSanitizer $sanitizer,
        private readonly AiQueryProposalValidator $proposalValidator,
        private readonly TableRequestValidator $requestValidator,
        private readonly TableQueryEngine $engine,
        private readonly ImportPreviewService $importPreviewService,
        private readonly ActorResolver $actorResolver,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?AiRowDrillDownResolver $rowDrillDownResolver = null,
        private readonly ?AiApprovalBridge $approvalBridge = null,
        private readonly ?AiApprovalPromptThresholdParser $promptThresholdParser = null,
        private readonly ?AiApprovalTriageAggregator $triageAggregator = null,
        private readonly ?AiApprovalTriageValidator $triageValidator = null,
        private readonly ?AiTriageHandoffTokenCodec $triageTokenCodec = null,
        private readonly ?MissingRecordDiagnosticEngine $missingRecordEngine = null,
        private readonly ?ActionEligibilityDiagnosticEngine $actionEligibilityEngine = null,
        private readonly AiChartProposalValidator $chartProposalValidator = new AiChartProposalValidator,
        private readonly AiChartComposerService $chartComposer = new AiChartComposerService,
        private readonly ?AiTokenBudgetEnforcer $budgetEnforcer = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  list<string>  $clientLinkedTables
     */
    public function query(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawCurrentState = [],
        ?string $mergeMode = null,
        array $clientLinkedTables = [],
        ?string $promptTemplateId = null,
    ): AiQueryProposal {
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $effectiveMergeMode = $mergeMode !== null ? strtolower(trim($mergeMode)) : $aiConfig->getMergeMode();

        if (! in_array($effectiveMergeMode, ['merge', 'replace'], true)) {
            $effectiveMergeMode = $aiConfig->getMergeMode();
        }

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request, $clientLinkedTables);
        $capability = $schema->queryEnabled ? 'query' : 'row_drill_down';
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $driverName = $this->aiManager->resolveDriverName($config);
        $cacheTtl = $aiConfig->getCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildQueryCacheKey(
                table: $table,
                capability: $capability,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                mergeMode: $effectiveMergeMode,
                currentState: $currentState,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $proposal = $this->hydrateCachedProposal($cachedPayload, $schema->schemaHash);

                if ($proposal->rowDrillDownRule !== null) {
                    $resolved = $this->resolveRowDrillDown($table, $config, $aiConfig, $schema, $proposal->rowDrillDownRule, $request);
                    $proposal = $proposal->withRowDrillDown($resolved);
                }

                if ($proposal->chartProposal !== null && $schema->chartComposerEnabled) {
                    $chartPreview = $this->chartComposer->resolve(
                        table: $table,
                        config: $config,
                        aiConfig: $aiConfig,
                        schema: $schema,
                        proposal: $proposal->chartProposal,
                        state: $proposal->validatedState,
                        request: $request,
                    );
                    $proposal = $proposal->withChartPreview($chartPreview);
                }

                $this->dispatchEvent(
                    table: $table,
                    capability: $capability,
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $proposal->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                    promptTemplateId: $promptTemplateId,
                );

                return $proposal;
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, $capability, $actorId, $promptHash, $start, $request, $promptTemplateId);
        $this->enforceDailyLimit($table, $aiConfig, $capability, $driverName, $actorId, $promptHash, $start, $request, $promptTemplateId);

        $aiRequest = new AiQueryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            currentState: $currentState,
            mergeMode: $effectiveMergeMode,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: $capability,
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->translateQuery($aiRequest),
            promptTemplateId: $promptTemplateId,
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

        try {
            $proposal = $this->proposalValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: $driverResponse,
                currentState: $currentState,
                mergeMode: $effectiveMergeMode,
                request: $request,
                cached: false,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage, $status, $request, $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $proposal->toCacheArray(), now()->addSeconds($cacheTtl));
        }

        if ($proposal->rowDrillDownRule !== null) {
            $resolved = $this->resolveRowDrillDown($table, $config, $aiConfig, $schema, $proposal->rowDrillDownRule, $request);
            $proposal = $proposal->withRowDrillDown($resolved);
        }

        if ($proposal->chartProposal !== null && $schema->chartComposerEnabled) {
            $chartPreview = $this->chartComposer->resolve(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                proposal: $proposal->chartProposal,
                state: $proposal->validatedState,
                request: $request,
            );
            $proposal = $proposal->withChartPreview($chartPreview);
        }

        $this->dispatchEvent(
            table: $table,
            capability: $capability,
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $proposal->droppedFields,
            usage: $effectiveUsage ?? $proposal->usage,
            status: 'ok',
            request: $request,
            promptTemplateId: $promptTemplateId,
        );

        return $proposal;
    }

    /**
     * Resolve an interactive or reactive AI chart specification against live scoped data
     * without calling any LLM driver or consuming daily AI quota.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawSpec
     * @param  array<string, mixed>  $rawState
     * @return array{chart_proposal: array<string, mixed>, chart_preview: array<string, mixed>}
     */
    public function resolveChart(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $rawSpec,
        array $rawState = [],
    ): array {
        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);

        $ambiguities = [];
        $droppedFields = [];
        $chartProposal = $this->chartProposalValidator->validate(
            schema: $schema,
            rawProposal: $rawSpec,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        if ($chartProposal === null) {
            throw AiProposalException::emptyProposal(
                ambiguities: array_values(array_unique($ambiguities)),
                droppedFields: array_values(array_unique($droppedFields)),
            );
        }

        $validatedState = $this->requestValidator->validateQueryStateArray(
            $table,
            (clone $config)->strictApiValidation(false),
            $rawState,
            $request,
        );

        $chartPreview = $this->chartComposer->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            proposal: $chartProposal,
            state: $validatedState,
            request: $request,
        );

        return [
            'chart_proposal' => $chartProposal->toArray(),
            'chart_preview' => $chartPreview->toArray(),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     * @return array<string, mixed>
     */
    public function summarize(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $rawState = [],
        ?string $rawPrompt = null,
        ?string $promptTemplateId = null,
    ): array {
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $prompt = ($rawPrompt !== null && trim($this->stripControlBytes($rawPrompt)) !== '')
            ? $this->sanitizePrompt($rawPrompt, $aiConfig, required: false)
            : null;
        $promptHash = hash('sha256', $prompt ?? '');
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        // Fail fast before running aggregate SQL queries when no AI driver is configured.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'summarize', $actorId, $promptHash, $start, $request, $promptTemplateId);

        $cacheTtl = $aiConfig->getSummaryCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;

        if ($cacheRepo === null && $this->budgetEnforcer !== null) {
            try {
                $this->budgetEnforcer->ensureNotExhausted(
                    table: $table,
                    aiConfig: $aiConfig,
                    request: $request,
                    capability: 'summarize',
                    driverName: $driverName,
                    model: $this->resolveDriverModel($driverName),
                    actorId: $actorId,
                );
            } catch (AiTokenBudgetExceededException $e) {
                $this->dispatchEvent($table, 'summarize', $driverName, $actorId, $promptHash, false, $start, [], null, 'budget_exceeded', $request, $promptTemplateId);

                throw $e;
            }
        }

        $state = $this->requestValidator->validateQueryStateArray($table, $config, $rawState, $request);
        $execution = $this->engine->execute($table, $config, $state, $request, [
            'endpoint' => 'ai_summarize',
            'include_counts' => true,
            'include_summaries' => true,
            'include_groups' => true,
            'include_charts' => true,
        ]);

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $snapshot = $this->sanitizer->buildAggregateSnapshot($table, $config, $aiConfig, $execution, $request);
        $sampleRows = $this->sanitizer->extractRedactedSampleRows($table, $config, $aiConfig, $execution, $request);
        $includedRowSample = $aiConfig->allowsRowSample() && $sampleRows !== [];

        $cacheKey = $cacheRepo !== null
            ? $this->buildSummaryCacheKey(
                table: $table,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                state: $state->toArray(),
                snapshotArray: $snapshot->toArray(),
                sampleRows: $sampleRows,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cached = $cacheRepo->get($cacheKey);

            if (is_array($cached)) {
                $cached['cached'] = true;

                $this->dispatchEvent(
                    table: $table,
                    capability: 'summarize',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: [],
                    usage: null,
                    status: 'ok',
                    request: $request,
                    promptTemplateId: $promptTemplateId,
                );

                return $cached;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'summarize', $driverName, $actorId, $promptHash, $start, $request, $promptTemplateId);

        $summaryRequest = new AiSummaryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            activeState: $state->toArray(),
            aggregates: $snapshot,
            sampleRows: $sampleRows,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'summarize',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $summaryRequest,
            driverCall: static fn (): mixed => $driver->summarizeAggregates($summaryRequest),
            promptTemplateId: $promptTemplateId,
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

        $anomalies = [];

        foreach ($driverResponse->anomalies as $anomaly) {
            if (! is_array($anomaly)) {
                continue;
            }

            $severity = strtolower((string) ($anomaly['severity'] ?? 'info'));

            if (! in_array($severity, ['info', 'warning', 'critical'], true)) {
                $severity = 'info';
            }

            $title = $this->sanitizeText((string) ($anomaly['title'] ?? ''), 120);
            $detail = $this->sanitizeText((string) ($anomaly['detail'] ?? ''), 300);

            if ($title === '' && $detail === '') {
                continue;
            }

            $item = [
                'severity' => $severity,
                'title' => $title,
                'detail' => $detail,
            ];

            if (is_string($anomaly['metric'] ?? null) && trim($anomaly['metric']) !== '') {
                $item['metric'] = $this->sanitizeText($anomaly['metric'], 80);
            } else {
                $item['metric'] = null;
            }

            $anomalies[] = $item;

            if (count($anomalies) >= 10) {
                break;
            }
        }

        $bullets = [];

        foreach ($driverResponse->bullets as $bullet) {
            if (! is_scalar($bullet)) {
                continue;
            }

            $clean = $this->sanitizeText((string) $bullet, 300);

            if ($clean !== '') {
                $bullets[] = $clean;
            }

            if (count($bullets) >= 10) {
                break;
            }
        }

        $followUps = [];

        foreach ($driverResponse->suggestedFollowUps as $followUp) {
            if (! is_scalar($followUp)) {
                continue;
            }

            $clean = $this->sanitizeText((string) $followUp, 200);

            if ($clean !== '') {
                $followUps[] = $clean;
            }

            if (count($followUps) >= 6) {
                break;
            }
        }

        $response = [
            'headline' => $this->sanitizeText($driverResponse->headline, 240),
            'bullets' => $bullets,
            'anomalies' => $anomalies,
            'suggested_follow_ups' => $followUps,
            'based_on_row_count' => $snapshot->totalRows,
            'included_row_sample' => $includedRowSample,
            'cached' => false,
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        ];

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $response, now()->addSeconds($cacheTtl));
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'summarize',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: [],
            usage: $effectiveUsage,
            status: 'ok',
            request: $request,
            promptTemplateId: $promptTemplateId,
        );

        return $response;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    public function importAssist(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $importToken,
    ): array {
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $importConfig = $table->import();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $metadata = $this->importPreviewService->readMetadata($importToken);

        if ($metadata === null || ($metadata['table_name'] ?? null) !== $table->name()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($metadata['owner_id'] ?? null) !== $actorId) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $importRequest = $this->sanitizer->buildImportAssistRequest($table->name(), $importConfig, $aiConfig, $metadata, $request);
        $promptHash = hash('sha256', json_encode([
            'token' => $importToken,
            'headers' => $importRequest->headers,
        ], JSON_THROW_ON_ERROR));

        $driverName = $this->aiManager->resolveDriverName($config);
        $driver = $this->resolveNonNullDriver($driverName, $table, 'import_assist', $actorId, $promptHash, $start, $request);
        $this->enforceDailyLimit($table, $aiConfig, 'import_assist', $driverName, $actorId, $promptHash, $start, $request);

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'import_assist',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $importRequest,
            driverCall: static fn (): mixed => $driver->suggestImportMapping($importRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

        $allowedColumnKeys = [];

        foreach ($importConfig->getColumns() as $col) {
            $allowedColumnKeys[$col->getKey()] = true;
        }

        $rawFileHeaders = is_array($metadata['headers'] ?? null) ? $metadata['headers'] : [];
        $allowedHeaders = array_flip(array_values(array_filter(array_map(
            static fn (mixed $h): string => is_scalar($h) ? (string) $h : '',
            $rawFileHeaders,
        ))));

        $suggestions = [];
        $mappedHeaders = [];

        foreach ($driverResponse->suggestions as $item) {
            if (! is_array($item)) {
                continue;
            }

            $colKey = $item['column_key'] ?? null;

            if (! is_string($colKey) || ! isset($allowedColumnKeys[$colKey])) {
                continue;
            }

            $suggestedHeader = $item['suggested_header'] ?? null;

            if ($suggestedHeader !== null) {
                if (! is_string($suggestedHeader) || ! isset($allowedHeaders[$suggestedHeader])) {
                    continue;
                }

                $mappedHeaders[$suggestedHeader] = true;
            }

            $source = ($item['source'] ?? null) === 'heuristic' ? 'heuristic' : 'ai';
            $confidence = is_numeric($item['confidence'] ?? null)
                ? max(0.0, min(1.0, (float) $item['confidence']))
                : 0.0;

            $suggestions[] = [
                'column_key' => $colKey,
                'suggested_header' => $suggestedHeader,
                'confidence' => $confidence,
                'reason' => $this->sanitizeText((string) ($item['reason'] ?? ''), 240),
                'source' => $source,
            ];
        }

        $normalizations = [];

        foreach ($driverResponse->normalizations as $norm) {
            if (! is_array($norm)) {
                continue;
            }

            $colKey = $norm['column_key'] ?? null;
            $header = $norm['header'] ?? null;

            if (! is_string($colKey) || ! isset($allowedColumnKeys[$colKey])) {
                continue;
            }

            if (! is_string($header) || ! isset($allowedHeaders[$header])) {
                continue;
            }

            $kind = strtolower((string) ($norm['kind'] ?? 'custom'));

            if (! in_array($kind, self::NORMALIZATION_KINDS, true)) {
                $kind = 'custom';
            }

            $entry = [
                'column_key' => $colKey,
                'header' => $header,
                'kind' => $kind,
                'description' => $this->sanitizeText((string) ($norm['description'] ?? ''), 240),
                'example_before' => is_string($norm['example_before'] ?? null)
                    ? $this->sanitizeText($norm['example_before'], 120)
                    : null,
                'example_after' => is_string($norm['example_after'] ?? null)
                    ? $this->sanitizeText($norm['example_after'], 120)
                    : null,
            ];

            if (is_array($norm['value_map'] ?? null)) {
                $cleanMap = [];

                foreach ($norm['value_map'] as $from => $to) {
                    if (is_scalar($from) && is_scalar($to)) {
                        $cleanMap[$this->sanitizeText((string) $from, 64)] = $this->sanitizeText((string) $to, 64);
                    }
                }

                if ($cleanMap !== []) {
                    $entry['value_map'] = $cleanMap;
                }
            }

            $normalizations[] = $entry;
        }

        foreach ($importRequest->heuristicMapping as $mappedHeader) {
            if ($mappedHeader !== '') {
                $mappedHeaders[$mappedHeader] = true;
            }
        }

        $unmappedHeaders = [];

        foreach (array_keys($allowedHeaders) as $headerName) {
            if (! isset($mappedHeaders[$headerName])) {
                $unmappedHeaders[] = $headerName;
            }
        }

        $warnings = [];

        foreach ($driverResponse->warnings as $warning) {
            if (! is_scalar($warning)) {
                continue;
            }

            $clean = $this->sanitizeText((string) $warning, 240);

            if ($clean !== '') {
                $warnings[] = $clean;
            }

            if (count($warnings) >= 10) {
                break;
            }
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'import_assist',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: [],
            usage: $effectiveUsage,
            status: 'ok',
            request: $request,
        );

        return [
            'import_token' => $importToken,
            'suggestions' => $suggestions,
            'normalizations' => $normalizations,
            'unmapped_headers' => $unmappedHeaders,
            'warnings' => $warnings,
            'cached' => false,
        ];
    }

    /**
     * Compute an actor-scoped, strictly PII-free approval queue triage brief, callouts,
     * validated filter chips, and optional bulk review handoff.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     */
    public function triageApprovals(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        ?string $rawPrompt = null,
        array $rawState = [],
        bool $forceRefresh = false,
    ): AiApprovalTriageResult {
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);

        if ($request->user() === null) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        if (! $aiConfig->allowsApprovalTriage()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $context = $this->resolveApprovalBridge()->resolve($table, $config, $aiConfig, $request);

        if ($context === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $prompt = ($rawPrompt !== null && trim($this->stripControlBytes($rawPrompt)) !== '')
            ? $this->sanitizePrompt($rawPrompt, $aiConfig, required: false)
            : null;
        $promptHash = hash('sha256', $prompt ?? '');
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        $state = $this->requestValidator->validateQueryStateArray($table, $config, $rawState, $request);

        // Fail fast before executing SQL aggregation when no AI driver is configured.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'approval_triage', $actorId, $promptHash, $start, $request);

        $cacheTtl = $aiConfig->getApprovalTriageCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;

        if (($cacheRepo === null || $forceRefresh) && $this->budgetEnforcer !== null) {
            try {
                $this->budgetEnforcer->ensureNotExhausted(
                    table: $table,
                    aiConfig: $aiConfig,
                    request: $request,
                    capability: 'approval_triage',
                    driverName: $driverName,
                    model: $this->resolveDriverModel($driverName),
                    actorId: $actorId,
                );
            } catch (AiTokenBudgetExceededException $e) {
                $this->dispatchEvent($table, 'approval_triage', $driverName, $actorId, $promptHash, false, $start, [], null, 'budget_exceeded', $request);

                throw $e;
            }
        }

        $promptThreshold = $prompt !== null ? $this->resolvePromptThresholdParser()->parse($prompt) : null;
        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $aggregator = $this->resolveTriageAggregator();
        $snapshot = $aggregator->aggregate($table, $config, $aiConfig, $context, $state, $request, $promptThreshold);
        $tenantScope = $aggregator->resolveTenantScope($request);
        $validator = $this->resolveTriageValidator();
        $currentState = $state->toArray();
        $activeStateSummary = $this->buildSafeActiveStateSummary($state, $schema);

        $cacheKey = $cacheRepo !== null
            ? $this->buildApprovalTriageCacheKey(
                table: $table,
                driverName: $driverName,
                actorId: $actorId,
                schemaHash: $schema->schemaHash,
                tenantScope: $tenantScope,
                context: $context,
                prompt: $prompt,
                state: $currentState,
                snapshot: $snapshot,
                locale: $schema->locale,
                timezone: $schema->timezone,
            )
            : null;

        if (! $forceRefresh && $cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $hydrated = $this->hydrateCachedApprovalTriage(
                    cachedPayload: $cachedPayload,
                    table: $table,
                    aiConfig: $aiConfig,
                    context: $context,
                    snapshot: $snapshot,
                    validator: $validator,
                    actorId: $actorId,
                    tenantScope: $tenantScope,
                );

                $this->dispatchEvent(
                    table: $table,
                    capability: 'approval_triage',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $hydrated->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                );

                return $hydrated;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'approval_triage', $driverName, $actorId, $promptHash, $start, $request);

        [$driverRequest, $driverCall] = $this->prepareApprovalTriageDriverCall(
            driver: $driver,
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            context: $context,
            activeStateSummary: $activeStateSummary,
            snapshot: $snapshot,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'approval_triage',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $driverRequest,
            driverCall: $driverCall,
        );
        /** @var AiApprovalTriageDriverResponse $driverResponse */
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

        $result = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            context: $context,
            snapshot: $snapshot,
            response: $driverResponse,
            currentState: $currentState,
            promptThreshold: $promptThreshold,
            prompt: $prompt,
            actorId: $actorId,
            tenantScope: $tenantScope,
            request: $request,
            cached: false,
        );

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cachePayload = $result->toArray();

            if (is_array($cachePayload['handoff'] ?? null)) {
                $cachePayload['handoff']['triage_handoff_token'] = null;
            }

            $cacheRepo->put($cacheKey, $cachePayload, now()->addSeconds($cacheTtl));
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'approval_triage',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $result->droppedFields,
            usage: $effectiveUsage ?? $result->usage,
            status: 'ok',
            request: $request,
        );

        return $result;
    }

    /**
     * Execute Mode 1 (missing_record) or Mode 2 (action_eligibility) self-service diagnostics.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $payload
     */
    public function diagnose(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $payload,
    ): AiDiagnosticResult {
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);

        $this->assertNoPrototypePollutionKeys($payload, 'payload');

        $rawPrompt = is_string($payload['prompt'] ?? null) ? $payload['prompt'] : '';
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: false);

        $requestedMode = is_string($payload['mode'] ?? null) && trim($payload['mode']) !== ''
            ? strtolower(trim($payload['mode']))
            : null;
        $rawState = is_array($payload['state'] ?? null) ? $payload['state'] : [];
        $rawLookup = is_array($payload['lookup'] ?? null) ? array_values($payload['lookup']) : [];
        $rowKeys = is_array($payload['row_keys'] ?? null) ? array_values(array_map('strval', $payload['row_keys'])) : [];
        $actionKey = is_string($payload['action_key'] ?? null) && trim($payload['action_key']) !== ''
            ? trim($payload['action_key'])
            : null;
        $actionScope = is_string($payload['action_scope'] ?? null) && trim($payload['action_scope']) !== ''
            ? strtolower(trim($payload['action_scope']))
            : null;
        $selectAllMatching = (bool) ($payload['select_all_matching'] ?? false);

        if ($prompt === '' && $rawLookup === [] && $rowKeys === []) {
            throw ValidationException::withMessages([
                'prompt' => ['Please describe what you are investigating or provide lookup criteria or row keys.'],
            ]);
        }

        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);
        $promptHashSource = $prompt !== ''
            ? $prompt
            : implode(':', [
                $requestedMode ?? 'auto',
                $actionKey ?? '',
                $actionScope ?? '',
                (string) count($rowKeys),
                (string) count($rawLookup),
            ]);
        $promptHash = hash('sha256', $promptHashSource);

        $missingEngine = $this->resolveMissingRecordEngine();
        $actionEngine = $this->resolveActionEligibilityEngine();

        // Determine deterministic 0-LLM short-circuit paths first.
        $isDeterministicLookup = $rawLookup !== [];
        $isDeterministicMode2 = $rowKeys !== [] && ($actionKey !== null || $actionScope === 'selection' || $prompt === '');

        if ($isDeterministicLookup || $isDeterministicMode2) {
            try {
                if ($isDeterministicMode2 && ($requestedMode === 'action_eligibility' || $requestedMode === null || ! $isDeterministicLookup)) {
                    $result = $actionEngine->diagnose(
                        table: $table,
                        config: $config,
                        aiConfig: $aiConfig,
                        request: $request,
                        rowKeys: $rowKeys,
                        actionKey: $actionKey,
                        actionScope: $actionScope,
                        selectAllMatching: $selectAllMatching,
                        usedAi: false,
                        cached: false,
                        usage: null,
                    );
                } else {
                    $result = $missingEngine->diagnose(
                        table: $table,
                        config: $config,
                        aiConfig: $aiConfig,
                        request: $request,
                        rawState: $rawState,
                        rawLookup: $rawLookup,
                        usedAi: false,
                        cached: false,
                        usage: null,
                    );
                }
            } catch (AuthorizationException|TableQueryTimeoutException $e) {
                $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

                throw $e;
            }

            $eventStatus = in_array($result->status, ['lookup_unresolved', 'action_unresolved'], true) ? 'empty' : 'ok';
            $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, false, $start, [], null, $eventStatus, $request);

            return $result;
        }

        // Natural-language extraction requires an active DiagnosticsAiDriver.
        $driver = $this->resolveDiagnosticsDriver($driverName, $table, $actorId, $promptHash, $start, $request);
        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $lookupColumns = $missingEngine->resolveLookupColumnsSpec($table, $config, $aiConfig, $request);
        $authorizedActions = $actionEngine->resolveAuthorizedActionsSpec($table, $config, $request);
        $currentState = $this->normalizeContextState($table, $config, $rawState, $request);

        $cacheTtl = $aiConfig->getDiagnosticsCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildDiagnosticsIntentCacheKey(
                table: $table,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                actorId: $actorId,
                requestedMode: $requestedMode,
                hasSelectedRows: $rowKeys !== [],
                prompt: $prompt,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        $driverIntent = null;
        $cacheHit = false;
        $effectiveUsage = null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedIntent = $cacheRepo->get($cacheKey);

            if (is_array($cachedIntent)) {
                $driverIntent = $this->hydrateCachedDiagnosticIntent($cachedIntent);
                $cacheHit = true;
            }
        }

        if ($driverIntent === null) {
            $this->enforceDailyLimit($table, $aiConfig, 'diagnostics', $driverName, $actorId, $promptHash, $start, $request);

            $intentRequest = new AiDiagnosticIntentRequest(
                tableName: $table->name(),
                prompt: $prompt,
                requestedMode: $requestedMode,
                schema: $schema,
                lookupColumns: $lookupColumns,
                authorizedActions: $authorizedActions,
                hasSelectedRows: $rowKeys !== [],
                activeState: $currentState,
                maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            );

            $metered = $this->executeMeteredDriverCall(
                table: $table,
                aiConfig: $aiConfig,
                request: $request,
                capability: 'diagnostics',
                driverName: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                startHrTime: $start,
                requestPayload: $intentRequest,
                driverCall: static fn (): AiDiagnosticIntentDriverResponse => $driver->extractDiagnosticIntent($intentRequest),
            );
            /** @var AiDiagnosticIntentDriverResponse $driverIntent */
            $driverIntent = $metered['response'];
            $effectiveUsage = $metered['usage'];

            if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
                $cacheRepo->put($cacheKey, [
                    'mode' => $driverIntent->mode,
                    'lookup' => $driverIntent->lookup,
                    'action_key' => $driverIntent->actionKey,
                    'action_scope' => $driverIntent->actionScope,
                    'confidence' => $driverIntent->confidence,
                ], now()->addSeconds($cacheTtl));
            }
        }

        // Resolve final execution mode after extraction (never trust unknown driver mode blindly).
        $effectiveMode = match (true) {
            $requestedMode === 'action_eligibility' => 'action_eligibility',
            $requestedMode === 'missing_record' => 'missing_record',
            $driverIntent->mode === 'action_eligibility' => 'action_eligibility',
            $driverIntent->mode === 'missing_record' => 'missing_record',
            $driverIntent->actionKey !== null && $driverIntent->lookup === [] => 'action_eligibility',
            $rowKeys !== [] && $driverIntent->lookup === [] => 'action_eligibility',
            default => 'missing_record',
        };

        $resolvedUsage = $cacheHit ? null : ($effectiveUsage ?? $driverIntent->usage);

        try {
            if ($effectiveMode === 'action_eligibility') {
                $result = $actionEngine->diagnose(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    rowKeys: $rowKeys,
                    actionKey: $actionKey ?? $driverIntent->actionKey,
                    actionScope: $actionScope ?? $driverIntent->actionScope,
                    selectAllMatching: $selectAllMatching,
                    usedAi: true,
                    cached: $cacheHit,
                    usage: $resolvedUsage,
                );
            } else {
                $result = $missingEngine->diagnose(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    rawState: $rawState,
                    rawLookup: $driverIntent->lookup,
                    usedAi: true,
                    cached: $cacheHit,
                    usage: $resolvedUsage,
                );
            }
        } catch (AuthorizationException|TableQueryTimeoutException $e) {
            $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, $cacheHit, $start, [], $resolvedUsage, 'error', $request);

            throw $e;
        }

        $eventStatus = in_array($result->status, ['lookup_unresolved', 'action_unresolved'], true) ? 'empty' : 'ok';
        $this->dispatchEvent(
            table: $table,
            capability: 'diagnostics',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: $cacheHit,
            startHrTime: $start,
            droppedFields: [],
            usage: $resolvedUsage,
            status: $eventStatus,
            request: $request,
        );

        return $result;
    }

    /**
     * Verify a short-lived tb_ai_trg_... handoff token and return validated proposal metadata
     * for FEAT-14 confirmed bulk review modals with decision left unselected for explicit human attestation.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $targetQuery
     * @return array{
     *     chain_key: string,
     *     action_key: string,
     *     action_label: string,
     *     scope: 'bulk',
     *     allows_partial_failures: bool,
     *     maker_checker_enforced: bool,
     *     target_query: array<string, mixed>,
     *     validated_state: TableQueryState,
     *     decision: null,
     * }
     */
    public function verifyTriageHandoffProposal(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $handoffToken,
        array $targetQuery = [],
    ): array {
        if ($request->user() === null) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        if (! $aiConfig->allowsApprovalTriage()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $context = $this->resolveApprovalBridge()->resolve($table, $config, $aiConfig, $request);

        if ($context === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeAi($aiConfig, 'approval_triage', $table, $config, $request)
            || $context->handoffMode !== 'feat14_confirm_modal'
            || $context->reviewBulkActionKey === null
        ) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $actorId = $this->actorResolver->resolve($request);
        $tenantScope = $this->resolveTriageAggregator()->resolveTenantScope($request);
        $routeScope = $table->context()->scopeToken() ?? '';

        $verified = $this->resolveTriageTokenCodec()->decodeAndVerify(
            token: $handoffToken,
            actorId: $actorId,
            tenantScope: $tenantScope,
            tableName: $table->name(),
            routeScope: $routeScope,
            chainKey: $context->chainKey,
            actionKey: $context->reviewBulkActionKey,
            targetQuery: $targetQuery,
        );

        $validatedState = $this->requestValidator->validateQueryStateArray($table, $config, $targetQuery, $request);

        return [
            'chain_key' => $verified['chain_key'],
            'action_key' => $verified['action_key'],
            'action_label' => $context->reviewBulkActionLabel ?? 'Review Approval',
            'scope' => $verified['scope'],
            'allows_partial_failures' => $context->reviewBulkAllowsPartialFailures,
            'maker_checker_enforced' => $context->hasMakerChecker,
            'target_query' => $targetQuery,
            'validated_state' => $validatedState,
            'decision' => null,
        ];
    }

    /**
     * Execute a metered AI driver call with atomic pre-flight token reservation and post-call reconciliation or release.
     *
     * @internal
     *
     * @template TResponse
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Closure(): TResponse  $driverCall
     * @param  (Closure(TResponse): ?AiTokenUsage)|null  $usageExtractor
     * @param  (Closure(TResponse): ?string)|null  $modelExtractor
     * @return array{response: TResponse, usage: ?AiTokenUsage}
     */
    public function executeMeteredDriverCall(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $capability,
        string $driverName,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        mixed $requestPayload,
        Closure $driverCall,
        ?Closure $usageExtractor = null,
        ?Closure $modelExtractor = null,
        ?string $promptTemplateId = null,
    ): array {
        $this->guardNotEmbedRequest($request);

        $model = $this->resolveDriverModel($driverName);

        try {
            $reservation = $this->budgetEnforcer?->reserveOrFail(
                table: $table,
                aiConfig: $aiConfig,
                request: $request,
                capability: $capability,
                driverName: $driverName,
                model: $model,
                actorId: $actorId,
                requestPayload: $requestPayload,
            );
        } catch (AiTokenBudgetExceededException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'budget_exceeded', $request, $promptTemplateId);

            throw $e;
        }

        $reconciled = false;

        try {
            $driverResponse = $driverCall();
            $driverUsage = $usageExtractor !== null
                ? $usageExtractor($driverResponse)
                : (is_object($driverResponse) && property_exists($driverResponse, 'usage') && $driverResponse->usage instanceof AiTokenUsage
                    ? $driverResponse->usage
                    : null);
            $actualModel = $modelExtractor !== null
                ? $modelExtractor($driverResponse)
                : (is_object($driverResponse) && property_exists($driverResponse, 'model') && is_string($driverResponse->model)
                    ? $driverResponse->model
                    : null);

            $effectiveUsage = $reservation !== null && $this->budgetEnforcer !== null
                ? $this->budgetEnforcer->reconcile(
                    active: $reservation,
                    driverUsage: $driverUsage,
                    inputPayload: $requestPayload,
                    outputPayload: $driverResponse,
                    actualModel: $actualModel,
                )
                : $driverUsage;

            $reconciled = true;

            return [
                'response' => $driverResponse,
                'usage' => $effectiveUsage,
            ];
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $model,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, $e->droppedFields, null, $status, $request, $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $model,
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, $promptTemplateId);

            throw $this->wrapDriverFailure($e, $driverName);
        } finally {
            if (! $reconciled && $reservation !== null && $this->budgetEnforcer !== null) {
                $this->budgetEnforcer->release($reservation);
            }
        }
    }

    public function sanitizePrompt(string $rawPrompt, AiConfig $aiConfig, bool $required = true): string
    {
        $clean = trim($this->stripControlBytes($rawPrompt));

        if ($required && $clean === '') {
            throw ValidationException::withMessages([
                'prompt' => ['The prompt field is required.'],
            ]);
        }

        $maxLength = $aiConfig->getMaxPromptLength();

        if (mb_strlen($clean) > $maxLength) {
            throw ValidationException::withMessages([
                'prompt' => ["The prompt must not exceed {$maxLength} characters."],
            ]);
        }

        return $clean;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     * @return array<string, mixed>
     */
    private function normalizeContextState(
        AbstractTable $table,
        TableConfig $config,
        array $rawState,
        Request $request,
    ): array {
        if ($rawState === []) {
            return [];
        }

        try {
            $validated = $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $rawState,
                $request,
            );

            $arr = $validated->toArray();
            unset($arr['now']);

            return $arr;
        } catch (ValidationException) {
            return [];
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveNonNullDriver(
        string $driverName,
        AbstractTable $table,
        string $capability,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        Request $request,
        ?string $promptTemplateId = null,
    ): TableAiDriver {
        try {
            $driver = $this->aiManager->driver($driverName);
        } catch (AiDriverUnavailableException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($driver instanceof NullAiDriver) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, $promptTemplateId);

            throw AiDriverUnavailableException::unconfigured($driverName);
        }

        return $driver;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveDiagnosticsDriver(
        string $driverName,
        AbstractTable $table,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        Request $request,
    ): DiagnosticsAiDriver {
        try {
            $driver = $this->aiManager->driver($driverName);
        } catch (AiDriverUnavailableException $e) {
            $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($driver instanceof NullAiDriver || ! $driver instanceof DiagnosticsAiDriver) {
            $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'diagnostics',
                model: $this->resolveDriverModel($driverName),
            );
        }

        return $driver;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function buildDiagnosticsIntentCacheKey(
        AbstractTable $table,
        string $driverName,
        string $schemaHash,
        string $actorId,
        ?string $requestedMode,
        bool $hasSelectedRows,
        string $prompt,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'diagnostics_intent',
            'driver' => $driverName,
            'model' => $this->resolveDriverModel($driverName),
            'actor_schema_hash' => $schemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'actor' => $actorId,
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'requested_mode' => $requestedMode,
            'has_selected_rows' => $hasSelectedRows,
            'prompt' => $prompt,
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:diag:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $cached
     */
    private function hydrateCachedDiagnosticIntent(array $cached): AiDiagnosticIntentDriverResponse
    {
        /** @var list<array{column: string, operator: string, value: string}> $lookup */
        $lookup = [];

        if (is_array($cached['lookup'] ?? null)) {
            foreach ($cached['lookup'] as $clause) {
                if (is_array($clause) && is_string($clause['column'] ?? null) && is_string($clause['value'] ?? null)) {
                    $lookup[] = [
                        'column' => $clause['column'],
                        'operator' => is_string($clause['operator'] ?? null) ? $clause['operator'] : 'eq',
                        'value' => $clause['value'],
                    ];
                }
            }
        }

        return new AiDiagnosticIntentDriverResponse(
            mode: is_string($cached['mode'] ?? null) ? $cached['mode'] : 'missing_record',
            lookup: $lookup,
            actionKey: is_string($cached['action_key'] ?? null) && $cached['action_key'] !== '' ? $cached['action_key'] : null,
            actionScope: is_string($cached['action_scope'] ?? null) && $cached['action_scope'] !== '' ? $cached['action_scope'] : null,
            confidence: is_numeric($cached['confidence'] ?? null) ? (float) $cached['confidence'] : 1.0,
            usage: null,
            model: null,
        );
    }

    private function resolveMissingRecordEngine(): MissingRecordDiagnosticEngine
    {
        if ($this->missingRecordEngine !== null) {
            return $this->missingRecordEngine;
        }

        $container = Container::getInstance();

        if ($container->bound(MissingRecordDiagnosticEngine::class)) {
            return $container->make(MissingRecordDiagnosticEngine::class);
        }

        return new MissingRecordDiagnosticEngine(
            engine: $this->engine,
            requestValidator: $this->requestValidator,
            redactor: $container->bound(AiDiagnosticValueRedactor::class)
                ? $container->make(AiDiagnosticValueRedactor::class)
                : new AiDiagnosticValueRedactor,
        );
    }

    private function resolveActionEligibilityEngine(): ActionEligibilityDiagnosticEngine
    {
        if ($this->actionEligibilityEngine !== null) {
            return $this->actionEligibilityEngine;
        }

        $container = Container::getInstance();

        if ($container->bound(ActionEligibilityDiagnosticEngine::class)) {
            return $container->make(ActionEligibilityDiagnosticEngine::class);
        }

        return $container->make(ActionEligibilityDiagnosticEngine::class);
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertNoPrototypePollutionKeys(array $data, string $prefix): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                throw ValidationException::withMessages([
                    $prefix => ["Disallowed key [{$key}] in request payload."],
                ]);
            }

            if (is_array($value)) {
                $this->assertNoPrototypePollutionKeys($value, $prefix);
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function enforceDailyLimit(
        AbstractTable $table,
        AiConfig $aiConfig,
        string $capability,
        string $driverName,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        Request $request,
        ?string $promptTemplateId = null,
    ): void {
        $limit = $aiConfig->getDailyLimit();

        if ($limit === null || $limit <= 0) {
            return;
        }

        $container = Container::getInstance();

        if (! $container->bound(RateLimiter::class)) {
            return;
        }

        /** @var RateLimiter $limiter */
        $limiter = $container->make(RateLimiter::class);
        $rateKey = "tabula:ai:daily:{$table->name()}:{$actorId}";

        if ($limiter->tooManyAttempts($rateKey, $limit)) {
            $retryAfter = max(1, (int) $limiter->availableIn($rateKey));
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'rate_limited', $request, $promptTemplateId);

            throw AiRateLimitException::exceeded(
                retryAfter: $retryAfter,
                provider: $driverName,
                model: $this->resolveDriverModel($driverName),
                reason: 'rate_limited',
                message: "AI daily quota exceeded for '{$driverName}'. Please retry in {$retryAfter}s.",
            );
        }

        $limiter->hit($rateKey, 86400);
    }

    private function wrapDriverFailure(Throwable $e, string $driverName): AiProposalException
    {
        return AiProposalException::driverError(
            message: "AI driver '{$driverName}' encountered an error while processing your request.",
            previous: $e,
            provider: $driverName,
            model: $this->resolveDriverModel($driverName),
            reason: 'upstream_error',
            detail: $e->getMessage(),
        );
    }

    private function resolveDriverModel(string $driverName): ?string
    {
        if ($driverName === 'gemini') {
            $model = trim(ContainerConfig::string('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite'));

            return $model !== '' ? $model : 'gemini-3.5-flash-lite';
        }

        $configured = ContainerConfig::nullableString("tabula.ai.drivers.{$driverName}.model");

        return $configured !== null && trim($configured) !== '' ? trim($configured) : null;
    }

    private function resolveCacheRepository(AiConfig $aiConfig): ?CacheRepository
    {
        return ContainerConfig::optionalCacheStore($aiConfig->getCacheStore(), 'tabula.ai.cache_store')
            ?? ContainerConfig::optionalCacheStore(null, 'tabula.cache.store');
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     */
    private function buildQueryCacheKey(
        AbstractTable $table,
        string $capability,
        string $driverName,
        string $schemaHash,
        string $prompt,
        string $mergeMode,
        array $currentState,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $stateForHash = $currentState;
        unset($stateForHash['now']);

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => $capability,
            'driver' => $driverName,
            'actor_schema_hash' => $schemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prompt' => $prompt,
            'merge_mode' => $mergeMode,
            'context_state_hash' => hash('sha256', json_encode($stateForHash, JSON_THROW_ON_ERROR)),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $snapshotArray
     * @param  list<array<string, mixed>>  $sampleRows
     */
    private function buildSummaryCacheKey(
        AbstractTable $table,
        string $driverName,
        string $schemaHash,
        ?string $prompt,
        array $state,
        array $snapshotArray,
        array $sampleRows,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $stateForHash = $state;
        unset($stateForHash['now']);

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'summarize',
            'driver' => $driverName,
            'actor_schema_hash' => $schemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prompt' => $prompt,
            'context_state_hash' => hash('sha256', json_encode($stateForHash, JSON_THROW_ON_ERROR)),
            'aggregates_hash' => hash('sha256', json_encode($snapshotArray, JSON_THROW_ON_ERROR)),
            'sample_rows_hash' => hash('sha256', json_encode($sampleRows, JSON_THROW_ON_ERROR)),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    private function resolveTenantScope(Request $request): ?string
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager->resolveTenantScope($request);
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            return $container->make(PreferenceManager::class)->resolveTenantScope($request);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedProposal(array $cachedPayload, string $schemaHash): AiQueryProposal
    {
        $rawState = is_array($cachedPayload['validated_state'] ?? null) ? $cachedPayload['validated_state'] : [];
        $validatedState = $this->hydrateTableQueryState($rawState);

        /** @var array<string, mixed> $patch */
        $patch = is_array($cachedPayload['patch'] ?? null) ? $cachedPayload['patch'] : [];
        /** @var list<array{type: string, key: string, label: string, value_label: string}> $chips */
        $chips = is_array($cachedPayload['applied_chips'] ?? null) ? array_values($cachedPayload['applied_chips']) : [];
        /** @var list<string> $ambiguities */
        $ambiguities = is_array($cachedPayload['ambiguities'] ?? null) ? array_values(array_map('strval', $cachedPayload['ambiguities'])) : [];
        /** @var list<string> $droppedFields */
        $droppedFields = is_array($cachedPayload['dropped_fields'] ?? null) ? array_values(array_map('strval', $cachedPayload['dropped_fields'])) : [];

        $rowDrillDownRule = null;

        if (is_array($cachedPayload['row_drill_down_rule'] ?? null)) {
            $ruleData = $cachedPayload['row_drill_down_rule'];
            $rawRuleState = is_array($ruleData['validated_query_state'] ?? null) ? $ruleData['validated_query_state'] : [];
            $ruleState = $this->hydrateTableQueryState($rawRuleState);
            $rowDrillDownRule = AiRowDrillDownRule::fromCachedArray($ruleData, $ruleState);
        }

        $rawChartProposal = $cachedPayload['chart_proposal'] ?? null;
        $chartProposal = is_array($rawChartProposal) ? AiChartProposal::fromArray($rawChartProposal) : null;

        return new AiQueryProposal(
            proposalId: (string) Str::ulid(),
            validatedState: $validatedState,
            patch: $patch,
            appliedChips: $chips,
            explanation: is_string($cachedPayload['explanation'] ?? null) ? $cachedPayload['explanation'] : '',
            confidence: is_numeric($cachedPayload['confidence'] ?? null) ? (float) $cachedPayload['confidence'] : 1.0,
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
            cached: true,
            schemaHash: is_string($cachedPayload['schema_hash'] ?? null) ? $cachedPayload['schema_hash'] : $schemaHash,
            usage: null,
            rowDrillDownRule: $rowDrillDownRule,
            chartProposal: $chartProposal,
        );
    }

    /**
     * @param  array<string, mixed>  $rawState
     */
    private function hydrateTableQueryState(array $rawState): TableQueryState
    {
        $sorts = [];

        foreach (is_array($rawState['sort'] ?? null) ? $rawState['sort'] : [] as $clause) {
            if (is_array($clause) && is_string($clause['column'] ?? null)) {
                $sorts[] = new SortClause(
                    column: $clause['column'],
                    direction: strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc',
                );
            }
        }

        return new TableQueryState(
            page: is_int($rawState['page'] ?? null) ? $rawState['page'] : 1,
            cursor: is_string($rawState['cursor'] ?? null) ? $rawState['cursor'] : null,
            perPage: is_int($rawState['per_page'] ?? null) ? $rawState['per_page'] : 10,
            sort: $sorts,
            search: is_string($rawState['search'] ?? null) ? $rawState['search'] : '',
            filters: is_array($rawState['filters'] ?? null) ? $rawState['filters'] : [],
            tab: is_string($rawState['tab'] ?? null) ? $rawState['tab'] : null,
            filterPresets: is_array($rawState['filter_presets'] ?? null) ? array_values(array_map('strval', $rawState['filter_presets'])) : [],
            groupBy: is_string($rawState['group_by'] ?? null) ? $rawState['group_by'] : null,
            view: is_string($rawState['view'] ?? null) ? $rawState['view'] : null,
            mode: is_string($rawState['mode'] ?? null) ? $rawState['mode'] : 'table',
            now: is_string($rawState['now'] ?? null) ? $rawState['now'] : '',
            timezone: is_string($rawState['timezone'] ?? null) ? $rawState['timezone'] : 'UTC',
            dateStart: is_string($rawState['date_start'] ?? null) ? $rawState['date_start'] : null,
            dateEnd: is_string($rawState['date_end'] ?? null) ? $rawState['date_end'] : null,
            datePeriod: is_string($rawState['date_period'] ?? null) ? $rawState['date_period'] : null,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveRowDrillDown(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiRowDrillDownRule $rule,
        Request $request,
    ): AiRowDrillDownProposal {
        $resolver = $this->rowDrillDownResolver ?? Container::getInstance()->make(AiRowDrillDownResolver::class);

        return $resolver->resolve($table, $config, $aiConfig, $schema, $rule, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'query'|'summarize'|'import_assist'|'row_drill_down'|'approval_triage'|'diagnostics'|string  $capability
     * @param  list<string>  $droppedFields
     * @param  'ok'|'empty'|'error'|'rate_limited'|'budget_exceeded'  $status
     */
    private function dispatchEvent(
        AbstractTable $table,
        string $capability,
        string $driver,
        string $actorId,
        string $promptHash,
        bool $cacheHit,
        int $startHrTime,
        array $droppedFields,
        ?AiTokenUsage $usage,
        string $status,
        Request $request,
        ?string $promptTemplateId = null,
    ): void {
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();

        if ($configRepo === null || ! $container->bound('events')) {
            return;
        }

        if ($configRepo->get('tabula.observability.events', true) !== true) {
            return;
        }

        $durationMs = round((hrtime(true) - $startHrTime) / 1_000_000, 3);

        $container->make('events')->dispatch(new TableAiQueryExecuted(
            tableClass: $table::class,
            tableName: $table->name(),
            capability: $capability,
            driver: $driver,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: $cacheHit,
            durationMs: $durationMs,
            droppedFields: $droppedFields,
            usage: $usage,
            status: $status,
            user: $request->user(),
            promptTemplateId: $promptTemplateId,
        ));
    }

    private function guardNotEmbedRequest(Request $request): void
    {
        if ($request->attributes->get('tabula.embed') === true) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $routeName = $request->route()?->getName();

        if (is_string($routeName) && ($routeName === 'embed' || str_ends_with($routeName, '.embed'))) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }
    }

    private function sanitizeText(string $text, int $maxLength): string
    {
        return mb_substr(trim($this->stripControlBytes($text)), 0, $maxLength);
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    /**
     * @param  array<string, mixed>  $activeStateSummary
     * @return array{0: AiApprovalTriageRequest|AiSummaryRequest, 1: Closure(): AiApprovalTriageDriverResponse}
     */
    private function prepareApprovalTriageDriverCall(
        TableAiDriver $driver,
        string $tableName,
        ?string $prompt,
        AiTableSchema $schema,
        ResolvedApprovalTriageContext $context,
        array $activeStateSummary,
        AiApprovalTriageSnapshot $snapshot,
        int $maxOutputTokens,
    ): array {
        if ($driver instanceof TableAiApprovalTriageDriver) {
            $request = new AiApprovalTriageRequest(
                tableName: $tableName,
                chainKey: $context->chainKey,
                prompt: $prompt,
                schema: $schema,
                stageDescriptors: $context->stages,
                approvalFilterKey: $context->approvalFilterKey,
                pendingMyApprovalTabKey: $context->pendingMyApprovalTabKey,
                activeStateSummary: $activeStateSummary,
                snapshot: $snapshot,
                maxOutputTokens: $maxOutputTokens,
            );

            return [
                $request,
                static fn (): AiApprovalTriageDriverResponse => $driver->triageApprovals($request),
            ];
        }

        // 100% BC fallback for third-party drivers implementing only TableAiDriver (zero raw PII rows).
        $fallbackSnapshot = new AiAggregateSnapshot(
            totalRows: $snapshot->totalPendingVisible,
            totalIsEstimate: false,
            totalCapped: $snapshot->isTruncated,
            summaries: [
                'approval_queue' => [
                    'pending_my_approval' => $snapshot->pendingMyApproval,
                    'overdue_sla_count' => $snapshot->overdueSlaCount,
                    'due_soon_sla_count' => $snapshot->dueSoonSlaCount,
                    'max_overdue_hours' => $snapshot->maxOverdueHours,
                    'oldest_pending_hours' => $snapshot->oldestPendingHours,
                    'blocked_by_maker_checker_count' => $snapshot->blockedByMakerCheckerCount,
                    'already_voted_by_actor_count' => $snapshot->alreadyVotedByActorCount,
                    'delegated_actionable_count' => $snapshot->delegatedActionableCount,
                    'quorum_in_progress_count' => $snapshot->quorumInProgressCount,
                    'other_stage_pending_count' => $snapshot->otherStagePendingCount,
                    'amount_totals_by_currency' => $snapshot->amountTotalsByCurrency,
                    'prompt_threshold_bucket' => $snapshot->promptThresholdBucket,
                ],
            ],
            groups: array_map(
                static fn (array $stage): array => [
                    'key' => $stage['stage_key'],
                    'label' => $stage['stage_label'],
                    'count' => $stage['actionable_count'],
                    'metrics' => $stage,
                ],
                $snapshot->stageBreakdown,
            ),
            charts: [],
            tabCounts: [
                'pending_my_approval' => $snapshot->pendingMyApproval,
                'overdue_sla' => $snapshot->overdueSlaCount,
            ],
        );

        $summaryRequest = new AiSummaryRequest(
            tableName: $tableName,
            prompt: $prompt ?? 'Summarize pending approvals waiting on the acting user, SLA risks, and exclusions.',
            schema: $schema,
            activeState: $activeStateSummary,
            aggregates: $fallbackSnapshot,
            sampleRows: [],
            maxOutputTokens: $maxOutputTokens,
        );

        return [
            $summaryRequest,
            static function () use ($driver, $summaryRequest): AiApprovalTriageDriverResponse {
                $summaryResponse = $driver->summarizeAggregates($summaryRequest);
                $mappedCallouts = [];

                foreach ($summaryResponse->anomalies as $idx => $anomaly) {
                    if (! is_array($anomaly)) {
                        continue;
                    }

                    $haystack = strtolower((string) (($anomaly['title'] ?? '').' '.($anomaly['detail'] ?? '')));
                    $category = match (true) {
                        str_contains($haystack, 'overdue') || str_contains($haystack, 'sla') => 'sla_breach',
                        str_contains($haystack, 'maker') || str_contains($haystack, 'four-eyes') || str_contains($haystack, 'self') => 'maker_checker_blocked',
                        str_contains($haystack, 'quorum') || str_contains($haystack, 'voted') => 'quorum_waiting',
                        str_contains($haystack, 'delegat') => 'delegated',
                        str_contains($haystack, 'high') || str_contains($haystack, 'amount') || str_contains($haystack, '$') => 'high_value',
                        default => 'stage_bottleneck',
                    };

                    $mappedCallouts[] = [
                        'id' => "fallback_{$idx}",
                        'category' => $category,
                        'severity' => $anomaly['severity'] ?? 'info',
                        'title' => $anomaly['title'] ?? '',
                        'detail' => $anomaly['detail'] ?? '',
                        'metric' => $anomaly['metric'] ?? null,
                        'filter_chip_id' => null,
                    ];
                }

                return new AiApprovalTriageDriverResponse(
                    headline: $summaryResponse->headline,
                    bullets: $summaryResponse->bullets,
                    priorityCallouts: $mappedCallouts,
                    filterChips: [],
                    usage: $summaryResponse->usage,
                    model: $summaryResponse->model,
                );
            },
        ];
    }

    /**
     * Build a non-PII active state summary for AI driver egress (redacts raw search terms).
     *
     * @return array<string, mixed>
     */
    private function buildSafeActiveStateSummary(TableQueryState $state, AiTableSchema $schema): array
    {
        $allowedFilterKeys = [];

        foreach ($schema->filters as $filter) {
            if (is_string($filter['key'] ?? null)) {
                $allowedFilterKeys[$filter['key']] = true;
            }
        }

        $safeFilters = [];

        foreach ($state->filters as $fKey => $fVal) {
            if (isset($allowedFilterKeys[(string) $fKey])) {
                $safeFilters[(string) $fKey] = $fVal;
            }
        }

        return [
            'filters' => $safeFilters,
            'tab' => $state->tab,
            'filter_presets' => $state->filterPresets,
            'sort' => array_map(
                static fn (SortClause $clause): array => $clause->toArray(),
                $state->sort,
            ),
            'group_by' => $state->groupBy,
            'view' => $state->view,
            'mode' => $state->mode,
            'date_start' => $state->dateStart,
            'date_end' => $state->dateEnd,
            'date_period' => $state->datePeriod,
            'timezone' => $state->timezone,
            'has_active_search' => trim($state->search) !== '',
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $state
     */
    private function buildApprovalTriageCacheKey(
        AbstractTable $table,
        string $driverName,
        string $actorId,
        string $schemaHash,
        ?string $tenantScope,
        ResolvedApprovalTriageContext $context,
        ?string $prompt,
        array $state,
        AiApprovalTriageSnapshot $snapshot,
        string $locale,
        string $timezone,
    ): string {
        $stateForHash = $state;
        unset($stateForHash['now']);

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'approval_triage',
            'driver' => $driverName,
            'actor_id' => $actorId,
            'actor_schema_hash' => $schemaHash,
            'tenant' => $tenantScope ?? '__global__',
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'chain_key' => $context->chainKey,
            'handoff_mode' => $context->handoffMode,
            'prompt' => $prompt,
            'context_state_hash' => hash('sha256', json_encode($stateForHash, JSON_THROW_ON_ERROR)),
            'triage_snapshot_hash' => $snapshot->snapshotHash(),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedApprovalTriage(
        array $cachedPayload,
        AbstractTable $table,
        AiConfig $aiConfig,
        ResolvedApprovalTriageContext $context,
        AiApprovalTriageSnapshot $snapshot,
        AiApprovalTriageValidator $validator,
        string $actorId,
        ?string $tenantScope,
    ): AiApprovalTriageResult {
        $rawHandoff = is_array($cachedPayload['handoff'] ?? null) ? $cachedPayload['handoff'] : null;
        /** @var array{mode: 'feat14_confirm_modal'|'feat03_filter_and_select', action_key: string, action_label: string, scope: 'bulk', cta_label: string, eligible_count_estimate: int, allows_partial_failures: bool, maker_checker_enforced: bool, target_query: array<string, mixed>, triage_handoff_token: string|null}|null $typedHandoff */
        $typedHandoff = $rawHandoff !== null
            && is_string($rawHandoff['action_key'] ?? null)
            && is_string($rawHandoff['action_label'] ?? null)
            && is_string($rawHandoff['cta_label'] ?? null)
            && is_array($rawHandoff['target_query'] ?? null)
            ? [
                'mode' => ($rawHandoff['mode'] ?? null) === 'feat14_confirm_modal' ? 'feat14_confirm_modal' : 'feat03_filter_and_select',
                'action_key' => $rawHandoff['action_key'],
                'action_label' => $rawHandoff['action_label'],
                'scope' => 'bulk',
                'cta_label' => $rawHandoff['cta_label'],
                'eligible_count_estimate' => (int) ($rawHandoff['eligible_count_estimate'] ?? $snapshot->pendingMyApproval),
                'allows_partial_failures' => (bool) ($rawHandoff['allows_partial_failures'] ?? false),
                'maker_checker_enforced' => (bool) ($rawHandoff['maker_checker_enforced'] ?? $context->hasMakerChecker),
                'target_query' => $rawHandoff['target_query'],
                'triage_handoff_token' => null,
            ]
            : null;

        $refreshedHandoff = $validator->refreshHandoffToken(
            table: $table,
            aiConfig: $aiConfig,
            context: $context,
            snapshot: $snapshot,
            existingHandoff: $typedHandoff,
            actorId: $actorId,
            tenantScope: $tenantScope,
        );

        /** @var list<string> $bullets */
        $bullets = is_array($cachedPayload['bullets'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['bullets']))
            : [];
        /** @var list<array{id: string, category: string, severity: 'critical'|'warning'|'info', title: string, detail: string, metric: string|null, filter_chip_id: string|null}> $callouts */
        $callouts = is_array($cachedPayload['priority_callouts'] ?? null)
            ? array_values(array_filter($cachedPayload['priority_callouts'], 'is_array'))
            : [];
        /** @var list<array{id: string, label: string, description: string, tone: 'danger'|'warning'|'info'|'neutral', estimated_count: int|null, merge_mode: 'merge'|'replace', patch: array<string, mixed>, applied_chips: list<array{type: string, key: string, label: string, value_label: string}>}> $chips */
        $chips = is_array($cachedPayload['filter_chips'] ?? null)
            ? array_values(array_filter($cachedPayload['filter_chips'], 'is_array'))
            : [];
        /** @var list<string> $droppedFields */
        $droppedFields = is_array($cachedPayload['dropped_fields'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['dropped_fields']))
            : [];

        return new AiApprovalTriageResult(
            chainKey: is_string($cachedPayload['chain_key'] ?? null) ? $cachedPayload['chain_key'] : $context->chainKey,
            headline: is_string($cachedPayload['headline'] ?? null) ? $cachedPayload['headline'] : '',
            bullets: $bullets,
            priorityCallouts: $callouts,
            filterChips: $chips,
            handoff: $refreshedHandoff,
            metrics: $snapshot,
            droppedFields: $droppedFields,
            cached: true,
            generatedAt: is_string($cachedPayload['generated_at'] ?? null)
                ? $cachedPayload['generated_at']
                : CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: null,
        );
    }

    private function resolveApprovalBridge(): AiApprovalBridge
    {
        if ($this->approvalBridge !== null) {
            return $this->approvalBridge;
        }

        $container = Container::getInstance();

        return $container->bound(AiApprovalBridge::class)
            ? $container->make(AiApprovalBridge::class)
            : new AiApprovalBridge;
    }

    private function resolvePromptThresholdParser(): AiApprovalPromptThresholdParser
    {
        if ($this->promptThresholdParser !== null) {
            return $this->promptThresholdParser;
        }

        $container = Container::getInstance();

        return $container->bound(AiApprovalPromptThresholdParser::class)
            ? $container->make(AiApprovalPromptThresholdParser::class)
            : new AiApprovalPromptThresholdParser;
    }

    private function resolveTriageAggregator(): AiApprovalTriageAggregator
    {
        if ($this->triageAggregator !== null) {
            return $this->triageAggregator;
        }

        $container = Container::getInstance();

        return $container->bound(AiApprovalTriageAggregator::class)
            ? $container->make(AiApprovalTriageAggregator::class)
            : new AiApprovalTriageAggregator($this->engine, $this->preferenceManager);
    }

    private function resolveTriageValidator(): AiApprovalTriageValidator
    {
        if ($this->triageValidator !== null) {
            return $this->triageValidator;
        }

        $container = Container::getInstance();

        return $container->bound(AiApprovalTriageValidator::class)
            ? $container->make(AiApprovalTriageValidator::class)
            : new AiApprovalTriageValidator($this->proposalValidator, $this->resolveTriageTokenCodec());
    }

    private function resolveTriageTokenCodec(): AiTriageHandoffTokenCodec
    {
        if ($this->triageTokenCodec !== null) {
            return $this->triageTokenCodec;
        }

        $container = Container::getInstance();

        return $container->bound(AiTriageHandoffTokenCodec::class)
            ? $container->make(AiTriageHandoffTokenCodec::class)
            : new AiTriageHandoffTokenCodec;
    }
}
