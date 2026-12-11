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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\SelectionConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiActionProposal;
use Tabula\Ai\DTO\AiActionRequest;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiAlertPrefill;
use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageRequest;
use Tabula\Ai\DTO\AiApprovalTriageResult;
use Tabula\Ai\DTO\AiApprovalTriageSnapshot;
use Tabula\Ai\DTO\AiBatchEditRequest;
use Tabula\Ai\DTO\AiBatchEditStagingResult;
use Tabula\Ai\DTO\AiChartProposal;
use Tabula\Ai\DTO\AiClarificationPrompt;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiCompoundProposal;
use Tabula\Ai\DTO\AiConversationTurn;
use Tabula\Ai\DTO\AiDiagnosticIntentDriverResponse;
use Tabula\Ai\DTO\AiDiagnosticIntentRequest;
use Tabula\Ai\DTO\AiDiagnosticResult;
use Tabula\Ai\DTO\AiExportPrefill;
use Tabula\Ai\DTO\AiFormattingProposal;
use Tabula\Ai\DTO\AiFormattingRequest;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiFormulaProposal;
use Tabula\Ai\DTO\AiFormulaRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationCard;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationResult;
use Tabula\Ai\DTO\AiProposalImpactPreview;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiQuickCreateFieldResult;
use Tabula\Ai\DTO\AiQuickCreateProposal;
use Tabula\Ai\DTO\AiQuickCreateRequest;
use Tabula\Ai\DTO\AiRoutedProposalResult;
use Tabula\Ai\DTO\AiRowDrillDownProposal;
use Tabula\Ai\DTO\AiRowDrillDownRule;
use Tabula\Ai\DTO\AiRowPinRule;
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
use Tabula\Ai\DTO\ResolvedApprovalTriageContext;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Formulas\AiFormulaPreviewEvaluator;
use Tabula\Ai\Formulas\AiFormulaProposalValidator;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Ai\Triage\AiApprovalPromptThresholdParser;
use Tabula\Ai\Triage\AiApprovalTriageAggregator;
use Tabula\Ai\Triage\AiApprovalTriageValidator;
use Tabula\Ai\Triage\AiTriageHandoffTokenCodec;
use Tabula\Columns\Column;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\Contracts\ConditionalFormattingAiDriver;
use Tabula\Contracts\DiagnosticsAiDriver;
use Tabula\Contracts\OutlierInvestigationAiDriver;
use Tabula\Contracts\PreferenceStore;
use Tabula\Contracts\SupportsAiQuickCreate;
use Tabula\Contracts\SupportsAiSavedViews;
use Tabula\Contracts\TableAiActionDriver;
use Tabula\Contracts\TableAiApprovalTriageDriver;
use Tabula\Contracts\TableAiBatchEditDriver;
use Tabula\Contracts\TableAiDriver;
use Tabula\Contracts\TableAiFormulaDriver;
use Tabula\Contracts\TableAiSimulationDriver;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Events\TableAiProposalGenerated;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Events\TableAiSchemaFallbackTriggered;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\TableQueryTimeoutException;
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
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Sorting\SortClause;
use Tabula\Support\Bcp47Locale;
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
        private readonly ?AiSavedViewProposalValidator $savedViewProposalValidator = null,
        private readonly ?AiQuickCreateProposalValidator $quickCreateValidator = null,
        private readonly ?AiHistorySanitizer $historySanitizer = null,
        ?AiOutlierProfiler $outlierProfiler = null,
        ?AiOutlierInvestigationValidator $outlierValidator = null,
        private readonly ?AiWhatIfSimulationValidator $whatIfValidator = null,
        private readonly ?AiWhatIfSimulationEngine $whatIfEngine = null,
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
        private readonly ?AiClarificationResolver $clarificationResolver = null,
        private readonly ?AiImpactPreviewResolver $impactPreviewResolver = null,
        private readonly ?AiModelTierResolver $modelTierResolver = null,
        private readonly ?AiProposalFeedbackService $proposalFeedback = null,
        private readonly ?TableAiIntentRouter $intentRouter = null,
    ) {
        $this->outlierProfiler = $outlierProfiler ?? new AiOutlierProfiler($this->engine, $this->sanitizer);
        $this->outlierValidator = $outlierValidator ?? new AiOutlierInvestigationValidator($this->proposalValidator, $this->engine);
    }

    /**
     * Stage-1 intent classification and optional stage-2 per-capability dispatch (FEAT-44).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array{
     *   state?: array<string, mixed>,
     *   ui_state?: array<string, mixed>,
     *   merge_mode?: string|null,
     *   existing_rules?: array<mixed>,
     *   selected_row_keys?: list<string>,
     *   context_row_key?: string|null,
     *   diagnostics?: array<string, mixed>,
     *   force_refresh?: bool,
     *   active_view_id?: string|null,
     *   current_views?: array<mixed>,
     *   history?: list<array{prompt: string, applied_explanation?: string|null}>
     * }  $options
     */
    public function routeIntent(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $options = [],
    ): AiRoutedProposalResult {
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        $router = $this->resolveIntentRouter();
        $route = $router->route($table, $config, $aiConfig, $request, $prompt, $options);
        $routeModel = $route->model ?? $this->resolveModelFor($aiConfig, 'intent_routing', $driverName);
        $routeTier = $this->resolveModelTierName($aiConfig, 'intent_routing');

        if ($route->routedBy === 'driver') {
            $this->dispatchProposalTelemetry(
                table: $table,
                aiConfig: $aiConfig,
                request: $request,
                capability: 'intent_routing',
                driverName: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                startHrTime: $start,
                usage: $route->usage,
                actualModel: $routeModel,
                driverResponse: $route,
                historyTurnCount: count(is_array($options['history'] ?? null) ? $options['history'] : []),
            );
        }

        if ($route->dispatch === 'client') {
            $this->dispatchEvent(
                table: $table,
                capability: 'intent_routing',
                driver: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                cacheHit: false,
                startHrTime: $start,
                droppedFields: [],
                usage: $route->usage,
                status: 'ok',
                request: $request,
                aiConfig: $aiConfig,
                modelName: $routeModel,
                modelTier: $routeTier,
                explicitModel: true,
            );

            return new AiRoutedProposalResult(route: $route);
        }

        $accepted = array_slice($route->capabilities, 0, $aiConfig->getIntentRoutingMaxCapabilities());
        $proposals = [];
        $partialFailures = [];
        $primaryException = null;

        /** @var array<string, mixed> $state */
        $state = is_array($options['state'] ?? null) ? $options['state'] : [];
        /** @var array<string, mixed> $uiState */
        $uiState = is_array($options['ui_state'] ?? null) ? $options['ui_state'] : [];
        $mergeMode = is_string($options['merge_mode'] ?? null) ? $options['merge_mode'] : null;
        /** @var array<mixed> $existingRules */
        $existingRules = is_array($options['existing_rules'] ?? null) ? $options['existing_rules'] : [];
        /** @var list<string> $selectedRowKeys */
        $selectedRowKeys = is_array($options['selected_row_keys'] ?? null)
            ? array_values(array_map('strval', $options['selected_row_keys']))
            : [];
        $contextRowKey = is_string($options['context_row_key'] ?? null) ? $options['context_row_key'] : null;
        /** @var array<string, mixed> $diagnostics */
        $diagnostics = is_array($options['diagnostics'] ?? null) ? $options['diagnostics'] : [];
        $forceRefresh = (bool) ($options['force_refresh'] ?? false);
        $activeViewId = is_string($options['active_view_id'] ?? null) ? $options['active_view_id'] : null;
        /** @var list<array{id: string, name: string, group?: string|null}> $currentViews */
        $currentViews = is_array($options['current_views'] ?? null) ? array_values($options['current_views']) : [];
        /** @var array<mixed> $history */
        $history = is_array($options['history'] ?? null) ? $options['history'] : [];

        $liveCapabilities = $router->capabilities($table, $config, $aiConfig, $request, $options, fresh: true);

        foreach ($accepted as $index => $token) {
            if (! isset($liveCapabilities[$token])) {
                $ex = UnauthorizedMessageResolver::exception($request, $this->routedCapabilityActionLabel($token));

                if ($index === 0) {
                    $primaryException ??= $ex;
                }

                $partialFailures[] = [
                    'capability' => $token,
                    'status' => 403,
                    'code' => 'unauthorized',
                    'message' => $ex->getMessage(),
                ];

                continue;
            }

            try {
                $proposals[$token] = match ($token) {
                    'query' => $this->normalizeRoutedQueryPayload(
                        $this->query(
                            $table,
                            $config,
                            $aiConfig,
                            $request,
                            $prompt,
                            $state,
                            $mergeMode,
                            $uiState,
                            ['top' => [], 'bottom' => []],
                            null,
                            $history,
                            'auto',
                        )->toArray(),
                    ),
                    'conditional_formatting' => $this->proposeFormattingRules(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $existingRules,
                        $mergeMode,
                    )->toArray(),
                    'action' => $this->proposeAction(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $state,
                        $contextRowKey,
                    )->toArray(),
                    'batch_edits' => $this->stageBatchEdits(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $state,
                        $selectedRowKeys,
                    )->toArray(),
                    'formula' => $this->authorFormula(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $state,
                    )->toArray(),
                    'saved_view' => $this->proposeSavedView(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $activeViewId,
                        $state,
                        $uiState,
                        $currentViews,
                    )->toWireArray(),
                    'quick_create' => $this->normalizeRoutedQuickCreatePayload(
                        $this->quickCreatePrefill(
                            $table,
                            $config,
                            $aiConfig,
                            $request,
                            $prompt,
                            [],
                            in_array($mergeMode, ['fill_empty', 'overwrite'], true) ? $mergeMode : null,
                        )->toArray(),
                    ),
                    'summarize' => $this->summarize(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $state,
                        $prompt,
                    ),
                    'investigate' => $this->investigateOutliers(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $state,
                        $prompt,
                    )->toArray(),
                    'approval_triage' => $this->triageApprovals(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $state,
                        $forceRefresh,
                    )->toArray(),
                    'diagnose' => $this->diagnose(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        array_merge([
                            'prompt' => $prompt,
                            'state' => $state,
                            'row_keys' => array_slice($selectedRowKeys, 0, $aiConfig->getDiagnosticsMaxRowKeys()),
                        ], $diagnostics),
                    )->toArray(),
                    'what_if' => $this->simulateWhatIf(
                        $table,
                        $config,
                        $aiConfig,
                        $request,
                        $prompt,
                        $state,
                    )->toArray(),
                };
            } catch (AiRateLimitException|AiTokenBudgetExceededException|AiDriverUnavailableException $e) {
                throw $e;
            } catch (AiProposalException $e) {
                if ($index === 0) {
                    $primaryException ??= $e;
                }

                $partialFailures[] = [
                    'capability' => $token,
                    'status' => $e->httpStatus,
                    'code' => $e->errorCode,
                    'message' => $this->translatedPartialFailureMessage($e->errorCode, $request, $token),
                ];
            } catch (ValidationException $e) {
                if ($index === 0) {
                    $primaryException ??= $e;
                }

                $partialFailures[] = [
                    'capability' => $token,
                    'status' => 422,
                    'code' => 'validation_failed',
                    'message' => trans('tabula::tabula.errors.validation_failed'),
                ];
            } catch (NotFoundHttpException $e) {
                if ($index === 0) {
                    $primaryException ??= $e;
                }

                $partialFailures[] = [
                    'capability' => $token,
                    'status' => 404,
                    'code' => 'not_found',
                    'message' => trans('tabula::tabula.errors.not_found'),
                ];
            } catch (AuthorizationException $e) {
                if ($index === 0) {
                    $primaryException ??= $e;
                }

                $partialFailures[] = [
                    'capability' => $token,
                    'status' => 403,
                    'code' => 'unauthorized',
                    'message' => UnauthorizedMessageResolver::resolve($request, $this->routedCapabilityActionLabel($token), $e),
                ];
            } catch (Throwable $e) {
                throw $this->wrapDriverFailure($e, $driverName);
            }
        }

        if ($proposals === [] && $partialFailures !== []) {
            if ($primaryException !== null) {
                throw $primaryException;
            }

            throw AiProposalException::emptyProposal(reason: 'ai_route_empty');
        }

        $this->dispatchEvent(
            table: $table,
            capability: 'intent_routing',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: [],
            usage: $route->usage,
            status: 'ok',
            request: $request,
            aiConfig: $aiConfig,
            modelName: $routeModel,
            modelTier: $routeTier,
            explicitModel: true,
        );

        return new AiRoutedProposalResult(
            route: $route,
            proposals: $proposals,
            partialFailures: $partialFailures,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<string, mixed>|string|null  $rawUiState
     * @param  array{top?: list<string>, bottom?: list<string>}|array<mixed>  $clientPinnedRows
     * @param  array<mixed>  $rawHistory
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
        array|string|null $rawUiState = [],
        array $clientPinnedRows = ['top' => [], 'bottom' => []],
        ?string $rawResponseLocale = null,
        array $rawHistory = [],
        string $intent = 'auto',
        array $clientLinkedTables = [],
        ?string $promptTemplateId = null,
    ): AiQueryProposal {
        $this->guardNotEmbedRequest($request);

        // Support positional calls matching the pre-merge signature where arg #8 was ?string $rawResponseLocale.
        if (is_string($rawUiState) || $rawUiState === null) {
            if (is_string($rawResponseLocale)
                && $intent === 'auto'
                && in_array(strtolower(trim($rawResponseLocale)), ['auto', 'query', 'export', 'schedule', 'alert'], true)
            ) {
                $intent = $rawResponseLocale;
                $rawResponseLocale = $rawUiState;
            } elseif ($rawUiState !== null && $rawResponseLocale === null) {
                $rawResponseLocale = $rawUiState;
            }

            if ($rawHistory === []
                && $clientPinnedRows !== ['top' => [], 'bottom' => []]
                && ! array_key_exists('top', $clientPinnedRows)
                && ! array_key_exists('bottom', $clientPinnedRows)
            ) {
                $rawHistory = $clientPinnedRows;
            }

            $clientPinnedRows = ['top' => [], 'bottom' => []];
            $rawUiState = [];
        }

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

        $schema = $this->sanitizer->buildSchema(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            request: $request,
            queryEnabled: $canQuery,
            compareSettings: $compareSettings,
            intent: $normalizedIntent,
            clientLinkedTables: $clientLinkedTables,
        );

        $initialCapability = $canQuery
            ? 'query'
            : match (true) {
                $canCompareRows && ! $canPinRows => 'compare_rows',
                $canPinRows => 'pin_rows',
                $schema->rowDrillDownEnabled => 'row_drill_down',
                default => 'query',
            };
        $currentImpactState = new TableQueryState;

        if ($aiConfig->allowsDryRunPreview()) {
            if ($rawCurrentState === []) {
                $currentState = [];
                $currentImpactState = $this->normalizeImpactState($table, $config, [], $request);
            } else {
                try {
                    $currentImpactState = $this->requestValidator->validateQueryStateArray(
                        $table,
                        (clone $config)->strictApiValidation(false),
                        $rawCurrentState,
                        $request,
                    );
                    $currentState = $currentImpactState->toArray();
                    unset($currentState['now']);
                } catch (ValidationException) {
                    $currentState = [];
                    $currentImpactState = $this->normalizeImpactState($table, $config, [], $request);
                }
            }
        } else {
            $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        }
        $currentUiState = $this->normalizeUiState($schema, $rawUiState);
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
                capability: $initialCapability,
                driverName: $driverName,
                schemaHash: $schema->schemaHash,
                prompt: $prompt,
                mergeMode: $effectiveMergeMode,
                currentState: $currentState,
                locale: $schema->locale,
                timezone: $schema->timezone,
                request: $request,
                currentUiState: $currentUiState,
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
                $proposal = $this->hydrateCachedProposal(
                    cachedPayload: $cachedPayload,
                    schemaHash: $schema->schemaHash,
                    config: $config,
                    table: $table,
                    request: $request,
                    multiLanguage: $multiLanguage,
                );

                if ($proposal !== null) {
                    return $this->finalizeQueryProposal(
                        table: $table,
                        config: $config,
                        aiConfig: $aiConfig,
                        schema: $schema,
                        proposal: $proposal,
                        request: $request,
                        canQuery: $canQuery,
                        canCompareRows: $canCompareRows,
                        compareSettings: $compareSettings,
                        initialCapability: $initialCapability,
                        driverName: $driverName,
                        modelName: $this->resolveModelFor($aiConfig, $initialCapability, $driverName),
                        actorId: $actorId,
                        promptHash: $promptHash,
                        normalizedPinnedRows: $normalizedPinnedRows,
                        cacheHit: true,
                        usage: null,
                        startHrTime: $start,
                        historyTurnCount: $historyTurnCount,
                        promptTemplateId: $promptTemplateId,
                        currentState: $currentState,
                        prompt: $prompt,
                        currentImpactState: $currentImpactState,
                    );
                }
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, $initialCapability, $actorId, $promptHash, $start, $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId, aiConfig: $aiConfig);
        $this->enforceDailyLimit($table, $aiConfig, $initialCapability, $driverName, $actorId, $promptHash, $start, $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

        $aiCurrentState = $this->sanitizer->sanitizeStateForAi($currentState, $schema, redactSearch: false);

        $aiRequest = new AiQueryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            currentState: $aiCurrentState,
            mergeMode: $effectiveMergeMode,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            currentUiState: $currentUiState,
            pinnedTopCount: count($normalizedPinnedRows['top']),
            pinnedBottomCount: count($normalizedPinnedRows['bottom']),
            responseLocale: $multiLanguage ? $targetLocale : null,
            multiLanguage: $multiLanguage,
            responseLocaleMode: $responseLocaleMode,
            allowedResponseLocales: $allowedResponseLocales,
            history: $history,
            intent: $normalizedIntent,
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: $initialCapability,
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->translateQuery($aiRequest),
            historyTurnCount: $historyTurnCount,
            promptTemplateId: $promptTemplateId,
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
                compareSettings: $compareSettings,
                currentUiState: $currentUiState,
                intent: $normalizedIntent,
                anchorNow: $explicitAnchorNow,
                effectiveResponseLocale: $effectiveResponseLocale,
                effectiveResponseDir: $effectiveResponseDir,
            );
        } catch (AiProposalException $e) {
            $status = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $this->dispatchEvent($table, $initialCapability, $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        $resolvedModel = $driverResponse->model ?? $this->resolveModelFor($aiConfig, $initialCapability, $driverName);

        $finalized = $this->finalizeQueryProposal(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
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
            usage: $effectiveUsage ?? $proposal->usage,
            startHrTime: $start,
            historyTurnCount: $historyTurnCount,
            promptTemplateId: $promptTemplateId,
            rawClarifications: $driverResponse->proposedClarifications,
            currentState: $currentState,
            prompt: $prompt,
            currentImpactState: $currentImpactState,
        );

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $finalized->toCacheArray(), now()->addSeconds($cacheTtl));
        }

        return $finalized;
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
        $this->guardNotEmbedRequest($request);

        if (! $aiConfig->allowsSavedViews()
            || ! $config->allowsSavedViews()
            || $config->getPreferenceDriver() === 'null') {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (($config->getPreferenceDriver() === 'database' && $request->user() === null)
            || ! PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'use AI saved views');
        }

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

        $formattingSchema = null;

        if ($viewContext->allowFormattingRules && $this->formattingSchemaBuilder !== null) {
            try {
                $builtFormatting = $this->formattingSchemaBuilder->build($table, $config, $aiConfig, $request);

                if ($builtFormatting->fields !== []) {
                    $formattingSchema = $builtFormatting;
                }
            } catch (NotFoundHttpException) {
                $formattingSchema = null;
            }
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
                formattingSchemaHash: $formattingSchema?->schemaHash,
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
                    proposalId: $proposal->proposalId,
                    aiConfig: $aiConfig,
                );

                return $proposal;
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, 'saved_views', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

        if (! $driver instanceof SupportsAiSavedViews) {
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'saved_views',
                model: $this->resolveDriverModel($driverName),
            );
        }

        $this->enforceDailyLimit($table, $aiConfig, 'saved_views', $driverName, $actorId, $promptHash, $start, $request);

        $aiCurrentState = $this->sanitizer->sanitizeStateForAi($currentState, $schema, redactSearch: false);

        $aiRequest = new AiSavedViewRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            currentState: $aiCurrentState,
            currentUiState: $sanitizedUiState,
            viewContext: $viewContext,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            formattingSchema: $formattingSchema,
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'saved_views',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->proposeSavedView($aiRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'saved_views', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request);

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
            usage: $effectiveUsage ?? $proposal->usage,
            status: 'ok',
            request: $request,
            proposalId: $proposal->proposalId,
            aiConfig: $aiConfig,
            modelName: $driverResponse->model ?? $this->resolveModelFor($aiConfig, 'saved_views', $driverName),
            modelTier: $this->resolveModelTierName($aiConfig, 'saved_views'),
            explicitModel: true,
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
        $this->guardNotEmbedRequest($request);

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
     * @param  array{top: list<string>, bottom: list<string>}  $normalizedPinnedRows
     * @param  list<array<string, mixed>>|null  $rawClarifications
     * @param  array<string, mixed>  $currentState
     */
    private function finalizeQueryProposal(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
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
        int $historyTurnCount = 0,
        ?string $promptTemplateId = null,
        ?array $rawClarifications = null,
        array $currentState = [],
        ?string $prompt = null,
        TableQueryState $currentImpactState = new TableQueryState,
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
                historyTurnCount: $historyTurnCount,
                promptTemplateId: $promptTemplateId,
            );
        }

        if ($proposal->rowPinRule !== null && $schema->pinRowsEnabled) {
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

        if ($cacheHit) {
            if (! $schema->clarificationChipsEnabled || ! $aiConfig->allowsClarificationChips()) {
                $proposal = $proposal->withClarifications([]);
            }
        } else {
            $dropped = $proposal->droppedFields;
            $ambiguities = $proposal->ambiguities;
            $clarifications = $this->clarificationResolver()->resolve(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                proposal: $proposal,
                rawClarifications: $rawClarifications,
                request: $request,
                droppedFields: $dropped,
                currentState: $currentState,
                prompt: $prompt,
                ambiguities: $ambiguities,
            );
            $proposal = $proposal->withClarifications($clarifications, $dropped, $ambiguities);
        }

        if ($aiConfig->allowsDryRunPreview()) {
            try {
                $impactPreview = $this->resolveImpactPreviewResolver()->forQuery(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    proposedState: $proposal->validatedState,
                    currentState: $currentImpactState,
                    schemaHash: $schema->schemaHash,
                    request: $request,
                );
            } catch (Throwable $e) {
                Log::debug('Tabula AI impact preview failed for query proposal.', [
                    'table' => $table::class,
                    'exception' => $e->getMessage(),
                ]);
                $impactPreview = AiProposalImpactPreview::unavailable('query', 'count_failed');
            }

            $proposal = $proposal->withImpactPreview($impactPreview);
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
            historyTurnCount: $historyTurnCount,
            prefillKind: $proposal->prefill?->kind,
            promptTemplateId: $promptTemplateId,
            proposalId: $proposal->proposalId,
            aiConfig: $aiConfig,
            modelName: $modelName,
            modelTier: $this->resolveModelTierName($aiConfig, $initialCapability),
            explicitModel: true,
        );

        return $proposal;
    }

    private function resolveQueryCapability(
        AiQueryProposal $proposal,
        bool $canQuery,
        string $initialCapability,
    ): string {
        if ($proposal->patch === []
            && $proposal->uiPatch === []
            && $proposal->prefill === null
            && $proposal->compareRowsRule !== null
            && $proposal->rowPinRule === null
            && $proposal->rowDrillDownRule === null
            && $proposal->chartProposal === null
        ) {
            return 'compare_rows';
        }

        if ($proposal->patch === []
            && $proposal->uiPatch === []
            && $proposal->prefill === null
            && $proposal->rowPinRule !== null
            && $proposal->compareRowsRule === null
            && $proposal->rowDrillDownRule === null
            && $proposal->chartProposal === null
        ) {
            return 'pin_rows';
        }

        if ($proposal->patch === []
            && $proposal->uiPatch === []
            && $proposal->prefill === null
            && $proposal->chartProposal !== null
            && $proposal->compareRowsRule === null
            && $proposal->rowPinRule === null
            && $proposal->rowDrillDownRule === null
        ) {
            return 'chart_composer';
        }

        if ($proposal->patch === []
            && $proposal->uiPatch === []
            && $proposal->prefill === null
            && $proposal->rowDrillDownRule !== null
            && $proposal->compareRowsRule === null
            && $proposal->rowPinRule === null
            && $proposal->chartProposal === null
        ) {
            return 'row_drill_down';
        }

        if (! $canQuery && $proposal->compareRowsRule !== null) {
            return 'compare_rows';
        }

        if (! $canQuery && $proposal->rowPinRule !== null) {
            return 'pin_rows';
        }

        if (! $canQuery && $proposal->rowDrillDownRule !== null) {
            return 'row_drill_down';
        }

        if (! $canQuery && $proposal->chartProposal !== null) {
            return 'chart_composer';
        }

        if (! $canQuery && $proposal->prefill !== null) {
            return "{$proposal->prefill->kind}_prefill";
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
        ?string $rawResponseLocale = null,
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
        $driver = $this->resolveNonNullDriver($driverName, $table, 'summarize', $actorId, $promptHash, $start, $request, promptTemplateId: $promptTemplateId, aiConfig: $aiConfig);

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
                $this->dispatchEvent($table, 'summarize', $driverName, $actorId, $promptHash, false, $start, [], null, 'budget_exceeded', $request, promptTemplateId: $promptTemplateId);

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
                    promptTemplateId: $promptTemplateId,
                );

                return $cached;
            }
        }

        $this->enforceDailyLimit($table, $aiConfig, 'summarize', $driverName, $actorId, $promptHash, $start, $request, promptTemplateId: $promptTemplateId);

        $aiActiveState = $this->sanitizer->sanitizeStateForAi($state->toArray(), $schema, redactSearch: true);

        $summaryRequest = new AiSummaryRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            activeState: $aiActiveState,
            aggregates: $snapshot,
            sampleRows: $sampleRows,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            responseLocale: $multiLanguage ? $targetLocale : null,
            multiLanguage: $multiLanguage,
            responseLocaleMode: $responseLocaleMode,
            allowedResponseLocales: $allowedResponseLocales,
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
            throw UnauthorizedMessageResolver::exception($request, 'import data');
        }

        $metadata = $this->importPreviewService->readMetadata($importToken);

        if ($metadata === null || ($metadata['table_name'] ?? null) !== $table->name()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($metadata['owner_id'] ?? null) !== $actorId) {
            throw UnauthorizedMessageResolver::exception($request, 'import data');
        }

        $importRequest = $this->sanitizer->buildImportAssistRequest($table->name(), $importConfig, $aiConfig, $metadata, $request);
        $promptHash = hash('sha256', json_encode([
            'token' => $importToken,
            'headers' => $importRequest->headers,
        ], JSON_THROW_ON_ERROR));

        $driverName = $this->aiManager->resolveDriverName($config);
        $driver = $this->resolveNonNullDriver($driverName, $table, 'import_assist', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);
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
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $prompt = ($rawPrompt !== null && trim($this->stripControlBytes($rawPrompt)) !== '')
            ? $this->sanitizePrompt($rawPrompt, $aiConfig, required: false)
            : null;
        $promptHash = hash('sha256', $prompt ?? '');
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        // Fail fast before executing distribution profiling SQL when driver is unconfigured or lacks capability.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'outlier_investigation', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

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

        $aiActiveState = $this->sanitizer->sanitizeStateForAi($activeState, $schema, redactSearch: true);
        unset($aiActiveState['page'], $aiActiveState['per_page']);

        $investigationRequest = new AiOutlierInvestigationRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            activeState: $aiActiveState,
            profile: $profile,
            maxCards: $aiConfig->getOutlierMaxCards(),
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'outlier_investigation',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $investigationRequest,
            driverCall: static fn (): mixed => $driver->investigateOutliers($investigationRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        } catch (TableQueryTimeoutException $e) {
            $this->dispatchEvent($table, 'outlier_investigation', $driverName, $actorId, $promptHash, false, $start, [], $effectiveUsage ?? $driverResponse->usage, 'error', $request);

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
            usage: $effectiveUsage ?? $result->usage,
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
        $this->guardNotEmbedRequest($request);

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

        $driver = $this->resolveNonNullSimulationDriver($driverName, $table, $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);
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

        $aiCurrentState = $this->sanitizer->sanitizeStateForAi($currentState, $schema, redactSearch: false);

        $simRequest = new AiWhatIfSimulationRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            catalog: $catalog,
            currentState: $aiCurrentState,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'what_if_simulation',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $simRequest,
            driverCall: static fn (): mixed => $driver->proposeWhatIfSimulation($simRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, 'error', $request);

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
            usage: $effectiveUsage ?? $result->usage,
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
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $snippet = $this->sanitizeQuickCreateSnippet($rawSnippet, $aiConfig);
        $promptHash = hash('sha256', $snippet);
        $actorId = $this->actorResolver->resolve($request);

        $quickCreate = $table->quickCreate();

        if (! $quickCreate instanceof QuickCreateConfig || $quickCreate->getFields() === []) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeQuickCreate($quickCreate, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'use AI quick create');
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
        $driver = $this->resolveNonNullDriver($driverName, $table, 'quick_create', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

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
                    proposalId: $proposal->proposalId,
                    aiConfig: $aiConfig,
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

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'quick_create',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->extractQuickCreateFields($aiRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'quick_create', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request);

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
            usage: $effectiveUsage ?? $proposal->usage,
            status: 'ok',
            request: $request,
            proposalId: $proposal->proposalId,
            aiConfig: $aiConfig,
            modelName: $driverResponse->model ?? $this->resolveModelFor($aiConfig, 'quick_create', $driverName),
            modelTier: $this->resolveModelTierName($aiConfig, 'quick_create'),
            explicitModel: true,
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

        // Scrub high-risk credential/token/SSN/card patterns while preserving emails and names needed for field extraction.
        $clean = (string) preg_replace(AiSchemaSanitizer::PII_TOKEN_REGEX, '[REDACTED_TOKEN]', $clean);
        $clean = (string) preg_replace(AiSchemaSanitizer::PII_SSN_REGEX, '[REDACTED_SSN]', $clean);
        $clean = (string) preg_replace(AiSchemaSanitizer::PII_CARD_REGEX, '[REDACTED_CARD]', $clean);

        return $clean;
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
        $this->guardNotEmbedRequest($request);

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
                throw UnauthorizedMessageResolver::exception($request, 'access this row');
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
                    throw UnauthorizedMessageResolver::exception($request, 'access this row');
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
                    throw UnauthorizedMessageResolver::exception($request, 'access this row');
                }
            }

            $baseExcludedIds = array_values(array_unique($baseExcludedIds, SORT_REGULAR));
        }

        $hasSelection = $selectAllMatching || $baseIds !== [];
        $activeSelectionCount = $selectAllMatching ? ($rawSelection !== null && is_int($rawSelection['count'] ?? null) ? max(1, (int) $rawSelection['count']) : 1) : count($baseIds);

        $schema = $this->sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $currentState = $this->normalizeContextState($table, $config, $rawCurrentState, $request);
        $driverName = $this->aiManager->resolveDriverName($config);

        $driver = $this->resolveNonNullDriver($driverName, $table, 'action_propose', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

        if (! $driver instanceof TableAiActionDriver) {
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                $driverName,
                'action_propose',
                $this->resolveDriverModel($driverName),
            );
        }

        $this->enforceDailyLimit($table, $aiConfig, 'action_propose', $driverName, $actorId, $promptHash, $start, $request);

        $aiCurrentState = $this->sanitizer->sanitizeStateForAi($currentState, $schema, redactSearch: false);

        $aiRequest = new AiActionRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            catalog: $catalog,
            currentState: $aiCurrentState,
            hasActiveSelection: $hasSelection,
            activeSelectionCount: $activeSelectionCount,
            hasContextRow: $contextRowId !== null,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'action_propose',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->proposeAction($aiRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $status = $this->resolveProposalErrorStatus($e);
            $this->dispatchEvent($table, 'action_propose', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request);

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
            usage: $effectiveUsage ?? $proposal->usage,
            status: 'ok',
            request: $request,
            proposalId: $proposal->proposalId,
            aiConfig: $aiConfig,
            modelName: $driverResponse->model ?? $this->resolveModelFor($aiConfig, 'action_propose', $driverName),
            modelTier: $this->resolveModelTierName($aiConfig, 'action_propose'),
            explicitModel: true,
        );

        return $proposal;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>  $rawExistingRules
     * @param  array<string, mixed>  $rawCurrentState
     */
    public function proposeFormattingRules(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawExistingRules = [],
        ?string $mergeMode = null,
        array $rawCurrentState = [],
        bool $includeImpactPreview = false,
    ): AiFormattingProposal {
        $this->guardNotEmbedRequest($request);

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
                    transient: $aiConfig->allowsTransientHighlights(),
                    maxTransientRules: min(AiCompoundProposal::MAX_TRANSIENT_RULES, $schema->maxRules),
                );

                if ($hydrated !== null) {
                    if ($includeImpactPreview && $aiConfig->allowsDryRunPreview()) {
                        $hydrated = $this->attachFormattingImpactPreview($hydrated, $table, $config, $aiConfig, $rawCurrentState, $request, $existingRulesForHash);
                    }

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
                        proposalId: $hydrated->proposalId,
                        aiConfig: $aiConfig,
                    );

                    return $hydrated;
                }
            }
        }

        $driver = $this->resolveNonNullDriver($driverName, $table, 'conditional_formatting', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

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
            $allowedFieldKeys = [];

            foreach ($schema->fields as $field) {
                if (is_array($field) && is_string($field['key'] ?? null) && $field['key'] !== '') {
                    $allowedFieldKeys[$field['key']] = true;
                }
            }

            foreach ($existingRules as $rule) {
                if (! $this->formattingRuleReferencesOnlyAllowedFields($rule, $allowedFieldKeys)) {
                    continue;
                }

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

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'conditional_formatting',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->proposeFormattingRules($aiRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'conditional_formatting', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $driverResponse->model ?? $this->resolveDriverModel($driverName),
            );
        }

        if ($cacheRepo !== null && $cacheKey !== null && $cacheTtl > 0) {
            $cacheRepo->put($cacheKey, $proposal->toArray(), now()->addSeconds($cacheTtl));
        }

        if ($includeImpactPreview && $aiConfig->allowsDryRunPreview()) {
            $proposal = $this->attachFormattingImpactPreview($proposal, $table, $config, $aiConfig, $rawCurrentState, $request, $existingRulesForHash);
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
            usage: $effectiveUsage ?? $proposal->usage,
            status: 'ok',
            request: $request,
            proposalId: $proposal->proposalId,
            aiConfig: $aiConfig,
            modelName: $driverResponse->model ?? $this->resolveModelFor($aiConfig, 'conditional_formatting', $driverName),
            modelTier: $this->resolveModelTierName($aiConfig, 'conditional_formatting'),
            explicitModel: true,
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
        $this->guardNotEmbedRequest($request);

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
        $this->guardNotEmbedRequest($request);

        $start = hrtime(true);
        $prompt = $this->sanitizePrompt($rawPrompt, $aiConfig, required: true);
        $promptHash = hash('sha256', $prompt);
        $actorId = $this->actorResolver->resolve($request);
        $driverName = $this->aiManager->resolveDriverName($config);

        // Fail fast before running DB queries when no driver or batch-edit capability is configured.
        $driver = $this->resolveNonNullDriver($driverName, $table, 'batch_edits', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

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
                    throw UnauthorizedMessageResolver::exception($request, 'access this row');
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
        $aiCurrentState = $this->sanitizer->sanitizeStateForAi($currentState, $schema, redactSearch: false);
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
            currentState: $aiCurrentState,
            selectedRowCount: count($selectedRowKeys),
            maxChanges: $effectiveMaxChanges,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'batch_edits',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->proposeBatchEdits($aiRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'batch_edits', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, $status, $request);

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
            usage: $effectiveUsage ?? $result->usage,
            status: $result->drafts === [] ? 'empty' : 'ok',
            request: $request,
            proposalId: $result->drafts === [] ? null : $result->proposalId,
            aiConfig: $aiConfig,
            modelName: $driverResponse->model ?? $this->resolveModelFor($aiConfig, 'batch_edits', $driverName),
            modelTier: $this->resolveModelTierName($aiConfig, 'batch_edits'),
            explicitModel: true,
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
        $this->guardNotEmbedRequest($request);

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
            throw UnauthorizedMessageResolver::exception($request, 'manage formula columns');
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

                $proposal = new AiFormulaProposal(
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
                    proposalId: $proposal->proposalId,
                    aiConfig: $aiConfig,
                );

                return $proposal;
            }
        }

        $driver = $this->resolveNonNullFormulaDriver($driverName, $table, $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);
        $this->enforceDailyLimit($table, $aiConfig, 'formula_columns', $driverName, $actorId, $promptHash, $start, $request);

        $aiRequest = new AiFormulaRequest(
            tableName: $table->name(),
            prompt: $prompt,
            schema: $schema,
            existingFormula: $existingFormula,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );

        $metered = $this->executeMeteredDriverCall(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'formula_columns',
            driverName: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            startHrTime: $start,
            requestPayload: $aiRequest,
            driverCall: static fn (): mixed => $driver->authorFormula($aiRequest),
        );
        $driverResponse = $metered['response'];
        $effectiveUsage = $metered['usage'];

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
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $start, $e->droppedFields, $effectiveUsage ?? $driverResponse->usage, 'error', $request);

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

        $proposal = new AiFormulaProposal(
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

        $this->dispatchEvent(
            table: $table,
            capability: 'formula_columns',
            driver: $driverName,
            actorId: $actorId,
            promptHash: $promptHash,
            cacheHit: false,
            startHrTime: $start,
            droppedFields: $validated->droppedFields,
            usage: $effectiveUsage ?? $validated->usage,
            status: 'ok',
            request: $request,
            proposalId: $proposal->proposalId,
            aiConfig: $aiConfig,
            modelName: $driverResponse->model ?? $this->resolveModelFor($aiConfig, 'formula_columns', $driverName),
            modelTier: $this->resolveModelTierName($aiConfig, 'formula_columns'),
            explicitModel: true,
        );

        return $proposal;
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
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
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
        $driver = $this->resolveNonNullDriver($driverName, $table, 'approval_triage', $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);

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
        $driver = $this->resolveDiagnosticsDriver($driverName, $table, $actorId, $promptHash, $start, $request, aiConfig: $aiConfig);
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

            $aiCurrentState = $this->sanitizer->sanitizeStateForAi($currentState, $schema, redactSearch: false);

            $intentRequest = new AiDiagnosticIntentRequest(
                tableName: $table->name(),
                prompt: $prompt,
                requestedMode: $requestedMode,
                schema: $schema,
                lookupColumns: $lookupColumns,
                authorizedActions: $authorizedActions,
                hasSelectedRows: $rowKeys !== [],
                activeState: $aiCurrentState,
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
        $this->guardNotEmbedRequest($request);

        if ($request->user() === null) {
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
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
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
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
        int $historyTurnCount = 0,
        ?string $promptTemplateId = null,
    ): array {
        $this->guardNotEmbedRequest($request);

        $model = $this->resolveModelFor($aiConfig, $capability, $driverName);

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
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'budget_exceeded', $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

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

            $this->dispatchProposalTelemetry(
                table: $table,
                aiConfig: $aiConfig,
                request: $request,
                capability: $capability,
                driverName: $driverName,
                actorId: $actorId,
                promptHash: $promptHash,
                startHrTime: $startHrTime,
                usage: $effectiveUsage,
                actualModel: $actualModel,
                driverResponse: $driverResponse,
                historyTurnCount: $historyTurnCount,
                promptTemplateId: $promptTemplateId,
            );

            return [
                'response' => $driverResponse,
                'usage' => $effectiveUsage,
            ];
        } catch (AiDriverUnavailableException|AiRateLimitException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $model,
            );
        } catch (AiProposalException $e) {
            $status = $capability === 'formula_columns' ? 'error' : $this->resolveProposalErrorStatus($e);
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, $e->droppedFields, null, $status, $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? $model,
            );
        } catch (Throwable $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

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
     */
    public function normalizeImpactState(
        AbstractTable $table,
        TableConfig $config,
        array $rawState,
        Request $request,
    ): TableQueryState {
        try {
            return $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $rawState,
                $request,
            );
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                [],
                $request,
            );
        }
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
        ?string $promptTemplateId = null,
        ?AiConfig $aiConfig = null,
    ): TableAiDriver {
        $modelOverride = $aiConfig !== null
            ? ($this->modelTierResolver ?? new AiModelTierResolver)->resolve($aiConfig, $capability, $driverName)
            : null;

        try {
            $driver = $this->aiManager->driver($driverName, $modelOverride);
        } catch (AiDriverUnavailableException $e) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? ($aiConfig !== null ? $this->resolveModelFor($aiConfig, $capability, $driverName) : $this->resolveDriverModel($driverName)),
            );
        }

        if ($driver instanceof NullAiDriver) {
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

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
        ?AiConfig $aiConfig = null,
    ): TableAiFormulaDriver {
        $driver = $this->resolveNonNullDriver($driverName, $table, 'formula_columns', $actorId, $promptHash, $startHrTime, $request, aiConfig: $aiConfig);

        if (! $driver instanceof TableAiFormulaDriver) {
            $this->dispatchEvent($table, 'formula_columns', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'formula_columns',
                model: $aiConfig !== null ? $this->resolveModelFor($aiConfig, 'formula_columns', $driverName) : $this->resolveDriverModel($driverName),
            );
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
        ?AiConfig $aiConfig = null,
    ): TableAiSimulationDriver {
        $driver = $this->resolveNonNullDriver($driverName, $table, 'what_if_simulation', $actorId, $promptHash, $startHrTime, $request, aiConfig: $aiConfig);

        if (! $driver instanceof TableAiSimulationDriver) {
            $this->dispatchEvent($table, 'what_if_simulation', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'what_if_simulation',
                model: $aiConfig !== null ? $this->resolveModelFor($aiConfig, 'what_if_simulation', $driverName) : $this->resolveDriverModel($driverName),
            );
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
        ?AiConfig $aiConfig = null,
    ): DiagnosticsAiDriver {
        $modelOverride = $aiConfig !== null
            ? ($this->modelTierResolver ?? new AiModelTierResolver)->resolve($aiConfig, 'diagnostics', $driverName)
            : null;

        try {
            $driver = $this->aiManager->driver($driverName, $modelOverride);
        } catch (AiDriverUnavailableException $e) {
            $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw $e->withContext(
                provider: $e->provider ?? $driverName,
                model: $e->model ?? ($aiConfig !== null ? $this->resolveModelFor($aiConfig, 'diagnostics', $driverName) : $this->resolveDriverModel($driverName)),
            );
        }

        if ($driver instanceof NullAiDriver || ! $driver instanceof DiagnosticsAiDriver) {
            $this->dispatchEvent($table, 'diagnostics', $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'error', $request);

            throw AiDriverUnavailableException::unsupportedCapability(
                driver: $driverName,
                capability: 'diagnostics',
                model: $aiConfig !== null ? $this->resolveModelFor($aiConfig, 'diagnostics', $driverName) : $this->resolveDriverModel($driverName),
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
        int $historyTurnCount = 0,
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
            $this->dispatchEvent($table, $capability, $driverName, $actorId, $promptHash, false, $startHrTime, [], null, 'rate_limited', $request, historyTurnCount: $historyTurnCount, promptTemplateId: $promptTemplateId);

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

    private function resolveModelFor(AiConfig $aiConfig, string $capability, string $driverName): ?string
    {
        $resolver = $this->modelTierResolver ?? new AiModelTierResolver;
        $override = $resolver->resolve($aiConfig, $capability, $driverName);

        return $override ?? $this->resolveDriverModel($driverName);
    }

    /**
     * @return 'routing'|'fast'|'reasoning'|'custom'|null
     */
    private function resolveModelTierName(AiConfig $aiConfig, string $capability): ?string
    {
        return ($this->modelTierResolver ?? new AiModelTierResolver)->resolveTierName($aiConfig, $capability);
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

            if (($caps['resize'] ?? false) && is_array($cleaned['column_widths'] ?? null) && ! array_is_list($cleaned['column_widths']) && $exposedKeys !== []) {
                $columnWidths = [];

                foreach ($cleaned['column_widths'] as $rawColKey => $rawWidth) {
                    if (! is_string($rawColKey) || self::isPrototypePollutionKey($rawColKey) || ! isset($exposedKeys[$rawColKey])) {
                        continue;
                    }

                    if (! (is_int($rawWidth) || (is_float($rawWidth) && is_finite($rawWidth))) || $rawWidth <= 0) {
                        continue;
                    }

                    $clamped = max(40.0, min(1200.0, (float) $rawWidth));
                    $columnWidths[$rawColKey] = floor($clamped) === $clamped ? (int) $clamped : $clamped;

                    if (count($columnWidths) >= $maxCols) {
                        break;
                    }
                }

                if ($columnWidths !== []) {
                    ksort($columnWidths);
                    $normalized['column_widths'] = $columnWidths;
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
     * @param  list<AiConversationTurn>  $history
     * @param  list<string>  $allowedResponseLocales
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
        array $currentUiState = [],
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

        if ($currentUiState !== []) {
            $components['context_ui_state_hash'] = hash('sha256', json_encode($currentUiState, JSON_THROW_ON_ERROR));
        }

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
        ?string $formattingSchemaHash = null,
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

        if ($formattingSchemaHash !== null) {
            $components['formatting_schema_hash'] = $formattingSchemaHash;
        }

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
        bool $transient = false,
        int $maxTransientRules = AiCompoundProposal::MAX_TRANSIENT_RULES,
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
            transient: $transient,
            maxTransientRules: $maxTransientRules,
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
     * @param  AbstractTable<mixed>  $table
     */
    private function hydrateCachedProposal(
        array $cachedPayload,
        string $schemaHash,
        TableConfig $config,
        AbstractTable $table,
        Request $request,
        bool $multiLanguage = false,
    ): ?AiQueryProposal {
        /** @var array<string, mixed> $rawState */
        $rawState = is_array($cachedPayload['validated_state'] ?? null) ? $cachedPayload['validated_state'] : [];
        $validatedState = $this->hydrateTableQueryState($rawState);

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
        $prefill = $this->hydrateCachedPrefill($cachedPayload['prefill'] ?? null);

        $rowPinRule = null;

        if (is_array($cachedPayload['row_pin_rule'] ?? null)) {
            $rowPinRule = AiRowPinRule::fromCachedArray($cachedPayload['row_pin_rule'], $config, $table, $request);
        }

        $rowDrillDownRule = null;

        if (is_array($cachedPayload['row_drill_down_rule'] ?? null)) {
            $ruleData = $cachedPayload['row_drill_down_rule'];
            $rawRuleState = is_array($ruleData['validated_query_state'] ?? null) ? $ruleData['validated_query_state'] : [];
            $ruleState = $this->hydrateTableQueryState($rawRuleState);
            $rowDrillDownRule = AiRowDrillDownRule::fromCachedArray($ruleData, $ruleState);
        }

        $rawChartProposal = $cachedPayload['chart_proposal'] ?? null;
        $chartProposal = is_array($rawChartProposal) ? AiChartProposal::fromArray($rawChartProposal) : null;

        if ($patch === []
            && $uiPatch === []
            && $rowPinRule === null
            && $compareRowsRule === null
            && $prefill === null
            && $rowDrillDownRule === null
            && $chartProposal === null
        ) {
            return null;
        }

        $cachedResponseLocale = $multiLanguage && is_string($cachedPayload['response_locale'] ?? null)
            ? Bcp47Locale::normalize($cachedPayload['response_locale'])
            : null;
        $cachedResponseDir = $cachedResponseLocale !== null
            ? (($cachedPayload['response_dir'] ?? null) === 'rtl' ? 'rtl' : (($cachedPayload['response_dir'] ?? null) === 'ltr' ? 'ltr' : Bcp47Locale::direction($cachedResponseLocale)))
            : null;

        /** @var list<AiClarificationPrompt> $clarifications */
        $clarifications = [];

        if (is_array($cachedPayload['clarifications'] ?? null)) {
            foreach ($cachedPayload['clarifications'] as $rawPrompt) {
                if (! is_array($rawPrompt)) {
                    continue;
                }

                $clarification = AiClarificationPrompt::fromArray($rawPrompt);

                if ($clarification !== null) {
                    $clarifications[] = $clarification;
                }
            }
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
            responseLocale: $cachedResponseLocale,
            responseDir: $cachedResponseDir,
            prefill: $prefill,
            rowDrillDownRule: $rowDrillDownRule,
            chartProposal: $chartProposal,
            clarifications: $clarifications,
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
            formattingRules: is_array($cachedPayload['formatting_rules'] ?? null) ? array_values(array_filter($cachedPayload['formatting_rules'], 'is_array')) : [],
            formattingMergeMode: is_string($cachedPayload['formatting_merge_mode'] ?? null) ? $cachedPayload['formatting_merge_mode'] : 'merge',
            formattingChips: is_array($cachedPayload['formatting_chips'] ?? null) ? array_values($cachedPayload['formatting_chips']) : [],
            formattingDroppedRules: is_array($cachedPayload['formatting_dropped_rules'] ?? null) ? array_values($cachedPayload['formatting_dropped_rules']) : [],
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
        int $historyTurnCount = 0,
        ?string $promptTemplateId = null,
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

        if ($compareProposal->status === 'insufficient_rows'
            && $proposal->patch === []
            && $proposal->uiPatch === []
            && $proposal->rowPinRule === null
            && $proposal->prefill === null
            && $proposal->rowDrillDownRule === null
            && $proposal->chartProposal === null
        ) {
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
                historyTurnCount: $historyTurnCount,
                promptTemplateId: $promptTemplateId,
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

    private function resolveImpactPreviewResolver(): AiImpactPreviewResolver
    {
        return $this->impactPreviewResolver
            ?? Container::getInstance()->make(AiImpactPreviewResolver::class);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  list<array<string, mixed>>  $existingRulesForPreview
     */
    private function attachFormattingImpactPreview(
        AiFormattingProposal $proposal,
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        array $rawCurrentState,
        Request $request,
        array $existingRulesForPreview = [],
    ): AiFormattingProposal {
        $validatedRules = $proposal->proposedRules !== []
            ? [...$existingRulesForPreview, ...$proposal->proposedRules]
            : [];

        try {
            $preview = $this->resolveImpactPreviewResolver()->forConditionalFormatting(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                validatedRules: $validatedRules,
                state: $this->normalizeImpactState($table, $config, $rawCurrentState, $request),
                request: $request,
            );
        } catch (Throwable $e) {
            Log::debug('Tabula AI impact preview failed for formatting proposal.', [
                'table' => $table::class,
                'exception' => $e->getMessage(),
            ]);
            $preview = AiProposalImpactPreview::unavailable('conditional_formatting', 'count_failed');
        }

        return $proposal->withImpactPreview($preview);
    }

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

    private function clarificationResolver(): AiClarificationResolver
    {
        if ($this->clarificationResolver !== null) {
            return $this->clarificationResolver;
        }

        $container = Container::getInstance();

        return $container->bound(AiClarificationResolver::class)
            ? $container->make(AiClarificationResolver::class)
            : new AiClarificationResolver;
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
     * @param  'query'|'summarize'|'import_assist'|'pin_rows'|'compare_rows'|'action_propose'|'batch_edits'|'conditional_formatting'|'formula_columns'|'saved_views'|'quick_create'|'outlier_investigation'|'what_if_simulation'|'row_drill_down'|'approval_triage'|'diagnostics'|'intent_routing'|string  $capability
     * @param  list<string>  $droppedFields
     * @param  'ok'|'empty'|'rejected'|'error'|'rate_limited'|'budget_exceeded'  $status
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
        ?string $promptTemplateId = null,
        ?string $proposalId = null,
        ?AiConfig $aiConfig = null,
        ?string $modelName = null,
        ?string $modelTier = null,
        bool $explicitModel = false,
    ): void {
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();

        if ($configRepo !== null
            && $container->bound('events')
            && $configRepo->get('tabula.observability.events', true) === true
        ) {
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
                promptTemplateId: $promptTemplateId,
            ));
        }

        if ($status === 'ok' && $proposalId !== null && $aiConfig !== null) {
            $feedbackService = $this->resolveProposalFeedbackService();

            if ($feedbackService !== null && $feedbackService->isEnabled()) {
                $feedbackService->remember(
                    table: $table,
                    aiConfig: $aiConfig,
                    request: $request,
                    capability: $capability,
                    driver: $driver,
                    model: $explicitModel ? $modelName : ($modelName ?? $this->resolveModelFor($aiConfig, $capability, $driver)),
                    modelTier: $explicitModel ? $modelTier : ($modelTier ?? $this->resolveModelTierName($aiConfig, $capability)),
                    promptHash: $promptHash,
                    proposalId: $proposalId,
                    prefillKind: $prefillKind,
                );
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function dispatchProposalTelemetry(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $capability,
        string $driverName,
        string $actorId,
        string $promptHash,
        int $startHrTime,
        ?AiTokenUsage $usage,
        ?string $actualModel,
        mixed $driverResponse,
        int $historyTurnCount = 0,
        ?string $promptTemplateId = null,
    ): void {
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();

        if ($configRepo === null
            || ! $container->bound('events')
            || $configRepo->get('tabula.ai.telemetry.enabled', false) !== true
        ) {
            return;
        }

        $durationMs = round((hrtime(true) - $startHrTime) / 1_000_000, 3);
        $model = $actualModel ?? $this->resolveModelFor($aiConfig, $capability, $driverName);
        $tierName = $this->resolveModelTierName($aiConfig, $capability);
        $schemaFallback = is_object($driverResponse)
            && property_exists($driverResponse, 'schemaFallback')
            && $driverResponse->schemaFallback === true;
        $tenantId = AiTenantResolver::resolve($aiConfig, $request, preferenceManager: $this->preferenceManager);

        $events = $container->make('events');

        $events->dispatch(new TableAiProposalGenerated(
            tableClass: $table::class,
            tableName: $table->name(),
            capability: $capability,
            driver: $driverName,
            model: $model,
            modelTier: $tierName,
            actorId: $actorId,
            tenantId: $tenantId,
            promptHash: $promptHash,
            cacheHit: false,
            durationMs: $durationMs,
            usage: $usage,
            droppedFields: [],
            schemaFallback: $schemaFallback,
            user: $request->user(),
            historyTurnCount: $historyTurnCount,
            promptTemplateId: $promptTemplateId,
        ));

        if ($schemaFallback) {
            $events->dispatch(new TableAiSchemaFallbackTriggered(
                tableClass: $table::class,
                tableName: $table->name(),
                capability: $capability,
                driver: $driverName,
                model: $model,
                actorId: $actorId,
                tenantId: $tenantId,
                promptHash: $promptHash,
                durationMs: $durationMs,
                fallbackReason: 'schema_state_explosion',
                user: $request->user(),
            ));
        }
    }

    private function resolveProposalFeedbackService(): ?AiProposalFeedbackService
    {
        if ($this->proposalFeedback !== null) {
            return $this->proposalFeedback;
        }

        $container = Container::getInstance();

        if ($container->bound(AiProposalFeedbackService::class)) {
            $resolved = $container->make(AiProposalFeedbackService::class);

            return $resolved instanceof AiProposalFeedbackService ? $resolved : null;
        }

        return new AiProposalFeedbackService($this->preferenceManager, $this->actorResolver);
    }

    private function resolveIntentRouter(): TableAiIntentRouter
    {
        return $this->intentRouter ?? new TableAiIntentRouter(
            aiManager: $this->aiManager,
            actionCatalogBuilder: $this->actionCatalogBuilder,
            budgetEnforcer: $this->budgetEnforcer,
            actorResolver: $this->actorResolver,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeRoutedQueryPayload(array $payload): array
    {
        if (($payload['patch'] ?? null) === []) {
            $payload['patch'] = new stdClass;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeRoutedQuickCreatePayload(array $payload): array
    {
        foreach (['values', 'fields', 'validation_errors'] as $objKey) {
            if (($payload[$objKey] ?? null) === []) {
                $payload[$objKey] = new stdClass;
            }
        }

        return $payload;
    }

    private function routedCapabilityActionLabel(string $capability): string
    {
        return match ($capability) {
            'conditional_formatting' => 'edit conditional formatting rules',
            'formula' => 'manage formula columns',
            'saved_view' => 'use AI saved views',
            'quick_create' => 'use AI quick create',
            default => 'use the AI assistant',
        };
    }

    private function translatedPartialFailureMessage(string $errorCode, ?Request $request = null, ?string $capability = null): string
    {
        return match ($errorCode) {
            'ai_proposal_empty' => trans('tabula::tabula.ai.proposal_empty'),
            'ai_action_not_allowed' => trans('tabula::tabula.errors.ai_action_not_allowed'),
            'ai_no_editable_columns' => trans('tabula::tabula.ai.no_editable_columns'),
            'ai_batch_edit_target_required' => trans('tabula::tabula.ai.batch_edit_target_required'),
            'ai_formula_invalid' => trans('tabula::tabula.ai.formula_invalid'),
            'no_referenceable_columns' => trans('tabula::tabula.ai.no_referenceable_columns'),
            'validation_failed' => trans('tabula::tabula.errors.validation_failed'),
            'unauthorized' => UnauthorizedMessageResolver::resolve(
                $request,
                $capability !== null ? $this->routedCapabilityActionLabel($capability) : null,
            ),
            'not_found' => trans('tabula::tabula.errors.not_found'),
            default => trans('tabula::tabula.ai.route.partial_failure'),
        };
    }

    private function resolveHistorySanitizer(): AiHistorySanitizer
    {
        return $this->historySanitizer ?? new AiHistorySanitizer($this->proposalValidator);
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
        return Bcp47Locale::stripUnsafeBidiAndControl($value);
    }

    private function resolveBatchEditStager(): AiBatchEditStager
    {
        return $this->batchEditStager ?? Container::getInstance()->make(AiBatchEditStager::class);
    }

    /**
     * @return 'empty'|'rejected'|'error'
     */
    private function resolveProposalErrorStatus(AiProposalException $e): string
    {
        return match (true) {
            $e->errorCode === 'ai_action_not_allowed' => 'rejected',
            in_array($e->errorCode, ['ai_proposal_empty', 'ai_compare_insufficient_rows', 'ai_no_editable_columns', 'ai_batch_edit_target_required'], true) => 'empty',
            default => 'error',
        };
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
        $sanitized = $this->sanitizer->sanitizeStateForAi($state->toArray(), $schema, redactSearch: true);
        unset($sanitized['page'], $sanitized['per_page']);

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, true>  $allowedFieldKeys
     */
    private function formattingRuleReferencesOnlyAllowedFields(array $rule, array $allowedFieldKeys): bool
    {
        $targetColumn = $rule['target_column'] ?? null;

        if (is_string($targetColumn) && $targetColumn !== '' && ! isset($allowedFieldKeys[$targetColumn])) {
            return false;
        }

        $condition = $rule['condition'] ?? null;

        if (! is_array($condition)) {
            return false;
        }

        return $this->formattingConditionReferencesOnlyAllowedFields($condition, $allowedFieldKeys);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $allowedFieldKeys
     */
    private function formattingConditionReferencesOnlyAllowedFields(array $node, array $allowedFieldKeys): bool
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if (! $this->formattingConditionReferencesOnlyAllowedFields($child, $allowedFieldKeys)) {
                    return false;
                }

                continue;
            }

            $field = $child['field'] ?? null;

            if (! is_string($field) || $field === '' || ! isset($allowedFieldKeys[$field])) {
                return false;
            }

            $valueType = is_string($child['value_type'] ?? null)
                ? strtolower(trim($child['value_type']))
                : 'literal';
            $compareColumn = $child['compare_column'] ?? null;

            if ($valueType === 'column' || (is_string($compareColumn) && $compareColumn !== '')) {
                if (! is_string($compareColumn) || $compareColumn === '' || ! isset($allowedFieldKeys[$compareColumn])) {
                    return false;
                }
            }
        }

        return true;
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
