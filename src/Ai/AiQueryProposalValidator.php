<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiChartProposal;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\Column;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DateBucket;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\Filter;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\Support\Bcp47Locale;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableViewMode;
use Throwable;

/**
 * Sanitizes untrusted AI driver query proposals, validates strictly through TableRequestValidator,
 * records dropped/hallucinated fields, and builds preview chips for human confirmation.
 */
final class AiQueryProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'group_by',
        'mode',
        'date_start',
        'date_end',
        'date_period',
        'per_page',
    ];

    /** @var list<string> */
    private const array VISIBILITY_UI_PATCH_KEYS = [
        'column_set',
        'visible_columns',
        'show_columns',
        'hide_columns',
    ];

    /** @var list<string> */
    private const array ALLOWED_UI_PATCH_KEYS = [
        'column_set',
        'visible_columns',
        'show_columns',
        'hide_columns',
        'reset_layout',
        'column_order',
        'move_columns_first',
        'move_columns_last',
        'pin_left',
        'pin_right',
        'unpin_columns',
        'density',
        'wrap',
        'column_wrap',
        'column_widths',
    ];

    /** @var list<string> */
    private const array TARGET_QUERY_ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    /** @var list<string> */
    private const array SAVED_VIEW_ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'group_by',
        'mode',
        'per_page',
    ];

    /** @var list<string> */
    private const array DATE_WINDOW_KEYS = [
        'date_start',
        'date_end',
        'date_period',
    ];

    /** @var array<string, string> */
    private const array VIEW_OPTION_LABELS = [
        'group_by' => 'Board grouping',
        'swimlane_by' => 'Swimlane',
        'orientation' => 'Timeline layout',
        'resource_filter' => 'Resource',
        'collapsed_resources' => 'Collapsed resources',
    ];

    private readonly AiRowPinProposalValidator $rowPinValidator;

    private readonly AiCompareRowsProposalValidator $compareValidator;

    private readonly AiPrefillProposalValidator $prefillValidator;

    private readonly AiProposalFieldSanitizer $fieldSanitizer;

    private readonly AiRowDrillDownProposalValidator $drillDownValidator;

    private readonly AiChartProposalValidator $chartProposalValidator;

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
        ?AiRowPinProposalValidator $rowPinValidator = null,
        ?AiCompareRowsProposalValidator $compareValidator = null,
        ?AiPrefillProposalValidator $prefillValidator = null,
        ?AiRowDrillDownProposalValidator $drillDownValidator = null,
        ?AiProposalFieldSanitizer $fieldSanitizer = null,
        ?AiChartProposalValidator $chartProposalValidator = null,
    ) {
        $this->rowPinValidator = $rowPinValidator ?? new AiRowPinProposalValidator($this->requestValidator);
        $this->compareValidator = $compareValidator ?? new AiCompareRowsProposalValidator($this->requestValidator);
        $this->prefillValidator = $prefillValidator ?? new AiPrefillProposalValidator;
        $this->fieldSanitizer = $fieldSanitizer ?? new AiProposalFieldSanitizer;
        $this->drillDownValidator = $drillDownValidator ?? new AiRowDrillDownProposalValidator($this->requestValidator, $this->fieldSanitizer);
        $this->chartProposalValidator = $chartProposalValidator ?? new AiChartProposalValidator;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiQueryDriverResponse $response,
        array $currentState,
        string $mergeMode,
        Request $request,
        bool $cached = false,
        ?AiCompareRowsSettings $compareSettings = null,
        array $currentUiState = [],
        string $intent = 'auto',
        ?CarbonImmutable $anchorNow = null,
        ?string $effectiveResponseLocale = null,
        ?string $effectiveResponseDir = null,
        bool $enforceQueryAuthorization = true,
    ): AiQueryProposal {
        $ambiguities = $this->sanitizeAmbiguities($response->ambiguities);
        $context = $this->extractSchemaContext($schema, $table, $config, $request);
        $colLabels = $context['colLabels'];
        $queryAuthorized = ! $enforceQueryAuthorization
            || ($schema->queryEnabled && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request));
        $patch = [];
        $droppedFields = [];
        $deferred = [];

        if (! $queryAuthorized) {
            $hasNonEmptyProposedState = false;

            foreach ($response->proposedState as $rawKey => $value) {
                $key = (string) $rawKey;

                if ($key === 'filters' && is_array($value)) {
                    if ($value !== []) {
                        $droppedFields[] = 'filters';
                        $hasNonEmptyProposedState = true;
                    }

                    foreach (array_keys($value) as $filterKey) {
                        $droppedFields[] = 'filters.'.(string) $filterKey;
                    }

                    continue;
                }

                if ($value !== null && $value !== '' && $value !== []) {
                    $droppedFields[] = $key;
                    $hasNonEmptyProposedState = true;
                }
            }

            if (! $schema->queryEnabled && $hasNonEmptyProposedState) {
                $droppedFields[] = 'proposed_state';
            }
        } else {
            [$patch, $droppedFields] = $this->filterRawPatch(
                rawPatch: $response->proposedState,
                schema: $schema,
                context: $context,
                currentState: $currentState,
                mergeMode: $mergeMode,
                preserveNullClears: false,
                allowDateWindow: true,
                request: $request,
                deferred: $deferred,
            );
        }

        $rowPinRule = null;

        if ($response->proposedRowPinning !== null) {
            $rowPinRule = $this->rowPinValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                rawRowPinning: $response->proposedRowPinning,
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
            );
        }

        $effectiveCompareSettings = $schema->compareRowsEnabled
            ? ($compareSettings ?? (new AiCompareRowsSettingsResolver)->resolve($table, $config, $request))
            : null;

        $compareRowsRule = $this->compareValidator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            settings: $effectiveCompareSettings,
            rawCompareRows: $response->proposedCompareRows,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        $columnSetLabels = [];
        $uiPatch = [];

        if ($queryAuthorized && $schema->queryEnabled) {
            $uiPatch = $this->sanitizeUiPatch(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                rawUiPatch: $response->uiPatch,
                currentUiState: $currentUiState,
                request: $request,
                colLabels: $colLabels,
                columnSetLabels: $columnSetLabels,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
            );
        } elseif ($response->uiPatch !== []) {
            $hasNonEmptyUiPatch = false;

            foreach ($response->uiPatch as $rawKey => $value) {
                if ($value !== null && $value !== '' && $value !== [] && $value !== false) {
                    $droppedFields[] = 'ui_patch.'.(string) $rawKey;
                    $hasNonEmptyUiPatch = true;
                }
            }

            if ($hasNonEmptyUiPatch) {
                $droppedFields[] = 'ui_patch';
            }
        }

        $prefill = null;

        if ($response->proposedPrefill !== null) {
            [$prefill, $prefillDropped, $prefillAmbiguities] = $this->prefillValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                proposedPrefill: $response->proposedPrefill,
                request: $request,
                intent: $intent,
            );

            foreach ($prefillDropped as $field) {
                $droppedFields[] = $field;
            }

            foreach ($prefillAmbiguities as $amb) {
                $ambiguities[] = $amb;
            }
        }

        $rowDrillDownRule = $this->drillDownValidator->validate(
            table: $table,
            config: $config,
            schema: $schema,
            rawDrillDown: $response->proposedRowDrillDown,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        $chartProposal = $this->chartProposalValidator->validate(
            schema: $schema,
            rawProposal: $response->chartProposal,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        $allowEmptyFallback = $uiPatch !== []
            || $rowPinRule !== null
            || $compareRowsRule !== null
            || $prefill !== null
            || $rowDrillDownRule !== null
            || $chartProposal !== null;

        $baseState = ($mergeMode === 'merge' || $patch === [] || $allowEmptyFallback)
            ? $this->sanitizeBaseState($table, $config, $currentState, $request, $schema->viewNavigationEnabled)
            : [];

        $datesAutoClearedByModeSwitch = false;
        $effectiveModeKey = is_string($patch['mode'] ?? null) ? $patch['mode'] : ($baseState['mode'] ?? 'table');

        if ($queryAuthorized && $schema->viewNavigationEnabled) {
            $hasDeferredPerPage = (bool) ($deferred['has_deferred_per_page'] ?? false);
            $deferredPerPage = $deferred['deferred_per_page'] ?? null;
            $hasRawDateWindowExpression = (bool) ($deferred['has_raw_date_window_expression'] ?? false);
            $rawDateWindowExpression = is_string($deferred['raw_date_window_expression'] ?? null)
                ? $deferred['raw_date_window_expression']
                : null;
            $hasRawViewOptions = (bool) ($deferred['has_raw_view_options'] ?? false);
            $rawViewOptions = $deferred['raw_view_options'] ?? null;
            $deferredGroupBy = is_string($deferred['deferred_group_by'] ?? null)
                ? $deferred['deferred_group_by']
                : null;

            $builder = TableBuilder::resolve($table, $config, $request);
            $effectiveTab = array_key_exists('tab', $patch)
                ? $patch['tab']
                : ($baseState['tab'] ?? ($currentState['tab'] ?? null));
            $previousModeObject = TableViewMode::resolveActiveForBuilder(
                $builder,
                $request,
                $currentState['mode'] ?? null,
                $currentState['tab'] ?? null,
            );
            $effectiveModeObject = TableViewMode::resolveActiveForBuilder(
                $builder,
                $request,
                $patch['mode'] ?? ($currentState['mode'] ?? null),
                $effectiveTab,
            );
            $effectiveModeKey = $effectiveModeObject?->key()
                ?? (is_string($patch['mode'] ?? null) ? $patch['mode'] : ($previousModeObject?->key() ?? 'table'));
            $previousModeKey = $previousModeObject?->key()
                ?? (is_string($currentState['mode'] ?? null) ? $currentState['mode'] : 'table');
            $modeIsSwitching = isset($patch['mode']) && $patch['mode'] !== $previousModeKey;

            // Step 1b: Reconcile deferred per_page and stale inherited baseState['per_page'] across mode transitions.
            $targetPerPageOptions = $effectiveModeObject instanceof GridView
                ? TableViewMode::resolvePerPageConfig($config, $effectiveModeObject)['options']
                : $schema->perPageOptions;

            if ($hasDeferredPerPage) {
                $intVal = is_int($deferredPerPage)
                    ? $deferredPerPage
                    : (is_string($deferredPerPage) && ctype_digit($deferredPerPage) ? (int) $deferredPerPage : null);

                if ($intVal === null || $intVal < 1 || ($targetPerPageOptions !== [] && ! in_array($intVal, $targetPerPageOptions, true))) {
                    $droppedFields[] = 'per_page';
                } else {
                    $patch['per_page'] = $intVal;
                }
            }

            if ($modeIsSwitching && ! array_key_exists('per_page', $patch) && array_key_exists('per_page', $baseState)) {
                $inheritedPerPage = (int) $baseState['per_page'];

                if ($targetPerPageOptions !== [] && ! in_array($inheritedPerPage, $targetPerPageOptions, true)) {
                    unset($baseState['per_page']);
                }
            }

            if ($modeIsSwitching) {
                unset($baseState['view_options']);
            }

            $resolvedAnchor = $this->resolveAnchorTimestamp($anchorNow, $currentState, $schema->timezone);

            // Step 2 & Step 3: PHP-authoritative DateWindowResolver + bounds validation + mode-switch cleanup.
            $datesAutoClearedByModeSwitch = $this->resolveAndValidateDateWindow(
                table: $table,
                config: $config,
                schema: $schema,
                request: $request,
                patch: $patch,
                baseState: $baseState,
                currentState: $currentState,
                mergeMode: $mergeMode,
                effectiveModeObject: $effectiveModeObject,
                effectiveModeKey: $effectiveModeKey,
                modeLabels: $context['modeLabels'],
                modeIsSwitching: $modeIsSwitching,
                hasRawDateWindowExpression: $hasRawDateWindowExpression,
                rawDateWindowExpression: $rawDateWindowExpression,
                resolvedAnchor: $resolvedAnchor,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
            );

            // Step 4: Sanitize view_options and apply Kanban group_by ergonomics.
            $this->resolveAndSanitizeViewOptions(
                schema: $schema,
                patch: $patch,
                currentState: $currentState,
                mergeMode: $mergeMode,
                effectiveModeObject: $effectiveModeObject,
                effectiveModeKey: $effectiveModeKey,
                deferredGroupBy: $deferredGroupBy,
                hasRawViewOptions: $hasRawViewOptions,
                rawViewOptions: $rawViewOptions,
                droppedFields: $droppedFields,
            );
        }

        $droppedFields = array_values(array_unique($droppedFields));
        $ambiguities = array_values(array_slice(array_unique($ambiguities), 0, 10));

        if ($patch === [] && ! $allowEmptyFallback) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch === []) {
            $validatedState = $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, relaxed: true);
        } else {
            $validatedState = $this->validateIteratively(
                table: $table,
                strictConfig: $strictConfig,
                baseState: $baseState,
                patch: $patch,
                mergeMode: $mergeMode,
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
                allowEmptyFallback: $allowEmptyFallback,
                throwOnEmpty: true,
                relaxedFallbackOnEmpty: true,
            );
        }

        $appliedChips = $patch === []
            ? []
            : self::buildAppliedChips(
                patch: $patch,
                filtersByKey: $context['filtersByKey'],
                colLabels: $colLabels,
                tabLabels: $context['tabLabels'],
                presetLabels: $context['presetLabels'],
                groupLabels: $context['groupLabels'],
                modeLabels: $context['modeLabels'],
                includePerPageChip: false,
                schema: $schema,
                modeMap: $context['modeMap'],
                effectiveModeKey: $effectiveModeKey,
                validatedState: $validatedState,
                datesAutoClearedByModeSwitch: $datesAutoClearedByModeSwitch,
                chipLocale: $schema->locale,
            );

        if ($uiPatch !== []) {
            $appliedChips = [
                ...$appliedChips,
                ...$this->buildUiAppliedChips($uiPatch, $colLabels, $columnSetLabels),
            ];
        }

        if ($chartProposal !== null) {
            $dimLabels = self::mapLabels($schema->chartDimensions);
            $metricLabels = self::mapLabels($schema->chartMetrics);

            $appliedChips[] = [
                'type' => 'chart',
                'key' => $chartProposal->key,
                'label' => self::translateChip('ai.chip_chart', [], $schema->locale, 'Chart'),
                'value_label' => $this->formatChartChipLabel($chartProposal, $dimLabels, $metricLabels),
            ];
        }

        $proposalLocale = $aiConfig->allowsMultiLanguage() ? $effectiveResponseLocale : null;
        $proposalDir = $proposalLocale !== null ? $effectiveResponseDir : null;

        return new AiQueryProposal(
            proposalId: (string) Str::ulid(),
            validatedState: $validatedState,
            patch: $patch,
            appliedChips: $appliedChips,
            explanation: self::sanitizeText($response->explanation, 500),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: $ambiguities,
            droppedFields: array_values(array_unique($droppedFields)),
            cached: $cached,
            schemaHash: $schema->schemaHash,
            usage: $response->usage,
            uiPatch: $uiPatch,
            rowPinRule: $rowPinRule,
            compareRowsRule: $compareRowsRule,
            responseLocale: $proposalLocale,
            responseDir: $proposalDir,
            prefill: $prefill,
            rowDrillDownRule: $rowDrillDownRule,
            chartProposal: $chartProposal,
        );
    }

    /**
     * Sanitize and validate an AI batch-edit target_query payload without throwing emptyProposal()
     * when the target query is empty or resolves to an unfiltered state.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $targetQuery
     * @param  array<string, mixed>  $currentState
     * @return array{
     *     state: TableQueryState,
     *     patch: array<string, mixed>,
     *     chips: list<array{type: string, key: string, label: string, value_label: string}>,
     *     dropped_fields: list<string>,
     * }
     */
    public function validateTargetQuery(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        array $targetQuery,
        Request $request,
        string $mergeMode = 'replace',
        array $currentState = [],
    ): array {
        $context = $this->extractSchemaContext($schema, $table, $config, $request);
        [$patch, $droppedFields] = $this->filterRawPatch(
            rawPatch: $targetQuery,
            schema: $schema,
            context: $context,
            currentState: $currentState,
            mergeMode: $mergeMode,
            preserveNullClears: false,
            request: $request,
            allowDateWindow: true,
            allowedKeysOverride: self::TARGET_QUERY_ALLOWED_KEYS,
        );

        $baseState = $mergeMode === 'merge'
            ? $this->sanitizeBaseState($table, $config, $currentState, $request)
            : [];

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch === []) {
            $validatedState = $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, relaxed: false);

            return [
                'state' => $validatedState,
                'patch' => [],
                'chips' => [],
                'dropped_fields' => array_values(array_unique($droppedFields)),
            ];
        }

        $validatedState = $this->validateIteratively(
            table: $table,
            strictConfig: $strictConfig,
            baseState: $baseState,
            patch: $patch,
            mergeMode: $mergeMode,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: [],
            allowEmptyFallback: false,
            throwOnEmpty: false,
            relaxedFallbackOnEmpty: false,
        );

        $appliedChips = $patch !== []
            ? self::buildAppliedChips(
                patch: $patch,
                filtersByKey: $context['filtersByKey'],
                colLabels: $context['colLabels'],
                tabLabels: $context['tabLabels'],
                presetLabels: $context['presetLabels'],
                groupLabels: $context['groupLabels'],
                modeLabels: $context['modeLabels'],
                includePerPageChip: false,
                chipLocale: $schema->locale,
            )
            : [];

        return [
            'state' => $validatedState,
            'patch' => $patch,
            'chips' => $appliedChips,
            'dropped_fields' => array_values(array_unique($droppedFields)),
        ];
    }

    /**
     * Validate a Saved View state_patch iteratively against baseState without failing when empty.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawStatePatch
     * @param  array<string, mixed>  $baseState
     * @param  list<string>  $ambiguities
     * @return array{
     *     patch: array<string, mixed>,
     *     validated_state: TableQueryState,
     *     applied_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     *     dropped_fields: list<string>,
     * }
     */
    public function validatePatchForSavedView(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        array $rawStatePatch,
        array $baseState,
        Request $request,
        array $ambiguities = [],
    ): array {
        $context = $this->extractSchemaContext($schema, $table, $config, $request);
        $sanitizedBase = $this->sanitizeBaseState($table, $config, $baseState, $request);

        [$patch, $droppedFields] = $this->filterRawPatch(
            rawPatch: $rawStatePatch,
            schema: $schema,
            context: $context,
            currentState: $sanitizedBase,
            mergeMode: 'merge',
            preserveNullClears: false,
            allowDateWindow: false,
            request: $request,
        );

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($patch !== []) {
            $validatedState = $this->validateIteratively(
                table: $table,
                strictConfig: $strictConfig,
                baseState: $sanitizedBase,
                patch: $patch,
                mergeMode: 'merge',
                request: $request,
                droppedFields: $droppedFields,
                ambiguities: $ambiguities,
                allowEmptyFallback: true,
                relaxedFallbackOnEmpty: true,
            );
        } else {
            $validatedState = $this->validateBaseStateOnly($table, $strictConfig, $sanitizedBase, $request, relaxed: true);
        }

        $appliedChips = self::buildAppliedChips(
            patch: $patch,
            filtersByKey: $context['filtersByKey'],
            colLabels: $context['colLabels'],
            tabLabels: $context['tabLabels'],
            presetLabels: $context['presetLabels'],
            groupLabels: $context['groupLabels'],
            modeLabels: $context['modeLabels'],
            includePerPageChip: true,
            chipLocale: $schema->locale,
        );

        return [
            'patch' => $patch,
            'validated_state' => $validatedState,
            'applied_chips' => $appliedChips,
            'dropped_fields' => array_values(array_unique($droppedFields)),
        ];
    }

    /**
     * Sanitizes an untrusted state patch array strictly against the actor's current AiTableSchema,
     * stripping unknown keys, prototype-pollution keys, excluded filters/columns, and invalid values.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawPatch
     * @return array<string, mixed>
     */
    public function sanitizePatchForContext(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        array $rawPatch,
        Request $request,
    ): array {
        if ($rawPatch === []) {
            return [];
        }

        $context = $this->extractSchemaContext($schema, $table, $config, $request);
        $deferred = [];

        [$patch, $droppedFields] = $this->filterRawPatch(
            rawPatch: $rawPatch,
            schema: $schema,
            context: $context,
            currentState: [],
            mergeMode: 'merge',
            preserveNullClears: true,
            allowDateWindow: true,
            request: $request,
            deferred: $deferred,
        );

        if ($schema->viewNavigationEnabled) {
            if ((bool) ($deferred['has_deferred_per_page'] ?? false)) {
                $deferredPerPage = $deferred['deferred_per_page'] ?? null;
                $intVal = is_int($deferredPerPage)
                    ? $deferredPerPage
                    : (is_string($deferredPerPage) && ctype_digit($deferredPerPage) ? (int) $deferredPerPage : null);

                $allowedPerPage = $schema->perPageOptions;

                if (isset($patch['mode']) && is_string($patch['mode'])) {
                    $builder = TableBuilder::resolve($table, $config, $request);
                    $modeObj = TableViewMode::resolveActiveForBuilder($builder, $request, $patch['mode'], $patch['tab'] ?? null);

                    if ($modeObj instanceof GridView) {
                        $allowedPerPage = TableViewMode::resolvePerPageConfig($config, $modeObj)['options'];
                    }
                } elseif ($allowedPerPage !== []) {
                    $builder = TableBuilder::resolve($table, $config, $request);

                    foreach ($builder->viewModes() as $viewMode) {
                        if ($viewMode instanceof GridView && $viewMode->isAuthorized($request)) {
                            $allowedPerPage = array_values(array_unique(array_merge(
                                $allowedPerPage,
                                TableViewMode::resolvePerPageConfig($config, $viewMode)['options'],
                            )));
                        }
                    }
                }

                if ($intVal !== null && $intVal >= 1 && ($allowedPerPage === [] || in_array($intVal, $allowedPerPage, true))) {
                    $patch['per_page'] = $intVal;
                }
            }

            if ((bool) ($deferred['has_raw_view_options'] ?? false)) {
                $effectiveModeKey = is_string($patch['mode'] ?? null) ? $patch['mode'] : 'table';
                $modeOptionSchemas = is_string($patch['mode'] ?? null)
                    ? ($schema->viewOptionSchemas[$effectiveModeKey] ?? [])
                    : array_merge(...array_values($schema->viewOptionSchemas !== [] ? $schema->viewOptionSchemas : [[]]));

                $builder = TableBuilder::resolve($table, $config, $request);
                $effectiveModeObject = is_string($patch['mode'] ?? null)
                    ? TableViewMode::resolveActiveForBuilder($builder, $request, $patch['mode'], $patch['tab'] ?? null)
                    : null;

                $this->resolveAndSanitizeViewOptions(
                    schema: $schema,
                    patch: $patch,
                    currentState: [],
                    mergeMode: 'merge',
                    effectiveModeObject: $effectiveModeObject,
                    effectiveModeKey: $effectiveModeKey,
                    deferredGroupBy: null,
                    hasRawViewOptions: true,
                    rawViewOptions: $deferred['raw_view_options'] ?? null,
                    droppedFields: $droppedFields,
                    preserveNullClears: true,
                    overrideAllowedOptSchemas: $modeOptionSchemas,
                );
            }
        }

        if ($patch === []) {
            return [];
        }

        $lenientConfig = (clone $config)->strictApiValidation(false);
        $emptyBase = [];
        $maxAttempts = 40;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($patch === []) {
                return [];
            }

            try {
                $this->requestValidator->validateQueryStateArray($table, $lenientConfig, $patch, $request);

                return $patch;
            } catch (ValidationException $e) {
                $changed = self::stripFailingFields($patch, $emptyBase, $e->errors(), $droppedFields);

                if (! $changed) {
                    return [];
                }
            }
        }

        return [];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     filterObjects: array<string, Filter<Model>>,
     *     qbFieldsByFilterKey: array<string, array<string, array<string, mixed>>>,
     *     sortableSet: array<string, int>,
     *     tabLabels: array<string, string>,
     *     presetLabels: array<string, string>,
     *     groupLabels: array<string, string>,
     *     modeLabels: array<string, string>,
     *     colLabels: array<string, string>,
     *     modeMap: array<string, array<string, mixed>>,
     * }
     */
    private function extractSchemaContext(
        AiTableSchema $schema,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        $filtersByKey = [];
        $qbFieldsByFilterKey = [];

        foreach ($schema->filters as $filterSchema) {
            $fKey = is_string($filterSchema['key'] ?? null) ? $filterSchema['key'] : '';

            if ($fKey === '') {
                continue;
            }

            $filtersByKey[$fKey] = $filterSchema;

            if (($filterSchema['type'] ?? null) === 'query_builder' && is_array($filterSchema['fields'] ?? null)) {
                $allowed = [];

                foreach ($filterSchema['fields'] as $fieldSchema) {
                    if (is_array($fieldSchema) && is_string($fieldSchema['key'] ?? null)) {
                        $allowed[$fieldSchema['key']] = $fieldSchema;
                    }
                }

                $qbFieldsByFilterKey[$fKey] = $allowed;
            }
        }

        $modeMap = [];

        foreach ($schema->viewModes as $modeDescriptor) {
            if (is_string($modeDescriptor['key'] ?? null)) {
                $modeMap[$modeDescriptor['key']] = $modeDescriptor;
            }
        }

        $filterObjects = [];
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->filters() as $filter) {
            if ($filter->isVisible($request)) {
                $filterObjects[$filter->getKey()] = $filter;
            }
        }

        return [
            'filtersByKey' => $filtersByKey,
            'filterObjects' => $filterObjects,
            'qbFieldsByFilterKey' => $qbFieldsByFilterKey,
            'sortableSet' => array_flip($schema->sortableColumns),
            'tabLabels' => self::mapLabels($schema->tabs),
            'presetLabels' => self::mapLabels($schema->filterPresets),
            'groupLabels' => self::mapLabels($schema->groupByOptions),
            'modeLabels' => self::mapLabels($schema->viewModes),
            'colLabels' => self::mapLabels($schema->columns),
            'modeMap' => $modeMap,
        ];
    }

    /**
     * @param  array<mixed>  $rawPatch
     * @param  array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     filterObjects: array<string, Filter<Model>>,
     *     qbFieldsByFilterKey: array<string, array<string, array<string, mixed>>>,
     *     sortableSet: array<string, int>,
     *     tabLabels: array<string, string>,
     *     presetLabels: array<string, string>,
     *     groupLabels: array<string, string>,
     *     modeLabels: array<string, string>,
     *     colLabels: array<string, string>,
     *     modeMap: array<string, array<string, mixed>>,
     * }  $context
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $deferred
     * @param  list<string>|null  $allowedKeysOverride
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function filterRawPatch(
        array $rawPatch,
        AiTableSchema $schema,
        array $context,
        array $currentState,
        string $mergeMode,
        bool $preserveNullClears,
        Request $request,
        bool $allowDateWindow = true,
        array &$deferred = [],
        ?array $allowedKeysOverride = null,
    ): array {
        $filtersByKey = $context['filtersByKey'];
        $filterObjects = $context['filterObjects'];
        $qbFieldsByFilterKey = $context['qbFieldsByFilterKey'];
        $sortableSet = $context['sortableSet'];
        $tabLabels = $context['tabLabels'];
        $presetLabels = $context['presetLabels'];
        $groupLabels = $context['groupLabels'];
        $modeLabels = $context['modeLabels'];

        $useViewNavigation = $allowDateWindow && $allowedKeysOverride === null && $schema->viewNavigationEnabled;
        $allowedKeys = $allowedKeysOverride ?? match (true) {
            ! $allowDateWindow => self::SAVED_VIEW_ALLOWED_KEYS,
            $useViewNavigation => [...self::ALLOWED_KEYS, 'date_window_expression', 'view_options'],
            default => self::ALLOWED_KEYS,
        };

        $patch = [];
        $droppedFields = [];
        $deferred = [
            'raw_date_window_expression' => null,
            'has_raw_date_window_expression' => false,
            'raw_view_options' => null,
            'has_raw_view_options' => false,
            'deferred_group_by' => null,
            'deferred_per_page' => null,
            'has_deferred_per_page' => false,
        ];

        foreach ($rawPatch as $rawKey => $value) {
            $key = (string) $rawKey;

            if (! $allowDateWindow && in_array($key, self::DATE_WINDOW_KEYS, true)) {
                if ($value !== null && $value !== '') {
                    $droppedFields[] = $key;
                }

                continue;
            }

            if (self::isPrototypePollutionKey($key) || ! in_array($key, $allowedKeys, true)) {
                $droppedFields[] = $key;

                continue;
            }

            if ($key === 'search') {
                if ($preserveNullClears && $value === null) {
                    if ($schema->searchEnabled) {
                        $patch['search'] = null;
                    }

                    continue;
                }

                $res = self::sanitizeSearchValue($value, $schema, $currentState, $mergeMode, $droppedFields);

                if ($res['present']) {
                    $patch['search'] = $res['value'];
                }

                continue;
            }

            if ($key === 'filters') {
                if (! is_array($value)) {
                    $droppedFields[] = 'filters';

                    continue;
                }

                $currentFilters = is_array($currentState['filters'] ?? null) ? $currentState['filters'] : [];
                $sanitizedFilters = [];

                foreach ($value as $rawFilterKey => $filterValue) {
                    $filterKey = (string) $rawFilterKey;

                    if (self::isPrototypePollutionKey($filterKey)
                        || (is_array($filterValue) && self::hasPrototypePollutionKeys($filterValue))) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (! isset($filtersByKey[$filterKey])) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (($filtersByKey[$filterKey]['type'] ?? null) === 'query_builder' && is_array($filterValue)) {
                        $allowedQbFields = array_fill_keys(array_keys($qbFieldsByFilterKey[$filterKey] ?? []), true);

                        if (self::queryBuilderNodeHasDisallowedField($filterValue, $allowedQbFields)) {
                            $droppedFields[] = "filters.{$filterKey}";

                            continue;
                        }
                    }

                    if ($filterValue === null) {
                        $existingVal = $currentFilters[$filterKey] ?? null;

                        if ($preserveNullClears || ($mergeMode === 'merge' && $existingVal !== null && $existingVal !== '' && $existingVal !== [])) {
                            $sanitizedFilters[$filterKey] = null;
                        }

                        continue;
                    }

                    if ($filterValue === '' || $filterValue === []) {
                        $existingVal = $currentFilters[$filterKey] ?? null;

                        if (! $preserveNullClears && $mergeMode === 'merge' && $existingVal !== null && $existingVal !== '' && $existingVal !== []) {
                            $sanitizedFilters[$filterKey] = null;
                        }

                        continue;
                    }

                    [$validFilterValue, $cleanFilterValue] = $this->sanitizeFilterValueForSchema(
                        value: $filterValue,
                        filterSchema: $filtersByKey[$filterKey],
                        qbFields: $qbFieldsByFilterKey[$filterKey] ?? [],
                        filterObject: $filterObjects[$filterKey] ?? null,
                        request: $request,
                    );

                    if (! $validFilterValue) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    $sanitizedFilters[$filterKey] = $cleanFilterValue;
                }

                if ($sanitizedFilters !== []) {
                    $patch['filters'] = $sanitizedFilters;
                }

                continue;
            }

            if ($key === 'sort') {
                if (! is_array($value) || ($value !== [] && ! array_is_list($value)) || self::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'sort';

                    continue;
                }

                $validSorts = self::sanitizeSortClauses($value, $sortableSet, $schema->maxSortColumns, $droppedFields);

                if ($validSorts !== []) {
                    $patch['sort'] = $validSorts;
                }

                continue;
            }

            if ($key === 'tab') {
                if ($value === null) {
                    if ($preserveNullClears) {
                        if ($tabLabels !== []) {
                            $patch['tab'] = null;
                        }
                    } elseif ($mergeMode === 'merge' && is_string($currentState['tab'] ?? null) && $currentState['tab'] !== '') {
                        $patch['tab'] = null;
                    }

                    continue;
                }

                if ($value === '') {
                    if (! $preserveNullClears && $mergeMode === 'merge' && is_string($currentState['tab'] ?? null) && $currentState['tab'] !== '') {
                        $patch['tab'] = null;
                    }

                    continue;
                }

                if (! is_string($value) || $tabLabels === [] || ! isset($tabLabels[$value])) {
                    $droppedFields[] = 'tab';

                    continue;
                }

                $patch['tab'] = $value;

                continue;
            }

            if ($key === 'filter_presets') {
                if (! is_array($value) || ($value !== [] && ! array_is_list($value)) || self::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'filter_presets';

                    continue;
                }

                $validPresets = self::sanitizeFilterPresets($value, $presetLabels, $droppedFields);

                if ($validPresets !== []) {
                    $patch['filter_presets'] = $validPresets;
                }

                continue;
            }

            if ($key === 'group_by') {
                if ($value === null) {
                    if ($preserveNullClears) {
                        if ($groupLabels !== []) {
                            $patch['group_by'] = null;
                        }
                    } elseif ($mergeMode === 'merge' && is_string($currentState['group_by'] ?? null) && $currentState['group_by'] !== '') {
                        $patch['group_by'] = null;
                    }

                    continue;
                }

                if ($value === '') {
                    if (! $preserveNullClears && $mergeMode === 'merge' && is_string($currentState['group_by'] ?? null) && $currentState['group_by'] !== '') {
                        $patch['group_by'] = null;
                    }

                    continue;
                }

                if (! is_string($value) || ! isset($groupLabels[$value])) {
                    if ($useViewNavigation && is_string($value)) {
                        $deferred['deferred_group_by'] = $value;
                    } else {
                        $droppedFields[] = 'group_by';
                    }

                    continue;
                }

                $patch['group_by'] = $value;

                continue;
            }

            if ($key === 'mode') {
                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value) || ! isset($modeLabels[$value])) {
                    $droppedFields[] = 'mode';

                    continue;
                }

                $patch['mode'] = $value;

                continue;
            }

            if ($key === 'per_page') {
                if ($value === null || $value === '') {
                    continue;
                }

                if ($useViewNavigation) {
                    $deferred['deferred_per_page'] = $value;
                    $deferred['has_deferred_per_page'] = true;

                    continue;
                }

                $intVal = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
                $hasCustomMode = ! $allowDateWindow && (isset($rawPatch['mode']) || isset($currentState['mode']));

                if ($intVal === null || $intVal < 1 || (! $hasCustomMode && $schema->perPageOptions !== [] && ! in_array($intVal, $schema->perPageOptions, true))) {
                    $droppedFields[] = 'per_page';

                    continue;
                }

                $patch['per_page'] = $intVal;

                continue;
            }

            if ($useViewNavigation && $key === 'date_window_expression') {
                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'date_window_expression';

                    continue;
                }

                $cleanExpr = trim(self::stripControlBytes($value));

                if ($cleanExpr === '') {
                    $droppedFields[] = 'date_window_expression';

                    continue;
                }

                $deferred['raw_date_window_expression'] = $cleanExpr;
                $deferred['has_raw_date_window_expression'] = true;

                continue;
            }

            if ($useViewNavigation && $key === 'view_options') {
                $deferred['raw_view_options'] = $value;
                $deferred['has_raw_view_options'] = true;

                continue;
            }

            if ($allowDateWindow && in_array($key, self::DATE_WINDOW_KEYS, true)) {
                if ($preserveNullClears && $value === null) {
                    $patch[$key] = null;

                    continue;
                }

                $dateVal = self::sanitizeDateField($key, $value, $currentState, $mergeMode, $droppedFields);

                if ($dateVal['present']) {
                    if ($preserveNullClears && $dateVal['value'] === null) {
                        continue;
                    }

                    $patch[$key] = $dateVal['value'];
                }
            }
        }

        return [$patch, array_values(array_unique($droppedFields))];
    }

    /**
     * @return array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     sortableSet: array<string, int>,
     *     tabLabels: array<string, string>,
     *     presetLabels: array<string, string>,
     *     groupLabels: array<string, string>,
     *     modeLabels: array<string, string>,
     *     colLabels: array<string, string>,
     * }
     */
    public static function buildSchemaLookups(AiTableSchema $schema): array
    {
        $filterMaps = self::buildFilterSchemaMaps($schema);

        return [
            'filtersByKey' => $filterMaps['filtersByKey'],
            'qbAllowedFields' => $filterMaps['qbAllowedFields'],
            'sortableSet' => array_flip($schema->sortableColumns),
            'tabLabels' => self::mapLabels($schema->tabs),
            'presetLabels' => self::mapLabels($schema->filterPresets),
            'groupLabels' => self::mapLabels($schema->groupByOptions),
            'modeLabels' => self::mapLabels($schema->viewModes),
            'colLabels' => self::mapLabels($schema->columns),
        ];
    }

    /**
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array{present: bool, value: ?string}
     */
    public static function sanitizeSearchValue(
        mixed $value,
        AiTableSchema $schema,
        array $currentState,
        string $mergeMode,
        array &$droppedFields,
        string $dropPrefix = '',
    ): array {
        if (! $schema->searchEnabled) {
            if ($value !== null && $value !== '') {
                $droppedFields[] = "{$dropPrefix}search";
            }

            return ['present' => false, 'value' => null];
        }

        if ($value === null || $value === '') {
            if ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                return ['present' => true, 'value' => null];
            }

            return ['present' => false, 'value' => null];
        }

        if (! is_string($value)) {
            $droppedFields[] = "{$dropPrefix}search";

            return ['present' => false, 'value' => null];
        }

        $cleaned = trim(self::stripControlBytes($value));

        if ($cleaned !== '') {
            return ['present' => true, 'value' => $cleaned];
        }

        if ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
            return ['present' => true, 'value' => null];
        }

        return ['present' => false, 'value' => null];
    }

    /**
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, array<string, true>>  $qbAllowedFields
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array<string, mixed>|null
     */
    public static function sanitizeFiltersMap(
        mixed $value,
        array $filtersByKey,
        array $qbAllowedFields,
        array $currentState,
        string $mergeMode,
        array &$droppedFields,
        string $dropKey = 'filters',
    ): ?array {
        if (! is_array($value)) {
            $droppedFields[] = $dropKey;

            return null;
        }

        $currentFilters = is_array($currentState['filters'] ?? null) ? $currentState['filters'] : [];

        return self::sanitizeFilterPatch(
            value: $value,
            filtersByKey: $filtersByKey,
            qbAllowedFields: $qbAllowedFields,
            currentFilters: $currentFilters,
            mergeMode: $mergeMode,
            droppedFields: $droppedFields,
            dropPrefix: $dropKey,
        );
    }

    /**
     * @param  array<string, int>  $sortableSet
     * @param  list<string>  $droppedFields
     * @return list<array{column: string, direction: 'asc'|'desc'}>
     */
    public static function sanitizeSortList(
        mixed $value,
        array $sortableSet,
        int $maxSortColumns,
        array &$droppedFields,
        string $dropKey = 'sort',
    ): array {
        if (! is_array($value) || self::hasPrototypePollutionKeys($value)) {
            $droppedFields[] = $dropKey;

            return [];
        }

        return self::sanitizeSortClauses($value, $sortableSet, $maxSortColumns, $droppedFields, $dropKey);
    }

    /**
     * @param  array<string, string>  $presetLabels
     * @param  list<string>  $droppedFields
     * @return list<string>
     */
    public static function sanitizePresetList(
        mixed $value,
        array $presetLabels,
        array &$droppedFields,
        string $dropKey = 'filter_presets',
    ): array {
        if (! is_array($value) || self::hasPrototypePollutionKeys($value)) {
            $droppedFields[] = $dropKey;

            return [];
        }

        return self::sanitizeFilterPresets($value, $presetLabels, $droppedFields, $dropKey);
    }

    /**
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array{present: bool, value: ?string}
     */
    public static function sanitizeDateField(
        string $key,
        mixed $value,
        array $currentState,
        string $mergeMode,
        array &$droppedFields,
        string $dropPrefix = '',
    ): array {
        if ($value === null || $value === '') {
            if ($mergeMode === 'merge' && is_string($currentState[$key] ?? null) && $currentState[$key] !== '') {
                return ['present' => true, 'value' => null];
            }

            return ['present' => false, 'value' => null];
        }

        if (! is_string($value)) {
            $droppedFields[] = "{$dropPrefix}{$key}";

            return ['present' => false, 'value' => null];
        }

        $trimmedDate = trim(self::stripControlBytes($value));

        if ($trimmedDate === '') {
            if ($mergeMode === 'merge' && is_string($currentState[$key] ?? null) && $currentState[$key] !== '') {
                return ['present' => true, 'value' => null];
            }

            return ['present' => false, 'value' => null];
        }

        if ($key === 'date_period' && ! in_array(strtolower($trimmedDate), DateWindowResolver::PERIODS, true)) {
            $droppedFields[] = "{$dropPrefix}date_period";

            return ['present' => false, 'value' => null];
        }

        return [
            'present' => true,
            'value' => $key === 'date_period' ? strtolower($trimmedDate) : $trimmedDate,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     */
    private function validateBaseStateOnly(
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        Request $request,
        bool $relaxed = false,
    ): TableQueryState {
        $effectiveConfig = $relaxed ? (clone $strictConfig)->strictApiValidation(false) : $strictConfig;

        try {
            return $this->requestValidator->validateQueryStateArray($table, $effectiveConfig, $baseState, $request);
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray($table, $effectiveConfig, [], $request);
        }
    }

    private function validateIteratively(
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        array &$patch,
        string $mergeMode,
        Request $request,
        array &$droppedFields,
        array $ambiguities,
        bool $allowEmptyFallback = false,
        bool $throwOnEmpty = true,
        bool $relaxedFallbackOnEmpty = false,
    ): TableQueryState {
        $maxAttempts = 40;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($patch === []) {
                if ($allowEmptyFallback || ! $throwOnEmpty) {
                    return $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, $relaxedFallbackOnEmpty);
                }

                throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
            }

            $candidate = $this->mergePatchOntoBase($baseState, $patch, $mergeMode);

            try {
                return $this->requestValidator->validateQueryStateArray($table, $strictConfig, $candidate, $request);
            } catch (ValidationException $e) {
                $changed = self::stripFailingFields($patch, $baseState, $e->errors(), $droppedFields);

                if (! $changed) {
                    foreach (array_keys($patch) as $remainingKey) {
                        $droppedFields[] = $remainingKey;
                    }
                    $patch = [];

                    if ($allowEmptyFallback || ! $throwOnEmpty) {
                        return $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, $relaxedFallbackOnEmpty);
                    }

                    throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
                }
            }
        }

        if ($allowEmptyFallback || ! $throwOnEmpty) {
            $patch = [];

            return $this->validateBaseStateOnly($table, $strictConfig, $baseState, $request, $relaxedFallbackOnEmpty);
        }

        throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $droppedFields
     *
     * @internal
     */
    public static function stripFailingFieldsFromPatch(
        array &$patch,
        array &$baseState,
        array $errors,
        array &$droppedFields,
        string $dropPrefix = '',
        string $filtersDropKey = 'filters',
    ): bool {
        return self::stripFailingFields($patch, $baseState, $errors, $droppedFields, $dropPrefix, $filtersDropKey);
    }

    /**
     * Strip failing fields from the AI patch (or base state) so valid sibling fields survive.
     *
     * Specific field errors (e.g. filters.currency, sort.1, search) run first; aggregate collection
     * errors (e.g. maxFilterCount on "filters" or maxItems on "sort") only run when no specific
     * error was stripped in that round so an invalid sibling never evicts a valid filter or sort.
     *
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $droppedFields
     *
     * @internal
     */
    public static function stripFailingFields(
        array &$patch,
        array &$baseState,
        array $errors,
        array &$droppedFields,
        string $dropPrefix = '',
        string $filtersDropKey = 'filters',
    ): bool {
        $changed = false;
        $aggregateErrors = [];

        foreach (array_keys($errors) as $errorKey) {
            if (in_array($errorKey, ['filters', 'sort', 'filter_presets', 'view_options'], true)) {
                $aggregateErrors[] = $errorKey;

                continue;
            }

            if (preg_match('/^view_options\.([^.]+)/', $errorKey, $matches) === 1) {
                $optKey = $matches[1];

                if (isset($patch['view_options']) && is_array($patch['view_options']) && array_key_exists($optKey, $patch['view_options'])) {
                    unset($patch['view_options'][$optKey]);
                    $droppedFields[] = "view_options.{$optKey}";
                    $changed = true;

                    if ($patch['view_options'] === []) {
                        unset($patch['view_options']);
                    }

                    continue;
                }

                if (isset($baseState['view_options']) && is_array($baseState['view_options']) && array_key_exists($optKey, $baseState['view_options'])) {
                    unset($baseState['view_options'][$optKey]);
                    $changed = true;
                }

                continue;
            }

            if (preg_match('/^filters\.([^.]+)/', $errorKey, $matches) === 1) {
                $fKey = $matches[1];

                if (isset($patch['filters']) && is_array($patch['filters']) && array_key_exists($fKey, $patch['filters'])) {
                    unset($patch['filters'][$fKey]);
                    $droppedFields[] = "{$dropPrefix}{$filtersDropKey}.{$fKey}";
                    $changed = true;

                    if ($patch['filters'] === []) {
                        unset($patch['filters']);
                    }

                    continue;
                }

                if (isset($baseState['filters']) && is_array($baseState['filters']) && array_key_exists($fKey, $baseState['filters'])) {
                    unset($baseState['filters'][$fKey]);
                    $changed = true;
                }

                continue;
            }

            if (preg_match('/^sort\.(\d+)/', $errorKey, $matches) === 1) {
                $idx = (int) $matches[1];

                if (isset($patch['sort']) && is_array($patch['sort']) && isset($patch['sort'][$idx])) {
                    $col = is_array($patch['sort'][$idx]) ? ($patch['sort'][$idx]['column'] ?? null) : null;
                    unset($patch['sort'][$idx]);
                    $patch['sort'] = array_values($patch['sort']);
                    $droppedFields[] = is_string($col) && $col !== '' ? "{$dropPrefix}sort.{$col}" : "{$dropPrefix}sort";
                    $changed = true;

                    if ($patch['sort'] === []) {
                        unset($patch['sort']);
                    }

                    continue;
                }

                if (isset($baseState['sort']) && is_array($baseState['sort']) && isset($baseState['sort'][$idx])) {
                    unset($baseState['sort'][$idx]);
                    $baseState['sort'] = array_values($baseState['sort']);
                    $changed = true;

                    if ($baseState['sort'] === []) {
                        unset($baseState['sort']);
                    }
                }

                continue;
            }

            if (preg_match('/^filter_presets\.(\d+)/', $errorKey, $matches) === 1) {
                $idx = (int) $matches[1];

                if (isset($patch['filter_presets']) && is_array($patch['filter_presets']) && isset($patch['filter_presets'][$idx])) {
                    $preset = $patch['filter_presets'][$idx];
                    unset($patch['filter_presets'][$idx]);
                    $patch['filter_presets'] = array_values($patch['filter_presets']);
                    $droppedFields[] = is_string($preset) && $preset !== '' ? "{$dropPrefix}filter_presets.{$preset}" : "{$dropPrefix}filter_presets";
                    $changed = true;

                    if ($patch['filter_presets'] === []) {
                        unset($patch['filter_presets']);
                    }

                    continue;
                }

                if (isset($baseState['filter_presets']) && is_array($baseState['filter_presets']) && isset($baseState['filter_presets'][$idx])) {
                    unset($baseState['filter_presets'][$idx]);
                    $baseState['filter_presets'] = array_values($baseState['filter_presets']);
                    $changed = true;

                    if ($baseState['filter_presets'] === []) {
                        unset($baseState['filter_presets']);
                    }
                }

                continue;
            }

            if ($errorKey === 'date_end'
                && array_key_exists('date_end', $patch)
                && array_key_exists('date_start', $patch)
                && self::errorMentionsAfterOrEqual($errors['date_end'])) {
                unset($patch['date_start'], $patch['date_end']);
                $droppedFields[] = 'date_start';
                $droppedFields[] = 'date_end';
                $changed = true;

                continue;
            }

            $rootKey = explode('.', $errorKey)[0];

            if (array_key_exists($rootKey, $patch)) {
                unset($patch[$rootKey]);
                $dropKey = $rootKey === 'filters' ? $filtersDropKey : $rootKey;
                $droppedFields[] = "{$dropPrefix}{$dropKey}";
                $changed = true;

                continue;
            }

            if (array_key_exists($rootKey, $baseState)) {
                unset($baseState[$rootKey]);
                $changed = true;
            }
        }

        if ($changed) {
            return true;
        }

        foreach ($aggregateErrors as $errorKey) {
            if ($errorKey === 'filters') {
                if (isset($patch['filters']) && is_array($patch['filters']) && $patch['filters'] !== []) {
                    $lastKey = (string) array_key_last($patch['filters']);
                    unset($patch['filters'][$lastKey]);
                    $droppedFields[] = "{$dropPrefix}{$filtersDropKey}.{$lastKey}";
                    $changed = true;

                    if ($patch['filters'] === []) {
                        unset($patch['filters']);
                    }

                    continue;
                }

                if (isset($baseState['filters']) && is_array($baseState['filters']) && $baseState['filters'] !== []) {
                    $baseLastKey = (string) array_key_last($baseState['filters']);
                    unset($baseState['filters'][$baseLastKey]);
                    $changed = true;

                    continue;
                }
            }

            if ($errorKey === 'sort') {
                if (isset($patch['sort']) && is_array($patch['sort']) && $patch['sort'] !== []) {
                    if (count($patch['sort']) > 1) {
                        $removed = array_pop($patch['sort']);
                        $col = is_array($removed) ? ($removed['column'] ?? null) : null;
                        $droppedFields[] = is_string($col) && $col !== '' ? "{$dropPrefix}sort.{$col}" : "{$dropPrefix}sort";
                    } else {
                        unset($patch['sort']);
                        $droppedFields[] = "{$dropPrefix}sort";
                    }
                    $changed = true;

                    continue;
                }

                if (isset($baseState['sort']) && is_array($baseState['sort']) && $baseState['sort'] !== []) {
                    array_pop($baseState['sort']);
                    $changed = true;

                    if ($baseState['sort'] === []) {
                        unset($baseState['sort']);
                    }

                    continue;
                }
            }

            if ($errorKey === 'filter_presets') {
                if (isset($patch['filter_presets']) && is_array($patch['filter_presets']) && $patch['filter_presets'] !== []) {
                    $removed = array_pop($patch['filter_presets']);
                    $droppedFields[] = is_string($removed) && $removed !== '' ? "{$dropPrefix}filter_presets.{$removed}" : "{$dropPrefix}filter_presets";
                    $changed = true;

                    if ($patch['filter_presets'] === []) {
                        unset($patch['filter_presets']);
                    }
                } elseif (isset($baseState['filter_presets']) && is_array($baseState['filter_presets']) && $baseState['filter_presets'] !== []) {
                    array_pop($baseState['filter_presets']);
                    $changed = true;

                    if ($baseState['filter_presets'] === []) {
                        unset($baseState['filter_presets']);
                    }
                }

                continue;
            }

            if ($errorKey === 'view_options') {
                if (isset($patch['view_options']) && is_array($patch['view_options']) && $patch['view_options'] !== []) {
                    foreach (array_keys($patch['view_options']) as $optKey) {
                        $droppedFields[] = 'view_options.'.(string) $optKey;
                    }

                    unset($patch['view_options']);
                    $changed = true;
                } elseif (isset($baseState['view_options'])) {
                    unset($baseState['view_options']);
                    $changed = true;
                }
            }
        }

        return $changed;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @return array<string, mixed>
     */
    private function sanitizeBaseState(
        AbstractTable $table,
        TableConfig $config,
        array $currentState,
        Request $request,
        bool $includeViewOptions = false,
    ): array {
        $filtered = [];
        $baseKeys = $includeViewOptions ? [...self::ALLOWED_KEYS, 'view_options'] : self::ALLOWED_KEYS;

        foreach ($baseKeys as $key) {
            if (array_key_exists($key, $currentState)) {
                $filtered[$key] = $currentState[$key];
            }
        }

        if ($filtered === []) {
            return [];
        }

        try {
            $validated = $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $filtered,
                $request,
            );

            $arr = $validated->toArray();

            $base = [
                'search' => $arr['search'],
                'filters' => $arr['filters'],
                'sort' => $arr['sort'],
                'tab' => $arr['tab'],
                'filter_presets' => $arr['filter_presets'],
                'group_by' => $arr['group_by'],
                'mode' => $arr['mode'],
                'per_page' => $arr['per_page'],
                'date_start' => $arr['date_start'],
                'date_end' => $arr['date_end'],
                'date_period' => $arr['date_period'],
            ];

            if ($includeViewOptions && isset($arr['view_options']) && is_array($arr['view_options']) && $arr['view_options'] !== []) {
                $base['view_options'] = $arr['view_options'];
            }

            return $base;
        } catch (ValidationException) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergePatchOntoBase(array $baseState, array $patch, string $mergeMode): array
    {
        if ($mergeMode === 'replace') {
            $candidate = $patch;
            $candidate['page'] = 1;
            $candidate['cursor'] = null;

            return $candidate;
        }

        $candidate = $baseState;

        foreach ($patch as $key => $value) {
            if ($key === 'filters' && is_array($value)) {
                $baseFilters = is_array($candidate['filters'] ?? null) ? $candidate['filters'] : [];
                $mergedFilters = array_merge($baseFilters, $value);

                foreach ($mergedFilters as $fKey => $fVal) {
                    if ($fVal === null || $fVal === '' || $fVal === []) {
                        unset($mergedFilters[$fKey]);
                    }
                }

                $candidate['filters'] = $mergedFilters;

                continue;
            }

            if ($key === 'filter_presets' && is_array($value)) {
                $basePresets = is_array($candidate['filter_presets'] ?? null) ? $candidate['filter_presets'] : [];
                $candidate['filter_presets'] = array_values(array_unique(array_merge($basePresets, $value)));

                continue;
            }

            if ($key === 'view_options' && is_array($value)) {
                $baseOptions = is_array($candidate['view_options'] ?? null) ? $candidate['view_options'] : [];
                $mergedOptions = array_merge($baseOptions, $value);

                foreach ($mergedOptions as $optKey => $optVal) {
                    if ($optVal === null || $optVal === '') {
                        unset($mergedOptions[$optKey]);
                    }
                }

                $candidate['view_options'] = $mergedOptions;

                continue;
            }

            $candidate[$key] = $value;
        }

        $candidate['page'] = 1;
        $candidate['cursor'] = null;

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $lookups
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    public static function buildChipsForPatch(array $patch, array $lookups): array
    {
        /** @var list<array{type: string, key: string, label: string, value_label: string}> */
        return self::buildAppliedChips(
            patch: $patch,
            filtersByKey: $lookups['filtersByKey'] ?? [],
            colLabels: $lookups['colLabels'] ?? [],
            tabLabels: $lookups['tabLabels'] ?? [],
            presetLabels: $lookups['presetLabels'] ?? [],
            groupLabels: $lookups['groupLabels'] ?? [],
            modeLabels: $lookups['modeLabels'] ?? [],
        );
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $tabLabels
     * @param  array<string, string>  $presetLabels
     * @param  array<string, string>  $groupLabels
     * @param  array<string, string>  $modeLabels
     * @param  array<string, array<string, mixed>>  $modeMap
     * @return list<array{type: string, key: string, label: string, value_label: string, meta?: array<string, mixed>}>
     */
    private static function buildAppliedChips(
        array $patch,
        array $filtersByKey,
        array $colLabels,
        array $tabLabels,
        array $presetLabels,
        array $groupLabels,
        array $modeLabels,
        bool $includePerPageChip = false,
        ?AiTableSchema $schema = null,
        array $modeMap = [],
        string $effectiveModeKey = 'table',
        ?TableQueryState $validatedState = null,
        bool $datesAutoClearedByModeSwitch = false,
        string $chipLocale = 'en',
    ): array {
        $chips = [];
        $clearedLabel = self::translateChip('ai.chip_cleared', [], $chipLocale, 'Cleared');

        if (array_key_exists('search', $patch)) {
            $chips[] = [
                'type' => 'search',
                'key' => 'search',
                'label' => self::translateChip('ai.chip_search', [], $chipLocale, 'Search'),
                'value_label' => is_string($patch['search']) && $patch['search'] !== '' ? $patch['search'] : $clearedLabel,
            ];
        }

        if (isset($patch['filters']) && is_array($patch['filters'])) {
            foreach ($patch['filters'] as $filterKey => $filterValue) {
                $filterSchema = $filtersByKey[$filterKey] ?? [];
                $label = is_string($filterSchema['label'] ?? null) ? $filterSchema['label'] : Str::headline((string) $filterKey);
                $chips[] = [
                    'type' => 'filter',
                    'key' => (string) $filterKey,
                    'label' => $label,
                    'value_label' => self::formatFilterChipValue($filterSchema, $filterValue, $chipLocale),
                ];
            }
        }

        if (isset($patch['sort']) && is_array($patch['sort'])) {
            foreach ($patch['sort'] as $clause) {
                if (! is_array($clause) || ! is_string($clause['column'] ?? null)) {
                    continue;
                }

                $col = $clause['column'];
                $dir = strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc'
                    ? self::translateChip('ai.chip_sort_desc', [], $chipLocale, 'Desc')
                    : self::translateChip('ai.chip_sort_asc', [], $chipLocale, 'Asc');
                $chips[] = [
                    'type' => 'sort',
                    'key' => $col,
                    'label' => $colLabels[$col] ?? Str::headline($col),
                    'value_label' => $dir,
                ];
            }
        }

        if (array_key_exists('tab', $patch)) {
            $tabKey = is_string($patch['tab']) ? $patch['tab'] : '';
            $chips[] = [
                'type' => 'tab',
                'key' => $tabKey !== '' ? $tabKey : 'default',
                'label' => self::translateChip('ai.chip_tab', [], $chipLocale, 'Tab'),
                'value_label' => $tabKey !== '' ? ($tabLabels[$tabKey] ?? Str::headline($tabKey)) : $clearedLabel,
            ];
        }

        if (isset($patch['filter_presets']) && is_array($patch['filter_presets'])) {
            $presetLabel = self::translateChip('ai.chip_preset', [], $chipLocale, 'Preset');

            foreach ($patch['filter_presets'] as $presetKey) {
                if (! is_string($presetKey)) {
                    continue;
                }

                $chips[] = [
                    'type' => 'preset',
                    'key' => $presetKey,
                    'label' => $presetLabel,
                    'value_label' => $presetLabels[$presetKey] ?? Str::headline($presetKey),
                ];
            }
        }

        if (array_key_exists('group_by', $patch)) {
            $groupKey = is_string($patch['group_by']) ? $patch['group_by'] : '';
            $chips[] = [
                'type' => 'group_by',
                'key' => $groupKey !== '' ? $groupKey : 'none',
                'label' => self::translateChip('ai.chip_group_by', [], $chipLocale, 'Group by'),
                'value_label' => $groupKey !== '' ? ($groupLabels[$groupKey] ?? Str::headline($groupKey)) : $clearedLabel,
            ];
        }

        if (isset($patch['mode']) && is_string($patch['mode'])) {
            $modeKey = $patch['mode'];
            $modeChip = [
                'type' => 'mode',
                'key' => $modeKey,
                'label' => self::translateChip('ai.chip_view', [], $chipLocale, 'View'),
                'value_label' => self::sanitizeText($modeLabels[$modeKey] ?? Str::headline($modeKey), 200),
            ];

            if ($schema?->viewNavigationEnabled === true) {
                $modeChip['meta'] = [
                    'view_type' => (string) ($modeMap[$modeKey]['type'] ?? 'custom'),
                    'date_paginated' => (bool) ($modeMap[$modeKey]['date_paginated'] ?? false),
                ];
            }

            $chips[] = $modeChip;
        }

        if ($schema?->viewNavigationEnabled === true && isset($patch['view_options']) && is_array($patch['view_options'])) {
            foreach ($patch['view_options'] as $optKey => $optVal) {
                $strOptKey = (string) $optKey;
                $chipLabel = self::VIEW_OPTION_LABELS[$strOptKey] ?? Str::headline($strOptKey);
                $chips[] = [
                    'type' => 'view_option',
                    'key' => $strOptKey,
                    'label' => self::sanitizeText($chipLabel, 120),
                    'value_label' => self::formatViewOptionChipValue($strOptKey, $optVal, $colLabels, $groupLabels, $chipLocale),
                    'meta' => [
                        'mode' => $effectiveModeKey,
                    ],
                ];
            }
        }

        if (! $datesAutoClearedByModeSwitch
            && (array_key_exists('date_start', $patch) || array_key_exists('date_end', $patch) || array_key_exists('date_period', $patch))) {
            $dateWindowLabel = self::translateChip('ai.chip_date_window', [], $chipLocale, 'Date window');

            if ($schema?->viewNavigationEnabled === true) {
                $resolvedStart = is_string($patch['date_start'] ?? null) ? $patch['date_start'] : $validatedState?->dateStart;
                $resolvedEnd = is_string($patch['date_end'] ?? null) ? $patch['date_end'] : $validatedState?->dateEnd;
                $resolvedPeriod = is_string($patch['date_period'] ?? null) ? $patch['date_period'] : $validatedState?->datePeriod;

                if ($resolvedStart === null && $resolvedEnd === null && $resolvedPeriod === null) {
                    $chips[] = [
                        'type' => 'date_window',
                        'key' => 'date_window',
                        'label' => $dateWindowLabel,
                        'value_label' => $clearedLabel,
                    ];
                } else {
                    $valueLabel = $resolvedStart !== null && $resolvedEnd !== null
                        ? DateWindowResolver::formatChipLabel($resolvedStart, $resolvedEnd, $resolvedPeriod, $schema->timezone)
                        : ($resolvedPeriod !== null ? ucfirst($resolvedPeriod) : 'Date range');

                    $dateChip = [
                        'type' => 'date_window',
                        'key' => 'date_window',
                        'label' => $dateWindowLabel,
                        'value_label' => self::sanitizeText($valueLabel, 200),
                    ];

                    if ($resolvedStart !== null && $resolvedEnd !== null) {
                        $dateChip['meta'] = [
                            'start' => $resolvedStart,
                            'end' => $resolvedEnd,
                            'period' => $resolvedPeriod,
                            'timezone' => $schema->timezone,
                            'mode' => $effectiveModeKey,
                        ];
                    }

                    $chips[] = $dateChip;
                }
            } else {
                $parts = [];

                if (is_string($patch['date_period'] ?? null) && $patch['date_period'] !== '') {
                    $parts[] = ucfirst($patch['date_period']);
                }

                if (is_string($patch['date_start'] ?? null) || is_string($patch['date_end'] ?? null)) {
                    $from = (string) ($patch['date_start'] ?? '...');
                    $to = (string) ($patch['date_end'] ?? '...');
                    $parts[] = self::translateChip('ai.chip_date_range_to', ['from' => $from, 'to' => $to], $chipLocale, "{$from} to {$to}");
                }

                $chips[] = [
                    'type' => 'date_window',
                    'key' => 'date_window',
                    'label' => $dateWindowLabel,
                    'value_label' => $parts !== [] ? implode(' · ', $parts) : $clearedLabel,
                ];
            }
        }

        if ($includePerPageChip && isset($patch['per_page']) && is_int($patch['per_page'])) {
            $chips[] = [
                'type' => 'per_page',
                'key' => 'per_page',
                'label' => self::translateChip('ai.chip_per_page', [], $chipLocale, 'Per page'),
                'value_label' => (string) $patch['per_page'],
            ];
        }

        return $chips;
    }

    /**
     * Sanitize untrusted driver ui_patch against live capability gates, exposed columns, and ColumnPreferences::reconcile().
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawUiPatch
     * @param  array<string, mixed>  $currentUiState
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $columnSetLabels
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return array<string, mixed>
     */
    private function sanitizeUiPatch(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        array $rawUiPatch,
        array $currentUiState,
        Request $request,
        array &$colLabels,
        array &$columnSetLabels,
        array &$droppedFields,
        array &$ambiguities,
    ): array {
        if ($rawUiPatch === []) {
            return [];
        }

        $columnVisibilityEnabled = $schema->columnVisibilityEnabled
            && $aiConfig->allowsColumnVisibility()
            && $config->allowsColumnVisibility();

        $baseLayout = $aiConfig->allowsQuery() && $aiConfig->allowsColumnLayout();
        $layoutCapabilities = [
            'ordering' => $baseLayout && ($schema->columnLayoutCapabilities['ordering'] ?? false) && $config->allowsColumnOrdering(),
            'pinning' => $baseLayout && ($schema->columnLayoutCapabilities['pinning'] ?? false) && $config->allowsColumnPinning(),
            'density' => $baseLayout && ($schema->columnLayoutCapabilities['density'] ?? false) && $config->allowsDensityToggle(),
            'wrap' => $baseLayout && ($schema->columnLayoutCapabilities['wrap'] ?? false) && $config->allowsWrapToggle(),
            'resize' => $baseLayout && ($schema->columnLayoutCapabilities['resize'] ?? false) && $config->allowsColumnResizing(),
        ];
        $anyLayoutCapability = $layoutCapabilities['ordering']
            || $layoutCapabilities['pinning']
            || $layoutCapabilities['density']
            || $layoutCapabilities['wrap']
            || $layoutCapabilities['resize'];

        $hasOnlyVisibilityKeys = true;
        foreach (array_keys($rawUiPatch) as $rawKey) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::VISIBILITY_UI_PATCH_KEYS, true)) {
                $hasOnlyVisibilityKeys = false;

                break;
            }
        }

        if (! $columnVisibilityEnabled && $hasOnlyVisibilityKeys) {
            $droppedFields[] = 'ui_patch';

            return [];
        }

        $exposedColumnsByKey = [];
        $schemaColumnsByKey = [];
        foreach ($schema->columns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
            if ($colKey !== '' && ! self::isPrototypePollutionKey($colKey)) {
                $exposedColumnsByKey[$colKey] = true;
                $schemaColumnsByKey[$colKey] = $col;
            }
        }

        $toggleableColumnsByKey = [];
        if ($columnVisibilityEnabled) {
            foreach ($schema->toggleableColumns as $col) {
                $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
                if ($colKey !== '') {
                    $toggleableColumnsByKey[$colKey] = true;
                    if (! isset($colLabels[$colKey]) && is_string($col['label'] ?? null)) {
                        $colLabels[$colKey] = $col['label'];
                    }
                }
            }
        }

        $columnSetsByKey = [];
        if ($columnVisibilityEnabled) {
            foreach ($schema->columnSets as $set) {
                $setKey = is_string($set['key'] ?? null) ? $set['key'] : '';
                if ($setKey === '') {
                    continue;
                }

                $setCols = is_array($set['columns'] ?? null)
                    ? array_values(array_filter(
                        $set['columns'],
                        static fn (mixed $k): bool => is_string($k) && isset($exposedColumnsByKey[$k]),
                    ))
                    : [];

                if ($setCols === []) {
                    continue;
                }

                $columnSetsByKey[$setKey] = $setCols;
                $columnSetLabels[$setKey] = is_string($set['label'] ?? null) && $set['label'] !== ''
                    ? $set['label']
                    : Str::headline($setKey);
            }
        }

        $tableVisibleColumns = [];
        $visibleByKey = [];
        $orderableColumnsByKey = [];
        $pinnableColumnsByKey = [];

        if ($anyLayoutCapability) {
            $builder = TableBuilder::resolve($table, $config, $request);
            $tableVisibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $column): bool => $column->isVisible($request),
            ));

            foreach ($tableVisibleColumns as $column) {
                $visibleByKey[$column->getKey()] = $column;
            }

            foreach ($schema->orderableColumns as $colKey) {
                if (! is_string($colKey) || ! isset($exposedColumnsByKey[$colKey])) {
                    continue;
                }
                if (isset($visibleByKey[$colKey]) && ($visibleByKey[$colKey]->getMeta()['locked'] ?? false) === true) {
                    continue;
                }
                $orderableColumnsByKey[$colKey] = true;
            }

            foreach ($schema->pinnableColumns as $colKey) {
                if (! is_string($colKey) || ! isset($exposedColumnsByKey[$colKey])) {
                    continue;
                }
                if (isset($visibleByKey[$colKey]) && ! $visibleByKey[$colKey]->isPinnable()) {
                    continue;
                }
                $pinnableColumnsByKey[$colKey] = true;
            }
        }

        $maxCols = count($schema->columns);

        $resetLayout = false;
        $columnOrder = null;
        $moveFirst = null;
        $moveLast = null;
        $pinLeft = null;
        $pinRight = null;
        $unpinColumns = null;
        $density = null;
        $wrap = null;
        $columnWrap = null;
        $columnWidths = null;

        foreach ($rawUiPatch as $rawKey => $value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_UI_PATCH_KEYS, true)) {
                $droppedFields[] = "ui_patch.{$key}";

                continue;
            }

            if (in_array($key, self::VISIBILITY_UI_PATCH_KEYS, true)) {
                if (! $columnVisibilityEnabled && $value !== null && $value !== [] && $value !== '') {
                    $droppedFields[] = "ui_patch.{$key}";
                }

                continue;
            }

            if ($key === 'reset_layout') {
                if (! $anyLayoutCapability) {
                    if ($value !== false && $value !== null) {
                        $droppedFields[] = 'ui_patch.reset_layout';
                    }

                    continue;
                }

                if ($value === false || $value === null) {
                    continue;
                }

                if (! is_bool($value)) {
                    $droppedFields[] = 'ui_patch.reset_layout';

                    continue;
                }

                $resetLayout = true;

                continue;
            }

            if (in_array($key, ['column_order', 'move_columns_first', 'move_columns_last'], true)) {
                if (! $layoutCapabilities['ordering']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = "ui_patch.{$key}";
                    }

                    continue;
                }

                $sanitizedList = $this->sanitizeUiColumnList($key, $value, $orderableColumnsByKey, $maxCols, $droppedFields);

                if ($key === 'column_order') {
                    $columnOrder = $sanitizedList;
                } elseif ($key === 'move_columns_first') {
                    $moveFirst = $sanitizedList;
                } else {
                    $moveLast = $sanitizedList;
                }

                continue;
            }

            if (in_array($key, ['pin_left', 'pin_right', 'unpin_columns'], true)) {
                if (! $layoutCapabilities['pinning']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = "ui_patch.{$key}";
                    }

                    continue;
                }

                $sanitizedList = $this->sanitizeUiColumnList($key, $value, $pinnableColumnsByKey, $maxCols, $droppedFields);

                if ($key === 'pin_left') {
                    $pinLeft = $sanitizedList;
                } elseif ($key === 'pin_right') {
                    $pinRight = $sanitizedList;
                } else {
                    $unpinColumns = $sanitizedList;
                }

                continue;
            }

            if ($key === 'density') {
                if (! $layoutCapabilities['density']) {
                    if ($value !== null && $value !== '') {
                        $droppedFields[] = 'ui_patch.density';
                    }

                    continue;
                }

                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'ui_patch.density';

                    continue;
                }

                $enum = TableDensity::tryFrom(strtolower(trim($value)));

                if ($enum === null) {
                    $droppedFields[] = 'ui_patch.density';

                    continue;
                }

                $density = $enum->value;

                continue;
            }

            if ($key === 'wrap') {
                if (! $layoutCapabilities['wrap']) {
                    if ($value !== null && $value !== '') {
                        $droppedFields[] = 'ui_patch.wrap';
                    }

                    continue;
                }

                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'ui_patch.wrap';

                    continue;
                }

                $enum = WrapMode::tryFrom(strtolower(trim($value)));

                if ($enum === null) {
                    $droppedFields[] = 'ui_patch.wrap';

                    continue;
                }

                $wrap = $enum->value;

                continue;
            }

            if ($key === 'column_wrap') {
                if (! $layoutCapabilities['wrap']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = 'ui_patch.column_wrap';
                    }

                    continue;
                }

                if ($value === null || $value === []) {
                    continue;
                }

                if (! is_array($value) || array_is_list($value)) {
                    $droppedFields[] = 'ui_patch.column_wrap';

                    continue;
                }

                $sanitizedWrapMap = [];

                foreach ($value as $rawColKey => $rawMode) {
                    $colKey = (string) $rawColKey;

                    if (! is_string($rawColKey) || self::isPrototypePollutionKey($rawColKey) || ! isset($exposedColumnsByKey[$colKey])) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    if (! is_string($rawMode)) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    $modeEnum = WrapMode::tryFrom(strtolower(trim($rawMode)));

                    if ($modeEnum === null) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    if ($maxCols > 0 && count($sanitizedWrapMap) >= $maxCols) {
                        $droppedFields[] = "ui_patch.column_wrap.{$colKey}";

                        continue;
                    }

                    $sanitizedWrapMap[$colKey] = $modeEnum->value;
                }

                if ($sanitizedWrapMap !== []) {
                    $columnWrap = $sanitizedWrapMap;
                }

                continue;
            }

            if ($key === 'column_widths') {
                if (! $layoutCapabilities['resize']) {
                    if ($value !== null && $value !== []) {
                        $droppedFields[] = 'ui_patch.column_widths';
                    }

                    continue;
                }

                if ($value === null || $value === []) {
                    continue;
                }

                if (! is_array($value) || array_is_list($value)) {
                    $droppedFields[] = 'ui_patch.column_widths';

                    continue;
                }

                $sanitizedWidths = [];

                foreach ($value as $rawColKey => $rawWidth) {
                    $colKey = (string) $rawColKey;

                    if (! is_string($rawColKey)
                        || self::isPrototypePollutionKey($rawColKey)
                        || ! isset($exposedColumnsByKey[$colKey])
                    ) {
                        $droppedFields[] = "ui_patch.column_widths.{$colKey}";

                        continue;
                    }

                    $colObj = $visibleByKey[$colKey] ?? null;
                    $schemaCol = $schemaColumnsByKey[$colKey] ?? [];
                    $isResizable = ($colObj === null || $colObj->isResizable())
                        && (($schemaCol['resizable'] ?? true) !== false);

                    if (! $isResizable) {
                        $droppedFields[] = "ui_patch.column_widths.{$colKey}";

                        continue;
                    }

                    if (! (is_int($rawWidth) || (is_float($rawWidth) && is_finite($rawWidth))) || $rawWidth <= 0) {
                        $droppedFields[] = "ui_patch.column_widths.{$colKey}";

                        continue;
                    }

                    if ($maxCols > 0 && count($sanitizedWidths) >= $maxCols) {
                        $droppedFields[] = "ui_patch.column_widths.{$colKey}";

                        continue;
                    }

                    $parsedMin = AiTableSchema::parseNumericPx($colObj?->getMinWidth() ?? ($schemaCol['min_width'] ?? null));
                    $parsedMax = AiTableSchema::parseNumericPx($colObj?->getMaxWidth() ?? ($schemaCol['max_width'] ?? null));
                    $minPx = max(40, $parsedMin ?? 40);
                    $maxPx = min(1200, $parsedMax ?? 1200);
                    $maxPx = max($minPx, $maxPx);

                    $clamped = max((float) $minPx, min((float) $maxPx, (float) $rawWidth));
                    $sanitizedWidths[$colKey] = floor($clamped) === $clamped ? (int) $clamped : $clamped;
                }

                if ($sanitizedWidths !== []) {
                    $columnWidths = $sanitizedWidths;
                }
            }
        }

        // Visibility sanitization: column_set -> visible_columns -> show_columns -> hide_columns.
        $columnSet = null;
        $visibleColumnsPatch = null;
        $showColumns = null;
        $hideColumns = null;

        if ($columnVisibilityEnabled) {
            if (array_key_exists('column_set', $rawUiPatch)) {
                $setVal = $rawUiPatch['column_set'];

                if ($setVal !== null && $setVal !== '') {
                    if (is_array($setVal) && self::hasPrototypePollutionKeys($setVal)) {
                        $droppedFields[] = 'ui_patch.column_set';
                    } elseif (! is_string($setVal) || self::isPrototypePollutionKey($setVal) || ! isset($columnSetsByKey[$setVal])) {
                        $droppedFields[] = 'ui_patch.column_set';
                    } else {
                        $columnSet = $setVal;
                    }
                }
            }

            if (array_key_exists('visible_columns', $rawUiPatch) && $rawUiPatch['visible_columns'] !== null) {
                if ($columnSet !== null) {
                    $droppedFields[] = 'ui_patch.visible_columns';
                } else {
                    $visibleColumnsPatch = $this->sanitizeUiColumnList(
                        field: 'visible_columns',
                        rawValue: $rawUiPatch['visible_columns'],
                        allowedKeys: $exposedColumnsByKey,
                        maxCount: $maxCols,
                        droppedFields: $droppedFields,
                        dropEmptyArray: true,
                        requireList: false,
                    );
                }
            }

            if (array_key_exists('show_columns', $rawUiPatch) && $rawUiPatch['show_columns'] !== null) {
                $showColumns = $this->sanitizeUiColumnList(
                    field: 'show_columns',
                    rawValue: $rawUiPatch['show_columns'],
                    allowedKeys: $toggleableColumnsByKey,
                    maxCount: $maxCols,
                    droppedFields: $droppedFields,
                    dropEmptyArray: false,
                    requireList: false,
                );
            }

            if (array_key_exists('hide_columns', $rawUiPatch) && $rawUiPatch['hide_columns'] !== null) {
                $hideColumns = $this->sanitizeUiColumnList(
                    field: 'hide_columns',
                    rawValue: $rawUiPatch['hide_columns'],
                    allowedKeys: $toggleableColumnsByKey,
                    maxCount: $maxCols,
                    droppedFields: $droppedFields,
                    dropEmptyArray: false,
                    requireList: false,
                );
            }

            // Visibility conflict resolution: show_columns takes precedence over hide_columns.
            if ($showColumns !== null && $hideColumns !== null) {
                $showLookup = array_flip($showColumns);
                $filteredHide = [];

                foreach ($hideColumns as $colKey) {
                    if (isset($showLookup[$colKey])) {
                        $droppedFields[] = "ui_patch.hide_columns.{$colKey}";

                        continue;
                    }

                    $filteredHide[] = $colKey;
                }

                $hideColumns = $filteredHide !== [] ? $filteredHide : null;
            }

            $visibilityPatch = [];
            if ($columnSet !== null) {
                $visibilityPatch['column_set'] = $columnSet;
            }
            if ($visibleColumnsPatch !== null) {
                $visibilityPatch['visible_columns'] = $visibleColumnsPatch;
            }
            if ($showColumns !== null) {
                $visibilityPatch['show_columns'] = $showColumns;
            }
            if ($hideColumns !== null) {
                $visibilityPatch['hide_columns'] = $hideColumns;
            }

            // Minimum-1-visible-column guard.
            if ($visibilityPatch !== []
                && $schema->columns !== []
                && $this->simulateVisibleColumnCount($schema, $visibilityPatch, $currentUiState, $toggleableColumnsByKey, $columnSetsByKey) === 0
            ) {
                if ($hideColumns !== null) {
                    $hideColumns = null;
                    $droppedFields[] = 'ui_patch.hide_columns';
                } elseif ($visibleColumnsPatch !== null) {
                    $visibleColumnsPatch = null;
                    $droppedFields[] = 'ui_patch.visible_columns';
                }

                $ambiguities[] = (string) trans('tabula::tabula.ai.min_visible_column_ambiguity');
            }
        }

        // Ordering conflict resolution: column_order beats move_columns_first/last; move_columns_first beats move_columns_last.
        if ($columnOrder !== null) {
            if ($moveFirst !== null) {
                $droppedFields[] = 'ui_patch.move_columns_first';
                $moveFirst = null;
            }

            if ($moveLast !== null) {
                $droppedFields[] = 'ui_patch.move_columns_last';
                $moveLast = null;
            }
        } elseif ($moveFirst !== null && $moveLast !== null) {
            $firstSet = array_flip($moveFirst);
            $filteredLast = [];

            foreach ($moveLast as $colKey) {
                if (isset($firstSet[$colKey])) {
                    $droppedFields[] = "ui_patch.move_columns_last.{$colKey}";

                    continue;
                }

                $filteredLast[] = $colKey;
            }

            $moveLast = $filteredLast !== [] ? $filteredLast : null;
        }

        // Pinning conflict resolution: pin_left beats pin_right; pin_left/pin_right beat unpin_columns.
        if ($pinLeft !== null && $pinRight !== null) {
            $leftSet = array_flip($pinLeft);
            $filteredRight = [];

            foreach ($pinRight as $colKey) {
                if (isset($leftSet[$colKey])) {
                    $droppedFields[] = "ui_patch.pin_right.{$colKey}";

                    continue;
                }

                $filteredRight[] = $colKey;
            }

            $pinRight = $filteredRight !== [] ? $filteredRight : null;
        }

        if ($unpinColumns !== null && ($pinLeft !== null || $pinRight !== null)) {
            $pinnedSet = array_flip(array_merge($pinLeft ?? [], $pinRight ?? []));
            $filteredUnpin = [];

            foreach ($unpinColumns as $colKey) {
                if (isset($pinnedSet[$colKey])) {
                    $droppedFields[] = "ui_patch.unpin_columns.{$colKey}";

                    continue;
                }

                $filteredUnpin[] = $colKey;
            }

            $unpinColumns = $filteredUnpin !== [] ? $filteredUnpin : null;
        }

        $uiPatch = [];

        if ($columnSet !== null) {
            $uiPatch['column_set'] = $columnSet;
        }
        if ($visibleColumnsPatch !== null) {
            $uiPatch['visible_columns'] = $visibleColumnsPatch;
        }
        if ($showColumns !== null) {
            $uiPatch['show_columns'] = $showColumns;
        }
        if ($hideColumns !== null) {
            $uiPatch['hide_columns'] = $hideColumns;
        }
        if ($resetLayout) {
            $uiPatch['reset_layout'] = true;
        }
        if ($columnOrder !== null) {
            $uiPatch['column_order'] = $columnOrder;
        }
        if ($moveFirst !== null) {
            $uiPatch['move_columns_first'] = $moveFirst;
        }
        if ($moveLast !== null) {
            $uiPatch['move_columns_last'] = $moveLast;
        }
        if ($pinLeft !== null) {
            $uiPatch['pin_left'] = $pinLeft;
        }
        if ($pinRight !== null) {
            $uiPatch['pin_right'] = $pinRight;
        }
        if ($unpinColumns !== null) {
            $uiPatch['unpin_columns'] = $unpinColumns;
        }
        if ($density !== null) {
            $uiPatch['density'] = $density;
        }
        if ($wrap !== null) {
            $uiPatch['wrap'] = $wrap;
        }
        if ($columnWrap !== null) {
            $uiPatch['column_wrap'] = $columnWrap;
        }
        if ($columnWidths !== null) {
            $uiPatch['column_widths'] = $columnWidths;
        }

        $hasPrefsBackedField = $resetLayout
            || $columnOrder !== null
            || $moveFirst !== null
            || $moveLast !== null
            || $pinLeft !== null
            || $pinRight !== null
            || $unpinColumns !== null
            || $density !== null;

        if ($hasPrefsBackedField && $anyLayoutCapability) {
            $this->verifyReconciledPreferences(
                table: $table,
                config: $config,
                visibleColumns: $tableVisibleColumns,
                visibleByKey: $visibleByKey,
                layoutCapabilities: $layoutCapabilities,
                columnSetsByKey: $columnSetsByKey,
                uiPatch: $uiPatch,
                currentUiState: $currentUiState,
            );
        }

        return $uiPatch;
    }

    /**
     * @param  array<string, true>  $allowedKeys
     * @param  list<string>  $droppedFields
     * @return list<string>|null
     */
    private function sanitizeUiColumnList(
        string $field,
        mixed $rawValue,
        array $allowedKeys,
        int $maxCount,
        array &$droppedFields,
        bool $dropEmptyArray = false,
        bool $requireList = true,
    ): ?array {
        if ($rawValue === null) {
            return null;
        }

        if (! is_array($rawValue) || ($requireList && (! array_is_list($rawValue) || self::hasPrototypePollutionKeys($rawValue)))) {
            $droppedFields[] = "ui_patch.{$field}";

            return null;
        }

        if ($rawValue === []) {
            if ($dropEmptyArray) {
                $droppedFields[] = "ui_patch.{$field}";
            }

            return null;
        }

        $valid = [];
        $seen = [];

        foreach ($rawValue as $itemKey => $item) {
            if (self::isPrototypePollutionKey($itemKey)) {
                $droppedFields[] = "ui_patch.{$field}.{$itemKey}";

                continue;
            }

            if (is_array($item) && self::hasPrototypePollutionKeys($item)) {
                $droppedFields[] = "ui_patch.{$field}";

                continue;
            }

            if (! is_string($item) || $item === '' || self::isPrototypePollutionKey($item) || ! isset($allowedKeys[$item])) {
                $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                $droppedFields[] = "ui_patch.{$field}{$suffix}";

                continue;
            }

            if (isset($seen[$item])) {
                continue;
            }

            if ($maxCount > 0 && count($valid) >= $maxCount) {
                $droppedFields[] = "ui_patch.{$field}.{$item}";

                continue;
            }

            $seen[$item] = true;
            $valid[] = $item;
        }

        return $valid !== [] ? $valid : null;
    }

    /**
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, mixed>  $currentUiState
     * @param  array<string, true>  $toggleableColumnsByKey
     * @param  array<string, list<string>>  $columnSetsByKey
     */
    private function simulateVisibleColumnCount(
        AiTableSchema $schema,
        array $uiPatch,
        array $currentUiState,
        array $toggleableColumnsByKey,
        array $columnSetsByKey,
    ): int {
        $rawVis = is_array($currentUiState['column_visibility'] ?? null)
            ? $currentUiState['column_visibility']
            : [];

        $simulated = [];
        $lockedVisible = [];

        foreach ($schema->columns as $col) {
            $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';

            if ($colKey === '') {
                continue;
            }

            $isToggleable = (bool) ($col['toggleable'] ?? isset($toggleableColumnsByKey[$colKey]));
            $hiddenByDefault = (bool) ($col['hidden_by_default'] ?? false);

            if (! $isToggleable && ! $hiddenByDefault) {
                $lockedVisible[$colKey] = true;
                $simulated[$colKey] = true;
            } else {
                $simulated[$colKey] = array_key_exists($colKey, $rawVis)
                    ? (bool) $rawVis[$colKey]
                    : ! $hiddenByDefault;
            }
        }

        if (isset($uiPatch['column_set']) && is_string($uiPatch['column_set'])) {
            $targetSet = array_flip($columnSetsByKey[$uiPatch['column_set']] ?? []);

            foreach (array_keys($simulated) as $colKey) {
                $simulated[$colKey] = isset($targetSet[$colKey]);
            }
        } elseif (isset($uiPatch['visible_columns']) && is_array($uiPatch['visible_columns'])) {
            $visibleSet = array_flip($uiPatch['visible_columns']);

            foreach (array_keys($simulated) as $colKey) {
                $simulated[$colKey] = isset($visibleSet[$colKey]);
            }
        }

        foreach (is_array($uiPatch['show_columns'] ?? null) ? $uiPatch['show_columns'] : [] as $colKey) {
            if (is_string($colKey)) {
                $simulated[$colKey] = true;
            }
        }

        foreach (is_array($uiPatch['hide_columns'] ?? null) ? $uiPatch['hide_columns'] : [] as $colKey) {
            if (is_string($colKey)) {
                $simulated[$colKey] = false;
            }
        }

        foreach (array_keys($lockedVisible) as $colKey) {
            $simulated[$colKey] = true;
        }

        $visibleCount = 0;

        foreach ($simulated as $isVisible) {
            if ($isVisible) {
                $visibleCount++;
            }
        }

        return $visibleCount;
    }

    /**
     * Authoritative ColumnPreferences::reconcile() verification ensuring 0 lost columns, preserved locked positions, and valid pins.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  array<string, Column<mixed>>  $visibleByKey
     * @param  array{ordering: bool, pinning: bool, density: bool, wrap: bool, resize?: bool}  $layoutCapabilities
     * @param  array<string, list<string>>  $columnSetsByKey
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, mixed>  $currentUiState
     */
    private function verifyReconciledPreferences(
        AbstractTable $table,
        TableConfig $config,
        array $visibleColumns,
        array $visibleByKey,
        array $layoutCapabilities,
        array $columnSetsByKey,
        array &$uiPatch,
        array $currentUiState,
    ): void {
        $prefsInput = [
            'density' => $currentUiState['density'] ?? null,
            'columns' => [
                'order' => is_array($currentUiState['column_order'] ?? null) ? $currentUiState['column_order'] : [],
                'pinned' => is_array($currentUiState['column_pinning'] ?? null)
                    ? $currentUiState['column_pinning']
                    : ['left' => [], 'right' => []],
            ],
        ];

        $basePrefs = ColumnPreferences::fromArray($prefsInput, $table->schemaVersion())
            ->reconcile($visibleColumns, $table, $config);

        if (($uiPatch['reset_layout'] ?? false) === true) {
            $defaults = ColumnPreferences::defaults($visibleColumns, $config, $table->schemaVersion());
            $order = $layoutCapabilities['ordering'] ? $defaults->order : $basePrefs->order;
            $pinned = $layoutCapabilities['pinning'] ? $defaults->pinned : $basePrefs->pinned;
            $density = $layoutCapabilities['density'] ? $defaults->density : $basePrefs->density;
        } else {
            $order = $basePrefs->order;
            $pinned = $basePrefs->pinned;
            $density = $basePrefs->density;
        }

        if (isset($uiPatch['column_set']) && is_string($uiPatch['column_set']) && isset($columnSetsByKey[$uiPatch['column_set']])) {
            $order = $this->mergeColumnOrder($columnSetsByKey[$uiPatch['column_set']], $order);
        }

        $lockedAt = [];
        $unlockedBaseOrder = [];

        foreach ($order as $idx => $colKey) {
            if (isset($visibleByKey[$colKey]) && ($visibleByKey[$colKey]->getMeta()['locked'] ?? false) === true) {
                $lockedAt[$idx] = $colKey;
            } else {
                $unlockedBaseOrder[] = $colKey;
            }
        }

        if (isset($uiPatch['column_order']) && is_array($uiPatch['column_order'])) {
            $reorderedUnlocked = $this->mergeColumnOrder($uiPatch['column_order'], $unlockedBaseOrder);
            $order = $this->reinsertLockedColumns($reorderedUnlocked, $lockedAt, count($order));
        } elseif (isset($uiPatch['move_columns_first']) || isset($uiPatch['move_columns_last'])) {
            /** @var list<string> $first */
            $first = is_array($uiPatch['move_columns_first'] ?? null) ? $uiPatch['move_columns_first'] : [];
            /** @var list<string> $last */
            $last = is_array($uiPatch['move_columns_last'] ?? null) ? $uiPatch['move_columns_last'] : [];
            $firstSet = array_flip($first);
            $lastSet = array_flip($last);
            $middle = array_values(array_filter(
                $unlockedBaseOrder,
                static fn (string $k): bool => ! isset($firstSet[$k]) && ! isset($lastSet[$k]),
            ));
            $reorderedUnlocked = array_values([...$first, ...$middle, ...$last]);
            $order = $this->reinsertLockedColumns($reorderedUnlocked, $lockedAt, count($order));
        }

        $removePinSet = array_flip(array_merge(
            is_array($uiPatch['unpin_columns'] ?? null) ? $uiPatch['unpin_columns'] : [],
            is_array($uiPatch['pin_left'] ?? null) ? $uiPatch['pin_left'] : [],
            is_array($uiPatch['pin_right'] ?? null) ? $uiPatch['pin_right'] : [],
        ));

        $left = array_values(array_filter(
            $pinned['left'],
            static fn (string $k): bool => ! isset($removePinSet[$k]),
        ));
        $right = array_values(array_filter(
            $pinned['right'],
            static fn (string $k): bool => ! isset($removePinSet[$k]),
        ));

        foreach (is_array($uiPatch['pin_left'] ?? null) ? $uiPatch['pin_left'] : [] as $colKey) {
            if (! in_array($colKey, $left, true)) {
                $left[] = $colKey;
            }
        }

        foreach (is_array($uiPatch['pin_right'] ?? null) ? $uiPatch['pin_right'] : [] as $colKey) {
            if (! in_array($colKey, $left, true) && ! in_array($colKey, $right, true)) {
                $right[] = $colKey;
            }
        }

        if (is_string($uiPatch['density'] ?? null)) {
            $density = $uiPatch['density'];
        }

        $candidate = new ColumnPreferences(
            schemaVersion: $table->schemaVersion(),
            density: $density,
            perPage: $basePrefs->perPage,
            visible: $basePrefs->visible,
            order: $order,
            pinned: ['left' => $left, 'right' => $right],
            widths: $basePrefs->widths,
        );

        $reconciled = $candidate->reconcile($visibleColumns, $table, $config);

        $visibleCount = count($visibleColumns);
        if (count($reconciled->order) !== $visibleCount || count(array_unique($reconciled->order)) !== $visibleCount) {
            unset($uiPatch['column_order'], $uiPatch['move_columns_first'], $uiPatch['move_columns_last']);
        }

        $leftSet = array_flip($reconciled->pinned['left']);
        foreach ($reconciled->pinned['left'] as $colKey) {
            if (! isset($visibleByKey[$colKey]) || ! $visibleByKey[$colKey]->isPinnable()) {
                unset($uiPatch['pin_left']);

                break;
            }
        }

        foreach ($reconciled->pinned['right'] as $colKey) {
            if (! isset($visibleByKey[$colKey]) || ! $visibleByKey[$colKey]->isPinnable() || isset($leftSet[$colKey])) {
                unset($uiPatch['pin_right']);

                break;
            }
        }
    }

    /**
     * @param  list<string>  $preferredOrder
     * @param  list<string>  $baseKeys
     * @return list<string>
     */
    private function mergeColumnOrder(array $preferredOrder, array $baseKeys): array
    {
        $allowedSet = array_flip($baseKeys);
        $ordered = [];
        $seen = [];

        foreach ($preferredOrder as $colKey) {
            if (isset($allowedSet[$colKey]) && ! isset($seen[$colKey])) {
                $seen[$colKey] = true;
                $ordered[] = $colKey;
            }
        }

        foreach ($baseKeys as $colKey) {
            if (! isset($seen[$colKey])) {
                $seen[$colKey] = true;
                $ordered[] = $colKey;
            }
        }

        return $ordered;
    }

    /**
     * @param  list<string>  $unlockedOrder
     * @param  array<int, string>  $lockedAt
     * @return list<string>
     */
    private function reinsertLockedColumns(array $unlockedOrder, array $lockedAt, int $totalCount): array
    {
        if ($lockedAt === []) {
            return $unlockedOrder;
        }

        $result = [];
        $unlockedIdx = 0;
        $unlockedCount = count($unlockedOrder);

        for ($i = 0; $i < $totalCount; $i++) {
            if (isset($lockedAt[$i])) {
                $result[] = $lockedAt[$i];
            } elseif ($unlockedIdx < $unlockedCount) {
                $result[] = $unlockedOrder[$unlockedIdx++];
            }
        }

        while ($unlockedIdx < $unlockedCount) {
            $result[] = $unlockedOrder[$unlockedIdx++];
        }

        return $result;
    }

    /**
     * Build deterministic preview chips for sanitized ui_patch fields.
     *
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $columnSetLabels
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    private function buildUiAppliedChips(
        array $uiPatch,
        array $colLabels,
        array $columnSetLabels = [],
    ): array {
        $chips = [];

        if (isset($uiPatch['column_set']) && is_string($uiPatch['column_set'])) {
            $setKey = $uiPatch['column_set'];
            $chips[] = [
                'type' => 'column_set',
                'key' => $setKey,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_column_set'), 120),
                'value_label' => $this->sanitizeText($columnSetLabels[$setKey] ?? Str::headline($setKey), 200),
            ];
        }

        if (isset($uiPatch['visible_columns']) && is_array($uiPatch['visible_columns']) && $uiPatch['visible_columns'] !== []) {
            $chips[] = [
                'type' => 'visible_columns',
                'key' => 'visible_columns',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_visible_columns'), 120),
                'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['visible_columns'], $colLabels), 200),
            ];
        }

        foreach (is_array($uiPatch['show_columns'] ?? null) ? $uiPatch['show_columns'] : [] as $colKey) {
            if (! is_string($colKey)) {
                continue;
            }

            $chips[] = [
                'type' => 'show_column',
                'key' => $colKey,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_show'), 120),
                'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline($colKey), 200),
            ];
        }

        foreach (is_array($uiPatch['hide_columns'] ?? null) ? $uiPatch['hide_columns'] : [] as $colKey) {
            if (! is_string($colKey)) {
                continue;
            }

            $chips[] = [
                'type' => 'hide_column',
                'key' => $colKey,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_hide'), 120),
                'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline($colKey), 200),
            ];
        }

        if (($uiPatch['reset_layout'] ?? false) === true) {
            $chips[] = [
                'type' => 'reset_layout',
                'key' => 'reset_layout',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_layout'), 120),
                'value_label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_reset_layout_value'), 200),
            ];
        }

        if (isset($uiPatch['column_order']) && is_array($uiPatch['column_order'])) {
            $chips[] = [
                'type' => 'column_order',
                'key' => 'column_order',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_order'), 120),
                'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['column_order'], $colLabels), 200),
            ];
        } elseif (isset($uiPatch['move_columns_first']) || isset($uiPatch['move_columns_last'])) {
            if (isset($uiPatch['move_columns_first']) && is_array($uiPatch['move_columns_first'])) {
                $chips[] = [
                    'type' => 'move_columns_first',
                    'key' => 'move_columns_first',
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_move_first'), 120),
                    'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['move_columns_first'], $colLabels), 200),
                ];
            }

            if (isset($uiPatch['move_columns_last']) && is_array($uiPatch['move_columns_last'])) {
                $chips[] = [
                    'type' => 'move_columns_last',
                    'key' => 'move_columns_last',
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_move_last'), 120),
                    'value_label' => $this->sanitizeText($this->formatColumnListChipValue($uiPatch['move_columns_last'], $colLabels), 200),
                ];
            }
        }

        if (isset($uiPatch['pin_left']) && is_array($uiPatch['pin_left'])) {
            foreach ($uiPatch['pin_left'] as $colKey) {
                $chips[] = [
                    'type' => 'pin_left',
                    'key' => (string) $colKey,
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_pin_left'), 120),
                    'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline((string) $colKey), 200),
                ];
            }
        }

        if (isset($uiPatch['pin_right']) && is_array($uiPatch['pin_right'])) {
            foreach ($uiPatch['pin_right'] as $colKey) {
                $chips[] = [
                    'type' => 'pin_right',
                    'key' => (string) $colKey,
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_pin_right'), 120),
                    'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline((string) $colKey), 200),
                ];
            }
        }

        if (isset($uiPatch['unpin_columns']) && is_array($uiPatch['unpin_columns'])) {
            foreach ($uiPatch['unpin_columns'] as $colKey) {
                $chips[] = [
                    'type' => 'unpin_column',
                    'key' => (string) $colKey,
                    'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_unpin'), 120),
                    'value_label' => $this->sanitizeText($colLabels[$colKey] ?? Str::headline((string) $colKey), 200),
                ];
            }
        }

        if (isset($uiPatch['density']) && is_string($uiPatch['density'])) {
            $densityValue = $uiPatch['density'];
            $chips[] = [
                'type' => 'density',
                'key' => $densityValue,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_density'), 120),
                'value_label' => $this->sanitizeText((string) trans("tabula::tabula.columns.densities.{$densityValue}"), 200),
            ];
        }

        if (isset($uiPatch['wrap']) && is_string($uiPatch['wrap'])) {
            $wrapValue = $uiPatch['wrap'];
            $chips[] = [
                'type' => 'wrap',
                'key' => $wrapValue,
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_wrap'), 120),
                'value_label' => $this->sanitizeText((string) trans("tabula::tabula.ai.wrap_modes.{$wrapValue}"), 200),
            ];
        }

        if (isset($uiPatch['column_wrap']) && is_array($uiPatch['column_wrap'])) {
            foreach ($uiPatch['column_wrap'] as $colKey => $modeValue) {
                $strKey = (string) $colKey;
                $strMode = (string) $modeValue;
                $chips[] = [
                    'type' => 'column_wrap',
                    'key' => $strKey,
                    'label' => $this->sanitizeText((string) trans("tabula::tabula.ai.wrap_modes.{$strMode}"), 120),
                    'value_label' => $this->sanitizeText($colLabels[$strKey] ?? Str::headline($strKey), 200),
                ];
            }
        }

        if (isset($uiPatch['column_widths']) && is_array($uiPatch['column_widths']) && $uiPatch['column_widths'] !== []) {
            $count = count($uiPatch['column_widths']);
            $chips[] = [
                'type' => 'columns_widths',
                'key' => 'columns.widths',
                'label' => $this->sanitizeText((string) trans('tabula::tabula.ai.chip_column_widths'), 120),
                'value_label' => $count === 1 ? '1 column resized' : "{$count} columns resized",
            ];
        }

        return $chips;
    }

    /**
     * @param  array<mixed>  $columnKeys
     * @param  array<string, string>  $colLabels
     */
    private function formatColumnListChipValue(array $columnKeys, array $colLabels): string
    {
        $labels = [];

        foreach ($columnKeys as $colKey) {
            $strKey = (string) $colKey;
            $labels[] = $this->sanitizeText($colLabels[$strKey] ?? Str::headline($strKey), 80);
        }

        if (count($labels) <= 4) {
            return implode(', ', $labels);
        }

        $head = array_slice($labels, 0, 4);
        $remaining = count($labels) - 4;

        return implode(', ', $head)." +{$remaining}";
    }

    /**
     * @param  array<string, mixed>  $schema
     *
     * @internal
     */
    public static function formatFilterChipValue(array $schema, mixed $value, string $chipLocale = 'en'): string
    {
        if ($value === null || $value === '' || $value === []) {
            return self::translateChip('ai.chip_cleared', [], $chipLocale, 'Cleared');
        }

        $type = (string) ($schema['type'] ?? '');

        if ($type === 'boolean') {
            return (bool) $value
                ? self::translateChip('filters.yes', [], $chipLocale, 'Yes')
                : self::translateChip('filters.no', [], $chipLocale, 'No');
        }

        if (in_array($type, ['select', 'multi_select', 'trashed'], true)) {
            $optionMap = [];

            foreach (is_array($schema['options'] ?? null) ? $schema['options'] : [] as $opt) {
                if (is_array($opt) && isset($opt['value'])) {
                    $optionMap[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
                }
            }

            if (is_array($value)) {
                $labels = array_map(
                    static fn (mixed $v): string => $optionMap[(string) $v] ?? (string) $v,
                    $value,
                );

                return implode(', ', $labels);
            }

            $scalar = (string) $value;

            return $optionMap[$scalar] ?? $scalar;
        }

        if ($type === 'number_range' && is_array($value)) {
            $min = $value['min'] ?? null;
            $max = $value['max'] ?? null;

            if ($min !== null && $max !== null) {
                return "{$min} – {$max}";
            }

            if ($min !== null) {
                return ">= {$min}";
            }

            if ($max !== null) {
                return "<= {$max}";
            }
        }

        if ($type === 'date_range' && is_array($value)) {
            if (is_string($value['preset'] ?? null) && $value['preset'] !== '') {
                $preset = $value['preset'];

                return self::translateChip("filters.presets.{$preset}", [], $chipLocale, Str::headline($preset));
            }

            $from = is_string($value['from'] ?? null) ? $value['from'] : '...';
            $to = is_string($value['to'] ?? null) ? $value['to'] : '...';

            return "{$from} – {$to}";
        }

        if ($type === 'has_relation' && is_array($value)) {
            return sprintf('%s %s', (string) ($value['op'] ?? ''), (string) ($value['count'] ?? ''));
        }

        if ($type === 'query_builder' && is_array($value)) {
            $count = self::countQueryBuilderLeaves($value);

            return $count === 1
                ? self::translateChip('ai.chip_rule_singular', [], $chipLocale, '1 rule')
                : self::translateChip('ai.chip_rule_plural', ['count' => $count], $chipLocale, "{$count} rules");
        }

        if (is_scalar($value)) {
            return mb_substr((string) $value, 0, 80);
        }

        $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return is_string($encoded) ? mb_substr($encoded, 0, 80) : '';
    }

    /**
     * @param  array<string, scalar>  $replace
     */
    private static function translateChip(string $key, array $replace, string $locale, string $fallback): string
    {
        $container = Container::getInstance();

        if ($container->bound('translator')) {
            $fullKey = "tabula::tabula.{$key}";
            $translated = $container->make('translator')->get($fullKey, $replace, $locale);

            if (is_string($translated) && $translated !== '' && $translated !== $fullKey) {
                return $translated;
            }
        }

        $result = $fallback;

        foreach ($replace as $name => $value) {
            $result = str_replace(":{$name}", (string) $value, $result);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private static function countQueryBuilderLeaves(array $node): int
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return 0;
        }

        $count = 0;

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child)) {
                $count += self::countQueryBuilderLeaves($child);
            } else {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $allowedFieldKeys
     */
    private static function queryBuilderNodeHasDisallowedField(array $node, array $allowedFieldKeys): bool
    {
        return AiStatePatchHelper::queryBuilderNodeHasDisallowedField($node, $allowedFieldKeys);
    }

    /**
     * Reconstruct an untrusted non-null filter value strictly according to its schema type and allowed shape.
     *
     * @param  array<string, mixed>  $filterSchema
     * @param  array<string, array<string, mixed>>  $qbFields
     * @param  Filter<Model>|null  $filterObject
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeFilterValueForSchema(
        mixed $value,
        array $filterSchema,
        array $qbFields,
        ?Filter $filterObject,
        Request $request,
    ): array {
        $type = is_string($filterSchema['type'] ?? null) ? $filterSchema['type'] : 'callback';
        $isMultipleSelect = $type === 'multi_select'
            || (($type === 'select' || $type === 'async_select') && (bool) ($filterSchema['multiple'] ?? false));

        if ($isMultipleSelect) {
            return $this->sanitizeMultiSelectFilterValue($value);
        }

        if ($type === 'select' || $type === 'trashed' || $type === 'async_select') {
            return $this->sanitizeSingleSelectFilterValue($value);
        }

        if ($type === 'boolean') {
            return $this->sanitizeBooleanFilterValue($value);
        }

        if ($type === 'number_range') {
            return $this->sanitizeNumberRangeFilterValue($value);
        }

        if ($type === 'date_range') {
            return $this->sanitizeDateRangeFilterValue($value);
        }

        if ($type === 'has_relation') {
            return $this->sanitizeHasRelationFilterValue($value, (bool) ($filterSchema['allow_count'] ?? true));
        }

        if ($type === 'query_builder') {
            return $this->sanitizeQueryBuilderFilterValue($value, $filterSchema, $qbFields);
        }

        return $this->sanitizeCallbackFilterValue($value, $filterObject, $request);
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeSingleSelectFilterValue(mixed $value): array
    {
        if (! is_string($value) && ! is_int($value) && ! (is_float($value) && is_finite($value))) {
            return [false, null];
        }

        $clean = $this->stripControlBytes((string) $value);

        return $clean !== '' ? [true, $clean] : [false, null];
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeMultiSelectFilterValue(mixed $value): array
    {
        if (! is_array($value)) {
            return [false, null];
        }

        $items = [];

        foreach ($value as $key => $item) {
            if (! is_int($key)) {
                continue;
            }

            if (! is_string($item) && ! is_int($item) && ! (is_float($item) && is_finite($item))) {
                return [false, null];
            }

            $clean = $this->stripControlBytes((string) $item);

            if ($clean !== '') {
                $items[] = $clean;
            }
        }

        return $items !== [] ? [true, array_values($items)] : [false, null];
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeBooleanFilterValue(mixed $value): array
    {
        if (is_bool($value)) {
            return [true, $value];
        }

        if ($value === 1 || $value === 0) {
            return [true, $value === 1];
        }

        if (is_string($value)) {
            $lower = strtolower(trim($this->stripControlBytes($value)));

            if ($lower === 'true' || $lower === '1') {
                return [true, true];
            }

            if ($lower === 'false' || $lower === '0') {
                return [true, false];
            }
        }

        return [false, null];
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeNumberRangeFilterValue(mixed $value): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return [false, null];
        }

        $rebuilt = [];
        $hasActiveBound = false;

        foreach (['min', 'max'] as $boundKey) {
            if (! array_key_exists($boundKey, $value)) {
                continue;
            }

            $bound = $value[$boundKey];

            if ($bound === null || $bound === '') {
                $rebuilt[$boundKey] = null;

                continue;
            }

            if (is_int($bound) || (is_float($bound) && is_finite($bound))) {
                $rebuilt[$boundKey] = $bound;
                $hasActiveBound = true;

                continue;
            }

            if (is_string($bound)) {
                $clean = trim($this->stripControlBytes($bound));

                if ($clean === '') {
                    $rebuilt[$boundKey] = null;

                    continue;
                }

                if (! is_numeric($clean)) {
                    return [false, null];
                }

                $rebuilt[$boundKey] = $clean;
                $hasActiveBound = true;

                continue;
            }

            return [false, null];
        }

        return $hasActiveBound ? [true, $rebuilt] : [false, null];
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeDateRangeFilterValue(mixed $value): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return [false, null];
        }

        $rebuilt = [];
        $hasActiveField = false;

        foreach (['from', 'to', 'preset'] as $dateKey) {
            if (! array_key_exists($dateKey, $value)) {
                continue;
            }

            $entry = $value[$dateKey];

            if ($entry === null || $entry === '') {
                $rebuilt[$dateKey] = null;

                continue;
            }

            if (! is_string($entry)) {
                return [false, null];
            }

            $clean = trim($this->stripControlBytes($entry));

            if ($clean === '') {
                $rebuilt[$dateKey] = null;

                continue;
            }

            $rebuilt[$dateKey] = $clean;
            $hasActiveField = true;
        }

        return $hasActiveField ? [true, $rebuilt] : [false, null];
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeHasRelationFilterValue(mixed $value, bool $allowCount): array
    {
        if (is_string($value)) {
            $clean = trim($this->stripControlBytes($value));

            return in_array($clean, ['has', 'doesnt_have'], true) ? [true, $clean] : [false, null];
        }

        if (! $allowCount || ! is_array($value) || $value === [] || array_is_list($value)) {
            return [false, null];
        }

        $op = $value['op'] ?? null;
        $count = $value['count'] ?? null;

        if (! is_string($op)) {
            return [false, null];
        }

        $cleanOp = trim($this->stripControlBytes($op));

        if (! in_array($cleanOp, ['gte', 'lte', 'eq'], true)) {
            return [false, null];
        }

        if (is_int($count)) {
            $intCount = $count;
        } elseif (is_string($count)) {
            $cleanCount = trim($this->stripControlBytes($count));

            if (filter_var($cleanCount, FILTER_VALIDATE_INT) === false) {
                return [false, null];
            }

            $intCount = (int) $cleanCount;
        } else {
            return [false, null];
        }

        if ($intCount < 0) {
            return [false, null];
        }

        return [true, ['op' => $cleanOp, 'count' => $intCount]];
    }

    /**
     * @param  array<string, mixed>  $filterSchema
     * @param  array<string, array<string, mixed>>  $qbFields
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeQueryBuilderFilterValue(mixed $value, array $filterSchema, array $qbFields): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value) || $qbFields === []) {
            return [false, null];
        }

        $maxDepth = is_int($filterSchema['max_depth'] ?? null) ? max(1, $filterSchema['max_depth']) : 2;
        $maxRules = is_int($filterSchema['max_rules'] ?? null) ? max(1, $filterSchema['max_rules']) : 15;
        $ruleCount = 0;
        $leafCount = 0;

        $rebuilt = $this->sanitizeQueryBuilderNode($value, $qbFields, 1, $maxDepth, $maxRules, $ruleCount, $leafCount);

        if ($rebuilt === null || $leafCount < 1) {
            return [false, null];
        }

        return [true, $rebuilt];
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, array<string, mixed>>  $qbFields
     * @return array<string, mixed>|null
     */
    private function sanitizeQueryBuilderNode(
        array $node,
        array $qbFields,
        int $depth,
        int $maxDepth,
        int $maxRules,
        int &$ruleCount,
        int &$leafCount,
    ): ?array {
        if ($depth > $maxDepth || $node === [] || array_is_list($node)) {
            return null;
        }

        $combinator = $node['combinator'] ?? null;
        $rules = $node['rules'] ?? null;

        if (! is_string($combinator)) {
            return null;
        }

        $cleanCombinator = strtolower(trim($this->stripControlBytes($combinator)));

        if (! in_array($cleanCombinator, ['and', 'or'], true)) {
            return null;
        }

        if (! is_array($rules) || ($rules !== [] && ! array_is_list($rules))) {
            return null;
        }

        $rebuiltRules = [];

        foreach ($rules as $child) {
            if (! is_array($child) || $child === [] || array_is_list($child)) {
                return null;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                $nested = $this->sanitizeQueryBuilderNode($child, $qbFields, $depth + 1, $maxDepth, $maxRules, $ruleCount, $leafCount);

                if ($nested === null) {
                    return null;
                }

                $rebuiltRules[] = $nested;

                continue;
            }

            $ruleCount++;

            if ($ruleCount > $maxRules) {
                return null;
            }

            $leaf = $this->sanitizeQueryBuilderLeaf($child, $qbFields);

            if ($leaf === null) {
                return null;
            }

            $leafCount++;
            $rebuiltRules[] = $leaf;
        }

        return $rebuiltRules !== []
            ? [
                'combinator' => $cleanCombinator,
                'rules' => $rebuiltRules,
            ]
            : null;
    }

    /**
     * @param  array<mixed>  $leaf
     * @param  array<string, array<string, mixed>>  $qbFields
     * @return array<string, mixed>|null
     */
    private function sanitizeQueryBuilderLeaf(array $leaf, array $qbFields): ?array
    {
        $fieldKey = $leaf['field'] ?? null;
        $operator = $leaf['operator'] ?? null;

        if (! is_string($fieldKey) || ! isset($qbFields[$fieldKey]) || ! is_string($operator)) {
            return null;
        }

        $cleanOperator = trim($this->stripControlBytes($operator));
        $allowedOperators = is_array($qbFields[$fieldKey]['operators'] ?? null)
            ? $qbFields[$fieldKey]['operators']
            : [];

        if (! in_array($cleanOperator, $allowedOperators, true)) {
            return null;
        }

        if (in_array($cleanOperator, ['is_empty', 'is_not_empty', 'is_true', 'is_false'], true)) {
            return [
                'field' => $fieldKey,
                'operator' => $cleanOperator,
            ];
        }

        if (! array_key_exists('value', $leaf)) {
            return null;
        }

        $val = $leaf['value'];

        if ($cleanOperator === 'between') {
            $cleanVal = $this->sanitizeQueryBuilderBetweenValue($val);
        } elseif (in_array($cleanOperator, ['in', 'not_in'], true)) {
            $cleanVal = $this->sanitizeQueryBuilderListValue($val);
        } else {
            $cleanVal = $this->sanitizeQueryBuilderScalarValue($val);
        }

        if ($cleanVal === null) {
            return null;
        }

        return [
            'field' => $fieldKey,
            'operator' => $cleanOperator,
            'value' => $cleanVal,
        ];
    }

    /**
     * @return array<string|int, string|int|float>|null
     */
    private function sanitizeQueryBuilderBetweenValue(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        if (isset($value['min'], $value['max'])) {
            $min = $this->sanitizeQueryBuilderScalarValue($value['min'], trimWhitespace: true);
            $max = $this->sanitizeQueryBuilderScalarValue($value['max'], trimWhitespace: true);

            return ($min !== null && $max !== null) ? ['min' => $min, 'max' => $max] : null;
        }

        if (isset($value['from'], $value['to'])) {
            $from = $this->sanitizeQueryBuilderScalarValue($value['from'], trimWhitespace: true);
            $to = $this->sanitizeQueryBuilderScalarValue($value['to'], trimWhitespace: true);

            return ($from !== null && $to !== null) ? ['from' => $from, 'to' => $to] : null;
        }

        if (array_is_list($value) && count($value) === 2) {
            $a = $this->sanitizeQueryBuilderScalarValue($value[0], trimWhitespace: true);
            $b = $this->sanitizeQueryBuilderScalarValue($value[1], trimWhitespace: true);

            return ($a !== null && $b !== null) ? [$a, $b] : null;
        }

        return null;
    }

    /**
     * @return list<string|int|float>|null
     */
    private function sanitizeQueryBuilderListValue(mixed $value): ?array
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return null;
        }

        $items = [];

        foreach ($value as $item) {
            $clean = $this->sanitizeQueryBuilderScalarValue($item);

            if ($clean === null) {
                return null;
            }

            $items[] = $clean;
        }

        return $items;
    }

    private function sanitizeQueryBuilderScalarValue(mixed $value, bool $trimWhitespace = false): string|int|float|null
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }

        if (is_string($value)) {
            $clean = $this->stripControlBytes($value);

            if ($trimWhitespace) {
                $clean = trim($clean);
            }

            return $clean !== '' ? $clean : null;
        }

        return null;
    }

    /**
     * @param  Filter<Model>|null  $filterObject
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeCallbackFilterValue(
        mixed $value,
        ?Filter $filterObject,
        Request $request,
    ): array {
        $rules = $filterObject !== null ? $filterObject->validationRules($request) : ['' => ['nullable']];
        $declaredTopSubKeys = [];
        $listAllowedSubKeys = [];

        foreach (array_keys($rules) as $ruleKey) {
            if ($ruleKey === '' || $ruleKey === '*') {
                continue;
            }

            $parts = explode('.', $ruleKey, 2);
            $topKey = $parts[0];
            $declaredTopSubKeys[$topKey] = true;

            if (isset($parts[1]) && $parts[1] === '*') {
                $listAllowedSubKeys[$topKey] = true;
            }
        }

        if ($declaredTopSubKeys === []) {
            if (is_scalar($value)) {
                return $this->sanitizeScalarLeafValue($value);
            }

            if (is_array($value) && array_is_list($value)) {
                return $this->sanitizeScalarListValue($value);
            }

            return [false, null];
        }

        if (is_scalar($value)) {
            return array_key_exists('', $rules) ? $this->sanitizeScalarLeafValue($value) : [false, null];
        }

        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return [false, null];
        }

        $rebuilt = [];
        $hasNonEmpty = false;

        foreach ($value as $rawSubKey => $subVal) {
            $subKey = (string) $rawSubKey;

            if (! isset($declaredTopSubKeys[$subKey])) {
                continue;
            }

            if ($subVal === null || $subVal === '') {
                $rebuilt[$subKey] = null;

                continue;
            }

            if (is_scalar($subVal)) {
                [$ok, $cleanSub] = $this->sanitizeScalarLeafValue($subVal);

                if (! $ok) {
                    return [false, null];
                }

                $rebuilt[$subKey] = $cleanSub;
                $hasNonEmpty = true;

                continue;
            }

            $allowsArraySub = isset($listAllowedSubKeys[$subKey])
                || (is_array($rules[$subKey] ?? null) && in_array('array', $rules[$subKey], true));

            if ($allowsArraySub && is_array($subVal) && array_is_list($subVal)) {
                [$ok, $cleanList] = $this->sanitizeScalarListValue($subVal);

                if (! $ok) {
                    return [false, null];
                }

                $rebuilt[$subKey] = $cleanList;
                $hasNonEmpty = true;

                continue;
            }

            return [false, null];
        }

        return $hasNonEmpty ? [true, $rebuilt] : [false, null];
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeScalarLeafValue(mixed $value): array
    {
        if (is_float($value) && ! is_finite($value)) {
            return [false, null];
        }

        if (is_string($value)) {
            $clean = $this->stripControlBytes($value);

            return $clean !== '' ? [true, $clean] : [false, null];
        }

        return is_scalar($value) ? [true, $value] : [false, null];
    }

    /**
     * @param  list<mixed>  $value
     * @return array{0: bool, 1: mixed}
     */
    private function sanitizeScalarListValue(array $value): array
    {
        $items = [];

        foreach ($value as $item) {
            if (! is_scalar($item) || (is_float($item) && ! is_finite($item))) {
                return [false, null];
            }

            $clean = is_string($item) ? $this->stripControlBytes($item) : $item;

            if ($clean !== '') {
                $items[] = $clean;
            }
        }

        return $items !== [] ? [true, array_values($items)] : [false, null];
    }

    /**
     * @return array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     * }
     *
     * @internal
     */
    public static function buildFilterSchemaMaps(AiTableSchema $schema): array
    {
        $filtersByKey = [];
        $qbAllowedFields = [];

        foreach ($schema->filters as $filterSchema) {
            $fKey = is_string($filterSchema['key'] ?? null) ? $filterSchema['key'] : '';

            if ($fKey === '') {
                continue;
            }

            $filtersByKey[$fKey] = $filterSchema;

            if (($filterSchema['type'] ?? null) === 'query_builder' && is_array($filterSchema['fields'] ?? null)) {
                $allowed = [];

                foreach ($filterSchema['fields'] as $fieldSchema) {
                    if (is_array($fieldSchema) && is_string($fieldSchema['key'] ?? null)) {
                        $allowed[$fieldSchema['key']] = true;
                    }
                }

                $qbAllowedFields[$fKey] = $allowed;
            }
        }

        return [
            'filtersByKey' => $filtersByKey,
            'qbAllowedFields' => $qbAllowedFields,
        ];
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, array<string, true>>  $qbAllowedFields
     * @param  array<string, mixed>  $currentFilters
     * @param  list<string>  $droppedFields
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function sanitizeFilterPatch(
        array $value,
        array $filtersByKey,
        array $qbAllowedFields,
        array $currentFilters,
        string $mergeMode,
        array &$droppedFields,
        string $dropPrefix = 'filters',
    ): array {
        $sanitizedFilters = [];

        foreach ($value as $rawFilterKey => $filterValue) {
            $filterKey = (string) $rawFilterKey;

            if (self::isPrototypePollutionKey($filterKey) || (is_array($filterValue) && self::hasPrototypePollutionKeys($filterValue))) {
                $droppedFields[] = "{$dropPrefix}.{$filterKey}";

                continue;
            }

            if (! isset($filtersByKey[$filterKey])) {
                $droppedFields[] = "{$dropPrefix}.{$filterKey}";

                continue;
            }

            if (($filtersByKey[$filterKey]['type'] ?? null) === 'query_builder' && is_array($filterValue)) {
                if (self::queryBuilderNodeHasDisallowedField($filterValue, $qbAllowedFields[$filterKey] ?? [])) {
                    $droppedFields[] = "{$dropPrefix}.{$filterKey}";

                    continue;
                }
            }

            if ($filterValue === null || $filterValue === '' || $filterValue === []) {
                $existingVal = $currentFilters[$filterKey] ?? null;

                if ($mergeMode === 'merge' && $existingVal !== null && $existingVal !== '' && $existingVal !== []) {
                    $sanitizedFilters[$filterKey] = null;
                }

                continue;
            }

            $sanitizedFilters[$filterKey] = $filterValue;
        }

        return $sanitizedFilters;
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, int>  $sortableSet
     * @param  list<string>  $droppedFields
     * @return list<array{column: string, direction: 'asc'|'desc'}>
     *
     * @internal
     */
    public static function sanitizeSortClauses(
        array $value,
        array $sortableSet,
        int $maxSortColumns,
        array &$droppedFields,
        string $dropPrefix = 'sort',
    ): array {
        $validSorts = [];
        $seenCols = [];

        foreach ($value as $entry) {
            if (! is_array($entry)) {
                $droppedFields[] = $dropPrefix;

                continue;
            }

            $col = $entry['column'] ?? null;
            $dir = $entry['direction'] ?? 'asc';

            if (! is_string($col) || $col === '' || ! isset($sortableSet[$col])) {
                $suffix = is_scalar($col) && (string) $col !== '' ? '.'.(string) $col : '';
                $droppedFields[] = "{$dropPrefix}{$suffix}";

                continue;
            }

            if (! is_string($dir) || ! in_array(strtolower($dir), ['asc', 'desc'], true)) {
                $droppedFields[] = "{$dropPrefix}.{$col}";

                continue;
            }

            if (isset($seenCols[$col])) {
                continue;
            }

            if (count($validSorts) >= $maxSortColumns) {
                $droppedFields[] = "{$dropPrefix}.{$col}";

                continue;
            }

            $seenCols[$col] = true;
            $validSorts[] = [
                'column' => $col,
                'direction' => strtolower($dir) === 'desc' ? 'desc' : 'asc',
            ];
        }

        return $validSorts;
    }

    /**
     * @param  array<mixed>  $value
     * @param  array<string, string>  $presetLabels
     * @param  list<string>  $droppedFields
     * @return list<string>
     *
     * @internal
     */
    public static function sanitizeFilterPresets(
        array $value,
        array $presetLabels,
        array &$droppedFields,
        string $dropPrefix = 'filter_presets',
    ): array {
        $validPresets = [];

        foreach ($value as $presetKey) {
            if (! is_string($presetKey) || ! isset($presetLabels[$presetKey])) {
                $suffix = is_scalar($presetKey) && (string) $presetKey !== '' ? '.'.(string) $presetKey : '';
                $droppedFields[] = "{$dropPrefix}{$suffix}";

                continue;
            }

            $validPresets[] = $presetKey;
        }

        return array_values(array_unique($validPresets));
    }

    /**
     * @param  array<string, string>  $dimLabels
     * @param  array<string, string>  $metricLabels
     */
    private function formatChartChipLabel(
        AiChartProposal $proposal,
        array $dimLabels,
        array $metricLabels,
    ): string {
        $typeLabel = $proposal->pieStyle ? 'Pie' : ucfirst($proposal->chartType->value);
        $dimLabel = $dimLabels[$proposal->xColumn] ?? Str::headline($proposal->xColumn);
        $bucketSuffix = $proposal->dateBucket !== null
            ? ' ('.match ($proposal->dateBucket) {
                DateBucket::Day => 'Daily',
                DateBucket::Week => 'Weekly',
                DateBucket::Month => 'Monthly',
                DateBucket::Quarter => 'Quarterly',
                DateBucket::Year => 'Yearly',
            }.')'
            : '';

        if ($proposal->aggregate === Aggregate::Count && $proposal->metricColumn === null) {
            $metricPhrase = "Count by {$dimLabel}{$bucketSuffix}";
        } else {
            $aggLabel = ucfirst($proposal->aggregate->value);
            $metricLabel = $metricLabels[$proposal->metricColumn ?? ''] ?? Str::headline((string) $proposal->metricColumn);
            $metricPhrase = "{$aggLabel} of {$metricLabel} by {$dimLabel}{$bucketSuffix}";
        }

        if ($proposal->seriesColumn !== null) {
            $seriesLabel = $dimLabels[$proposal->seriesColumn] ?? Str::headline($proposal->seriesColumn);
            $metricPhrase .= " · {$seriesLabel}";
        }

        return "{$typeLabel} — {$metricPhrase}";
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string>
     *
     * @internal
     */
    public static function mapLabels(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            if (is_string($item['key'] ?? null)) {
                $map[$item['key']] = is_string($item['label'] ?? null) ? $item['label'] : $item['key'];
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $currentState
     */
    private function resolveAnchorTimestamp(
        ?CarbonImmutable $anchorNow,
        array $currentState,
        string $timezone,
    ): CarbonImmutable {
        if ($anchorNow !== null) {
            return $anchorNow;
        }

        if (is_string($currentState['now'] ?? null) && trim($currentState['now']) !== '') {
            try {
                return CarbonImmutable::parse(trim($currentState['now']), $timezone);
            } catch (Throwable) {
                // Fall back to live UTC clock below.
            }
        }

        return CarbonImmutable::now('UTC');
    }

    /**
     * Execute Steps 2 & 3 of the FEAT-22 pipeline: resolve natural expressions via DateWindowResolver,
     * validate raw date_start/date_end/date_period bounds, and clear stale dates on mode switch.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $currentState
     * @param  array<string, string>  $modeLabels
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function resolveAndValidateDateWindow(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        Request $request,
        array &$patch,
        array &$baseState,
        array $currentState,
        string $mergeMode,
        ?TableViewMode $effectiveModeObject,
        string $effectiveModeKey,
        array $modeLabels,
        bool $modeIsSwitching,
        bool $hasRawDateWindowExpression,
        ?string $rawDateWindowExpression,
        CarbonImmutable $resolvedAnchor,
        array &$droppedFields,
        array &$ambiguities,
    ): bool {
        $isDatePaginated = $effectiveModeObject !== null && $effectiveModeObject->isDatePaginated();

        if ($hasRawDateWindowExpression && $rawDateWindowExpression !== null) {
            if (! $isDatePaginated) {
                $droppedFields[] = 'date_window';
                $ambiguities[] = 'The active view mode does not support date-window navigation.';
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);

                return $this->clearInheritedDatesOnNonDateMode($patch, $baseState, $currentState, $modeIsSwitching, $isDatePaginated);
            }

            $resolved = DateWindowResolver::resolveNaturalExpression(
                expression: $rawDateWindowExpression,
                timezone: $schema->timezone,
                anchorNow: $resolvedAnchor,
                viewMode: $effectiveModeObject,
            );

            if ($resolved === null) {
                $droppedFields[] = 'date_window_expression';
                $ambiguities[] = $this->sanitizeText(
                    "Could not resolve date window \"{$rawDateWindowExpression}\" within the supported 366-day calendar range (1970–2100).",
                    240,
                );
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);

                return false;
            }

            $patch['date_start'] = $resolved['start'];
            $patch['date_end'] = $resolved['end'];
            $patch['date_period'] = $resolved['period'];

            if ($resolved['clamped_period']) {
                $modeLabel = $modeLabels[$effectiveModeKey] ?? Str::headline($effectiveModeKey);
                $supportedLabels = array_map('ucfirst', $effectiveModeObject->supportedDatePeriods());
                $supportedText = count($supportedLabels) > 1
                    ? implode(', ', array_slice($supportedLabels, 0, -1)).', and '.end($supportedLabels)
                    : ($supportedLabels[0] ?? 'Month');
                $periodDisplay = ucfirst($resolved['period']);
                $ambiguities[] = $this->sanitizeText(
                    "{$modeLabel} view supports {$supportedText} granularities; displaying {$resolved['label']} ({$resolved['start']} – {$resolved['end']}) in {$periodDisplay} view.",
                    240,
                );
            }

            return false;
        }

        $hasAnyRawDateKey = array_key_exists('date_start', $patch)
            || array_key_exists('date_end', $patch)
            || array_key_exists('date_period', $patch);

        if ($hasAnyRawDateKey) {
            $nonNullKeys = [];

            foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
                if (isset($patch[$dateKey]) && $patch[$dateKey] !== '') {
                    $nonNullKeys[] = $dateKey;
                }
            }

            if ($nonNullKeys === []) {
                return false;
            }

            if (! $isDatePaginated) {
                foreach ($nonNullKeys as $dateKey) {
                    $droppedFields[] = $dateKey;
                    unset($patch[$dateKey]);
                }

                $ambiguities[] = 'The active view mode does not support date-window navigation.';

                return $this->clearInheritedDatesOnNonDateMode($patch, $baseState, $currentState, $modeIsSwitching, $isDatePaginated);
            }

            $startDt = isset($patch['date_start'])
                ? DateWindowResolver::parseStrictIsoDate((string) $patch['date_start'], $schema->timezone)
                : null;
            $endDt = isset($patch['date_end'])
                ? DateWindowResolver::parseStrictIsoDate((string) $patch['date_end'], $schema->timezone)
                : null;

            $invalidStart = isset($patch['date_start']) && $startDt === null;
            $invalidEnd = isset($patch['date_end']) && $endDt === null;

            if ($invalidStart || $invalidEnd) {
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                $droppedFields[] = 'date_window';
                $ambiguities[] = 'Date window bounds must be valid YYYY-MM-DD dates between 1970 and 2100.';

                return false;
            }

            if ($startDt !== null && $endDt !== null) {
                if ($endDt->lt($startDt)) {
                    unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                    $droppedFields[] = 'date_window';
                    $ambiguities[] = 'Date window end date cannot precede start date.';

                    return false;
                }

                $days = DateWindowResolver::countInclusiveCalendarDays($startDt, $endDt);

                if ($days < 1 || $days > DateWindowResolver::MAX_NATURAL_WINDOW_DAYS) {
                    unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                    $droppedFields[] = 'date_window';
                    $ambiguities[] = 'Date window span must not exceed '.DateWindowResolver::MAX_NATURAL_WINDOW_DAYS.' days.';

                    return false;
                }
            }

            $supportedPeriods = $effectiveModeObject->supportedDatePeriods();

            if (isset($patch['date_period']) && $supportedPeriods !== [] && ! in_array($patch['date_period'], $supportedPeriods, true)) {
                /** @var 'day'|'week'|'month'|'quarter' $origPeriod */
                $origPeriod = $patch['date_period'];
                $clamped = DateWindowResolver::clampPeriodToAllowed($origPeriod, $supportedPeriods);
                $patch['date_period'] = $clamped;
                $modeLabel = $modeLabels[$effectiveModeKey] ?? Str::headline($effectiveModeKey);
                $ambiguities[] = $this->sanitizeText(
                    "{$modeLabel} view does not support ".ucfirst($origPeriod).' granularity; using '.ucfirst($clamped).' view.',
                    240,
                );
            }

            $seedStart = isset($patch['date_start'])
                ? (string) $patch['date_start']
                : ($mergeMode === 'merge' && is_string($baseState['date_start'] ?? null) ? $baseState['date_start'] : null);
            $seedEnd = isset($patch['date_end'])
                ? (string) $patch['date_end']
                : ($mergeMode === 'merge' && is_string($baseState['date_end'] ?? null) ? $baseState['date_end'] : null);
            $seedPeriod = isset($patch['date_period'])
                ? (string) $patch['date_period']
                : ($mergeMode === 'merge' && is_string($baseState['date_period'] ?? null) ? $baseState['date_period'] : null);

            $tempContext = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    mode: $effectiveModeKey,
                    now: $resolvedAnchor->utc()->toIso8601ZuluString(),
                    timezone: $schema->timezone,
                    dateStart: $seedStart,
                    dateEnd: $seedEnd,
                    datePeriod: $seedPeriod,
                ),
                request: $request,
                visibleColumns: [],
                visibleFilters: [],
                endpoint: 'ai_query',
            );

            $resolved = DateWindowResolver::resolve($tempContext, $effectiveModeObject);
            $resolvedStartDt = DateWindowResolver::parseStrictIsoDate($resolved['start'], $schema->timezone);
            $resolvedEndDt = DateWindowResolver::parseStrictIsoDate($resolved['end'], $schema->timezone);

            if ($resolvedStartDt === null
                || $resolvedEndDt === null
                || DateWindowResolver::countInclusiveCalendarDays($resolvedStartDt, $resolvedEndDt) > DateWindowResolver::MAX_NATURAL_WINDOW_DAYS) {
                unset($patch['date_start'], $patch['date_end'], $patch['date_period']);
                $droppedFields[] = 'date_window';
                $ambiguities[] = 'Date window span must not exceed '.DateWindowResolver::MAX_NATURAL_WINDOW_DAYS.' days.';

                return false;
            }

            $patch['date_start'] = $resolved['start'];
            $patch['date_end'] = $resolved['end'];
            $patch['date_period'] = in_array($resolved['period'], $supportedPeriods, true) || $supportedPeriods === []
                ? $resolved['period']
                : DateWindowResolver::clampPeriodToAllowed(
                    /** @var 'day'|'week'|'month'|'quarter' */ $resolved['period'],
                    $supportedPeriods,
                );

            return false;
        }

        return $this->clearInheritedDatesOnNonDateMode($patch, $baseState, $currentState, $modeIsSwitching, $isDatePaginated);
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $currentState
     */
    private function clearInheritedDatesOnNonDateMode(
        array &$patch,
        array &$baseState,
        array $currentState,
        bool $modeIsSwitching,
        bool $isDatePaginated,
    ): bool {
        if (! $modeIsSwitching || $isDatePaginated) {
            return false;
        }

        $hadDates = false;

        foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
            if ((is_string($baseState[$dateKey] ?? null) && $baseState[$dateKey] !== '')
                || (is_string($currentState[$dateKey] ?? null) && $currentState[$dateKey] !== '')) {
                $hadDates = true;
            }

            unset($baseState[$dateKey]);
        }

        if ($hadDates) {
            $patch['date_start'] = null;
            $patch['date_end'] = null;
            $patch['date_period'] = null;

            return true;
        }

        return false;
    }

    /**
     * Execute Step 4: sanitize view_options against mode schema and handle Kanban group_by ergonomics.
     *
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @param  array<string, array<string, mixed>>|null  $overrideAllowedOptSchemas
     */
    private function resolveAndSanitizeViewOptions(
        AiTableSchema $schema,
        array &$patch,
        array $currentState,
        string $mergeMode,
        ?TableViewMode $effectiveModeObject,
        string $effectiveModeKey,
        ?string $deferredGroupBy,
        bool $hasRawViewOptions,
        mixed $rawViewOptions,
        array &$droppedFields,
        bool $preserveNullClears = false,
        ?array $overrideAllowedOptSchemas = null,
    ): void {
        $allowedModeOptSchemas = $overrideAllowedOptSchemas ?? ($schema->viewOptionSchemas[$effectiveModeKey] ?? []);

        if ($deferredGroupBy !== null) {
            if ($effectiveModeObject instanceof KanbanView) {
                $allowedDynamicGroupBy = is_array($allowedModeOptSchemas['group_by']['enum'] ?? null)
                    ? $allowedModeOptSchemas['group_by']['enum']
                    : [];

                if ($allowedDynamicGroupBy !== [] && in_array($deferredGroupBy, $allowedDynamicGroupBy, true)) {
                    $rawViewOptions = is_array($rawViewOptions) ? $rawViewOptions : [];

                    if (! array_key_exists('group_by', $rawViewOptions)) {
                        $rawViewOptions['group_by'] = $deferredGroupBy;
                    }

                    $hasRawViewOptions = true;
                } elseif ($deferredGroupBy !== $effectiveModeObject->getGroupByColumn()) {
                    $droppedFields[] = 'group_by';
                }
            } else {
                $droppedFields[] = 'group_by';
            }
        }

        if (! $hasRawViewOptions) {
            return;
        }

        if ($rawViewOptions === null) {
            if ($preserveNullClears) {
                $patch['view_options'] = null;
            }

            return;
        }

        if (! is_array($rawViewOptions)) {
            $droppedFields[] = 'view_options';

            return;
        }

        $currentOptions = is_array($currentState['view_options'] ?? null) ? $currentState['view_options'] : [];
        $sanitized = [];

        foreach ($rawViewOptions as $rawOptKey => $optValue) {
            $optKey = (string) $rawOptKey;

            if (self::isPrototypePollutionKey($optKey) || (is_array($optValue) && self::hasPrototypePollutionKeys($optValue))) {
                $droppedFields[] = "view_options.{$optKey}";

                continue;
            }

            if (! isset($allowedModeOptSchemas[$optKey])) {
                $droppedFields[] = "view_options.{$optKey}";

                continue;
            }

            if ($optValue === null) {
                if ($preserveNullClears || ($mergeMode === 'merge' && array_key_exists($optKey, $currentOptions))) {
                    $sanitized[$optKey] = null;
                }

                continue;
            }

            if ($optValue === '') {
                if (! $preserveNullClears && $mergeMode === 'merge' && array_key_exists($optKey, $currentOptions)) {
                    $sanitized[$optKey] = null;
                }

                continue;
            }

            $optSchema = $allowedModeOptSchemas[$optKey];

            if (isset($optSchema['enum']) && is_array($optSchema['enum']) && ! in_array($optValue, $optSchema['enum'], true)) {
                $droppedFields[] = "view_options.{$optKey}";

                continue;
            }

            if (is_string($optValue)) {
                $clean = trim($this->stripControlBytes($optValue));

                if ($clean === '') {
                    continue;
                }

                $sanitized[$optKey] = $clean;
            } elseif (is_bool($optValue) || is_int($optValue) || is_float($optValue)) {
                $sanitized[$optKey] = $optValue;
            } else {
                $droppedFields[] = "view_options.{$optKey}";
            }
        }

        if ($sanitized !== []) {
            $patch['view_options'] = $sanitized;
        }
    }

    /**
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $groupLabels
     */
    private static function formatViewOptionChipValue(
        string $optKey,
        mixed $optVal,
        array $colLabels,
        array $groupLabels,
        string $chipLocale = 'en',
    ): string {
        if ($optVal === null || $optVal === '') {
            return self::translateChip('ai.chip_cleared', [], $chipLocale, 'Cleared');
        }

        if (is_bool($optVal)) {
            return $optVal
                ? self::translateChip('filters.yes', [], $chipLocale, 'Yes')
                : self::translateChip('filters.no', [], $chipLocale, 'No');
        }

        $strVal = (string) $optVal;

        if ($optKey === 'group_by' || $optKey === 'swimlane_by') {
            return self::sanitizeText($colLabels[$strVal] ?? $groupLabels[$strVal] ?? Str::headline($strVal), 200);
        }

        return self::sanitizeText(Str::headline($strVal), 200);
    }

    /**
     * @param  list<string>  $messages
     */
    private static function errorMentionsAfterOrEqual(array $messages): bool
    {
        foreach ($messages as $message) {
            if (str_contains(strtolower($message), 'after') || str_contains(strtolower($message), 'date')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $ambiguities
     * @return list<string>
     */
    private function sanitizeAmbiguities(array $ambiguities): array
    {
        $cleaned = [];

        foreach ($ambiguities as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = self::sanitizeText((string) $item, 240);

            if ($text !== '') {
                $cleaned[] = $text;
            }

            if (count($cleaned) >= 10) {
                break;
            }
        }

        return $cleaned;
    }

    public static function sanitizeText(string $text, int $maxLength): string
    {
        $clean = trim(self::stripControlBytes($text));

        return mb_substr($clean, 0, $maxLength);
    }

    public static function sanitizePlainText(string $text, int $maxLength): string
    {
        return self::sanitizeText($text, $maxLength);
    }

    /**
     * @internal
     */
    public static function stripControlBytes(string $value): string
    {
        return Bcp47Locale::stripUnsafeBidiAndControl($value);
    }

    public static function stripControlChars(string $value): string
    {
        return self::stripControlBytes($value);
    }

    /**
     * @internal
     */
    public static function isPrototypePollutionKey(mixed $key): bool
    {
        return AiStatePatchHelper::isPrototypePollutionKey($key);
    }

    /**
     * @param  array<mixed>  $data
     *
     * @internal
     */
    public static function hasPrototypePollutionKeys(array $data): bool
    {
        return AiStatePatchHelper::hasPrototypePollutionKeys($data);
    }
}
