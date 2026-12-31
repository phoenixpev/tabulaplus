<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use ReflectionClass;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ArtisanAction;
use Tabula\Actions\BulkAction;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\SelectionConfig;
use Tabula\Ai\AiActionCatalogBuilder;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\Stores\DatabaseAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\PromptStoreSupport;
use Tabula\Alerts\AlertManager;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Attachments\AttachmentService;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Broadcasting\TableBroadcastHelper;
use Tabula\Charts\ChartCrossFilterResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Comments\CommentService;
use Tabula\Comments\DTO\RowCommentsSummary;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\ProvidesFormulaBridgeConfig;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ActionType;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\ChartType;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportTransformType;
use Tabula\Enums\PaginationMode;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Feeds\FeedTokenManager;
use Tabula\Filters\CommentsFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Formulas\FormulaColumnDefinition;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaReferenceResolver;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Grouping\RowGroup;
use Tabula\History\ChangeHistorySerializer;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneManager;
use Tabula\Hygiene\HygieneRule;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Hygiene\HygieneSummaryData;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\TabulaManager;
use Tabula\Tree\TreeExecutionState;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\Modes\TreeGridView;
use Throwable;
use WeakMap;

/**
 * Serializes table schema, dynamic state, encrypted row keys, pagination metadata, and endpoints into the frozen v1 wire envelope.
 */
