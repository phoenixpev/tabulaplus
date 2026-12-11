<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Ai\AiCompoundProposalComposer;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiHistorySanitizer;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\DTO\AiCompoundProposal;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Http\Concerns\HandlesAiControllerResponses;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;

/**
 * Handles opt-in composite multi-capability AI proposals (query + transient/draft formatting + optional saved view).
 */
final class TableAiCompoundController
{
    use HandlesAiControllerResponses;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly AiCompoundProposalComposer $composer,
        private readonly ?AiHistorySanitizer $historySanitizer = null,
    ) {}

    public function compose(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleComposeForTable($table, $request),
            checkContract: true,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleComposeForTable(AbstractTable $table, Request $request): JsonResponse
    {
        return $this->executeAiAction($request, function () use ($table, $request): JsonResponse {
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsCompoundProposals()) {
                return $this->aiNotFoundResponse();
            }

            if (! PolicyResolver::authorizeAi($aiConfig, 'compound_proposals', $table, $config, $request)) {
                return $this->aiUnauthorizedResponse($request, 'use the AI assistant');
            }

            $rawInput = $request->all();

            if (AiQueryProposalValidator::hasPrototypePollutionKeys($rawInput)) {
                throw ValidationException::withMessages([
                    'state' => ['Invalid prototype key in compound AI request payload.'],
                ]);
            }

            $densities = array_map(static fn (TableDensity $d): string => $d->value, TableDensity::cases());
            $wrapModes = array_map(static fn (WrapMode $w): string => $w->value, WrapMode::cases());

            $validator = Validator::make($rawInput, [
                'prompt' => ['required', 'string'],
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
                'ui_state.column_widths' => ['sometimes', 'array'],
                'ui_state.column_widths.*' => ['numeric'],
                'pinned_rows' => ['sometimes', 'array'],
                'pinned_rows.top' => ['sometimes', 'array', 'max:50'],
                'pinned_rows.top.*' => ['string', 'max:128'],
                'pinned_rows.bottom' => ['sometimes', 'array', 'max:50'],
                'pinned_rows.bottom.*' => ['string', 'max:128'],
                'response_locale' => self::responseLocaleRules(),
                'merge_mode' => ['nullable', 'string', 'in:merge,replace'],
                'formatting_merge_mode' => ['nullable', 'string', 'in:merge,replace'],
                'sections' => ['sometimes', 'array', 'max:3'],
                'sections.*' => ['string', 'in:query,formatting,saved_view'],
                'history' => ['sometimes', 'array'],
                'linked_tables' => ['sometimes', 'array', 'max:10'],
                'linked_tables.*' => ['string', 'regex:/^[a-zA-Z0-9_-]{1,64}$/'],
                'active_view_id' => ['nullable', 'string', 'max:128'],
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

            /** @var list<string> $requestedSections */
            $requestedSections = array_key_exists('sections', $validated) && is_array($validated['sections'])
                ? array_values(array_map('strval', $validated['sections']))
                : [AiCompoundProposal::SECTION_QUERY, AiCompoundProposal::SECTION_FORMATTING];

            $rawHistory = [];

            if ($aiConfig->allowsMultiTurn() && $request->has('history')) {
                $submittedHistory = $request->input('history');
                $this->resolveHistorySanitizer()->validateRawHistoryPayload($submittedHistory, $aiConfig);
                /** @var list<array<string, mixed>> $submittedHistory */
                $rawHistory = $submittedHistory;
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

            /** @var array<string, mixed> $state */
            $state = is_array($validated['state'] ?? null) ? $validated['state'] : [];
            /** @var array<string, mixed> $uiState */
            $uiState = is_array($validated['ui_state'] ?? null) ? $validated['ui_state'] : [];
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
            $rawResponseLocale = is_string($validated['response_locale'] ?? null) ? $validated['response_locale'] : null;
            $mergeMode = is_string($validated['merge_mode'] ?? null) ? $validated['merge_mode'] : null;
            $formattingMergeMode = is_string($validated['formatting_merge_mode'] ?? null) ? $validated['formatting_merge_mode'] : null;
            $activeViewId = is_string($validated['active_view_id'] ?? null) ? $validated['active_view_id'] : null;
            /** @var list<array{id: string, name: string, group?: string|null}> $clientViews */
            $clientViews = is_array($validated['client_views'] ?? null) ? array_values($validated['client_views']) : [];

            $proposal = $this->composer->compose(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: (string) $validated['prompt'],
                rawCurrentState: $state,
                rawUiState: $uiState,
                requestedSections: $requestedSections,
                mergeMode: $mergeMode,
                formattingMergeMode: $formattingMergeMode,
                rawHistory: $rawHistory,
                clientLinkedTables: $clientLinkedTables,
                activeViewId: $activeViewId,
                clientViews: $clientViews,
                clientPinnedRows: $clientPinnedRows,
                rawResponseLocale: $rawResponseLocale,
            );

            return response()->json([
                'compound_proposal' => $proposal->toWireArray(),
            ]);
        }, 'use the AI assistant');
    }
}
