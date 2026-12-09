<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\TableAiService;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exports\ExportConfig;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Imports\ImportConfig;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;

/**
 * Handles opt-in schema-constrained AI assistant requests: query translation, aggregate summarization, and import mapping assist.
 */
final class TableAiController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly TableAiService $aiService,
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

            if (! $aiConfig instanceof AiConfig || (! $aiConfig->allowsQuery() && ! $aiConfig->allowsAnyPrefill())) {
                return $this->aiNotFoundResponse();
            }

            $rawIntent = $request->input('intent');
            $requestedIntent = is_string($rawIntent) && $rawIntent !== '' ? strtolower(trim($rawIntent)) : 'auto';
            $authError = $this->authorizeQueryIntent($table, $config, $aiConfig, $request, $requestedIntent);

            if ($authError !== null) {
                return $authError;
            }

            $validator = Validator::make($request->all(), [
                'prompt' => ['required', 'string'],
                'state' => ['sometimes', 'array'],
                'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
                'intent' => ['nullable', 'string', 'in:auto,query,export,schedule,alert'],
            ]);

            if ($validator->fails()) {
                throw new ValidationException($validator);
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;
            $intent = is_string($validated['intent'] ?? null) && $validated['intent'] !== ''
                ? $validated['intent']
                : 'auto';

            $proposal = $this->aiService->query(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawCurrentState: $state,
                mergeMode: $mergeMode,
                intent: $intent,
            );

            return response()->json($proposal->toArray());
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

        if (! $this->hasAnyQueryOrPrefillConfigured($table, $aiConfig)) {
            return $this->aiNotFoundResponse();
        }

        $anyAuthorized = ($aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request))
            || ($aiConfig->allowsExportPrefill() && PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request))
            || ($aiConfig->allowsSchedulePrefill() && PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request))
            || ($aiConfig->allowsAlertPrefill() && PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request));

        return $anyAuthorized ? null : $this->aiUnauthorizedResponse();
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function hasAnyQueryOrPrefillConfigured(AbstractTable $table, AiConfig $aiConfig): bool
    {
        if ($aiConfig->allowsQuery()) {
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
