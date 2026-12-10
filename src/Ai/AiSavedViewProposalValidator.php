<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiSavedViewContext;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\DTO\AiSavedViewProposal;
use Tabula\Ai\DTO\AiSavedViewUiPatch;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\PreferenceStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\Filter;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\SavedViewData;

/**
 * Validates untrusted AI Saved View proposals through AiQueryProposalValidator + TableRequestValidator
 * and SavedViewData::migrateAndSanitize(), enforcing quotas, sharing/locking permissions, and
 * locked/preset duplicate-to-personal safeguards without ever writing to PreferenceStore.
 */
final class AiSavedViewProposalValidator
{
    /** @var list<string> */
    private const array QUERY_STATE_KEYS = [
        'search',
        'sort',
        'per_page',
        'tab',
        'filter_presets',
        'group_by',
        'mode',
    ];

    public function __construct(
        private readonly AiQueryProposalValidator $queryValidator,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?AiFormattingProposalValidator $formattingValidator = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState
     * @param  list<array{id: string, name: string, group?: string|null}>  $clientViews
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiSavedViewDriverResponse $response,
        AiSavedViewContext $viewContext,
        array $currentState,
        array $currentUiState,
        Request $request,
        ?PreferenceStore $store = null,
        array $clientViews = [],
        bool $cached = false,
    ): AiSavedViewProposal {
        $builder = TableBuilder::resolve($table, $config, $request);
        $columnMeta = $this->resolveColumnMeta($builder, $aiConfig, $request);
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $preferenceManager = $this->resolvePreferenceManager();

        if ($store === null && $preferenceManager !== null) {
            $store = $preferenceManager->resolveForTable($config);
        }

        $isServerBacked = $store?->isServerBacked() ?? false;

        $ambiguities = $this->sanitizeStringList($response->ambiguities, 240, 10);
        $droppedFields = [];
        $warnings = [];

        $rawOp = strtolower(trim($response->operation));
        $operation = $rawOp === 'update' ? 'update' : 'create';
        $convertedFromUpdate = false;
        $blockedTarget = null;
        $duplicateSourceViewId = null;
        $targetView = null;
        $migratedTarget = null;

        if ($operation === 'update') {
            $rawTargetId = is_string($response->targetViewId) && trim($response->targetViewId) !== ''
                ? trim($response->targetViewId)
                : $viewContext->activeViewId;

            if ($rawTargetId === null || $rawTargetId === '') {
                $operation = 'create';
                $ambiguities[] = 'No target saved view was active or specified; creating a new view instead.';
            } else {
                $resolvedTarget = $this->resolveTargetView(
                    targetId: $rawTargetId,
                    table: $table,
                    config: $config,
                    builder: $builder,
                    request: $request,
                    store: $store,
                    clientViews: $clientViews,
                );

                if ($resolvedTarget === null) {
                    $droppedFields[] = 'target_view_id';
                    $operation = 'create';
                    $ambiguities[] = 'The referenced saved view could not be found; creating a new view instead.';
                } else {
                    $migratedTarget = $resolvedTarget->migrateAndSanitize(
                        $table,
                        $config,
                        $columnMeta['visible_columns'],
                        $visibleFilters,
                        $request,
                        $builder,
                    );

                    $blockReason = $this->resolveBlockReason(
                        target: $resolvedTarget,
                        config: $config,
                        request: $request,
                        isServerBacked: $isServerBacked,
                        preferenceManager: $preferenceManager,
                    );

                    if ($blockReason !== null) {
                        $blockedName = $this->sanitizeText($resolvedTarget->name, 120);
                        $operation = 'create';
                        $convertedFromUpdate = true;
                        $blockedTarget = [
                            'view_id' => $resolvedTarget->id,
                            'name' => $blockedName,
                            'reason' => $blockReason,
                        ];
                        $duplicateSourceViewId = $resolvedTarget->id;
                        $warnings[] = match ($blockReason) {
                            'preset' => trans('tabula::tabula.ai.saved_view_preset_notice', ['name' => $blockedName]),
                            'locked' => trans('tabula::tabula.ai.saved_view_locked_notice', ['name' => $blockedName]),
                            default => trans('tabula::tabula.ai.saved_view_not_owner_notice', ['name' => $blockedName]),
                        };
                    } else {
                        $targetView = $resolvedTarget;
                    }
                }
            }
        }

        $usedCount = $viewContext->ownedViewsCount;
        $maxViews = max(1, $viewContext->maxViewsPerUser);

        if ($operation === 'create' && $isServerBacked && $usedCount >= $maxViews) {
            throw AiProposalException::viewQuotaExceeded($usedCount, $maxViews);
        }

        $cleanAiName = is_string($response->name) ? $this->sanitizeText($response->name, 120) : '';
        $aiProvidedName = $cleanAiName !== '';

        if ($convertedFromUpdate && $migratedTarget !== null) {
            $name = ($aiProvidedName && mb_strtolower($cleanAiName) !== mb_strtolower($migratedTarget->name))
                ? $cleanAiName
                : Str::limit($migratedTarget->name.' (Copy)', 120, '');
            $group = $response->group !== null
                ? ($this->sanitizeNullableText($response->group, 80) ?? $migratedTarget->group)
                : $migratedTarget->group;
            $isDefault = (bool) ($response->isDefault ?? false);
            $isPinned = (bool) ($response->isPinned ?? false);
            $isShared = false;
            $isLocked = false;

            if ($response->isShared === true && ! $viewContext->canShare) {
                $droppedFields[] = 'is_shared';
                $warnings[] = trans('tabula::tabula.ai.saved_view_share_downgraded');
            }

            if ($response->isLocked === true && ! $viewContext->canLock) {
                $droppedFields[] = 'is_locked';
                $warnings[] = trans('tabula::tabula.ai.saved_view_lock_downgraded');
            }
        } elseif ($operation === 'update' && $targetView !== null && $migratedTarget !== null) {
            $name = $aiProvidedName ? $cleanAiName : $this->sanitizeText($migratedTarget->name, 120);
            $group = $response->group !== null
                ? $this->sanitizeNullableText($response->group, 80)
                : $migratedTarget->group;
            $isOwner = $isServerBacked && $preferenceManager !== null
                ? $preferenceManager->isViewOwner($targetView, $request)
                : true;
            $isDefault = $isOwner
                ? ($response->isDefault ?? $migratedTarget->isDefault)
                : false;
            $isPinned = $response->isPinned ?? $migratedTarget->isPinned;
            $isShared = $response->isShared ?? $migratedTarget->isShared;
            $isLocked = $response->isLocked ?? $migratedTarget->isLocked;
        } else {
            $name = $aiProvidedName ? $cleanAiName : 'Custom View';

            if (! $aiProvidedName) {
                $ambiguities[] = 'No view name was specified; using a default name that you can edit before saving.';
            }

            $group = $response->group !== null ? $this->sanitizeNullableText($response->group, 80) : null;
            $isDefault = (bool) ($response->isDefault ?? false);
            $isPinned = (bool) ($response->isPinned ?? false);
            $isShared = (bool) ($response->isShared ?? false);
            $isLocked = (bool) ($response->isLocked ?? false);
        }

        if ($isShared && ! $viewContext->canShare) {
            $isShared = false;
            $droppedFields[] = 'is_shared';
            $warnings[] = trans('tabula::tabula.ai.saved_view_share_downgraded');
        }

        if ($isLocked && (! $viewContext->canLock || ! $isShared)) {
            $isLocked = false;
            $droppedFields[] = 'is_locked';
            $warnings[] = trans('tabula::tabula.ai.saved_view_lock_downgraded');
        }

        if (! $isShared) {
            $isLocked = false;
        }

        $baseState = $this->resolveBaseState($migratedTarget, $currentState, $currentUiState, $isServerBacked);

        $stateResult = $this->queryValidator->validatePatchForSavedView(
            table: $table,
            config: $config,
            schema: $schema,
            rawStatePatch: $response->statePatch,
            baseState: $baseState,
            request: $request,
            ambiguities: $ambiguities,
        );

        $statePatch = $stateResult['patch'];
        $validatedQueryState = $stateResult['validated_state'];
        $appliedChips = $stateResult['applied_chips'];
        $droppedFields = array_merge($droppedFields, $stateResult['dropped_fields']);

        $baseColumns = is_array($baseState['columns'] ?? null) ? $baseState['columns'] : [];

        $uiPatch = $this->validateUiPatch(
            rawUiPatch: $response->uiPatch,
            baseColumns: $baseColumns,
            config: $config,
            columnMeta: $columnMeta,
            droppedFields: $droppedFields,
            warnings: $warnings,
        );

        [
            $formattingRules,
            $formattingMergeMode,
            $formattingChips,
            $formattingDroppedRules,
            $formattingWarnings,
            $formattingDroppedTokens,
            $hasNewFormattingRules,
        ] = $this->resolveFormattingRules(
            response: $response,
            viewContext: $viewContext,
            baseState: $baseState,
            config: $config,
            aiConfig: $aiConfig,
            visibleColumns: $columnMeta['visible_columns'],
            builder: $builder,
            request: $request,
            ambiguities: $ambiguities,
        );

        foreach ($formattingWarnings as $fWarn) {
            $warnings[] = $fWarn;
        }

        foreach ($formattingDroppedTokens as $fDrop) {
            $droppedFields[] = $fDrop;
        }

        if ($hasNewFormattingRules && $formattingRules !== null) {
            $uiPatch = new AiSavedViewUiPatch(
                visibleColumns: $uiPatch->visibleColumns,
                columnOrder: $uiPatch->columnOrder,
                pinnedLeft: $uiPatch->pinnedLeft,
                pinnedRight: $uiPatch->pinnedRight,
                columnWidths: $uiPatch->columnWidths,
                columnsMode: $uiPatch->columnsMode,
                formattingRules: $formattingRules,
            );
        }

        $droppedFields = array_values(array_unique($droppedFields));

        if ($operation === 'update' && $migratedTarget !== null) {
            $metadataChanged = $name !== $migratedTarget->name
                || $group !== $migratedTarget->group
                || $isShared !== $migratedTarget->isShared
                || $isDefault !== $migratedTarget->isDefault
                || $isPinned !== $migratedTarget->isPinned
                || $isLocked !== $migratedTarget->isLocked;

            if ($statePatch === [] && $uiPatch->isEmpty() && ! $metadataChanged && ! $hasNewFormattingRules) {
                throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
            }
        } elseif ($convertedFromUpdate) {
            if ($statePatch === [] && $uiPatch->isEmpty() && $droppedFields !== [] && ! $aiProvidedName && ! $hasNewFormattingRules) {
                throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
            }
        } elseif ($statePatch === [] && $uiPatch->isEmpty() && ! $aiProvidedName && ! $hasNewFormattingRules) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $mergedCandidateState = $this->buildCandidateSavedViewState(
            validatedQueryState: $validatedQueryState->toArray(),
            baseState: $baseState,
            statePatch: $statePatch,
            uiPatch: $uiPatch,
            columnMeta: $columnMeta,
            config: $config,
        );

        $candidateView = new SavedViewData(
            id: $targetView?->id ?? '',
            name: $name,
            group: $group,
            isPreset: false,
            isShared: $isShared,
            isLocked: $isLocked,
            isPinned: $isPinned,
            isDefault: $isDefault,
            canEdit: true,
            state: $mergedCandidateState,
            schemaVersion: $table->schemaVersion(),
        );

        $sanitizedView = $candidateView->migrateAndSanitize(
            $table,
            $config,
            $columnMeta['visible_columns'],
            $visibleFilters,
            $request,
            $builder,
        );

        $columnChips = $this->buildColumnChips($uiPatch, $baseColumns, $columnMeta['visible_by_key']);

        return new AiSavedViewProposal(
            proposalId: (string) Str::ulid(),
            schemaHash: $schema->schemaHash,
            operation: $operation,
            targetViewId: $targetView?->id,
            convertedFromUpdate: $convertedFromUpdate,
            blockedTarget: $blockedTarget,
            duplicateSourceViewId: $duplicateSourceViewId,
            name: $name,
            group: $group,
            isShared: $isShared,
            isDefault: $isDefault,
            isPinned: $isPinned,
            isLocked: $isLocked,
            statePatch: $statePatch,
            uiPatch: $uiPatch->toArray(),
            proposedState: $sanitizedView->state,
            appliedChips: $appliedChips,
            columnChips: $columnChips,
            permissions: [
                'can_share' => $viewContext->canShare,
                'can_lock' => $viewContext->canLock,
            ],
            quota: [
                'used' => $usedCount,
                'max' => $maxViews,
                'remaining' => max(0, $maxViews - $usedCount),
            ],
            explanation: $this->sanitizeText($response->explanation, 500),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: array_values(array_unique($ambiguities)),
            droppedFields: $droppedFields,
            warnings: array_values(array_unique($warnings)),
            cached: $cached,
            usage: $response->usage,
            formattingRules: $hasNewFormattingRules ? ($formattingRules ?? []) : [],
            formattingMergeMode: $formattingMergeMode,
            formattingChips: $formattingChips,
            formattingDroppedRules: $formattingDroppedRules,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array{id: string, name: string, group?: string|null}>  $clientViews
     */
    private function resolveTargetView(
        string $targetId,
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        ?PreferenceStore $store,
        array $clientViews,
    ): ?SavedViewData {
        foreach ($builder->presetViews() as $preset) {
            if (! $preset->isAuthorized($request)) {
                continue;
            }

            if ($preset->getId() === $targetId || $preset->getKey() === $targetId) {
                return $preset->toSavedViewData($table->schemaVersion());
            }
        }

        if ($store !== null && $store->isServerBacked()) {
            foreach ($store->listViews($request, $table->name()) as $savedView) {
                if ($savedView->id === $targetId) {
                    return $savedView;
                }
            }

            return null;
        }

        if ($config->getPreferenceDriver() === 'client') {
            foreach ($clientViews as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $id = is_string($entry['id'] ?? null) ? trim($entry['id']) : '';

                if ($id === '' || str_starts_with($id, 'preset:') || $id !== $targetId) {
                    continue;
                }

                $name = is_string($entry['name'] ?? null) ? $this->sanitizeText($entry['name'], 120) : '';

                if ($name === '') {
                    return null;
                }

                return new SavedViewData(
                    id: $id,
                    name: $name,
                    group: $this->sanitizeNullableText(is_string($entry['group'] ?? null) ? $entry['group'] : null, 80),
                    isPreset: false,
                    isShared: false,
                    isLocked: false,
                    canEdit: true,
                    state: [],
                );
            }
        }

        return null;
    }

    /**
     * @return 'preset'|'locked'|'not_owner'|null
     */
    private function resolveBlockReason(
        SavedViewData $target,
        TableConfig $config,
        Request $request,
        bool $isServerBacked,
        ?PreferenceManager $preferenceManager,
    ): ?string {
        if ($target->isPreset) {
            return 'preset';
        }

        if ($target->isLocked && ! $config->canManageLockedViews($request)) {
            return 'locked';
        }

        if ($isServerBacked) {
            $canEdit = $preferenceManager !== null
                ? $preferenceManager->canEditView($target, $request, $config)
                : $target->canEdit;

            if (! $canEdit) {
                return 'not_owner';
            }
        } elseif (! $target->canEdit) {
            return 'not_owner';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState
     * @return array<string, mixed>
     */
    private function resolveBaseState(
        ?SavedViewData $migratedTarget,
        array $currentState,
        array $currentUiState,
        bool $isServerBacked,
    ): array {
        if ($migratedTarget !== null && ($isServerBacked || $migratedTarget->isPreset || $migratedTarget->state !== [])) {
            return $migratedTarget->state;
        }

        $base = $currentState;

        if (isset($currentUiState['columns']) && is_array($currentUiState['columns'])) {
            $base['columns'] = $currentUiState['columns'];
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $rawUiPatch
     * @param  array<string, mixed>  $baseColumns
     * @param  array{
     *     visible_columns: list<Column<mixed>>,
     *     visible_by_key: array<string, Column<mixed>>,
     *     all_visible_keys: list<string>,
     *     ai_permitted_set: array<string, true>,
     *     pinnable_set: array<string, true>,
     *     non_toggleable_keys: list<string>,
     * }  $columnMeta
     * @param  list<string>  $droppedFields
     * @param  list<string>  $warnings
     */
    private function validateUiPatch(
        array $rawUiPatch,
        array $baseColumns,
        TableConfig $config,
        array $columnMeta,
        array &$droppedFields,
        array &$warnings,
    ): AiSavedViewUiPatch {
        if ($rawUiPatch === []) {
            return new AiSavedViewUiPatch;
        }

        foreach ($rawUiPatch as $rawKey => $_) {
            $key = (string) $rawKey;

            if (AiQueryProposalValidator::isPrototypePollutionKey($key) || ! in_array($key, ['columns', 'columns_mode'], true)) {
                $droppedFields[] = $key === 'columns' || AiQueryProposalValidator::isPrototypePollutionKey($key)
                    ? $key
                    : "ui_patch.{$key}";
            }
        }

        $rawMode = $rawUiPatch['columns_mode'] ?? null;
        $rawColumns = is_array($rawUiPatch['columns'] ?? null) ? $rawUiPatch['columns'] : null;

        if ($rawColumns === null) {
            if (array_key_exists('columns', $rawUiPatch)) {
                $droppedFields[] = 'columns';
            }

            return new AiSavedViewUiPatch;
        }

        if ($rawMode === null && is_string($rawColumns['columns_mode'] ?? null)) {
            $rawMode = $rawColumns['columns_mode'];
        } elseif ($rawMode === null && is_string($rawColumns['mode'] ?? null)) {
            $rawMode = $rawColumns['mode'];
        }

        $columnsMode = is_string($rawMode) && strtolower(trim($rawMode)) === 'only' ? 'only' : 'merge';

        foreach ($rawColumns as $subKey => $_) {
            $strSub = (string) $subKey;

            if (AiQueryProposalValidator::isPrototypePollutionKey($strSub)
                || ! in_array($strSub, ['visible', 'order', 'pinned', 'widths', 'columns_mode', 'mode'], true)) {
                $droppedFields[] = "columns.{$strSub}";
            }
        }

        $aiPermittedSet = $columnMeta['ai_permitted_set'];
        $pinnableSet = $columnMeta['pinnable_set'];
        $visibleByKey = $columnMeta['visible_by_key'];
        $nonToggleableKeys = $columnMeta['non_toggleable_keys'];

        $visibleColumns = null;

        if (array_key_exists('visible', $rawColumns)) {
            if (! $config->allowsColumnVisibility() || ! is_array($rawColumns['visible'])) {
                $droppedFields[] = 'columns.visible';
            } else {
                $validVisible = [];

                foreach ($rawColumns['visible'] as $rawItemKey => $item) {
                    if (AiQueryProposalValidator::isPrototypePollutionKey($rawItemKey)
                        || ! is_string($item)
                        || AiQueryProposalValidator::isPrototypePollutionKey($item)
                        || ! isset($aiPermittedSet[$item])) {
                        $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                        $droppedFields[] = "columns.visible{$suffix}";

                        continue;
                    }

                    if (! in_array($item, $validVisible, true)) {
                        $validVisible[] = $item;
                    }
                }

                if ($validVisible === []) {
                    $droppedFields[] = 'columns.visible';
                } else {
                    foreach ($nonToggleableKeys as $ntKey) {
                        if (isset($aiPermittedSet[$ntKey]) && ! in_array($ntKey, $validVisible, true)) {
                            $validVisible[] = $ntKey;
                            $label = $visibleByKey[$ntKey]->getLabel();
                            $warnings[] = "Required column '{$label}' cannot be hidden and was kept visible.";
                        }
                    }

                    $visibleColumns = $validVisible;
                }
            }
        }

        $columnOrder = null;

        if (array_key_exists('order', $rawColumns)) {
            if (! $config->allowsColumnOrdering() || ! is_array($rawColumns['order'])) {
                $droppedFields[] = 'columns.order';
            } else {
                $validOrder = [];

                foreach ($rawColumns['order'] as $rawItemKey => $item) {
                    if (AiQueryProposalValidator::isPrototypePollutionKey($rawItemKey)
                        || ! is_string($item)
                        || AiQueryProposalValidator::isPrototypePollutionKey($item)
                        || ! isset($aiPermittedSet[$item])) {
                        $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                        $droppedFields[] = "columns.order{$suffix}";

                        continue;
                    }

                    if (! in_array($item, $validOrder, true)) {
                        $validOrder[] = $item;
                    }
                }

                if ($validOrder === []) {
                    $droppedFields[] = 'columns.order';
                } else {
                    $columnOrder = $validOrder;
                }
            }
        }

        $pinnedLeft = null;
        $pinnedRight = null;

        if (array_key_exists('pinned', $rawColumns)) {
            if (! $config->allowsColumnPinning() || ! is_array($rawColumns['pinned'])) {
                $droppedFields[] = 'columns.pinned';
            } else {
                $rawPinned = $rawColumns['pinned'];
                $hadInputPins = false;
                $validLeft = [];
                $validRight = [];

                foreach (array_keys($rawPinned) as $rawPinnedKey) {
                    if (AiQueryProposalValidator::isPrototypePollutionKey($rawPinnedKey)) {
                        $droppedFields[] = "columns.pinned.{$rawPinnedKey}";
                    }
                }

                if (isset($rawPinned['left'])) {
                    if (! is_array($rawPinned['left'])) {
                        $droppedFields[] = 'columns.pinned.left';
                    } else {
                        foreach ($rawPinned['left'] as $rawItemKey => $item) {
                            $hadInputPins = true;

                            if (AiQueryProposalValidator::isPrototypePollutionKey($rawItemKey)
                                || ! is_string($item)
                                || AiQueryProposalValidator::isPrototypePollutionKey($item)
                                || ! isset($aiPermittedSet[$item])
                                || ! isset($pinnableSet[$item])) {
                                $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                                $droppedFields[] = "columns.pinned{$suffix}";

                                continue;
                            }

                            if (! in_array($item, $validLeft, true)) {
                                $validLeft[] = $item;
                            }
                        }
                    }
                }

                if (isset($rawPinned['right'])) {
                    if (! is_array($rawPinned['right'])) {
                        $droppedFields[] = 'columns.pinned.right';
                    } else {
                        foreach ($rawPinned['right'] as $rawItemKey => $item) {
                            $hadInputPins = true;

                            if (AiQueryProposalValidator::isPrototypePollutionKey($rawItemKey)
                                || ! is_string($item)
                                || AiQueryProposalValidator::isPrototypePollutionKey($item)
                                || ! isset($aiPermittedSet[$item])
                                || ! isset($pinnableSet[$item])) {
                                $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                                $droppedFields[] = "columns.pinned{$suffix}";

                                continue;
                            }

                            if (! in_array($item, $validLeft, true) && ! in_array($item, $validRight, true)) {
                                $validRight[] = $item;
                            }
                        }
                    }
                }

                $baseLeft = is_array($baseColumns['pinned']['left'] ?? null) ? $baseColumns['pinned']['left'] : [];
                $baseRight = is_array($baseColumns['pinned']['right'] ?? null) ? $baseColumns['pinned']['right'] : [];
                $baseHasPins = $baseLeft !== [] || $baseRight !== [];

                if ($validLeft !== [] || $validRight !== []) {
                    $pinnedLeft = array_key_exists('left', $rawPinned) ? $validLeft : null;
                    $pinnedRight = array_key_exists('right', $rawPinned) ? $validRight : null;
                } elseif ($hadInputPins) {
                    $droppedFields[] = 'columns.pinned';
                } elseif ($baseHasPins && (array_key_exists('left', $rawPinned) || array_key_exists('right', $rawPinned))) {
                    $pinnedLeft = array_key_exists('left', $rawPinned) ? [] : null;
                    $pinnedRight = array_key_exists('right', $rawPinned) ? [] : null;
                }
            }
        }

        $columnWidths = null;

        if (array_key_exists('widths', $rawColumns)) {
            if (! $config->allowsColumnResizing() || ! is_array($rawColumns['widths'])) {
                $droppedFields[] = 'columns.widths';
            } else {
                $validWidths = [];
                $hadWidthInputs = false;

                foreach ($rawColumns['widths'] as $rawColKey => $rawWidth) {
                    $hadWidthInputs = true;
                    $colKey = (string) $rawColKey;

                    if (AiQueryProposalValidator::isPrototypePollutionKey($colKey) || ! isset($aiPermittedSet[$colKey])) {
                        $droppedFields[] = "columns.widths.{$colKey}";

                        continue;
                    }

                    if ($rawWidth === null) {
                        continue;
                    }

                    if (! (is_int($rawWidth) || (is_float($rawWidth) && is_finite($rawWidth))) || $rawWidth <= 0) {
                        $droppedFields[] = "columns.widths.{$colKey}";

                        continue;
                    }

                    $clamped = max(40.0, min(1200.0, (float) $rawWidth));
                    $validWidths[$colKey] = floor($clamped) === $clamped ? (int) $clamped : $clamped;
                }

                if ($validWidths !== []) {
                    $columnWidths = $validWidths;
                } elseif ($hadWidthInputs) {
                    $droppedFields[] = 'columns.widths';
                }
            }
        }

        return new AiSavedViewUiPatch(
            visibleColumns: $visibleColumns,
            columnOrder: $columnOrder,
            pinnedLeft: $pinnedLeft,
            pinnedRight: $pinnedRight,
            columnWidths: $columnWidths,
            columnsMode: $columnsMode,
        );
    }

    /**
     * @param  array<string, mixed>  $validatedQueryState
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $statePatch
     * @param  array{
     *     visible_columns: list<Column<mixed>>,
     *     visible_by_key: array<string, Column<mixed>>,
     *     all_visible_keys: list<string>,
     *     ai_permitted_set: array<string, true>,
     *     pinnable_set: array<string, true>,
     *     non_toggleable_keys: list<string>,
     * }  $columnMeta
     * @return array<string, mixed>
     */
    private function buildCandidateSavedViewState(
        array $validatedQueryState,
        array $baseState,
        array $statePatch,
        AiSavedViewUiPatch $uiPatch,
        array $columnMeta,
        ?TableConfig $config = null,
    ): array {
        $activeFilters = [];
        $rawFilters = is_array($validatedQueryState['filters'] ?? null) ? $validatedQueryState['filters'] : [];

        foreach ($rawFilters as $fKey => $fValue) {
            if ($fValue === null || $fValue === '' || $fValue === []) {
                continue;
            }

            $activeFilters[(string) $fKey] = $fValue;
        }

        $candidate = [
            'filters' => $activeFilters,
        ];

        foreach (self::QUERY_STATE_KEYS as $key) {
            if (array_key_exists($key, $statePatch) || array_key_exists($key, $baseState)) {
                $candidate[$key] = $validatedQueryState[$key] ?? null;
            }
        }

        $baseColumns = is_array($baseState['columns'] ?? null) ? $baseState['columns'] : [];
        $visibleByKey = $columnMeta['visible_by_key'];
        $aiPermittedSet = $columnMeta['ai_permitted_set'];
        $mergedColumns = [];

        $baseVisible = [];

        if (isset($baseColumns['visible']) && is_array($baseColumns['visible'])) {
            foreach ($baseColumns['visible'] as $colKey) {
                if (is_string($colKey) && isset($visibleByKey[$colKey]) && ! in_array($colKey, $baseVisible, true)) {
                    $baseVisible[] = $colKey;
                }
            }
        }

        if ($uiPatch->visibleColumns !== null) {
            $nextVisible = $uiPatch->visibleColumns;

            foreach ($columnMeta['non_toggleable_keys'] as $ntKey) {
                if (! in_array($ntKey, $nextVisible, true)) {
                    $nextVisible[] = $ntKey;
                }
            }

            if ($uiPatch->columnsMode !== 'only') {
                foreach ($baseVisible as $baseColKey) {
                    if (! isset($aiPermittedSet[$baseColKey]) && ! in_array($baseColKey, $nextVisible, true)) {
                        $nextVisible[] = $baseColKey;
                    }
                }
            }

            $mergedColumns['visible'] = array_values(array_unique($nextVisible));
        } elseif ($baseVisible !== []) {
            $mergedColumns['visible'] = $baseVisible;
        }

        $baseOrder = [];

        if (isset($baseColumns['order']) && is_array($baseColumns['order'])) {
            foreach ($baseColumns['order'] as $colKey) {
                if (is_string($colKey) && isset($visibleByKey[$colKey]) && ! in_array($colKey, $baseOrder, true)) {
                    $baseOrder[] = $colKey;
                }
            }
        }

        if ($uiPatch->columnOrder !== null) {
            $nextOrder = $uiPatch->columnOrder;

            foreach ($baseOrder as $baseColKey) {
                if (! in_array($baseColKey, $nextOrder, true)) {
                    $nextOrder[] = $baseColKey;
                }
            }

            $mergedColumns['order'] = array_values(array_unique($nextOrder));
        } elseif ($baseOrder !== []) {
            $mergedColumns['order'] = $baseOrder;
        }

        if ($uiPatch->pinnedLeft !== null || $uiPatch->pinnedRight !== null) {
            $left = $uiPatch->pinnedLeft ?? (is_array($baseColumns['pinned']['left'] ?? null) ? array_values(array_map('strval', $baseColumns['pinned']['left'])) : []);
            $right = $uiPatch->pinnedRight ?? (is_array($baseColumns['pinned']['right'] ?? null) ? array_values(array_map('strval', $baseColumns['pinned']['right'])) : []);
            $cleanLeft = array_values(array_unique($left));
            $cleanRight = array_values(array_diff(array_unique($right), $cleanLeft));

            $mergedColumns['pinned'] = [
                'left' => $cleanLeft,
                'right' => $cleanRight,
            ];
        } elseif (isset($baseColumns['pinned']) && is_array($baseColumns['pinned'])) {
            $mergedColumns['pinned'] = $baseColumns['pinned'];
        }

        $baseWidths = [];

        if (isset($baseColumns['widths']) && is_array($baseColumns['widths'])) {
            foreach ($baseColumns['widths'] as $colKey => $width) {
                if (isset($visibleByKey[(string) $colKey]) && (is_int($width) || is_float($width)) && $width > 0) {
                    $baseWidths[(string) $colKey] = $width;
                }
            }
        }

        if ($uiPatch->columnWidths !== null) {
            $mergedColumns['widths'] = array_merge($baseWidths, $uiPatch->columnWidths);
        } elseif ($baseWidths !== []) {
            $mergedColumns['widths'] = $baseWidths;
        }

        if ($mergedColumns !== []) {
            $candidate['columns'] = $mergedColumns;
        }

        if ($uiPatch->formattingRules !== null) {
            $candidate['formatting_rules'] = $uiPatch->formattingRules;
        } elseif ($config !== null
            && $config->allowsConditionalFormatting()
            && isset($baseState['formatting_rules'])
            && is_array($baseState['formatting_rules'])
        ) {
            $candidate['formatting_rules'] = $baseState['formatting_rules'];
        }

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $baseState
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $ambiguities
     * @return array{
     *     0: list<array<string, mixed>>|null,
     *     1: string,
     *     2: list<array{type: string, key: string, label: string, value_label: string}>,
     *     3: list<array{index: int, name: ?string, reason: string}>,
     *     4: list<string>,
     *     5: list<string>,
     *     6: bool,
     * }
     */
    private function resolveFormattingRules(
        AiSavedViewDriverResponse $response,
        AiSavedViewContext $viewContext,
        array $baseState,
        TableConfig $config,
        AiConfig $aiConfig,
        array $visibleColumns,
        TableBuilder $builder,
        Request $request,
        array &$ambiguities,
    ): array {
        $rawMerge = $response->formattingMergeMode ?? $viewContext->formattingMergeMode;
        $mergeMode = strtolower(trim($rawMerge)) === 'replace' ? 'replace' : 'merge';

        if (! $viewContext->allowFormattingRules || $response->formattingRules === []) {
            return [null, $mergeMode, [], [], [], [], false];
        }

        $bridge = $this->formattingBridge ?? new ConditionalFormattingBridge;
        $sanitizer = $bridge->resolveRuleSanitizer();

        if (! $bridge->isFeaturePresent() || $sanitizer === null) {
            return [null, $mergeMode, [], [], [], [], false];
        }

        $formattingValidator = $this->formattingValidator ?? new AiFormattingProposalValidator($sanitizer, $bridge);

        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $eligibleColumns = [];
        foreach ($visibleColumns as $column) {
            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            if (method_exists($column, 'isConditionallyFormattable') && ! $column->isConditionallyFormattable()) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || ($column->getJsonPath() !== null && TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes))
            ) {
                continue;
            }

            $eligibleColumns[$colKey] = true;
        }

        $allowedFieldKeys = [];
        $fieldResolver = $bridge->resolveFieldResolver();

        if ($fieldResolver !== null) {
            foreach ($fieldResolver->resolve($visibleColumns, $builder, $request) as $rawField) {
                if (is_array($rawField) && is_string($rawField['key'] ?? null) && isset($eligibleColumns[$rawField['key']])) {
                    $allowedFieldKeys[$rawField['key']] = true;
                }
            }
        } else {
            $allowedFieldKeys = $eligibleColumns;
        }

        $rawBaseRules = $baseState['formatting_rules'] ?? [];
        $sanitizedExistingBase = is_array($rawBaseRules)
            ? $sanitizer->sanitizeForRead($rawBaseRules, $config, $visibleColumns, $builder)
            : [];
        $baseRules = $mergeMode === 'merge' ? $sanitizedExistingBase : [];

        $effectiveMaxRules = max(
            1,
            $viewContext->formattingMaxRules > 0
                ? $viewContext->formattingMaxRules
                : $bridge->getFormattingMaxRules($config),
        );

        $sanitized = $formattingValidator->sanitizeRuleList(
            rawRules: $response->formattingRules,
            baseRules: $baseRules,
            sanitizer: $sanitizer,
            config: $config,
            visibleColumns: $visibleColumns,
            builder: $builder,
            allowedFieldKeys: $allowedFieldKeys,
            sensitiveKeys: $sensitiveKeys,
            sensitiveAttributes: $sensitiveAttributes,
            excludedColumns: $excludedColumns,
            maxRules: $effectiveMaxRules,
            maxAccept: max(0, $effectiveMaxRules - count($baseRules)),
            idPrefix: 'tb_ai_fmt_',
            forceFreshId: true,
            tokenPrefix: 'formatting_rules.',
            ambiguities: $ambiguities,
        );

        $droppedRules = $sanitized['dropped_rules'];
        $droppedTokens = $sanitized['dropped_tokens'];
        $acceptedEntries = $sanitized['accepted_entries'];
        $warnings = [];

        if ($acceptedEntries === []) {
            $warnings[] = (string) trans('tabula::tabula.ai.saved_view_formatting.invalid_subset_warning');
            $kept = $sanitizedExistingBase !== [] ? $sanitizedExistingBase : null;

            return [$kept, $mergeMode, [], $droppedRules, $warnings, $droppedTokens, false];
        }

        $combined = [...$baseRules, ...array_column($acceptedEntries, 'rule')];

        foreach ($combined as $priority => &$rule) {
            $rule['priority'] = $priority;
        }
        unset($rule);

        $validatedCombined = null;

        try {
            $validatedCombined = $sanitizer->validateOrFail($combined, $config, $visibleColumns, $builder);
        } catch (ValidationException) {
            $survivingNew = [];

            foreach ($acceptedEntries as $entry) {
                $probe = [...$baseRules, ...$survivingNew, $entry['rule']];

                foreach ($probe as $priority => &$probeRule) {
                    $probeRule['priority'] = $priority;
                }
                unset($probeRule);

                try {
                    $validatedProbe = $sanitizer->validateOrFail($probe, $config, $visibleColumns, $builder);
                    $survivingNew = array_slice($validatedProbe, count($baseRules));
                } catch (ValidationException $e) {
                    $reason = $formattingValidator->classifyValidationException($e);
                    $droppedRules[] = ['index' => $entry['index'], 'name' => $entry['name'], 'reason' => $reason];
                    $droppedTokens[] = "formatting_rules.{$entry['index']}:{$reason}";
                }
            }

            if ($survivingNew === []) {
                $warnings[] = (string) trans('tabula::tabula.ai.saved_view_formatting.invalid_subset_warning');
                $kept = $sanitizedExistingBase !== [] ? $sanitizedExistingBase : null;

                return [$kept, $mergeMode, [], $droppedRules, $warnings, $droppedTokens, false];
            }

            $recombined = [...$baseRules, ...$survivingNew];

            foreach ($recombined as $priority => &$rule) {
                $rule['priority'] = $priority;
            }
            unset($rule);

            $validatedCombined = $sanitizer->validateOrFail($recombined, $config, $visibleColumns, $builder);
        }

        if ($droppedRules !== []) {
            $warnings[] = (string) trans('tabula::tabula.ai.saved_view_formatting.invalid_subset_warning');
        }

        $ruleCount = count($validatedCombined);
        $chipLabel = (string) trans('tabula::tabula.ai.saved_view_formatting.chip_label');
        $chips = [[
            'type' => 'formatting_rules',
            'key' => 'formatting_rules',
            'label' => $chipLabel,
            'value_label' => $ruleCount === 1
                ? (string) trans('tabula::tabula.ai.saved_view_formatting.rule_count_singular')
                : (string) trans('tabula::tabula.ai.saved_view_formatting.rule_count_plural', ['count' => $ruleCount]),
        ]];

        if ($ruleCount <= 5) {
            foreach ($validatedCombined as $rule) {
                $chips[] = [
                    'type' => 'formatting_rule',
                    'key' => (string) ($rule['id'] ?? ''),
                    'label' => $chipLabel,
                    'value_label' => (string) ($rule['name'] ?? ''),
                ];
            }
        }

        return [$validatedCombined, $mergeMode, $chips, $droppedRules, $warnings, $droppedTokens, true];
    }

    /**
     * @param  array<string, mixed>  $baseColumns
     * @param  array<string, Column<mixed>>  $visibleByKey
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    private function buildColumnChips(
        AiSavedViewUiPatch $uiPatch,
        array $baseColumns,
        array $visibleByKey,
    ): array {
        $chips = [];

        if ($uiPatch->visibleColumns !== null) {
            $labels = array_map(
                static fn (string $k): string => isset($visibleByKey[$k]) ? $visibleByKey[$k]->getLabel() : Str::headline($k),
                $uiPatch->visibleColumns,
            );
            $chips[] = [
                'type' => 'columns_visible',
                'key' => 'columns.visible',
                'label' => 'Visible columns',
                'value_label' => implode(', ', $labels),
            ];
        }

        if ($uiPatch->columnOrder !== null) {
            $labels = array_map(
                static fn (string $k): string => isset($visibleByKey[$k]) ? $visibleByKey[$k]->getLabel() : Str::headline($k),
                $uiPatch->columnOrder,
            );
            $chips[] = [
                'type' => 'columns_order',
                'key' => 'columns.order',
                'label' => 'Column order',
                'value_label' => implode(' → ', $labels),
            ];
        }

        if ($uiPatch->pinnedLeft !== null) {
            $baseLeft = is_array($baseColumns['pinned']['left'] ?? null) ? $baseColumns['pinned']['left'] : [];

            if ($uiPatch->pinnedLeft !== [] || $baseLeft !== []) {
                $labels = array_map(
                    static fn (string $k): string => isset($visibleByKey[$k]) ? $visibleByKey[$k]->getLabel() : Str::headline($k),
                    $uiPatch->pinnedLeft,
                );
                $chips[] = [
                    'type' => 'columns_pinned',
                    'key' => 'columns.pinned.left',
                    'label' => 'Pinned left',
                    'value_label' => $labels !== [] ? implode(', ', $labels) : 'Cleared',
                ];
            }
        }

        if ($uiPatch->pinnedRight !== null) {
            $baseRight = is_array($baseColumns['pinned']['right'] ?? null) ? $baseColumns['pinned']['right'] : [];

            if ($uiPatch->pinnedRight !== [] || $baseRight !== []) {
                $labels = array_map(
                    static fn (string $k): string => isset($visibleByKey[$k]) ? $visibleByKey[$k]->getLabel() : Str::headline($k),
                    $uiPatch->pinnedRight,
                );
                $chips[] = [
                    'type' => 'columns_pinned',
                    'key' => 'columns.pinned.right',
                    'label' => 'Pinned right',
                    'value_label' => $labels !== [] ? implode(', ', $labels) : 'Cleared',
                ];
            }
        }

        if ($uiPatch->columnWidths !== null && $uiPatch->columnWidths !== []) {
            $count = count($uiPatch->columnWidths);
            $chips[] = [
                'type' => 'columns_widths',
                'key' => 'columns.widths',
                'label' => 'Column widths',
                'value_label' => $count === 1 ? '1 column resized' : "{$count} columns resized",
            ];
        }

        return $chips;
    }

    /**
     * @return array{
     *     visible_columns: list<Column<mixed>>,
     *     visible_by_key: array<string, Column<mixed>>,
     *     all_visible_keys: list<string>,
     *     ai_permitted_set: array<string, true>,
     *     pinnable_set: array<string, true>,
     *     non_toggleable_keys: list<string>,
     * }
     */
    private function resolveColumnMeta(
        TableBuilder $builder,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $visibleColumns = [];
        $visibleByKey = [];
        $allVisibleKeys = [];
        $aiPermittedSet = [];
        $pinnableSet = [];
        $nonToggleableKeys = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $key = $column->getKey();
            $visibleColumns[] = $column;
            $visibleByKey[$key] = $column;
            $allVisibleKeys[] = $key;

            if (! $column->isToggleable()) {
                $nonToggleableKeys[] = $key;
            }

            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            if (isset($sensitiveKeys[$key])
                || isset($excludedColumns[$key])
                || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)) {
                continue;
            }

            $aiPermittedSet[$key] = true;

            if ($column->isPinnable()) {
                $pinnableSet[$key] = true;
            }
        }

        return [
            'visible_columns' => $visibleColumns,
            'visible_by_key' => $visibleByKey,
            'all_visible_keys' => $allVisibleKeys,
            'ai_permitted_set' => $aiPermittedSet,
            'pinnable_set' => $pinnableSet,
            'non_toggleable_keys' => $nonToggleableKeys,
        ];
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

    /**
     * @param  array<mixed>  $items
     * @return list<string>
     */
    private function sanitizeStringList(array $items, int $maxLength, int $limit): array
    {
        $cleaned = [];

        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = $this->sanitizeText((string) $item, $maxLength);

            if ($text !== '') {
                $cleaned[] = $text;
            }

            if (count($cleaned) >= $limit) {
                break;
            }
        }

        return $cleaned;
    }

    private function sanitizeNullableText(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = $this->sanitizeText($value, $maxLength);

        return $clean !== '' ? $clean : null;
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($stripped === null) {
            $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return mb_substr(trim((string) $stripped), 0, $maxLength);
    }
}
