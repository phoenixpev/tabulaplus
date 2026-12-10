<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiHistorySanitizer;
use Tabula\Ai\AiImpactPreviewResolver;
use Tabula\Ai\AiProposalFeedbackService;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiWhatIfSimulationValidator;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Prompts\AiPromptInterpolator;
use Tabula\Ai\Prompts\AiPromptLibraryService;
use Tabula\Ai\TableAiService;
use Tabula\Columns\Column;
use Tabula\Components\ExpandableRow;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Exports\ExportConfig;
use Tabula\Formatting\ConditionalFormattingSanitizer;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Imports\ImportConfig;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Handles opt-in schema-constrained AI assistant requests: query translation, aggregate summarization, import mapping assist, outlier investigation, and what-if simulation.
 */
final class TableAiController
{
    use InteractsWithTableRequests;

    /** @var list<string> */
    private const array RESPONSE_LOCALE_RULES = [
        'nullable',
        'string',
        'max:35',
        'regex:'.Bcp47Locale::BCP47_PATTERN,
    ];

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly TableAiService $aiService,
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?AiFormulaBridge $formulaBridge = null,
        private readonly ?AiHistorySanitizer $historySanitizer = null,
        private readonly ?AiPromptLibraryService $promptLibraryService = null,
        private readonly ?AiImpactPreviewResolver $impactPreviewResolver = null,
        private readonly ?AiProposalFeedbackService $proposalFeedback = null,
    ) {}

    public function route(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleRouteForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleRouteForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsIntentRouting()) {
                return $this->aiNotFoundResponse();
            }

            $authorized = $aiConfig->isCapabilityAuthorized('intent_routing', $request)
                ?? ($aiConfig->hasExplicitAuthorize() ? $aiConfig->isAuthorized($request) : true);

            if (! $authorized) {
                return $this->aiUnauthorizedResponse();
            }

            $maxRowKeys = $aiConfig->getDiagnosticsMaxRowKeys();
            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string'],
                'state' => ['sometimes', 'array'],
                'ui_state' => ['sometimes', 'array'],
                'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
                'existing_rules' => ['sometimes', 'array', 'max:50'],
                'selected_row_keys' => ['sometimes', 'array', 'max:500'],
                'selected_row_keys.*' => ['string', 'max:128'],
                'context_row_key' => ['nullable', 'string', 'max:128'],
                'diagnostics' => ['sometimes', 'array'],
                'diagnostics.mode' => ['nullable', 'string', 'in:missing_record,action_eligibility'],
                'diagnostics.prompt' => ['nullable', 'string'],
                'diagnostics.state' => ['sometimes', 'array'],
                'diagnostics.lookup' => ['sometimes', 'array', 'max:3'],
                'diagnostics.lookup.*.column' => ['required_with:diagnostics.lookup', 'string', 'max:120'],
                'diagnostics.lookup.*.operator' => ['required_with:diagnostics.lookup', 'string', 'in:eq,contains,starts_with'],
                'diagnostics.lookup.*.value' => ['required_with:diagnostics.lookup', 'string', 'max:120'],
                'diagnostics.row_keys' => ['sometimes', 'array', "max:{$maxRowKeys}"],
                'diagnostics.row_keys.*' => ['required', 'string', 'max:512'],
                'diagnostics.action_key' => ['nullable', 'string', 'max:120'],
                'diagnostics.action_scope' => ['nullable', 'string', 'in:bulk,row,detail,selection'],
                'diagnostics.select_all_matching' => ['sometimes', 'boolean'],
                'force_refresh' => ['sometimes', 'boolean'],
                'active_view_id' => ['nullable', 'string', 'max:128'],
                'current_views' => ['sometimes', 'array', 'max:50'],
                'current_views.*.id' => ['required', 'string', 'max:128'],
                'current_views.*.name' => ['required', 'string', 'max:120'],
                'current_views.*.group' => ['nullable', 'string', 'max:80'],
                'history' => ['sometimes', 'array', 'max:10'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            $this->assertNoPrototypePollutionKeys($request->all());

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();

            $result = $this->aiService->routeIntent(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                options: Arr::except($validated, ['prompt']),
            );

            $payload = $result->toArray();

            if ($payload['proposals'] === []) {
                $payload['proposals'] = new stdClass;
            }

            return response()->json($payload);
        });
    }

    public function query(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleQueryForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleQueryForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig) {
                return $this->aiNotFoundResponse();
            }

            $rawIntent = $request->input('intent');
            $requestedIntent = is_string($rawIntent) && $rawIntent !== '' ? strtolower(trim($rawIntent)) : 'auto';
            $authError = $this->authorizeQueryIntent($table, $config, $aiConfig, $request, $requestedIntent);

            if ($authError !== null) {
                return $authError;
            }

            $densities = array_map(static fn (TableDensity $d): string => $d->value, TableDensity::cases());
            $wrapModes = array_map(static fn (WrapMode $w): string => $w->value, WrapMode::cases());

            $validator = Validator::make($request->all(), [
                'prompt' => ['required_without:template_id', 'nullable', 'string'],
                'template_id' => ['required_without:prompt', 'nullable', 'string', 'max:128'],
                'template_params' => ['sometimes', 'array'],
                'state' => ['sometimes', 'array'],
                'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
                'ui_state' => ['sometimes', 'array'],
                'ui_state.column_visibility' => ['sometimes', 'array'],
                'ui_state.column_visibility.*' => ['boolean'],
                'ui_state.column_order' => ['sometimes', 'array'],
                'ui_state.column_order.*' => ['string', 'max:128'],
                'ui_state.column_pinning' => ['sometimes', 'array'],
                'ui_state.column_pinning.left' => ['sometimes', 'array'],
                'ui_state.column_pinning.left.*' => ['string', 'max:128'],
                'ui_state.column_pinning.right' => ['sometimes', 'array'],
                'ui_state.column_pinning.right.*' => ['string', 'max:128'],
                'ui_state.density' => ['sometimes', 'nullable', 'string', Rule::in($densities)],
                'ui_state.wrap' => ['sometimes', 'nullable', 'string', Rule::in($wrapModes)],
                'ui_state.column_wrap' => ['sometimes', 'array'],
                'ui_state.column_wrap.*' => ['string', Rule::in($wrapModes)],
                'pinned_rows' => ['sometimes', 'array'],
                'pinned_rows.top' => ['sometimes', 'array', 'max:50'],
                'pinned_rows.top.*' => ['string', 'max:128'],
                'pinned_rows.bottom' => ['sometimes', 'array', 'max:50'],
                'pinned_rows.bottom.*' => ['string', 'max:128'],
                'intent' => ['nullable', 'string', 'in:auto,query,export,schedule,alert'],
                'response_locale' => self::RESPONSE_LOCALE_RULES,
                'linked_tables' => ['sometimes', 'array', 'max:10'],
                'linked_tables.*' => ['string', 'regex:/^[a-zA-Z0-9_-]{1,64}$/'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();

            if (is_array($validated['template_params'] ?? null)
                && AiPromptInterpolator::hasPrototypePollutionKeys($validated['template_params'])) {
                throw ValidationException::withMessages([
                    'template_params' => ['Invalid prototype key in template parameters.'],
                ]);
            }

            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            /** @var array<string, mixed> $uiState */
            $uiState = is_array($validated['ui_state'] ?? null) ? $validated['ui_state'] : [];
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;
            $rawPinnedRows = is_array($validated['pinned_rows'] ?? null) ? $validated['pinned_rows'] : [];
            $clientPinnedRows = [
                'top' => array_values(array_map(
                    'strval',
                    is_array($rawPinnedRows['top'] ?? null) ? $rawPinnedRows['top'] : [],
                )),
                'bottom' => array_values(array_map(
                    'strval',
                    is_array($rawPinnedRows['bottom'] ?? null) ? $rawPinnedRows['bottom'] : [],
                )),
            ];
            $intent = is_string($validated['intent'] ?? null) && $validated['intent'] !== ''
                ? $validated['intent']
                : 'auto';
            $rawResponseLocale = is_string($validated['response_locale'] ?? null) ? $validated['response_locale'] : null;

            $rawHistory = [];

            if ($aiConfig->allowsMultiTurn() && $request->has('history')) {
                $submittedHistory = $request->input('history');
                $this->resolveHistorySanitizer()->validateRawHistoryPayload($submittedHistory, $aiConfig);
                /** @var array<mixed> $submittedHistory */
                $rawHistory = $submittedHistory;
            }

            $templateId = is_string($validated['template_id'] ?? null) && trim($validated['template_id']) !== ''
                ? trim($validated['template_id'])
                : null;

            if ($templateId !== null) {
                $rawParams = is_array($validated['template_params'] ?? null) ? $validated['template_params'] : [];
                $resolved = $this->resolvePromptLibraryService()->resolveAndInterpolate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    templateId: $templateId,
                    rawParams: $rawParams,
                    expectedTarget: 'query',
                );
                $prompt = $resolved['prompt'];
                $mergeMode ??= $resolved['template']->mergeMode;
            } else {
                $prompt = (string) ($validated['prompt'] ?? '');
            }

            /** @var list<string> $clientLinkedTables */
            $clientLinkedTables = [];

            foreach (is_array($validated['linked_tables'] ?? null) ? $validated['linked_tables'] : [] as $slug) {
                if (is_string($slug) && $slug !== '' && ! in_array($slug, $clientLinkedTables, true)) {
                    $clientLinkedTables[] = $slug;

                    if (count($clientLinkedTables) >= 10) {
                        break;
                    }
                }
            }

            if ($intent === 'auto' && $this->isOnlyDisabledRowDrillDownQuery($table, $config, $aiConfig, $request, $clientLinkedTables)) {
                return $this->aiNotFoundResponse();
            }

            $proposal = $this->aiService->query(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $prompt,
                rawCurrentState: $state,
                mergeMode: $mergeMode,
                rawUiState: $uiState,
                clientPinnedRows: $clientPinnedRows,
                rawResponseLocale: $rawResponseLocale,
                rawHistory: $rawHistory,
                intent: $intent,
                clientLinkedTables: $clientLinkedTables,
                promptTemplateId: $templateId,
            );

            $payload = $proposal->toArray();

            if ($payload['patch'] === []) {
                $payload['patch'] = new stdClass;
            }

            return response()->json($payload);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function authorizeQueryIntent(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $intent,
    ): ?JsonResponse {
        if ($intent === 'query') {
            if (! $aiConfig->allowsQuery()) {
                return $this->aiNotFoundResponse();
            }

            return PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request)
                ? null
                : $this->aiUnauthorizedResponse();
        }

        if ($intent === 'export') {
            if (! $aiConfig->allowsExportPrefill() || ! $table->export() instanceof ExportConfig) {
                return $this->aiNotFoundResponse();
            }

            return PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request)
                ? null
                : $this->aiUnauthorizedResponse();
        }

        if ($intent === 'schedule') {
            $exportConfig = $table->export();
            $scheduleConfig = ($exportConfig instanceof ExportConfig && method_exists($exportConfig, 'getScheduledReportConfig'))
                ? $exportConfig->getScheduledReportConfig()
                : null;

            if (! $aiConfig->allowsSchedulePrefill()
                || ! is_object($scheduleConfig)
                || ! PolicyResolver::isScheduledReportsStoreServerBacked()
            ) {
                return $this->aiNotFoundResponse();
            }

            if ($request->user() === null
                || ! PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request)
            ) {
                return $this->aiUnauthorizedResponse();
            }

            return null;
        }

        if ($intent === 'alert') {
            $alertConfig = method_exists($table, 'alerts') ? $table->alerts() : null;

            if (! $aiConfig->allowsAlertPrefill()
                || ! is_object($alertConfig)
                || ! PolicyResolver::isAlertsStoreServerBacked()
            ) {
                return $this->aiNotFoundResponse();
            }

            if ($request->user() === null
                || ! PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request)
            ) {
                return $this->aiUnauthorizedResponse();
            }

            return null;
        }

        if (! $this->hasAnyQueryOrPrefillConfigured($table, $config, $aiConfig, $request)) {
            return $this->aiNotFoundResponse();
        }

        $anyAuthorized = ($aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request))
            || ($config->allowsRowPinning() && $aiConfig->allowsPinRows() && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request))
            || ($aiConfig->allowsCompareRows() && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request))
            || ($aiConfig->allowsExportPrefill() && PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request))
            || ($aiConfig->allowsSchedulePrefill() && PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request))
            || ($aiConfig->allowsAlertPrefill() && PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request))
            || ($aiConfig->allowsRowDrillDown() && PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request));

        return $anyAuthorized ? null : $this->aiUnauthorizedResponse();
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $clientLinkedTables
     */
    private function isOnlyDisabledRowDrillDownQuery(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $clientLinkedTables,
    ): bool {
        $otherAuthorized = ($aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request))
            || ($config->allowsRowPinning() && $aiConfig->allowsPinRows() && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request))
            || ($aiConfig->allowsCompareRows() && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request))
            || ($aiConfig->allowsExportPrefill() && PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request))
            || ($aiConfig->allowsSchedulePrefill() && PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request))
            || ($aiConfig->allowsAlertPrefill() && PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request));

        if ($otherAuthorized) {
            return false;
        }

        $hasExpandableRow = $table->rowComponent() instanceof ExpandableRow;
        $linkBusMode = $aiConfig->getRowDrillDownLinkBusMode();
        $hasEffectiveLinkBus = match ($linkBusMode) {
            'disabled' => false,
            'enabled' => true,
            default => $aiConfig->getRowDrillDownLinkedTables() !== [] || $clientLinkedTables !== [],
        };

        return ! $hasExpandableRow && ! $hasEffectiveLinkBus;
    }

    public function resolveChart(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleResolveChartForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function hasAnyQueryOrPrefillConfigured(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): bool {
        if ($aiConfig->allowsQuery() || $aiConfig->allowsRowDrillDown()) {
            return true;
        }

        if ($config->allowsRowPinning() && $aiConfig->allowsPinRows()) {
            return true;
        }

        if ($aiConfig->allowsCompareRows()
            && ($this->compareSettingsResolver ?? new AiCompareRowsSettingsResolver)->isConfigured($table, $config, $request)
        ) {
            return true;
        }

        $exportConfig = $table->export();

        if ($aiConfig->allowsExportPrefill() && $exportConfig instanceof ExportConfig) {
            return true;
        }

        if ($aiConfig->allowsSchedulePrefill()
            && $exportConfig instanceof ExportConfig
            && method_exists($exportConfig, 'getScheduledReportConfig')
            && is_object($exportConfig->getScheduledReportConfig())
            && PolicyResolver::isScheduledReportsStoreServerBacked()
        ) {
            return true;
        }

        if ($aiConfig->allowsAlertPrefill()
            && method_exists($table, 'alerts')
            && is_object($table->alerts())
            && PolicyResolver::isAlertsStoreServerBacked()
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleResolveChartForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! AiChartCapabilityGate::passesConfigAndCapabilityChecks($table, $config, $aiConfig, $request)) {
                return $this->aiNotFoundResponse();
            }

            if (! $aiConfig instanceof AiConfig
                || ! PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request)
                || ! PolicyResolver::authorizeAi($aiConfig, 'chart_composer', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'spec' => ['required', 'array'],
                'spec.chart_type' => ['required', 'string'],
                'spec.x_column' => ['required', 'string'],
                'spec.aggregate' => ['required', 'string'],
                'spec.title' => ['nullable', 'string', 'max:120'],
                'spec.date_bucket' => ['nullable', 'string'],
                'spec.metric_column' => ['nullable', 'string'],
                'spec.series_column' => ['nullable', 'string'],
                'spec.limit' => ['nullable', 'integer', 'min:1', 'max:60'],
                'spec.include_other' => ['nullable', 'boolean'],
                'spec.sort_direction' => ['nullable', 'string', 'in:asc,desc'],
                'state' => ['sometimes', 'array'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $spec */
            $spec = is_array($validated['spec'] ?? null) ? $validated['spec'] : [];
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];

            $resolved = $this->aiService->resolveChart(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawSpec: $spec,
                rawState: $state,
            );

            return response()->json($resolved);
        });
    }

    public function summarize(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleSummarizeForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleSummarizeForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsSummarize()) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'summarize', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'state' => ['sometimes', 'array'],
                'prompt' => ['nullable', 'string'],
                'response_locale' => self::RESPONSE_LOCALE_RULES,
                'template_id' => ['nullable', 'string', 'max:128'],
                'template_params' => ['sometimes', 'array'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();

            if (is_array($validated['template_params'] ?? null)
                && AiPromptInterpolator::hasPrototypePollutionKeys($validated['template_params'])) {
                throw ValidationException::withMessages([
                    'template_params' => ['Invalid prototype key in template parameters.'],
                ]);
            }

            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $rawResponseLocale = is_string($validated['response_locale'] ?? null) ? $validated['response_locale'] : null;
            $templateId = is_string($validated['template_id'] ?? null) && trim($validated['template_id']) !== ''
                ? trim($validated['template_id'])
                : null;

            if ($templateId !== null) {
                $rawParams = is_array($validated['template_params'] ?? null) ? $validated['template_params'] : [];
                $resolved = $this->resolvePromptLibraryService()->resolveAndInterpolate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    templateId: $templateId,
                    rawParams: $rawParams,
                    expectedTarget: 'summarize',
                );
                $prompt = $resolved['prompt'];
            } else {
                $prompt = is_string($validated['prompt'] ?? null) ? $validated['prompt'] : null;
            }

            $summary = $this->aiService->summarize(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawState: $state,
                rawPrompt: $prompt,
                rawResponseLocale: $rawResponseLocale,
                promptTemplateId: $templateId,
            );

            return response()->json($summary);
        });
    }

    public function importAssist(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleImportAssistForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleImportAssistForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsImportAssist()) {
                return $this->aiNotFoundResponse();
            }

            if (! $table->import() instanceof ImportConfig) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'import_assist', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'import_token' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();

            $assist = $this->aiService->importAssist(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                importToken: (string) $validated['import_token'],
            );

            return response()->json($assist);
        });
    }

    public function proposeAction(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleProposeActionForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleProposeActionForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            if ($table->dataSource() !== null) {
                throw AiProposalException::dataSourceUnsupported();
            }

            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || (! $aiConfig->allowsActions() && ! $aiConfig->allowsBulkActions())) {
                return $this->aiNotFoundResponse();
            }

            $canRow = $aiConfig->allowsActions()
                && PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $config, $request);
            $canBulk = $aiConfig->allowsBulkActions()
                && PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request);

            if (! $canRow && ! $canBulk) {
                return $this->aiUnauthorizedResponse();
            }

            $maxPerPage = ContainerConfig::int('tabula.ai.actions.max_per_page', 100, min: 1);
            $defaultPerPage = ContainerConfig::int('tabula.ai.actions.default_per_page', 25, min: 1);

            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string', 'min:1', 'max:'.$aiConfig->getMaxPromptLength()],
                'state' => ['sometimes', 'array'],
                'context_row_key' => ['nullable', 'string'],
                'selection' => ['nullable', 'array'],
                'selection.keys' => ['sometimes', 'array'],
                'selection.keys.*' => ['string'],
                'selection.excluded_keys' => ['sometimes', 'array'],
                'selection.excluded_keys.*' => ['string'],
                'selection.select_all_matching' => ['sometimes', 'boolean'],
                'selection.cohort' => ['nullable', 'array'],
                'page' => ['sometimes', 'integer', 'min:1'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$maxPerPage],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $contextRowKey = is_string($validated['context_row_key'] ?? null) ? $validated['context_row_key'] : null;
            /** @var array<string, mixed>|null $selection */
            $selection = is_array($validated['selection'] ?? null) ? $validated['selection'] : null;
            $page = is_int($validated['page'] ?? null) ? $validated['page'] : (int) ($validated['page'] ?? 1);
            $perPage = is_int($validated['per_page'] ?? null)
                ? $validated['per_page']
                : (isset($validated['per_page']) ? (int) $validated['per_page'] : $defaultPerPage);

            $proposal = $this->aiService->proposeAction(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawCurrentState: $state,
                contextRowKey: $contextRowKey,
                rawSelection: $selection,
                page: $page,
                perPage: $perPage,
            );

            return response()->json($proposal->toArray());
        });
    }

    public function approvalTriage(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleApprovalTriageForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleApprovalTriageForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsApprovalTriage()) {
                return $this->aiNotFoundResponse();
            }

            if (AiApprovalBridge::resolveContext($table, $config, $aiConfig, $request) === null) {
                return $this->aiNotFoundResponse();
            }

            if ($request->user() === null) {
                return $this->aiUnauthorizedResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'approval_triage', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'prompt' => ['nullable', 'string'],
                'state' => ['sometimes', 'array'],
                'force_refresh' => ['sometimes', 'boolean'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $prompt = is_string($validated['prompt'] ?? null) ? $validated['prompt'] : null;
            $forceRefresh = filter_var($validated['force_refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $result = $this->aiService->triageApprovals(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $prompt,
                rawState: $state,
                forceRefresh: $forceRefresh,
            );

            return response()->json($result->toArray());
        });
    }

    public function actionItems(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleActionItemsForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleActionItemsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            if ($table->dataSource() !== null) {
                throw AiProposalException::dataSourceUnsupported();
            }

            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || (! $aiConfig->allowsActions() && ! $aiConfig->allowsBulkActions())) {
                return $this->aiNotFoundResponse();
            }

            $canRow = $aiConfig->allowsActions()
                && PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $config, $request);
            $canBulk = $aiConfig->allowsBulkActions()
                && PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request);

            if (! $canRow && ! $canBulk) {
                return $this->aiUnauthorizedResponse();
            }

            $maxPerPage = ContainerConfig::int('tabula.ai.actions.max_per_page', 100, min: 1);
            $defaultPerPage = ContainerConfig::int('tabula.ai.actions.default_per_page', 25, min: 1);

            $validator = Validator::make($request->all(), [
                'ai_action_token' => ['required', 'string'],
                'page' => ['sometimes', 'integer', 'min:1'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$maxPerPage],
                'search' => ['nullable', 'string', 'max:120'],
                'refresh' => ['sometimes', 'boolean'],
                'input' => ['sometimes', 'array'],
                'excluded_keys' => ['sometimes', 'nullable', 'array'],
                'excluded_keys.*' => ['string'],
                'selected_row_key' => ['sometimes', 'nullable', 'string'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            $page = is_int($validated['page'] ?? null) ? $validated['page'] : (int) ($validated['page'] ?? 1);
            $perPage = is_int($validated['per_page'] ?? null)
                ? $validated['per_page']
                : (isset($validated['per_page']) ? (int) $validated['per_page'] : $defaultPerPage);
            $search = is_string($validated['search'] ?? null) ? $validated['search'] : null;
            $refresh = (bool) ($validated['refresh'] ?? false);
            /** @var array<string, mixed>|null $input */
            $input = $request->exists('input') && is_array($validated['input'] ?? null) ? $validated['input'] : null;
            /** @var list<string>|null $excludedKeys */
            $excludedKeys = $request->exists('excluded_keys') && is_array($validated['excluded_keys'] ?? null)
                ? array_values(array_map('strval', $validated['excluded_keys']))
                : null;
            $selectedRowKey = is_string($validated['selected_row_key'] ?? null) && trim($validated['selected_row_key']) !== ''
                ? trim($validated['selected_row_key'])
                : null;

            $itemsPayload = $this->aiService->listActionItems(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                token: (string) $validated['ai_action_token'],
                page: $page,
                perPage: $perPage,
                search: $search,
                refresh: $refresh,
                input: $input,
                excludedKeys: $excludedKeys,
                selectedRowKey: $selectedRowKey,
            );

            return response()->json($itemsPayload);
        });
    }

    public function batchEdits(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleBatchEditsForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleBatchEditsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $config->allowsBatchCellEditing() || ! $aiConfig instanceof AiConfig || ! $aiConfig->allowsBatchEdits()) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'batch_edits', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string'],
                'state' => ['sometimes', 'array'],
                'selected_row_keys' => ['sometimes', 'array', 'max:'.$config->getMaxChangesPerBatch()],
                'selected_row_keys.*' => ['string', 'max:255'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            /** @var list<string> $selectedRowKeys */
            $selectedRowKeys = is_array($validated['selected_row_keys'] ?? null)
                ? array_values(array_map('strval', $validated['selected_row_keys']))
                : [];

            $result = $this->aiService->stageBatchEdits(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawCurrentState: $state,
                selectedRowKeys: $selectedRowKeys,
            );

            return response()->json($result->toArray());
        });
    }

    public function savedViews(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleSavedViewsForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleSavedViewsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig
                || ! $aiConfig->allowsSavedViews()
                || ! $config->allowsSavedViews()
                || $config->getPreferenceDriver() === 'null') {
                return $this->aiNotFoundResponse();
            }

            if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
                return $this->aiUnauthorizedResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $rawInput = $request->all();

            if (AiQueryProposalValidator::hasPrototypePollutionKeys($rawInput)) {
                throw ValidationException::withMessages([
                    'state' => ['Invalid prototype key in saved view request payload.'],
                ]);
            }

            $validator = Validator::make($rawInput, [
                'prompt' => ['required', 'string'],
                'active_view_id' => ['nullable', 'string', 'max:128'],
                'state' => ['sometimes', 'array'],
                'ui_state' => ['sometimes', 'array'],
                'ui_state.columns' => ['sometimes', 'array'],
                'ui_state.columns.visible' => ['sometimes', 'array'],
                'ui_state.columns.visible.*' => ['string', 'max:128'],
                'ui_state.columns.order' => ['sometimes', 'array'],
                'ui_state.columns.order.*' => ['string', 'max:128'],
                'ui_state.columns.pinned' => ['sometimes', 'array'],
                'ui_state.columns.pinned.left' => ['sometimes', 'array'],
                'ui_state.columns.pinned.left.*' => ['string', 'max:128'],
                'ui_state.columns.pinned.right' => ['sometimes', 'array'],
                'ui_state.columns.pinned.right.*' => ['string', 'max:128'],
                'ui_state.columns.widths' => ['sometimes', 'array'],
                'ui_state.columns.widths.*' => ['numeric'],
                'client_views' => ['sometimes', 'array', 'max:50'],
                'client_views.*.id' => ['required', 'string', 'max:128'],
                'client_views.*.name' => ['required', 'string', 'max:120'],
                'client_views.*.group' => ['nullable', 'string', 'max:80'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            /** @var array<string, mixed> $uiState */
            $uiState = is_array($validated['ui_state'] ?? null) ? $validated['ui_state'] : [];
            /** @var list<array{id: string, name: string, group?: string|null}> $clientViews */
            $clientViews = is_array($validated['client_views'] ?? null) ? array_values($validated['client_views']) : [];
            $activeViewId = is_string($validated['active_view_id'] ?? null) ? $validated['active_view_id'] : null;

            $proposal = $this->aiService->proposeSavedView(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                activeViewId: $activeViewId,
                rawCurrentState: $state,
                rawCurrentUiState: $uiState,
                clientViews: $clientViews,
            );

            return response()->json($proposal->toWireArray());
        });
    }

    public function quickCreate(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleQuickCreateForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * Extract and dry-run validate Quick-Create pre-fill values without inserting any record.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function handleQuickCreateForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsQuickCreate()) {
                return $this->aiNotFoundResponse();
            }

            $quickCreate = $table->quickCreate();

            if (! $quickCreate instanceof QuickCreateConfig || $quickCreate->getFields() === []) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeQuickCreate($quickCreate, $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'quick_create', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'snippet' => ['required', 'string'],
                'existing_values' => ['sometimes', 'array'],
                'merge_mode' => ['nullable', 'string', 'in:fill_empty,overwrite'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $existingValues */
            $existingValues = is_array($validated['existing_values'] ?? null) ? $validated['existing_values'] : [];
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;

            $proposal = $this->aiService->quickCreatePrefill(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawSnippet: (string) $validated['snippet'],
                rawExistingValues: $existingValues,
                mergeMode: $mergeMode,
            );

            $payload = $proposal->toArray();

            if ($payload['values'] === []) {
                $payload['values'] = new stdClass;
            }

            if ($payload['fields'] === []) {
                $payload['fields'] = new stdClass;
            }

            if ($payload['validation_errors'] === []) {
                $payload['validation_errors'] = new stdClass;
            }

            return response()->json($payload);
        });
    }

    public function investigate(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleInvestigateForTable($table, $request),
            checkContract: true,
        );
    }

    public function diagnose(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDiagnoseForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDiagnoseForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsDiagnostics()) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'diagnostics', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $allInput = $request->all();
            $this->assertNoPrototypePollutionKeys($allInput);

            $maxRowKeys = $aiConfig->getDiagnosticsMaxRowKeys();
            $validator = Validator::make($allInput, [
                'mode' => ['nullable', 'string', 'in:missing_record,action_eligibility'],
                'prompt' => ['nullable', 'string'],
                'state' => ['sometimes', 'array'],
                'lookup' => ['sometimes', 'array', 'max:3'],
                'lookup.*.column' => ['required_with:lookup', 'string', 'max:120'],
                'lookup.*.operator' => ['required_with:lookup', 'string', 'in:eq,contains,starts_with'],
                'lookup.*.value' => ['required_with:lookup', 'string', 'max:120'],
                'row_keys' => ['sometimes', 'array', "max:{$maxRowKeys}"],
                'row_keys.*' => ['required', 'string', 'max:512'],
                'action_key' => ['nullable', 'string', 'max:120'],
                'action_scope' => ['nullable', 'string', 'in:bulk,row,detail,selection'],
                'select_all_matching' => ['sometimes', 'boolean'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();

            $result = $this->aiService->diagnose(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                payload: $validated,
            );

            return response()->json($result->toArray());
        });
    }

    public function listPrompts(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleListPromptsForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleListPromptsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            [$config, $aiConfig, $error] = $this->resolveAuthorizedPromptLibraryConfig($table, $request);

            if ($error !== null || $aiConfig === null) {
                return $error ?? $this->aiNotFoundResponse();
            }

            return response()->json(
                $this->resolvePromptLibraryService()->listResponse($table, $config, $aiConfig, $request),
            );
        });
    }

    public function storePrompt(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleStorePromptForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStorePromptForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            [$config, $aiConfig, $error] = $this->resolveAuthorizedPromptLibraryConfig($table, $request);

            if ($error !== null || $aiConfig === null) {
                return $error ?? $this->aiNotFoundResponse();
            }

            $created = $this->resolvePromptLibraryService()->create(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                input: $request->all(),
            );

            return response()->json([
                'ok' => true,
                'prompt' => $created->toWireArray(),
            ], 201);
        });
    }

    public function updatePrompt(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleUpdatePromptForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleUpdatePromptForTable(AbstractTable $table, Request $request, ?string $promptId = null): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request, $promptId): JsonResponse {
            [$config, $aiConfig, $error] = $this->resolveAuthorizedPromptLibraryConfig($table, $request);

            if ($error !== null || $aiConfig === null) {
                return $error ?? $this->aiNotFoundResponse();
            }

            $resolvedId = $promptId ?? (string) ($request->route('promptId') ?? '');

            if ($resolvedId === '') {
                return $this->aiNotFoundResponse();
            }

            $updated = $this->resolvePromptLibraryService()->update(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                promptId: $resolvedId,
                input: $request->all(),
            );

            return response()->json([
                'ok' => true,
                'prompt' => $updated->toWireArray(),
            ]);
        });
    }

    public function destroyPrompt(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDestroyPromptForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDestroyPromptForTable(AbstractTable $table, Request $request, ?string $promptId = null): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request, $promptId): JsonResponse {
            [$config, $aiConfig, $error] = $this->resolveAuthorizedPromptLibraryConfig($table, $request);

            if ($error !== null || $aiConfig === null) {
                return $error ?? $this->aiNotFoundResponse();
            }

            $resolvedId = $promptId ?? (string) ($request->route('promptId') ?? '');

            if ($resolvedId === '') {
                return $this->aiNotFoundResponse();
            }

            $this->resolvePromptLibraryService()->delete(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                promptId: $resolvedId,
            );

            return response()->json([
                'ok' => true,
                'deleted_id' => $resolvedId,
            ]);
        });
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertNoPrototypePollutionKeys(array $data, string $path = 'payload'): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                throw ValidationException::withMessages([
                    $path => ["Disallowed prototype-pollution key [{$key}] in request."],
                ]);
            }

            if (is_array($value)) {
                $this->assertNoPrototypePollutionKeys($value, $path);
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleInvestigateForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsOutlierInvestigation()) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'outlier_investigation', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'state' => ['sometimes', 'array'],
                'prompt' => ['nullable', 'string'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            unset($state['page'], $state['cursor'], $state['per_page']);
            $prompt = is_string($validated['prompt'] ?? null) ? $validated['prompt'] : null;

            $result = $this->aiService->investigateOutliers(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawState: $state,
                rawPrompt: $prompt,
            );

            return response()->json($result->toArray());
        });
    }

    public function conditionalFormatting(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleConditionalFormattingForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleConditionalFormattingForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();
            $bridge = $this->formattingBridge ?? new ConditionalFormattingBridge;

            if (! $bridge->isFeaturePresent()
                || ! $bridge->allowsConditionalFormatting($config)
                || ! $aiConfig instanceof AiConfig
                || ! $aiConfig->allowsConditionalFormatting()) {
                return $this->aiNotFoundResponse();
            }

            if (! $bridge->canManageConditionalFormatting($config, $request)
                || ! PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string'],
                'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
                'existing_rules' => ['sometimes', 'array', 'max:50'],
                'state' => ['sometimes', 'array'],
                'include_impact_preview' => ['sometimes', 'boolean'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<mixed> $existingRules */
            $existingRules = is_array($validated['existing_rules'] ?? null) ? $validated['existing_rules'] : [];
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;

            $proposal = $this->aiService->proposeFormattingRules(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawExistingRules: $existingRules,
                mergeMode: $mergeMode,
                rawCurrentState: is_array($validated['state'] ?? null) ? $validated['state'] : [],
                includeImpactPreview: (bool) ($validated['include_impact_preview'] ?? false),
            );

            return response()->json($proposal->toArray());
        });
    }

    public function impactPreview(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleImpactPreviewForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleImpactPreviewForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();
            $bridge = $this->formattingBridge ?? new ConditionalFormattingBridge;

            if (! $aiConfig instanceof AiConfig
                || ! $aiConfig->allowsDryRunPreview()
                || ! $bridge->isFeaturePresent()
                || ! $bridge->allowsConditionalFormatting($config)
                || ! $aiConfig->allowsConditionalFormatting()) {
                return $this->aiNotFoundResponse();
            }

            if (! $bridge->canManageConditionalFormatting($config, $request)
                || ! PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'kind' => ['required', 'string', 'in:conditional_formatting'],
                'state' => ['sometimes', 'array'],
                'rules' => ['required', 'array', 'max:50'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];

            $builder = TableBuilder::resolve($table, $config, $request);
            $visibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $col): bool => $col->isVisible($request),
            ));

            $rules = ConditionalFormattingSanitizer::validateOrFail(
                rawRules: $validated['rules'],
                config: $config,
                visibleColumns: $visibleColumns,
                builder: $builder,
                errorPrefix: 'rules',
                request: $request,
            );

            $queryState = $this->aiService->normalizeImpactState($table, $config, $state, $request);

            $resolver = $this->impactPreviewResolver
                ?? (Container::getInstance()->bound(AiImpactPreviewResolver::class)
                    ? Container::getInstance()->make(AiImpactPreviewResolver::class)
                    : new AiImpactPreviewResolver);

            $preview = $resolver->forConditionalFormatting(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                validatedRules: $rules,
                state: $queryState,
                request: $request,
            );

            return response()->json(['impact_preview' => $preview->toArray()]);
        });
    }

    public function formula(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleFormulaForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleFormulaForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsFormulaColumns()) {
                return $this->aiNotFoundResponse();
            }

            $bridge = $this->formulaBridge ?? Container::getInstance()->make(AiFormulaBridge::class);
            $bridgeConfig = $bridge->resolveConfig($table, $config, $request);

            if ($bridgeConfig === null) {
                return $this->aiNotFoundResponse();
            }

            if (! $bridgeConfig->authorizedToManage || ! PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string'],
                'state' => ['sometimes', 'array'],
                'existing_formula' => ['nullable', 'array'],
                'existing_formula.label' => ['sometimes', 'nullable', 'string', 'max:120'],
                'existing_formula.expression' => ['sometimes', 'nullable', 'string', 'max:1024'],
                'existing_formula.format' => ['sometimes', 'nullable', 'string', 'in:number,money,text,boolean,date'],
                'existing_formula.decimals' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:6'],
                'existing_formula.currency_code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
                'existing_formula.prefix' => ['sometimes', 'nullable', 'string', 'max:16'],
                'existing_formula.suffix' => ['sometimes', 'nullable', 'string', 'max:16'],
                'existing_formula.sql_sortable' => ['sometimes', 'boolean'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            /** @var array<string, mixed>|null $existingFormula */
            $existingFormula = is_array($validated['existing_formula'] ?? null) ? $validated['existing_formula'] : null;

            $proposal = $this->aiService->authorFormula(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawState: $state,
                rawExistingFormula: $existingFormula,
            );

            return response()->json($proposal->toArray());
        });
    }

    public function whatIf(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleWhatIfForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleWhatIfForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsWhatIfSimulation()) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'what_if_simulation', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse();
            }

            /** @var array<string, mixed> $rawInput */
            $rawInput = $request->all();

            if (is_array($rawInput['state'] ?? null)) {
                AiWhatIfSimulationValidator::assertNoPrototypePollution($rawInput['state'], 'state');
            }

            if (is_array($rawInput['spec_override'] ?? null)) {
                AiWhatIfSimulationValidator::assertNoPrototypePollution($rawInput['spec_override'], 'spec_override');
            }

            $validator = Validator::make($rawInput, [
                'prompt' => ['required_without:spec_override', 'nullable', 'string'],
                'state' => ['sometimes', 'array'],
                'spec_override' => ['sometimes', 'nullable', 'array'],
                'spec_override.target_column' => ['required_with:spec_override', 'string', 'max:128'],
                'spec_override.operation' => ['required_with:spec_override', 'string', 'in:discount_percent,markup_percent,multiply_percent,add_constant,set_constant,cap_max,floor_min'],
                'spec_override.value' => ['required_with:spec_override', 'numeric'],
                'spec_override.clamp_min' => ['nullable', 'numeric'],
                'spec_override.clamp_max' => ['nullable', 'numeric'],
                'spec_override.scope_application' => ['sometimes', 'string', 'in:active_view,full_table'],
                'spec_override.scope_patch' => ['sometimes', 'array'],
                'spec_override.group_by' => ['nullable', 'string', 'max:128'],
                'spec_override.scenario_label' => ['nullable', 'string', 'max:120'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $prompt = is_string($validated['prompt'] ?? null) ? $validated['prompt'] : null;
            /** @var array<string, mixed>|null $specOverride */
            $specOverride = is_array($validated['spec_override'] ?? null) ? $validated['spec_override'] : null;

            $result = $this->aiService->simulateWhatIf(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $prompt,
                rawCurrentState: $state,
                specOverride: $specOverride,
            );

            return response()->json($result->toArray());
        });
    }

    /**
     * @return array{0: TableConfig, 1: AiConfig|null, 2: JsonResponse|null}
     */
    private function resolveAuthorizedPromptLibraryConfig(AbstractTable $table, Request $request): array
    {
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();

        if (! $aiConfig instanceof AiConfig
            || ! $aiConfig->allowsPromptLibrary()
            || (! $aiConfig->allowsQuery() && ! $aiConfig->allowsSummarize())) {
            return [$config, null, $this->aiNotFoundResponse()];
        }

        if (! PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'list', $table, $config, $request)) {
            return [$config, null, $this->aiUnauthorizedResponse()];
        }

        return [$config, $aiConfig, null];
    }

    private function resolvePromptLibraryService(): AiPromptLibraryService
    {
        if ($this->promptLibraryService !== null) {
            return $this->promptLibraryService;
        }

        return Container::getInstance()->make(AiPromptLibraryService::class);
    }

    /**
     * @param  Closure(): JsonResponse  $callback
     */
    private function executeAiAction(Request $request, Closure $callback): JsonResponse
    {
        if ($this->isEmbedRequest($request)) {
            return $this->aiNotFoundResponse();
        }

        try {
            return $callback();
        } catch (AiDriverUnavailableException|AiRateLimitException|AiTokenBudgetExceededException|AiProposalException|InvalidAiTriageHandoffTokenException|TableQueryTimeoutException $e) {
            return $e->render($request);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'validation_failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (NotFoundHttpException) {
            return $this->aiNotFoundResponse();
        } catch (AuthorizationException) {
            return $this->aiUnauthorizedResponse();
        }
    }

    public function feedback(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleFeedbackForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleFeedbackForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();
            $service = $this->resolveProposalFeedbackService();

            if (! $aiConfig instanceof AiConfig
                || $service === null
                || ! $service->isEnabled()) {
                return $this->aiNotFoundResponse();
            }

            $validated = Validator::make($request->all(), [
                'proposal_id' => ['required', 'string', 'ulid'],
                'outcome' => ['required', 'string', Rule::in(['applied', 'undone', 'discarded'])],
            ])->validate();

            /** @var 'applied'|'undone'|'discarded' $outcome */
            $outcome = (string) $validated['outcome'];

            if (! $service->recordOutcome(
                table: $table,
                aiConfig: $aiConfig,
                request: $request,
                proposalId: (string) $validated['proposal_id'],
                outcome: $outcome,
            )) {
                return $this->aiNotFoundResponse();
            }

            return response()->json(null, 204);
        });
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

        return new AiProposalFeedbackService;
    }

    private function resolveHistorySanitizer(): AiHistorySanitizer
    {
        if ($this->historySanitizer !== null) {
            return $this->historySanitizer;
        }

        $container = Container::getInstance();

        if ($container->bound(AiHistorySanitizer::class)) {
            return $container->make(AiHistorySanitizer::class);
        }

        return new AiHistorySanitizer($container->make(AiQueryProposalValidator::class));
    }

    private function isEmbedRequest(Request $request): bool
    {
        if ($request->attributes->get('tabula.embed') === true) {
            return true;
        }

        $routeName = $request->route()?->getName();

        return is_string($routeName) && ($routeName === 'embed' || str_ends_with($routeName, '.embed'));
    }

    private function aiNotFoundResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.not_found'),
            'code' => 'not_found',
        ], 404);
    }

    private function aiUnauthorizedResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.unauthorized'),
            'code' => 'unauthorized',
        ], 403);
    }
}
