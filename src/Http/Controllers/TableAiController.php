<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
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
