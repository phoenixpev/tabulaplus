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
use Tabula\Actions\QuickCreateConfig;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiAlertPrefill;
use Tabula\Ai\DTO\AiConversationTurn;
use Tabula\Ai\DTO\AiExportPrefill;
use Tabula\Ai\DTO\AiOutlierInvestigationCard;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationResult;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiQuickCreateFieldResult;
use Tabula\Ai\DTO\AiQuickCreateProposal;
use Tabula\Ai\DTO\AiQuickCreateRequest;
use Tabula\Ai\DTO\AiSavedViewProposal;
use Tabula\Ai\DTO\AiSavedViewRequest;
use Tabula\Ai\DTO\AiSchedulePrefill;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;
use Tabula\Ai\DTO\AiWhatIfSimulationResult;
use Tabula\Ai\DTO\AiWorkflowPrefill;
use Tabula\Contracts\OutlierInvestigationAiDriver;
use Tabula\Contracts\PreferenceStore;
use Tabula\Contracts\SupportsAiQuickCreate;
use Tabula\Contracts\SupportsAiSavedViews;
use Tabula\Contracts\TableAiDriver;
use Tabula\Contracts\TableAiSimulationDriver;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportPreviewService;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Sorting\SortClause;
use Tabula\Support\Bcp47Locale;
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

    private readonly AiOutlierProfiler $outlierProfiler;

    private readonly AiOutlierInvestigationValidator $outlierValidator;

    public function __construct(
        private readonly AiManager $aiManager,
        private readonly AiSchemaSanitizer $sanitizer,
        private readonly AiQueryProposalValidator $proposalValidator,
        private readonly TableRequestValidator $requestValidator,
        private readonly TableQueryEngine $engine,
        private readonly ImportPreviewService $importPreviewService,
        private readonly ActorResolver $actorResolver,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?AiSavedViewProposalValidator $savedViewProposalValidator = null,
        private readonly ?AiQuickCreateProposalValidator $quickCreateValidator = null,
        private readonly ?AiHistorySanitizer $historySanitizer = null,
        ?AiOutlierProfiler $outlierProfiler = null,
        ?AiOutlierInvestigationValidator $outlierValidator = null,
        private readonly ?AiWhatIfSimulationValidator $whatIfValidator = null,
        private readonly ?AiWhatIfSimulationEngine $whatIfEngine = null,
    ) {
        $this->outlierProfiler = $outlierProfiler ?? new AiOutlierProfiler($this->engine, $this->sanitizer);
        $this->outlierValidator = $outlierValidator ?? new AiOutlierInvestigationValidator($this->proposalValidator, $this->engine);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<mixed>  $rawHistory
     */
    public function query(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawCurrentState = [],
        ?string $mergeMode = null,
        ?string $rawResponseLocale = null,
        array $rawHistory = [],
        string $intent = 'auto',
    ): AiQueryProposal {
        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $effectiveMergeMode = $mergeMode !== null ? strtolower(trim($mergeMode)) : $aiConfig->getMergeMode();

        if (! in_array($effectiveMergeMode, ['merge', 'replace'], true)) {
            $effectiveMergeMode = $aiConfig->getMergeMode();
        }

        $normalizedIntent = strtolower(trim($intent));

        if (! in_array($normalizedIntent, ['auto', 'query', 'export', 'schedule', 'alert'], true)) {
            $normalizedIntent = 'auto';
        }

        $explicitAnchorNow = null;

        if (is_string($rawCurrentState['now'] ?? null) && trim($rawCurrentState['now']) !== '') {
            try {
                $explicitAnchorNow = CarbonImmutable::parse(trim($rawCurrentState['now']), 'UTC');
            } catch (Throwable) {
                $explicitAnchorNow = null;
            }
        }

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request, $normalizedIntent);
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $history = $this->resolveHistorySanitizer()->sanitize(
            rawHistory: $rawHistory,
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            request: $request,
        );
        $historyTurnCount = count($history);

        $driverName = $this->aiManager->resolveDriverName($config);

        $multiLanguage = $aiConfig->allowsMultiLanguage();
        $targetLocale = null;
        $fallbackLocale = null;
        $responseLocaleMode = 'table_locale';
        $allowedResponseLocales = [];

        if ($multiLanguage) {
            [$targetLocale, $fallbackLocale] = $this->resolveTargetResponseLocale($aiConfig, $schema, $rawResponseLocale);
            $responseLocaleMode = $aiConfig->getResponseLocaleMode();
            $allowedResponseLocales = $aiConfig->getAllowedResponseLocales();
        }

        $cacheTtl = $aiConfig->getCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $anchorLocalDate = $schema->viewNavigationEnabled
            ? ($explicitAnchorNow !== null
                ? $explicitAnchorNow->setTimezone($schema->timezone)->toDateString()
                : $schema->currentDate)
            : null;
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
                intent: $normalizedIntent,
                currentDate: $anchorLocalDate,
                history: $history,
                multiLanguage: $multiLanguage,
                responseLocaleMode: $responseLocaleMode,
                effectiveResponseLocale: $targetLocale,
                allowedResponseLocales: $allowedResponseLocales,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $proposal = $this->hydrateCachedProposal($cachedPayload, $schema->schemaHash, $multiLanguage);

                $this->dispatchEvent(
                    table: $table,
                    capability: 'query',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $proposal->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                    historyTurnCount: $historyTurnCount,
                    prefillKind: $proposal->prefill?->kind,
                );

                return $proposal;
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, 'query', $actorId, $promptHash, $start, $request, $historyTurnCount);
        $this->enforceDailyLimit($table, $aiConfig, 'query', $driverName, $actorId, $promptHash, $start, $request, $historyTurnCount);

        $aiRequest = new AiQueryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            currentState: $currentState,
            mergeMode: $effectiveMergeMode,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            responseLocale: $multiLanguage ? $targetLocale : null,
            multiLanguage: $multiLanguage,
            responseLocaleMode: $responseLocaleMode,
            allowedResponseLocales: $allowedResponseLocales,
            history: $history,
            intent: $normalizedIntent,
        );

        try {
            $driverResponse = $driver->translateQuery($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'query', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request, $historyTurnCount);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'query', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request, $historyTurnCount);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'query', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request, $historyTurnCount);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        $effectiveResponseLocale = null;
        $effectiveResponseDir = null;

        if ($multiLanguage && $fallbackLocale !== null) {
            [$effectiveResponseLocale, $effectiveResponseDir] = $this->resolveEffectiveResponseLocaleAndDir(
                aiConfig: $aiConfig,
                schema: $schema,
                requestedTargetLocale: $targetLocale,
                fallbackLocale: $fallbackLocale,
                driverResponseLocale: $driverResponse->responseLocale,
            );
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
                intent: $normalizedIntent,
                anchorNow: $explicitAnchorNow,
                effectiveResponseLocale: $effectiveResponseLocale,
                effectiveResponseDir: $effectiveResponseDir,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'query', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request, $historyTurnCount);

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
            capability: 'query',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $proposal->droppedFields,
            usage: $proposal->usage,
            status: 'ok',
            request: $request,
            historyTurnCount: $historyTurnCount,
            prefillKind: $proposal->prefill?->kind,
        );

        return $proposal;
    }

    /**
     * Propose a natural-language Saved View creation or update without ever persisting directly (FEAT-17).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<string, mixed>  $rawCurrentUiState
     * @param  list<array{id: string, name: string, group?: string|null}>  $clientViews
     */
    public function proposeSavedView(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        ?string $activeViewId = null,
        array $rawCurrentState = [],
        array $rawCurrentUiState = [],
        array $clientViews = [],
    ): AiSavedViewProposal {
        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);

        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager?->resolveForTable($config);

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $sanitizedUiState = $this->sanitizer->sanitizeUiStateForAi($table, $config, $aiConfig, $rawCurrentUiState, $request);
        $viewContext = $this->sanitizer->buildSavedViewContext(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            request: $request,
            store: $store,
            preferenceManager: $preferenceManager,
            activeViewId: $activeViewId,
            clientViews: $clientViews,
        );

        $driverName = $this->aiManager->resolveDriverName($config);

        if ($store instanceof PreferenceStore
            && $store->isServerBacked()
            && $viewContext->ownedViewsCount >= $viewContext->maxViewsPerUser
            && ! $this->actorHasEditableSavedView($store, $preferenceManager, $table, $config, $request)) {
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiProposalException::viewQuotaExceeded(
                used: $viewContext->ownedViewsCount,
                max: $viewContext->maxViewsPerUser,
                provider: $driverName,
                model: $this->resolveDriverModel($driverName),
            );
        }

        $cacheTtl = $aiConfig->getSavedViewCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildSavedViewCacheKey(
                table: $table,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                actorId: $actorId,
                currentState: $currentState,
                sanitizedUiState: $sanitizedUiState,
                viewContextArray: $viewContext->toArray(),
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $proposal = $this->hydrateCachedSavedViewProposal($cachedPayload, $schema->schemaHash);

                $this->dispatchEvent(
                    table: $table,
                    capability: 'saved_views',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $proposal->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                );

                return $proposal;
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, 'saved_views', $actorId, $promptHash, $start, $request);

        if (! $driver instanceof SupportsAiSavedViews) {
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'saved_views',
                model: $this->resolveDriverModel($driverName),
            );
        }

        $this->enforceDailyLimit($table, $aiConfig, 'saved_views', $driverName, $actorId, $promptHash, $start, $request);

        $aiRequest = new AiSavedViewRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            currentState: $currentState,
            currentUiState: $sanitizedUiState,
            viewContext: $viewContext,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->proposeSavedView($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $proposal = $this->resolveSavedViewProposalValidator()->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: $driverResponse,
                viewContext: $viewContext,
                currentState: $currentState,
                currentUiState: $rawCurrentUiState,
                request: $request,
                store: $store,
                clientViews: $clientViews,
                cached: false,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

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
            capability: 'saved_views',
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
        ?string $rawResponseLocale = null,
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

        $multiLanguage = $aiConfig->allowsMultiLanguage();
        $targetLocale = null;
        $fallbackLocale = null;
        $responseLocaleMode = 'table_locale';
        $allowedResponseLocales = [];

        if ($multiLanguage) {
            [$targetLocale, $fallbackLocale] = $this->resolveTargetResponseLocale($aiConfig, $schema, $rawResponseLocale);
            $responseLocaleMode = $aiConfig->getResponseLocaleMode();
            $allowedResponseLocales = $aiConfig->getAllowedResponseLocales();
        }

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
                multiLanguage: $multiLanguage,
                responseLocaleMode: $responseLocaleMode,
                effectiveResponseLocale: $targetLocale,
                allowedResponseLocales: $allowedResponseLocales,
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
            responseLocale: $multiLanguage ? $targetLocale : null,
            multiLanguage: $multiLanguage,
            responseLocaleMode: $responseLocaleMode,
            allowedResponseLocales: $allowedResponseLocales,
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

        if ($multiLanguage && $fallbackLocale !== null) {
            [$effectiveResponseLocale, $effectiveResponseDir] = $this->resolveEffectiveResponseLocaleAndDir(
                aiConfig: $aiConfig,
                schema: $schema,
                requestedTargetLocale: $targetLocale,
                fallbackLocale: $fallbackLocale,
                driverResponseLocale: $driverResponse->responseLocale,
            );
            $response['response_locale'] = $effectiveResponseLocale;
            $response['response_dir'] = $effectiveResponseDir;
        }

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

        $response = [
            'import_token' => $importToken,
            'suggestions' => $suggestions,
            'normalizations' => $normalizations,
            'unmapped_headers' => $unmappedHeaders,
            'warnings' => $warnings,
            'cached' => false,
        ];

        if ($aiConfig->allowsMultiLanguage()) {
            $tableLocale = Bcp47Locale::normalize($importRequest->locale) ?? 'en';
            $effectiveLocale = $importRequest->responseLocale ?? $tableLocale;
            $response['response_locale'] = $effectiveLocale;
            $response['response_dir'] = Bcp47Locale::direction($effectiveLocale);
        }

        return $response;
    }

    /**
     * Profile zero-PII column distributions and invoke OutlierInvestigationAiDriver to propose remediation filter cards.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     */
    public function investigateOutliers(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $rawState = [],
        ?string $rawPrompt = null,
    ): AiOutlierInvestigationResult {
        $start = hrtime(true);
        $prompt = ($rawPrompt !== null && trim($this->stripControlBytes($rawPrompt)) !== '')
            ? $this->sanitizePrompt($rawPrompt, $aiConfig, required: false)
            : null;
        $promptHash = hash('sha256', $prompt ?? '');
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        // Fail fast before executing distribution profiling SQL when driver is unconfigured or lacks capability.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'outlier_investigation', $actorId, $promptHash, $start, $request);

        if (! $driver instanceof OutlierInvestigationAiDriver) {
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'outlier_investigation',
                model: $this->resolveDriverModel($driverName),
            );
        }

        $stateInput = $rawState;
        unset($stateInput['page'], $stateInput['cursor'], $stateInput['per_page']);
        $state = $this->requestValidator->validateQueryStateArray($table, $config, $stateInput, $request);
        $activeState = $state->toArray();
        unset($activeState['now'], $activeState['page'], $activeState['cursor'], $activeState['per_page']);

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);

        try {
            $profile = $this->outlierProfiler->profile($table, $config, $aiConfig, $state, $schema, $request);
        } catch (TableQueryTimeoutException $e) {
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e;
        }

        if ($profile->totalRows === 0) {
            $cleanResult = new AiOutlierInvestigationResult(
                investigationId: (string) Str::ulid(),
                schemaHash: $schema->schemaHash,
                status: 'clean',
                summary: trans('tabula::tabula.ai.investigate_outliers_empty_dataset'),
                cards: [],
                profiledRowCount: 0,
                profiledColumnCount: count($profile->columns),
                profileTruncated: false,
                droppedCards: [],
                cached: false,
                generatedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                usage: null,
            );

            $this->dispatchEvent(
                table: $table,
                capability: 'outlier_investigation',
                driver: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                cacheHit: false,
                startHrTime: $start,
                droppedFields: [],
                usage: null,
                status: 'ok',
                request: $request,
            );

            return $cleanResult;
        }

        $cacheTtl = $aiConfig->getOutlierCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildOutlierCacheKey(
                table: $table,
                actorId: $actorId,
                driverName: $driverName,
                model: $this->resolveDriverModel($driverName),
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                activeState: $activeState,
                profileFingerprint: $profile->fingerprint(),
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $cachedResult = $this->hydrateCachedOutlierResult($cachedPayload, $schema->schemaHash);

                $this->dispatchEvent(
                    table: $table,
                    capability: 'outlier_investigation',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $cachedResult->droppedCards,
                    usage: null,
                    status: 'ok',
                    request: $request,
                );

                return $cachedResult;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'outlier_investigation', $driverName, $actorId, $promptHash, $start, $request);

        $investigationRequest = new AiOutlierInvestigationRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            activeState: $activeState,
            profile: $profile,
            maxCards: $aiConfig->getOutlierMaxCards(),
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->investigateOutliers($investigationRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $result = $this->outlierValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                profile: $profile,
                response: $driverResponse,
                activeState: $activeState,
                request: $request,
                investigationId: (string) Str::ulid(),
                cached: false,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (TableQueryTimeoutException $e) {
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, [], $driverResponse->usage, 'error', $request);

            throw $e;
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $result->toArray(), now()->addSeconds($cacheTtl));
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'outlier_investigation',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $result->droppedCards,
            usage: $result->usage,
            status: 'ok',
            request: $request,
        );

        return $result;
    }

    /**
     * Translate or recalculate a read-only What-If impact simulation without mutating database state.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<string, mixed>|null  $specOverride
     */
    public function simulateWhatIf(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        ?string $rawPrompt = null,
        array $rawCurrentState = [],
        ?array $specOverride = null,
    ): AiWhatIfSimulationResult {
        $start = hrtime(true);

        AiWhatIfSimulationValidator::assertNoPrototypePollution($rawCurrentState, 'state');

        if ($specOverride !== null) {
            AiWhatIfSimulationValidator::assertNoPrototypePollution($specOverride, 'spec_override');
        }

        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);
        $hasOverride = is_array($specOverride) && $specOverride !== [];

        $prompt = $hasOverride
            ? ($rawPrompt !== null && trim($this->stripControlBytes($rawPrompt)) !== ''
                ? $this->sanitizePrompt($rawPrompt, $aiConfig, required: false)
                : '')
            : $this->sanitizePrompt((string) ($rawPrompt ?? ''), $aiConfig, required: true);

        $promptHash = hash(
            'sha256',
            $hasOverride
                ? (string) json_encode($specOverride, JSON_THROW_ON_ERROR)
                : $prompt,
        );

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $catalog = $this->sanitizer->buildWhatIfCatalog($table, $config, $aiConfig, $request);

        if ($catalog->isEmpty()) {
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiProposalException::simulationNoColumns();
        }

        $validator = $this->resolveWhatIfValidator();
        $engine = $this->resolveWhatIfEngine();

        if ($hasOverride) {
            $driverResponse = $this->buildDriverResponseFromOverride($specOverride);

            try {
                $spec = $validator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    catalog: $catalog,
                    response: $driverResponse,
                    rawCurrentState: $rawCurrentState,
                    request: $request,
                    isOverride: true,
                );
            } catch (AiProposalException $e) {
                $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, 'error', $request);

                throw $e->withContext(
                    provider: $e->provider ?? $driverName,
                    model: $e->model ?? $this->resolveDriverModel($driverName),
                );
            }

            $result = $engine->compute(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                catalog: $catalog,
                spec: $spec,
                request: $request,
                cached: false,
                usage: null,
            );

            $this->dispatchEvent(
                table: $table,
                capability: 'what_if_simulation',
                driver: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                cacheHit: false,
                startHrTime: $start,
                droppedFields: $result->droppedFields,
                usage: null,
                status: 'ok',
                request: $request,
            );

            return $result;
        }

        $driver = $this->resolveNonNullSimulationDriver($driverName, $table, $actorId, $promptHash, $start, $request);
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);

        $cacheTtl = $aiConfig->getWhatIfSimulationCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildWhatIfCacheKey(
                table: $table,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                catalogHash: $catalog->catalogHash,
                prompt: $prompt,
                currentState: $currentState,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $cachedDriverResponse = $this->hydrateCachedWhatIfDriverResponse($cachedPayload);

                $spec = $validator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    catalog: $catalog,
                    response: $cachedDriverResponse,
                    rawCurrentState: $rawCurrentState,
                    request: $request,
                );

                $result = $engine->compute(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    catalog: $catalog,
                    spec: $spec,
                    request: $request,
                    cached: true,
                    usage: null,
                );

                $this->dispatchEvent(
                    table: $table,
                    capability: 'what_if_simulation',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $result->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                );

                return $result;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'what_if_simulation', $driverName, $actorId, $promptHash, $start, $request);

        $simRequest = new AiWhatIfSimulationRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            catalog: $catalog,
            currentState: $currentState,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->proposeWhatIfSimulation($simRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException|AiProposalException $e) {
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $spec = $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                catalog: $catalog,
                response: $driverResponse,
                rawCurrentState: $rawCurrentState,
                request: $request,
            );
        } catch (AiProposalException $e) {
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $this->serializeWhatIfDriverResponseForCache($driverResponse), now()->addSeconds($cacheTtl));
        }

        $result = $engine->compute(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            catalog: $catalog,
            spec: $spec,
            request: $request,
            cached: false,
            usage: $driverResponse->usage,
        );

        $this->dispatchEvent(
            table: $table,
            capability: 'what_if_simulation',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $result->droppedFields,
            usage: $result->usage,
            status: 'ok',
            request: $request,
        );

        return $result;
    }

    /**
     * Extract and dry-run validate a QuickCreate draft proposal from an untrusted text snippet.
     * Strictly read-only: NEVER invokes createUsing(), Model::save(), or database inserts.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawExistingValues
     */
    public function quickCreatePrefill(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawSnippet,
        array $rawExistingValues = [],
        ?string $mergeMode = null,
    ): AiQuickCreateProposal {
        $start = hrtime(true);
        $snippet = $this->sanitizeQuickCreateSnippet($rawSnippet, $aiConfig);
        $promptHash = hash('sha256', $snippet);
        $actorId = $this->actorResolver->resolve($request);

        $quickCreate = $table->quickCreate();

        if (! $quickCreate instanceof QuickCreateConfig || $quickCreate->getFields() === []) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeQuickCreate($quickCreate, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $schema = $this->sanitizer->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request);

        if ($schema->fields === []) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $effectiveMergeMode = $mergeMode !== null ? strtolower(trim($mergeMode)) : 'fill_empty';

        if (! in_array($effectiveMergeMode, ['fill_empty', 'overwrite'], true)) {
            $effectiveMergeMode = 'fill_empty';
        }

        $allowedFieldNames = [];
        foreach ($schema->fields as $fieldSchema) {
            $name = is_string($fieldSchema['name'] ?? null) ? $fieldSchema['name'] : '';

            if ($name !== '') {
                $allowedFieldNames[$name] = true;
            }
        }

        $existingValues = $this->sanitizeQuickCreateExistingValues($rawExistingValues, $allowedFieldNames);
        $promptExistingValues = $this->filterVisibleQuickCreateExistingValues($quickCreate, $existingValues);

        $driverName = $this->aiManager->resolveDriverName($config);
        $driver = $this->resolveNonNullDriver($driverName, $table, 'quick_create', $actorId, $promptHash, $start, $request);

        if (! $driver instanceof SupportsAiQuickCreate) {
            $this->dispatchEvent($table, 'quick_create', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'quick_create',
                model: $this->resolveDriverModel($driverName),
            );
        }

        $cacheTtl = $aiConfig->getQuickCreateCacheTtlSeconds();
        $cacheRepo = $cacheTtl > 0 ? $this->resolveCacheRepository($aiConfig) : null;
        $cacheKey = $cacheRepo !== null
            ? $this->buildQuickCreateCacheKey(
                table: $table,
                actorId: $actorId,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                snippet: $snippet,
                existingValues: $existingValues,
                mergeMode: $effectiveMergeMode,
                request: $request,
            )
            : null;

        if ($cacheRepo !== null && $cacheKey !== null) {
            $cachedPayload = $cacheRepo->get($cacheKey);

            if (is_array($cachedPayload)) {
                $proposal = $this->hydrateCachedQuickCreateProposal($cachedPayload, $schema->schemaHash, $effectiveMergeMode);

                $this->dispatchEvent(
                    table: $table,
                    capability: 'quick_create',
                    driver: $driverName,
                    actorId: $actorId,
                    promptHash: $promptHash,
                    cacheHit: true,
                    startHrTime: $start,
                    droppedFields: $proposal->droppedFields,
                    usage: null,
                    status: 'ok',
                    request: $request,
                );

                return $proposal;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'quick_create', $driverName, $actorId, $promptHash, $start, $request);

        $aiRequest = new AiQuickCreateRequest(
            tableName: $table->name(),
            snippet: $snippet,
            schema: $schema,
            existingValues: $promptExistingValues,
            mergeMode: $effectiveMergeMode,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        try {
            $driverResponse = $driver->extractQuickCreateFields($aiRequest);
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, 'quick_create', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'quick_create', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, null, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, 'quick_create', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw $this->wrapDriverFailure($e, $driverName);
        }

        try {
            $proposal = $this->resolveQuickCreateValidator()->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                quickCreate: $quickCreate,
                schema: $schema,
                response: $driverResponse,
                existingValues: $existingValues,
                mergeMode: $effectiveMergeMode,
                request: $request,
                cached: false,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, 'quick_create', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $driverResponse->usage, $status, $request);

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
            capability: 'quick_create',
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

    public function sanitizeQuickCreateSnippet(string $rawSnippet, AiConfig $aiConfig): string
    {
        $normalizedLines = str_replace(["\r\n", "\r"], "\n", $rawSnippet);
        $clean = trim($this->stripControlBytes($normalizedLines));

        if ($clean === '') {
            throw ValidationException::withMessages([
                'snippet' => ['The snippet field is required.'],
            ]);
        }

        $maxLength = $aiConfig->getMaxQuickCreateSnippetLength();

        if (mb_strlen($clean) > $maxLength) {
            throw ValidationException::withMessages([
                'snippet' => ["The snippet must not exceed {$maxLength} characters."],
            ]);
        }

        return $clean;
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
        int $historyTurnCount = 0,
    ): TableAiDriver {
        try {
            $driver = $this->aiManager->driver($driverName);
        } catch (AiDriverUnavailableException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, $historyTurnCount);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($driver instanceof NullAiDriver) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, $historyTurnCount);

            throw AiDriverUnavailableException::unconfigured($driverName);
        }

        return $driver;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveNonNullSimulationDriver(
        string $driverName,
        AbstractTable $table,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        Request $request,
    ): TableAiSimulationDriver {
        $driver = $this->resolveNonNullDriver($driverName, $table, 'what_if_simulation', $actorId, $promptHash, $startHrTime, $request);

        if (! $driver instanceof TableAiSimulationDriver) {
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'what_if_simulation',
                model: $this->resolveDriverModel($driverName),
            );
        }

        return $driver;
    }

    private function resolveWhatIfValidator(): AiWhatIfSimulationValidator
    {
        return $this->whatIfValidator ?? new AiWhatIfSimulationValidator($this->requestValidator);
    }

    private function resolveWhatIfEngine(): AiWhatIfSimulationEngine
    {
        return $this->whatIfEngine ?? new AiWhatIfSimulationEngine($this->engine);
    }

    /**
     * @param  array<string, mixed>  $specOverride
     */
    private function buildDriverResponseFromOverride(array $specOverride): AiWhatIfSimulationDriverResponse
    {
        /** @var array<string, mixed> $scopePatch */
        $scopePatch = is_array($specOverride['scope_patch'] ?? null) ? $specOverride['scope_patch'] : [];

        return new AiWhatIfSimulationDriverResponse(
            targetColumn: is_string($specOverride['target_column'] ?? null) ? $specOverride['target_column'] : '',
            operation: is_string($specOverride['operation'] ?? null) ? $specOverride['operation'] : '',
            value: $this->toNumericScalar($specOverride['value'] ?? 0),
            clampMin: array_key_exists('clamp_min', $specOverride) && $specOverride['clamp_min'] !== null
                ? $this->toNumericScalar($specOverride['clamp_min'])
                : null,
            clampMax: array_key_exists('clamp_max', $specOverride) && $specOverride['clamp_max'] !== null
                ? $this->toNumericScalar($specOverride['clamp_max'])
                : null,
            scopeApplication: is_string($specOverride['scope_application'] ?? null) ? $specOverride['scope_application'] : 'active_view',
            scopePatch: $scopePatch,
            groupBy: is_string($specOverride['group_by'] ?? null) && trim($specOverride['group_by']) !== ''
                ? $specOverride['group_by']
                : null,
            scenarioLabel: is_string($specOverride['scenario_label'] ?? null) ? $specOverride['scenario_label'] : '',
            explanation: '',
            confidence: 1.0,
            ambiguities: [],
            usage: null,
            model: null,
        );
    }

    private function toNumericScalar(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '' && is_numeric($trimmed)) {
                if (preg_match('/^-?\d+$/', $trimmed) === 1) {
                    $asInt = (int) $trimmed;

                    if ((string) $asInt === ltrim($trimmed, '+') || ($trimmed[0] === '-' && (string) $asInt === $trimmed)) {
                        return $asInt;
                    }
                }

                return (float) $trimmed;
            }
        }

        return NAN;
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
        int $historyTurnCount = 0,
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
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'rate_limited', $request, $historyTurnCount);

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
     * @param  list<AiConversationTurn>  $history
     * @param  list<string>  $allowedResponseLocales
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
        string $intent = 'auto',
        ?string $currentDate = null,
        array $history = [],
        bool $multiLanguage = false,
        string $responseLocaleMode = 'table_locale',
        ?string $effectiveResponseLocale = null,
        array $allowedResponseLocales = [],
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

        if ($intent !== 'auto') {
            $components['intent'] = $intent;
        }

        if ($currentDate !== null && $currentDate !== '') {
            $components['current_date'] = $currentDate;
        }

        if ($history !== []) {
            $components['history_hash'] = $this->resolveHistorySanitizer()->hashHistory($history);
        }

        if ($multiLanguage) {
            $components['multi_language'] = true;
            $components['response_locale_mode'] = $responseLocaleMode;
            $components['effective_response_locale'] = $effectiveResponseLocale ?? 'auto';
            $components['allowed_response_locales'] = $allowedResponseLocales;
        }

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $snapshotArray
     * @param  list<array<string, mixed>>  $sampleRows
     * @param  list<string>  $allowedResponseLocales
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
        bool $multiLanguage = false,
        string $responseLocaleMode = 'table_locale',
        ?string $effectiveResponseLocale = null,
        array $allowedResponseLocales = [],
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

        if ($multiLanguage) {
            $components['multi_language'] = true;
            $components['response_locale_mode'] = $responseLocaleMode;
            $components['effective_response_locale'] = $effectiveResponseLocale ?? 'auto';
            $components['allowed_response_locales'] = $allowedResponseLocales;
        }

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $sanitizedUiState
     * @param  array<string, mixed>  $viewContextArray
     */
    private function buildSavedViewCacheKey(
        AbstractTable $table,
        string $driverName,
        string $schemaHash,
        string $prompt,
        string $actorId,
        array $currentState,
        array $sanitizedUiState,
        array $viewContextArray,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $stateForHash = $currentState;
        unset($stateForHash['now']);

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'saved_views',
            'driver' => $driverName,
            'actor_schema_hash' => $schemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'actor_id' => $actorId,
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prompt' => $prompt,
            'active_view_id' => $viewContextArray['active_view_id'] ?? null,
            'current_state_hash' => hash('sha256', json_encode($stateForHash, JSON_THROW_ON_ERROR)),
            'current_ui_hash' => hash('sha256', json_encode($sanitizedUiState, JSON_THROW_ON_ERROR)),
            'actor_views_fingerprint' => hash('sha256', json_encode($viewContextArray, JSON_THROW_ON_ERROR)),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function resolveTargetResponseLocale(
        AiConfig $aiConfig,
        AiTableSchema $schema,
        ?string $rawResponseLocale,
    ): array {
        $allowlist = $aiConfig->getAllowedResponseLocales();
        $fallbackLocale = Bcp47Locale::resolveAllowedFallback($schema->locale, $allowlist);

        if ($aiConfig->getResponseLocaleMode() === 'table_locale') {
            return [$fallbackLocale, $fallbackLocale];
        }

        if ($rawResponseLocale === null || trim($rawResponseLocale) === '') {
            return [null, $fallbackLocale];
        }

        $normalizedClient = Bcp47Locale::normalize($rawResponseLocale);
        $target = ($normalizedClient !== null && Bcp47Locale::matchesAllowlist($normalizedClient, $allowlist))
            ? $normalizedClient
            : $fallbackLocale;

        return [$target, $fallbackLocale];
    }

    /**
     * @return array{0: string, 1: 'ltr'|'rtl'}
     */
    private function resolveEffectiveResponseLocaleAndDir(
        AiConfig $aiConfig,
        AiTableSchema $schema,
        ?string $requestedTargetLocale,
        string $fallbackLocale,
        ?string $driverResponseLocale,
    ): array {
        $tableLocale = Bcp47Locale::normalize($schema->locale) ?? 'en';
        $allowlist = $aiConfig->getAllowedResponseLocales();

        if ($aiConfig->getResponseLocaleMode() === 'table_locale') {
            $effectiveLocale = $fallbackLocale;
        } else {
            $normalizedDriver = Bcp47Locale::normalize($driverResponseLocale);
            $effectiveLocale = ($normalizedDriver !== null && Bcp47Locale::matchesAllowlist($normalizedDriver, $allowlist))
                ? $normalizedDriver
                : ($requestedTargetLocale ?? $fallbackLocale);
        }

        $effectiveDir = $effectiveLocale === $tableLocale
            ? ($schema->tableDirection === 'rtl' ? 'rtl' : 'ltr')
            : Bcp47Locale::direction($effectiveLocale);

        return [$effectiveLocale, $effectiveDir];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $activeState
     */
    private function buildOutlierCacheKey(
        AbstractTable $table,
        string $actorId,
        string $driverName,
        ?string $model,
        string $schemaHash,
        ?string $prompt,
        array $activeState,
        string $profileFingerprint,
        string $locale,
        string $timezone,
        Request $request,
    ): string {
        $canonicalState = $this->canonicalizeForHash($activeState);

        $components = [
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'outlier_investigation',
            'actor_id' => $actorId,
            'driver' => $driverName,
            'model' => $model,
            'actor_schema_hash' => $schemaHash,
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $this->canonicalizeForHash($table->context()->routeParameters()),
            'prompt' => $prompt,
            'active_state_hash' => hash('sha256', json_encode($canonicalState, JSON_THROW_ON_ERROR)),
            'profile_fingerprint' => $profileFingerprint,
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     */
    private function buildWhatIfCacheKey(
        AbstractTable $table,
        string $driverName,
        string $schemaHash,
        string $catalogHash,
        string $prompt,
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
            'capability' => 'what_if_spec',
            'driver' => $driverName,
            'actor_schema_hash' => $schemaHash,
            'catalog_hash' => $catalogHash,
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'prompt' => $prompt,
            'context_state_hash' => hash('sha256', json_encode($stateForHash, JSON_THROW_ON_ERROR)),
            'locale' => $locale,
            'timezone' => $timezone,
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    private function resolvePreferenceManager(): ?PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : null;
    }

    private function resolveSavedViewProposalValidator(): AiSavedViewProposalValidator
    {
        if ($this->savedViewProposalValidator !== null) {
            return $this->savedViewProposalValidator;
        }

        $container = Container::getInstance();

        if ($container->bound(AiSavedViewProposalValidator::class)) {
            return $container->make(AiSavedViewProposalValidator::class);
        }

        return new AiSavedViewProposalValidator($this->proposalValidator, $this->resolvePreferenceManager());
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function actorHasEditableSavedView(
        PreferenceStore $store,
        ?PreferenceManager $preferenceManager,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        foreach ($store->listViews($request, $table->name()) as $view) {
            $canEdit = $preferenceManager !== null
                ? $preferenceManager->canEditView($view, $request, $config)
                : $view->canEdit;

            if ($canEdit && ! ($view->isLocked && ! $config->canManageLockedViews($request))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function canonicalizeForHash(array $value): array
    {
        $normalized = [];

        foreach ($value as $k => $v) {
            if ($k === 'now') {
                continue;
            }

            $normalized[$k] = is_array($v) ? $this->canonicalizeForHash($v) : $v;
        }

        if (! array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeWhatIfDriverResponseForCache(AiWhatIfSimulationDriverResponse $response): array
    {
        return [
            'target_column' => $response->targetColumn,
            'operation' => $response->operation,
            'value' => $response->value,
            'clamp_min' => $response->clampMin,
            'clamp_max' => $response->clampMax,
            'scope_application' => $response->scopeApplication,
            'scope_patch' => $response->scopePatch,
            'group_by' => $response->groupBy,
            'scenario_label' => $response->scenarioLabel,
            'explanation' => $response->explanation,
            'confidence' => $response->confidence,
            'ambiguities' => $response->ambiguities,
            'model' => $response->model,
        ];
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedWhatIfDriverResponse(array $cachedPayload): AiWhatIfSimulationDriverResponse
    {
        /** @var array<string, mixed> $scopePatch */
        $scopePatch = is_array($cachedPayload['scope_patch'] ?? null) ? $cachedPayload['scope_patch'] : [];
        /** @var list<string> $ambiguities */
        $ambiguities = is_array($cachedPayload['ambiguities'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['ambiguities']))
            : [];

        return new AiWhatIfSimulationDriverResponse(
            targetColumn: is_string($cachedPayload['target_column'] ?? null) ? $cachedPayload['target_column'] : '',
            operation: is_string($cachedPayload['operation'] ?? null) ? $cachedPayload['operation'] : '',
            value: $this->toNumericScalar($cachedPayload['value'] ?? 0),
            clampMin: array_key_exists('clamp_min', $cachedPayload) && $cachedPayload['clamp_min'] !== null
                ? $this->toNumericScalar($cachedPayload['clamp_min'])
                : null,
            clampMax: array_key_exists('clamp_max', $cachedPayload) && $cachedPayload['clamp_max'] !== null
                ? $this->toNumericScalar($cachedPayload['clamp_max'])
                : null,
            scopeApplication: is_string($cachedPayload['scope_application'] ?? null) ? $cachedPayload['scope_application'] : 'active_view',
            scopePatch: $scopePatch,
            groupBy: is_string($cachedPayload['group_by'] ?? null) && $cachedPayload['group_by'] !== '' ? $cachedPayload['group_by'] : null,
            scenarioLabel: is_string($cachedPayload['scenario_label'] ?? null) ? $cachedPayload['scenario_label'] : '',
            explanation: is_string($cachedPayload['explanation'] ?? null) ? $cachedPayload['explanation'] : '',
            confidence: is_numeric($cachedPayload['confidence'] ?? null) ? (float) $cachedPayload['confidence'] : 1.0,
            ambiguities: $ambiguities,
            usage: null,
            model: is_string($cachedPayload['model'] ?? null) ? $cachedPayload['model'] : null,
        );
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
            viewOptions: is_array($rawState['view_options'] ?? null) ? $rawState['view_options'] : [],
        );
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedProposal(array $cachedPayload, string $schemaHash, bool $multiLanguage = false): AiQueryProposal
    {
        /** @var array<string, mixed> $rawState */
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

        $cachedResponseLocale = $multiLanguage && is_string($cachedPayload['response_locale'] ?? null)
            ? Bcp47Locale::normalize($cachedPayload['response_locale'])
            : null;
        $cachedResponseDir = $cachedResponseLocale !== null
            ? (($cachedPayload['response_dir'] ?? null) === 'rtl' ? 'rtl' : (($cachedPayload['response_dir'] ?? null) === 'ltr' ? 'ltr' : Bcp47Locale::direction($cachedResponseLocale)))
            : null;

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
            responseLocale: $cachedResponseLocale,
            responseDir: $cachedResponseDir,
            prefill: $this->hydrateCachedPrefill($cachedPayload['prefill'] ?? null),
        );
    }

    private function hydrateCachedPrefill(mixed $rawPrefill): ?AiWorkflowPrefill
    {
        if (! is_array($rawPrefill)) {
            return null;
        }

        $kind = is_string($rawPrefill['kind'] ?? null) ? $rawPrefill['kind'] : '';
        /** @var list<array{key: string, label: string, value_label: string}> $chips */
        $chips = is_array($rawPrefill['chips'] ?? null) ? array_values($rawPrefill['chips']) : [];

        if ($kind === 'export' && is_array($rawPrefill['export'] ?? null)) {
            $e = $rawPrefill['export'];

            return new AiWorkflowPrefill(
                kind: 'export',
                chips: $chips,
                export: new AiExportPrefill(
                    format: (string) ($e['format'] ?? 'csv'),
                    scope: (string) ($e['scope'] ?? 'filtered'),
                    columns: is_array($e['columns'] ?? null) ? array_values(array_map('strval', $e['columns'])) : null,
                    xlsxLayout: is_string($e['xlsx_layout'] ?? null) ? $e['xlsx_layout'] : null,
                ),
            );
        }

        if ($kind === 'schedule' && is_array($rawPrefill['schedule'] ?? null)) {
            $s = $rawPrefill['schedule'];
            /** @var array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int} $cadence */
            $cadence = is_array($s['cadence'] ?? null) ? $s['cadence'] : ['preset' => 'daily', 'minute' => 0];
            /** @var list<string> $recipients */
            $recipients = is_array($s['recipients'] ?? null) ? array_values(array_map('strval', $s['recipients'])) : ['self'];

            return new AiWorkflowPrefill(
                kind: 'schedule',
                chips: $chips,
                schedule: new AiSchedulePrefill(
                    name: is_string($s['name'] ?? null) ? $s['name'] : null,
                    format: (string) ($s['format'] ?? 'csv'),
                    columns: is_array($s['columns'] ?? null) ? array_values(array_map('strval', $s['columns'])) : null,
                    cadence: $cadence,
                    timezone: (string) ($s['timezone'] ?? 'UTC'),
                    channel: (string) ($s['channel'] ?? 'mail'),
                    recipients: $recipients,
                ),
            );
        }

        if ($kind === 'alert' && is_array($rawPrefill['alert'] ?? null)) {
            $a = $rawPrefill['alert'];
            /** @var array{metric: string, operator: string, threshold: float|int, only_on_state_change: bool, notify_on_recovery: bool, cooldown_minutes: int} $condition */
            $condition = is_array($a['condition'] ?? null) ? $a['condition'] : [];
            /** @var array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int} $cadence */
            $cadence = is_array($a['cadence'] ?? null) ? $a['cadence'] : ['preset' => 'hourly', 'minute' => 0];
            /** @var list<string> $recipients */
            $recipients = is_array($a['recipients'] ?? null) ? array_values(array_map('strval', $a['recipients'])) : ['self'];

            return new AiWorkflowPrefill(
                kind: 'alert',
                chips: $chips,
                alert: new AiAlertPrefill(
                    name: is_string($a['name'] ?? null) ? $a['name'] : null,
                    condition: $condition,
                    cadence: $cadence,
                    timezone: (string) ($a['timezone'] ?? 'UTC'),
                    channel: (string) ($a['channel'] ?? 'mail'),
                    recipients: $recipients,
                ),
            );
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedSavedViewProposal(array $cachedPayload, string $schemaHash): AiSavedViewProposal
    {
        $rawBlocked = is_array($cachedPayload['blocked_target'] ?? null) ? $cachedPayload['blocked_target'] : null;
        $blockedTarget = null;

        if ($rawBlocked !== null && is_string($rawBlocked['view_id'] ?? null) && is_string($rawBlocked['name'] ?? null) && is_string($rawBlocked['reason'] ?? null)) {
            $reason = in_array($rawBlocked['reason'], ['preset', 'locked', 'not_owner'], true)
                ? $rawBlocked['reason']
                : 'not_owner';
            $blockedTarget = [
                'view_id' => $rawBlocked['view_id'],
                'name' => $rawBlocked['name'],
                'reason' => $reason,
            ];
        }

        $rawPermissions = is_array($cachedPayload['permissions'] ?? null) ? $cachedPayload['permissions'] : [];
        $rawQuota = is_array($cachedPayload['quota'] ?? null) ? $cachedPayload['quota'] : [];

        return new AiSavedViewProposal(
            proposalId: (string) Str::ulid(),
            schemaHash: is_string($cachedPayload['schema_hash'] ?? null) ? $cachedPayload['schema_hash'] : $schemaHash,
            operation: ($cachedPayload['operation'] ?? 'create') === 'update' ? 'update' : 'create',
            targetViewId: is_string($cachedPayload['target_view_id'] ?? null) ? $cachedPayload['target_view_id'] : null,
            convertedFromUpdate: (bool) ($cachedPayload['converted_from_update'] ?? false),
            blockedTarget: $blockedTarget,
            duplicateSourceViewId: is_string($cachedPayload['duplicate_source_view_id'] ?? null) ? $cachedPayload['duplicate_source_view_id'] : null,
            name: is_string($cachedPayload['name'] ?? null) ? $cachedPayload['name'] : 'Custom View',
            group: is_string($cachedPayload['group'] ?? null) ? $cachedPayload['group'] : null,
            isShared: (bool) ($cachedPayload['is_shared'] ?? false),
            isDefault: (bool) ($cachedPayload['is_default'] ?? false),
            isPinned: (bool) ($cachedPayload['is_pinned'] ?? false),
            isLocked: (bool) ($cachedPayload['is_locked'] ?? false),
            statePatch: is_array($cachedPayload['state_patch'] ?? null) ? $cachedPayload['state_patch'] : [],
            uiPatch: is_array($cachedPayload['ui_patch'] ?? null) ? $cachedPayload['ui_patch'] : [],
            proposedState: is_array($cachedPayload['proposed_state'] ?? null) ? $cachedPayload['proposed_state'] : [],
            appliedChips: is_array($cachedPayload['applied_chips'] ?? null) ? array_values($cachedPayload['applied_chips']) : [],
            columnChips: is_array($cachedPayload['column_chips'] ?? null) ? array_values($cachedPayload['column_chips']) : [],
            permissions: [
                'can_share' => (bool) ($rawPermissions['can_share'] ?? false),
                'can_lock' => (bool) ($rawPermissions['can_lock'] ?? false),
            ],
            quota: [
                'used' => (int) ($rawQuota['used'] ?? 0),
                'max' => max(1, (int) ($rawQuota['max'] ?? 25)),
                'remaining' => max(0, (int) ($rawQuota['remaining'] ?? 0)),
            ],
            explanation: is_string($cachedPayload['explanation'] ?? null) ? $cachedPayload['explanation'] : '',
            confidence: is_numeric($cachedPayload['confidence'] ?? null) ? (float) $cachedPayload['confidence'] : 1.0,
            ambiguities: is_array($cachedPayload['ambiguities'] ?? null) ? array_values(array_map('strval', $cachedPayload['ambiguities'])) : [],
            droppedFields: is_array($cachedPayload['dropped_fields'] ?? null) ? array_values(array_map('strval', $cachedPayload['dropped_fields'])) : [],
            warnings: is_array($cachedPayload['warnings'] ?? null) ? array_values(array_map('strval', $cachedPayload['warnings'])) : [],
            cached: true,
            usage: null,
        );
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     */
    private function hydrateCachedOutlierResult(array $cachedPayload, string $schemaHash): AiOutlierInvestigationResult
    {
        $cards = [];

        foreach (is_array($cachedPayload['cards'] ?? null) ? $cachedPayload['cards'] : [] as $rawCard) {
            if (! is_array($rawCard)) {
                continue;
            }

            /** @var array<string, mixed> $rawState */
            $rawState = is_array($rawCard['validated_state'] ?? null) ? $rawCard['validated_state'] : [];
            /** @var list<string> $colKeys */
            $colKeys = is_array($rawCard['column_keys'] ?? null) ? array_values(array_map('strval', $rawCard['column_keys'])) : [];
            /** @var array<string, mixed> $patch */
            $patch = is_array($rawCard['patch'] ?? null) ? $rawCard['patch'] : [];
            /** @var list<array{type: string, key: string, label: string, value_label: string}> $chips */
            $chips = is_array($rawCard['applied_chips'] ?? null) ? array_values($rawCard['applied_chips']) : [];

            $cards[] = new AiOutlierInvestigationCard(
                id: is_string($rawCard['id'] ?? null) ? $rawCard['id'] : ('inv_'.(count($cards) + 1)),
                category: is_string($rawCard['category'] ?? null) ? $rawCard['category'] : 'numeric_outlier',
                severity: is_string($rawCard['severity'] ?? null) ? $rawCard['severity'] : 'warning',
                title: is_string($rawCard['title'] ?? null) ? $rawCard['title'] : '',
                explanation: is_string($rawCard['explanation'] ?? null) ? $rawCard['explanation'] : '',
                columnKeys: $colKeys,
                metricBadge: is_string($rawCard['metric_badge'] ?? null) ? $rawCard['metric_badge'] : null,
                estimatedRowCount: is_int($rawCard['estimated_row_count'] ?? null) ? $rawCard['estimated_row_count'] : null,
                estimatedRowCountIsExact: (bool) ($rawCard['estimated_row_count_is_exact'] ?? false),
                confidence: is_numeric($rawCard['confidence'] ?? null) ? (float) $rawCard['confidence'] : 0.5,
                patch: $patch,
                validatedState: $this->hydrateTableQueryState($rawState),
                appliedChips: $chips,
            );
        }

        /** @var list<string> $droppedCards */
        $droppedCards = is_array($cachedPayload['dropped_cards'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['dropped_cards']))
            : [];

        return new AiOutlierInvestigationResult(
            investigationId: (string) Str::ulid(),
            schemaHash: is_string($cachedPayload['schema_hash'] ?? null) ? $cachedPayload['schema_hash'] : $schemaHash,
            status: ($cachedPayload['status'] ?? null) === 'clean' ? 'clean' : 'findings',
            summary: is_string($cachedPayload['summary'] ?? null) ? $cachedPayload['summary'] : '',
            cards: $cards,
            profiledRowCount: is_int($cachedPayload['profiled_row_count'] ?? null) ? $cachedPayload['profiled_row_count'] : null,
            profiledColumnCount: is_int($cachedPayload['profiled_column_count'] ?? null) ? $cachedPayload['profiled_column_count'] : 0,
            profileTruncated: (bool) ($cachedPayload['profile_truncated'] ?? false),
            droppedCards: $droppedCards,
            cached: true,
            generatedAt: is_string($cachedPayload['generated_at'] ?? null)
                ? $cachedPayload['generated_at']
                : CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: null,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $existingValues
     */
    private function buildQuickCreateCacheKey(
        AbstractTable $table,
        string $actorId,
        string $driverName,
        string $schemaHash,
        string $snippet,
        array $existingValues,
        string $mergeMode,
        Request $request,
    ): string {
        $components = [
            'actor_id' => $actorId,
            'tenant' => $this->resolveTenantScope($request),
            'scope' => $table->context()->scopeToken(),
            'route_params' => $table->context()->routeParameters(),
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'capability' => 'quick_create',
            'driver' => $driverName,
            'actor_schema_hash' => $schemaHash,
            'merge_mode' => $mergeMode,
            'snippet_hash' => hash('sha256', $snippet),
            'existing_values_hash' => hash('sha256', json_encode($existingValues, JSON_THROW_ON_ERROR)),
        ];

        return 'tabula:ai:v1:'.sha1(json_encode($components, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $cachedPayload
     * @param  'fill_empty'|'overwrite'  $fallbackMergeMode
     */
    private function hydrateCachedQuickCreateProposal(
        array $cachedPayload,
        string $schemaHash,
        string $fallbackMergeMode,
    ): AiQuickCreateProposal {
        /** @var array<string, mixed> $values */
        $values = is_array($cachedPayload['values'] ?? null) ? $cachedPayload['values'] : [];

        /** @var array<string, AiQuickCreateFieldResult> $fields */
        $fields = [];

        if (is_array($cachedPayload['fields'] ?? null)) {
            foreach ($cachedPayload['fields'] as $fieldName => $rawResult) {
                if (! is_array($rawResult)) {
                    continue;
                }

                $name = is_string($rawResult['field'] ?? null) ? $rawResult['field'] : (string) $fieldName;
                $rawStatus = is_string($rawResult['status'] ?? null) ? $rawResult['status'] : 'unchanged';
                $status = in_array($rawStatus, ['filled', 'needs_review', 'missing_required', 'rejected', 'unchanged'], true)
                    ? $rawStatus
                    : 'unchanged';

                /** @var list<string> $fieldWarnings */
                $fieldWarnings = is_array($rawResult['warnings'] ?? null)
                    ? array_values(array_map('strval', $rawResult['warnings']))
                    : [];
                /** @var list<string> $fieldErrors */
                $fieldErrors = is_array($rawResult['validation_errors'] ?? null)
                    ? array_values(array_map('strval', $rawResult['validation_errors']))
                    : [];

                $fields[$name] = new AiQuickCreateFieldResult(
                    field: $name,
                    label: is_string($rawResult['label'] ?? null) ? $rawResult['label'] : $name,
                    status: $status,
                    value: $rawResult['value'] ?? null,
                    confidence: is_numeric($rawResult['confidence'] ?? null) ? (float) $rawResult['confidence'] : 0.0,
                    sourceExcerpt: is_string($rawResult['source_excerpt'] ?? null) ? $rawResult['source_excerpt'] : null,
                    normalizedNote: is_string($rawResult['normalized_note'] ?? null) ? $rawResult['normalized_note'] : null,
                    warnings: $fieldWarnings,
                    validationErrors: $fieldErrors,
                );
            }
        }

        /** @var array<string, list<string>> $validationErrors */
        $validationErrors = [];
        if (is_array($cachedPayload['validation_errors'] ?? null)) {
            foreach ($cachedPayload['validation_errors'] as $key => $errs) {
                if (is_array($errs)) {
                    $validationErrors[(string) $key] = array_values(array_map('strval', $errs));
                }
            }
        }

        /** @var list<array{field: string, label: string, reason: string}> $missingRequired */
        $missingRequired = [];
        if (is_array($cachedPayload['missing_required_fields'] ?? null)) {
            foreach ($cachedPayload['missing_required_fields'] as $item) {
                if (is_array($item) && is_string($item['field'] ?? null)) {
                    $missingRequired[] = [
                        'field' => $item['field'],
                        'label' => is_string($item['label'] ?? null) ? $item['label'] : $item['field'],
                        'reason' => is_string($item['reason'] ?? null) ? $item['reason'] : '',
                    ];
                }
            }
        }

        /** @var list<string> $droppedFields */
        $droppedFields = is_array($cachedPayload['dropped_fields'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['dropped_fields']))
            : [];
        /** @var list<string> $warnings */
        $warnings = is_array($cachedPayload['warnings'] ?? null)
            ? array_values(array_map('strval', $cachedPayload['warnings']))
            : [];

        $mergeMode = $cachedPayload['merge_mode'] === 'overwrite' ? 'overwrite' : $fallbackMergeMode;

        return new AiQuickCreateProposal(
            proposalId: (string) Str::ulid(),
            schemaHash: is_string($cachedPayload['schema_hash'] ?? null) ? $cachedPayload['schema_hash'] : $schemaHash,
            mergeMode: $mergeMode,
            values: $values,
            fields: $fields,
            validationErrors: $validationErrors,
            missingRequiredFields: $missingRequired,
            droppedFields: $droppedFields,
            warnings: $warnings,
            explanation: is_string($cachedPayload['explanation'] ?? null) ? $cachedPayload['explanation'] : '',
            confidence: is_numeric($cachedPayload['confidence'] ?? null) ? (float) $cachedPayload['confidence'] : 1.0,
            readyToCreate: (bool) ($cachedPayload['ready_to_create'] ?? false),
            cached: true,
            usage: null,
        );
    }

    /**
     * @param  array<string, mixed>  $rawExistingValues
     * @param  array<string, true>  $allowedFieldNames
     * @return array<string, mixed>
     */
    private function sanitizeQuickCreateExistingValues(array $rawExistingValues, array $allowedFieldNames): array
    {
        $clean = [];

        foreach ($rawExistingValues as $rawKey => $value) {
            $key = (string) $rawKey;

            if (in_array($key, ['__proto__', 'constructor', 'prototype'], true) || ! isset($allowedFieldNames[$key])) {
                continue;
            }

            if (is_array($value) || is_object($value)) {
                continue;
            }

            if (is_string($value)) {
                $clean[$key] = $this->stripControlBytes($value);

                continue;
            }

            if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $existingValues
     * @return array<string, mixed>
     */
    private function filterVisibleQuickCreateExistingValues(QuickCreateConfig $quickCreate, array $existingValues): array
    {
        if ($existingValues === []) {
            return [];
        }

        $visible = [];

        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if (! array_key_exists($name, $existingValues)) {
                continue;
            }

            if (! $field->isVisible($existingValues)) {
                continue;
            }

            $visible[$name] = $existingValues[$name];
        }

        return $visible;
    }

    private function resolveQuickCreateValidator(): AiQuickCreateProposalValidator
    {
        if ($this->quickCreateValidator !== null) {
            return $this->quickCreateValidator;
        }

        $container = Container::getInstance();

        return $container->bound(AiQuickCreateProposalValidator::class)
            ? $container->make(AiQuickCreateProposalValidator::class)
            : new AiQuickCreateProposalValidator;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'query'|'summarize'|'import_assist'|'saved_views'|'quick_create'|'outlier_investigation'|'what_if_simulation'  $capability
     * @param  list<string>  $droppedFields
     * @param  'ok'|'empty'|'error'|'rate_limited'  $status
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
        int $historyTurnCount = 0,
        ?string $prefillKind = null,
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
            historyTurnCount: $historyTurnCount,
            prefillKind: $prefillKind,
        ));
    }

    private function resolveHistorySanitizer(): AiHistorySanitizer
    {
        return $this->historySanitizer ?? new AiHistorySanitizer($this->proposalValidator);
    }

    private function sanitizeText(string $text, int $maxLength): string
    {
        return mb_substr(trim($this->stripControlBytes($text)), 0, $maxLength);
    }

    private function stripControlBytes(string $value): string
    {
        return Bcp47Locale::stripUnsafeBidiAndControl($value);
    }
}
