<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\TableAiService;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Imports\ImportConfig;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;

/**
 * Handles opt-in schema-constrained AI assistant requests: query translation, aggregate summarization, and import mapping assist.
 */
final class TableAiController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly TableAiService $aiService,
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?AiFormulaBridge $formulaBridge = null,
    ) {}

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

            $queryEnabled = $aiConfig->allowsQuery();
            $pinRowsEnabled = $config->allowsRowPinning() && $aiConfig->allowsPinRows();
            $compareConfigured = $aiConfig->allowsCompareRows()
                && ($this->compareSettingsResolver ?? new AiCompareRowsSettingsResolver)->isConfigured($table, $config, $request);

            if (! $queryEnabled && ! $pinRowsEnabled && ! $compareConfigured) {
                return $this->aiNotFoundResponse();
            }

            $canQuery = $queryEnabled && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
            $canPinRows = $pinRowsEnabled && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);
            $canCompareRows = $compareConfigured && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request);

            if (! $canQuery && ! $canPinRows && ! $canCompareRows) {
                return $this->aiUnauthorizedResponse();
            }

            $densities = array_map(static fn (TableDensity $d): string => $d->value, TableDensity::cases());
            $wrapModes = array_map(static fn (WrapMode $w): string => $w->value, WrapMode::cases());

            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string'],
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

            $proposal = $this->aiService->query(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawCurrentState: $state,
                mergeMode: $mergeMode,
                rawUiState: $uiState,
                clientPinnedRows: $clientPinnedRows,
            );

            $payload = $proposal->toArray();

            if ($payload['patch'] === []) {
                $payload['patch'] = new stdClass;
            }

            return response()->json($payload);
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
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $prompt = is_string($validated['prompt'] ?? null) ? $validated['prompt'] : null;

            $summary = $this->aiService->summarize(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawState: $state,
                rawPrompt: $prompt,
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
            );

            return response()->json($proposal->toArray());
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

    /**
     * @param  Closure(): JsonResponse  $callback
     */
    private function executeAiAction(Request $request, Closure $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (AiDriverUnavailableException|AiRateLimitException|AiProposalException $e) {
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
