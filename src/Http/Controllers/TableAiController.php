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
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\Prompts\AiPromptInterpolator;
use Tabula\Ai\Prompts\AiPromptLibraryService;
use Tabula\Ai\TableAiService;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Exceptions\TableQueryTimeoutException;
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
        private readonly ?AiPromptLibraryService $promptLibraryService = null,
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

            if (! $aiConfig instanceof AiConfig || (! $aiConfig->allowsQuery() && ! $aiConfig->allowsRowDrillDown())) {
                return $this->aiNotFoundResponse();
            }

            $canQuery = $aiConfig->allowsQuery()
                && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
            $canDrillDownAuth = $aiConfig->allowsRowDrillDown()
                && PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request);

            if (! $canQuery && ! $canDrillDownAuth) {
                return $this->aiUnauthorizedResponse();
            }

            $validator = Validator::make($request->all(), [
                'prompt' => ['required_without:template_id', 'nullable', 'string'],
                'template_id' => ['required_without:prompt', 'nullable', 'string', 'max:128'],
                'template_params' => ['sometimes', 'array'],
                'state' => ['sometimes', 'array'],
                'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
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
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;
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

            $hasExpandableRow = $table->rowComponent() instanceof ExpandableRow;
            $linkBusMode = $aiConfig->getRowDrillDownLinkBusMode();
            $hasEffectiveLinkBus = match ($linkBusMode) {
                'disabled' => false,
                'enabled' => true,
                default => $aiConfig->getRowDrillDownLinkedTables() !== [] || $clientLinkedTables !== [],
            };

            if (! $canQuery && (! $canDrillDownAuth || (! $hasExpandableRow && ! $hasEffectiveLinkBus))) {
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
                clientLinkedTables: $clientLinkedTables,
                promptTemplateId: $templateId,
            );

            return response()->json($proposal->toArray());
        });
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
