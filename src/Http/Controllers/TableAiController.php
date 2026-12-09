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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\TableAiService;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Imports\ImportConfig;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;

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
                'prompt' => ['required', 'string'],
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
            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;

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
                rawPrompt: (string) $validated['prompt'],
                rawCurrentState: $state,
                mergeMode: $mergeMode,
                clientLinkedTables: $clientLinkedTables,
            );

            return response()->json($proposal->toArray());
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

    /**
     * @param  Closure(): JsonResponse  $callback
     */
    private function executeAiAction(Request $request, Closure $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (AiDriverUnavailableException|AiRateLimitException|AiProposalException|InvalidAiTriageHandoffTokenException|TableQueryTimeoutException $e) {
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
