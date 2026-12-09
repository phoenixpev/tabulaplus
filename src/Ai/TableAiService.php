<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\SelectionConfig;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiActionProposal;
use Tabula\Ai\DTO\AiActionRequest;
use Tabula\Ai\DTO\AiBatchEditRequest;
use Tabula\Ai\DTO\AiBatchEditStagingResult;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiFormattingProposal;
use Tabula\Ai\DTO\AiFormattingRequest;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiFormulaProposal;
use Tabula\Ai\DTO\AiFormulaRequest;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Formulas\AiFormulaPreviewEvaluator;
use Tabula\Ai\Formulas\AiFormulaProposalValidator;
use Tabula\Columns\Column;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\Contracts\ConditionalFormattingAiDriver;
use Tabula\Contracts\TableAiActionDriver;
use Tabula\Contracts\TableAiBatchEditDriver;
use Tabula\Contracts\TableAiDriver;
use Tabula\Contracts\TableAiFormulaDriver;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportPreviewService;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchQueryApplier;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Sorting\SortClause;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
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
        private readonly ?AiRowPinResolver $rowPinResolver = null,
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
        private readonly ?AiCompareRowsResolver $compareRowsResolver = null,
        private readonly ?AiActionCatalogBuilder $actionCatalogBuilder = null,
        private readonly ?AiActionProposalValidator $actionProposalValidator = null,
        private readonly ?AiActionTokenCodec $actionTokenCodec = null,
        private readonly ?AiActionResolver $actionResolver = null,
        private readonly ?AiBatchEditStager $batchEditStager = null,
        private readonly ?RowKeyEncoderManager $rowKeyEncoders = null,
        private readonly ?AiFormattingSchemaBuilder $formattingSchemaBuilder = null,
        private readonly ?AiFormattingProposalValidator $formattingProposalValidator = null,
        private readonly ?AiFormattingRuleSanitizer $formattingRuleSanitizer = null,
        private readonly ?AiFormulaBridge $formulaBridge = null,
        private readonly ?AiFormulaProposalValidator $formulaValidator = null,
        private readonly ?AiFormulaPreviewEvaluator $formulaPreviewEvaluator = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<string, mixed>  $rawUiState
     * @param  array{top?: list<string>, bottom?: list<string>}  $clientPinnedRows
     */
    public function query(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawCurrentState = [],
        ?string $mergeMode = null,
        array $rawUiState = [],
        array $clientPinnedRows = ['top' => [], 'bottom' => []],
    ): AiQueryProposal {
        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $effectiveMergeMode = $mergeMode !== null ? strtolower(trim($mergeMode)) : $aiConfig->getMergeMode();

        if (! in_array($effectiveMergeMode, ['merge', 'replace'], true)) {
            $effectiveMergeMode = $aiConfig->getMergeMode();
        }

        $normalizedPinnedRows = [
            'top' => array_values(array_filter(
                array_map('strval', is_array($clientPinnedRows['top'] ?? null) ? $clientPinnedRows['top'] : []),
                static fn (string $k): bool => $k !== '',
            )),
            'bottom' => array_values(array_filter(
                array_map('strval', is_array($clientPinnedRows['bottom'] ?? null) ? $clientPinnedRows['bottom'] : []),
                static fn (string $k): bool => $k !== '',
            )),
        ];

        $canQuery = $aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
        $canPinRows = $config->allowsRowPinning()
            && $aiConfig->allowsPinRows()
            && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);
        $canCompareRows = $aiConfig->allowsCompareRows() && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request);
        $compareSettings = $canCompareRows
            ? $this->resolveCompareSettingsResolver()->resolve($table, $config, $request)
            : null;

        if ($compareSettings === null) {
            $canCompareRows = false;
        }

        $initialCapability = $canQuery
            ? 'query'
            : (($canCompareRows && ! $canPinRows) ? 'compare_rows' : ($canPinRows ? 'pin_rows' : 'query'));

        $schema = $this->sanitizer->buildSchema(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            request: $request,
            queryEnabled: $canQuery,
            compareSettings: $compareSettings,
        );
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $currentUiState = $this->normalizeUiState($schema, $rawUiState);
        $driverName = $this->aiManager->resolveDriverName($config);
        $cacheTtl = $aiConfig->getCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildQueryCacheKey(
                table: $table,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                mergeMode: $effectiveMergeMode,
                currentState: $currentState,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
                currentUiState: $currentUiState,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $proposal = $this->hydrateCachedProposal($cachedPayload, $schema->schemaHash, $config, $table, $request);

                if ($proposal !== null) {
                    return $this->finalizeQueryProposal(
                        table: $table,
                        config: $config,
                        aiConfig: $aiConfig,
                        pinRowsEnabled: $schema->pinRowsEnabled,
                        proposal: $proposal,
                        request: $request,
                        canQuery: $canQuery,
                        canCompareRows: $canCompareRows,
                        compareSettings: $compareSettings,
                        initialCapability: $initialCapability,
                        driverName: $driverName,
                        modelName: $this->resolveDriverModel($driverName),
                        actorId: $actorId,
                        promptHash: $promptHash,
                        normalizedPinnedRows: $normalizedPinnedRows,
                        cacheHit: true,
                        usage: null,
                        startHrTime: $start,
                    );
                }
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, $initialCapability, $actorId, $promptHash, $start, $request);
        $this->enforceDailyLimit($table, $aiConfig, $initialCapability, $driverName, $actorId, $promptHash, $start, $request);

        $aiRequest = new AiQueryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            currentState: $currentState,
            mergeMode: $effectiveMergeMode,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            currentUiState: $currentUiState,
            pinnedTopCount: count($normalizedPinnedRows['top']),
            pinnedBottomCount: count($normalizedPinnedRows['bottom']),
        );

        try {
            $driverResponse = $driver->translateQuery($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, $initialCapability, $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, $initialCapability, $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, $initialCapability, $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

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
                compareSettings: $compareSettings,
                currentUiState: $currentUiState,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, $initialCapability, $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $proposal->toCacheArray(), now()->addSeconds($cacheTtl));
        }

        $resolvedModel = $driverResponse->model ?? $this->resolveDriverModel($driverName);

        return $this->finalizeQueryProposal(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            pinRowsEnabled: $schema->pinRowsEnabled,
            proposal: $proposal,
            request: $request,
            canQuery: $canQuery,
            canCompareRows: $canCompareRows,
            compareSettings: $compareSettings,
            initialCapability: $initialCapability,
            driverName: $driverName,
            modelName: $resolvedModel,
            actorId: $actorId,
            promptHash: $promptHash,
            normalizedPinnedRows: $normalizedPinnedRows,
            cacheHit: false,
            usage: $proposal->usage,
            startHrTime: $start,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array{top: list<string>, bottom: list<string>}  $normalizedPinnedRows
     */
    private function finalizeQueryProposal(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        bool $pinRowsEnabled,
        AiQueryProposal $proposal,
        Request $request,
        bool $canQuery,
        bool $canCompareRows,
        ?AiCompareRowsSettings $compareSettings,
        string $initialCapability,
        string $driverName,
        ?string $modelName,
        string $actorId,
        string $promptHash,
        array $normalizedPinnedRows,
        bool $cacheHit,
        ?AiTokenUsage $usage,
        int $startHrTime,
    ): AiQueryProposal {
        $capability = $this->resolveQueryCapability($proposal, $canQuery, $initialCapability);

        if ($proposal->compareRowsRule !== null && $canCompareRows && $compareSettings !== null) {
            $proposal = $this->resolveCompareRowsLive(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                compareSettings: $compareSettings,
                proposal: $proposal,
                request: $request,
                auditCapability: $capability,
                driverName: $driverName,
                modelName: $modelName,
                actorId: $actorId,
                promptHash: $promptHash,
                cacheHit: $cacheHit,
                startHrTime: $startHrTime,
            );
        }

        if ($proposal->rowPinRule !== null && $pinRowsEnabled) {
            $resolvedPinning = $this->resolveRowPinResolver()->resolve(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                rule: $proposal->rowPinRule,
                request: $request,
                clientPinnedRows: $normalizedPinnedRows,
            );
            $proposal = $proposal->withRowPinning($resolvedPinning);
        }

        $this->dispatchEvent(
            table: $table,
            capability: $capability,
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: $cacheHit,
            startHrTime: $startHrTime,
            droppedFields: $proposal->droppedFields,
            usage: $usage,
            status: 'ok',
            request: $request,
        );

        return $proposal;
    }

    private function resolveQueryCapability(
        AiQueryProposal $proposal,
        bool $canQuery,
        string $initialCapability,
    ): string {
        if ($proposal->patch === [] && $proposal->uiPatch === [] && $proposal->compareRowsRule !== null && $proposal->rowPinRule === null) {
            return 'compare_rows';
        }

        if ($proposal->patch === [] && $proposal->uiPatch === [] && $proposal->rowPinRule !== null && $proposal->compareRowsRule === null) {
            return 'pin_rows';
        }

        if (! $canQuery && $proposal->compareRowsRule !== null) {
            return 'compare_rows';
        }

        if (! $canQuery && $proposal->rowPinRule !== null) {
            return 'pin_rows';
        }

        return $initialCapability;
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
    ): array {
        $start = hrtime(true);
        $prompt = ($rawPrompt !== null && trim($this->stripControlBytes($rawPrompt)) !== '')
            ? $this->sanitizePrompt($rawPrompt, $aiConfig, required: false)
            : null;
        $promptHash = hash('sha256', $prompt ?? '');
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        // Fail fast before running aggregate SQL queries when no AI driver is configured.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'summarize', $actorId, $promptHash, $start, $request);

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

        $cacheTtl = $aiConfig->getSummaryCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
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
                );

                return $cached;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'summarize', $driverName, $actorId, $promptHash, $start, $request);

        $summaryRequest = new AiSummaryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            activeState: $state->toArray(),
            aggregates: $snapshot,
            sampleRows: $sampleRows,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->summarizeAggregates($summaryRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException|AiProposalException $e) {
            $this->dispatchEvent($table, 'summarize', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'summarize', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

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
            usage: $driverResponse->usage,
            status: 'ok',
            request: $request,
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

        try {
            $driverResponse = $driver->suggestImportMapping($importRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException|AiProposalException $e) {
            $this->dispatchEvent($table, 'import_assist', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'import_assist', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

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
            usage: $driverResponse->usage,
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
     * Propose a single allowlisted row or bulk action, resolve full affected items read-only, and mint a confirmation token.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<string, mixed>|null  $rawSelection
     */
    public function proposeAction(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawCurrentState = [],
        ?string $contextRowKey = null,
        ?array $rawSelection = null,
        int $page = 1,
        ?int $perPage = null,
    ): AiActionProposal {
        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);

        $catalogBuilder = $this->resolveActionCatalogBuilder();
        $catalog = $catalogBuilder->build($table, $config, $aiConfig, $request);

        if ($catalog->isEmpty()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $encoders = $this->resolveRowKeyEncoders();
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $tableScope = $encoders->tableScope($table);
        $routeScope = $encoders->routeScope($table);
        $actorScope = $encoders->actorScope($request);

        $contextRowId = null;

        if ($contextRowKey !== null && trim($contextRowKey) !== '') {
            try {
                $contextRowId = $encoder->decode(trim($contextRowKey), $tableScope, $routeScope, $actorScope);
            } catch (InvalidRowKeyException) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }

        $selectAllMatching = (bool) ($rawSelection['select_all_matching'] ?? false);
        $baseIds = [];
        $baseExcludedIds = [];
        $selectionCohort = is_array($rawSelection['cohort'] ?? null) ? $rawSelection['cohort'] : null;

        if (is_array($rawSelection['keys'] ?? null) && ! $selectAllMatching) {
            foreach ($rawSelection['keys'] as $keyToken) {
                if (! is_string($keyToken) || $keyToken === '') {
                    continue;
                }

                try {
                    $baseIds[] = $encoder->decode($keyToken, $tableScope, $routeScope, $actorScope);
                } catch (InvalidRowKeyException) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }
            }

            $baseIds = array_values(array_unique($baseIds, SORT_REGULAR));
        }

        if (is_array($rawSelection['excluded_keys'] ?? null) && $selectAllMatching) {
            foreach ($rawSelection['excluded_keys'] as $exToken) {
                if (! is_string($exToken) || $exToken === '') {
                    continue;
                }

                try {
                    $baseExcludedIds[] = $encoder->decode($exToken, $tableScope, $routeScope, $actorScope);
                } catch (InvalidRowKeyException) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }
            }

            $baseExcludedIds = array_values(array_unique($baseExcludedIds, SORT_REGULAR));
        }

        $hasSelection = $selectAllMatching || $baseIds !== [];
        $activeSelectionCount = $selectAllMatching ? ($rawSelection !== null && is_int($rawSelection['count'] ?? null) ? max(1, (int) $rawSelection['count']) : 1) : count($baseIds);

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $driverName = $this->aiManager->resolveDriverName($config);

        $driver = $this->resolveNonNullDriver($driverName, $table, 'action_propose', $actorId, $promptHash, $start, $request);

        if (! $driver instanceof TableAiActionDriver) {
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                $driverName,
                'action_propose',
                $this->resolveDriverModel($driverName),
            );
        }

        $this->enforceDailyLimit($table, $aiConfig, 'action_propose', $driverName, $actorId, $promptHash, $start, $request);

        $aiRequest = new AiActionRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            catalog: $catalog,
            currentState: $currentState,
            hasActiveSelection: $hasSelection,
            activeSelectionCount: $activeSelectionCount,
            hasContextRow: $contextRowId !== null,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->proposeAction($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty'
                ? 'empty'
                : ($e->errorCode === 'ai_action_not_allowed' ? 'rejected' : 'error');
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        $validator = $this->resolveActionProposalValidator($catalogBuilder);

        try {
            $validated = $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                catalog: $catalog,
                response: $driverResponse,
                currentState: $currentState,
                hasSelection: $hasSelection,
                contextRowId: $contextRowId,
                request: $request,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty'
                ? 'empty'
                : ($e->errorCode === 'ai_action_not_allowed' ? 'rejected' : 'error');
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        $sanitizedCohort = null;
        $effectiveBaseIds = [];
        $effectiveBaseExcludedIds = [];

        if ($validated['target_mode'] === 'current_selection') {
            $effectiveBaseIds = $baseIds;
            $effectiveBaseExcludedIds = $baseExcludedIds;

            if ($selectionCohort !== null) {
                $sanitizedCohort = $this->sanitizeCohortForAction($selectionCohort, $config->getSelectionConfig(), $validated['action']);
            }
        }

        $defaultPerPage = ContainerConfig::int('tabula.ai.actions.default_per_page', 25, min: 1);
        $maxPerPage = ContainerConfig::int('tabula.ai.actions.max_per_page', 100, min: 1);
        $effectivePerPage = max(1, min($maxPerPage, $perPage ?? $defaultPerPage));
        $effectivePage = max(1, $page);

        $resolver = $this->resolveActionResolver($catalogBuilder, $validator);

        $proposal = $resolver->resolveProposal(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            validated: $validated,
            baseIds: $effectiveBaseIds,
            baseExcludedIds: $effectiveBaseExcludedIds,
            cohort: $sanitizedCohort,
            contextRowId: $contextRowId,
            promptHash: $promptHash,
            page: $effectivePage,
            perPage: $effectivePerPage,
            request: $request,
            usage: $driverResponse->usage,
        );

        $this->dispatchEvent(
            table: $table,
            capability: 'action_propose',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $proposal->droppedFields,
            usage: $proposal->usage,
            status: 'ok',
            request: $request,
        );

        return $proposal;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>  $rawExistingRules
     */
    public function proposeFormattingRules(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawExistingRules = [],
        ?string $mergeMode = null,
    ): AiFormattingProposal {
        $bridge = new ConditionalFormattingBridge;
        $ruleSanitizer = $bridge->resolveRuleSanitizer($this->formattingRuleSanitizer);

        if (! $bridge->isFeaturePresent()
            || ! $bridge->allowsConditionalFormatting($config)
            || ! $aiConfig->allowsConditionalFormatting()
            || $this->formattingSchemaBuilder === null
            || $this->formattingProposalValidator === null
            || $ruleSanitizer === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $effectiveMergeMode = $mergeMode !== null ? strtolower(trim($mergeMode)) : $aiConfig->getFormattingMergeMode();

        if (! in_array($effectiveMergeMode, ['merge', 'replace'], true)) {
            throw ValidationException::withMessages([
                'merge_mode' => ['The selected merge mode is invalid.'],
            ]);
        }

        if (count($rawExistingRules) > 50 || AiFormattingProposalValidator::hasPrototypePollutionKeys($rawExistingRules)) {
            throw ValidationException::withMessages([
                'existing_rules' => ['The existing_rules payload is invalid or contains disallowed keys.'],
            ]);
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $existingRules = $ruleSanitizer->sanitizeForRead($rawExistingRules, $config, $visibleColumns, $builder);
        $schema = $this->formattingSchemaBuilder->build($table, $config, $aiConfig, $request);
        $driverName = $this->aiManager->resolveDriverName($config);

        if ($schema->fields === []) {
            $emptyMessage = trans('tabula::tabula.ai.formatting.no_formattable_fields');
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, [], null, 'empty', $request);

            throw AiProposalException::emptyProposal(
                ambiguities: [$emptyMessage],
                droppedFields: [],
                provider: $driverName,
                model: $this->resolveDriverModel($driverName),
                message: $emptyMessage,
            );
        }

        if ($effectiveMergeMode === 'merge' && count($existingRules) >= $schema->maxRules) {
            throw ValidationException::withMessages([
                'existing_rules' => ["Maximum conditional formatting rule limit ({$schema->maxRules}) reached. Switch to replace mode or remove an existing rule."],
            ]);
        }

        $existingRulesForHash = $effectiveMergeMode === 'merge' ? $existingRules : [];
        $cacheTtl = $aiConfig->getCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildFormattingCacheKey(
                table: $table,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                mergeMode: $effectiveMergeMode,
                existingRules: $existingRulesForHash,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $hydrated = $this->hydrateCachedFormattingProposal(
                    cachedPayload: $cachedPayload,
                    schemaHash: $schema->schemaHash,
                    mergeMode: $effectiveMergeMode,
                    ruleSanitizer: $ruleSanitizer,
                    config: $config,
                    visibleColumns: $visibleColumns,
                    builder: $builder,
                );

                if ($hydrated !== null) {
                    $this->dispatchEvent(
                        table: $table,
                        capability: 'conditional_formatting',
                        driver: $driverName,
                        actorId: $actorId,
                        promptHash: $promptHash,
                        cacheHit: true,
                        startHrTime: $start,
                        droppedFields: $this->droppedRuleTokens($hydrated->droppedRules),
                        usage: null,
                        status: 'ok',
                        request: $request,
                    );

                    return $hydrated;
                }
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, 'conditional_formatting', $actorId, $promptHash, $start, $request);

        if (! $driver instanceof ConditionalFormattingAiDriver) {
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'conditional_formatting',
                model: $this->resolveDriverModel($driverName),
            );
        }

        $this->enforceDailyLimit($table, $aiConfig, 'conditional_formatting', $driverName, $actorId, $promptHash, $start, $request);

        $existingSummaries = [];

        if ($effectiveMergeMode === 'merge') {
            foreach ($existingRules as $rule) {
                $existingSummaries[] = [
                    'name' => is_string($rule['name'] ?? null) ? $rule['name'] : '',
                    'scope' => is_string($rule['scope'] ?? null) ? $rule['scope'] : 'cell',
                    'target_column' => is_string($rule['target_column'] ?? null) ? $rule['target_column'] : null,
                    'enabled' => (bool) ($rule['enabled'] ?? true),
                    'priority' => is_int($rule['priority'] ?? null) ? $rule['priority'] : 0,
                ];
            }
        }

        $remainingCapacity = max(1, $schema->maxRules - count($existingSummaries));
        $aiRequest = new AiFormattingRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            existingRules: $existingSummaries,
            mergeMode: $effectiveMergeMode,
            maxProposedRules: max(1, min(10, $remainingCapacity)),
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->proposeFormattingRules($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $proposal = $this->formattingProposalValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: $driverResponse,
                sanitizedExistingRules: $existingRules,
                mergeMode: $effectiveMergeMode,
                visibleColumns: $visibleColumns,
                builder: $builder,
                cached: false,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $proposal->toArray(), now()->addSeconds($cacheTtl));
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'conditional_formatting',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $this->droppedRuleTokens($proposal->droppedRules),
            usage: $proposal->usage,
            status: 'ok',
            request: $request,
        );

        return $proposal;
    }

    /**
     * Paginate, search, or zero-LLM refresh affected items for an active tb_ai_act_... proposal token.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $input
     * @param  list<string>|null  $excludedKeys
     * @return array<string, mixed>
     */
    public function listActionItems(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $token,
        int $page = 1,
        ?int $perPage = null,
        ?string $search = null,
        bool $refresh = false,
        ?array $input = null,
        ?array $excludedKeys = null,
        ?string $selectedRowKey = null,
    ): array {
        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $catalogBuilder = $this->resolveActionCatalogBuilder();
        $catalog = $catalogBuilder->build($table, $config, $aiConfig, $request);

        if ($catalog->isEmpty()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $defaultPerPage = ContainerConfig::int('tabula.ai.actions.default_per_page', 25, min: 1);
        $maxPerPage = ContainerConfig::int('tabula.ai.actions.max_per_page', 100, min: 1);
        $effectivePerPage = max(1, min($maxPerPage, $perPage ?? $defaultPerPage));
        $effectivePage = max(1, $page);
        $effectiveSearch = is_string($search) ? trim($this->stripControlBytes($search)) : '';

        $validator = $this->resolveActionProposalValidator($catalogBuilder);
        $resolver = $this->resolveActionResolver($catalogBuilder, $validator);

        return $resolver->listItems(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            catalogBuilder: $catalogBuilder,
            request: $request,
            token: $token,
            catalog: $catalog,
            page: $effectivePage,
            perPage: $effectivePerPage,
            search: $effectiveSearch,
            refresh: $refresh,
            rawInput: $input,
            excludedKeys: $excludedKeys,
            selectedRowKey: $selectedRowKey,
        );
    }

    /**
     * Stage schema-constrained batch cell edit drafts without persisting any database writes.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  list<string>  $selectedRowKeys
     */
    public function stageBatchEdits(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawCurrentState = [],
        array $selectedRowKeys = [],
    ): AiBatchEditStagingResult {
        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        // Fail fast before running DB queries when no driver or batch-edit capability is configured.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'batch_edits', $actorId, $promptHash, $start, $request);

        if (! $driver instanceof TableAiBatchEditDriver) {
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'batch_edits',
                model: $this->resolveDriverModel($driverName),
            );
        }

        $decodedSelectedIds = [];
        if ($selectedRowKeys !== []) {
            $encoders = $this->resolveRowKeyEncoders();
            $encoder = $encoders->encoder($config->getRowKeyEncoder());
            $tableScope = $encoders->tableScope($table);
            $routeScope = $encoders->routeScope($table);
            $actorScope = $encoders->actorScope($request);

            foreach ($selectedRowKeys as $rowKey) {
                try {
                    $decodedSelectedIds[] = $encoder->decode($rowKey, $tableScope, $routeScope, $actorScope);
                } catch (InvalidRowKeyException) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }
            }
        }

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $editableColumns = $this->sanitizer->buildEditableColumns($table, $config, $aiConfig, $request);

        if ($editableColumns === []) {
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, [], null, 'empty', $request);

            throw AiProposalException::noEditableColumns(
                provider: $driverName,
                model: $this->resolveDriverModel($driverName),
            );
        }

        $this->enforceDailyLimit($table, $aiConfig, 'batch_edits', $driverName, $actorId, $promptHash, $start, $request);

        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $effectiveMaxChanges = max(
            1,
            min(
                $config->getMaxChangesPerBatch(),
                $aiConfig->getMaxBatchEditChanges() ?? $config->getMaxChangesPerBatch(),
            ),
        );

        $aiRequest = new AiBatchEditRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            editableColumns: $editableColumns,
            currentState: $currentState,
            selectedRowCount: count($selectedRowKeys),
            maxChanges: $effectiveMaxChanges,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->proposeBatchEdits($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $this->resolveProposalErrorStatus($e);
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $result = $this->resolveBatchEditStager()->stage(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                editableColumns: $editableColumns,
                driverResponse: $driverResponse,
                rawCurrentState: $rawCurrentState,
                selectedRowKeys: $selectedRowKeys,
                decodedSelectedIds: $decodedSelectedIds,
                request: $request,
            );
        } catch (AiProposalException $e) {
            $status = $this->resolveProposalErrorStatus($e);
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'batch_edits',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $result->droppedFields,
            usage: $result->usage,
            status: $result->drafts === [] ? 'empty' : 'ok',
            request: $request,
        );

        return $result;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     * @param  array<string, mixed>|null  $rawExistingFormula
     */
    public function authorFormula(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawState = [],
        ?array $rawExistingFormula = null,
    ): AiFormulaProposal {
        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        $bridge = $this->resolveFormulaBridge();
        $bridgeConfig = $bridge->resolveConfig($table, $config, $request);

        if ($bridgeConfig === null || ! $aiConfig->allowsFormulaColumns()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! $bridgeConfig->authorizedToManage || ! PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $referenceContext = $bridge->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request);

        if ($referenceContext->allowedColumns === []) {
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiProposalException::noReferenceableColumns(
                provider: $driverName,
                model: $this->resolveDriverModel($driverName),
            );
        }

        $existingFormula = $this->sanitizeExistingFormula($rawExistingFormula);
        $schema = $this->sanitizer->buildFormulaSchema($table, $config, $aiConfig, $request);

        $cacheTtl = $aiConfig->getCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildFormulaCacheKey(
                table: $table,
                builder: $builder,
                driverName: $driverName,
                formulaSchemaHash: $schema->schemaHash,
                prompt: $prompt,
                existingFormula: $existingFormula,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        $validator = $this->resolveFormulaValidator();
        $previewEvaluator = $this->resolveFormulaPreviewEvaluator();

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $cachedDriverResponse = $this->hydrateCachedFormulaDriverResponse($cachedPayload);

                try {
                    // Fail closed if actor permissions/visibility changed since proposal was cached.
                    $validated = $validator->validate(
                        table: $table,
                        config: $config,
                        aiConfig: $aiConfig,
                        schema: $schema,
                        response: $cachedDriverResponse,
                        bridgeConfig: $bridgeConfig,
                        referenceContext: $referenceContext,
                        request: $request,
                    );
                } catch (AiProposalException $e) {
                    $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, true, $start, $e->droppedFields, null, 'error', $request);

                    throw $e->withContext(
                        provider: $e->provider ?? $driverName,
                        model: $e->model ?? $this->resolveDriverModel($driverName),
                    );
                }

                $previewRows = $previewEvaluator->evaluate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    proposal: $validated,
                    bridgeConfig: $bridgeConfig,
                    referenceContext: $referenceContext,
                    rawState: $rawState,
                    request: $request,
                );

                $this->dispatchEvent(
                    table: $table,
                    capability: 'formula_columns',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $validated->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                );

                return new AiFormulaProposal(
                    proposalId: (string) Str::ulid(),
                    label: $validated->label,
                    expression: $validated->expression,
                    format: $validated->format,
                    decimals: $validated->decimals,
                    currencyCode: $validated->currencyCode,
                    prefix: $validated->prefix,
                    suffix: $validated->suffix,
                    sqlSortable: $validated->sqlSortable,
                    sqlCompilable: $validated->sqlCompilable,
                    sqlNonCompilableReason: $validated->sqlNonCompilableReason,
                    referencedColumns: $validated->referencedColumns,
                    explanation: $validated->explanation,
                    confidence: $validated->confidence,
                    ambiguities: $validated->ambiguities,
                    warnings: $validated->warnings,
                    previewRows: $previewRows,
                    cached: true,
                    schemaHash: $schema->schemaHash,
                    usage: null,
                );
            }
        }

        $driver = $this->resolveNonNullFormulaDriver($driverName, $table, $actorId, $promptHash, $start, $request);
        $this->enforceDailyLimit($table, $aiConfig, 'formula_columns', $driverName, $actorId, $promptHash, $start, $request);

        $aiRequest = new AiFormulaRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            existingFormula: $existingFormula,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->authorFormula($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException|AiProposalException $e) {
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $start, $e instanceof AiProposalException ? $e->droppedFields : [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $validated = $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: $driverResponse,
                bridgeConfig: $bridgeConfig,
                referenceContext: $referenceContext,
                request: $request,
            );
        } catch (AiProposalException $e) {
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, [
                'label' => $validated->label,
                'expression' => $validated->expression,
                'format' => $validated->format,
                'decimals' => $validated->decimals,
                'currency_code' => $validated->currencyCode,
                'prefix' => $validated->prefix,
                'suffix' => $validated->suffix,
                'sql_sortable' => $driverResponse->sqlSortable,
                'explanation' => $validated->explanation,
                'confidence' => $validated->confidence,
                'ambiguities' => $validated->ambiguities,
            ], now()->addSeconds($cacheTtl));
        }

        $previewRows = $previewEvaluator->evaluate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            proposal: $validated,
            bridgeConfig: $bridgeConfig,
            referenceContext: $referenceContext,
            rawState: $rawState,
            request: $request,
        );

        $this->dispatchEvent(
            table: $table,
            capability: 'formula_columns',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $validated->droppedFields,
            usage: $validated->usage,
            status: 'ok',
            request: $request,
        );

        return new AiFormulaProposal(
            proposalId: (string) Str::ulid(),
            label: $validated->label,
            expression: $validated->expression,
            format: $validated->format,
            decimals: $validated->decimals,
            currencyCode: $validated->currencyCode,
            prefix: $validated->prefix,
            suffix: $validated->suffix,
            sqlSortable: $validated->sqlSortable,
            sqlCompilable: $validated->sqlCompilable,
            sqlNonCompilableReason: $validated->sqlNonCompilableReason,
            referencedColumns: $validated->referencedColumns,
            explanation: $validated->explanation,
            confidence: $validated->confidence,
            ambiguities: $validated->ambiguities,
            warnings: $validated->warnings,
            previewRows: $previewRows,
            cached: false,
            schemaHash: $schema->schemaHash,
            usage: $validated->usage,
        );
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
    ): TableAiDriver {
        try {
            $driver = $this->aiManager->driver($driverName);
        } catch (AiDriverUnavailableException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($driver instanceof NullAiDriver) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unconfigured($driverName);
        }

        return $driver;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveNonNullFormulaDriver(
        string $driverName,
        AbstractTable $table,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        Request $request,
    ): TableAiFormulaDriver {
        $driver = $this->resolveNonNullDriver($driverName, $table, 'formula_columns', $actorId, $promptHash, $startHrTime, $request);

        if (! $driver instanceof TableAiFormulaDriver) {
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'formula_columns',
                model: $this->resolveDriverModel($driverName),
            );
        }

        return $driver;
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
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'rate_limited', $request);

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

    private function resolveActionCatalogBuilder(): AiActionCatalogBuilder
    {
        if ($this->actionCatalogBuilder !== null) {
            return $this->actionCatalogBuilder;
        }

        $container = Container::getInstance();

        return $container->bound(AiActionCatalogBuilder::class)
            ? $container->make(AiActionCatalogBuilder::class)
            : new AiActionCatalogBuilder;
    }

    private function resolveActionProposalValidator(AiActionCatalogBuilder $catalogBuilder): AiActionProposalValidator
    {
        if ($this->actionProposalValidator !== null) {
            return $this->actionProposalValidator;
        }

        $container = Container::getInstance();

        return $container->bound(AiActionProposalValidator::class)
            ? $container->make(AiActionProposalValidator::class)
            : new AiActionProposalValidator($catalogBuilder, $this->proposalValidator, $this->requestValidator);
    }

    private function resolveActionTokenCodec(): AiActionTokenCodec
    {
        if ($this->actionTokenCodec !== null) {
            return $this->actionTokenCodec;
        }

        $container = Container::getInstance();

        return $container->bound(AiActionTokenCodec::class)
            ? $container->make(AiActionTokenCodec::class)
            : new AiActionTokenCodec;
    }

    private function resolveActionResolver(
        AiActionCatalogBuilder $catalogBuilder,
        AiActionProposalValidator $proposalValidator,
    ): AiActionResolver {
        if ($this->actionResolver !== null) {
            return $this->actionResolver;
        }

        $container = Container::getInstance();

        if ($container->bound(AiActionResolver::class)) {
            return $container->make(AiActionResolver::class);
        }

        $searchApplier = $container->bound(SearchQueryApplier::class)
            ? $container->make(SearchQueryApplier::class)
            : new SearchQueryApplier;
        $prefManager = $this->preferenceManager ?? ($container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager);
        $lockManager = $container->bound(RowLockManager::class)
            ? $container->make(RowLockManager::class)
            : null;

        return new AiActionResolver(
            engine: $this->engine,
            requestValidator: $this->requestValidator,
            searchApplier: $searchApplier,
            rowKeyEncoders: $this->resolveRowKeyEncoders(),
            actorResolver: $this->actorResolver,
            preferenceManager: $prefManager,
            tokenCodec: $this->resolveActionTokenCodec(),
            rowLockManager: $lockManager,
            proposalValidator: $proposalValidator,
        );
    }

    private function resolveRowKeyEncoders(): RowKeyEncoderManager
    {
        if ($this->rowKeyEncoders !== null) {
            return $this->rowKeyEncoders;
        }

        $container = Container::getInstance();

        return $container->make(RowKeyEncoderManager::class);
    }

    /**
     * @param  array<string, mixed>  $cohort
     * @param  Action<mixed>  $action
     * @return array<string, mixed>|null
     */
    private function sanitizeCohortForAction(
        array $cohort,
        ?SelectionConfig $selectionConfig,
        Action $action,
    ): ?array {
        $hasClosure = ($selectionConfig !== null && $selectionConfig->hasClosureCohort())
            || $action->hasClosureCohort();

        if ($hasClosure) {
            return null;
        }

        $requiredColumns = array_values(array_unique(array_merge(
            $selectionConfig?->getMatchColumns() ?? [],
            $action->getMatchColumns(),
        )));

        if ($requiredColumns === []) {
            return null;
        }

        $filtered = [];

        foreach ($requiredColumns as $col) {
            if (! array_key_exists($col, $cohort)) {
                return null;
            }

            $val = $cohort[$col];

            if ($val !== null && ! is_scalar($val)) {
                return null;
            }

            $filtered[$col] = SelectionConfig::normalizeCohortValue($val);
        }

        return $filtered;
    }

    /**
     * Normalize incoming client ui_state strictly against the actor-exposed AI schema.
     *
     * @param  array<string, mixed>  $rawUiState
     * @return array<string, mixed>
     */
    private function normalizeUiState(AiTableSchema $schema, array $rawUiState): array
    {
        if ((! $schema->columnVisibilityEnabled && ! $schema->columnLayoutEnabled) || $rawUiState === []) {
            return [];
        }

        $cleaned = $this->stripPrototypePollution($rawUiState);
        $exposedKeys = [];

        foreach ($schema->columns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
            if ($colKey !== '' && ! self::isPrototypePollutionKey($colKey)) {
                $exposedKeys[$colKey] = true;
            }
        }

        $maxCols = count($schema->columns);
        $normalized = [];

        if ($schema->columnVisibilityEnabled && $exposedKeys !== []) {
            $rawVis = $cleaned['column_visibility'] ?? null;

            if (is_array($rawVis) && $rawVis !== []) {
                $visibility = [];

                foreach ($rawVis as $rawKey => $value) {
                    $key = (string) $rawKey;

                    if (self::isPrototypePollutionKey($key) || ! isset($exposedKeys[$key])) {
                        continue;
                    }

                    if (! is_bool($value) && ! is_int($value) && (! is_string($value) || $value === '')) {
                        continue;
                    }

                    $boolVal = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                    if ($boolVal === null) {
                        continue;
                    }

                    $visibility[$key] = $boolVal;

                    if (count($visibility) >= $maxCols) {
                        break;
                    }
                }

                if ($visibility !== []) {
                    ksort($visibility);
                    $normalized['column_visibility'] = $visibility;
                }
            }
        }

        if ($schema->columnLayoutEnabled) {
            $caps = $schema->columnLayoutCapabilities;
            $pinnableKeys = array_flip($schema->pinnableColumns);

            if (($caps['ordering'] ?? false) && is_array($cleaned['column_order'] ?? null) && $exposedKeys !== []) {
                $order = $this->filterUiColumnList($cleaned['column_order'], $exposedKeys, $maxCols);
                if ($order !== []) {
                    $normalized['column_order'] = $order;
                }
            }

            if (($caps['pinning'] ?? false) && is_array($cleaned['column_pinning'] ?? null) && $pinnableKeys !== []) {
                $rawPinning = $cleaned['column_pinning'];
                $left = is_array($rawPinning['left'] ?? null)
                    ? $this->filterUiColumnList($rawPinning['left'], $pinnableKeys, $maxCols)
                    : [];
                $leftSet = array_flip($left);
                $right = is_array($rawPinning['right'] ?? null)
                    ? array_values(array_filter(
                        $this->filterUiColumnList($rawPinning['right'], $pinnableKeys, $maxCols),
                        static fn (string $k): bool => ! isset($leftSet[$k]),
                    ))
                    : [];

                if ($left !== [] || $right !== []) {
                    $normalized['column_pinning'] = [
                        'left' => $left,
                        'right' => $right,
                    ];
                }
            }

            if (($caps['density'] ?? false) && is_string($cleaned['density'] ?? null)) {
                $density = TableDensity::tryFrom(strtolower(trim($cleaned['density'])));
                if ($density !== null) {
                    $normalized['density'] = $density->value;
                }
            }

            if (($caps['wrap'] ?? false) && is_string($cleaned['wrap'] ?? null)) {
                $wrap = WrapMode::tryFrom(strtolower(trim($cleaned['wrap'])));
                if ($wrap !== null) {
                    $normalized['wrap'] = $wrap->value;
                }
            }

            if (($caps['wrap'] ?? false) && is_array($cleaned['column_wrap'] ?? null) && ! array_is_list($cleaned['column_wrap']) && $exposedKeys !== []) {
                $columnWrap = [];

                foreach ($cleaned['column_wrap'] as $rawColKey => $rawMode) {
                    if (! is_string($rawColKey) || self::isPrototypePollutionKey($rawColKey) || ! isset($exposedKeys[$rawColKey]) || ! is_string($rawMode)) {
                        continue;
                    }

                    $mode = WrapMode::tryFrom(strtolower(trim($rawMode)));
                    if ($mode === null) {
                        continue;
                    }

                    $columnWrap[$rawColKey] = $mode->value;

                    if (count($columnWrap) >= $maxCols) {
                        break;
                    }
                }

                if ($columnWrap !== []) {
                    ksort($columnWrap);
                    $normalized['column_wrap'] = $columnWrap;
                }
            }
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $rawList
     * @param  array<string, int|true>  $allowedKeys
     * @return list<string>
     */
    private function filterUiColumnList(array $rawList, array $allowedKeys, int $maxItems): array
    {
        $filtered = [];
        $seen = [];

        foreach ($rawList as $item) {
            if (! is_string($item) || $item === '' || self::isPrototypePollutionKey($item) || ! isset($allowedKeys[$item]) || isset($seen[$item])) {
                continue;
            }

            $seen[$item] = true;
            $filtered[] = $item;

            if ($maxItems > 0 && count($filtered) >= $maxItems) {
                break;
            }
        }

        return $filtered;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function stripPrototypePollution(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (self::isPrototypePollutionKey($key)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->stripPrototypePollution($value) : $value;
        }

        return $clean;
    }

    private static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState
     */
    private function buildQueryCacheKey(
        AbstractTable $table,
        string $driverName,
        string $schemaHash,
        string $prompt,
        string $mergeMode,
        array $currentState,
        string $locale,
        string $timezone,
        Request $request,
        array $currentUiState = [],
    ): string {
        $stateForHash = $currentState;
        unset($stateForHash['now']);

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'query',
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

        if ($currentUiState !== []) {
            $components['context_ui_state_hash'] = hash('sha256', json_encode($currentUiState, JSON_THROW_ON_ERROR));
        }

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

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $existingRules
     */
    private function buildFormattingCacheKey(
        AbstractTable $table,
        string $driverName,
        string $schemaHash,
        string $prompt,
        string $mergeMode,
        array $existingRules,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'conditional_formatting',
            'driver' => $driverName,
            'actor_formatting_schema_hash' => $schemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prompt' => $prompt,
            'merge_mode' => $mergeMode,
            'existing_rules_hash' => hash('sha256', json_encode($existingRules, JSON_THROW_ON_ERROR)),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function hydrateCachedFormattingProposal(
        array $cachedPayload,
        string $schemaHash,
        string $mergeMode,
        AiFormattingRuleSanitizer $ruleSanitizer,
        TableConfig $config,
        array $visibleColumns,
        TableBuilder $builder,
    ): ?AiFormattingProposal {
        $rawRules = is_array($cachedPayload['proposed_rules'] ?? null)
            ? array_values(array_filter($cachedPayload['proposed_rules'], 'is_array'))
            : [];

        if ($rawRules === [] || AiFormattingProposalValidator::hasPrototypePollutionKeys($rawRules)) {
            return null;
        }

        try {
            $validatedRules = $ruleSanitizer->validateOrFail($rawRules, $config, $visibleColumns, $builder);
        } catch (ValidationException) {
            return null;
        }

        /** @var list<string> $ambiguities */
        $ambiguities = is_array($cachedPayload['ambiguities'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['ambiguities']))
            : [];

        /** @var list<array{index: int, name: ?string, reason: string}> $droppedRules */
        $droppedRules = [];

        foreach (is_array($cachedPayload['dropped_rules'] ?? null) ? $cachedPayload['dropped_rules'] : [] as $entry) {
            if (! is_array($entry) || ! is_string($entry['reason'] ?? null)) {
                continue;
            }

            $droppedRules[] = [
                'index' => is_int($entry['index'] ?? null) ? $entry['index'] : 0,
                'name' => is_string($entry['name'] ?? null) ? $entry['name'] : null,
                'reason' => $entry['reason'],
            ];
        }

        return new AiFormattingProposal(
            proposalId: (string) Str::ulid(),
            schemaHash: is_string($cachedPayload['schema_hash'] ?? null) ? $cachedPayload['schema_hash'] : $schemaHash,
            mergeMode: is_string($cachedPayload['merge_mode'] ?? null) ? $cachedPayload['merge_mode'] : $mergeMode,
            proposedRules: $validatedRules,
            explanation: is_string($cachedPayload['explanation'] ?? null) ? $cachedPayload['explanation'] : '',
            confidence: is_numeric($cachedPayload['confidence'] ?? null) ? (float) $cachedPayload['confidence'] : 1.0,
            ambiguities: $ambiguities,
            droppedRules: $droppedRules,
            cached: true,
            usage: null,
        );
    }

    /**
     * @param  list<array{index: int, name: ?string, reason: string}>  $droppedRules
     * @return list<string>
     */
    private function droppedRuleTokens(array $droppedRules): array
    {
        $tokens = [];

        foreach ($droppedRules as $entry) {
            $tokens[] = "rule_{$entry['index']}:{$entry['reason']}";
        }

        return array_values(array_unique($tokens));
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
     * @param  AbstractTable<mixed>  $table
     */
    private function hydrateCachedProposal(
        array $cachedPayload,
        string $schemaHash,
        TableConfig $config,
        AbstractTable $table,
        Request $request,
    ): ?AiQueryProposal {
        $rawState = is_array($cachedPayload['validated_state'] ?? null) ? $cachedPayload['validated_state'] : [];
        $sorts = [];

        foreach (is_array($rawState['sort'] ?? null) ? $rawState['sort'] : [] as $clause) {
            if (is_array($clause) && is_string($clause['column'] ?? null)) {
                $sorts[] = new SortClause(
                    column: $clause['column'],
                    direction: strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc',
                );
            }
        }

        $validatedState = new TableQueryState(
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

        /** @var array<string, mixed> $patch */
        $patch = is_array($cachedPayload['patch'] ?? null) ? $cachedPayload['patch'] : [];
        /** @var array<string, mixed> $uiPatch */
        $uiPatch = is_array($cachedPayload['ui_patch'] ?? null) ? $cachedPayload['ui_patch'] : [];
        /** @var list<array{type: string, key: string, label: string, value_label: string}> $chips */
        $chips = is_array($cachedPayload['applied_chips'] ?? null) ? array_values($cachedPayload['applied_chips']) : [];
        /** @var list<string> $ambiguities */
        $ambiguities = is_array($cachedPayload['ambiguities'] ?? null) ? array_values(array_map('strval', $cachedPayload['ambiguities'])) : [];
        /** @var list<string> $droppedFields */
        $droppedFields = is_array($cachedPayload['dropped_fields'] ?? null) ? array_values(array_map('strval', $cachedPayload['dropped_fields'])) : [];
        $compareRowsRule = is_array($cachedPayload['compare_rows_rule'] ?? null)
            ? AiCompareRowsRule::fromArray($cachedPayload['compare_rows_rule'])
            : null;

        $rowPinRule = null;

        if (is_array($cachedPayload['row_pin_rule'] ?? null)) {
            $rowPinRule = AiRowPinRule::fromCachedArray($cachedPayload['row_pin_rule'], $config, $table, $request);

            if ($rowPinRule === null && $patch === [] && $uiPatch === [] && $compareRowsRule === null) {
                return null;
            }
        }

        if ($patch === [] && $uiPatch === [] && $rowPinRule === null && $compareRowsRule === null) {
            return null;
        }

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
            uiPatch: $uiPatch,
            rowPinRule: $rowPinRule,
            compareRowsRule: $compareRowsRule,
            compareRows: null,
        );
    }

    /**
     * Execute live row comparison against $table->query() on both cache hits and cache misses.
     *
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveCompareRowsLive(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiCompareRowsSettings $compareSettings,
        AiQueryProposal $proposal,
        Request $request,
        string $auditCapability,
        string $driverName,
        ?string $modelName,
        string $actorId,
        string $promptHash,
        bool $cacheHit,
        int $startHrTime,
    ): AiQueryProposal {
        $rule = $proposal->compareRowsRule;

        if ($rule === null) {
            return $proposal;
        }

        $compareProposal = $this->resolveCompareRowsResolver()->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            settings: $compareSettings,
            rule: $rule,
            request: $request,
        );

        if ($compareProposal->status === 'insufficient_rows' && $proposal->patch === [] && $proposal->uiPatch === [] && $proposal->rowPinRule === null) {
            $this->dispatchEvent(
                table: $table,
                capability: $auditCapability,
                driver: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                cacheHit: $cacheHit,
                startHrTime: $startHrTime,
                droppedFields: $proposal->droppedFields,
                usage: $cacheHit ? null : $proposal->usage,
                status: 'empty',
                request: $request,
            );

            throw AiProposalException::insufficientComparisonRows(
                matchedCount: $compareProposal->matchedCount,
                minRows: $rule->minRows,
                message: $compareProposal->error ?? trans('tabula::tabula.ai.compare_rows_insufficient_generic'),
                ambiguities: array_values(array_unique([
                    ...$proposal->ambiguities,
                    ...$compareProposal->resolutionNotes,
                ])),
                provider: $driverName,
                model: $modelName,
            );
        }

        return $proposal->withCompareRows($compareProposal);
    }

    private function resolveCompareSettingsResolver(): AiCompareRowsSettingsResolver
    {
        if ($this->compareSettingsResolver !== null) {
            return $this->compareSettingsResolver;
        }

        $container = Container::getInstance();

        return $container->bound(AiCompareRowsSettingsResolver::class)
            ? $container->make(AiCompareRowsSettingsResolver::class)
            : new AiCompareRowsSettingsResolver;
    }

    private function resolveCompareRowsResolver(): AiCompareRowsResolver
    {
        if ($this->compareRowsResolver !== null) {
            return $this->compareRowsResolver;
        }

        $container = Container::getInstance();

        if ($container->bound(AiCompareRowsResolver::class)) {
            return $container->make(AiCompareRowsResolver::class);
        }

        return new AiCompareRowsResolver(
            $this->engine,
            $container->make(TablePayloadSerializer::class),
            $this->requestValidator,
        );
    }

    private function resolveRowPinResolver(): AiRowPinResolver
    {
        if ($this->rowPinResolver !== null) {
            return $this->rowPinResolver;
        }

        return Container::getInstance()->make(AiRowPinResolver::class);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'query'|'summarize'|'import_assist'|'pin_rows'|'compare_rows'|'action_propose'|'batch_edits'|'conditional_formatting'|'formula_columns'  $capability
     * @param  list<string>  $droppedFields
     * @param  'ok'|'empty'|'rejected'|'error'|'rate_limited'  $status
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
        ));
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

    private function resolveBatchEditStager(): AiBatchEditStager
    {
        return $this->batchEditStager ?? Container::getInstance()->make(AiBatchEditStager::class);
    }

    /**
     * @return 'empty'|'error'
     */
    private function resolveProposalErrorStatus(AiProposalException $e): string
    {
        return in_array($e->errorCode, ['ai_proposal_empty', 'ai_no_editable_columns', 'ai_batch_edit_target_required'], true)
            ? 'empty'
            : 'error';
    }

    private function resolveFormulaBridge(): AiFormulaBridge
    {
        return $this->formulaBridge ?? Container::getInstance()->make(AiFormulaBridge::class);
    }

    private function resolveFormulaValidator(): AiFormulaProposalValidator
    {
        return $this->formulaValidator ?? Container::getInstance()->make(AiFormulaProposalValidator::class);
    }

    private function resolveFormulaPreviewEvaluator(): AiFormulaPreviewEvaluator
    {
        return $this->formulaPreviewEvaluator ?? Container::getInstance()->make(AiFormulaPreviewEvaluator::class);
    }

    /**
     * @param  array<string, mixed>|null  $raw
     * @return array{
     *     label?: string|null,
     *     expression?: string|null,
     *     format?: string|null,
     *     decimals?: int|null,
     *     currency_code?: string|null,
     *     prefix?: string|null,
     *     suffix?: string|null,
     *     sql_sortable?: bool,
     * }|null
     */
    private function sanitizeExistingFormula(?array $raw): ?array
    {
        if ($raw === null || $raw === []) {
            return null;
        }

        $sanitized = [];

        if (array_key_exists('label', $raw)) {
            $sanitized['label'] = is_string($raw['label']) ? $this->sanitizeText($raw['label'], 120) : null;
        }

        if (array_key_exists('expression', $raw)) {
            $sanitized['expression'] = is_string($raw['expression']) ? $this->sanitizeText($raw['expression'], 1024) : null;
        }

        if (array_key_exists('format', $raw)) {
            $fmt = is_string($raw['format']) ? strtolower(trim($this->stripControlBytes($raw['format']))) : '';
            $sanitized['format'] = in_array($fmt, ['number', 'money', 'text', 'boolean', 'date'], true) ? $fmt : null;
        }

        if (array_key_exists('decimals', $raw)) {
            $sanitized['decimals'] = is_numeric($raw['decimals']) ? max(0, min(6, (int) $raw['decimals'])) : null;
        }

        if (array_key_exists('currency_code', $raw)) {
            $curr = is_string($raw['currency_code']) ? strtoupper(trim($this->stripControlBytes($raw['currency_code']))) : '';
            $sanitized['currency_code'] = preg_match('/^[A-Z]{3}$/', $curr) === 1 ? $curr : null;
        }

        if (array_key_exists('prefix', $raw)) {
            $sanitized['prefix'] = is_string($raw['prefix']) ? $this->sanitizeText($raw['prefix'], 16) : null;
        }

        if (array_key_exists('suffix', $raw)) {
            $sanitized['suffix'] = is_string($raw['suffix']) ? $this->sanitizeText($raw['suffix'], 16) : null;
        }

        if (array_key_exists('sql_sortable', $raw)) {
            $sanitized['sql_sortable'] = (bool) $raw['sql_sortable'];
        }

        return $sanitized === [] ? null : $sanitized;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $existingFormula
     */
    private function buildFormulaCacheKey(
        AbstractTable $table,
        TableBuilder $builder,
        string $driverName,
        string $formulaSchemaHash,
        string $prompt,
        ?array $existingFormula,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $pluginTenantScopes = method_exists($builder, 'tenantScopeTokens')
            ? $builder->tenantScopeTokens()
            : [];

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'formula_columns',
            'driver' => $driverName,
            'formula_schema_hash' => $formulaSchemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'plugin_tenant_scopes' => $pluginTenantScopes,
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prompt' => $prompt,
            'existing_formula_hash' => hash('sha256', json_encode($existingFormula, JSON_THROW_ON_ERROR)),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedFormulaDriverResponse(array $cachedPayload): AiFormulaDriverResponse
    {
        /** @var list<string> $ambiguities */
        $ambiguities = is_array($cachedPayload['ambiguities'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['ambiguities']))
            : [];

        return new AiFormulaDriverResponse(
            label: is_string($cachedPayload['label'] ?? null) ? $cachedPayload['label'] : '',
            expression: is_string($cachedPayload['expression'] ?? null) ? $cachedPayload['expression'] : '',
            format: is_string($cachedPayload['format'] ?? null) ? $cachedPayload['format'] : '',
            decimals: is_int($cachedPayload['decimals'] ?? null) ? $cachedPayload['decimals'] : null,
            currencyCode: is_string($cachedPayload['currency_code'] ?? null) ? $cachedPayload['currency_code'] : null,
            prefix: is_string($cachedPayload['prefix'] ?? null) ? $cachedPayload['prefix'] : null,
            suffix: is_string($cachedPayload['suffix'] ?? null) ? $cachedPayload['suffix'] : null,
            sqlSortable: (bool) ($cachedPayload['sql_sortable'] ?? false),
            explanation: is_string($cachedPayload['explanation'] ?? null) ? $cachedPayload['explanation'] : '',
            confidence: is_numeric($cachedPayload['confidence'] ?? null) ? (float) $cachedPayload['confidence'] : 1.0,
            ambiguities: $ambiguities,
        );
    }
}