final class TablePayloadSerializer
{
    /** @var WeakMap<Request, array<string, array{schema: array<string, mixed>, hash: string, builder: TableBuilder}>>|null */
    private static ?WeakMap $schemaCache = null;

    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRouteRegistry $routeRegistry,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?SubTableScopeToken $scopeTokens = null,
        private readonly ?RowLockManager $rowLocks = null,
        private readonly ?ExportGovernanceEvaluator $governanceEvaluator = null,
        private readonly ?ExportQuotaManager $quotaManager = null,
        private readonly ?ActorResolver $actorResolver = null,
        private readonly ?ScheduledExportManager $scheduledExportManager = null,
        private readonly ?AlertManager $alertManager = null,
        private readonly ?DeliveryChannelManager $deliveryChannelManager = null,
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
        private readonly ?AiActionCatalogBuilder $actionCatalogBuilder = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?SnapshotManager $snapshotManager = null,
        private readonly ?AiPromptLibraryManager $promptLibraryManager = null,
        private readonly ?ChangeHistorySerializer $changeHistorySerializer = null,
        private readonly ?FrozenSnapshotManager $frozenSnapshotManager = null,
        private readonly ?CommentService $commentService = null,
        private readonly ?AttachmentService $attachmentService = null,
        private readonly ?ImportMappingProfileManager $importProfileManager = null,
        private readonly ?ImportProfileSanitizer $importProfileSanitizer = null,
        private readonly ?FeedTokenManager $feedTokenManager = null,
        private readonly ?HygieneManager $hygieneManager = null,
        private readonly ?HygieneScanner $hygieneScanner = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$schemaCache === null) {
            return;
        }

        if ($request === null) {
            self::$schemaCache = null;

            return;
        }

        unset(self::$schemaCache[$request]);
    }

    /**
     * @return array{
     *     contract_version: int,
     *     schema_hash: string,
     *     schema: array<string, mixed>|null,
     *     dynamic: array<string, mixed>,
     *     data: list<array<string, mixed>>,
     *     summaries: array<string, mixed>,
     *     groups: list<array<string, mixed>>,
     *     charts: array<string, mixed>,
     *     pivot?: array<string, mixed>,
     *     meta: array<string, mixed>,
     *     state: array<string, mixed>,
     *     endpoints: array<string, string|null>,
     *     debug: array<string, mixed>|null,
     * }
     */
    public function serialize(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        TableExecutionResult $execution,
        Request $request,
        bool $includeSchema = true,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);

        $context = $execution->context;
        $endpoints = $this->routeRegistry->endpointsFor($table, $config, $request);
        $resolvedSchema = $this->resolveSchemaAndHash(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            builder: $builder,
            visibleColumns: $context->visibleColumns,
            visibleFilters: $context->visibleFilters,
            endpoint: $context->endpoint,
            endpoints: $endpoints,
        );
        $schema = $resolvedSchema['schema'];
        $schemaHash = $resolvedSchema['hash'];

        $ifNoneMatch = $request->header('If-None-Match-Schema');

        if (is_string($ifNoneMatch) && trim($ifNoneMatch, "\" \t\n\r\0\x0B") === $schemaHash) {
            $includeSchema = false;
        }

        $data = $this->serializeRows(
            $table,
            $config,
            $builder,
            $context,
            $execution,
            $request,
            broadcastEnabled: $schema['broadcast'] !== null,
        );
        $dynamic = $this->buildDynamic($table, $config, $builder, $state, $execution, $context->visibleColumns, $context->visibleFilters, $request, $data, $schema);
        $meta = $execution->result->toMetaArray();

        if (! array_key_exists('date_window', $meta)) {
            $activeMode = TableQueryEngine::resolveActiveViewMode($context);

            if ($activeMode !== null && $activeMode->isDatePaginated()) {
                $meta['date_window'] = DateWindowResolver::resolveMeta($context, $activeMode);
            }
        }

        if (! array_key_exists('grid_pagination', $meta) && $config->getPaginationMode() !== PaginationMode::None) {
            $gridPagination = TableQueryEngine::resolveGridPaginationMeta(
                $context,
                (int) ($meta['per_page'] ?? $state->perPage),
            );

            if ($gridPagination !== null) {
                $meta['grid_pagination'] = $gridPagination;
            }
        }

        if ($execution->comparisonMeta !== null) {
            $meta['comparison'] = $execution->comparisonMeta;
        }

        if ($execution->groupsTruncated) {
            $meta['groups_truncated'] = true;
        }

        $fxMeta = ($execution->fxContext !== null && $execution->fxContext->active)
            ? $execution->fxContext->toMetaArray()
            : $execution->fxMeta;

        if ($fxMeta !== null) {
            $meta['fx'] = $fxMeta;
        }

        $payload = [
            'contract_version' => TabulaManager::CONTRACT_VERSION,
            'schema_hash' => $schemaHash,
            'schema' => $includeSchema ? $schema : null,
            'dynamic' => $dynamic,
            'data' => $data,
            'summaries' => $execution->summaries,
            'groups' => $execution->groups,
            'charts' => $execution->charts,
            'meta' => $meta,
            'state' => $state->toArray(),
            'endpoints' => $endpoints,
            'debug' => $execution->debug,
        ];

        if ($execution->pivot !== null) {
            $payload['pivot'] = $execution->pivot;
        }

        return $payload;
    }

    public function computeSchemaHash(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
    ): string {
        return $this->resolveSchemaAndHash($table, $config, $state, $request)['hash'];
    }

    /**
     * @param  list<Column<mixed>>|null  $visibleColumns
     * @param  list<Filter<Model>>|null  $visibleFilters
     * @param  array<string, string|null>|null  $endpoints
     * @return array{schema: array<string, mixed>, hash: string}
     */
    private function resolveSchemaAndHash(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        ?TableBuilder $builder = null,
        ?array $visibleColumns = null,
        ?array $visibleFilters = null,
        ?string $endpoint = null,
        ?array $endpoints = null,
    ): array {
        self::$schemaCache ??= new WeakMap;

        $builder ??= TableBuilder::resolve($table, $config, $request);

        $visibleColumns ??= array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters ??= array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $colSig = '';
        $breakGlassSig = '';

        foreach ($visibleColumns as $col) {
            $colSig .= spl_object_id($col).',';
            $comp = $col->getComponent();

            if ($comp instanceof MaskedTextCell && $comp->isBreakGlassEnabled()) {
                $bgConfig = $comp->getBreakGlassConfig();
                $bgAllowed = $bgConfig !== null
                    && PolicyResolver::authorizeBreakGlassRevealForSchema($bgConfig, $table, $config, $request, $col);
                $breakGlassSig .= $col->getKey().':'.($bgAllowed ? '1' : '0').',';
            }
        }

        $filterSig = '';
        $hasActiveAsyncFilter = false;

        foreach ($visibleFilters as $filter) {
            $filterSig .= spl_object_id($filter).',';

            if (! $hasActiveAsyncFilter && $filter instanceof SelectFilter && $filter->isAsync()) {
                $submittedVal = $state->filters[$filter->getKey()] ?? null;

                if ($submittedVal !== null && $submittedVal !== '' && $submittedVal !== []) {
                    $hasActiveAsyncFilter = true;
                }
            }
        }

        $asyncFilterHash = $hasActiveAsyncFilter
            ? hash('sha256', json_encode($state->filters, JSON_THROW_ON_ERROR))
            : '';

        $history = $config->getChangeHistoryConfig();
        $historySig = $history !== null
            ? (PolicyResolver::authorizeChangeHistoryView($history, $table, $config, $request) ? 'chv1' : 'chv0')
                .(PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request) ? 'r1' : 'r0')
                .($history->shouldShowIp($request) ? 'ip1' : 'ip0')
                .($history->shouldShowUserAgent($request) ? 'ua1' : 'ua0')
            : 'ch-';

        $frozenConfig = $config->getFrozenSnapshotConfig();
        $frozenCacheSegment = 'fs-';

        if ($endpoint !== 'embed' && $frozenConfig instanceof FrozenSnapshotConfig && $frozenConfig->isEnabled()) {
            $fsServerBacked = $this->resolveFrozenSnapshotManager()->isServerBacked($frozenConfig->getStoreDriver());

            if ($fsServerBacked) {
                $canFsView = PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request);
                $canFsCreate = PolicyResolver::authorizeCreateFrozenSnapshot($frozenConfig, $table, $config, $request);
                $canFsSignOff = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request);
                $canFsDelete = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
                $frozenCacheSegment = sprintf(
                    'fs1:%d:%d:%d:%d:%d',
                    $canFsView ? 1 : 0,
                    $canFsCreate ? 1 : 0,
                    $canFsSignOff ? 1 : 0,
                    $canFsDelete ? 1 : 0,
                    spl_object_id($frozenConfig),
                );
            } else {
                $frozenCacheSegment = 'fs0';
            }
        }

        $commentService = $this->resolveCommentService();
        $commentsSig = $commentService->isActiveForTable($table, $config, $request, $endpoint)
            ? hash('sha256', json_encode(
                $commentService->buildCommentsSchema($table, $config, $builder, $request, $endpoint),
                JSON_THROW_ON_ERROR,
            ))
            : 'cm-';

        $importConfigForHash = $builder->resolveImportConfig($table->import());
        $importsEnabledForHash = $importConfigForHash !== null
            && PolicyResolver::authorizeImport($importConfigForHash, $table, $config, $request);
        $importProfileSig = 'imp-';

        if ($importsEnabledForHash && $importConfigForHash->hasMappingProfiles()) {
            $canViewImp = PolicyResolver::authorizeViewImportProfiles($importConfigForHash, $table, $config, $request);
            $canManageImp = $canViewImp && PolicyResolver::authorizeManageImportProfiles($importConfigForHash, $table, $config, $request);
            $canShareImp = $canManageImp && PolicyResolver::authorizeShareImportProfiles($importConfigForHash, $table, $config, $request);
            $storeBackedImp = $importConfigForHash->getMappingProfileConfig() !== null
                && $this->resolveImportProfileManager()->resolveForTable($importConfigForHash)->isServerBacked();
            $importProfileSig = 'imp'
                .($canViewImp ? '1' : '0')
                .($canManageImp ? '1' : '0')
                .($canShareImp ? '1' : '0')
                .($storeBackedImp ? '1' : '0');
        }
        $isPortalEndpoint = $endpoint === 'portal' || PartnerPortalContext::isPortalRequest($request);
        $fxConfigForHash = $config->getFxConfig();
        $fxSig = 'fx-';

        if ($fxConfigForHash !== null && ($endpoint !== 'embed' || $fxConfigForHash->allowsInEmbeds())) {
            $fxAuthorizedForHash = $fxConfigForHash->isAuthorized($request);
            $activeFxForHash = $fxAuthorizedForHash
                ? ($state->currency ?? $fxConfigForHash->getReportingCurrency() ?? 'native')
                : '';
            $fxSig = sprintf(
                'fx%d:%s:%s:%d',
                $fxAuthorizedForHash ? 1 : 0,
                $activeFxForHash,
                $fxConfigForHash->getRateMode()->value,
                spl_object_id($fxConfigForHash),
            );
        }

        $feedConfigForHash = $config->getFeedConfig();
        $feedSig = 'fd-';

        if ($feedConfigForHash !== null && $endpoint !== 'embed' && ! $isPortalEndpoint) {
            $feedBackedForHash = $this->resolveFeedTokenManager()->resolveForConfig($feedConfigForHash)->isServerBacked();
            $feedSig = sprintf(
                'fd%d:%d:%d',
                $feedBackedForHash ? 1 : 0,
                $feedConfigForHash->isAuthorizedToCreate($request) ? 1 : 0,
                spl_object_id($feedConfigForHash),
            );
        }

        $portalSig = $isPortalEndpoint
            ? 'pt1'
            : ($config->allowsPartnerPortal() ? 'pt0' : 'pt-');

        $spreadsheetSig = sprintf(
            'sp%d%d%d%d%d%d:%d:%d',
            $config->allowsRangeSelection() ? 1 : 0,
            $config->allowsFillHandle() ? 1 : 0,
            $config->allowsMultiCellPaste() ? 1 : 0,
            $config->allowsFindAndReplace() ? 1 : 0,
            $config->allowsFindReplaceEdit() ? 1 : 0,
            $config->allowsBatchCellEditing() ? 1 : 0,
            $config->getMaxChangesPerBatch(),
            $config->isBatchCellEditingTransactional() ? 1 : 0,
        );

        $hygieneConfigForHash = $table->dataHygiene();
        $dupConfigForHash = $table->duplicateDetection();
        $hygieneSig = 'hy-';

        if (($hygieneConfigForHash !== null || $dupConfigForHash !== null) && $endpoint !== 'embed' && ! $isPortalEndpoint) {
            $hyViewIssues = $hygieneConfigForHash !== null && PolicyResolver::authorizeHygiene($table, $config, $request, 'issues');
            $hyViewDup = $dupConfigForHash !== null && PolicyResolver::authorizeHygiene($table, $config, $request, 'duplicates');
            $hyScanScope = ($hyViewIssues && $hyViewDup) ? 'all' : ($hyViewIssues ? 'issues' : 'duplicates');
            $hyCanScan = ($hyViewIssues || $hyViewDup) && PolicyResolver::authorizeHygieneScan($table, $config, $request, $hyScanScope);
            $hyCanDismiss = $hyViewDup && PolicyResolver::authorizeDuplicateDismiss($table, $config, $request);
            $hygieneSig = sprintf(
                'hy%d%d%d%d:%d:%d:%d',
                $hyViewIssues ? 1 : 0,
                $hyViewDup ? 1 : 0,
                $hyCanScan ? 1 : 0,
                $hyCanDismiss ? 1 : 0,
                $hygieneConfigForHash?->showsRowBadges() ? 1 : 0,
                $hygieneConfigForHash !== null ? spl_object_id($hygieneConfigForHash) : 0,
                $dupConfigForHash !== null ? spl_object_id($dupConfigForHash) : 0,
            );
        }

        $cacheKey = implode("\0", [
            spl_object_id($this),
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($builder),
            $builder->schemaFingerprint() ?? '',
            (string) ($state->view ?? ''),
            $state->mode,
            (string) ($state->tab ?? ''),
            (string) ($state->groupBy ?? ''),
            implode(',', $state->groupByLevels()),
            (string) $config->getMaxGroupLevels(),
            $state->timezone,
            app()->getLocale(),
            $colSig,
            $breakGlassSig,
            $filterSig,
            $asyncFilterHash,
            $endpoint === 'embed' ? 'embed' : '',
            $config->allowsConditionalFormatting()
                ? ($config->canManageConditionalFormatting($request) ? 'cf1' : 'cf0')
                : 'cf-',
            $historySig,
            $frozenCacheSegment,
            $commentsSig,
            $config->getPeriodComparisonConfig() !== null
                ? ($config->getPeriodComparisonConfig()->isAuthorized($request) ? 'pc1' : 'pc0')
                : 'pc-',
            $importProfileSig,
            $fxSig,
            $feedSig,
            $portalSig,
            $spreadsheetSig,
            $hygieneSig,
        ]);

        $bucket = self::$schemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return [
                'schema' => $bucket[$cacheKey]['schema'],
                'hash' => $bucket[$cacheKey]['hash'],
            ];
        }

        $schema = $this->buildSchema($table, $config, $builder, $state, $visibleColumns, $visibleFilters, $request, $endpoint, $endpoints);
        $hash = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        $bucket = self::$schemaCache[$request] ?? [];
        $bucket[$cacheKey] = [
            'schema' => $schema,
            'hash' => $hash,
            'builder' => $builder,
        ];
        self::$schemaCache[$request] = $bucket;

        return [
            'schema' => $schema,
            'hash' => $hash,
        ];
    }

    /**
     * Strip all mutation endpoints, interactive actions, and sensitive MaskedTextCell columns for read-only public embeds.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function stripPayloadForEmbed(
        array $payload,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?string $embedGetUrl = null,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $sensitiveKeys = [];
        $sensitiveAttributes = [];
        $sensitiveChartKeys = [];
        $sensitiveRollupKeys = [];
        $embeddableAttachmentColumns = [];
        $nonEmbedAttachmentColumns = [];

        foreach ($builder->columns() as $col) {
            $comp = $col->getComponent();

            if (! $comp instanceof AttachmentCell) {
                continue;
            }

            if ($col->isVisible($request) && ! $col->isSensitive() && $comp->allowsPublicEmbedPreview() && $config->allowsPublicEmbed()) {
                $embeddableAttachmentColumns[$col->getKey()] = ['column' => $col, 'cell' => $comp];
            } else {
                $nonEmbedAttachmentColumns[$col->getKey()] = ['column' => $col, 'cell' => $comp];
            }
        }

        $treeView = null;
        $pivotView = null;

        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode instanceof TreeGridView && $viewMode->isAuthorized($request)) {
                $treeView = $viewMode;
            } elseif ($viewMode instanceof PivotView && $viewMode->isAuthorized($request)) {
                $pivotView = $viewMode;
            }
        }

        if ($config->shouldEmbedStripSensitiveColumns()) {
            $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
            $sensitiveKeys = $targets['keys'];
            $sensitiveAttributes = $targets['attributes'];

            foreach ($builder->columns() as $col) {
                if ($col->getComponent() instanceof AttachmentCell && $col->isSensitive()) {
                    $sensitiveKeys[$col->getKey()] = true;
                    $sensitiveAttributes[$col->getKey()] = true;
                    $sensitiveAttributes[$col->getAttribute()] = true;
                }
            }

            $sensitiveRollupKeys = $sensitiveKeys;

            if ($sensitiveAttributes !== []) {
                foreach ($builder->columns() as $col) {
                    if (! $col instanceof FormulaColumn) {
                        continue;
                    }

                    try {
                        $ast = $col->parsedAst();
                        foreach ($ast->referencedColumns as $refKey) {
                            if (isset($sensitiveKeys[$refKey]) || TableQueryEngine::matchesSensitiveTarget($refKey, $sensitiveAttributes)) {
                                $sensitiveKeys[$col->getKey()] = true;

                                break;
                            }
                        }
                    } catch (FormulaSyntaxException) {
                        $sensitiveKeys[$col->getKey()] = true;
                    }
                }

                foreach ($builder->charts() as $chart) {
                    if (! $chart instanceof ChartSeries) {
                        continue;
                    }

                    if (TableQueryEngine::matchesSensitiveTarget($chart->getGroupColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($chart->getAggregateColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($chart->getJsonPath(), $sensitiveAttributes)) {
                        $sensitiveChartKeys[$chart->getKey()] = true;
                    }
                }

                foreach ($builder->viewModes() as $viewMode) {
                    if (! $viewMode instanceof TreeGridView) {
                        continue;
                    }

                    foreach ($viewMode->getRollups() as $rollupColKey => $rollupDef) {
                        if (TableQueryEngine::matchesSensitiveTarget($rollupColKey, $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($rollupDef->getSourceColumn(), $sensitiveAttributes)) {
                            $sensitiveRollupKeys[$rollupColKey] = true;
                        }
                    }
                }
            }
        }

        $comparisonConfig = $config->getPeriodComparisonConfig();
        $allowComparisonInEmbeds = $comparisonConfig !== null
            && $comparisonConfig->allowsInEmbeds()
            && $comparisonConfig->isAuthorized($request);
        $fxConfig = $config->getFxConfig();
        $allowFxInEmbeds = $fxConfig !== null
            && $fxConfig->allowsInEmbeds()
            && $fxConfig->isAuthorized($request);
        $allowPivotInEmbeds = $pivotView !== null
            && $pivotView->allowsInEmbeds()
            && $pivotView->isAuthorized($request);
        $embedVisibleFilterKeys = [];

        if (is_array($payload['schema'] ?? null)) {
            $schema = $payload['schema'];

            if (! $allowComparisonInEmbeds) {
                $schema['period_comparison'] = null;

                if (is_array($schema['columns'] ?? null)) {
                    foreach ($schema['columns'] as &$colEntry) {
                        if (is_array($colEntry)) {
                            unset($colEntry['comparison']);
                        }
                    }
                    unset($colEntry);
                }
            }

            if ($sensitiveKeys !== [] && is_array($schema['columns'] ?? null)) {
                $schema['columns'] = array_values(array_filter(
                    $schema['columns'],
                    static fn (mixed $col): bool => is_array($col) && ! isset($sensitiveKeys[(string) ($col['key'] ?? '')]),
                ));
            }

            if (is_array($schema['columns'] ?? null)) {
                foreach ($schema['columns'] as &$colSchema) {
                    if (is_array($colSchema) && is_array($colSchema['component']['props'] ?? null)) {
                        unset($colSchema['component']['props']['break_glass']);
                    }
                }
                unset($colSchema);
            }

            if ($sensitiveKeys !== [] && is_array($schema['column_groups'] ?? null)) {
                $cleanedGroups = [];

                foreach ($schema['column_groups'] as $group) {
                    if (! is_array($group)) {
                        continue;
                    }

                    $groupCols = array_values(array_filter(
                        (array) ($group['columns'] ?? []),
                        static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                    ));

                    if ($groupCols !== []) {
                        $group['columns'] = $groupCols;
                        $cleanedGroups[] = $group;
                    }
                }

                $schema['column_groups'] = $cleanedGroups;
            }

            if ($sensitiveKeys !== [] && is_array($schema['column_sets'] ?? null)) {
                foreach ($schema['column_sets'] as &$set) {
                    if (is_array($set) && is_array($set['columns'] ?? null)) {
                        $set['columns'] = array_values(array_filter(
                            $set['columns'],
                            static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                        ));
                    }
                }
                unset($set);
            }

            if ($sensitiveAttributes !== [] && is_array($schema['group_by_options'] ?? null)) {
                $sensitiveGroupKeys = [];

                foreach ($builder->groupByOptions() as $group) {
                    if (! $group instanceof RowGroup) {
                        continue;
                    }

                    if (TableQueryEngine::matchesSensitiveTarget($group->getKey(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($group->getColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($group->getJsonPath(), $sensitiveAttributes)) {
                        $sensitiveGroupKeys[$group->getKey()] = true;
                    }
                }

                $schema['group_by_options'] = array_values(array_filter(
                    $schema['group_by_options'],
                    static function (mixed $option) use ($sensitiveGroupKeys, $sensitiveAttributes): bool {
                        if (! is_array($option)) {
                            return false;
                        }

                        $optKey = (string) ($option['key'] ?? '');

                        return ! isset($sensitiveGroupKeys[$optKey])
                            && ! TableQueryEngine::matchesSensitiveTarget($optKey, $sensitiveAttributes);
                    },
                ));
            }

            if (is_array($schema['filters'] ?? null)) {
                $filtersByKey = [];

                foreach ($builder->filters() as $filterObj) {
                    $filtersByKey[$filterObj->getKey()] = $filterObj;
                }

                $cleanedFilters = [];

                foreach ($schema['filters'] as $filterSchema) {
                    if (! is_array($filterSchema)) {
                        continue;
                    }

                    $fKey = (string) ($filterSchema['key'] ?? '');
                    $filterObj = $filtersByKey[$fKey] ?? null;

                    if ($filterObj instanceof CommentsFilter) {
                        continue;
                    }

                    if ($sensitiveAttributes === []) {
                        $cleanedFilters[] = $filterSchema;

                        continue;
                    }

                    if ($filterObj instanceof QueryBuilderFilter) {
                        $allowedFieldKeys = [];

                        foreach ($filterObj->getFields() as $field) {
                            if (! TableQueryEngine::matchesSensitiveTarget($field->getKey(), $sensitiveAttributes)
                                && ! TableQueryEngine::matchesSensitiveTarget($field->getColumn(), $sensitiveAttributes)
                                && ! TableQueryEngine::matchesSensitiveTarget($field->getJsonPath(), $sensitiveAttributes)) {
                                $allowedFieldKeys[$field->getKey()] = true;
                            }
                        }

                        if (is_array($filterSchema['meta']['fields'] ?? null)) {
                            $filterSchema['meta']['fields'] = array_values(array_filter(
                                $filterSchema['meta']['fields'],
                                static fn (mixed $f): bool => is_array($f) && isset($allowedFieldKeys[(string) ($f['key'] ?? '')]),
                            ));
                        }

                        $cleanedFilters[] = $filterSchema;

                        continue;
                    }

                    if ($filterObj !== null) {
                        if (TableQueryEngine::matchesSensitiveTarget($filterObj->getKey(), $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($filterObj->getColumn(), $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($filterObj->getJsonPath(), $sensitiveAttributes)) {
                            continue;
                        }
                    } elseif (TableQueryEngine::matchesSensitiveTarget($fKey, $sensitiveAttributes)) {
                        continue;
                    }

                    $cleanedFilters[] = $filterSchema;
                }

                $schema['filters'] = $cleanedFilters;
            }

            if (is_array($schema['filters'] ?? null)) {
                foreach ($schema['filters'] as $filterSchema) {
                    if (is_array($filterSchema) && is_string($filterSchema['key'] ?? null) && $filterSchema['key'] !== '') {
                        $embedVisibleFilterKeys[$filterSchema['key']] = true;
                    }
                }
            }

            if (! $allowFxInEmbeds) {
                $schema['fx'] = null;
            }

            if (is_array($schema['filter_presets'] ?? null)) {
                $schema['filter_presets'] = array_values(array_filter(
                    $schema['filter_presets'],
                    static fn (mixed $preset): bool => is_array($preset)
                        && ! in_array((string) ($preset['key'] ?? ''), ['_hygiene_issues', '_hygiene_duplicates'], true),
                ));
            }

            if ($sensitiveChartKeys !== [] && array_key_exists('charts_enabled', $schema)) {
                $hasNonSensitiveChart = false;

                foreach ($builder->charts() as $chart) {
                    if ($chart instanceof ChartSeries && $chart->isAuthorized($request) && ! isset($sensitiveChartKeys[$chart->getKey()])) {
                        $hasNonSensitiveChart = true;

                        break;
                    }
                }

                $schema['charts_enabled'] = $hasNonSensitiveChart;
            }

            if (is_array($schema['columns'] ?? null) && ($embeddableAttachmentColumns !== [] || $nonEmbedAttachmentColumns !== [])) {
                foreach ($schema['columns'] as &$colSchema) {
                    if (! is_array($colSchema)) {
                        continue;
                    }

                    $colKey = (string) ($colSchema['key'] ?? '');

                    if (($colSchema['component']['name'] ?? null) !== 'tabula:attachment') {
                        continue;
                    }

                    if (is_array($colSchema['component']['props'] ?? null)) {
                        $colSchema['component']['props']['allow_upload'] = false;
                        $colSchema['component']['props']['allow_delete'] = false;

                        if (! isset($embeddableAttachmentColumns[$colKey])) {
                            $colSchema['component']['props']['allow_download'] = false;
                            $colSchema['component']['props']['show_thumbnails'] = false;
                        }
                    }
                }
                unset($colSchema);
            }

            $schema['row_actions'] = [];
            $schema['row_actions_menu'] = [
                'enabled' => false,
                'label' => null,
                'trigger_style' => 'ellipsis',
            ];
            $schema['bulk_actions'] = [];
            $schema['header_actions'] = [];
            $schema['quick_create'] = null;
            $schema['exports'] = null;
            $schema['imports'] = null;
            $schema['scheduled_reports'] = null;
            $schema['alerts'] = null;
            $schema['locking'] = null;
            $schema['broadcast'] = null;
            $schema['command_palette'] = false;
            $schema['conditional_formatting'] = null;
            $schema['comments'] = null;
            $schema['ai'] = null;
            $schema['change_history'] = null;
            $schema['frozen_snapshots'] = null;
            $schema['feeds'] = null;
            unset($schema['partner_portal'], $schema['batch_editing'], $schema['hygiene']);

            if (is_array($schema['row_component'] ?? null)) {
                $schema['row_component']['interactions'] = [];
            }

            if (is_array($schema['view_modes'] ?? null)) {
                $cleanedModes = [];

                foreach ($schema['view_modes'] as $mode) {
                    if (! is_array($mode)) {
                        continue;
                    }

                    $modeKey = $mode['key'] ?? null;

                    if ($modeKey === 'pivot') {
                        if (! $allowPivotInEmbeds) {
                            continue;
                        }

                        $mode['props'] = $pivotView->schemaProps($request, $table, $config, 'embed', $builder);
                    }

                    if (is_array($mode['props'] ?? null)) {
                        if (array_key_exists('can_move', $mode['props']) || $modeKey === 'kanban') {
                            $mode['props']['can_move'] = false;
                        }

                        if (array_key_exists('can_reschedule', $mode['props']) || $modeKey === 'calendar') {
                            $mode['props']['can_reschedule'] = false;
                        }

                        if (array_key_exists('can_reparent', $mode['props']) || $modeKey === 'tree') {
                            $mode['props']['can_reparent'] = false;

                            if ($treeView instanceof TreeGridView && is_array($mode['props']['rollups'] ?? null)) {
                                $authorizedTreeRollups = $treeView->resolveAuthorizedRollups($builder, $request, 'embed', $config);
                                $mode['props']['rollups'] = array_intersect_key($mode['props']['rollups'], $authorizedTreeRollups);
                            }
                        }

                        if ($modeKey === 'gantt') {
                            $mode['props']['can_reschedule'] = false;
                            $mode['props']['can_resize'] = false;
                            $mode['props']['can_reassign'] = false;
                        }
                    }

                    $cleanedModes[] = $mode;
                }

                if ($cleanedModes === []) {
                    $cleanedModes[] = TableView::make()->default()->toSchema($request, true, $table, $config);
                }

                $schema['view_modes'] = $cleanedModes;
            }

            $schema['selection'] = [
                'enabled' => false,
                'select_all_matching' => false,
                'pin_selected_rows' => false,
                'summaries' => [],
                'match_columns' => [],
                'match_reason' => null,
            ];

            if (is_array($schema['capabilities'] ?? null)) {
                $capabilityOverrides = [
                    'row_expanding' => false,
                    'row_selection' => false,
                    'select_all_matching' => false,
                    'selection_summaries' => false,
                    'saved_views' => false,
                    'shared_views' => false,
                    'component_interactions' => false,
                    'break_glass_reveal' => false,
                    'precognition' => false,
                    'batch_cell_editing' => false,
                    'context_menu' => false,
                    'command_palette' => false,
                    'conditional_formatting' => false,
                    'comments' => false,
                    'exports' => false,
                    'imports' => false,
                    'import_mapping_profiles' => false,
                    'scheduled_reports' => false,
                    'table_alerts' => false,
                    'reorderable' => false,
                    'record_merge' => false,
                    'shareable_snapshots' => false,
                    'frozen_snapshots' => false,
                    'embed_read_only' => true,
                    'multi_level_grouping' => $config->getMaxGroupLevels() > 1 && is_array($schema['group_by_options'] ?? null) && count($schema['group_by_options']) > 1,
                    'pivot_view' => $allowPivotInEmbeds,
                    'fx_normalization' => $allowFxInEmbeds,
                    'feeds' => false,
                    'partner_portal' => false,
                    'range_selection' => false,
                    'fill_handle' => false,
                    'multi_cell_paste' => false,
                    'find_replace' => false,
                    'find_replace_edit' => false,
                    'data_hygiene' => false,
                    'duplicate_detection' => false,
                    'attachments' => $embeddableAttachmentColumns !== [],
                    'attachments_upload' => false,
                    'attachments_delete' => false,
                    'period_comparison' => $allowComparisonInEmbeds,
                    'ai_query' => false,
                    'ai_summarize' => false,
                    'ai_import_assist' => false,
                    'ai_column_visibility' => false,
                    'ai_column_layout' => false,
                    'ai_pin_rows' => false,
                    'ai_compare_rows' => false,
                    'ai_actions' => false,
                    'ai_bulk_actions' => false,
                    'ai_batch_edits' => false,
                    'ai_conditional_formatting' => false,
                    'ai_formula_columns' => false,
                    'ai_saved_views' => false,
                    'ai_quick_create' => false,
                    'ai_export_prefill' => false,
                    'ai_schedule_prefill' => false,
                    'ai_alert_prefill' => false,
                    'ai_view_navigation' => false,
                    'ai_multi_turn' => false,
                    'ai_multi_language' => false,
                    'ai_outlier_investigation' => false,
                    'ai_what_if_simulation' => false,
                    'ai_row_drill_down' => false,
                    'ai_approval_triage' => false,
                    'ai_diagnostics' => false,
                    'ai_chart_composer' => false,
                    'ai_copyable_brief' => false,
                    'ai_voice_input' => false,
                    'ai_prompt_library' => false,
                    'ai_unit_grounding' => false,
                    'ai_value_hints' => false,
                    'ai_clarification_chips' => false,
                    'ai_dry_run_preview' => false,
                    'ai_feedback' => false,
                    'ai_intent_routing' => false,
                    'ai_compound_proposals' => false,
                    'ai_transient_highlights' => false,
                    'ai_column_resize' => false,
                    'change_history' => false,
                ];

                if (array_key_exists('formula_columns_manage', $schema['capabilities'])) {
                    $capabilityOverrides['formula_columns_manage'] = false;
                }

                $schema['capabilities'] = array_merge($schema['capabilities'], $capabilityOverrides);
            }

            if (! ($schema['capabilities']['multi_level_grouping'] ?? false)) {
                $schema['max_group_levels'] = 1;
            }

            unset($schema['formulas']);

            $payload['schema'] = $schema;
            $payload['schema_hash'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));
        }

        if (is_array($payload['data'] ?? null)) {
            $cleanedRows = [];

            foreach ($payload['data'] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                if ($sensitiveKeys !== []) {
                    foreach ($sensitiveKeys as $sKey => $_) {
                        unset(
                            $row['cells'][$sKey],
                            $row['_cell_meta'][$sKey],
                            $row['_interactions'][$sKey],
                            $row['_component_props'][$sKey],
                        );
                    }
                }

                if ($embeddableAttachmentColumns !== [] || $nonEmbedAttachmentColumns !== []) {
                    $encodedRowKey = (string) ($row['_key'] ?? '');
                    $attService = $this->resolveAttachmentService();

                    foreach ($embeddableAttachmentColumns as $colKey => $meta) {
                        if (is_array($row['cells'][$colKey] ?? null)) {
                            $row['cells'][$colKey] = $attService->hardenCellValueForEmbed(
                                $row['cells'][$colKey],
                                $meta['column'],
                                $meta['cell'],
                                $config,
                                $table,
                                $encodedRowKey,
                                $request,
                            );
                        }
                    }

                    foreach ($nonEmbedAttachmentColumns as $colKey => $_) {
                        if (! is_array($row['cells'][$colKey] ?? null)) {
                            continue;
                        }

                        $cellVal = $row['cells'][$colKey];
                        $cellVal['can_upload'] = false;
                        $cellVal['can_delete'] = false;
                        $items = [];

                        if (is_array($cellVal['items'] ?? null)) {
                            foreach ($cellVal['items'] as $item) {
                                if (! is_array($item)) {
                                    continue;
                                }

                                $item['thumbnail_url'] = null;
                                $item['preview_url'] = null;
                                $item['download_url'] = null;
                                $item['can_preview'] = false;
                                $item['can_download'] = false;
                                $item['can_delete'] = false;
                                $items[] = $item;
                            }
                        }

                        $cellVal['items'] = $items;
                        $row['cells'][$colKey] = $cellVal;
                    }
                }

                if (! $allowComparisonInEmbeds && is_array($row['_cell_meta'] ?? null)) {
                    foreach ($row['_cell_meta'] as $metaColKey => $metaEntry) {
                        if (is_array($metaEntry)) {
                            unset($metaEntry['comparison']);

                            if ($metaEntry === []) {
                                unset($row['_cell_meta'][$metaColKey]);
                            } else {
                                $row['_cell_meta'][$metaColKey] = $metaEntry;
                            }
                        }
                    }
                }

                if (! $allowFxInEmbeds && is_array($row['_cell_meta'] ?? null)) {
                    foreach ($row['_cell_meta'] as $metaColKey => $metaEntry) {
                        if (is_array($metaEntry)) {
                            unset($metaEntry['fx']);

                            if ($metaEntry === []) {
                                unset($row['_cell_meta'][$metaColKey]);
                            } else {
                                $row['_cell_meta'][$metaColKey] = $metaEntry;
                            }
                        }
                    }
                }

                if (is_array($row['_component_props']['_row'] ?? null)) {
                    unset($row['_component_props']['_row']['detail']);

                    if ($row['_component_props']['_row'] === []) {
                        unset($row['_component_props']['_row']);
                    }
                }

                $row['_expandable'] = false;
                $row['_actions'] = [];
                $row['_bulk_actions'] = [];
                $row['_action_meta'] = [];
                $row['_interactions'] = [];
                $row['_selectable'] = false;
                $row['_unselectable_reason'] = null;
                $row['_selection_cohort'] = [];
                $row['_locked_by'] = null;
                $row['_ref'] = null;
                $row['_version'] = null;
                unset($row['_comments'], $row['_hygiene']);

                if (is_array($row['_tree'] ?? null)) {
                    $row['_tree']['can_reparent'] = false;

                    if (is_array($row['_tree']['rollups'] ?? null)) {
                        if ($treeView instanceof TreeGridView) {
                            $row['_tree']['rollups'] = $treeView->filterAuthorizedRollupValues(
                                $row['_tree']['rollups'],
                                $builder,
                                $request,
                                'embed',
                                $config,
                            );
                        }

                        if ($sensitiveRollupKeys !== []) {
                            foreach ($sensitiveRollupKeys as $sKey => $_) {
                                unset($row['_tree']['rollups'][$sKey]);
                            }
                        }

                        if ($row['_tree']['rollups'] === []) {
                            unset($row['_tree']['rollups']);
                        }
                    }
                }

                if (is_array($row['meta']['gantt'] ?? null)) {
                    $row['meta']['gantt']['can_reschedule'] = false;
                    $row['meta']['gantt']['can_resize'] = false;
                    $row['meta']['gantt']['can_reassign'] = false;
                }

                $cleanedRows[] = $row;
            }

            $payload['data'] = $cleanedRows;
        }

        if ($sensitiveKeys !== [] && is_array($payload['summaries'] ?? null)) {
            foreach ($sensitiveKeys as $sKey => $_) {
                unset($payload['summaries'][$sKey]);
            }
        }

        if (! $allowPivotInEmbeds) {
            unset($payload['pivot']);
        }

        if (! $allowComparisonInEmbeds || ! $allowFxInEmbeds) {
            if (is_array($payload['meta'] ?? null)) {
                if (! $allowComparisonInEmbeds) {
                    unset($payload['meta']['comparison']);
                }

                if (! $allowFxInEmbeds) {
                    unset($payload['meta']['fx']);
                }
            }

            if (is_array($payload['summaries'] ?? null)) {
                $payload['summaries'] = self::stripMetaFromSummaryMap(
                    $payload['summaries'],
                    stripComparison: ! $allowComparisonInEmbeds,
                    stripFx: ! $allowFxInEmbeds,
                );
            }

            if (is_array($payload['groups'] ?? null)) {
                $payload['groups'] = self::stripMetaFromGroups(
                    $payload['groups'],
                    stripComparison: ! $allowComparisonInEmbeds,
                    stripFx: ! $allowFxInEmbeds,
                );
            }
        }

        if ($sensitiveKeys !== [] && is_array($payload['groups'] ?? null)) {
            $payload['groups'] = self::stripSensitiveFromGroups($payload['groups'], $sensitiveKeys);
        }

        $hasEmbedCrossFilter = false;

        if (is_array($payload['charts'] ?? null)) {
            foreach ($payload['charts'] as $chartKey => $chartData) {
                $strKey = (string) $chartKey;
                $meta = is_array($chartData) && is_array($chartData['meta'] ?? null) ? $chartData['meta'] : [];
                $groupBy = is_string($meta['group_by'] ?? null) ? $meta['group_by'] : null;
                $aggCol = is_string($meta['aggregate_column'] ?? null) ? $meta['aggregate_column'] : null;

                if ($sensitiveAttributes !== [] && (
                    isset($sensitiveChartKeys[$strKey])
                    || isset($sensitiveKeys[$strKey])
                    || TableQueryEngine::matchesSensitiveTarget($groupBy, $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($aggCol, $sensitiveAttributes)
                )) {
                    unset($payload['charts'][$chartKey]);

                    continue;
                }

                if (! is_array($chartData)) {
                    continue;
                }

                if (! $allowFxInEmbeds && is_array($chartData['meta'] ?? null)) {
                    unset($chartData['meta']['fx_normalized']);
                }

                $crossFilterValid = false;

                if (is_array($chartData['meta']['cross_filter'] ?? null)) {
                    $cfKey = (string) ($chartData['meta']['cross_filter']['filter_key'] ?? '');

                    if ($cfKey !== '' && isset($embedVisibleFilterKeys[$cfKey])) {
                        $crossFilterValid = true;
                        $hasEmbedCrossFilter = true;
                    } else {
                        unset($chartData['meta']['cross_filter']);
                        $chartData = self::stripChartPointFilterValues($chartData);
                    }
                }

                if (! $crossFilterValid) {
                    $chartData = self::stripChartPointFilterValues($chartData);
                }

                if (is_array($chartData['meta']['series_cross_filter'] ?? null)) {
                    $scfKey = (string) ($chartData['meta']['series_cross_filter']['filter_key'] ?? '');

                    if ($scfKey !== '' && isset($embedVisibleFilterKeys[$scfKey])) {
                        $hasEmbedCrossFilter = true;
                    } else {
                        unset($chartData['meta']['series_cross_filter']);
                    }
                }

                $payload['charts'][$chartKey] = $chartData;
            }
        }

        if (is_array($payload['schema'] ?? null) && is_array($payload['schema']['capabilities'] ?? null)) {
            $payload['schema']['capabilities']['chart_cross_filter'] = $hasEmbedCrossFilter;
            $payload['schema_hash'] = hash('sha256', json_encode($payload['schema'], JSON_THROW_ON_ERROR));
        }

        if (is_array($payload['dynamic'] ?? null)) {
            $payload['dynamic']['views'] = [];
            $payload['dynamic']['client_storage_scope'] = null;
            $payload['dynamic']['deep_link'] = null;
            $payload['dynamic']['tab_counts'] = $payload['dynamic']['tab_counts'] ?? [];
            unset($payload['dynamic']['saved_views'], $payload['dynamic']['export_quota'], $payload['dynamic']['hygiene']);

            if (is_array($payload['dynamic']['prefill'] ?? null)) {
                $rowsPrefilled = ($payload['dynamic']['prefill']['rows_prefilled'] ?? false) === true;
                $payload['dynamic']['prefill'] = $rowsPrefilled
                    ? [
                        'selected_keys' => [],
                        'selection_cohort' => null,
                        'quick_create' => [],
                        'draft_edits' => [],
                        'rows_prefilled' => true,
                    ]
                    : null;
            }

            if ($sensitiveKeys !== [] && is_array($payload['dynamic']['preferences']['columns'] ?? null)) {
                $cols = $payload['dynamic']['preferences']['columns'];

                if (is_array($cols['visible'] ?? null)) {
                    $cols['visible'] = array_values(array_filter(
                        $cols['visible'],
                        static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                    ));
                }

                if (is_array($cols['order'] ?? null)) {
                    $cols['order'] = array_values(array_filter(
                        $cols['order'],
                        static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                    ));
                }

                if (is_array($cols['pinned'] ?? null)) {
                    foreach (['left', 'right'] as $side) {
                        if (is_array($cols['pinned'][$side] ?? null)) {
                            $cols['pinned'][$side] = array_values(array_filter(
                                $cols['pinned'][$side],
                                static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                            ));
                        }
                    }
                }

                if (is_array($cols['widths'] ?? null)) {
                    foreach ($sensitiveKeys as $sKey => $_) {
                        unset($cols['widths'][$sKey]);
                    }
                }

                $payload['dynamic']['preferences']['columns'] = $cols;
            }

            if (is_array($payload['dynamic']['preferences'] ?? null)) {
                unset($payload['dynamic']['preferences']['formatting_rules']);
            }
        }

        if (is_array($payload['detail']['sections'] ?? null)) {
            $payload['detail']['sections'] = $this->stripChangeHistoryDetailSections($payload['detail']['sections']);
        }

        $payload['endpoints'] = [
            'page' => null,
            'get' => $embedGetUrl ?? '',
            'set' => null,
            'action' => null,
            'action_preview' => null,
            'action_modal' => null,
            'action_status' => null,
            'export' => null,
            'import_template' => null,
            'import_preview' => null,
            'import' => null,
            'import_profiles' => null,
            'filter_options' => null,
            'row_details' => null,
            'comments' => null,
            'comment_mentions' => null,
            'tree_children' => null,
            'reveal' => null,
            'reveal_copy' => null,
            'scoped' => null,
            'ai_route' => null,
            'attachments' => null,
            'attachments_upload' => null,
            'attachments_delete' => null,
            'ai_query' => null,
            'ai_compound' => null,
            'ai_chart_resolve' => null,
            'ai_summarize' => null,
            'ai_import_assist' => null,
            'ai_action_propose' => null,
            'ai_action_items' => null,
            'ai_batch_edits' => null,
            'ai_conditional_formatting' => null,
            'ai_formula' => null,
            'ai_saved_views' => null,
            'ai_quick_create' => null,
            'ai_investigate' => null,
            'ai_what_if' => null,
            'ai_impact_preview' => null,
            'ai_approval_triage' => null,
            'ai_diagnose' => null,
            'ai_prompts' => null,
            'ai_prompt_item' => null,
            'ai_feedback' => null,
            'row_history' => null,
            'row_history_snapshot' => null,
            'row_history_revert' => null,
            'frozen_snapshots' => null,
            'feeds' => null,
            'portals' => null,
            'portal_logout' => null,
            'hygiene' => null,
            'hygiene_scan' => null,
            'hygiene_duplicate_dismiss' => null,
        ];

        return $payload;
    }

    /**
     * Strictly capability-allowlist a payload for an isolated partner portal session.
     *
     * Separate from stripPayloadForEmbed(); never weakens public read-only embed stripping.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|null>  $portalEndpoints
     * @return array<string, mixed>
     */
    public static function stripPayloadForPartnerPortal(
        array $payload,
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $portalConfig,
        Request $request,
        array $portalEndpoints,
        ?TableBuilder $builder = null,
    ): array {
        $allowedColumns = array_values(array_intersect(
            $grant->allowedColumns,
            $portalConfig->getAllowedColumns(),
        ));
        $allowedColumnSet = array_fill_keys($allowedColumns, true);

        $allowedEditableColumns = array_values(array_intersect(
            $grant->allowedEditableColumns,
            $portalConfig->getAllowedEditableColumns(),
            $allowedColumns,
        ));
        $allowedEditableSet = array_fill_keys($allowedEditableColumns, true);

        $allowedActions = array_values(array_intersect(
            $grant->allowedActions,
            $portalConfig->getAllowedActions(),
        ));
        $allowedActionSet = array_fill_keys($allowedActions, true);

        $allowBulkActions = $portalConfig->allowsBulkActions() && $allowedActions !== [];
        $allowAttView = $grant->allowAttachmentsView && $portalConfig->allowsAttachmentsView();
        $allowAttUpload = $grant->allowAttachmentsUpload && $portalConfig->allowsAttachmentsUpload();
        $allowAttDelete = $grant->allowAttachmentsDelete && $portalConfig->allowsAttachmentsDelete();
        $allowAttAny = $allowAttView || $allowAttUpload || $allowAttDelete;

        $allowCommentsView = $grant->allowCommentsView && $portalConfig->allowsCommentsView();
        $allowCommentsCreate = $grant->allowCommentsCreate && $portalConfig->allowsCommentsCreate();
        $allowCommentsAny = $allowCommentsView || $allowCommentsCreate;

        $allowedExportFormats = ($grant->allowExports && $portalConfig->allowsExports())
            ? array_values(array_intersect(
                array_map('strtolower', $grant->allowedExportFormats),
                array_map('strtolower', $portalConfig->getAllowedExportFormats()),
            ))
            : [];
        $allowExports = $allowedExportFormats !== [];

        $sensitiveKeys = [];
        $sensitiveAttributes = [];
        $scopeTargets = [];
        $filtersByKey = [];
        $groupsByKey = [];
        $tabsByKey = [];
        $blockedActionKeys = [];

        foreach ($portalConfig->getScopeColumns() as $scopeKey => $scopeCol) {
            $scopeTargets[$scopeKey] = true;
            $scopeTargets[$scopeCol] = true;
        }

        if ($builder === null && $grant->tableClass !== '' && class_exists($grant->tableClass) && is_subclass_of($grant->tableClass, AbstractTable::class)) {
            /** @var AbstractTable<mixed> $tableInstance */
            $tableInstance = Container::getInstance()->make($grant->tableClass);
            $tableInstance = $tableInstance->withContext(TableContext::fromRequest($request));
            $tableConfig = $tableInstance->resolveConfig();
            $builder = TableBuilder::resolve($tableInstance, $tableConfig, $request);
        }

        if ($builder !== null) {
            $targets = self::resolvePortalSensitiveTargets($builder);
            $sensitiveKeys = $targets['keys'];
            $sensitiveAttributes = $targets['attributes'];

            foreach ($builder->filters() as $filterObj) {
                $filtersByKey[$filterObj->getKey()] = $filterObj;
            }

            foreach ($builder->groupByOptions() as $groupObj) {
                if ($groupObj instanceof RowGroup) {
                    $groupsByKey[$groupObj->getKey()] = $groupObj;
                }
            }

            foreach ($builder->tabs() as $tabObj) {
                $tabsByKey[$tabObj->getKey()] = $tabObj;
            }

            $blockedActionKeys = self::resolvePortalBlockedActionKeys($builder, $allowBulkActions);
        }

        if (is_array($payload['schema']['columns'] ?? null)) {
            foreach ($payload['schema']['columns'] as $colEntry) {
                if (! is_array($colEntry)) {
                    continue;
                }

                $colKey = (string) ($colEntry['key'] ?? '');

                if ($colKey !== '' && (
                    ($colEntry['sensitive'] ?? false) === true
                    || ($colEntry['component']['name'] ?? null) === 'tabula:masked-text'
                )) {
                    $sensitiveKeys[$colKey] = true;
                    $sensitiveAttributes[$colKey] = true;
                }
            }
        }

        foreach ($sensitiveKeys as $sKey => $_) {
            unset($allowedColumnSet[$sKey], $allowedEditableSet[$sKey]);
        }

        foreach ($blockedActionKeys as $blockedKey => $_) {
            unset($allowedActionSet[$blockedKey]);
        }

        $portalAttBase = is_string($portalEndpoints['attachments'] ?? null) && $portalEndpoints['attachments'] !== ''
            ? (strstr($portalEndpoints['attachments'], '/{', true) ?: $portalEndpoints['attachments'])
            : null;

        $hasAllowedRowActions = false;
        $hasAllowedBulkActions = false;

        if (is_array($payload['schema'] ?? null)) {
            $schema = $payload['schema'];

            if (is_array($schema['columns'] ?? null)) {
                $cleanedColumns = [];

                foreach ($schema['columns'] as $colSchema) {
                    if (! is_array($colSchema)) {
                        continue;
                    }

                    $colKey = (string) ($colSchema['key'] ?? '');

                    if ($colKey === '' || ! isset($allowedColumnSet[$colKey]) || isset($sensitiveKeys[$colKey])) {
                        continue;
                    }

                    if (($colSchema['component']['name'] ?? null) === 'tabula:masked-text') {
                        continue;
                    }

                    unset($colSchema['comparison']);

                    if (is_array($colSchema['component']['props'] ?? null)) {
                        unset($colSchema['component']['props']['break_glass']);

                        if (($colSchema['component']['name'] ?? null) === 'tabula:attachment') {
                            $colSchema['component']['props']['allow_upload'] = $allowAttUpload && (bool) ($colSchema['component']['props']['allow_upload'] ?? false);
                            $colSchema['component']['props']['allow_delete'] = $allowAttDelete && (bool) ($colSchema['component']['props']['allow_delete'] ?? false);
                            $colSchema['component']['props']['allow_download'] = $allowAttView && (bool) ($colSchema['component']['props']['allow_download'] ?? false);
                            $colSchema['component']['props']['show_thumbnails'] = $allowAttView && (bool) ($colSchema['component']['props']['show_thumbnails'] ?? false);
                        }
                    }

                    if (! isset($allowedEditableSet[$colKey])) {
                        if (is_array($colSchema['component'] ?? null)) {
                            $colSchema['component']['interactions'] = [];
                        }
                    } elseif (is_array($colSchema['component']['interactions'] ?? null)) {
                        $colSchema['component']['interactions'] = array_values(array_filter(
                            $colSchema['component']['interactions'],
                            static function (mixed $interaction): bool {
                                $name = is_array($interaction) ? (string) ($interaction['name'] ?? '') : (is_string($interaction) ? $interaction : '');

                                return $name !== '' && $name !== 'reveal' && $name !== 'break_glass_reveal';
                            },
                        ));
                    }

                    $cleanedColumns[] = $colSchema;
                }

                $schema['columns'] = $cleanedColumns;
            }

            if (is_array($schema['column_groups'] ?? null)) {
                $cleanedGroups = [];

                foreach ($schema['column_groups'] as $group) {
                    if (! is_array($group)) {
                        continue;
                    }

                    $groupCols = array_values(array_filter(
                        (array) ($group['columns'] ?? []),
                        static fn (mixed $k): bool => isset($allowedColumnSet[(string) $k]),
                    ));

                    if ($groupCols !== []) {
                        $group['columns'] = $groupCols;
                        $cleanedGroups[] = $group;
                    }
                }

                $schema['column_groups'] = $cleanedGroups;
            }

            if (is_array($schema['column_sets'] ?? null)) {
                $cleanedSets = [];

                foreach ($schema['column_sets'] as $set) {
                    if (! is_array($set)) {
                        continue;
                    }

                    $setCols = array_values(array_filter(
                        (array) ($set['columns'] ?? []),
                        static fn (mixed $k): bool => isset($allowedColumnSet[(string) $k]),
                    ));

                    if ($setCols !== []) {
                        $set['columns'] = $setCols;
                        $cleanedSets[] = $set;
                    }
                }

                $schema['column_sets'] = $cleanedSets;
            }

            if (is_array($schema['group_by_options'] ?? null)) {
                $schema['group_by_options'] = array_values(array_filter(
                    $schema['group_by_options'],
                    static function (mixed $opt) use ($groupsByKey, $allowedColumnSet, $sensitiveAttributes): bool {
                        if (! is_array($opt)) {
                            return false;
                        }

                        $optKey = (string) ($opt['key'] ?? '');
                        $groupObj = $groupsByKey[$optKey] ?? null;

                        if ($groupObj !== null) {
                            $col = $groupObj->getColumn();

                            return isset($allowedColumnSet[$col])
                                && ! TableQueryEngine::matchesSensitiveTarget($optKey, $sensitiveAttributes)
                                && ! TableQueryEngine::matchesSensitiveTarget($col, $sensitiveAttributes)
                                && ! TableQueryEngine::matchesSensitiveTarget($groupObj->getJsonPath(), $sensitiveAttributes);
                        }

                        return $optKey !== ''
                            && isset($allowedColumnSet[$optKey])
                            && ! TableQueryEngine::matchesSensitiveTarget($optKey, $sensitiveAttributes);
                    },
                ));
            }

            if (is_array($schema['filters'] ?? null)) {
                $cleanedFilters = [];

                foreach ($schema['filters'] as $filterSchema) {
                    if (! is_array($filterSchema)) {
                        continue;
                    }

                    $fKey = (string) ($filterSchema['key'] ?? '');
                    $filterObj = $filtersByKey[$fKey] ?? null;

                    if ($filterObj instanceof CommentsFilter && ! $allowCommentsAny) {
                        continue;
                    }

                    if ($filterObj instanceof QueryBuilderFilter) {
                        $safeFields = [];

                        foreach ($filterObj->getFields() as $field) {
                            $fieldCol = $field->getColumn() ?? $field->getKey();

                            if (isset($scopeTargets[$field->getKey()]) || isset($scopeTargets[$fieldCol])) {
                                continue;
                            }

                            if (! isset($allowedColumnSet[$field->getKey()]) && ! isset($allowedColumnSet[$fieldCol])) {
                                continue;
                            }

                            if (TableQueryEngine::matchesSensitiveTarget($field->getKey(), $sensitiveAttributes)
                                || TableQueryEngine::matchesSensitiveTarget($field->getColumn(), $sensitiveAttributes)
                                || TableQueryEngine::matchesSensitiveTarget($field->getJsonPath(), $sensitiveAttributes)) {
                                continue;
                            }

                            $safeFields[$field->getKey()] = true;
                        }

                        if (is_array($filterSchema['meta']['fields'] ?? null)) {
                            $filterSchema['meta']['fields'] = array_values(array_filter(
                                $filterSchema['meta']['fields'],
                                static fn (mixed $f): bool => is_array($f) && isset($safeFields[(string) ($f['key'] ?? '')]),
                            ));
                        }

                        if (! is_array($filterSchema['meta']['fields'] ?? null) || $filterSchema['meta']['fields'] === []) {
                            continue;
                        }

                        $cleanedFilters[] = $filterSchema;

                        continue;
                    }

                    if (isset($scopeTargets[$fKey]) || TableQueryEngine::matchesSensitiveTarget($fKey, $sensitiveAttributes)) {
                        continue;
                    }

                    if ($filterObj !== null) {
                        $fCol = $filterObj->getColumn();

                        if (($fCol !== null && isset($scopeTargets[$fCol]))
                            || TableQueryEngine::matchesSensitiveTarget($fCol, $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($filterObj->getJsonPath(), $sensitiveAttributes)) {
                            continue;
                        }

                        if (! isset($allowedColumnSet[$fKey]) && ($fCol === null || ! isset($allowedColumnSet[$fCol]))) {
                            continue;
                        }
                    } elseif (! isset($allowedColumnSet[$fKey])) {
                        continue;
                    }

                    $cleanedFilters[] = $filterSchema;
                }

                $schema['filters'] = $cleanedFilters;
            }

            if (is_array($schema['tabs'] ?? null)) {
                $schema['tabs'] = array_values(array_filter(
                    $schema['tabs'],
                    static function (mixed $tabSchema) use ($tabsByKey, $scopeTargets, $allowedColumnSet, $sensitiveAttributes): bool {
                        if (! is_array($tabSchema)) {
                            return false;
                        }

                        $tabKey = (string) ($tabSchema['key'] ?? '');
                        $tabObj = $tabsByKey[$tabKey] ?? null;

                        if ($tabObj !== null) {
                            $matchCol = $tabObj->getMatchColumn();

                            if ($matchCol !== null) {
                                return ! isset($scopeTargets[$matchCol])
                                    && isset($allowedColumnSet[$matchCol])
                                    && ! TableQueryEngine::matchesSensitiveTarget($matchCol, $sensitiveAttributes);
                            }

                            return false;
                        }

                        return false;
                    },
                ));
            }

            if (is_array($schema['filter_presets'] ?? null)) {
                $schema['filter_presets'] = [];
            }

            $schema['row_actions'] = self::filterPortalActionsSchema(
                is_array($schema['row_actions'] ?? null) ? $schema['row_actions'] : [],
                $allowedActionSet,
            );
            $hasAllowedRowActions = $schema['row_actions'] !== [];

            if (! $hasAllowedRowActions) {
                $schema['row_actions_menu'] = [
                    'enabled' => false,
                    'label' => null,
                    'trigger_style' => 'ellipsis',
                ];
            }

            $schema['bulk_actions'] = $allowBulkActions
                ? self::filterPortalActionsSchema(
                    is_array($schema['bulk_actions'] ?? null) ? $schema['bulk_actions'] : [],
                    $allowedActionSet,
                )
                : [];
            $hasAllowedBulkActions = $schema['bulk_actions'] !== [];

            $schema['header_actions'] = self::filterPortalActionsSchema(
                is_array($schema['header_actions'] ?? null) ? $schema['header_actions'] : [],
                $allowedActionSet,
            );

            $schema['selection'] = [
                'enabled' => $hasAllowedBulkActions,
                'select_all_matching' => false,
                'pin_selected_rows' => false,
                'summaries' => [],
                'match_columns' => [],
                'match_reason' => null,
            ];

            if ($allowExports && is_array($schema['exports'] ?? null)) {
                $exportSchema = $schema['exports'];
                $exportFormats = [];

                if (is_array($exportSchema['formats'] ?? null)) {
                    foreach ($exportSchema['formats'] as $entry) {
                        $fmt = is_array($entry)
                            ? strtolower((string) ($entry['key'] ?? $entry['value'] ?? ''))
                            : strtolower((string) $entry);

                        if ($fmt === '' || ! in_array($fmt, $allowedExportFormats, true)) {
                            continue;
                        }

                        $exportFormats[] = is_array($entry) && isset($entry['key'], $entry['label'])
                            ? ['key' => $fmt, 'label' => (string) $entry['label']]
                            : ExportConfig::make()->formats([$fmt])->toFormatsSchema()[0];
                    }
                } else {
                    $exportFormats = ExportConfig::make()->formats($allowedExportFormats)->toFormatsSchema();
                }

                if ($exportFormats === []) {
                    $schema['exports'] = null;
                    $allowExports = false;
                } else {
                    $exportSchema['formats'] = $exportFormats;
                    $exportSchema['allow_column_selection'] = false;
                    $exportSchema['allow_scope_selection'] = false;
                    unset(
                        $exportSchema['governance'],
                        $exportSchema['schedules'],
                        $exportSchema['default_format'],
                        $exportSchema['allow_async'],
                        $exportSchema['allow_scheduled'],
                    );

                    if (! in_array('pdf', $allowedExportFormats, true)) {
                        unset($exportSchema['pdf']);
                    } elseif (! isset($exportSchema['pdf'])) {
                        $pdfFallback = ExportConfig::make()->formats(['pdf'])->toSchema($request);
                        if (isset($pdfFallback['pdf'])) {
                            $exportSchema['pdf'] = $pdfFallback['pdf'];
                        }
                    }

                    $schema['exports'] = $exportSchema;
                }
            } elseif ($allowExports) {
                $schema['exports'] = ExportConfig::make()
                    ->formats($allowedExportFormats)
                    ->allowColumnSelection(false)
                    ->allowScopeSelection(false)
                    ->toSchema($request);
            } else {
                $schema['exports'] = null;
            }

            if ($allowCommentsAny && is_array($schema['comments'] ?? null)) {
                $commentsSchema = $schema['comments'];
                $commentsSchema['mentions_enabled'] = false;
                $commentsSchema['can_create'] = $allowCommentsCreate;
                $commentsSchema['can_resolve'] = false;
                $commentsSchema['can_moderate'] = false;
                $commentsSchema['commentable_columns'] = array_values(array_filter(
                    is_array($commentsSchema['commentable_columns'] ?? null) ? $commentsSchema['commentable_columns'] : [],
                    static fn (mixed $col): bool => isset($allowedColumnSet[(string) $col]),
                ));
                $schema['comments'] = $commentsSchema;
            } else {
                $schema['comments'] = null;
            }

            if (is_array($schema['row_component'] ?? null)) {
                $schema['row_component']['interactions'] = [];
            }

            if (is_array($schema['view_modes'] ?? null)) {
                $tableModes = array_values(array_filter(
                    $schema['view_modes'],
                    static fn (mixed $mode): bool => is_array($mode) && ($mode['key'] ?? null) === 'table',
                ));
                $schema['view_modes'] = $tableModes !== []
                    ? [$tableModes[0]]
                    : [[
                        'key' => 'table',
                        'label' => 'Table',
                        'component' => 'tabula:view-table',
                        'icon' => null,
                        'default' => true,
                        'props' => [],
                    ]];
            }

            $schema['charts_enabled'] = false;
            $schema['quick_create'] = null;
            $schema['imports'] = null;
            $schema['scheduled_reports'] = null;
            $schema['alerts'] = null;
            $schema['locking'] = null;
            $schema['broadcast'] = null;
            $schema['command_palette'] = false;
            $schema['conditional_formatting'] = null;
            $schema['ai'] = null;
            $schema['change_history'] = null;
            $schema['frozen_snapshots'] = null;
            $schema['period_comparison'] = null;
            $schema['fx'] = null;
            $schema['feeds'] = null;
            $schema['partner_portal'] = $portalConfig->toSchema($grant);
            unset($schema['formulas'], $schema['hygiene']);

            if ($allowedEditableSet === []) {
                unset($schema['batch_editing']);
            }

            if (is_array($schema['capabilities'] ?? null)) {
                $origCaps = $schema['capabilities'];

                foreach (array_keys($origCaps) as $capKey) {
                    if (is_string($capKey) && str_starts_with($capKey, 'ai_')) {
                        $origCaps[$capKey] = false;
                    }
                }

                $batchEditingAllowed = $allowedEditableSet !== [] && (bool) ($origCaps['batch_cell_editing'] ?? false);

                if (! $batchEditingAllowed) {
                    unset($schema['batch_editing']);
                }

                $portalCaps = [
                    'row_expanding' => false,
                    'row_selection' => $hasAllowedBulkActions,
                    'select_all_matching' => false,
                    'selection_summaries' => false,
                    'saved_views' => false,
                    'shared_views' => false,
                    'component_interactions' => $allowedEditableSet !== [],
                    'break_glass_reveal' => false,
                    'precognition' => false,
                    'batch_cell_editing' => $batchEditingAllowed,
                    'row_pinning' => false,
                    'context_menu' => false,
                    'command_palette' => false,
                    'conditional_formatting' => false,
                    'comments' => $allowCommentsAny,
                    'exports' => $allowExports,
                    'imports' => false,
                    'import_mapping_profiles' => false,
                    'scheduled_reports' => false,
                    'table_alerts' => false,
                    'printable' => false,
                    'reorderable' => false,
                    'record_merge' => false,
                    'shareable_snapshots' => false,
                    'frozen_snapshots' => false,
                    'public_embed' => false,
                    'embed_read_only' => false,
                    'feeds' => false,
                    'partner_portal' => true,
                    'attachments' => $allowAttAny,
                    'attachments_upload' => $allowAttUpload,
                    'attachments_delete' => $allowAttDelete,
                    'period_comparison' => false,
                    'multi_level_grouping' => false,
                    'pivot_view' => false,
                    'chart_cross_filter' => false,
                    'fx_normalization' => false,
                    'range_selection' => false,
                    'fill_handle' => false,
                    'multi_cell_paste' => false,
                    'find_replace' => false,
                    'find_replace_edit' => false,
                    'data_hygiene' => false,
                    'duplicate_detection' => false,
                    'change_history' => false,
                ];

                if (array_key_exists('formula_columns_manage', $origCaps)) {
                    $portalCaps['formula_columns_manage'] = false;
                }

                $schema['capabilities'] = array_merge($origCaps, $portalCaps);
            }

            $schema['max_group_levels'] = 1;
            $payload['schema'] = $schema;
            $payload['schema_hash'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));
        }

        if (is_array($payload['data'] ?? null)) {
            $portalContext = new PartnerPortalContext(grant: $grant, config: $portalConfig);
            $cleanedRows = [];

            foreach ($payload['data'] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $cleanedRows[] = self::sanitizeRowForPartnerPortal(
                    row: $row,
                    portal: $portalContext,
                    allowedColumnSet: $allowedColumnSet,
                    allowedEditableSet: $allowedEditableSet,
                    allowedActionSet: $allowedActionSet,
                    sensitiveKeys: $sensitiveKeys,
                    portalAttBase: $portalAttBase,
                    blockedActionKeys: $blockedActionKeys,
                );
            }

            $payload['data'] = $cleanedRows;
        }

        if (is_array($payload['summaries'] ?? null)) {
            $filteredSummaries = array_intersect_key($payload['summaries'], $allowedColumnSet);
            $payload['summaries'] = self::stripMetaFromSummaryMap($filteredSummaries, stripComparison: true, stripFx: true);
        }

        if (is_array($payload['groups'] ?? null)) {
            $payload['groups'] = self::filterPortalGroups($payload['groups'], $allowedColumnSet);
        }

        $payload['charts'] = [];
        unset($payload['pivot']);
        $payload['debug'] = null;

        if (is_array($payload['meta'] ?? null)) {
            unset($payload['meta']['comparison'], $payload['meta']['fx']);
        }

        if (is_array($payload['dynamic'] ?? null)) {
            $payload['dynamic']['tab_counts'] = [];
            $payload['dynamic']['views'] = [];
            $payload['dynamic']['client_storage_scope'] = null;
            $payload['dynamic']['deep_link'] = null;
            $payload['dynamic']['prefill'] = null;
            unset(
                $payload['dynamic']['saved_views'],
                $payload['dynamic']['export_quota'],
                $payload['dynamic']['hygiene'],
            );

            if (is_array($payload['dynamic']['preferences']['columns'] ?? null)) {
                $cols = $payload['dynamic']['preferences']['columns'];

                if (is_array($cols['visible'] ?? null)) {
                    $cols['visible'] = array_values(array_filter(
                        $cols['visible'],
                        static fn (mixed $k): bool => isset($allowedColumnSet[(string) $k]),
                    ));
                }

                if (is_array($cols['order'] ?? null)) {
                    $cols['order'] = array_values(array_filter(
                        $cols['order'],
                        static fn (mixed $k): bool => isset($allowedColumnSet[(string) $k]),
                    ));
                }

                if (is_array($cols['pinned'] ?? null)) {
                    foreach (['left', 'right'] as $side) {
                        if (is_array($cols['pinned'][$side] ?? null)) {
                            $cols['pinned'][$side] = array_values(array_filter(
                                $cols['pinned'][$side],
                                static fn (mixed $k): bool => isset($allowedColumnSet[(string) $k]),
                            ));
                        }
                    }
                }

                if (is_array($cols['widths'] ?? null)) {
                    $cols['widths'] = array_intersect_key($cols['widths'], $allowedColumnSet);
                }

                $payload['dynamic']['preferences']['columns'] = $cols;
            }

            if (is_array($payload['dynamic']['preferences'] ?? null)) {
                unset($payload['dynamic']['preferences']['formatting_rules']);
            }
        }

        if (is_array($payload['detail']['sections'] ?? null)) {
            $payload['detail']['sections'] = [];
        }

        $hasSet = $allowedEditableSet !== [] || $allowCommentsAny;
        $hasActions = $allowedActionSet !== [];

        $payload['endpoints'] = [
            'page' => null,
            'get' => is_string($portalEndpoints['get'] ?? null) ? $portalEndpoints['get'] : '',
            'set' => ($hasSet && is_string($portalEndpoints['set'] ?? null)) ? $portalEndpoints['set'] : null,
            'action' => ($hasActions && is_string($portalEndpoints['action'] ?? null)) ? $portalEndpoints['action'] : null,
            'action_preview' => null,
            'action_modal' => ($hasActions && is_string($portalEndpoints['action_modal'] ?? null)) ? $portalEndpoints['action_modal'] : null,
            'action_status' => null,
            'export' => ($allowExports && is_string($portalEndpoints['export'] ?? null)) ? $portalEndpoints['export'] : null,
            'import_template' => null,
            'import_preview' => null,
            'import' => null,
            'import_profiles' => null,
            'filter_options' => null,
            'row_details' => null,
            'comments' => ($allowCommentsView && is_string($portalEndpoints['comments'] ?? null)) ? $portalEndpoints['comments'] : null,
            'comment_mentions' => null,
            'tree_children' => null,
            'reveal' => null,
            'reveal_copy' => null,
            'scoped' => null,
            'ai_route' => null,
            'attachments' => ($allowAttView && is_string($portalEndpoints['attachments'] ?? null)) ? $portalEndpoints['attachments'] : null,
            'attachments_upload' => ($allowAttUpload && is_string($portalEndpoints['attachments_upload'] ?? null)) ? $portalEndpoints['attachments_upload'] : null,
            'attachments_delete' => ($allowAttDelete && is_string($portalEndpoints['attachments_delete'] ?? null)) ? $portalEndpoints['attachments_delete'] : null,
            'ai_query' => null,
            'ai_compound' => null,
            'ai_chart_resolve' => null,
            'ai_summarize' => null,
            'ai_import_assist' => null,
            'ai_action_propose' => null,
            'ai_action_items' => null,
            'ai_batch_edits' => null,
            'ai_conditional_formatting' => null,
            'ai_formula' => null,
            'ai_saved_views' => null,
            'ai_quick_create' => null,
            'ai_investigate' => null,
            'ai_what_if' => null,
            'ai_impact_preview' => null,
            'ai_approval_triage' => null,
            'ai_diagnose' => null,
            'ai_prompts' => null,
            'ai_prompt_item' => null,
            'ai_feedback' => null,
            'row_history' => null,
            'row_history_snapshot' => null,
            'row_history_revert' => null,
            'frozen_snapshots' => null,
            'feeds' => null,
            'portals' => null,
            'portal_logout' => is_string($portalEndpoints['portal_logout'] ?? null) ? $portalEndpoints['portal_logout'] : null,
            'hygiene' => null,
            'hygiene_scan' => null,
            'hygiene_duplicate_dismiss' => null,
        ];

        return $payload;
    }

    /**
     * Strictly strip a single serialized row array for an isolated partner portal response.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, bool>|null  $allowedColumnSet
     * @param  array<string, bool>|null  $allowedEditableSet
     * @param  array<string, bool>|null  $allowedActionSet
     * @param  array<string, true>|null  $sensitiveKeys
     * @param  array<string, true>|null  $blockedActionKeys
     * @return array<string, mixed>
     */
    public static function sanitizeRowForPartnerPortal(
        array $row,
        PartnerPortalContext $portal,
        ?array $allowedColumnSet = null,
        ?array $allowedEditableSet = null,
        ?array $allowedActionSet = null,
        ?array $sensitiveKeys = null,
        ?string $portalAttBase = null,
        ?TableBuilder $builder = null,
        ?array $blockedActionKeys = null,
    ): array {
        $grant = $portal->grant;
        $portalConfig = $portal->config;

        if ($allowedColumnSet === null) {
            $cols = $portalConfig !== null
                ? array_values(array_intersect($grant->allowedColumns, $portalConfig->getAllowedColumns()))
                : $grant->allowedColumns;
            $allowedColumnSet = array_fill_keys($cols, true);
        }

        if ($sensitiveKeys === null && $builder !== null) {
            $sensitiveKeys = self::resolvePortalSensitiveTargets($builder)['keys'];
        }

        if ($sensitiveKeys !== null && $sensitiveKeys !== []) {
            foreach ($sensitiveKeys as $sKey => $_) {
                unset($allowedColumnSet[$sKey]);
            }
        }

        if ($allowedEditableSet === null) {
            $editable = $portalConfig !== null
                ? array_values(array_intersect($grant->allowedEditableColumns, $portalConfig->getAllowedEditableColumns(), array_keys($allowedColumnSet)))
                : array_values(array_intersect($grant->allowedEditableColumns, array_keys($allowedColumnSet)));
            $allowedEditableSet = array_fill_keys($editable, true);
        } elseif ($sensitiveKeys !== null && $sensitiveKeys !== []) {
            foreach ($sensitiveKeys as $sKey => $_) {
                unset($allowedEditableSet[$sKey]);
            }
        }

        $allowBulkActions = $portal->allowsBulkActions();

        if ($blockedActionKeys === null && $builder !== null) {
            $blockedActionKeys = self::resolvePortalBlockedActionKeys($builder, $allowBulkActions);
        }

        if ($allowedActionSet === null) {
            $actions = $portalConfig !== null
                ? array_values(array_intersect($grant->allowedActions, $portalConfig->getAllowedActions()))
                : $grant->allowedActions;
            $allowedActionSet = array_fill_keys($actions, true);
        }

        if ($blockedActionKeys !== null && $blockedActionKeys !== []) {
            foreach ($blockedActionKeys as $blockedKey => $_) {
                unset($allowedActionSet[$blockedKey]);
            }
        }

        $allowAttView = $portal->allowsAttachmentsView();
        $allowAttUpload = $portal->allowsAttachmentsUpload();
        $allowAttDelete = $portal->allowsAttachmentsDelete();
        $allowCommentsView = $portal->allowsCommentsView();

        if (is_array($row['cells'] ?? null)) {
            $row['cells'] = array_intersect_key($row['cells'], $allowedColumnSet);

            foreach ($row['cells'] as $colKey => $cellVal) {
                if (! is_array($cellVal) || ! array_key_exists('items', $cellVal)) {
                    continue;
                }

                $cellVal['can_upload'] = $allowAttUpload && (bool) ($cellVal['can_upload'] ?? false);
                $cellVal['can_delete'] = $allowAttDelete && (bool) ($cellVal['can_delete'] ?? false);

                if (is_array($cellVal['items'])) {
                    $items = [];

                    foreach ($cellVal['items'] as $item) {
                        if (! is_array($item)) {
                            continue;
                        }

                        if (! $allowAttView) {
                            $item['thumbnail_url'] = null;
                            $item['preview_url'] = null;
                            $item['download_url'] = null;
                            $item['can_preview'] = false;
                            $item['can_download'] = false;
                            $item['can_delete'] = false;
                        } else {
                            foreach (['thumbnail_url', 'preview_url', 'download_url'] as $urlField) {
                                $urlVal = $item[$urlField] ?? null;

                                if (! is_string($urlVal) || $portalAttBase === null || ! str_starts_with($urlVal, $portalAttBase.'/')) {
                                    $item[$urlField] = null;
                                }
                            }

                            $item['can_preview'] = $item['preview_url'] !== null && (bool) ($item['can_preview'] ?? false);
                            $item['can_download'] = $item['download_url'] !== null && (bool) ($item['can_download'] ?? false);
                            $item['can_delete'] = $allowAttDelete && (bool) ($item['can_delete'] ?? false);
                        }

                        $items[] = $item;
                    }

                    $cellVal['items'] = $items;
                }

                $row['cells'][$colKey] = $cellVal;
            }
        }

        if (is_array($row['_cell_meta'] ?? null)) {
            $cleanedCellMeta = [];

            foreach ($row['_cell_meta'] as $metaColKey => $metaEntry) {
                if (! isset($allowedColumnSet[$metaColKey]) || ! is_array($metaEntry)) {
                    continue;
                }

                unset($metaEntry['comparison'], $metaEntry['fx']);

                if ($metaEntry !== []) {
                    $cleanedCellMeta[$metaColKey] = $metaEntry;
                }
            }

            $row['_cell_meta'] = $cleanedCellMeta;
        }

        if (is_array($row['_component_props'] ?? null)) {
            $row['_component_props'] = array_intersect_key($row['_component_props'], $allowedColumnSet);
        }

        if (is_array($row['_interactions'] ?? null)) {
            $cleanedInteractions = [];

            foreach ($row['_interactions'] as $intColKey => $intNames) {
                if ($intColKey === '_row' || ! isset($allowedEditableSet[$intColKey]) || ! is_array($intNames)) {
                    continue;
                }

                $filteredNames = array_values(array_filter(
                    $intNames,
                    static fn (mixed $n): bool => is_string($n) && $n !== '' && $n !== 'reveal' && $n !== 'break_glass_reveal',
                ));

                if ($filteredNames !== []) {
                    $cleanedInteractions[$intColKey] = $filteredNames;
                }
            }

            $row['_interactions'] = $cleanedInteractions;
        }

        $filteredRowActions = array_values(array_filter(
            is_array($row['_actions'] ?? null) ? $row['_actions'] : [],
            static fn (mixed $key): bool => is_string($key) && isset($allowedActionSet[$key]),
        ));
        $row['_actions'] = $filteredRowActions;
        $row['_action_meta'] = is_array($row['_action_meta'] ?? null)
            ? array_intersect_key($row['_action_meta'], array_flip($filteredRowActions))
            : [];

        $filteredBulkActions = $allowBulkActions
            ? array_values(array_filter(
                is_array($row['_bulk_actions'] ?? null) ? $row['_bulk_actions'] : [],
                static fn (mixed $key): bool => is_string($key) && isset($allowedActionSet[$key]),
            ))
            : [];
        $row['_bulk_actions'] = $filteredBulkActions;

        if ($filteredBulkActions === []) {
            $row['_selectable'] = false;
            $row['_unselectable_reason'] = null;
            $row['_selection_cohort'] = [];
        }

        $row['_url'] = null;
        $row['_expandable'] = false;
        $row['_pinned'] = null;
        $row['_locked_by'] = null;
        $row['_ref'] = null;

        if (! $allowCommentsView) {
            unset($row['_comments']);
        }

        unset($row['_hygiene'], $row['_tree']);

        return $row;
    }

    /**
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    public static function resolvePortalSensitiveTargets(TableBuilder $builder): array
    {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        foreach ($builder->columns() as $col) {
            if ($col->isSensitive() || $col->getComponent() instanceof MaskedTextCell) {
                $targets['keys'][$col->getKey()] = true;
                $targets['attributes'][$col->getKey()] = true;
                $targets['attributes'][$col->getAttribute()] = true;

                if ($col->getJsonPath() !== null) {
                    $targets['attributes'][(string) $col->getJsonPath()] = true;
                }
            } elseif (TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $targets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($col->getJsonPath(), $targets['attributes'])) {
                $targets['keys'][$col->getKey()] = true;
                $targets['attributes'][$col->getKey()] = true;
            }
        }

        return $targets;
    }

    /**
     * @return array<string, true>
     */
    private static function resolvePortalBlockedActionKeys(TableBuilder $builder, bool $allowBulkActions): array
    {
        $blocked = [];
        $all = array_merge(
            ActionGroup::flatten($builder->headerActions()),
            ActionGroup::flatten($builder->rowActions()),
            ActionGroup::flatten($builder->bulkActions()),
        );

        foreach ($all as $action) {
            if ($action instanceof MergeRecordsAction
                || $action instanceof ArtisanAction
                || ($action instanceof BulkAction && ! $allowBulkActions)) {
                $blocked[$action->getKey()] = true;
            }
        }

        return $blocked;
    }

    /**
     * Serialize a single model/row into the frozen TableRow envelope.
     *
     * @return array<string, mixed>
     */
    public function serializeRow(
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        Request $request,
        ?TableQueryContext $context = null,
        ?TreeExecutionState $treeState = null,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = $context?->visibleColumns ?? array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $timezone = $context?->state->timezone ?? $config->resolveTimezone($request);
        $now = $context?->state->now ?? CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $queryContext = $context ?? new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(now: $now, timezone: $timezone),
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: [],
            endpoint: 'set',
        );

        $portal = PartnerPortalContext::fromRequest($request);
        $commentService = $this->resolveCommentService();
        $commentsActive = ($portal === null || $portal->allowsCommentsView())
            && $commentService->isActiveForTable($table, $config, $request, $queryContext->endpoint);
        $commentSummaries = $commentsActive
            ? $commentService->summarizeForPage($table, $config, $builder, [$row], $request, $queryContext->endpoint)
            : [];

        $rowActions = $this->flattenAuthorizedActions($builder->rowActions(), $request);
        $bulkActions = $this->flattenAuthorizedActions($builder->bulkActions(), $request);
        $rowCtx = $this->buildRowContext(
            table: $table,
            config: $config,
            builder: $builder,
            context: $queryContext,
            request: $request,
            rowActions: $rowActions,
            bulkActions: $bulkActions,
            actionAuthManyMaps: [],
            interactionAuthManyMaps: [],
            rowComponent: $table->rowComponent(),
            treeState: $treeState,
            commentSummaries: $commentSummaries,
        );

        return $this->serializeSingleRow(
            table: $table,
            config: $config,
            context: $queryContext,
            row: $row,
            request: $request,
            rowCtx: $rowCtx,
        );
    }

    /**
     * Batch-serialize an ordered iterable of row models using a single hoisted context and lock batch.
     *
     * @param  iterable<mixed>  $models
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @return list<array<string, mixed>>
     */
    public function serializeRowModels(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        iterable $models,
        Request $request,
        ?TableBuilder $builder = null,
        ?array $rowLockMap = null,
        ?TreeExecutionState $treeState = null,
        bool $includeEagerDetails = true,
    ): array {
        $pageModels = $models instanceof Collection ? $models : Collection::make($models);

        if ($pageModels->isEmpty()) {
            return [];
        }

        $builder ??= TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: [],
            endpoint: 'set',
        );

        return $this->serializeBatchRows(
            $table,
            $config,
            $builder,
            $context,
            $pageModels,
            $request,
            rowLockMap: $rowLockMap,
            treeState: $treeState,
            includeEagerDetails: $includeEagerDetails,
        );
    }

    public function resolveRowVersion(TableConfig $config, mixed $row): ?string
    {
        return $this->resolveRowVersionFromColumn($config->getVersionColumn(), $row);
    }

    private function resolveRowVersionFromColumn(?string $versionColumn, mixed $row): ?string
    {
        if ($versionColumn === null) {
            return null;
        }

        $rawVersion = data_get($row, $versionColumn);

        if ($rawVersion instanceof DateTimeInterface) {
            return CarbonImmutable::instance($rawVersion)->utc()->toIso8601String();
        }

        if ($rawVersion !== null) {
            return (string) $rawVersion;
        }

        return null;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  array<string, string|null>|null  $endpoints
     * @return array<string, mixed>
     */
    private function buildSchema(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
        ?string $endpoint = null,
        ?array $endpoints = null,
    ): array {
        $searchConfig = $table->search();
        $rowComponent = $table->rowComponent();

        $comparisonConfig = $config->getPeriodComparisonConfig();
        $periodComparisonEnabled = $comparisonConfig !== null && $comparisonConfig->isAuthorized($request);

        $hasInteractions = $rowComponent !== null && $rowComponent->interactions() !== [];
        $hasEditableColumn = false;
        $hasBreakGlassReveal = false;
        $columnSchemas = [];
        $visibleColumnKeys = [];
        $attachmentsEnabled = false;
        $attachmentsUploadEnabled = false;
        $attachmentsDeleteEnabled = false;
        $tableAttachmentConfig = $config->getAttachmentConfig();
        $attachmentConfigEnabled = $tableAttachmentConfig === null || $tableAttachmentConfig->isEnabled();
        $attachmentRouteCaps = null;

        foreach ($visibleColumns as $column) {
            $visibleColumnKeys[] = $column->getKey();
            $colSchema = $column->toSchema($request);
            $component = $column->getComponent();

            if (! $periodComparisonEnabled) {
                unset($colSchema['comparison']);
            } elseif (! $column->isSensitive()) {
                $compRule = $column->getComparisonRule();

                if ($compRule !== null) {
                    $colSchema['comparison'] = $compRule->toSchema($comparisonConfig);
                }
            }

            if ($component instanceof MaskedTextCell && $component->isBreakGlassEnabled()) {
                $bgConfig = $component->getBreakGlassConfig();

                if ($bgConfig !== null && PolicyResolver::authorizeBreakGlassRevealForSchema($bgConfig, $table, $config, $request, $column)) {
                    $hasBreakGlassReveal = true;
                } elseif (is_array($colSchema['component']['props'] ?? null)) {
                    unset($colSchema['component']['props']['break_glass']);
                }
            } elseif ($component instanceof AttachmentCell) {
                $attachmentRouteCaps ??= $this->resolveAttachmentRouteCapabilities($table, $config);
                $schemaProps = $component->schemaProps($request, $tableAttachmentConfig);

                $canViewCol = $attachmentConfigEnabled
                    && (! $attachmentRouteCaps['has_definition'] || $attachmentRouteCaps['index'])
                    && PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request);
                $canUploadCol = $attachmentConfigEnabled
                    && (! $attachmentRouteCaps['has_definition'] || $attachmentRouteCaps['upload'])
                    && PolicyResolver::authorizeAttachmentAction('upload', $component, $table, $config, $request);
                $canDeleteCol = $attachmentConfigEnabled
                    && (! $attachmentRouteCaps['has_definition'] || $attachmentRouteCaps['delete'])
                    && PolicyResolver::authorizeAttachmentAction('delete', $component, $table, $config, $request);
                $canDownloadCol = $attachmentConfigEnabled
                    && (! $attachmentRouteCaps['has_definition'] || $attachmentRouteCaps['index'])
                    && PolicyResolver::authorizeAttachmentAction('download', $component, $table, $config, $request);

                $schemaProps['allow_upload'] = $canUploadCol;
                $schemaProps['allow_delete'] = $canDeleteCol;
                $schemaProps['allow_download'] = $canDownloadCol;
                $colSchema['component']['props'] = $schemaProps;

                if ($canViewCol) {
                    $attachmentsEnabled = true;
                }

                if ($canUploadCol) {
                    $attachmentsUploadEnabled = true;
                }

                if ($canDeleteCol) {
                    $attachmentsDeleteEnabled = true;
                }
            }

            $columnSchemas[] = $colSchema;

            foreach ($component->interactions() as $interaction) {
                $hasInteractions = true;

                if (! $hasEditableColumn
                    && $interaction instanceof ComponentInteraction
                    && in_array($interaction->getName(), ['update', 'toggle'], true)
                    && $interaction->isAuthorizedForSchema($request)
                ) {
                    if ($interaction->hasExplicitAuthorize() || ! $config->usesPolicy()) {
                        $hasEditableColumn = true;
                    } else {
                        $ability = $interaction->getPolicyAbility() ?? 'update';

                        if (PolicyResolver::allowsSchemaLevel($request, $config, $table, $ability)) {
                            $hasEditableColumn = true;
                        }
                    }
                }
            }
        }

        $filterSchemas = [];
        $commentService = $this->resolveCommentService();
        $commentsActive = $commentService->isActiveForTable($table, $config, $request, $endpoint);

        foreach ($visibleFilters as $filter) {
            if ($filter instanceof CommentsFilter) {
                if (! $commentsActive) {
                    continue;
                }

                if ($filter->getBooleanTarget() === 'mentioned_me' && $request->user() === null) {
                    continue;
                }

                $filterSchema = $filter->toSchemaForTable($config, $request);
            } else {
                $filterSchema = $filter->toSchema($request);
            }

            if ($filter instanceof SelectFilter && $filter->isAsync()) {
                $submittedVal = $state->filters[$filter->getKey()] ?? null;

                if ($submittedVal !== null && $submittedVal !== '' && $submittedVal !== []) {
                    $selectedValues = is_array($submittedVal) ? array_values($submittedVal) : [$submittedVal];
                    $filterSchema['options'] = $filter->resolveSelected($selectedValues, $request, $table, $state->filters);
                }
            }

            $filterSchemas[] = $filterSchema;
        }

        $locale = app()->getLocale();
        $rtlLocales = $this->resolveRtlLocales();

        $selectionConfig = $config->getSelectionConfig();
        $bulkActionItems = $builder->bulkActions();
        $rowSelectionEnabled = $this->isRowSelectionEnabled($config, $selectionConfig, $bulkActionItems);
        $selectAllMatchingEnabled = $this->isSelectAllMatchingEnabled($config, $selectionConfig);
        $selectionSummaryKeys = array_keys($config->getSelectionSummaries());

        $selectionSchema = $selectionConfig !== null
            ? $selectionConfig->toSchema($rowSelectionEnabled, $selectAllMatchingEnabled, $selectionSummaryKeys)
            : [
                'enabled' => $rowSelectionEnabled,
                'select_all_matching' => $selectAllMatchingEnabled,
                'pin_selected_rows' => $this->resolveDefaultPinSelectedRows(),
                'summaries' => $selectionSummaryKeys,
                'match_columns' => [],
                'match_reason' => null,
            ];

        $rowComponentInteractions = $rowComponent !== null
            ? array_map(
                static fn (mixed $interaction): mixed => $interaction instanceof ComponentInteraction
                    ? $interaction->toSchema()
                    : $interaction,
                $rowComponent->interactions(),
            )
            : [];

        $emptyStateSchema = $table->emptyState()?->toSchema($request, $table, $config) ?? [
            'heading' => trans('tabula::tabula.empty.heading'),
            'description' => trans('tabula::tabula.empty.description'),
            'icon' => 'inbox',
            'action' => null,
            'filtered_heading' => trans('tabula::tabula.empty.filtered_heading'),
            'filtered_description' => trans('tabula::tabula.empty.filtered_description'),
        ];

        $preferenceManager = $this->resolvePreferenceManager();
        $effectivePreferenceDriver = $preferenceManager->resolveEffectiveDriverName($config, $request);
        $savedViewsEnabled = $config->allowsSavedViews() && $effectivePreferenceDriver !== 'null';
        $sharedViewsEnabled = $config->allowsSharedViews()
            && $effectivePreferenceDriver !== 'null'
            && $effectivePreferenceDriver !== 'client'
            && $request->user() !== null;

        $exportConfig = $table->export();
        $exportsEnabled = $exportConfig !== null && PolicyResolver::authorizeExport($exportConfig, $table, $config, $request);

        $isAuthenticated = $request->user() !== null;
        $isScopedSubTable = ($table->context()->scopeToken() !== null && $table->context()->scopeToken() !== '')
            || $table->context()->scopeChain() !== [];
        $scheduleConfig = $exportConfig?->getScheduledReportConfig();
        $scheduledReportsEnabled = $exportsEnabled
            && $isAuthenticated
            && ! $isScopedSubTable
            && $scheduleConfig !== null
            && $this->resolveScheduledExportManager()->driver()->isServerBacked()
            && PolicyResolver::authorizeScheduledReports($scheduleConfig, $table, $config, $request);

        $importConfig = $builder->resolveImportConfig($table->import());
        $importsEnabled = $importConfig !== null && PolicyResolver::authorizeImport($importConfig, $table, $config, $request);
        $importMappingProfilesEnabled = $importsEnabled
            && $importConfig->hasMappingProfiles()
            && PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request);

        $alertConfig = $table->alerts();
        $alertsEnabled = $isAuthenticated
            && ! $isScopedSubTable
            && $alertConfig !== null
            && $this->resolveAlertManager()->driver()->isServerBacked()
            && PolicyResolver::authorizeAlerts($alertConfig, $table, $config, $request);

        $quickCreateConfig = $table->quickCreate();
        $quickCreateAuthorized = $quickCreateConfig instanceof QuickCreateConfig
            && PolicyResolver::authorizeQuickCreate($quickCreateConfig, $table, $config, $request);
        $quickCreateSchema = $quickCreateAuthorized ? $quickCreateConfig->toSchema($request) : null;

        $shareableSnapshotsEnabled = $config->allowsShareableSnapshots()
            && PolicyResolver::authorizeShareableSnapshot($table, $config, $request)
            && $this->resolveSnapshotManager()->isStoreAvailable();

        $frozenSnapshotsEnabled = false;
        $frozenSnapshotsSchema = null;
        $frozenConfig = $config->getFrozenSnapshotConfig();

        if ($endpoint !== 'embed' && $frozenConfig instanceof FrozenSnapshotConfig && $frozenConfig->isEnabled()) {
            if ($this->resolveFrozenSnapshotManager()->isServerBacked($frozenConfig->getStoreDriver())) {
                $canCreateFrozen = PolicyResolver::authorizeCreateFrozenSnapshot($frozenConfig, $table, $config, $request);
                $canViewFrozen = PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request);

                if ($canViewFrozen || $canCreateFrozen) {
                    $canSignOffFrozen = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request);
                    $canDeleteFrozen = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
                    $frozenSnapshotsEnabled = true;
                    $frozenSnapshotsSchema = $frozenConfig->toSchemaArray(
                        canCreate: $canCreateFrozen,
                        canView: $canViewFrozen,
                        canSignOff: $canSignOffFrozen,
                        canDelete: $canDeleteFrozen,
                    );
                }
            }
        }

        $aiConfig = $config->getAiConfig();
        $aiQueryEnabled = false;
        $aiSummarizeEnabled = false;
        $aiImportAssistEnabled = false;
        $aiColumnVisibilityEnabled = false;
        $aiColumnLayoutEnabled = false;
        $aiColumnResizeEnabled = false;
        $aiPinRowsEnabled = false;
        $aiCompareRowsEnabled = false;
        $compareSettings = null;
        $aiActionsEnabled = false;
        $aiBulkActionsEnabled = false;
        $aiBatchEditsEnabled = false;
        $aiConditionalFormattingEnabled = false;
        $aiIntentRoutingEnabled = false;
        $aiFormulaEnabled = false;
        $aiSavedViewsEnabled = false;
        $aiQuickCreateEnabled = false;
        $aiExportPrefillEnabled = false;
        $aiSchedulePrefillEnabled = false;
        $aiAlertPrefillEnabled = false;
        $aiViewNavigationEnabled = false;
        $aiMultiTurnEnabled = false;
        $aiMultiLanguageEnabled = false;
        $aiOutlierInvestigationEnabled = false;
        $aiWhatIfEnabled = false;
        $aiRowDrillDownCapability = false;
        $aiApprovalTriageEnabled = false;
        $aiDiagnosticsEnabled = false;
        $aiChartComposerEnabled = false;
        $aiCopyableBriefEnabled = false;
        $aiVoiceInputEnabled = false;
        $aiPromptLibraryEnabled = false;
        $aiUnitGroundingEnabled = false;
        $aiValueHintsEnabled = false;
        $aiClarificationChipsEnabled = false;
        $aiDryRunPreviewEnabled = false;
        $aiCompoundProposalsEnabled = false;
        $aiTransientHighlightsEnabled = false;
        $aiSchema = null;

        $commentsSchema = $commentService->buildCommentsSchema($table, $config, $builder, $request, $endpoint);
        $formattingBridge = $this->formattingBridge ?? new ConditionalFormattingBridge;
        $conditionalFormattingEnabled = $formattingBridge->isFeaturePresent()
            && $formattingBridge->allowsConditionalFormatting($config);

        $formulaConfig = $builder->formulaColumnsConfig();
        $formulaBridgeConfig = null;
        $hasPluginBridge = false;

        if ($formulaConfig === null) {
            foreach ($config->getPlugins() as $plugin) {
                if ($plugin instanceof ProvidesFormulaBridgeConfig) {
                    $hasPluginBridge = true;

                    break;
                }
            }
        }

        if ($formulaConfig !== null || $hasPluginBridge) {
            $formulaBridgeConfig = Container::getInstance()->make(AiFormulaBridge::class)->resolveConfig($table, $config, $request);
        }

        $batchCellEditingEnabled = $config->allowsBatchCellEditing() && $hasEditableColumn;

        if ($aiConfig instanceof AiConfig) {
            $aiQueryEnabled = $aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
            $aiSummarizeEnabled = $aiConfig->allowsSummarize() && PolicyResolver::authorizeAi($aiConfig, 'summarize', $table, $config, $request);
            $aiImportAssistEnabled = $importsEnabled && $aiConfig->allowsImportAssist() && PolicyResolver::authorizeAi($aiConfig, 'import_assist', $table, $config, $request);
            $aiColumnVisibilityEnabled = $aiQueryEnabled && $aiConfig->allowsColumnVisibility() && $config->allowsColumnVisibility();
            $aiColumnLayoutEnabled = $aiQueryEnabled
                && $aiConfig->allowsColumnLayout()
                && ($config->allowsColumnOrdering() || $config->allowsColumnPinning() || $config->allowsDensityToggle() || $config->allowsWrapToggle() || $config->allowsColumnResizing());
            $aiColumnResizeEnabled = $aiColumnLayoutEnabled && $config->allowsColumnResizing();
            $aiPinRowsEnabled = $config->allowsRowPinning() && $aiConfig->allowsPinRows() && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);

            if ($aiConfig->allowsCompareRows()) {
                $resolver = $this->compareSettingsResolver ?? new AiCompareRowsSettingsResolver;
                $compareSettings = $resolver->resolve($table, $config, $request, $builder);
                $aiCompareRowsEnabled = $compareSettings !== null
                    && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request);

                if (! $aiCompareRowsEnabled) {
                    $compareSettings = null;
                }
            }

            $aiBatchEditsEnabled = $batchCellEditingEnabled
                && $aiConfig->allowsBatchEdits()
                && PolicyResolver::authorizeAi($aiConfig, 'batch_edits', $table, $config, $request);

            if ($table->dataSource() === null) {
                $catalogBuilder = $this->actionCatalogBuilder ?? new AiActionCatalogBuilder;
                $aiActionsEnabled = $aiConfig->allowsActions()
                    && $catalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'row');
                $aiBulkActionsEnabled = $aiConfig->allowsBulkActions()
                    && $catalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'bulk');
            }

            $aiConditionalFormattingEnabled = $conditionalFormattingEnabled
                && $formattingBridge->canManageConditionalFormatting($config, $request)
                && $aiConfig->allowsConditionalFormatting()
                && PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request);
            $aiFormulaEnabled = $formulaBridgeConfig !== null
                && $formulaBridgeConfig->authorizedToManage
                && $aiConfig->allowsFormulaColumns()
                && PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request);
            $aiSavedViewsEnabled = $aiConfig->allowsSavedViews() && PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request);

            if ($aiConfig->allowsQuickCreate()
                && $quickCreateAuthorized
                && $quickCreateConfig->getFields() !== []
                && PolicyResolver::authorizeAi($aiConfig, 'quick_create', $table, $config, $request)
            ) {
                $container = Container::getInstance();
                $sanitizer = $container->bound(AiSchemaSanitizer::class)
                    ? $container->make(AiSchemaSanitizer::class)
                    : new AiSchemaSanitizer;
                $aiQuickCreateEnabled = $sanitizer->buildQuickCreateSchema($table, $config, $quickCreateConfig, $aiConfig, $request)->fields !== [];
            }

            $aiExportPrefillEnabled = $exportsEnabled && $aiConfig->allowsExportPrefill() && PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request);
            $aiSchedulePrefillEnabled = $exportsEnabled && $aiConfig->allowsSchedulePrefill() && PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request);
            $aiAlertPrefillEnabled = $aiConfig->allowsAlertPrefill() && PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request);
            $aiViewNavigationEnabled = $aiQueryEnabled && $aiConfig->allowsViewNavigation();
            $aiMultiTurnEnabled = $aiQueryEnabled && $aiConfig->allowsMultiTurn();
            $aiOutlierInvestigationEnabled = $aiConfig->allowsOutlierInvestigation() && PolicyResolver::authorizeAi($aiConfig, 'outlier_investigation', $table, $config, $request);
            $aiWhatIfEnabled = $aiConfig->allowsWhatIfSimulation() && PolicyResolver::authorizeAi($aiConfig, 'what_if_simulation', $table, $config, $request);

            $aiDiagnosticsEnabled = $aiConfig->allowsDiagnostics() && PolicyResolver::authorizeAi($aiConfig, 'diagnostics', $table, $config, $request);
            $aiChartComposerEnabled = AiChartCapabilityGate::isEnabled($table, $config, $aiConfig, $request, $builder);
            $aiCopyableBriefEnabled = $aiSummarizeEnabled && $aiConfig->allowsCopyableBrief();
            $aiVoiceInputEnabled = $aiQueryEnabled && $aiConfig->allowsVoiceInput();
            $aiUnitGroundingEnabled = $aiQueryEnabled && $aiConfig->allowsUnitGrounding()
                && PolicyResolver::authorizeAi($aiConfig, 'unit_grounding', $table, $config, $request);
            $aiValueHintsEnabled = $aiQueryEnabled && $aiConfig->allowsValueHints()
                && PolicyResolver::authorizeAi($aiConfig, 'value_hints', $table, $config, $request);
            $aiClarificationChipsEnabled = $aiQueryEnabled && $aiConfig->allowsClarificationChips()
                && PolicyResolver::authorizeAi($aiConfig, 'clarification_chips', $table, $config, $request);
            $aiDryRunPreviewEnabled = $aiConfig->allowsDryRunPreview()
                && (
                    $aiQueryEnabled
                    || $aiConditionalFormattingEnabled
                    || $aiBatchEditsEnabled
                    || $aiActionsEnabled
                    || $aiBulkActionsEnabled
                );
            $aiCompoundProposalsEnabled = $aiConfig->allowsCompoundProposals()
                && PolicyResolver::authorizeAi($aiConfig, 'compound_proposals', $table, $config, $request)
                && ($aiQueryEnabled || $aiConditionalFormattingEnabled || $aiSavedViewsEnabled);
            $aiTransientHighlightsEnabled = $aiConditionalFormattingEnabled && $aiConfig->allowsTransientHighlights();

            $hasExpandableRow = $rowComponent instanceof ExpandableRow;
            $linkBusMode = $aiConfig->getRowDrillDownLinkBusMode();
            $serverLinkedTables = $aiConfig->getRowDrillDownLinkedTables();
            $hasServerLinkBus = match ($linkBusMode) {
                'disabled' => false,
                'enabled' => true,
                default => $serverLinkedTables !== [],
            };
            $drillDownAuthorized = $aiConfig->allowsRowDrillDown()
                && PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request);
            $aiRowDrillDownCapability = $drillDownAuthorized && ($hasExpandableRow || $hasServerLinkBus);
            $rowDrillDownSchemaActive = $drillDownAuthorized && ($hasExpandableRow || $linkBusMode !== 'disabled');

            $rowDrillDownSchema = null;

            if ($rowDrillDownSchemaActive) {
                $rowDrillDownSchema = [
                    'enabled' => true,
                    'can_open_detail' => $hasExpandableRow,
                    'link_bus_mode' => $linkBusMode,
                    'presentation' => $hasExpandableRow ? $rowComponent->getPresentation()->value : null,
                    'detail_tabs' => $hasExpandableRow ? $this->formatAiOptionList($aiConfig->getRowDrillDownDetailTabs()) : [],
                    'sub_tables' => $hasExpandableRow ? $this->formatAiOptionList($aiConfig->getRowDrillDownSubTables()) : [],
                    'linked_tables' => $linkBusMode !== 'disabled' ? $this->formatAiOptionList($serverLinkedTables) : [],
                ];
            }

            $approvalTriageContext = ($aiConfig->allowsApprovalTriage() && $request->user() !== null)
                ? AiApprovalBridge::resolveContext($table, $config, $aiConfig, $request)
                : null;
            $aiApprovalTriageEnabled = $approvalTriageContext !== null
                && PolicyResolver::authorizeAi($aiConfig, 'approval_triage', $table, $config, $request);

            if ($aiConfig->allowsIntentRouting()) {
                $intentRoutingAuthorized = $aiConfig->isCapabilityAuthorized('intent_routing', $request)
                    ?? ($aiConfig->hasExplicitAuthorize() ? $aiConfig->isAuthorized($request) : true);
                $hasRoutableCapability = $aiQueryEnabled
                    || $aiPinRowsEnabled
                    || $aiCompareRowsEnabled
                    || $aiExportPrefillEnabled
                    || $aiSchedulePrefillEnabled
                    || $aiAlertPrefillEnabled
                    || $aiRowDrillDownCapability
                    || $aiSummarizeEnabled
                    || $aiActionsEnabled
                    || $aiBulkActionsEnabled
                    || $aiBatchEditsEnabled
                    || $aiConditionalFormattingEnabled
                    || $aiFormulaEnabled
                    || $aiSavedViewsEnabled
                    || $aiQuickCreateEnabled
                    || $aiOutlierInvestigationEnabled
                    || $aiWhatIfEnabled
                    || $aiApprovalTriageEnabled
                    || $aiDiagnosticsEnabled;

                if ($intentRoutingAuthorized && $hasRoutableCapability) {
                    $routeEndpoints = $endpoints ?? $this->routeRegistry->endpointsFor($table, $config, $request);
                    $aiIntentRoutingEnabled = $routeEndpoints === [] || ($routeEndpoints['ai_route'] ?? null) !== null;
                }
            }

            if ($aiQueryEnabled
                || $aiSummarizeEnabled
                || $aiImportAssistEnabled
                || $aiPinRowsEnabled
                || $aiCompareRowsEnabled
                || $aiActionsEnabled
                || $aiBulkActionsEnabled
                || $aiBatchEditsEnabled
                || $aiConditionalFormattingEnabled
                || $aiFormulaEnabled
                || $aiSavedViewsEnabled
                || $aiQuickCreateEnabled
                || $aiExportPrefillEnabled
                || $aiSchedulePrefillEnabled
                || $aiAlertPrefillEnabled
                || $aiOutlierInvestigationEnabled
                || $aiWhatIfEnabled
                || $rowDrillDownSchemaActive
                || $aiApprovalTriageEnabled
                || $aiDiagnosticsEnabled
                || $aiChartComposerEnabled
                || $aiIntentRoutingEnabled
            ) {
                $aiMultiLanguageEnabled = $aiConfig->allowsMultiLanguage();
                $aiSchema = [
                    'query' => $aiQueryEnabled,
                    'summarize' => $aiSummarizeEnabled,
                    'import_assist' => $aiImportAssistEnabled,
                    'column_visibility' => $aiColumnVisibilityEnabled,
                    'column_layout' => $aiColumnLayoutEnabled,
                    'pin_rows' => $aiPinRowsEnabled,
                    'pin_rows_max' => $aiPinRowsEnabled ? $aiConfig->getMaxPinRows() : 0,
                    'compare_rows' => $aiCompareRowsEnabled,
                    'compare_rows_min' => $compareSettings?->minRows ?? 2,
                    'compare_rows_max' => $compareSettings?->maxRows ?? 4,
                    'actions' => $aiActionsEnabled,
                    'bulk_actions' => $aiBulkActionsEnabled,
                    'require_typed_confirm_for_danger' => $aiConfig->requiresTypedConfirmForDanger(),
                    'batch_edits' => $aiBatchEditsEnabled,
                    'conditional_formatting' => $aiConditionalFormattingEnabled,
                    'saved_views' => $aiSavedViewsEnabled,
                    'quick_create' => $aiQuickCreateEnabled,
                    'export_prefill' => $aiExportPrefillEnabled,
                    'schedule_prefill' => $aiSchedulePrefillEnabled,
                    'alert_prefill' => $aiAlertPrefillEnabled,
                    'view_navigation' => $aiViewNavigationEnabled,
                    'multi_language' => $aiMultiLanguageEnabled,
                    'outlier_investigation' => $aiOutlierInvestigationEnabled,
                    'diagnostics' => $aiDiagnosticsEnabled,
                    'chart_composer' => $aiChartComposerEnabled,
                    'chart_types' => $aiChartComposerEnabled
                        ? array_values(array_map(
                            static fn (ChartType $type): string => $type->value,
                            $aiConfig->getChartTypes(),
                        ))
                        : [],
                    'copyable_brief' => $aiCopyableBriefEnabled,
                    'copyable_brief_default_snapshot' => $aiCopyableBriefEnabled && $shareableSnapshotsEnabled && $aiConfig->copyableBriefDefaultIncludeSnapshot(),
                    'copyable_brief_audit' => $aiCopyableBriefEnabled && $aiConfig->shouldAuditBriefCopies(),
                    'brief_title' => $aiCopyableBriefEnabled ? $aiConfig->getBriefTitle() : null,
                    'snapshot_ttl_days' => $shareableSnapshotsEnabled ? $config->getShareableSnapshotTtlDays() : null,
                    'voice_input' => $aiVoiceInputEnabled,
                    'voice_auto_submit_to_preview' => $aiVoiceInputEnabled && $aiConfig->allowsVoiceAutoSubmitToPreview(),
                    'voice_max_duration_seconds' => $aiConfig->getVoiceMaxDurationSeconds(),
                    'max_prompt_length' => $aiConfig->getMaxPromptLength(),
                    'max_quick_create_snippet_length' => $aiConfig->getMaxQuickCreateSnippetLength(),
                    'merge_mode' => $aiConfig->getMergeMode(),
                    'formatting_merge_mode' => $aiConfig->getFormattingMergeMode(),
                    'example_prompts' => $aiConfig->getExamplePrompts(),
                    'formatting_example_prompts' => $aiConditionalFormattingEnabled ? $aiConfig->getFormattingExamplePrompts() : [],
                    'quick_create_example_snippets' => $aiConfig->getQuickCreateExampleSnippets(),
                    'allow_row_sample' => $aiConfig->allowsRowSample(),
                    'multi_turn' => $aiMultiTurnEnabled,
                    'max_turns' => $aiMultiTurnEnabled ? $aiConfig->getMaxTurns() : 0,
                    'row_drill_down' => $rowDrillDownSchema,
                    'unit_grounding' => $aiUnitGroundingEnabled,
                    'value_hints' => $aiValueHintsEnabled,
                    'clarification_chips' => $aiClarificationChipsEnabled,
                    'clarification_confidence_threshold' => $aiConfig->getClarificationConfidenceThreshold(),
                    'intent_routing' => $aiIntentRoutingEnabled,
                    'intent_routing_max_capabilities' => $aiIntentRoutingEnabled ? $aiConfig->getIntentRoutingMaxCapabilities() : 0,
                    'two_stage_schemas' => $aiIntentRoutingEnabled && $aiConfig->usesTwoStageSchemas(),
                    'compound_proposals' => $aiCompoundProposalsEnabled,
                    'transient_highlights' => $aiTransientHighlightsEnabled,
                ];

                if ($aiBatchEditsEnabled) {
                    $aiSchema['batch_edit_max_changes'] = max(
                        1,
                        min(
                            $config->getMaxChangesPerBatch(),
                            $aiConfig->getMaxBatchEditChanges() ?? $config->getMaxChangesPerBatch(),
                        ),
                    );
                    $aiSchema['batch_edit_example_prompts'] = $aiConfig->getBatchEditExamplePrompts();
                }

                if ($aiFormulaEnabled) {
                    $aiSchema['formula_columns'] = true;
                    $aiSchema['formula_example_prompts'] = $aiConfig->getFormulaExamplePrompts();
                }

                if ($aiMultiLanguageEnabled) {
                    $aiSchema['response_locale_mode'] = $aiConfig->getResponseLocaleMode();
                }

                if ($aiWhatIfEnabled) {
                    $aiSchema['what_if_simulation'] = true;
                    $aiSchema['what_if_example_prompts'] = $aiConfig->getWhatIfSimulationExamplePrompts();
                }

                if ($aiApprovalTriageEnabled) {
                    $aiSchema['approval_triage'] = true;
                    $aiSchema['approval_triage_chain_key'] = $approvalTriageContext->chainKey;
                    $aiSchema['approval_triage_handoff_mode'] = $approvalTriageContext->handoffMode;
                    $aiSchema['approval_triage_example_prompts'] = $aiConfig->getApprovalTriageExamplePrompts();
                }

                if ($aiDryRunPreviewEnabled) {
                    $aiSchema['dry_run_preview'] = true;
                    $aiSchema['dry_run_preview_max_scan_rows'] = $aiConfig->getDryRunPreviewMaxScanRows();
                }

                if (($aiQueryEnabled || $aiSummarizeEnabled)
                    && $aiConfig->allowsPromptLibrary()
                    && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'list', $table, $config, $request)) {
                    $aiPromptLibraryEnabled = true;
                    $store = $this->resolvePromptLibraryManager()->resolveForTable($aiConfig);
                    $user = $request->user();
                    $hasActorIdentity = PromptStoreSupport::resolveActorOrSessionOwner($request) !== null;
                    $canSavePrompts = $aiConfig->allowsSavedPrompts()
                        && $store->isWritable()
                        && ! ($store instanceof DatabaseAiPromptLibraryStore && $user === null)
                        && $hasActorIdentity
                        && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'create', $table, $config, $request);
                    $canSharePrompts = $canSavePrompts
                        && $user !== null
                        && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'share', $table, $config, $request);

                    $aiSchema['prompt_library'] = [
                        'enabled' => true,
                        'can_save' => $canSavePrompts,
                        'can_share' => $canSharePrompts,
                        'max_saved_prompts' => $aiConfig->getMaxSavedPrompts(),
                        'code_prompt_count' => count($aiConfig->getPromptTemplates()),
                    ];
                }
            }
        }

        $columnSetSchemas = [];

        foreach ($builder->columnSets() as $set) {
            if ($set instanceof ColumnSet && $set->isVisible($request)) {
                $columnSetSchemas[] = $set->toSchema($visibleColumnKeys);
            }
        }

        $columnGroupSchemas = [];

        foreach ($builder->columnGroups() as $group) {
            if ($group instanceof ColumnGroup && $group->isVisible($request)) {
                $groupSchema = $group->toSchema($visibleColumnKeys, $request);

                if ($groupSchema !== null) {
                    $columnGroupSchemas[] = $groupSchema;
                }
            }
        }

        $tabSchemas = [];

        foreach ($builder->tabs() as $tab) {
            if ($tab->isAuthorized($request)) {
                $tabSchemas[] = $tab->toSchema();
            }
        }

        $rowActionsSchema = $this->serializeActionsSchema($builder->rowActions(), $table, $config, $request, forBulk: false);

        if ($config->usesRowActionsMenu() && $rowActionsSchema !== []) {
            $flattenedRowActions = [];

            foreach ($rowActionsSchema as $entry) {
                if (($entry['type'] ?? null) === 'group' && is_array($entry['actions'] ?? null)) {
                    foreach ($entry['actions'] as $child) {
                        $flattenedRowActions[] = $child;
                    }
                } else {
                    $flattenedRowActions[] = $entry;
                }
            }

            if ($flattenedRowActions !== []) {
                $triggerStyle = $config->getRowActionsMenuTriggerStyle();
                $rowActionsSchema = [[
                    'key' => 'row_actions_menu',
                    'label' => $config->getRowActionsMenuLabel() ?? 'Actions',
                    'type' => 'group',
                    'icon' => null,
                    'variant' => ActionVariant::Default->value,
                    'trigger_style' => $triggerStyle,
                    'icon_only' => $triggerStyle === 'ellipsis',
                    'confirm' => null,
                    'fields' => [],
                    'actions' => $flattenedRowActions,
                ]];
            }
        }

        $historyConfig = $config->getChangeHistoryConfig();
        $changeHistorySchema = ($historyConfig !== null && $endpoint !== 'embed')
            ? $this->resolveChangeHistorySerializer()->buildSchemaPayload($table, $config, $builder, $request)
            : null;
        $changeHistoryEnabled = $changeHistorySchema !== null;

        $bulkActionsSchema = $this->serializeActionsSchema($bulkActionItems, $table, $config, $request, forBulk: true);
        $hasRecordMerge = $this->schemaHasMergeAction($bulkActionsSchema);

        $groupByOptionsSchema = $this->serializeGroupByOptionsSchema($builder, $request);
        $viewModesSchema = $this->serializeViewModesSchema($builder, $request, $table, $config, $endpoint);
        $isPortalEndpoint = $endpoint === 'portal' || PartnerPortalContext::isPortalRequest($request);

        $fxConfig = $config->getFxConfig();
        $fxNormalizationEnabled = $fxConfig !== null
            && ($endpoint !== 'embed' || $fxConfig->allowsInEmbeds())
            && $fxConfig->isAuthorized($request);
        $hasMultiLevelGrouping = $config->getMaxGroupLevels() > 1 && count($groupByOptionsSchema) > 1;
        $hasPivotView = $this->hasAuthorizedPivotView($builder, $request, $endpoint);
        $hasChartCrossFilter = $this->hasAuthorizedChartCrossFilter($builder, $request, $endpoint, $config, $visibleFilters);

        $feedConfig = $config->getFeedConfig();
        $feedsEnabled = $feedConfig !== null
            && $endpoint !== 'embed'
            && ! $isPortalEndpoint
            && ! $isScopedSubTable
            && $this->resolveFeedTokenManager()->resolveForConfig($feedConfig)->isServerBacked()
            && $feedConfig->isAuthorizedToCreate($request);
        $feedsSchema = null;

        if ($feedsEnabled) {
            $calendarView = null;
            $ganttView = null;

            foreach ($builder->viewModes() as $vm) {
                if (! $vm->isAuthorized($request)) {
                    continue;
                }

                if ($vm instanceof CalendarView && $calendarView === null) {
                    $calendarView = $vm;
                } elseif ($vm instanceof GanttView && $ganttView === null) {
                    $ganttView = $vm;
                }
            }

            $feedsSchema = $feedConfig->toSchema(
                canCreate: true,
                hasCalendarSource: $feedConfig->resolveCalendarMapping($calendarView, $ganttView) !== null,
            );
        }

        $partnerPortalEnabled = $config->allowsPartnerPortal() && ! $isScopedSubTable && $endpoint !== 'embed';

        $hygieneConfig = $table->dataHygiene();
        $duplicateConfig = $table->duplicateDetection();
        $hygieneAllowedForEndpoint = $endpoint !== 'embed' && ! $isPortalEndpoint;
        $canViewHygieneIssues = $hygieneAllowedForEndpoint
            && $hygieneConfig !== null
            && PolicyResolver::authorizeHygiene($table, $config, $request, 'issues');
        $canViewDuplicates = $hygieneAllowedForEndpoint
            && $duplicateConfig !== null
            && PolicyResolver::authorizeHygiene($table, $config, $request, 'duplicates');
        $hygieneEnabled = $canViewHygieneIssues || $canViewDuplicates;
        $hygieneSchema = null;

        if ($hygieneEnabled) {
            $hygieneScanScope = ($canViewHygieneIssues && $canViewDuplicates)
                ? 'all'
                : ($canViewHygieneIssues ? 'issues' : 'duplicates');
            $canScanHygiene = PolicyResolver::authorizeHygieneScan($table, $config, $request, $hygieneScanScope);
            $canDismissDuplicates = $canViewDuplicates && PolicyResolver::authorizeDuplicateDismiss($table, $config, $request);
            $sensitiveTargetsForHygiene = $this->resolveHygieneSensitiveTargets($builder);

            $safeRules = [];

            if ($canViewHygieneIssues && $hygieneConfig !== null) {
                foreach ($hygieneConfig->getRules() as $rule) {
                    $isSensitiveRule = $this->hygieneRuleTargetsSensitive($rule, $sensitiveTargetsForHygiene);
                    $ruleSchema = $rule->toSchema();

                    if ($isSensitiveRule) {
                        $ruleSchema['column'] = null;
                        $ruleSchema['label'] = 'Protected field check';
                    }

                    $safeRules[] = $ruleSchema;
                }
            }

            $hygieneSchema = [
                'enabled' => $canViewHygieneIssues,
                'duplicate_detection' => $canViewDuplicates,
                'show_row_badges' => $canViewHygieneIssues && $hygieneConfig !== null && $hygieneConfig->showsRowBadges(),
                'can_scan' => $canScanHygiene,
                'can_dismiss_duplicates' => $canDismissDuplicates,
                'merge_action_key' => $canViewDuplicates && $duplicateConfig !== null
                    ? $this->resolveHygieneMergeActionKey($duplicateConfig, $builder, $table, $config, $request)
                    : null,
                'max_cluster_size' => $duplicateConfig !== null
                    ? $duplicateConfig->getMaxClusterSize()
                    : MergeRecordsAction::MAX_ALLOWED_ROWS,
                'rules' => $safeRules,
            ];
        }

        $capabilities = [
            'search' => $searchConfig !== null,
            'multi_sort' => $config->allowsMultiSort(),
            'max_sort_columns' => $config->getMaxSortColumns(),
            'column_visibility' => $config->allowsColumnVisibility(),
            'column_ordering' => $config->allowsColumnOrdering(),
            'column_pinning' => $config->allowsColumnPinning(),
            'column_resizing' => $config->allowsColumnResizing(),
            'density_toggle' => $config->allowsDensityToggle(),
            'wrap_toggle' => $config->allowsWrapToggle(),
            'keyboard_navigation' => $config->allowsKeyboardNavigation(),
            'row_expanding' => $rowComponent instanceof ExpandableRow,
            'row_selection' => $rowSelectionEnabled,
            'select_all_matching' => $selectAllMatchingEnabled,
            'selection_summaries' => $selectionSummaryKeys !== [],
            'saved_views' => $savedViewsEnabled,
            'shared_views' => $sharedViewsEnabled,
            'component_interactions' => $hasInteractions,
            'break_glass_reveal' => $hasBreakGlassReveal,
            'precognition' => true,
            'batch_cell_editing' => $batchCellEditingEnabled,
            'row_pinning' => $config->allowsRowPinning(),
            'highlight_search' => $config->highlightsSearch(),
            'context_menu' => $config->allowsContextMenu(),
            'command_palette' => $config->allowsCommandPalette(),
            'clipboard_copy' => $config->allowsClipboardCopy(),
            'public_embed' => $config->allowsPublicEmbed(),
            'feeds' => $feedsEnabled,
            'partner_portal' => $partnerPortalEnabled,
            'range_selection' => $config->allowsRangeSelection(),
            'fill_handle' => $batchCellEditingEnabled && $config->allowsFillHandle(),
            'multi_cell_paste' => $batchCellEditingEnabled && $config->allowsMultiCellPaste(),
            'find_replace' => $config->allowsFindAndReplace(),
            'find_replace_edit' => $batchCellEditingEnabled && $config->allowsFindReplaceEdit(),
            'data_hygiene' => $canViewHygieneIssues,
            'duplicate_detection' => $canViewDuplicates,
            'multi_level_grouping' => $hasMultiLevelGrouping,
            'pivot_view' => $hasPivotView,
            'chart_cross_filter' => $hasChartCrossFilter,
            'fx_normalization' => $fxNormalizationEnabled,
            'exports' => $exportsEnabled,
            'imports' => $importsEnabled,
            'import_mapping_profiles' => $importMappingProfilesEnabled,
            'scheduled_reports' => $scheduledReportsEnabled,
            'table_alerts' => $alertsEnabled,
            'printable' => $config->isPrintable(),
            'reorderable' => $config->isReorderable() && PolicyResolver::authorizeReorder($table, $config, $request),
            'record_merge' => $hasRecordMerge,
            'shareable_snapshots' => $shareableSnapshotsEnabled,
            'frozen_snapshots' => $frozenSnapshotsEnabled,
            'conditional_formatting' => $config->allowsConditionalFormatting(),
            'comments' => $commentsSchema !== null,
            'attachments' => $attachmentsEnabled,
            'attachments_upload' => $attachmentsUploadEnabled,
            'attachments_delete' => $attachmentsDeleteEnabled,
            'period_comparison' => $periodComparisonEnabled,
            'ai_query' => $aiQueryEnabled,
            'ai_summarize' => $aiSummarizeEnabled,
            'ai_import_assist' => $aiImportAssistEnabled,
            'ai_column_visibility' => $aiColumnVisibilityEnabled,
            'ai_column_layout' => $aiColumnLayoutEnabled,
            'ai_pin_rows' => $aiPinRowsEnabled,
            'ai_compare_rows' => $aiCompareRowsEnabled,
            'ai_actions' => $aiActionsEnabled,
            'ai_bulk_actions' => $aiBulkActionsEnabled,
            'ai_batch_edits' => $aiBatchEditsEnabled,
            'ai_conditional_formatting' => $aiConditionalFormattingEnabled,
            'ai_formula_columns' => $aiFormulaEnabled,
            'ai_saved_views' => $aiSavedViewsEnabled,
            'ai_quick_create' => $aiQuickCreateEnabled,
            'ai_export_prefill' => $aiExportPrefillEnabled,
            'ai_schedule_prefill' => $aiSchedulePrefillEnabled,
            'ai_alert_prefill' => $aiAlertPrefillEnabled,
            'ai_view_navigation' => $aiViewNavigationEnabled,
            'ai_multi_turn' => $aiMultiTurnEnabled,
            'ai_multi_language' => $aiMultiLanguageEnabled,
            'ai_outlier_investigation' => $aiOutlierInvestigationEnabled,
            'ai_what_if_simulation' => $aiWhatIfEnabled,
            'ai_row_drill_down' => $aiRowDrillDownCapability,
            'ai_approval_triage' => $aiApprovalTriageEnabled,
            'ai_diagnostics' => $aiDiagnosticsEnabled,
            'ai_chart_composer' => $aiChartComposerEnabled,
            'ai_copyable_brief' => $aiCopyableBriefEnabled,
            'ai_voice_input' => $aiVoiceInputEnabled,
            'ai_prompt_library' => $aiPromptLibraryEnabled,
            'ai_unit_grounding' => $aiUnitGroundingEnabled,
            'ai_value_hints' => $aiValueHintsEnabled,
            'ai_clarification_chips' => $aiClarificationChipsEnabled,
            'ai_dry_run_preview' => $aiDryRunPreviewEnabled,
            'ai_feedback' => $aiSchema !== null
                && ContainerConfig::bool('tabula.ai.telemetry.enabled', false)
                && ContainerConfig::bool('tabula.ai.telemetry.feedback', false),
            'ai_intent_routing' => $aiIntentRoutingEnabled,
            'ai_compound_proposals' => $aiCompoundProposalsEnabled,
            'ai_transient_highlights' => $aiTransientHighlightsEnabled,
            'ai_column_resize' => $aiColumnResizeEnabled,
            'change_history' => $changeHistoryEnabled,
        ];

        $formulasSchema = null;

        if ($formulaConfig !== null) {
            if ($formulaConfig->canManage($request)) {
                $capabilities['formula_columns_manage'] = true;
                $formulasSchema = $this->buildFormulasSchema($table, $builder, $formulaConfig, $request);
            }
        } elseif ($formulaBridgeConfig !== null) {
            $capabilities['formula_columns_manage'] = $formulaBridgeConfig->authorizedToManage;
        }

        $rowComponentSchema = null;

        if ($rowComponent !== null) {
            $rowComponentProps = $rowComponent->schemaProps($request);
            $rowComponentSchema = [
                'name' => $rowComponent->component(),
                'props' => $rowComponentProps,
                'interactions' => $rowComponentInteractions,
            ];

            if (isset($rowComponentProps['presentation'])) {
                $rowComponentSchema['presentation'] = $rowComponentProps['presentation'];
            }

            if (isset($rowComponentProps['drawer_width'])) {
                $rowComponentSchema['drawer_width'] = $rowComponentProps['drawer_width'];
            }
        }

        $schemaPayload = [
            'name' => $table->name(),
            'schema_version' => $table->schemaVersion(),
            'inertia_prop' => $config->getInertiaPropName() ?? "{$table->name()}Table",
            'url_param_prefix' => $config->getUrlParamPrefix(),
            'url_history_mode' => $config->getUrlHistoryMode(),
            'transport' => $config->getTransport()->value,
            'row_key' => $config->getRowKey(),
            'pagination_mode' => $config->getPaginationMode()->value,
            'auto_load_on_scroll' => $config->shouldAutoLoadOnScroll(),
            'top_scrollbar' => $config->hasTopScrollbar(),
            'max_height' => $config->getMaxHeight() ?? ($config->isVirtualized() ? '600px' : null),
            'virtualization' => [
                'enabled' => $config->isVirtualized(),
                'chunk_size' => $config->getVirtualChunkSize(),
                'row_height' => $config->getVirtualRowHeight(),
            ],
            'per_page_options' => $config->getPerPageOptions(),
            'default_per_page' => $config->getDefaultPerPage(),
            'default_sort' => $this->resolveDefaultSortSchema($config, $visibleColumns),
            'capabilities' => $capabilities,
            'locale' => $locale,
            'dir' => Bcp47Locale::direction($locale, $rtlLocales),
            'timezone' => $state->timezone,
            'i18n' => [],
            'view_modes' => $viewModesSchema,
            'group_by_options' => $groupByOptionsSchema,
            'max_group_levels' => $hasMultiLevelGrouping ? $config->getMaxGroupLevels() : 1,
            'fx' => $fxNormalizationEnabled ? $fxConfig->toSchema($request, $state->currency) : null,
            'feeds' => $feedsSchema,
            'column_sets' => $columnSetSchemas,
            'charts_enabled' => $this->hasAuthorizedCharts($builder, $request),
            'filter_layout' => $config->getFilterLayout()->value,
            'selection' => $selectionSchema,
            'quick_create' => $quickCreateSchema,
            'mobile_layout' => [
                'mode' => $config->getMobileLayoutMode()->value,
                'breakpoint' => $config->getMobileBreakpoint(),
            ],
            'broadcast' => $config->getBroadcastConfig($request),
            'locking' => $config->usesLockOnEdit() && $request->user() !== null
                ? [
                    'enabled' => true,
                    'ttl_seconds' => $config->getLockTtlSeconds(),
                    'heartbeat_seconds' => $config->getLockHeartbeatSeconds(),
                    'block_other_editors' => $config->shouldBlockOtherEditors(),
                ]
                : null,
            'poll_interval_ms' => $config->getPollIntervalMs(),
            'default_density' => $config->getDefaultDensity()->value,
            'column_groups' => $columnGroupSchemas,
            'tabs' => $tabSchemas,
            'filter_presets' => $this->serializeFilterPresetsSchema($builder, $request),
            'header_actions' => $this->serializeActionsSchema($builder->headerActions(), $table, $config, $request, forBulk: false),
            'empty_state' => $emptyStateSchema,
            'search' => $searchConfig?->toSchema(),
            'row_component' => $rowComponentSchema,
            'columns' => $columnSchemas,
            'filters' => $filterSchemas,
            'row_actions' => $rowActionsSchema,
            'row_actions_menu' => [
                'enabled' => $config->usesRowActionsMenu(),
                'label' => $config->getRowActionsMenuLabel(),
                'trigger_style' => $config->getRowActionsMenuTriggerStyle(),
            ],
            'bulk_actions' => $bulkActionsSchema,
            'exports' => $this->serializeExportsSchema($exportConfig, $exportsEnabled, $table, $visibleColumns, $request, $builder->columns()),
            'imports' => $this->serializeImportsSchema(
                $importConfig,
                $importsEnabled,
                $importMappingProfilesEnabled,
                $table,
                $config,
                $request,
            ),
            'scheduled_reports' => $scheduledReportsEnabled
                ? $scheduleConfig->toSchema($exportConfig, $config, $request, $this->resolveDeliveryChannelManager())
                : null,
            'alerts' => $alertsEnabled
                ? $alertConfig->toSchema($table, $config, $request, $this->resolveDeliveryChannelManager())
                : null,
            'preference_driver' => $effectivePreferenceDriver,
            'state_driver' => $config->getStateDriver(),
            'command_palette' => $config->allowsCommandPalette(),
            'conditional_formatting' => $config->allowsConditionalFormatting()
                ? $config->getConditionalFormattingConfig()->toSchemaArray(
                    canManage: $config->canManageConditionalFormatting($request),
                    fields: ConditionalFormattingFieldResolver::resolve(
                        visibleColumns: $visibleColumns,
                        builder: $builder,
                        request: $request,
                        allowColumnComparison: $config->allowsFormattingColumnComparison(),
                    ),
                )
                : null,
            'comments' => $commentsSchema,
            'period_comparison' => $periodComparisonEnabled ? $comparisonConfig->toSchema($request) : null,
            'ai' => $aiSchema,
            'change_history' => $changeHistorySchema,
        ];

        if ($formulasSchema !== null) {
            $schemaPayload['formulas'] = $formulasSchema;
        }

        if ($frozenSnapshotsSchema !== null) {
            $schemaPayload['frozen_snapshots'] = $frozenSnapshotsSchema;
        }

        if ($batchCellEditingEnabled) {
            $schemaPayload['batch_editing'] = [
                'max_changes_per_batch' => $config->getMaxChangesPerBatch(),
                'transactional' => $config->isBatchCellEditingTransactional(),
            ];
        }

        if ($hygieneSchema !== null) {
            $schemaPayload['hygiene'] = $hygieneSchema;
        }

        return $schemaPayload;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function buildFormulasSchema(
        AbstractTable $table,
        TableBuilder $builder,
        FormulaColumnsConfig $formulaConfig,
        Request $request,
    ): array {
        $refContext = $builder->formulaReferenceContext()
            ?? FormulaReferenceResolver::resolve($builder, $request, $formulaConfig);

        $provider = $builder->formulaColumnProvider();
        $definitions = $provider !== null ? $provider->formulasFor($table, $request) : [];
        $maxColumns = $formulaConfig->getMaxColumns();

        if (count($definitions) > $maxColumns) {
            usort($definitions, static function (FormulaColumnDefinition $a, FormulaColumnDefinition $b): int {
                $posCmp = $a->position <=> $b->position;

                return $posCmp !== 0 ? $posCmp : strcmp($a->key, $b->key);
            });
            $definitions = array_slice($definitions, 0, $maxColumns);
        }

        $user = $request->user();
        $userType = $user instanceof Model ? $user->getMorphClass() : ($user !== null ? $user::class : null);
        $userId = $user !== null ? ScalarNormalizer::toNullableString($user->getAuthIdentifier()) : null;

        $serializedDefinitions = [];

        foreach ($definitions as $def) {
            $isOwner = $userType !== null && $userId !== null && $def->ownerType === $userType && $def->ownerId === $userId;
            $canMutate = $def->isShared || $isOwner;
            $serializedDefinitions[] = $def->toSchemaArray($canMutate, $canMutate);
        }

        return [
            'max_columns' => $maxColumns,
            'max_expression_length' => ContainerConfig::int('tabula.formulas.max_expression_length', 1024, 1),
            'allow_sql_sort' => $formulaConfig->allowsSqlCompilation(),
            'referenceable_columns' => $refContext->columnMetadata,
            'functions' => FormulaParser::functionDocs(),
            'definitions' => $serializedDefinitions,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeFilterPresetsSchema(TableBuilder $builder, Request $request): array
    {
        $presets = [];

        foreach ($builder->filterPresets() as $preset) {
            if ($preset instanceof FilterPreset && $preset->isAuthorized($request)) {
                $presets[] = $preset->toSchema();
            }
        }

        return $presets;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function serializeGroupByOptionsSchema(TableBuilder $builder, Request $request): array
    {
        $options = [];

        foreach ($builder->groupByOptions() as $group) {
            if ($group instanceof RowGroup && $group->isAuthorized($request)) {
                $options[] = $group->toSchema();
            }
        }

        return $options;
    }

    private function hasAuthorizedCharts(TableBuilder $builder, Request $request): bool
    {
        foreach ($builder->charts() as $chart) {
            if ($chart instanceof ChartSeries && $chart->isAuthorized($request)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return list<array<string, mixed>>
     */
    private function serializeViewModesSchema(
        TableBuilder $builder,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
        ?string $endpoint = null,
    ): array {
        $authorized = array_values(array_filter(
            $builder->viewModes(),
            static function (TableViewMode $mode) use ($request, $endpoint): bool {
                if (! $mode->isAuthorized($request)) {
                    return false;
                }

                if ($endpoint === 'embed' && $mode instanceof PivotView && ! $mode->allowsInEmbeds()) {
                    return false;
                }

                return true;
            },
        ));

        if ($authorized === []) {
            return [TableView::make()->default()->toSchema($request, true, $table, $config)];
        }

        $defaultKey = $authorized[0]->key();

        foreach ($authorized as $mode) {
            if ($mode->isDefault()) {
                $defaultKey = $mode->key();

                break;
            }
        }

        return array_map(
            static function (TableViewMode $mode) use ($request, $defaultKey, $table, $config, $endpoint, $builder): array {
                $schema = $mode->toSchema($request, $mode->key() === $defaultKey, $table, $config);

                if ($mode instanceof TreeGridView && $endpoint !== null) {
                    $schema['props'] = $mode->schemaProps($request, $table, $config, $endpoint, $builder);
                } elseif ($mode instanceof PivotView) {
                    $schema['props'] = $mode->schemaProps($request, $table, $config, $endpoint, $builder);
                }

                return $schema;
            },
            $authorized,
        );
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array{column: string, direction: string}>
     */
    private function resolveDefaultSortSchema(TableConfig $config, array $visibleColumns): array
    {
        $defaults = [];

        foreach ($visibleColumns as $index => $column) {
            if ($column->isSortable() && $column->hasDefaultSort()) {
                $defaults[] = [
                    'column' => $column->getKey(),
                    'direction' => $column->getDefaultSortDirection(),
                    'priority' => $column->getDefaultSortPriority(),
                    'order' => $index,
                ];
            }
        }

        usort($defaults, static function (array $a, array $b): int {
            $cmp = $a['priority'] <=> $b['priority'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        $mapped = array_map(
            static fn (array $item): array => [
                'column' => $item['column'],
                'direction' => $item['direction'],
            ],
            $defaults,
        );

        if (! $config->allowsMultiSort() && count($mapped) > 1) {
            return [$mapped[0]];
        }

        return $mapped;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<array<string, mixed>>  $serializedRows
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function buildDynamic(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        TableExecutionResult $execution,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
        array $serializedRows = [],
        array $schema = [],
    ): array {
        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager->resolveForTable($config);
        $storedPrefs = $store->getPreferences($request, $table->name());
        $effectivePrefs = ($storedPrefs ?? ColumnPreferences::defaults($visibleColumns, $config, $table->schemaVersion()))
            ->reconcile($visibleColumns, $table, $config, $builder, $request);

        $views = [];

        foreach ($builder->presetViews() as $preset) {
            if (! $preset->isAuthorized($request)) {
                continue;
            }

            $views[] = $preset
                ->toSavedViewData($table->schemaVersion())
                ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder)
                ->toWireArray();
        }

        if ($config->allowsSavedViews()) {
            foreach ($store->listViews($request, $table->name()) as $savedView) {
                $canEdit = $preferenceManager->canEditView($savedView, $request, $config);
                $views[] = $savedView
                    ->withCanEdit($canEdit)
                    ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder)
                    ->toWireArray();
            }
        }

        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $routePart = $routeScope !== '' ? substr(hash('sha256', $routeScope), 0, 12) : 'global';
        $user = $request->user();
        $userPart = $user !== null
            ? 'u_'.substr(hash('sha256', (string) $user->getAuthIdentifier()), 0, 12)
            : 'guest';
        $tenantScope = $preferenceManager->resolveTenantScope($request);
        $clientStorageScope = $tenantScope !== null
            ? 't_'.substr(hash('sha256', $tenantScope), 0, 12).":{$routePart}:{$userPart}"
            : "{$routePart}:{$userPart}";

        $dynamic = [
            'tab_counts' => $execution->tabCounts,
            'views' => $views,
            'preferences' => $effectivePrefs->toDynamicArray($config, $state->perPage),
            'client_storage_scope' => $clientStorageScope,
            'deep_link' => $execution->context->endpoint === 'embed'
                ? null
                : $this->resolveDeepLink($table, $config, $builder, $execution->context, $request),
            'prefill' => $this->buildPrefillDynamic($table, $config, $builder, $execution->context, $request, $serializedRows),
        ];

        if ($execution->context->endpoint !== 'embed' && is_array($schema['exports']['governance'] ?? null)) {
            $exportConfig = $table->export();

            if ($exportConfig !== null) {
                $evaluator = $this->resolveGovernanceEvaluator();
                $governance = $evaluator->resolveConfig($exportConfig, $table);
                $quotaConfig = $governance?->getQuota();

                if ($quotaConfig !== null && $quotaConfig->shouldShowInModal()) {
                    $snapshot = $this->resolveQuotaManager()->snapshot(
                        $quotaConfig,
                        $request,
                        $this->resolveActorResolver(),
                        $evaluator,
                    );

                    if ($snapshot !== null) {
                        $dynamic['export_quota'] = $snapshot->toArray();
                    }
                }
            }
        }

        $isPortalEndpoint = $execution->context->endpoint === 'portal' || PartnerPortalContext::isPortalRequest($request);

        if ($execution->context->endpoint !== 'embed'
            && ! $isPortalEndpoint
            && ($table->dataHygiene() !== null || $table->duplicateDetection() !== null)
        ) {
            $canViewIssues = $table->dataHygiene() !== null
                && PolicyResolver::authorizeHygiene($table, $config, $request, 'issues');
            $canViewDuplicates = $table->duplicateDetection() !== null
                && PolicyResolver::authorizeHygiene($table, $config, $request, 'duplicates');

            if ($canViewIssues || $canViewDuplicates) {
                $hygieneManager = $this->resolveHygieneManager();
                $hygieneStore = $hygieneManager->store();

                if ($this->hasRowScopedVisibility($table, $config)) {
                    $dynamic['hygiene'] = null;
                } elseif ($hygieneStore->isServerBacked()) {
                    $tenantScope = $hygieneManager->resolveTenantScope($request);
                    $summary = $hygieneStore->getSummary($table->name(), $tenantScope) ?? HygieneSummaryData::empty();
                    $summaryPayload = $summary->toPayload();

                    if (! $canViewIssues) {
                        $summaryPayload['issues_count'] = 0;
                        $summaryPayload['errors_count'] = 0;
                        $summaryPayload['warnings_count'] = 0;
                        $summaryPayload['info_count'] = 0;
                    }

                    if (! $canViewDuplicates) {
                        $summaryPayload['duplicate_clusters_count'] = 0;
                        $summaryPayload['duplicate_rows_count'] = 0;
                    }

                    $dynamic['hygiene'] = $summaryPayload;
                }
            }
        }

        return $dynamic;
    }

    /**
     * @param  list<array<string, mixed>>  $serializedRows
     * @return array{
     *     selected_keys: list<string>,
     *     selection_cohort: array<string, bool|float|int|string|null>|null,
     *     quick_create: array<string, mixed>,
     *     draft_edits: list<array{row_key: string, column: string, interaction: string, value: mixed}>,
     *     rows_prefilled: bool,
     * }|null
     */
    private function buildPrefillDynamic(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Request $request,
        array $serializedRows,
    ): ?array {
        $prefill = $table->resolvePrefill($request);

        if ($prefill === null || $prefill->isEmpty()) {
            return null;
        }

        $rowsPrefilled = $prefill->rows !== null;

        if ($context->endpoint === 'embed') {
            return $rowsPrefilled
                ? [
                    'selected_keys' => [],
                    'selection_cohort' => null,
                    'quick_create' => [],
                    'draft_edits' => [],
                    'rows_prefilled' => true,
                ]
                : null;
        }

        $serializedByKey = [];

        foreach ($serializedRows as $serializedRow) {
            if (isset($serializedRow['_key']) && is_string($serializedRow['_key'])) {
                $serializedByKey[$serializedRow['_key']] = $serializedRow;
            }
        }

        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $selectionConfig = $config->getSelectionConfig();
        $bulkActionItems = $builder->bulkActions();
        $rowSelectionEnabled = $this->isRowSelectionEnabled($config, $selectionConfig, $bulkActionItems);
        $bulkActions = $rowSelectionEnabled ? $this->flattenAuthorizedActions($bulkActionItems, $request) : [];

        $selectedKeys = [];
        $selectionCohort = null;

        if ($rowSelectionEnabled && $prefill->selectedRows !== []) {
            $seenSelected = [];

            foreach ($prefill->selectedRows as $entry) {
                $target = $this->resolvePrefillRowTarget($entry, $config, $encoder, $tableScope, $routeScope, $actorScope);

                if ($target === null) {
                    continue;
                }

                $encodedKey = $target['encoded_key'];

                if (isset($seenSelected[$encodedKey])) {
                    continue;
                }

                $pageRow = $serializedByKey[$encodedKey] ?? null;

                if ($pageRow !== null) {
                    if (! (bool) ($pageRow['_selectable'] ?? false)) {
                        continue;
                    }

                    /** @var array<string, bool|float|int|string|null> $rowCohort */
                    $rowCohort = is_array($pageRow['_selection_cohort'] ?? null) ? $pageRow['_selection_cohort'] : [];
                } else {
                    if ($target['model'] !== null && $selectionConfig !== null && ! $selectionConfig->isRowSelectable($target['model'], $request)) {
                        continue;
                    }

                    $rowCohort = $target['model'] !== null
                        ? $this->resolvePrefillRowCohort($target['model'], $selectionConfig, $bulkActions)
                        : null;
                }

                if (is_array($rowCohort) && $rowCohort !== []) {
                    if ($selectionCohort === null) {
                        $selectionCohort = $rowCohort;
                    } elseif (! $this->cohortsMatch($selectionCohort, $rowCohort)) {
                        continue;
                    }
                }

                $seenSelected[$encodedKey] = true;
                $selectedKeys[] = $encodedKey;
            }
        }

        $quickCreate = [];
        $quickCreateConfig = $table->quickCreate();

        if (
            $quickCreateConfig !== null
            && $prefill->quickCreateValues !== []
            && PolicyResolver::authorizeQuickCreate($quickCreateConfig, $table, $config, $request)
        ) {
            $allowedFields = [];

            foreach ($quickCreateConfig->getFields() as $field) {
                $allowedFields[$field->getName()] = true;
            }

            foreach ($prefill->quickCreateValues as $fieldKey => $value) {
                $key = (string) $fieldKey;

                if (! isset($allowedFields[$key])) {
                    continue;
                }

                $quickCreate[$key] = $this->normalizePrefillValue($value);
            }
        }

        $draftEdits = [];

        if ($config->allowsBatchCellEditing() && $prefill->draftEdits !== []) {
            $visibleColumnsByKey = [];

            foreach ($context->visibleColumns as $column) {
                $visibleColumnsByKey[$column->getKey()] = $column;
            }

            $dedupedDrafts = [];

            foreach ($prefill->draftEdits as $draft) {
                $colKey = $draft['column'];
                $column = $visibleColumnsByKey[$colKey] ?? null;

                if ($column === null) {
                    continue;
                }

                $component = $column->getComponent();
                $interactionsByName = [];

                foreach ($component->interactions() as $interaction) {
                    if ($component instanceof MaskedTextCell && $interaction->getName() === 'reveal') {
                        continue;
                    }

                    $interactionsByName[$interaction->getName()] = $interaction;
                }

                if ($interactionsByName === []) {
                    continue;
                }

                $explicitInteraction = $draft['interaction'] ?? null;
                $targetInteraction = is_string($explicitInteraction) && $explicitInteraction !== ''
                    ? ($interactionsByName[$explicitInteraction] ?? null)
                    : ($interactionsByName['update'] ?? ($interactionsByName['toggle'] ?? null));

                if ($targetInteraction === null) {
                    continue;
                }

                $target = $this->resolvePrefillRowTarget($draft['row'], $config, $encoder, $tableScope, $routeScope, $actorScope);

                if ($target === null) {
                    continue;
                }

                $encodedKey = $target['encoded_key'];
                $interactionName = $targetInteraction->getName();
                $pageRow = $serializedByKey[$encodedKey] ?? null;

                if ($pageRow !== null) {
                    $allowedInteractions = $pageRow['_interactions'][$colKey] ?? [];

                    if (! is_array($allowedInteractions) || ! in_array($interactionName, $allowedInteractions, true)) {
                        continue;
                    }
                } elseif ($target['model'] instanceof Model) {
                    if (! PolicyResolver::authorizeInteraction($targetInteraction, $table, $config, $request, $target['model'], $column)) {
                        continue;
                    }
                } else {
                    continue;
                }

                $dedupKey = "{$encodedKey}\0{$colKey}\0{$interactionName}";
                $dedupedDrafts[$dedupKey] = [
                    'row_key' => $encodedKey,
                    'column' => $colKey,
                    'interaction' => $interactionName,
                    'value' => $this->normalizePrefillValue($draft['value']),
                ];
            }

            $draftEdits = array_values($dedupedDrafts);
        }

        if ($selectedKeys === [] && $quickCreate === [] && $draftEdits === [] && ! $rowsPrefilled) {
            return null;
        }

        return [
            'selected_keys' => $selectedKeys,
            'selection_cohort' => $selectionCohort,
            'quick_create' => $quickCreate,
            'draft_edits' => $draftEdits,
            'rows_prefilled' => $rowsPrefilled,
        ];
    }

    /**
     * @return array{encoded_key: string, raw_key: string|int, model: mixed}|null
     */
    private function resolvePrefillRowTarget(
        mixed $rowOrId,
        TableConfig $config,
        RowKeyEncoder $encoder,
        string $tableScope,
        string $routeScope,
        ?string $actorScope,
    ): ?array {
        if ($rowOrId instanceof Model || is_object($rowOrId) || is_array($rowOrId)) {
            $rawKey = data_get($rowOrId, $config->getRowKey());

            if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
                return null;
            }

            return [
                'encoded_key' => $encoder->encode($rawKey, $tableScope, $routeScope, $actorScope),
                'raw_key' => $rawKey,
                'model' => $rowOrId,
            ];
        }

        if (is_string($rowOrId) && str_starts_with($rowOrId, 'tb1_')) {
            try {
                $decoded = $encoder->decode($rowOrId, $tableScope, $routeScope, $actorScope);
            } catch (InvalidRowKeyException) {
                return null;
            }

            return [
                'encoded_key' => $rowOrId,
                'raw_key' => $decoded,
                'model' => null,
            ];
        }

        if (is_int($rowOrId) || is_string($rowOrId)) {
            if ($rowOrId === '') {
                return null;
            }

            return [
                'encoded_key' => $encoder->encode($rowOrId, $tableScope, $routeScope, $actorScope),
                'raw_key' => $rowOrId,
                'model' => null,
            ];
        }

        return null;
    }

    /**
     * @param  list<Action<mixed>>  $bulkActions
     * @return array<string, bool|float|int|string|null>
     */
    private function resolvePrefillRowCohort(
        mixed $row,
        ?SelectionConfig $selectionConfig,
        array $bulkActions,
    ): array {
        $cohort = $selectionConfig !== null ? $selectionConfig->resolveCohort($row) : [];

        foreach ($bulkActions as $bulkAction) {
            if ($bulkAction->hasCohortConstraint()) {
                $cohort = array_merge($cohort, $bulkAction->resolveCohort($row));
            }
        }

        return $cohort;
    }

    /**
     * @param  array<string, bool|float|int|string|null>  $a
     * @param  array<string, bool|float|int|string|null>  $b
     */
    private function cohortsMatch(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $key => $value) {
            if (! array_key_exists($key, $b) || $b[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    private function normalizePrefillValue(mixed $value): mixed
    {
        $value = ScalarNormalizer::enumValue($value);

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $k => $v) {
                $normalized[$k] = $this->normalizePrefillValue($v);
            }

            return $normalized;
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeRows(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        TableExecutionResult $execution,
        Request $request,
        ?bool $broadcastEnabled = null,
    ): array {
        return $this->serializeBatchRows(
            table: $table,
            config: $config,
            builder: $builder,
            context: $context,
            pageModels: $execution->result->rows,
            request: $request,
            broadcastEnabled: $broadcastEnabled,
            treeState: $execution->treeState,
            rowComparisons: $execution->rowComparisons,
            fxContext: $execution->fxContext,
        );
    }

    /**
     * @param  Collection<int, mixed>  $pageModels
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @param  array<string, array<string, array<string, mixed>>>  $rowComparisons
     * @return list<array<string, mixed>>
     */
    private function serializeBatchRows(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Collection $pageModels,
        Request $request,
        ?bool $broadcastEnabled = null,
        ?array $rowLockMap = null,
        ?TreeExecutionState $treeState = null,
        bool $includeEagerDetails = true,
        array $rowComparisons = [],
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($pageModels->isEmpty()) {
            return [];
        }

        $rowActions = $this->flattenAuthorizedActions($builder->rowActions(), $request);
        $bulkActions = $this->flattenAuthorizedActions($builder->bulkActions(), $request);

        $approvalChains = [];

        foreach ($context->visibleColumns as $column) {
            $comp = $column->getComponent();

            if ($comp instanceof ApprovalStatusCell && $comp->getChain() !== null) {
                $chain = $comp->getChain();
                $approvalChains[$chain->getKey()] = $chain;
            }
        }

        foreach (array_merge($rowActions, $bulkActions) as $actionItem) {
            $chain = $actionItem->getChain();

            if ($chain !== null) {
                $approvalChains[$chain->getKey()] = $chain;
            }
        }

        if ($approvalChains !== []) {
            $approvalEngine = ApprovalEngine::resolveInstance();

            foreach ($approvalChains as $chain) {
                $approvalEngine->preloadForPage($chain, $pageModels, $request);
            }
        }

        $actionAuthManyMaps = [];

        foreach ($rowActions as $action) {
            if ($action->hasAuthorizeMany()) {
                $actionAuthManyMaps[$action->getKey()] = $action->evaluateAuthorizeMany($request, $pageModels);
            }
        }

        $interactionAuthManyMaps = [];
        $breakGlassAuthManyMaps = [];

        foreach ($context->visibleColumns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->activateRequest($request);
            }

            $colKey = $column->getKey();
            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell && $component->isBreakGlassEnabled()) {
                $bgConfig = $component->getBreakGlassConfig();

                if ($bgConfig !== null && $bgConfig->hasAuthorizeMany()) {
                    $breakGlassAuthManyMaps[$colKey] = $bgConfig->evaluateAuthorizeMany($request, $pageModels);
                }
            }

            foreach ($component->interactions() as $interaction) {
                if ($interaction->hasAuthorizeMany()) {
                    $interactionAuthManyMaps[$colKey][$interaction->getName()] = $interaction->evaluateAuthorizeMany($request, $pageModels);
                }
            }
        }

        $rowComponent = $table->rowComponent();

        if ($rowComponent !== null) {
            foreach ($rowComponent->interactions() as $interaction) {
                if ($interaction instanceof ComponentInteraction && $interaction->hasAuthorizeMany()) {
                    $interactionAuthManyMaps['_row'][$interaction->getName()] = $interaction->evaluateAuthorizeMany($request, $pageModels);
                }
            }
        }

        $portalForBatch = PartnerPortalContext::fromRequest($request);
        $isPortalEndpoint = $context->endpoint === 'portal' || $portalForBatch !== null;

        if ($rowLockMap === null && ! $isPortalEndpoint && $config->usesLockOnEdit() && $request->user() !== null) {
            $rawIds = [];
            $rowKeyCol = $config->getRowKey();

            foreach ($pageModels as $modelItem) {
                $rawId = data_get($modelItem, $rowKeyCol);

                if ((is_int($rawId) || is_string($rawId)) && $rawId !== '') {
                    $rawIds[] = $rawId;
                }
            }

            $rowLockMap = $this->resolveRowLockManager()->locksForRows($table->name(), $rawIds, $request);
        }

        $commentSummaries = ($context->endpoint !== 'embed' && ($portalForBatch === null || $portalForBatch->allowsCommentsView()))
            ? $this->resolveCommentService()->summarizeForPage($table, $config, $builder, $pageModels, $request, $context->endpoint)
            : [];

        $pageHygieneIssues = [];
        $hygieneRulesByKey = [];
        $hygieneSensitiveTargets = ['keys' => [], 'attributes' => []];
        $hygieneConfig = $table->dataHygiene();

        if ($hygieneConfig !== null
            && $hygieneConfig->showsRowBadges()
            && $context->endpoint !== 'embed'
            && ! $isPortalEndpoint
            && PolicyResolver::authorizeHygiene($table, $config, $request, 'issues')
        ) {
            $hygieneManager = $this->resolveHygieneManager();
            $tenantScope = $hygieneManager->resolveTenantScope($request);
            $nowCarbonForHygiene = $context->state->now !== ''
                ? CarbonImmutable::parse($context->state->now)->setTimezone($context->state->timezone)
                : CarbonImmutable::now($context->state->timezone);
            $pageHygieneIssues = $this->resolveHygieneScanner()->evaluatePageRows(
                config: $hygieneConfig,
                rows: $pageModels,
                columns: $builder->columns(),
                tableName: $table->name(),
                tenantScope: $tenantScope,
                rowKeyColumn: $config->getRowKey(),
                now: $nowCarbonForHygiene,
            );
            $hygieneSensitiveTargets = $this->resolveHygieneSensitiveTargets($builder);

            foreach ($hygieneConfig->getRules() as $rule) {
                $hygieneRulesByKey[$rule->getKey()] = $rule;
            }
        }

        $rowCtx = $this->buildRowContext(
            table: $table,
            config: $config,
            builder: $builder,
            context: $context,
            request: $request,
            rowActions: $rowActions,
            bulkActions: $bulkActions,
            actionAuthManyMaps: $actionAuthManyMaps,
            interactionAuthManyMaps: $interactionAuthManyMaps,
            breakGlassAuthManyMaps: $breakGlassAuthManyMaps,
            rowComponent: $rowComponent,
            rowLockMap: $rowLockMap,
            broadcastEnabled: $broadcastEnabled,
            treeState: $treeState,
            includeEagerDetails: $includeEagerDetails,
            commentSummaries: $commentSummaries,
            rowComparisons: $rowComparisons,
            fxContext: $fxContext,
            pageHygieneIssues: $pageHygieneIssues,
            hygieneRulesByKey: $hygieneRulesByKey,
            hygieneSensitiveTargets: $hygieneSensitiveTargets,
        );

        $rows = [];
        $pageUnconvertibleRows = [];
        $fxInitialUnconvertible = $fxContext !== null ? $fxContext->getUnconvertibleCount() : 0;

        foreach ($pageModels as $row) {
            $rows[] = $this->serializeSingleRow(
                table: $table,
                config: $config,
                context: $context,
                row: $row,
                request: $request,
                rowCtx: $rowCtx,
                pageUnconvertibleRows: $pageUnconvertibleRows,
            );
        }

        if ($fxContext !== null && $fxContext->active && $fxInitialUnconvertible === 0 && $pageUnconvertibleRows !== []) {
            $fxContext->recordUnconvertible(count($pageUnconvertibleRows));
        }

        return $rows;
    }

    /**
     * @param  list<Action<mixed>>  $rowActions
     * @param  list<Action<mixed>>  $bulkActions
     * @param  array<string, array<string|int, bool>>  $actionAuthManyMaps
     * @param  array<string, array<string, array<string|int, bool>>>  $interactionAuthManyMaps
     * @param  array<string, array<string|int, bool>>  $breakGlassAuthManyMaps
     * @param  RowComponent<mixed>|null  $rowComponent
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @param  array<string, RowCommentsSummary>  $commentSummaries
     * @param  array<string, list<HygieneIssueData>>  $pageHygieneIssues
     * @param  array<string, HygieneRule>  $hygieneRulesByKey
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $hygieneSensitiveTargets
     * @return array{
     *     builder: TableBuilder,
     *     endpoint: string,
     *     encoder: RowKeyEncoder,
     *     tableName: string,
     *     tableScope: string,
     *     routeScope: string,
     *     actorScope: string|null,
     *     rowKeyColumn: string,
     *     versionColumn: string|null,
     *     rowComponent: RowComponent<mixed>|null,
     *     isExpandableRow: bool,
     *     isEagerExpandable: bool,
     *     rowInteractions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *     columns: list<array{
     *         column: Column<mixed>,
     *         key: string,
     *         component: CellComponent<mixed>,
     *         interactions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *         breakGlass: BreakGlassRevealConfig|null,
     *         breakGlassBatchMap: array<string|int, bool>|null,
     *     }>,
     *     selectionConfig: SelectionConfig|null,
     *     rowSelectionEnabled: bool,
     *     hasRowPinning: bool,
     *     broadcastEnabled: bool,
     *     usesLockOnEdit: bool,
     *     rowLockManager: RowLockManager|null,
     *     rowLockMap: array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null,
     *     timezone: string,
     *     nowCarbon: CarbonImmutable,
     *     rowActions: list<array{action: Action<mixed>, key: string, batchMap: array<string|int, bool>|null}>,
     *     bulkActions: list<Action<mixed>>,
     *     cohortBulkActions: list<Action<mixed>>,
     *     treeState: TreeExecutionState|null,
     *     ganttView: GanttView|null,
     *     ganttResourceLabels: array<string, string>,
     *     commentSummaries: array<string, RowCommentsSummary>,
     *     attachmentService: AttachmentService|null,
     *     rowComparisons: array<string, array<string, array<string, mixed>>>,
     *     activeGroups: list<RowGroup>,
     *     hasMultiLevelGroups: bool,
     *     fxContext: FxExecutionContext|null,
     *     pageHygieneIssues: array<string, list<HygieneIssueData>>,
     *     hygieneRulesByKey: array<string, HygieneRule>,
     *     hygieneSensitiveTargets: array{keys: array<string, true>, attributes: array<string, true>},
     *     portalGuard: array{
     *         context: PartnerPortalContext,
     *         allowedColumnSet: array<string, bool>,
     *         allowedEditableSet: array<string, bool>,
     *         allowedActionSet: array<string, bool>,
     *         sensitiveKeys: array<string, true>,
     *         blockedActionKeys: array<string, true>,
     *         portalAttBase: string|null,
     *     }|null,
     * }
     */
    private function buildRowContext(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Request $request,
        array $rowActions,
        array $bulkActions,
        array $actionAuthManyMaps,
        array $interactionAuthManyMaps,
        ?RowComponent $rowComponent = null,
        ?array $rowLockMap = null,
        ?bool $broadcastEnabled = null,
        ?TreeExecutionState $treeState = null,
        bool $includeEagerDetails = true,
        array $breakGlassAuthManyMaps = [],
        array $commentSummaries = [],
        array $rowComparisons = [],
        ?FxExecutionContext $fxContext = null,
        array $pageHygieneIssues = [],
        array $hygieneRulesByKey = [],
        array $hygieneSensitiveTargets = ['keys' => [], 'attributes' => []],
    ): array {
        $columns = [];
        $hasAttachmentColumns = false;
        $portal = PartnerPortalContext::fromRequest($request);
        $portalGuard = null;

        if ($portal !== null) {
            $portalSensitive = self::resolvePortalSensitiveTargets($builder);
            $portalAllowedCols = $portal->config !== null
                ? array_values(array_intersect($portal->grant->allowedColumns, $portal->config->getAllowedColumns()))
                : $portal->grant->allowedColumns;
            $portalAllowedColSet = array_fill_keys($portalAllowedCols, true);

            foreach ($portalSensitive['keys'] as $sKey => $_) {
                unset($portalAllowedColSet[$sKey]);
            }

            $portalEditableCols = $portal->config !== null
                ? array_values(array_intersect($portal->grant->allowedEditableColumns, $portal->config->getAllowedEditableColumns(), array_keys($portalAllowedColSet)))
                : array_values(array_intersect($portal->grant->allowedEditableColumns, array_keys($portalAllowedColSet)));
            $portalEditableSet = array_fill_keys($portalEditableCols, true);

            $portalAllowBulk = $portal->allowsBulkActions();
            $portalBlockedActions = self::resolvePortalBlockedActionKeys($builder, $portalAllowBulk);
            $portalActions = $portal->config !== null
                ? array_values(array_intersect($portal->grant->allowedActions, $portal->config->getAllowedActions()))
                : $portal->grant->allowedActions;
            $portalActionSet = array_fill_keys($portalActions, true);

            foreach ($portalBlockedActions as $blockedKey => $_) {
                unset($portalActionSet[$blockedKey]);
            }

            $portalAttBase = null;
            $portalToken = $request->route('portalToken');

            if ($portal->allowsAttachmentsView() && is_string($portalToken) && $portalToken !== '') {
                $portalAttUrl = $this->routeRegistry->buildPortalEndpointUrl($table, $config, 'portal.attachment.index', $portalToken);
                if (is_string($portalAttUrl) && $portalAttUrl !== '') {
                    $portalAttBase = strstr($portalAttUrl, '/{', true) ?: $portalAttUrl;
                }
            }

            $portalGuard = [
                'context' => $portal,
                'allowedColumnSet' => $portalAllowedColSet,
                'allowedEditableSet' => $portalEditableSet,
                'allowedActionSet' => $portalActionSet,
                'sensitiveKeys' => $portalSensitive['keys'],
                'blockedActionKeys' => $portalBlockedActions,
                'portalAttBase' => $portalAttBase,
            ];
        }

        foreach ($context->visibleColumns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->activateRequest($request);
            }

            $colKey = $column->getKey();

            if ($portalGuard !== null && ! isset($portalGuard['allowedColumnSet'][$colKey])) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof AttachmentCell) {
                $hasAttachmentColumns = true;
            }

            $colInteractions = [];

            if ($portalGuard === null || isset($portalGuard['allowedEditableSet'][$colKey])) {
                foreach ($component->interactions() as $interaction) {
                    $intName = $interaction->getName();

                    if ($portalGuard !== null && ($intName === 'reveal' || $intName === 'break_glass_reveal')) {
                        continue;
                    }

                    $colInteractions[] = [
                        'interaction' => $interaction,
                        'name' => $intName,
                        'batchMap' => $interactionAuthManyMaps[$colKey][$intName] ?? null,
                    ];
                }
            }

            $columns[] = [
                'column' => $column,
                'key' => $colKey,
                'component' => $component,
                'interactions' => $colInteractions,
                'breakGlass' => ($portalGuard === null && $component instanceof MaskedTextCell && $component->isBreakGlassEnabled())
                    ? $component->getBreakGlassConfig()
                    : null,
                'breakGlassBatchMap' => $portalGuard === null ? ($breakGlassAuthManyMaps[$colKey] ?? null) : null,
            ];
        }

        $rowInteractions = [];

        if ($portalGuard === null && $rowComponent !== null) {
            foreach ($rowComponent->interactions() as $interaction) {
                if (! $interaction instanceof ComponentInteraction) {
                    continue;
                }

                $intName = $interaction->getName();
                $rowInteractions[] = [
                    'interaction' => $interaction,
                    'name' => $intName,
                    'batchMap' => $interactionAuthManyMaps['_row'][$intName] ?? null,
                ];
            }
        }

        $rowActionDescriptors = [];

        foreach ($rowActions as $rowAction) {
            $actionKey = $rowAction->getKey();

            if ($portalGuard !== null && ! isset($portalGuard['allowedActionSet'][$actionKey])) {
                continue;
            }

            $rowActionDescriptors[] = [
                'action' => $rowAction,
                'key' => $actionKey,
                'batchMap' => $actionAuthManyMaps[$actionKey] ?? null,
            ];
        }

        if ($portalGuard !== null) {
            $bulkActions = $portalGuard['context']->allowsBulkActions()
                ? array_values(array_filter(
                    $bulkActions,
                    static fn (Action $bulkAction): bool => isset($portalGuard['allowedActionSet'][$bulkAction->getKey()]),
                ))
                : [];
        }

        $cohortBulkActions = [];

        foreach ($bulkActions as $bulkAction) {
            if ($bulkAction->hasCohortConstraint()) {
                $cohortBulkActions[] = $bulkAction;
            }
        }

        $selectionConfig = $config->getSelectionConfig();
        $usesLockOnEdit = $portalGuard === null && $config->usesLockOnEdit() && $request->user() !== null;
        $timezone = $context->state->timezone;
        $now = $context->state->now;
        $nowCarbon = $now !== ''
            ? CarbonImmutable::parse($now)->setTimezone($timezone)
            : CarbonImmutable::now($timezone);

        $activeMode = TableQueryEngine::resolveActiveViewMode($context);
        $ganttView = $portalGuard === null && $activeMode instanceof GanttView ? $activeMode : null;
        $ganttResourceLabels = $ganttView !== null ? $ganttView->resolveResourceLabelMap($request) : [];
        $activeGroups = TableQueryEngine::resolveActiveGroups($context);

        return [
            'builder' => $builder,
            'endpoint' => $context->endpoint,
            'encoder' => $this->rowKeyEncoders->encoder($config->getRowKeyEncoder()),
            'tableName' => $table->name(),
            'tableScope' => $this->rowKeyEncoders->tableScope($table),
            'routeScope' => $this->rowKeyEncoders->routeScope($table),
            'actorScope' => $this->rowKeyEncoders->actorScope($request),
            'rowKeyColumn' => $config->getRowKey(),
            'versionColumn' => $config->getVersionColumn(),
            'rowComponent' => $portalGuard === null ? $rowComponent : null,
            'isExpandableRow' => $portalGuard === null && $rowComponent instanceof ExpandableRow,
            'isEagerExpandable' => $portalGuard === null && $includeEagerDetails && $rowComponent instanceof ExpandableRow && $rowComponent->getMode() === ExpandMode::Eager,
            'rowInteractions' => $rowInteractions,
            'columns' => $columns,
            'selectionConfig' => $selectionConfig,
            'rowSelectionEnabled' => $portalGuard !== null
                ? $bulkActions !== []
                : $this->isRowSelectionEnabled($config, $selectionConfig, $builder->bulkActions()),
            'hasRowPinning' => $portalGuard === null && $config->allowsRowPinning(),
            'broadcastEnabled' => $portalGuard === null && ($broadcastEnabled ?? ($config->getBroadcastConfig($request) !== null)),
            'usesLockOnEdit' => $usesLockOnEdit,
            'rowLockManager' => $usesLockOnEdit && $rowLockMap === null ? $this->resolveRowLockManager() : null,
            'rowLockMap' => $portalGuard === null ? $rowLockMap : null,
            'timezone' => $timezone,
            'nowCarbon' => $nowCarbon,
            'rowActions' => $rowActionDescriptors,
            'bulkActions' => $bulkActions,
            'cohortBulkActions' => $cohortBulkActions,
            'treeState' => $portalGuard === null ? $treeState : null,
            'ganttView' => $ganttView,
            'ganttResourceLabels' => $ganttResourceLabels,
            'commentSummaries' => ($portalGuard === null || $portalGuard['context']->allowsCommentsView()) ? $commentSummaries : [],
            'attachmentService' => $hasAttachmentColumns ? $this->resolveAttachmentService() : null,
            'rowComparisons' => $portalGuard === null ? $rowComparisons : [],
            'activeGroups' => $activeGroups,
            'hasMultiLevelGroups' => $portalGuard === null && count($activeGroups) > 1,
            'fxContext' => $portalGuard === null ? $fxContext : null,
            'pageHygieneIssues' => $portalGuard === null ? $pageHygieneIssues : [],
            'hygieneRulesByKey' => $portalGuard === null ? $hygieneRulesByKey : [],
            'hygieneSensitiveTargets' => $portalGuard === null ? $hygieneSensitiveTargets : ['keys' => [], 'attributes' => []],
            'portalGuard' => $portalGuard,
        ];
    }

    /**
     * @param  array{
     *     builder: TableBuilder,
     *     endpoint: string,
     *     encoder: RowKeyEncoder,
     *     tableName: string,
     *     tableScope: string,
     *     routeScope: string,
     *     actorScope: string|null,
     *     rowKeyColumn: string,
     *     versionColumn: string|null,
     *     rowComponent: RowComponent<mixed>|null,
     *     isExpandableRow: bool,
     *     isEagerExpandable: bool,
     *     rowInteractions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *     columns: list<array{
     *         column: Column<mixed>,
     *         key: string,
     *         component: CellComponent<mixed>,
     *         interactions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *         breakGlass: BreakGlassRevealConfig|null,
     *         breakGlassBatchMap: array<string|int, bool>|null,
     *     }>,
     *     selectionConfig: SelectionConfig|null,
     *     rowSelectionEnabled: bool,
     *     hasRowPinning: bool,
     *     broadcastEnabled: bool,
     *     usesLockOnEdit: bool,
     *     rowLockManager: RowLockManager|null,
     *     rowLockMap: array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null,
     *     timezone: string,
     *     nowCarbon: CarbonImmutable,
     *     rowActions: list<array{action: Action<mixed>, key: string, batchMap: array<string|int, bool>|null}>,
     *     bulkActions: list<Action<mixed>>,
     *     cohortBulkActions: list<Action<mixed>>,
     *     treeState: TreeExecutionState|null,
     *     ganttView: GanttView|null,
     *     ganttResourceLabels: array<string, string>,
     *     commentSummaries: array<string, RowCommentsSummary>,
     *     attachmentService: AttachmentService|null,
     *     rowComparisons: array<string, array<string, array<string, mixed>>>,
     *     activeGroups: list<RowGroup>,
     *     hasMultiLevelGroups: bool,
     *     fxContext: FxExecutionContext|null,
     *     pageHygieneIssues: array<string, list<HygieneIssueData>>,
     *     hygieneRulesByKey: array<string, HygieneRule>,
     *     hygieneSensitiveTargets: array{keys: array<string, true>, attributes: array<string, true>},
     *     portalGuard: array{
     *         context: PartnerPortalContext,
     *         allowedColumnSet: array<string, bool>,
     *         allowedEditableSet: array<string, bool>,
     *         allowedActionSet: array<string, bool>,
     *         sensitiveKeys: array<string, true>,
     *         blockedActionKeys: array<string, true>,
     *         portalAttBase: string|null,
     *     }|null,
     * }  $rowCtx
     * @param  array<string, true>  $pageUnconvertibleRows
     * @return array<string, mixed>
     */
    private function serializeSingleRow(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $context,
        mixed $row,
        Request $request,
        array $rowCtx,
        array &$pageUnconvertibleRows = [],
    ): array {
        $rawKey = data_get($row, $rowCtx['rowKeyColumn']);

        if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
            throw InvalidRowKeyException::malformed();
        }

        $encodedKey = $rowCtx['encoder']->encode(
            $rawKey,
            $rowCtx['tableScope'],
            $rowCtx['routeScope'],
            $rowCtx['actorScope'],
        );

        $version = $this->resolveRowVersionFromColumn($rowCtx['versionColumn'], $row);
        $rowComponent = $rowCtx['rowComponent'];

        $cells = [];
        $componentProps = [];
        $cellMeta = [];
        $interactionsMap = [];

        $rowKeyStr = (string) $rawKey;
        $rowComparisonMap = $rowCtx['rowComparisons'][$rowKeyStr] ?? [];

        foreach ($rowCtx['columns'] as $colMeta) {
            $column = $colMeta['column'];
            $colKey = $colMeta['key'];
            $component = $colMeta['component'];
            $rawValue = $column->extractValue($row);

            if ($component instanceof AttachmentCell && $rowCtx['attachmentService'] !== null) {
                $cells[$colKey] = $rowCtx['attachmentService']->buildCellValue(
                    table: $table,
                    config: $config,
                    column: $column,
                    cell: $component,
                    row: $row,
                    encodedRowKey: $encodedKey,
                    request: $request,
                    isEmbed: $rowCtx['endpoint'] === 'embed',
                );
            } else {
                $cells[$colKey] = $component->serializeValue($rawValue, $row);
            }

            $rowProps = $component->rowProps($row, $rawValue, $request);

            if ($component instanceof ApprovalStatusCell) {
                $cells[$colKey] = $rowProps !== [] ? $rowProps : null;
            }

            if ($rowProps !== []) {
                $componentProps[$colKey] = $rowProps;
            }

            $resolvedCellMeta = $column->resolveCellMeta($row, $rawValue, $rowCtx['timezone'], $rowCtx['nowCarbon']);

            if (isset($rowComparisonMap[$colKey]) && ! $column->isSensitive()) {
                $resolvedCellMeta['comparison'] = $rowComparisonMap[$colKey];
            }

            $fxContext = $rowCtx['fxContext'];

            if ($fxContext !== null
                && $fxContext->active
                && $fxContext->reportingCurrency !== null
                && $component instanceof MoneyCell
                && ! $column->isSensitive()
                && $rawValue !== null
                && is_numeric($rawValue)
            ) {
                $fxCellMeta = $this->resolveRowCellFxMeta(
                    fxContext: $fxContext,
                    component: $component,
                    row: $row,
                    rawValue: $rawValue,
                    rowKeyStr: $rowKeyStr,
                    pageUnconvertibleRows: $pageUnconvertibleRows,
                );

                if ($fxCellMeta !== null) {
                    $resolvedCellMeta['fx'] = $fxCellMeta;
                }
            }

            if ($resolvedCellMeta !== []) {
                $cellMeta[$colKey] = $resolvedCellMeta;
            }

            $allowedColInteractions = [];

            foreach ($colMeta['interactions'] as $intMeta) {
                $authorized = $this->resolveBatchAuthorization($intMeta['batchMap'], $rawKey, $encodedKey)
                    ?? PolicyResolver::authorizeInteraction($intMeta['interaction'], $table, $config, $request, $row, $column);

                if ($authorized) {
                    $allowedColInteractions[] = $intMeta['name'];
                }
            }

            if ($colMeta['breakGlass'] instanceof BreakGlassRevealConfig) {
                $bgAuthorized = $this->resolveBatchAuthorization($colMeta['breakGlassBatchMap'], $rawKey, $encodedKey)
                    ?? PolicyResolver::authorizeBreakGlassReveal($colMeta['breakGlass'], $table, $config, $request, $row, $column);

                if ($bgAuthorized) {
                    $allowedColInteractions[] = 'break_glass_reveal';
                }
            }

            if ($allowedColInteractions !== []) {
                $interactionsMap[$colKey] = $allowedColInteractions;
            }
        }

        $isExpandable = false;

        if ($rowComponent !== null) {
            $rowCompProps = $rowComponent->rowProps($row, $request);

            if ($rowCompProps !== []) {
                $componentProps['_row'] = $rowCompProps;
            }

            if ($rowCtx['isExpandableRow']) {
                /** @var ExpandableRow<mixed> $expandable */
                $expandable = $rowComponent;
                $isExpandable = PolicyResolver::authorizeExpandableRow($expandable, $table, $config, $request, $row);

                if ($isExpandable && $rowCtx['isEagerExpandable']) {
                    $componentProps['_row']['detail'] = $this->serializeRowDetail(
                        table: $table,
                        config: $config,
                        expandable: $expandable,
                        row: $row,
                        encodedRowKey: $encodedKey,
                        request: $request,
                    );
                }
            }

            $allowedRowInteractions = [];

            foreach ($rowCtx['rowInteractions'] as $intMeta) {
                $authorized = $this->resolveBatchAuthorization($intMeta['batchMap'], $rawKey, $encodedKey)
                    ?? PolicyResolver::authorizeInteraction($intMeta['interaction'], $table, $config, $request, $row);

                if ($authorized) {
                    $allowedRowInteractions[] = $intMeta['name'];
                }
            }

            if ($allowedRowInteractions !== []) {
                $interactionsMap['_row'] = $allowedRowInteractions;
            }
        }

        $selectionConfig = $rowCtx['selectionConfig'];
        $rowSelectionEnabled = $rowCtx['rowSelectionEnabled'];

        $isSelectable = $rowSelectionEnabled
            ? ($selectionConfig === null || $selectionConfig->isRowSelectable($row, $request))
            : false;

        $unselectableReason = ($rowSelectionEnabled && ! $isSelectable && $selectionConfig !== null)
            ? $selectionConfig->unselectableReason($row, $request)
            : null;

        $selectionCohort = $selectionConfig !== null ? $selectionConfig->resolveCohort($row) : [];

        foreach ($rowCtx['cohortBulkActions'] as $bulkAction) {
            $selectionCohort = array_merge($selectionCohort, $bulkAction->resolveCohort($row));
        }

        $allowedBulkActions = [];

        foreach ($rowCtx['bulkActions'] as $bulkAction) {
            if ($bulkAction->isRowEligible($row, $request) && PolicyResolver::authorizeAction($bulkAction, $table, $config, $request, $row)) {
                $allowedBulkActions[] = $bulkAction->getKey();
            }
        }

        $allowedRowActions = [];
        $actionMeta = [];

        foreach ($rowCtx['rowActions'] as $actionDescriptor) {
            $rowAction = $actionDescriptor['action'];
            $authorized = $this->resolveBatchAuthorization($actionDescriptor['batchMap'], $rawKey, $encodedKey)
                ?? PolicyResolver::authorizeAction($rowAction, $table, $config, $request, $row);
            $actionKey = $actionDescriptor['key'];

            if (! $authorized) {
                if (
                    $rowAction->showsWhenDisabled()
                    && PolicyResolver::authorizeActionForSchema($rowAction, $table, $config, $request)
                ) {
                    $disabledReason = $rowAction->resolveDisabledReason($row, $request);

                    if ($disabledReason !== null && $disabledReason !== '') {
                        $allowedRowActions[] = $actionKey;
                        $meta = $rowAction->resolveRowMeta($row, $request);
                        $meta['disabled_reason'] = $disabledReason;
                        $actionMeta[$actionKey] = $meta;
                    }
                }

                continue;
            }

            $allowedRowActions[] = $actionKey;
            $meta = $rowAction->resolveRowMeta($row, $request);

            if ($meta !== []) {
                $actionMeta[$actionKey] = $meta;
            }
        }

        $lockedBy = null;

        if ($rowCtx['usesLockOnEdit']) {
            $lockedBy = $rowCtx['rowLockMap'] !== null
                ? ($rowCtx['rowLockMap'][(string) $rawKey] ?? null)
                : $rowCtx['rowLockManager']?->otherHolder($rowCtx['tableName'], $rawKey, $request);
        }

        $serializedRow = [
            '_key' => $encodedKey,
            '_ref' => $rowCtx['broadcastEnabled'] ? TableBroadcastHelper::encodeRef($rowCtx['tableName'], $rawKey) : null,
            '_version' => $version,
            '_tone' => $table->rowTone($row),
            '_url' => $rowCtx['portalGuard'] !== null ? null : $table->rowUrl($row, $request),
            '_expandable' => $isExpandable,
            '_pinned' => $rowCtx['hasRowPinning'] ? $config->resolveRowPin($row, $request) : null,
            '_locked_by' => $lockedBy,
            '_selectable' => $isSelectable,
            '_unselectable_reason' => $unselectableReason,
            '_selection_cohort' => $selectionCohort,
            '_bulk_actions' => $allowedBulkActions,
            '_actions' => $allowedRowActions,
            '_action_meta' => $actionMeta,
            '_interactions' => $interactionsMap,
            '_component_props' => $componentProps,
            '_cell_meta' => $cellMeta,
            'cells' => $cells,
            'meta' => [],
        ];

        $commentSummary = $rowCtx['commentSummaries'][(string) $rawKey] ?? null;

        if ($commentSummary instanceof RowCommentsSummary && $commentSummary->total > 0) {
            $serializedRow['_comments'] = $commentSummary->toArray();
        }

        $rowHygieneIssues = $rowCtx['pageHygieneIssues'][$rowKeyStr] ?? [];

        if ($rowHygieneIssues !== []) {
            $hygieneMeta = $this->buildSanitizedRowHygieneMeta(
                $rowHygieneIssues,
                $rowCtx['hygieneRulesByKey'],
                $rowCtx['hygieneSensitiveTargets'],
            );

            if ($hygieneMeta !== null) {
                $serializedRow['_hygiene'] = $hygieneMeta;
            }
        }

        if ($rowCtx['hasMultiLevelGroups']) {
            $groupPath = TableQueryEngine::computeRowGroupPath(
                $row,
                $rowCtx['activeGroups'],
                $rowCtx['timezone'],
            );

            if ($groupPath !== '') {
                $serializedRow['meta']['_group_path'] = $groupPath;
            }
        }

        $treeState = $rowCtx['treeState'];

        if ($treeState instanceof TreeExecutionState) {
            $treeNode = $treeState->getNode($rawKey);

            if ($treeNode !== null) {
                $treeView = $treeState->view;
                $parentRawId = $treeNode['parent_id'];
                $parentKey = $parentRawId !== null
                    ? $rowCtx['encoder']->encode(
                        $parentRawId,
                        $rowCtx['tableScope'],
                        $rowCtx['routeScope'],
                        $rowCtx['actorScope'],
                    )
                    : null;

                $ancestorKeys = [];

                foreach ($treeNode['ancestor_ids'] as $ancRawId) {
                    $ancestorKeys[] = $rowCtx['encoder']->encode(
                        $ancRawId,
                        $rowCtx['tableScope'],
                        $rowCtx['routeScope'],
                        $rowCtx['actorScope'],
                    );
                }

                $canReparent = $treeView->isReparentable()
                    && PolicyResolver::authorizeTreeReparentForRow($treeView, $table, $config, $request, $row);
                $canAcceptChildren = ! $treeNode['depth_capped']
                    && $treeView->evaluatesAcceptChildren($row, $request);

                $treeMeta = [
                    'parent_key' => $parentKey,
                    'depth' => $treeNode['depth'],
                    'has_children' => $treeNode['has_children'],
                    'children_count' => $treeNode['children_count'],
                    'is_leaf' => ! $treeNode['has_children'],
                    'expanded' => $treeNode['expanded'],
                    'matched' => $treeNode['matched'],
                    'is_ancestor_context' => $treeNode['is_ancestor_context'],
                    'depth_capped' => $treeNode['depth_capped'],
                    'can_reparent' => $canReparent,
                    'can_accept_children' => $canAcceptChildren,
                ];

                if ($ancestorKeys !== []) {
                    $treeMeta['ancestor_keys'] = $ancestorKeys;
                }

                if ($treeNode['rollups'] !== []) {
                    $authorizedRollups = $treeView->filterAuthorizedRollupValues(
                        $treeNode['rollups'],
                        $rowCtx['builder'],
                        $request,
                        $rowCtx['endpoint'],
                        $config,
                    );

                    if ($authorizedRollups !== []) {
                        $treeMeta['rollups'] = $authorizedRollups;
                    }
                }

                $serializedRow['_tree'] = $treeMeta;
            }
        }

        if ($rowCtx['ganttView'] instanceof GanttView) {
            $serializedRow['meta']['gantt'] = $rowCtx['ganttView']->serializeRowMeta(
                row: $row,
                request: $request,
                rowCtx: [
                    'encoder' => $rowCtx['encoder'],
                    'tableScope' => $rowCtx['tableScope'],
                    'routeScope' => $rowCtx['routeScope'],
                    'actorScope' => $rowCtx['actorScope'],
                    'timezone' => $rowCtx['timezone'],
                    'rowRawKey' => $rawKey,
                    'rowEncodedKey' => $encodedKey,
                    'resourceLabels' => $rowCtx['ganttResourceLabels'],
                ],
                table: $table,
                config: $config,
            );
        }

        $transformed = $table->transformRow($serializedRow, $row, $context);
        $portalGuard = $rowCtx['portalGuard'];

        if ($portalGuard !== null) {
            return self::sanitizeRowForPartnerPortal(
                row: $transformed,
                portal: $portalGuard['context'],
                allowedColumnSet: $portalGuard['allowedColumnSet'],
                allowedEditableSet: $portalGuard['allowedEditableSet'],
                allowedActionSet: $portalGuard['allowedActionSet'],
                sensitiveKeys: $portalGuard['sensitiveKeys'],
                portalAttBase: $portalGuard['portalAttBase'],
                blockedActionKeys: $portalGuard['blockedActionKeys'],
            );
        }

        return $transformed;
    }

    /**
     * @param  array<string|int, bool>|null  $batchMap
     */
    private function resolveBatchAuthorization(
        ?array $batchMap,
        string|int $rawKey,
        string $encodedKey,
    ): ?bool {
        if ($batchMap === null) {
            return null;
        }

        if (array_key_exists($encodedKey, $batchMap)) {
            return (bool) $batchMap[$encodedKey];
        }

        if (array_key_exists($rawKey, $batchMap)) {
            return (bool) $batchMap[$rawKey];
        }

        return null;
    }

    /**
     * Serialize an expandable row's RowDetail panel including actions and scoped child sub-tables.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  ExpandableRow<mixed>  $expandable
     * @return array{
     *     row_key: string,
     *     version: string|null,
     *     heading: string|null,
     *     sections: list<array<string, mixed>>,
     *     actions: list<array<string, mixed>>,
     *     sub_tables: array<string, array<string, mixed>>,
     * }
     */
    public function serializeRowDetail(
        AbstractTable $table,
        TableConfig $config,
        ExpandableRow $expandable,
        mixed $row,
        string $encodedRowKey,
        Request $request,
    ): array {
        $detail = $expandable->buildDetail($row, $request);
        $version = $this->resolveRowVersion($config, $row);

        $actionsPayload = $this->serializeDetailActions($detail->getActionItems(), $table, $config, $row, $request);

        $parentContext = $table->context();
        $rootTableClass = $parentContext->rootTableClass() ?? $table::class;
        $rootRoutePrefix = $parentContext->rootRoutePrefix() ?? $config->getRouteNamePrefix();
        $container = Container::getInstance();

        $rootTable = $rootTableClass === $table::class
            ? $table
            : $container->make($rootTableClass)->withContext($parentContext)->forRoutePrefix($rootRoutePrefix);

        $rootTableScope = $this->rowKeyEncoders->tableScope($rootTable);
        $rootRouteScope = $this->rowKeyEncoders->routeScope($rootTable);
        $scopeTokenHelper = $this->resolveScopeTokens();

        $subTablesPayload = [];
        $blockedSubTableKeys = [];

        foreach ($detail->getSubTables() as $subKey => $subDef) {
            $chain = $parentContext->scopeChain();
            $chain[] = [
                'type' => 'sub_table',
                'key' => $subKey,
                'row_key' => $encodedRowKey,
            ];

            $scopeToken = $scopeTokenHelper->encode($chain, $rootTableScope, $rootRouteScope);
            $childContext = $parentContext
                ->withPrefill(null)
                ->withBoundParent($table, $row)
                ->withScope($scopeToken, $rootTableClass, $rootRoutePrefix, $chain);

            /** @var AbstractTable<mixed> $subTable */
            $subTable = $container->make($subDef->tableClass)->withContext($childContext);
            $subTable = $subDef->apply($subTable, $row, $request);

            $subTable = $subTable->withContext(
                $subTable->context()
                    ->withBoundParent($table, $row)
                    ->withScope($scopeToken, $rootTableClass, $rootRoutePrefix, $chain),
            );

            $subConfig = $subTable->resolveConfig();

            if (! PolicyResolver::authorizeTable($subTable, $subConfig, $request)) {
                $blockedSubTableKeys[$subKey] = true;

                continue;
            }

            $subTablesPayload[$subKey] = $subTable->toInertiaProp($this->duplicateCleanSubRequest($request));
        }

        $sections = $this->filterUnauthorizedSubTableSections($detail->toSectionsArray(), $blockedSubTableKeys);
        $historyConfig = $config->getChangeHistoryConfig();
        $allowHistorySection = $historyConfig !== null
            && PolicyResolver::authorizeChangeHistoryView($historyConfig, $table, $config, $request, $row);

        if (! $allowHistorySection) {
            $sections = $this->stripChangeHistoryDetailSections($sections);
        }

        return [
            'row_key' => $encodedRowKey,
            'version' => $version,
            'heading' => $detail->getHeading(),
            'sections' => $sections,
            'actions' => $actionsPayload,
            'sub_tables' => $subTablesPayload,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, bool>  $blockedSubTableKeys
     * @return list<array<string, mixed>>
     */
    private function filterUnauthorizedSubTableSections(array $sections, array $blockedSubTableKeys): array
    {
        if ($blockedSubTableKeys === []) {
            return $sections;
        }

        $filtered = [];

        foreach ($sections as $section) {
            $type = $section['type'] ?? null;

            if ($type === 'sub_table') {
                $subKey = $section['data']['sub_table_key'] ?? null;

                if (is_string($subKey) && isset($blockedSubTableKeys[$subKey])) {
                    continue;
                }
            } elseif ($type === 'tabs' && is_array($section['data']['tabs'] ?? null)) {
                $tabs = [];

                foreach ($section['data']['tabs'] as $tabEntry) {
                    if (! is_array($tabEntry)) {
                        continue;
                    }

                    $tabSections = is_array($tabEntry['sections'] ?? null)
                        ? $this->filterUnauthorizedSubTableSections($tabEntry['sections'], $blockedSubTableKeys)
                        : [];
                    $tabEntry['sections'] = $tabSections;
                    $tabs[] = $tabEntry;
                }

                $section['data']['tabs'] = $tabs;
            }

            $filtered[] = $section;
        }

        return $filtered;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @param  AbstractTable<mixed>  $table
     * @return list<array<string, mixed>>
     */
    private function serializeDetailActions(
        array $items,
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        Request $request,
    ): array {
        $serialized = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                $children = [];

                foreach ($item->getActions() as $child) {
                    if (PolicyResolver::authorizeAction($child, $table, $config, $request, $row)) {
                        $children[] = $this->serializeDetailSingleAction($child, $row, $request);
                    }
                }

                if ($children !== []) {
                    $groupSchema = $item->toSchema($request, false);

                    if ($groupSchema !== null) {
                        $groupSchema['actions'] = $children;
                        $serialized[] = $groupSchema;
                    }
                }

                continue;
            }

            if ($item instanceof Action && PolicyResolver::authorizeAction($item, $table, $config, $request, $row)) {
                $serialized[] = $this->serializeDetailSingleAction($item, $row, $request);
            }
        }

        return $serialized;
    }

    /**
     * @param  Action<mixed>  $action
     * @return array<string, mixed>
     */
    private function serializeDetailSingleAction(Action $action, mixed $row, Request $request): array
    {
        $schema = $action->toSchemaForRow($row, $request, forBulk: false);
        $schema['label'] = $action->getLabel($row, $request);

        if ($action->getType() === ActionType::Route) {
            $meta = $action->resolveRowMeta($row, $request);

            if (isset($meta['url']) && is_string($meta['url'])) {
                $schema['route']['url'] = $meta['url'];
            }

            if (isset($meta['payload']) && is_array($meta['payload'])) {
                $schema['route']['payload'] = $meta['payload'];
            }
        }

        return $schema;
    }

    private function duplicateCleanSubRequest(Request $request): Request
    {
        $subRequest = $request->duplicate(query: []);
        $subRequest->setUserResolver($request->getUserResolver());
        $subRequest->setRouteResolver($request->getRouteResolver());

        if ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }

        return $subRequest;
    }

    private function resolveScopeTokens(): SubTableScopeToken
    {
        if ($this->scopeTokens !== null) {
            return $this->scopeTokens;
        }

        $container = Container::getInstance();

        return $container->bound(SubTableScopeToken::class)
            ? $container->make(SubTableScopeToken::class)
            : new SubTableScopeToken;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @param  AbstractTable<mixed>  $table
     * @return list<array<string, mixed>>
     */
    private function serializeActionsSchema(
        array $items,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        bool $forBulk,
    ): array {
        $schemas = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                $children = [];

                foreach ($item->getActions() as $child) {
                    if (PolicyResolver::authorizeActionForSchema($child, $table, $config, $request)) {
                        $children[] = $child->toSchema($request, $forBulk);
                    }
                }

                if ($children !== []) {
                    $groupSchema = $item->toSchema($request, $forBulk);

                    if ($groupSchema !== null) {
                        $groupSchema['actions'] = $children;
                        $schemas[] = $groupSchema;
                    }
                }

                continue;
            }

            if ($item instanceof Action && PolicyResolver::authorizeActionForSchema($item, $table, $config, $request)) {
                $schemas[] = $item->toSchema($request, $forBulk);
            }
        }

        return $schemas;
    }

    /**
     * @param  list<array<string, mixed>>  $bulkActionsSchema
     */
    private function schemaHasMergeAction(array $bulkActionsSchema): bool
    {
        foreach ($bulkActionsSchema as $entry) {
            if (($entry['type'] ?? null) === 'group' && is_array($entry['actions'] ?? null)) {
                foreach ($entry['actions'] as $child) {
                    if (is_array($child) && is_array($child['merge_config'] ?? null)) {
                        return true;
                    }
                }

                continue;
            }

            if (is_array($entry['merge_config'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return list<Action<mixed>>
     */
    private function flattenAuthorizedActions(array $items, Request $request): array
    {
        $flat = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                foreach ($item->getActions() as $child) {
                    $flat[] = $child;
                }

                continue;
            }

            if ($item instanceof Action) {
                $flat[] = $item;
            }
        }

        return $flat;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $bulkActions
     */
    private function isRowSelectionEnabled(
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        array $bulkActions,
    ): bool {
        if ($config->hasExplicitRowSelection()) {
            return $config->allowsRowSelection();
        }

        return $selectionConfig !== null || $bulkActions !== [];
    }

    private function isSelectAllMatchingEnabled(TableConfig $config, ?SelectionConfig $selectionConfig): bool
    {
        return $config->allowsSelectAllMatching()
            && ($selectionConfig === null || $selectionConfig->getAllowSelectAllMatching() !== false);
    }

    /**
     * @return list<string>
     */
    private function resolveRtlLocales(): array
    {
        $locales = ContainerConfig::get('tabula.localization.rtl_locales', ['ar', 'he', 'fa', 'ur']);

        if (! is_array($locales)) {
            return ['ar', 'he', 'fa', 'ur'];
        }

        return array_values(array_map('strval', $locales));
    }

    private function resolveDefaultPinSelectedRows(): bool
    {
        return ContainerConfig::bool('tabula.defaults.pin_selected_rows', true);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
    }

    private function resolveRowLockManager(): RowLockManager
    {
        if ($this->rowLocks !== null) {
            return $this->rowLocks;
        }

        $container = Container::getInstance();

        return $container->bound(RowLockManager::class)
            ? $container->make(RowLockManager::class)
            : new RowLockManager;
    }

    private function resolveCommentService(): CommentService
    {
        return $this->commentService ?? CommentService::resolveInstance();
    }

    private function resolveSnapshotManager(): SnapshotManager
    {
        if ($this->snapshotManager !== null) {
            return $this->snapshotManager;
        }

        $container = Container::getInstance();

        return $container->bound(SnapshotManager::class)
            ? $container->make(SnapshotManager::class)
            : new SnapshotManager;
    }

    private function resolveFrozenSnapshotManager(): FrozenSnapshotManager
    {
        if ($this->frozenSnapshotManager !== null) {
            return $this->frozenSnapshotManager;
        }

        $container = Container::getInstance();

        return $container->bound(FrozenSnapshotManager::class)
            ? $container->make(FrozenSnapshotManager::class)
            : new FrozenSnapshotManager;
    }

    private function resolvePromptLibraryManager(): AiPromptLibraryManager
    {
        if ($this->promptLibraryManager !== null) {
            return $this->promptLibraryManager;
        }

        $container = Container::getInstance();

        return $container->bound(AiPromptLibraryManager::class)
            ? $container->make(AiPromptLibraryManager::class)
            : new AiPromptLibraryManager;
    }

    private function resolveChangeHistorySerializer(): ChangeHistorySerializer
    {
        if ($this->changeHistorySerializer !== null) {
            return $this->changeHistorySerializer;
        }

        $container = Container::getInstance();

        return $container->bound(ChangeHistorySerializer::class)
            ? $container->make(ChangeHistorySerializer::class)
            : new ChangeHistorySerializer;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    private function stripChangeHistoryDetailSections(array $sections): array
    {
        $filtered = [];

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }

            $type = $section['type'] ?? null;

            if ($type === 'change_history') {
                continue;
            }

            if ($type === 'tabs' && is_array($section['data']['tabs'] ?? null)) {
                $tabs = [];

                foreach ($section['data']['tabs'] as $tabEntry) {
                    if (! is_array($tabEntry)) {
                        continue;
                    }

                    $tabEntry['sections'] = is_array($tabEntry['sections'] ?? null)
                        ? $this->stripChangeHistoryDetailSections($tabEntry['sections'])
                        : [];
                    $tabs[] = $tabEntry;
                }

                $section['data']['tabs'] = $tabs;
            }

            $filtered[] = $section;
        }

        return $filtered;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Column<mixed>>  $allColumns
     * @return array<string, mixed>|null
     */
    private function serializeExportsSchema(
        mixed $exportConfig,
        bool $exportsEnabled,
        AbstractTable $table,
        array $visibleColumns,
        Request $request,
        array $allColumns = [],
    ): ?array {
        if (! $exportsEnabled || ! $exportConfig instanceof ExportConfig) {
            return null;
        }

        $evaluator = $this->resolveGovernanceEvaluator();
        $governance = $evaluator->resolveConfig($exportConfig, $table);
        $governanceSchema = $governance !== null
            ? $evaluator->buildSchema($governance, $visibleColumns, $request, $allColumns)
            : null;

        return $exportConfig->toSchema($request, $governanceSchema);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>|null
     */
    private function serializeImportsSchema(
        ?ImportConfig $importConfig,
        bool $importsEnabled,
        bool $mappingProfilesEnabled,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): ?array {
        if (! $importsEnabled || $importConfig === null) {
            return null;
        }

        $schema = $importConfig->toSchema();

        if (! $mappingProfilesEnabled) {
            return $schema;
        }

        $profileConfig = $importConfig->getMappingProfileConfig();
        $upsertBy = $importConfig->getUpsertBy();
        $storeServerBacked = $profileConfig !== null
            && $this->resolveImportProfileManager()->resolveForTable($importConfig)->isServerBacked();
        $canManage = PolicyResolver::authorizeManageImportProfiles($importConfig, $table, $config, $request);
        $canShare = $canManage && PolicyResolver::authorizeShareImportProfiles($importConfig, $table, $config, $request);

        $rawAutoThreshold = ContainerConfig::get('tabula.imports.profiles.auto_apply_threshold', 0.85);
        $autoThreshold = $profileConfig !== null
            ? $profileConfig->getAutoApplyThreshold()
            : (is_numeric($rawAutoThreshold) ? max(0.0, min(1.0, (float) $rawAutoThreshold)) : 0.85);

        $maxPerTable = $profileConfig !== null
            ? $profileConfig->getMaxProfilesPerTable()
            : max(1, ContainerConfig::int('tabula.imports.profiles.max_profiles_per_table', 50));

        $maxTransformsPerColumn = $profileConfig !== null
            ? $profileConfig->getMaxTransformsPerColumn()
            : max(1, ContainerConfig::int('tabula.imports.transforms.max_transforms_per_column', 5));

        $allowedTransforms = $profileConfig !== null
            ? $profileConfig->getAllowedTransforms()
            : ImportTransformType::cases();

        $sanitizer = $this->resolveImportProfileSanitizer();
        $presetProfiles = [];

        foreach ($importConfig->getPresetMappingProfiles() as $preset) {
            $sanitized = $sanitizer->sanitize(
                $preset->toData($table->name()),
                $importConfig,
                $profileConfig,
                $request,
            );
            $presetProfiles[] = $sanitized['profile']->toWireArray(
                canEdit: false,
                canDelete: false,
                asJsonObjects: true,
            );
        }

        $schema['mapping_profiles'] = [
            'enabled' => true,
            'can_manage' => $canManage,
            'can_share' => $canShare,
            'store_server_backed' => $storeServerBacked,
            'auto_apply_threshold' => $autoThreshold,
            'max_profiles_per_table' => $maxPerTable,
            'allow_custom_transforms' => $profileConfig?->allowsCustomTransforms() ?? true,
            'allow_default_values' => $profileConfig?->allowsDefaultValues() ?? true,
            'allow_match_mode_override' => $profileConfig?->allowsMatchModeOverride() ?? true,
            'default_match_mode' => ImportMatchMode::defaultForUpsertBy($upsertBy)->value,
            'available_transforms' => array_map(
                static fn (ImportTransformType $t): string => $t->value,
                $allowedTransforms,
            ),
            'available_match_modes' => array_map(
                static fn (ImportMatchMode $m): string => $m->value,
                ImportMatchMode::availableForUpsertBy($upsertBy),
            ),
            'upsert_by' => $upsertBy,
            'preset_profiles' => $presetProfiles,
            'max_transforms_per_column' => $maxTransformsPerColumn,
        ];

        return $schema;
    }

    private function resolveImportProfileManager(): ImportMappingProfileManager
    {
        if ($this->importProfileManager !== null) {
            return $this->importProfileManager;
        }

        $container = Container::getInstance();

        return $container->bound(ImportMappingProfileManager::class)
            ? $container->make(ImportMappingProfileManager::class)
            : new ImportMappingProfileManager;
    }

    private function resolveImportProfileSanitizer(): ImportProfileSanitizer
    {
        if ($this->importProfileSanitizer !== null) {
            return $this->importProfileSanitizer;
        }

        $container = Container::getInstance();

        return $container->bound(ImportProfileSanitizer::class)
            ? $container->make(ImportProfileSanitizer::class)
            : new ImportProfileSanitizer;
    }

    private function resolveGovernanceEvaluator(): ExportGovernanceEvaluator
    {
        if ($this->governanceEvaluator !== null) {
            return $this->governanceEvaluator;
        }

        $container = Container::getInstance();

        return $container->bound(ExportGovernanceEvaluator::class)
            ? $container->make(ExportGovernanceEvaluator::class)
            : new ExportGovernanceEvaluator($this->preferenceManager);
    }

    private function resolveQuotaManager(): ExportQuotaManager
    {
        if ($this->quotaManager !== null) {
            return $this->quotaManager;
        }

        $container = Container::getInstance();

        return $container->bound(ExportQuotaManager::class)
            ? $container->make(ExportQuotaManager::class)
            : new ExportQuotaManager;
    }

    private function resolveAttachmentService(): AttachmentService
    {
        if ($this->attachmentService !== null) {
            return $this->attachmentService;
        }

        return Container::getInstance()->make(AttachmentService::class);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{has_definition: bool, index: bool, upload: bool, delete: bool}
     */
    private function resolveAttachmentRouteCapabilities(AbstractTable $table, TableConfig $config): array
    {
        $scopeToken = $table->context()->scopeToken();
        $isScoped = $scopeToken !== null && $scopeToken !== '';

        $definition = $isScoped
            ? $this->routeRegistry->resolveForTable(
                $table->context()->rootTableClass() ?? $table::class,
                $table->context()->rootRoutePrefix() ?? $config->getRouteNamePrefix(),
            )
            : $this->routeRegistry->resolveForTable($table::class, $config->getRouteNamePrefix());

        if ($definition === null) {
            return ['has_definition' => false, 'index' => true, 'upload' => true, 'delete' => true];
        }

        $prefix = $isScoped ? 'scoped.' : '';

        return [
            'has_definition' => true,
            'index' => isset($definition->endpoints[$prefix.'attachment.index']),
            'upload' => isset($definition->endpoints[$prefix.'attachment.upload']),
            'delete' => isset($definition->endpoints[$prefix.'attachment.delete']),
        ];
    }

    private function resolveActorResolver(): ActorResolver
    {
        if ($this->actorResolver !== null) {
            return $this->actorResolver;
        }

        $container = Container::getInstance();

        return $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;
    }

    /**
     * @return array{
     *     highlight_key: string|null,
     *     open_key: string|null,
     *     highlight_row: array<string, mixed>|null,
     *     open_row: array<string, mixed>|null,
     *     open_detail: array<string, mixed>|null,
     * }|null
     */
    private function resolveDeepLink(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Request $request,
    ): ?array {
        $prefix = $config->getUrlParamPrefix();
        $rawHighlight = $prefix !== null && $prefix !== ''
            ? $request->query("{$prefix}.highlight")
            : $request->query('highlight');
        $rawOpen = $prefix !== null && $prefix !== ''
            ? $request->query("{$prefix}.open")
            : $request->query('open');

        $highlightToken = is_string($rawHighlight) && trim($rawHighlight) !== '' ? trim($rawHighlight) : null;
        $openToken = is_string($rawOpen) && trim($rawOpen) !== '' ? trim($rawOpen) : null;

        if ($highlightToken === null && $openToken === null) {
            return null;
        }

        [$hlModel, $hlRow] = $highlightToken !== null
            ? $this->resolveDeepLinkEntry($highlightToken, $table, $config, $context, $request)
            : [null, null];

        if ($openToken === null) {
            [$openModel, $openRow] = [null, null];
        } elseif ($openToken === $highlightToken) {
            [$openModel, $openRow] = [$hlModel, $hlRow];
        } else {
            [$openModel, $openRow] = $this->resolveDeepLinkEntry($openToken, $table, $config, $context, $request);
        }

        $openDetail = null;
        $rowComponent = $table->rowComponent();

        if ($openModel !== null
            && $openRow !== null
            && $rowComponent instanceof ExpandableRow
            && PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $openModel)) {
            $openDetail = $this->serializeRowDetail($table, $config, $rowComponent, $openModel, (string) $openRow['_key'], $request);
        }

        return [
            'highlight_key' => $hlRow !== null ? (string) $hlRow['_key'] : null,
            'open_key' => $openRow !== null ? (string) $openRow['_key'] : null,
            'highlight_row' => $hlRow,
            'open_row' => $openRow,
            'open_detail' => $openDetail,
        ];
    }

    /**
     * @return array{0: mixed, 1: array<string, mixed>|null}
     */
    private function resolveDeepLinkEntry(
        string $encodedKey,
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $context,
        Request $request,
    ): array {
        try {
            $decodedId = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder())->decode(
                $encodedKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
        } catch (Throwable) {
            return [null, null];
        }

        $model = $this->loadDeepLinkModel($table, $config, $decodedId, $context, $request);

        if ($model === null) {
            return [null, null];
        }

        try {
            $table->authorizeMany(new Collection([$model]), $request);
        } catch (AuthorizationException) {
            return [null, null];
        }

        return [$model, $this->serializeRow($table, $config, $model, $request, $context)];
    }

    private function loadDeepLinkModel(
        AbstractTable $table,
        TableConfig $config,
        string|int $decodedId,
        TableQueryContext $context,
        Request $request,
    ): mixed {
        $customDs = $table->dataSource();

        if ($customDs !== null) {
            return $customDs->findRow((string) $decodedId, $context);
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        $eagerLoads = [];

        foreach ($context->visibleColumns as $column) {
            foreach ($column->getEagerLoads() as $rel) {
                $eagerLoads[] = $rel;
            }

            if ($column instanceof FormulaColumn) {
                $column->applyFormulaSelect($query, $request);
            } elseif ($column instanceof ComputedColumn) {
                $column->applySelectRaw($query);
            } elseif ($column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        if ($eagerLoads !== []) {
            $query->with(array_values(array_unique($eagerLoads)));
        }

        $table->beforeQuery($query, $context);

        return $query->where($query->getModel()->qualifyColumn($config->getRowKey()), $decodedId)->first();
    }

    private function resolveScheduledExportManager(): ScheduledExportManager
    {
        if ($this->scheduledExportManager !== null) {
            return $this->scheduledExportManager;
        }

        $container = Container::getInstance();

        return $container->bound(ScheduledExportManager::class)
            ? $container->make(ScheduledExportManager::class)
            : new ScheduledExportManager;
    }

    private function resolveAlertManager(): AlertManager
    {
        if ($this->alertManager !== null) {
            return $this->alertManager;
        }

        $container = Container::getInstance();

        return $container->bound(AlertManager::class)
            ? $container->make(AlertManager::class)
            : new AlertManager;
    }

    private function resolveDeliveryChannelManager(): DeliveryChannelManager
    {
        if ($this->deliveryChannelManager !== null) {
            return $this->deliveryChannelManager;
        }

        $container = Container::getInstance();

        return $container->bound(DeliveryChannelManager::class)
            ? $container->make(DeliveryChannelManager::class)
            : new DeliveryChannelManager;
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{key: string, label: string}>
     */
    private function formatAiOptionList(array $map): array
    {
        $options = [];

        foreach ($map as $key => $label) {
            $options[] = ['key' => $key, 'label' => $label];
        }

        return $options;
    }

    private function resolveFeedTokenManager(): FeedTokenManager
    {
        if ($this->feedTokenManager !== null) {
            return $this->feedTokenManager;
        }

        $container = Container::getInstance();

        return $container->bound(FeedTokenManager::class)
            ? $container->make(FeedTokenManager::class)
            : new FeedTokenManager;
    }

    private function resolveHygieneManager(): HygieneManager
    {
        if ($this->hygieneManager !== null) {
            return $this->hygieneManager;
        }

        $container = Container::getInstance();

        return $container->bound(HygieneManager::class)
            ? $container->make(HygieneManager::class)
            : new HygieneManager;
    }

    private function resolveHygieneScanner(): HygieneScanner
    {
        if ($this->hygieneScanner !== null) {
            return $this->hygieneScanner;
        }

        $container = Container::getInstance();

        return $container->bound(HygieneScanner::class)
            ? $container->make(HygieneScanner::class)
            : new HygieneScanner;
    }

    private function hasAuthorizedPivotView(TableBuilder $builder, Request $request, ?string $endpoint): bool
    {
        foreach ($builder->viewModes() as $viewMode) {
            if (! $viewMode instanceof PivotView || ! $viewMode->isAuthorized($request)) {
                continue;
            }

            if ($endpoint === 'embed' && ! $viewMode->allowsInEmbeds()) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  list<Filter<Model>>  $visibleFilters
     */
    private function hasAuthorizedChartCrossFilter(
        TableBuilder $builder,
        Request $request,
        ?string $endpoint,
        TableConfig $config,
        array $visibleFilters,
    ): bool {
        if ($visibleFilters === []) {
            return false;
        }

        $stripSensitiveForEmbed = $endpoint === 'embed' && $config->shouldEmbedStripSensitiveColumns();
        $sensitiveAttributes = $stripSensitiveForEmbed
            ? TableQueryEngine::resolveSensitiveColumnTargets($builder)['attributes']
            : [];

        foreach ($builder->charts() as $chart) {
            if (! $chart instanceof ChartSeries || ! $chart->isAuthorized($request) || ! $chart->isCrossFilterable()) {
                continue;
            }

            if ($stripSensitiveForEmbed && $sensitiveAttributes !== [] && (
                TableQueryEngine::matchesSensitiveTarget($chart->getGroupColumn(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($chart->getAggregateColumn(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($chart->getJsonPath(), $sensitiveAttributes)
            )) {
                continue;
            }

            if (ChartCrossFilterResolver::resolveMeta(
                $chart,
                $visibleFilters,
                $stripSensitiveForEmbed,
                $sensitiveAttributes,
            ) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute per-cell FX conversion metadata without mutating the native raw cell value or double-counting summaries.
     *
     * @param  MoneyCell<mixed>  $component
     * @param  array<string, true>  $pageUnconvertibleRows
     * @return array<string, mixed>|null
     */
    private function resolveRowCellFxMeta(
        FxExecutionContext $fxContext,
        MoneyCell $component,
        mixed $row,
        int|float|string $rawValue,
        string $rowKeyStr,
        array &$pageUnconvertibleRows,
    ): ?array {
        $reportingCurrency = (string) $fxContext->reportingCurrency;
        $currencyColumn = $component->getCurrencyColumn() ?? $fxContext->fxColumn;
        $rawCurrency = $currencyColumn !== null && trim($currencyColumn) !== ''
            ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue($this->readNestedRowValueForFx($row, $currencyColumn)))
            : $component->getCurrency();
        $normFrom = $rawCurrency !== null ? FxRateKey::normalizeCurrency($rawCurrency) : '';

        $asOf = null;

        if ($fxContext->rateMode === FxRateMode::TransactionDate && $fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') {
            $rawDate = ScalarNormalizer::enumValue($this->readNestedRowValueForFx($row, $fxContext->dateColumn));
            $dateStr = $rawDate instanceof DateTimeInterface
                ? $rawDate->format('Y-m-d')
                : (is_string($rawDate) && trim($rawDate) !== '' ? substr(trim($rawDate), 0, 10) : null);

            if ($dateStr !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr) === 1) {
                $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $dateStr, 'UTC');
                $asOf = $parsed instanceof CarbonImmutable ? $parsed : null;
            }
        }

        $quote = $normFrom !== '' ? $fxContext->quoteFor($normFrom, $asOf) : null;
        $meta = $fxContext->converter->buildCellMeta(
            nativeAmount: $rawValue,
            nativeCurrency: $normFrom,
            reportingCurrency: $reportingCurrency,
            quote: $quote,
            inCents: $component->isInCents(),
            decimals: null,
        );

        if ($meta !== null && $meta['unconvertible']) {
            $fxContext->recordMissingPair($normFrom !== '' ? $normFrom : 'UNKNOWN', $reportingCurrency);
            $pageUnconvertibleRows[$rowKeyStr] = true;
            $fxContext->assertNoMissingRatesIfFailMode();
        }

        return $meta;
    }

    private function readNestedRowValueForFx(mixed $row, string $path): mixed
    {
        $hasJsonArrow = str_contains($path, '->');
        $dotPath = $hasJsonArrow ? str_replace('->', '.', $path) : $path;

        if (! $hasJsonArrow) {
            return data_get($row, $dotPath);
        }

        $parts = explode('.', $dotPath);
        $current = data_get($row, $parts[0]);

        if (is_string($current)) {
            $decoded = json_decode($current, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                $current = $decoded;
            }
        }

        for ($i = 1, $count = count($parts); $i < $count; $i++) {
            $current = is_array($current) || is_object($current) ? data_get($current, $parts[$i]) : null;
        }

        return $current;
    }

    /**
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    private function resolveHygieneSensitiveTargets(TableBuilder $builder): array
    {
        return TableQueryEngine::resolveSensitiveColumnTargets($builder, true);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function hasRowScopedVisibility(AbstractTable $table, TableConfig $config): bool
    {
        if ($config->usesPolicy() || $table->dataSource() !== null) {
            return true;
        }

        $reflection = new ReflectionClass($table);

        foreach (['authorizeMany', 'beforeQuery'] as $methodName) {
            if ($reflection->hasMethod($methodName)) {
                $declaringClass = $reflection->getMethod($methodName)->getDeclaringClass()->getName();

                if ($declaringClass !== AbstractTable::class) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $sensitiveTargets
     */
    private function hygieneRuleTargetsSensitive(HygieneRule $rule, array $sensitiveTargets): bool
    {
        return HygieneScanner::ruleTargetsSensitive($rule, $sensitiveTargets);
    }

    /**
     * Format per-row hygiene metadata while stripping sensitive or MaskedTextCell column names and values.
     *
     * @param  list<HygieneIssueData>  $issues
     * @param  array<string, HygieneRule>  $rulesByKey
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $sensitiveTargets
     * @return array<string, mixed>|null
     */
    private function buildSanitizedRowHygieneMeta(
        array $issues,
        array $rulesByKey,
        array $sensitiveTargets,
    ): ?array {
        $sanitizedIssues = [];
        $sanitizedRules = $rulesByKey;

        foreach ($issues as $issue) {
            $rule = $rulesByKey[$issue->ruleKey] ?? null;
            $isSensitive = ($issue->columnKey !== null && (
                isset($sensitiveTargets['keys'][$issue->columnKey])
                || TableQueryEngine::matchesSensitiveTarget($issue->columnKey, $sensitiveTargets['attributes'])
            )) || ($rule !== null && $this->hygieneRuleTargetsSensitive($rule, $sensitiveTargets));

            if ($isSensitive) {
                $sanitizedIssues[] = new HygieneIssueData(
                    tableName: $issue->tableName,
                    tenantScope: $issue->tenantScope,
                    rowId: $issue->rowId,
                    ruleKey: $issue->ruleKey,
                    severity: $issue->severity,
                    columnKey: null,
                    message: 'A protected field has a data-hygiene issue.',
                    scannedAt: $issue->scannedAt,
                    id: $issue->id,
                );
                unset($sanitizedRules[$issue->ruleKey]);

                continue;
            }

            $sanitizedIssues[] = $issue;
        }

        if ($sanitizedIssues === []) {
            return null;
        }

        $formatted = HygieneScanner::formatRowMeta($sanitizedIssues, $sanitizedRules);

        foreach ($formatted['issues'] as &$entry) {
            if (! isset($sanitizedRules[$entry['rule_key']])) {
                $entry['label'] = 'Protected field check';
                $entry['column'] = null;
                $entry['fix_inline_column'] = null;
            }
        }
        unset($entry);

        return $formatted;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveHygieneMergeActionKey(
        DuplicateDetectionConfig $dupConfig,
        TableBuilder $builder,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): ?string {
        $preferredKey = $dupConfig->getMergeActionKey();

        foreach (ActionGroup::flatten($builder->bulkActions()) as $action) {
            if (! $action instanceof MergeRecordsAction) {
                continue;
            }

            if ($preferredKey !== null && $action->getKey() !== $preferredKey) {
                continue;
            }

            if (PolicyResolver::authorizeActionForSchema($action, $table, $config, $request)) {
                return $action->getKey();
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $summaries
     * @return array<string, mixed>
     */
    private static function stripMetaFromSummaryMap(array $summaries, bool $stripComparison, bool $stripFx): array
    {
        foreach ($summaries as $colKey => $summaryItems) {
            if (! is_array($summaryItems)) {
                continue;
            }

            foreach ($summaryItems as $idx => $summaryItem) {
                if (! is_array($summaryItem)) {
                    continue;
                }

                if ($stripComparison) {
                    unset($summaryItem['comparison']);
                }

                if ($stripFx) {
                    unset($summaryItem['fx_normalized'], $summaryItem['currency']);
                }

                $summaryItems[$idx] = $summaryItem;
            }

            $summaries[$colKey] = $summaryItems;
        }

        return $summaries;
    }

    /**
     * @param  array<int|string, mixed>  $groups
     * @return array<int|string, mixed>
     */
    private static function stripMetaFromGroups(array $groups, bool $stripComparison, bool $stripFx): array
    {
        foreach ($groups as $idx => $groupEntry) {
            if (! is_array($groupEntry)) {
                continue;
            }

            if ($stripComparison) {
                unset($groupEntry['comparison']);
            }

            if (is_array($groupEntry['summaries'] ?? null)) {
                $groupEntry['summaries'] = self::stripMetaFromSummaryMap($groupEntry['summaries'], $stripComparison, $stripFx);
            }

            if (is_array($groupEntry['children'] ?? null)) {
                $groupEntry['children'] = self::stripMetaFromGroups($groupEntry['children'], $stripComparison, $stripFx);
            }

            $groups[$idx] = $groupEntry;
        }

        return $groups;
    }

    /**
     * @param  array<int|string, mixed>  $groups
     * @param  array<string, true>  $sensitiveKeys
     * @return array<int|string, mixed>
     */
    private static function stripSensitiveFromGroups(array $groups, array $sensitiveKeys): array
    {
        foreach ($groups as $idx => $groupEntry) {
            if (! is_array($groupEntry)) {
                continue;
            }

            foreach ($sensitiveKeys as $sKey => $_) {
                if (is_array($groupEntry['summaries'] ?? null)) {
                    unset($groupEntry['summaries'][$sKey]);
                }

                if (is_array($groupEntry['subtotals'] ?? null)) {
                    unset($groupEntry['subtotals'][$sKey]);
                }
            }

            if (is_array($groupEntry['children'] ?? null)) {
                $groupEntry['children'] = self::stripSensitiveFromGroups($groupEntry['children'], $sensitiveKeys);
            }

            $groups[$idx] = $groupEntry;
        }

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $chartData
     * @return array<string, mixed>
     */
    private static function stripChartPointFilterValues(array $chartData): array
    {
        if (is_array($chartData['points'] ?? null)) {
            foreach ($chartData['points'] as $idx => $point) {
                if (is_array($point)) {
                    unset($point['filter_value']);
                    $chartData['points'][$idx] = $point;
                }
            }
        }

        if (is_array($chartData['series'] ?? null)) {
            foreach ($chartData['series'] as $sIdx => $seriesEntry) {
                if (! is_array($seriesEntry) || ! is_array($seriesEntry['points'] ?? null)) {
                    continue;
                }

                foreach ($seriesEntry['points'] as $pIdx => $point) {
                    if (is_array($point)) {
                        unset($point['filter_value']);
                        $seriesEntry['points'][$pIdx] = $point;
                    }
                }

                $chartData['series'][$sIdx] = $seriesEntry;
            }
        }

        return $chartData;
    }

    /**
     * @param  array<int|string, mixed>  $actions
     * @param  array<string, int>  $allowedActionSet
     * @return list<array<string, mixed>>
     */
    private static function filterPortalActionsSchema(array $actions, array $allowedActionSet): array
    {
        if ($allowedActionSet === []) {
            return [];
        }

        $filtered = [];

        foreach ($actions as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            if (($entry['type'] ?? null) === 'group' && is_array($entry['actions'] ?? null)) {
                $children = self::filterPortalActionsSchema($entry['actions'], $allowedActionSet);

                if ($children !== []) {
                    $entry['actions'] = $children;
                    $filtered[] = $entry;
                }

                continue;
            }

            if (is_array($entry['merge_config'] ?? null) || ($entry['type'] ?? null) === 'artisan') {
                continue;
            }

            $key = (string) ($entry['key'] ?? '');

            if ($key !== '' && isset($allowedActionSet[$key])) {
                $filtered[] = $entry;
            }
        }

        return $filtered;
    }

    /**
     * @param  array<int|string, mixed>  $groups
     * @param  array<string, int>  $allowedColumnSet
     * @return list<array<string, mixed>>
     */
    private static function filterPortalGroups(array $groups, array $allowedColumnSet): array
    {
        $filtered = [];

        foreach ($groups as $groupEntry) {
            if (! is_array($groupEntry)) {
                continue;
            }

            unset($groupEntry['comparison']);

            if (is_array($groupEntry['summaries'] ?? null)) {
                $groupEntry['summaries'] = self::stripMetaFromSummaryMap(
                    array_intersect_key($groupEntry['summaries'], $allowedColumnSet),
                    stripComparison: true,
                    stripFx: true,
                );
            }

            if (is_array($groupEntry['subtotals'] ?? null)) {
                $groupEntry['subtotals'] = array_intersect_key($groupEntry['subtotals'], $allowedColumnSet);
            }

            if (is_array($groupEntry['children'] ?? null)) {
                $groupEntry['children'] = self::filterPortalGroups($groupEntry['children'], $allowedColumnSet);
            }

            $filtered[] = $groupEntry;
        }

        return $filtered;
    }
}
