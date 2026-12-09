<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportRelationSpec;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Compiles primary columns, slot groups, Rel_* child sheets, Matrix_* sheets, and Ref_* lookups into a unified workbook plan.
 *
 * @internal
 */
final class XlsxWorkbookPlanner
{
    /** @var list<array{key: string, label: string, mode: XlsxMultiSelectMode, column: Column<mixed>|ImportColumn, slot_config: ?XlsxSlotConfig, separator: string}> */
    private array $primaryEntries = [];

    /** @var list<array{sheet_index: int, child_sheet: XlsxChildSheet, parent_key_column: string, parent_key_header: string, headers: list<string>, column_lookups: array<int, XlsxLookupSheet>}> */
    private array $childSheetPlans = [];

    /** @var list<array{sheet_index: int, matrix_config: XlsxMatrixConfig, column: Column<mixed>|ImportColumn, parent_key_column: string, parent_key_header: string, options: list<string>, headers: list<string>}> */
    private array $matrixSheetPlans = [];

    /** @var array<string, XlsxLookupSheet> */
    private array $primaryLookupsByColumnKey = [];

    /** @var list<XlsxLookupSheet> */
    private array $allLookupSheets = [];

    private ?XlsxLookupSheet $toggleSheet = null;

    private string $primarySheetName;

    private function __construct(
        string $primarySheetName,
        private readonly bool $freezeHeaderRow = false,
        private readonly bool $autoFilter = false,
        private readonly int $defaultMaxValidationRows = 1000,
    ) {
        $this->primarySheetName = self::sanitizePrimarySheetName($primarySheetName);
    }

    /**
     * Build a workbook plan for table exports (XLSX or CSV slot expansion).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     */
    public static function planExport(
        AbstractTable $table,
        TableConfig $tableConfig,
        ExportConfig $exportConfig,
        array $exportColumns,
        Request $request,
        ?XlsxMultiSelectMode $requestedLayout = null,
        string $format = 'xlsx',
        ?ExportRedactionPlan $redactionPlan = null,
    ): self {
        $headline = Str::headline($table->name());
        $planner = new self(
            primarySheetName: $headline !== '' ? $headline : 'Data',
            freezeHeaderRow: $exportConfig->shouldFreezeHeaderRow(),
            autoFilter: $exportConfig->shouldAutoFilter(),
            defaultMaxValidationRows: ContainerConfig::int('tabula.exports.xlsx.max_validation_rows', 1000, 1),
        );

        $importConfig = $table->import();
        $importColumnsByKey = [];

        if ($importConfig instanceof ImportConfig) {
            foreach ($importConfig->getColumns() as $impCol) {
                $importColumnsByKey[$impCol->getKey()] = $impCol;
            }
        }

        $exportLabelsByKey = [];

        foreach ($exportColumns as $col) {
            $exportLabelsByKey[$col->getKey()] = $col->getLabel();
        }

        $builderColumns = TableBuilder::resolve($table, $tableConfig, $request)->columns();
        $allColumnsByKey = self::indexColumnsByKey($builderColumns, $exportColumns);
        $allLabelsByKey = [];

        foreach ($allColumnsByKey as $key => $col) {
            $allLabelsByKey[$key] = $col->getLabel();
        }

        /** @var array<string, array{strategy: string, rule_key: string, has_non_allow_non_omit_child: bool, all_children_omitted: bool, is_composite_override: bool}> $childRedactionsByKey */
        $childRedactionsByKey = [];

        foreach ($exportColumns as $column) {
            if ($column->getExportChildSheet() !== null) {
                $childRedactionsByKey[$column->getKey()] = self::resolveOwningColumnChildRedaction(
                    column: $column,
                    allColumnsByKey: $allColumnsByKey,
                    request: $request,
                    redactionPlan: $redactionPlan,
                );
            }
        }

        // Resolve base lookup sheets (explicit + auto) only for XLSX exports
        $columnKeys = array_map(static fn (Column $c): string => $c->getKey(), $exportColumns);
        $lookupAllowedKeys = array_values(array_filter(
            $columnKeys,
            static function (string $k) use ($redactionPlan, $childRedactionsByKey): bool {
                if ($redactionPlan !== null && $redactionPlan->strategyFor($k) !== RedactionStrategy::Allow->value) {
                    return false;
                }

                $childRedaction = $childRedactionsByKey[$k] ?? null;

                if ($childRedaction !== null && ($childRedaction['has_non_allow_non_omit_child'] || $childRedaction['strategy'] !== RedactionStrategy::Allow->value)) {
                    return false;
                }

                return true;
            },
        ));
        /** @var array<string, XlsxLookupSheet> $lookupByKey */
        $lookupByKey = [];

        if ($format === 'xlsx') {
            $explicitLookupSheets = $exportConfig->resolveLookupSheets($request);
            $baseLookups = XlsxLookupSheet::resolveForColumns(
                columns: $exportColumns,
                explicitSheets: $explicitLookupSheets,
                request: $request,
                includeAutoLookups: $exportConfig->shouldIncludeRelationLookups(),
                allowedColumnKeys: $lookupAllowedKeys,
            );

            foreach ($baseLookups as $lookup) {
                $lookupByKey[$lookup->columnKey] = $lookup;
            }

            // Also include ImportConfig relation/lookup auto-sheets when export column has no Display lookup yet
            if ($importConfig instanceof ImportConfig && $exportConfig->shouldIncludeRelationLookups()) {
                $impLookups = XlsxLookupSheet::resolveForImportColumns(
                    importColumns: $importConfig->getColumns(),
                    displayColumns: $exportColumns,
                    explicitSheets: $explicitLookupSheets,
                    request: $request,
                    includeAutoLookups: true,
                    requireScopedAutoLookups: $importConfig->shouldRequireScopedAutoLookups(),
                );

                foreach ($impLookups as $impLookup) {
                    if (! isset($lookupByKey[$impLookup->columnKey]) && in_array($impLookup->columnKey, $lookupAllowedKeys, true)) {
                        $lookupByKey[$impLookup->columnKey] = $impLookup;
                    }
                }
            }
        }

        $defaultParentKey = self::resolveDefaultParentKey($exportColumns, $tableConfig, $importConfig);
        $usedSheetNames = [mb_strtolower($planner->primarySheetName, 'UTF-8') => true];
        $nextSheetIndex = 2;

        /** @var list<XlsxChildSheet> $pendingChildSheets */
        $pendingChildSheets = [];
        /** @var list<array{matrix: XlsxMatrixConfig, column: Column<mixed>, options: list<string>}> $pendingMatrices */
        $pendingMatrices = [];

        $hasExplicitChildSheetOption = in_array(XlsxMultiSelectMode::ChildSheet, $exportConfig->getAllowedMultiSelectModes(), true);
        $skipConfigChildSheets = $requestedLayout !== null
            && $requestedLayout !== XlsxMultiSelectMode::ChildSheet
            && $hasExplicitChildSheetOption;

        if ($format === 'xlsx' && ! $skipConfigChildSheets) {
            foreach ($exportConfig->resolveChildSheets($request) as $cfgChild) {
                $filteredChild = self::filterActiveChildSheet(
                    childSheet: $cfgChild,
                    allColumnsByKey: $allColumnsByKey,
                    defaultParentKey: $defaultParentKey,
                    request: $request,
                    redactionPlan: $redactionPlan,
                );

                if ($filteredChild !== null) {
                    $pendingChildSheets[] = $filteredChild;
                }
            }
        }

        foreach ($exportColumns as $column) {
            $colKey = $column->getKey();
            $childRedaction = $childRedactionsByKey[$colKey] ?? null;

            if (
                ($redactionPlan !== null && $redactionPlan->isOmitted($colKey))
                || ($childRedaction !== null && ($childRedaction['strategy'] === RedactionStrategy::Omit->value || $childRedaction['all_children_omitted']))
            ) {
                continue;
            }

            $impCol = $importColumnsByKey[$colKey] ?? null;
            $effectiveMode = self::resolveColumnExportMode($column, $impCol, $exportConfig, $requestedLayout);

            if ($format === 'csv') {
                if ($effectiveMode === XlsxMultiSelectMode::Matrix) {
                    $effectiveMode = XlsxMultiSelectMode::Delimited;
                } elseif ($effectiveMode === XlsxMultiSelectMode::ChildSheet) {
                    $effectiveMode = XlsxMultiSelectMode::Delimited;
                }
            }

            if ($effectiveMode === XlsxMultiSelectMode::Matrix) {
                $matrixCfg = $column->getExportMatrixConfig()
                    ?? new XlsxMatrixConfig(columnKey: $colKey, sheetName: 'Matrix_'.Str::studly($colKey));
                $matrixParentKey = $matrixCfg->parentKeyColumn ?? $defaultParentKey;

                if (! self::isParentKeyAllowedForExport($matrixParentKey, $allColumnsByKey, $request, $redactionPlan)) {
                    $effectiveMode = XlsxMultiSelectMode::Delimited;
                } else {
                    $lookup = $lookupByKey[$colKey] ?? null;
                    $options = $lookup !== null ? self::extractLookupValues($lookup) : [];
                    $effectiveMaxOptions = $matrixCfg->resolveEffectiveMaxOptions();

                    if ($options === []) {
                        $effectiveMode = XlsxMultiSelectMode::Delimited;
                    } elseif (count($options) > $effectiveMaxOptions) {
                        if ($exportConfig->getOnMatrixOverflow() === 'throw') {
                            throw new InvalidArgumentException(sprintf(
                                'Matrix column [%s] has %d options, exceeding maxOptions (%d).',
                                $colKey,
                                count($options),
                                $effectiveMaxOptions,
                            ));
                        }

                        self::logWarning("Tabula Matrix column [{$colKey}] exceeded maxOptions ({$effectiveMaxOptions}); falling back to Delimited mode.");
                        $effectiveMode = XlsxMultiSelectMode::Delimited;
                    } else {
                        $pendingMatrices[] = [
                            'matrix' => $matrixCfg,
                            'column' => $column,
                            'options' => $options,
                        ];
                    }
                }
            } elseif ($effectiveMode === XlsxMultiSelectMode::ChildSheet && $format === 'xlsx') {
                $colChild = $column->getExportChildSheet();
                $childAllowedByStrategy = $colChild !== null
                    && ($childRedaction === null || (! $childRedaction['has_non_allow_non_omit_child'] && $childRedaction['strategy'] === RedactionStrategy::Allow->value))
                    && (
                        $redactionPlan === null
                        || (
                            $redactionPlan->strategyFor($colKey) === RedactionStrategy::Allow->value
                            && $redactionPlan->strategyFor($colChild->getKey()) === RedactionStrategy::Allow->value
                        )
                    );

                $filteredChild = $childAllowedByStrategy
                    ? self::filterActiveChildSheet(
                        childSheet: $colChild,
                        allColumnsByKey: $allColumnsByKey,
                        defaultParentKey: $defaultParentKey,
                        request: $request,
                        redactionPlan: $redactionPlan,
                    )
                    : null;

                if ($filteredChild !== null) {
                    $alreadyQueued = false;

                    foreach ($pendingChildSheets as $existingChild) {
                        if ($existingChild->getKey() === $filteredChild->getKey()) {
                            $alreadyQueued = true;

                            break;
                        }
                    }

                    if (! $alreadyQueued) {
                        $pendingChildSheets[] = $filteredChild;
                    }
                } else {
                    $effectiveMode = XlsxMultiSelectMode::Delimited;
                }
            }

            $slotCfg = null;

            if ($effectiveMode === XlsxMultiSelectMode::Slots) {
                $slotCfg = $column->getExportSlotConfig()
                    ?? $impCol?->getSlotConfig()
                    ?? new XlsxSlotConfig;
            }

            $planner->primaryEntries[] = [
                'key' => $colKey,
                'label' => $column->getLabel(),
                'mode' => $effectiveMode,
                'column' => $column,
                'slot_config' => $slotCfg,
                'separator' => $column->getExportSeparator(),
            ];
        }

        $includeCompanions = $format === 'xlsx';
        $requireScoped = $importConfig instanceof ImportConfig && $importConfig->shouldRequireScopedAutoLookups();

        /** @var list<XlsxLookupSheet> $collectedLookups */
        $collectedLookups = [];

        if ($includeCompanions) {
            foreach ($pendingChildSheets as $childSheet) {
                $uniqueName = self::deduplicateSheetName($childSheet->getSheetName(), $usedSheetNames, 'Rel');
                $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
                $resolvedChild = $uniqueName !== $childSheet->getSheetName()
                    ? $childSheet->withSheetName($uniqueName)
                    : $childSheet;

                $sheetKey = $resolvedChild->getKey();
                $pKeyCol = $resolvedChild->getParentKeyColumn() ?? $defaultParentKey;
                $pKeyHeader = $resolvedChild->resolveParentKeyHeader($pKeyCol, $exportLabelsByKey[$pKeyCol] ?? $allLabelsByKey[$pKeyCol] ?? null);
                $headers = [$pKeyHeader];
                $childColLookups = [];

                foreach ($resolvedChild->getColumns() as $idx => $childCol) {
                    $headers[] = $childCol->getLabel();
                    $attr = $childCol->getAttribute();
                    $resolvedRedaction = self::resolveChildColumnRedaction(
                        sheetKey: $sheetKey,
                        attribute: $attr,
                        allColumnsByKey: $allColumnsByKey,
                        request: $request,
                        redactionPlan: $redactionPlan,
                    );
                    $allowChildLookup = $resolvedRedaction['strategy'] === RedactionStrategy::Allow->value
                        && (
                            $redactionPlan === null
                            || (
                                $redactionPlan->strategyFor($sheetKey) === RedactionStrategy::Allow->value
                                && $redactionPlan->strategyFor($attr) === RedactionStrategy::Allow->value
                                && $redactionPlan->strategyFor("{$sheetKey}.{$attr}") === RedactionStrategy::Allow->value
                            )
                        );

                    if (! $allowChildLookup) {
                        continue;
                    }

                    $colLookup = $childCol->resolveLookupSheet($request, $requireScoped);

                    if ($colLookup === null && $resolvedChild->isSimpleValuesSheet() && isset($lookupByKey[$sheetKey])) {
                        $colLookup = $lookupByKey[$sheetKey]->withAllowMultiple(false);
                    }

                    if ($colLookup !== null) {
                        $childColLookups[$idx + 1] = $colLookup;
                        $collectedLookups[] = $colLookup;
                    }
                }

                $planner->childSheetPlans[] = [
                    'sheet_index' => $nextSheetIndex++,
                    'child_sheet' => $resolvedChild,
                    'parent_key_column' => $pKeyCol,
                    'parent_key_header' => $pKeyHeader,
                    'headers' => $headers,
                    'column_lookups' => $childColLookups,
                ];
            }

            foreach ($pendingMatrices as $matrixEntry) {
                /** @var XlsxMatrixConfig $matrixCfg */
                $matrixCfg = $matrixEntry['matrix'];
                $uniqueName = self::deduplicateSheetName($matrixCfg->sheetName, $usedSheetNames, 'Matrix');
                $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
                $resolvedMatrix = $uniqueName !== $matrixCfg->sheetName
                    ? $matrixCfg->withSheetName($uniqueName)
                    : $matrixCfg;

                $pKeyCol = $resolvedMatrix->parentKeyColumn ?? $defaultParentKey;
                $pKeyHeader = $exportLabelsByKey[$pKeyCol] ?? $allLabelsByKey[$pKeyCol] ?? Str::headline($pKeyCol);
                $options = $matrixEntry['options'];

                $planner->matrixSheetPlans[] = [
                    'sheet_index' => $nextSheetIndex++,
                    'matrix_config' => $resolvedMatrix,
                    'column' => $matrixEntry['column'],
                    'parent_key_column' => $pKeyCol,
                    'parent_key_header' => $pKeyHeader,
                    'options' => $options,
                    'headers' => [$pKeyHeader, ...$options],
                ];
            }
        }

        // Primary column lookups: exclude columns exported purely as Matrix (unless they fell back to Delimited)
        $activeMatrixKeys = [];

        foreach ($planner->matrixSheetPlans as $mp) {
            $activeMatrixKeys[$mp['matrix_config']->columnKey] = true;
        }

        $lookupAllowedSet = array_flip($lookupAllowedKeys);

        foreach ($planner->primaryEntries as $entry) {
            $colKey = $entry['key'];

            if (isset($activeMatrixKeys[$colKey]) || ! isset($lookupAllowedSet[$colKey])) {
                continue;
            }

            if (isset($lookupByKey[$colKey])) {
                $lookup = $lookupByKey[$colKey];

                if ($entry['mode'] === XlsxMultiSelectMode::Slots) {
                    $lookup = $lookup->withAllowMultiple(false);
                }

                $planner->primaryLookupsByColumnKey[$colKey] = $lookup;
                $collectedLookups[] = $lookup;
            }
        }

        // Deduplicate all lookup sheets (including child-sheet lookups and shared Ref_Toggle)
        $dedupedLookupsByObject = [];

        foreach ($collectedLookups as $lookup) {
            $objId = spl_object_id($lookup);

            if (isset($dedupedLookupsByObject[$objId])) {
                continue;
            }

            $uniqueName = self::deduplicateSheetName($lookup->sheetName, $usedSheetNames, 'Ref');
            $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
            $resolvedLookup = $uniqueName !== $lookup->sheetName ? $lookup->withSheetName($uniqueName) : $lookup;
            $dedupedLookupsByObject[$objId] = $resolvedLookup;
            $planner->allLookupSheets[] = $resolvedLookup;
        }

        // Remap primary & child lookup references to final deduplicated instances
        foreach ($planner->primaryLookupsByColumnKey as $k => $lookup) {
            $planner->primaryLookupsByColumnKey[$k] = $dedupedLookupsByObject[spl_object_id($lookup)] ?? $lookup;
        }

        foreach ($planner->childSheetPlans as $idx => $plan) {
            foreach ($plan['column_lookups'] as $colIdx => $lookup) {
                $planner->childSheetPlans[$idx]['column_lookups'][$colIdx] = $dedupedLookupsByObject[spl_object_id($lookup)] ?? $lookup;
            }
        }

        if ($planner->matrixSheetPlans !== []) {
            $firstChecked = $planner->matrixSheetPlans[0]['matrix_config']->checkedValue;
            $toggle = XlsxLookupSheet::makeToggleSheet($firstChecked, 'No');
            $uniqueToggle = self::deduplicateSheetName($toggle->sheetName, $usedSheetNames, 'Ref');
            $usedSheetNames[mb_strtolower($uniqueToggle, 'UTF-8')] = true;
            $planner->toggleSheet = $uniqueToggle !== $toggle->sheetName ? $toggle->withSheetName($uniqueToggle) : $toggle;
            $planner->allLookupSheets[] = $planner->toggleSheet;
        }

        return $planner;
    }

    /**
     * Build a workbook plan for import templates (CSV or XLSX across Delimited/Slots/ChildSheet/Matrix).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $displayColumns
     */
    public static function planImportTemplate(
        AbstractTable $table,
        TableConfig $tableConfig,
        ImportConfig $importConfig,
        array $displayColumns,
        Request $request,
        ?XlsxMultiSelectMode $requestedLayout = null,
        string $format = 'xlsx',
    ): self {
        $headline = Str::headline($table->name());
        $planner = new self(
            primarySheetName: $headline !== '' ? $headline : 'Template',
            freezeHeaderRow: true,
            autoFilter: false,
            defaultMaxValidationRows: ContainerConfig::int('tabula.exports.xlsx.max_validation_rows', 1000, 1),
        );

        $importColumns = $importConfig->getColumns();
        $displayByKey = [];

        foreach ($displayColumns as $dCol) {
            $displayByKey[$dCol->getKey()] = $dCol;
        }

        $requireScoped = $importConfig->shouldRequireScopedAutoLookups();
        $baseLookups = XlsxLookupSheet::resolveForImportColumns(
            importColumns: $importColumns,
            displayColumns: $displayColumns,
            explicitSheets: $importConfig->resolveLookupSheets($request),
            request: $request,
            includeAutoLookups: $importConfig->shouldIncludeRelationLookups(),
            requireScopedAutoLookups: $requireScoped,
        );

        /** @var array<string, XlsxLookupSheet> $lookupByKey */
        $lookupByKey = [];

        foreach ($baseLookups as $lookup) {
            $lookupByKey[$lookup->columnKey] = $lookup;
        }

        $defaultParentKey = $importConfig->getEffectiveParentKey();
        $usedSheetNames = [mb_strtolower($planner->primarySheetName, 'UTF-8') => true];
        $nextSheetIndex = 2;

        $effectiveGlobalLayout = $requestedLayout ?? $importConfig->getMultiSelectMode();
        $matrixConfigsByKey = [];

        foreach ($importConfig->getMatrixConfigs() as $mc) {
            $matrixConfigsByKey[$mc->columnKey] = $mc;
        }

        $pendingChildSheets = [];

        if ($format === 'xlsx' && ($requestedLayout === null || $requestedLayout === XlsxMultiSelectMode::ChildSheet)) {
            $pendingChildSheets = $importConfig->resolveChildSheets($request);
        }

        $pendingMatrices = [];
        $importLabelsByKey = [];

        foreach ($importColumns as $col) {
            $importLabelsByKey[$col->getKey()] = $col->getLabel();
        }

        foreach ($importColumns as $impCol) {
            $colKey = $impCol->getKey();
            $displayCol = $displayByKey[$colKey] ?? null;
            $mode = self::resolveImportColumnMode($impCol, $displayCol, $requestedLayout, $effectiveGlobalLayout, isset($matrixConfigsByKey[$colKey]));

            if ($format === 'csv' && ($mode === XlsxMultiSelectMode::Matrix || $mode === XlsxMultiSelectMode::ChildSheet)) {
                $mode = XlsxMultiSelectMode::Delimited;
            }

            if ($mode === XlsxMultiSelectMode::Matrix && $format === 'xlsx') {
                $matrixCfg = $matrixConfigsByKey[$colKey]
                    ?? $impCol->getMatrixConfig()
                    ?? new XlsxMatrixConfig(columnKey: $colKey, sheetName: 'Matrix_'.Str::studly($colKey), parentKeyColumn: $defaultParentKey);
                $lookup = $lookupByKey[$colKey] ?? null;
                $options = $lookup !== null ? self::extractLookupValues($lookup) : [];

                if ($options !== [] && count($options) <= $matrixCfg->resolveEffectiveMaxOptions()) {
                    $pendingMatrices[] = [
                        'matrix' => $matrixCfg,
                        'column' => $impCol,
                        'options' => $options,
                    ];
                } else {
                    $mode = XlsxMultiSelectMode::Delimited;
                }
            }

            $slotCfg = $mode === XlsxMultiSelectMode::Slots
                ? ($impCol->getSlotConfig() ?? new XlsxSlotConfig)
                : null;

            $sep = $impCol->getRelationSpec()?->separator ?? ',';

            $planner->primaryEntries[] = [
                'key' => $colKey,
                'label' => $impCol->getLabel(),
                'mode' => $mode,
                'column' => $impCol,
                'slot_config' => $slotCfg,
                'separator' => $sep,
            ];
        }

        $collectedLookups = [];

        if ($format === 'xlsx') {
            foreach ($pendingChildSheets as $childSheet) {
                $uniqueName = self::deduplicateSheetName($childSheet->getSheetName(), $usedSheetNames, 'Rel');
                $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
                $resolvedChild = $uniqueName !== $childSheet->getSheetName()
                    ? $childSheet->withSheetName($uniqueName)
                    : $childSheet;

                $pKeyCol = $resolvedChild->getParentKeyColumn() ?? $defaultParentKey;
                $pKeyHeader = $resolvedChild->resolveParentKeyHeader($pKeyCol, $importLabelsByKey[$pKeyCol] ?? null);
                $headers = [$pKeyHeader];
                $childColLookups = [];

                foreach ($resolvedChild->getColumns() as $idx => $childCol) {
                    $headers[] = $childCol->getLabel();
                    $colLookup = $childCol->resolveLookupSheet($request, $requireScoped);

                    if ($colLookup === null && $resolvedChild->isSimpleValuesSheet() && isset($lookupByKey[$resolvedChild->getKey()])) {
                        $colLookup = $lookupByKey[$resolvedChild->getKey()]->withAllowMultiple(false);
                    }

                    if ($colLookup !== null) {
                        $childColLookups[$idx + 1] = $colLookup;
                        $collectedLookups[] = $colLookup;
                    }
                }

                $planner->childSheetPlans[] = [
                    'sheet_index' => $nextSheetIndex++,
                    'child_sheet' => $resolvedChild,
                    'parent_key_column' => $pKeyCol,
                    'parent_key_header' => $pKeyHeader,
                    'headers' => $headers,
                    'column_lookups' => $childColLookups,
                ];
            }

            foreach ($pendingMatrices as $matrixEntry) {
                $matrixCfg = $matrixEntry['matrix'];
                $uniqueName = self::deduplicateSheetName($matrixCfg->sheetName, $usedSheetNames, 'Matrix');
                $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
                $resolvedMatrix = $uniqueName !== $matrixCfg->sheetName
                    ? $matrixCfg->withSheetName($uniqueName)
                    : $matrixCfg;

                $pKeyCol = $resolvedMatrix->parentKeyColumn ?? $defaultParentKey;
                $pKeyHeader = $importLabelsByKey[$pKeyCol] ?? Str::headline($pKeyCol);
                $options = $matrixEntry['options'];

                $planner->matrixSheetPlans[] = [
                    'sheet_index' => $nextSheetIndex++,
                    'matrix_config' => $resolvedMatrix,
                    'column' => $matrixEntry['column'],
                    'parent_key_column' => $pKeyCol,
                    'parent_key_header' => $pKeyHeader,
                    'options' => $options,
                    'headers' => [$pKeyHeader, ...$options],
                ];
            }
        }

        $activeMatrixKeys = [];

        foreach ($planner->matrixSheetPlans as $mp) {
            $activeMatrixKeys[$mp['matrix_config']->columnKey] = true;
        }

        foreach ($planner->primaryEntries as $entry) {
            $colKey = $entry['key'];

            if (isset($activeMatrixKeys[$colKey])) {
                continue;
            }

            if (isset($lookupByKey[$colKey])) {
                $lookup = $lookupByKey[$colKey];

                if ($entry['mode'] === XlsxMultiSelectMode::Slots) {
                    $lookup = $lookup->withAllowMultiple(false);
                }

                $planner->primaryLookupsByColumnKey[$colKey] = $lookup;
                $collectedLookups[] = $lookup;
            }
        }

        $dedupedLookupsByObject = [];

        foreach ($collectedLookups as $lookup) {
            $objId = spl_object_id($lookup);

            if (isset($dedupedLookupsByObject[$objId])) {
                continue;
            }

            $uniqueName = self::deduplicateSheetName($lookup->sheetName, $usedSheetNames, 'Ref');
            $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
            $resolvedLookup = $uniqueName !== $lookup->sheetName ? $lookup->withSheetName($uniqueName) : $lookup;
            $dedupedLookupsByObject[$objId] = $resolvedLookup;
            $planner->allLookupSheets[] = $resolvedLookup;
        }

        foreach ($planner->primaryLookupsByColumnKey as $k => $lookup) {
            $planner->primaryLookupsByColumnKey[$k] = $dedupedLookupsByObject[spl_object_id($lookup)] ?? $lookup;
        }

        foreach ($planner->childSheetPlans as $idx => $plan) {
            foreach ($plan['column_lookups'] as $colIdx => $lookup) {
                $planner->childSheetPlans[$idx]['column_lookups'][$colIdx] = $dedupedLookupsByObject[spl_object_id($lookup)] ?? $lookup;
            }
        }

        if ($planner->matrixSheetPlans !== []) {
            $firstChecked = $planner->matrixSheetPlans[0]['matrix_config']->checkedValue;
            $toggle = XlsxLookupSheet::makeToggleSheet($firstChecked, 'No');
            $uniqueToggle = self::deduplicateSheetName($toggle->sheetName, $usedSheetNames, 'Ref');
            $usedSheetNames[mb_strtolower($uniqueToggle, 'UTF-8')] = true;
            $planner->toggleSheet = $uniqueToggle !== $toggle->sheetName ? $toggle->withSheetName($uniqueToggle) : $toggle;
            $planner->allLookupSheets[] = $planner->toggleSheet;
        }

        return $planner;
    }

    public function getPrimarySheetName(): string
    {
        return $this->primarySheetName;
    }

    public function hasSlotColumns(): bool
    {
        foreach ($this->primaryEntries as $entry) {
            if ($entry['mode'] === XlsxMultiSelectMode::Slots) {
                return true;
            }
        }

        return false;
    }

    public function hasAutoExpandSlots(): bool
    {
        foreach ($this->primaryEntries as $entry) {
            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config']?->autoExpand === true) {
                return true;
            }
        }

        return false;
    }

    public function hasCompanionSheets(): bool
    {
        return $this->childSheetPlans !== [] || $this->matrixSheetPlans !== [];
    }

    /**
     * @return list<array{key: string, label: string, mode: XlsxMultiSelectMode, column: Column<mixed>|ImportColumn, slot_config: ?XlsxSlotConfig, separator: string}>
     */
    public function getPrimaryEntries(): array
    {
        return $this->primaryEntries;
    }

    /**
     * @return list<array{sheet_index: int, child_sheet: XlsxChildSheet, parent_key_column: string, parent_key_header: string, headers: list<string>, column_lookups: array<int, XlsxLookupSheet>}>
     */
    public function getChildSheetPlans(): array
    {
        return $this->childSheetPlans;
    }

    /**
     * @return list<array{sheet_index: int, matrix_config: XlsxMatrixConfig, column: Column<mixed>|ImportColumn, parent_key_column: string, parent_key_header: string, options: list<string>, headers: list<string>}>
     */
    public function getMatrixSheetPlans(): array
    {
        return $this->matrixSheetPlans;
    }

    /**
     * @return list<XlsxLookupSheet>
     */
    public function getLookupSheets(): array
    {
        return $this->allLookupSheets;
    }

    /**
     * @param  array<string, int>  $observedMaxByColumn
     * @return array<string, int>
     */
    public function resolveFinalSlotCounts(array $observedMaxByColumn = []): array
    {
        $counts = [];

        foreach ($this->primaryEntries as $entry) {
            if ($entry['mode'] !== XlsxMultiSelectMode::Slots || $entry['slot_config'] === null) {
                continue;
            }

            $colKey = $entry['key'];
            $cfg = $entry['slot_config'];
            $effectiveMax = $cfg->resolveEffectiveMaxSlots();
            $effectiveMin = $cfg->resolveEffectiveMinSlots();
            $observed = $observedMaxByColumn[$colKey] ?? 0;

            $counts[$colKey] = $cfg->autoExpand
                ? min($effectiveMax, max($effectiveMin, $observed))
                : $effectiveMin;
        }

        return $counts;
    }

    /**
     * Build expanded primary header strings (using column label for exports or column key for templates).
     *
     * @param  array<string, int>  $slotCounts
     * @return list<string>
     */
    public function buildPrimaryHeaders(array $slotCounts, bool $useKeysForPlainColumns = false): array
    {
        $headers = [];

        foreach ($this->primaryEntries as $entry) {
            $colKey = $entry['key'];
            $label = $entry['label'];

            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config'] !== null) {
                $count = max(1, $slotCounts[$colKey] ?? $entry['slot_config']->resolveEffectiveMinSlots());

                for ($n = 1; $n <= $count; $n++) {
                    $headers[] = $entry['slot_config']->formatHeader($label, $colKey, $n);
                }

                continue;
            }

            $headers[] = $useKeysForPlainColumns ? $colKey : $label;
        }

        return $headers;
    }

    /**
     * Expand one extracted row (where slot columns hold list<string>) into flat cell values matching buildPrimaryHeaders().
     *
     * @param  list<mixed>  $extractedValues
     * @param  array<string, int>  $slotCounts
     * @return list<scalar|null>
     */
    public function expandPrimaryRow(array $extractedValues, array $slotCounts): array
    {
        $row = [];

        foreach ($this->primaryEntries as $idx => $entry) {
            $val = $extractedValues[$idx] ?? null;

            if ($entry['mode'] !== XlsxMultiSelectMode::Slots || $entry['slot_config'] === null) {
                $row[] = is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);

                continue;
            }

            $colKey = $entry['key'];
            $cfg = $entry['slot_config'];
            $slotCount = max(1, $slotCounts[$colKey] ?? $cfg->resolveEffectiveMinSlots());
            $items = is_array($val) ? array_values($val) : [];

            if (! $cfg->allowDuplicates) {
                $items = array_values(array_unique(array_map('strval', $items)));
            } else {
                $items = array_map('strval', $items);
            }

            $itemCount = count($items);

            if ($itemCount > $slotCount) {
                if ($cfg->overflow === 'error') {
                    throw ValidationException::withMessages([
                        $colKey => ["Column [{$entry['label']}] has {$itemCount} values, exceeding maximum {$slotCount} slots."],
                    ]);
                }

                if ($cfg->overflow === 'truncate') {
                    $items = array_slice($items, 0, $slotCount);
                } else {
                    // join_last: preserve all excess values in the final slot
                    $head = array_slice($items, 0, $slotCount - 1);
                    $tail = array_slice($items, $slotCount - 1);
                    $sep = $entry['separator'] !== '' ? $entry['separator'] : ', ';
                    $head[] = implode($sep, $tail);
                    $items = $head;
                }
            }

            for ($i = 0; $i < $slotCount; $i++) {
                $row[] = $items[$i] ?? null;
            }
        }

        return $row;
    }

    /**
     * Build Sheet 1..K validations after final slot counts & row counts are known.
     *
     * @param  array<string, int>  $slotCounts
     * @param  array<int, int>  $companionRowCounts  Map of 1-based sheet index => data row count
     * @return array<int, list<XlsxSheetValidation>>
     */
    public function buildWorkbookValidations(
        array $slotCounts,
        int $sheet1HeaderRow,
        int $sheet1DataRowCount,
        array $companionRowCounts = [],
    ): array {
        $validationsBySheet = [];
        $sheet1FirstDataRow = $sheet1HeaderRow + 1;
        $sheet1ColumnIndexByKey = [];
        $sheet1Validations = [];
        $colIndex = 0;

        foreach ($this->primaryEntries as $entry) {
            $colKey = $entry['key'];
            $sheet1ColumnIndexByKey[$colKey] = $colIndex;
            $lookup = $this->primaryLookupsByColumnKey[$colKey] ?? null;

            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config'] !== null) {
                $slotCount = max(1, $slotCounts[$colKey] ?? $entry['slot_config']->resolveEffectiveMinSlots());

                if ($lookup !== null && $lookup->rows !== []) {
                    $lookupLastRow = 1 + count($lookup->rows);
                    $lastDataRow = max(
                        $sheet1FirstDataRow + $lookup->maxValidationRows - 1,
                        $sheet1FirstDataRow + max(0, $sheet1DataRowCount - 1),
                    );

                    for ($s = 0; $s < $slotCount; $s++) {
                        $sheet1Validations[] = new XlsxSheetValidation(
                            startColumnIndex: $colIndex + $s,
                            endColumnIndex: $colIndex + $s,
                            firstDataRow: $sheet1FirstDataRow,
                            lastDataRow: $lastDataRow,
                            formulaSheetName: $lookup->sheetName,
                            formulaColumnIndex: 0,
                            formulaFirstRow: 2,
                            formulaLastRow: $lookupLastRow,
                            allowMultiple: false,
                        );
                    }
                }

                $colIndex += $slotCount;

                continue;
            }

            if ($lookup !== null && $lookup->rows !== []) {
                $lookupLastRow = 1 + count($lookup->rows);
                $lastDataRow = max(
                    $sheet1FirstDataRow + $lookup->maxValidationRows - 1,
                    $sheet1FirstDataRow + max(0, $sheet1DataRowCount - 1),
                );
                $promptMessage = null;

                if ($lookup->allowMultiple) {
                    $trimmedSep = trim($entry['separator']);

                    if ($trimmedSep !== '' && $trimmedSep !== ',') {
                        $promptMessage = "Choose from Ref sheet or enter values separated by '{$trimmedSep}'";
                    }
                }

                $sheet1Validations[] = new XlsxSheetValidation(
                    startColumnIndex: $colIndex,
                    endColumnIndex: $colIndex,
                    firstDataRow: $sheet1FirstDataRow,
                    lastDataRow: $lastDataRow,
                    formulaSheetName: $lookup->sheetName,
                    formulaColumnIndex: 0,
                    formulaFirstRow: 2,
                    formulaLastRow: $lookupLastRow,
                    allowMultiple: $lookup->allowMultiple,
                    promptMessage: $promptMessage,
                );
            }

            $colIndex++;
        }

        if ($sheet1Validations !== []) {
            $validationsBySheet[1] = $sheet1Validations;
        }

        $sheet1MaxRows = max($this->defaultMaxValidationRows, $sheet1DataRowCount);
        $sheet1FormulaLastRow = $sheet1FirstDataRow + $sheet1MaxRows - 1;

        foreach ($this->childSheetPlans as $plan) {
            $sheetIndex = $plan['sheet_index'];
            /** @var XlsxChildSheet $childSheet */
            $childSheet = $plan['child_sheet'];
            $rowCount = $companionRowCounts[$sheetIndex] ?? 0;
            $lastDataRow = max(
                2 + $childSheet->getMaxValidationRows() - 1,
                2 + max(0, $rowCount - 1),
            );
            $sheetValidations = [];

            $parentColIdx = $sheet1ColumnIndexByKey[$plan['parent_key_column']] ?? null;

            if ($parentColIdx !== null) {
                $sheetValidations[] = new XlsxSheetValidation(
                    startColumnIndex: 0,
                    endColumnIndex: 0,
                    firstDataRow: 2,
                    lastDataRow: $lastDataRow,
                    formulaSheetName: $this->primarySheetName,
                    formulaColumnIndex: $parentColIdx,
                    formulaFirstRow: $sheet1FirstDataRow,
                    formulaLastRow: $sheet1FormulaLastRow,
                    allowMultiple: false,
                );
            }

            foreach ($plan['column_lookups'] as $targetColIdx => $colLookup) {
                if ($colLookup->rows === []) {
                    continue;
                }

                $sheetValidations[] = new XlsxSheetValidation(
                    startColumnIndex: $targetColIdx,
                    endColumnIndex: $targetColIdx,
                    firstDataRow: 2,
                    lastDataRow: $lastDataRow,
                    formulaSheetName: $colLookup->sheetName,
                    formulaColumnIndex: 0,
                    formulaFirstRow: 2,
                    formulaLastRow: 1 + count($colLookup->rows),
                    allowMultiple: false,
                );
            }

            if ($sheetValidations !== []) {
                $validationsBySheet[$sheetIndex] = $sheetValidations;
            }
        }

        foreach ($this->matrixSheetPlans as $plan) {
            $sheetIndex = $plan['sheet_index'];
            /** @var XlsxMatrixConfig $matrixCfg */
            $matrixCfg = $plan['matrix_config'];
            $rowCount = $companionRowCounts[$sheetIndex] ?? 0;
            $lastDataRow = max(
                2 + $matrixCfg->maxValidationRows - 1,
                2 + max(0, $rowCount - 1),
            );
            $sheetValidations = [];

            $parentColIdx = $sheet1ColumnIndexByKey[$plan['parent_key_column']] ?? null;

            if ($parentColIdx !== null) {
                $sheetValidations[] = new XlsxSheetValidation(
                    startColumnIndex: 0,
                    endColumnIndex: 0,
                    firstDataRow: 2,
                    lastDataRow: $lastDataRow,
                    formulaSheetName: $this->primarySheetName,
                    formulaColumnIndex: $parentColIdx,
                    formulaFirstRow: $sheet1FirstDataRow,
                    formulaLastRow: $sheet1FormulaLastRow,
                    allowMultiple: false,
                );
            }

            $optionCount = count($plan['options']);

            if ($optionCount > 0 && $this->toggleSheet !== null) {
                $sheetValidations[] = new XlsxSheetValidation(
                    startColumnIndex: 1,
                    endColumnIndex: $optionCount,
                    firstDataRow: 2,
                    lastDataRow: $lastDataRow,
                    formulaSheetName: $this->toggleSheet->sheetName,
                    formulaColumnIndex: 0,
                    formulaFirstRow: 2,
                    formulaLastRow: 1 + count($this->toggleSheet->rows),
                    allowMultiple: false,
                );
            }

            if ($sheetValidations !== []) {
                $validationsBySheet[$sheetIndex] = $sheetValidations;
            }
        }

        return $validationsBySheet;
    }

    /**
     * Build Sheet 1..K view options (frozen header row + optional autoFilter).
     *
     * @param  array<int, int>  $companionRowCounts
     * @return array<int, XlsxSheetViewOptions>
     */
    public function buildWorkbookViewOptions(
        int $sheet1HeaderRow,
        int $sheet1ColCount,
        int $sheet1DataRowCount,
        array $companionRowCounts = [],
    ): array {
        if (! $this->freezeHeaderRow && ! $this->autoFilter) {
            return [];
        }

        $views = [];

        if ($sheet1ColCount > 0) {
            $autoFilterRef = $this->autoFilter
                ? sprintf(
                    'A%d:%s%d',
                    $sheet1HeaderRow,
                    XlsxDropdownInjector::columnLetter($sheet1ColCount - 1),
                    max($sheet1HeaderRow, $sheet1HeaderRow + $sheet1DataRowCount),
                )
                : null;
            $views[1] = new XlsxSheetViewOptions(
                freezeHeaderRow: $this->freezeHeaderRow,
                headerRowIndex: $sheet1HeaderRow,
                autoFilterRef: $autoFilterRef,
            );
        }

        foreach ($this->childSheetPlans as $plan) {
            $idx = $plan['sheet_index'];
            $colCount = count($plan['headers']);
            $rowCount = $companionRowCounts[$idx] ?? 0;
            $autoFilterRef = ($this->autoFilter && $colCount > 0)
                ? sprintf('A1:%s%d', XlsxDropdownInjector::columnLetter($colCount - 1), max(1, 1 + $rowCount))
                : null;
            $views[$idx] = new XlsxSheetViewOptions(
                freezeHeaderRow: $this->freezeHeaderRow,
                headerRowIndex: 1,
                autoFilterRef: $autoFilterRef,
            );
        }

        foreach ($this->matrixSheetPlans as $plan) {
            $idx = $plan['sheet_index'];
            $colCount = count($plan['headers']);
            $rowCount = $companionRowCounts[$idx] ?? 0;
            $autoFilterRef = ($this->autoFilter && $colCount > 0)
                ? sprintf('A1:%s%d', XlsxDropdownInjector::columnLetter($colCount - 1), max(1, 1 + $rowCount))
                : null;
            $views[$idx] = new XlsxSheetViewOptions(
                freezeHeaderRow: $this->freezeHeaderRow,
                headerRowIndex: 1,
                autoFilterRef: $autoFilterRef,
            );
        }

        return $views;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function resolveColumnExportMode(
        Column $column,
        ?ImportColumn $importColumn,
        ExportConfig $exportConfig,
        ?XlsxMultiSelectMode $requestedLayout,
    ): XlsxMultiSelectMode {
        $isMultiCapable = self::isExportColumnMultiCapable($column, $importColumn);

        if ($requestedLayout !== null) {
            if ($requestedLayout === XlsxMultiSelectMode::Delimited) {
                return XlsxMultiSelectMode::Delimited;
            }

            if ($requestedLayout === XlsxMultiSelectMode::ChildSheet) {
                return $column->getExportChildSheet() !== null
                    ? XlsxMultiSelectMode::ChildSheet
                    : XlsxMultiSelectMode::Delimited;
            }

            return $isMultiCapable ? $requestedLayout : XlsxMultiSelectMode::Delimited;
        }

        if ($column->getExportMultiSelectMode() !== null) {
            return $column->getExportMultiSelectMode();
        }

        $configMode = $exportConfig->getMultiSelectMode();

        if ($configMode !== XlsxMultiSelectMode::Delimited && $isMultiCapable) {
            return $configMode;
        }

        return XlsxMultiSelectMode::Delimited;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function isExportColumnMultiCapable(Column $column, ?ImportColumn $importColumn): bool
    {
        if ($column->getExportMultiSelectMode() !== null) {
            return true;
        }

        $component = $column->getComponent();

        if ($component instanceof SelectCell && $component->isMultiple()) {
            return true;
        }

        if ($component instanceof TagListCell) {
            return true;
        }

        if (! $column->hasJsonPath() && str_contains($column->getAttribute(), '.*')) {
            return true;
        }

        if ($importColumn !== null) {
            if ($importColumn->getSlotConfig() !== null || $importColumn->getMatrixConfig() !== null) {
                return true;
            }

            $spec = $importColumn->getRelationSpec();

            if ($spec !== null && in_array($spec->kind, [
                ImportRelationSpec::KIND_BELONGS_TO_MANY,
                ImportRelationSpec::KIND_HAS_MANY,
                ImportRelationSpec::KIND_MORPH_MANY,
                ImportRelationSpec::KIND_NESTED_RELATION,
            ], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Column<mixed>|null  $displayColumn
     */
    private static function resolveImportColumnMode(
        ImportColumn $importColumn,
        ?Column $displayColumn,
        ?XlsxMultiSelectMode $requestedLayout,
        XlsxMultiSelectMode $effectiveGlobalLayout,
        bool $hasMatrixConfig,
    ): XlsxMultiSelectMode {
        $isMulti = self::isImportColumnMultiCapable($importColumn, $displayColumn, $hasMatrixConfig);

        if ($requestedLayout !== null) {
            if ($requestedLayout === XlsxMultiSelectMode::Delimited || $requestedLayout === XlsxMultiSelectMode::ChildSheet) {
                return XlsxMultiSelectMode::Delimited;
            }

            return $isMulti ? $requestedLayout : XlsxMultiSelectMode::Delimited;
        }

        if ($importColumn->getSlotConfig() !== null) {
            return XlsxMultiSelectMode::Slots;
        }

        if ($hasMatrixConfig || $importColumn->getMatrixConfig() !== null) {
            return XlsxMultiSelectMode::Matrix;
        }

        if ($effectiveGlobalLayout !== XlsxMultiSelectMode::Delimited && $effectiveGlobalLayout !== XlsxMultiSelectMode::ChildSheet && $isMulti) {
            return $effectiveGlobalLayout;
        }

        return XlsxMultiSelectMode::Delimited;
    }

    /**
     * @param  Column<mixed>|null  $displayColumn
     */
    private static function isImportColumnMultiCapable(
        ImportColumn $importColumn,
        ?Column $displayColumn,
        bool $hasMatrixConfig,
    ): bool {
        if ($hasMatrixConfig || $importColumn->getSlotConfig() !== null || $importColumn->getMatrixConfig() !== null) {
            return true;
        }

        $spec = $importColumn->getRelationSpec();

        if ($spec !== null && in_array($spec->kind, [
            ImportRelationSpec::KIND_BELONGS_TO_MANY,
            ImportRelationSpec::KIND_HAS_MANY,
            ImportRelationSpec::KIND_MORPH_MANY,
            ImportRelationSpec::KIND_NESTED_RELATION,
        ], true)) {
            return true;
        }

        if ($displayColumn !== null) {
            $component = $displayColumn->getComponent();

            if ($component instanceof TagListCell || ($component instanceof SelectCell && $component->isMultiple())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Column<mixed>>  $exportColumns
     */
    public static function resolveDefaultParentKey(
        array $exportColumns,
        TableConfig $tableConfig,
        ?ImportConfig $importConfig,
    ): string {
        $exportedKeys = [];

        foreach ($exportColumns as $col) {
            $exportedKeys[$col->getKey()] = true;
        }

        if ($importConfig instanceof ImportConfig) {
            $impParent = $importConfig->getEffectiveParentKey();

            if (isset($exportedKeys[$impParent])) {
                return $impParent;
            }
        }

        $rowKey = $tableConfig->getRowKey();

        if (isset($exportedKeys[$rowKey])) {
            return $rowKey;
        }

        return $exportColumns !== [] ? $exportColumns[0]->getKey() : $rowKey;
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @param  list<Column<mixed>>  $extraColumns
     * @return array<string, Column<mixed>>
     */
    public static function indexColumnsByKey(array $columns, array $extraColumns = []): array
    {
        $indexed = [];

        foreach ($columns as $col) {
            $indexed[$col->getKey()] = $col;
        }

        foreach ($extraColumns as $col) {
            $indexed[$col->getKey()] = $col;
        }

        return $indexed;
    }

    /**
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     */
    public static function isParentKeyAllowedForExport(
        string $parentKeyColumn,
        array $allColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
    ): bool {
        if ($parentKeyColumn === '') {
            return false;
        }

        if ($redactionPlan !== null && $redactionPlan->isOmitted($parentKeyColumn)) {
            return false;
        }

        $column = $allColumnsByKey[$parentKeyColumn] ?? null;

        if ($column instanceof Column) {
            $component = $column->getComponent();

            if (
                $component instanceof MaskedTextCell
                && ! $component->allowsExportUnmasked($request)
                && ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($parentKeyColumn))
            ) {
                return false;
            }

            if (
                $redactionPlan !== null
                && ! array_key_exists($parentKeyColumn, $redactionPlan->columnStrategies)
                && $column->getExportRedaction() === RedactionStrategy::Omit
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @return array{strategy: string, rule_key: string}
     */
    public static function resolveChildColumnRedaction(
        string $sheetKey,
        string $attribute,
        array $allColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
    ): array {
        $compositeKey = "{$sheetKey}.{$attribute}";

        // Fail closed on unpermitted MaskedTextCell columns regardless of governance or composite rules.
        foreach ([$attribute, $sheetKey] as $colKey) {
            $col = $allColumnsByKey[$colKey] ?? null;

            if ($col instanceof Column) {
                $component = $col->getComponent();

                if (
                    $component instanceof MaskedTextCell
                    && ! $component->allowsExportUnmasked($request)
                    && ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($colKey))
                ) {
                    return [
                        'strategy' => RedactionStrategy::Omit->value,
                        'rule_key' => $colKey,
                    ];
                }
            }
        }

        if ($redactionPlan === null) {
            return [
                'strategy' => RedactionStrategy::Allow->value,
                'rule_key' => $attribute,
            ];
        }

        $resolved = null;

        if ($redactionPlan->isOmitted($compositeKey)) {
            $resolved = [
                'strategy' => RedactionStrategy::Omit->value,
                'rule_key' => $compositeKey,
            ];
        } elseif (array_key_exists($compositeKey, $redactionPlan->columnStrategies)) {
            $resolved = [
                'strategy' => $redactionPlan->columnStrategies[$compositeKey],
                'rule_key' => $compositeKey,
            ];
        }

        if ($resolved === null) {
            foreach ([$attribute, $sheetKey] as $candidateKey) {
                if ($redactionPlan->isOmitted($candidateKey)) {
                    $resolved = [
                        'strategy' => RedactionStrategy::Omit->value,
                        'rule_key' => $candidateKey,
                    ];

                    break;
                }

                if (
                    array_key_exists($candidateKey, $redactionPlan->columnStrategies)
                    && ($redactionPlan->columnStrategies[$candidateKey] !== RedactionStrategy::Allow->value || ! isset($allColumnsByKey[$candidateKey]))
                ) {
                    $resolved = [
                        'strategy' => $redactionPlan->columnStrategies[$candidateKey],
                        'rule_key' => $candidateKey,
                    ];

                    break;
                }

                if (isset($allColumnsByKey[$candidateKey]) && ! array_key_exists($candidateKey, $redactionPlan->columnStrategies)) {
                    $hiddenStrategy = self::resolveHiddenColumnStrategy($allColumnsByKey[$candidateKey], $request);

                    if ($hiddenStrategy !== RedactionStrategy::Allow->value) {
                        $resolved = [
                            'strategy' => $hiddenStrategy,
                            'rule_key' => $candidateKey,
                        ];

                        break;
                    }
                }
            }
        }

        $resolved ??= [
            'strategy' => RedactionStrategy::Allow->value,
            'rule_key' => $attribute,
        ];

        // Never downgrade a permitted MaskedTextCell without unmasking permission to 'allow'.
        if ($resolved['strategy'] === RedactionStrategy::Allow->value) {
            foreach ([$attribute, $sheetKey] as $colKey) {
                $col = $allColumnsByKey[$colKey] ?? null;

                if ($col instanceof Column) {
                    $component = $col->getComponent();

                    if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
                        $colStrategy = $redactionPlan->strategyFor($colKey);

                        if ($colStrategy !== RedactionStrategy::Allow->value) {
                            return [
                                'strategy' => $colStrategy,
                                'rule_key' => $colKey,
                            ];
                        }
                    }
                }
            }
        }

        return $resolved;
    }

    /**
     * Resolve effective child-column redaction semantics for an owning Column using Column::exportChildSheet().
     *
     * @param  Column<mixed>  $column
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @return array{strategy: string, rule_key: string, has_non_allow_non_omit_child: bool, all_children_omitted: bool, is_composite_override: bool}
     */
    public static function resolveOwningColumnChildRedaction(
        Column $column,
        array $allColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
    ): array {
        $colKey = $column->getKey();
        $component = $column->getComponent();

        if (
            $component instanceof MaskedTextCell
            && ! $component->allowsExportUnmasked($request)
            && ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($colKey))
        ) {
            return [
                'strategy' => RedactionStrategy::Omit->value,
                'rule_key' => $colKey,
                'has_non_allow_non_omit_child' => false,
                'all_children_omitted' => true,
                'is_composite_override' => false,
            ];
        }

        $colChild = $column->getExportChildSheet();

        if ($colChild === null) {
            $strategy = $redactionPlan?->strategyFor($colKey) ?? RedactionStrategy::Allow->value;

            return [
                'strategy' => $strategy,
                'rule_key' => $redactionPlan?->ruleKeyFor($colKey) ?? $colKey,
                'has_non_allow_non_omit_child' => $strategy !== RedactionStrategy::Allow->value && $strategy !== RedactionStrategy::Omit->value,
                'all_children_omitted' => $strategy === RedactionStrategy::Omit->value,
                'is_composite_override' => false,
            ];
        }

        $sheetKey = $colChild->getKey();

        if ($redactionPlan !== null && ($redactionPlan->isOmitted($colKey) || $redactionPlan->isOmitted($sheetKey))) {
            $omitKey = $redactionPlan->isOmitted($colKey) ? $colKey : $sheetKey;

            return [
                'strategy' => RedactionStrategy::Omit->value,
                'rule_key' => $omitKey,
                'has_non_allow_non_omit_child' => false,
                'all_children_omitted' => true,
                'is_composite_override' => false,
            ];
        }

        if ($colChild->isSimpleValuesSheet()) {
            $attr = (string) $colChild->getSimpleValueAttribute();
            $resolved = self::resolveChildColumnRedaction($sheetKey, $attr, $allColumnsByKey, $request, $redactionPlan);
            $compositeKey = "{$sheetKey}.{$attr}";
            $isCompositeOverride = $resolved['rule_key'] === $compositeKey
                && $redactionPlan !== null
                && (array_key_exists($compositeKey, $redactionPlan->columnStrategies) || $redactionPlan->isOmitted($compositeKey));
            $strategy = $resolved['strategy'];

            return [
                'strategy' => $strategy,
                'rule_key' => $resolved['rule_key'],
                'has_non_allow_non_omit_child' => $strategy !== RedactionStrategy::Allow->value && $strategy !== RedactionStrategy::Omit->value,
                'all_children_omitted' => $strategy === RedactionStrategy::Omit->value,
                'is_composite_override' => $isCompositeOverride,
            ];
        }

        return self::resolveMultiColumnChildRedaction($column, $colChild, $allColumnsByKey, $request, $redactionPlan);
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @return array{strategy: string, rule_key: string, has_non_allow_non_omit_child: bool, all_children_omitted: bool, is_composite_override: bool}
     */
    private static function resolveMultiColumnChildRedaction(
        Column $column,
        XlsxChildSheet $colChild,
        array $allColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
    ): array {
        $colKey = $column->getKey();
        $sheetKey = $colChild->getKey();
        $childColumns = $colChild->getColumns();

        if ($childColumns === []) {
            return self::resolveEmptyChildSheetRedaction($colKey, $sheetKey, $allColumnsByKey, $request, $redactionPlan);
        }

        $resolvedEntries = [];
        $omittedCount = 0;

        foreach ($childColumns as $childCol) {
            $childAttr = $childCol->getAttribute();
            $resolved = self::resolveChildColumnRedaction($sheetKey, $childAttr, $allColumnsByKey, $request, $redactionPlan);
            $compositeKey = "{$sheetKey}.{$childAttr}";
            $isComposite = $resolved['rule_key'] === $compositeKey
                && $redactionPlan !== null
                && (array_key_exists($compositeKey, $redactionPlan->columnStrategies) || $redactionPlan->isOmitted($compositeKey));

            if ($resolved['strategy'] === RedactionStrategy::Omit->value) {
                $omittedCount++;
            }

            $resolvedEntries[$childAttr] = [
                'strategy' => $resolved['strategy'],
                'rule_key' => $resolved['rule_key'],
                'is_composite' => $isComposite,
            ];
        }

        if ($omittedCount === count($childColumns)) {
            $firstEntry = reset($resolvedEntries);

            return [
                'strategy' => RedactionStrategy::Omit->value,
                'rule_key' => $firstEntry['rule_key'],
                'has_non_allow_non_omit_child' => false,
                'all_children_omitted' => true,
                'is_composite_override' => $firstEntry['is_composite'],
            ];
        }

        $usesClosure = $column->getValueResolver() !== null || $column->hasExportFormatter();
        $matchedAttr = null;

        if (! $usesClosure && ! $column->hasJsonPath()) {
            $rawAttr = $column->getAttribute();
            $leafAttr = str_contains($rawAttr, '.') ? Str::afterLast($rawAttr, '.') : $rawAttr;

            if (isset($resolvedEntries[$leafAttr])) {
                $matchedAttr = $leafAttr;
            } elseif (isset($resolvedEntries[$colKey])) {
                $matchedAttr = $colKey;
            }
        }

        $matchedEntry = $matchedAttr !== null ? $resolvedEntries[$matchedAttr] : null;

        if (
            ($matchedEntry !== null && $matchedEntry['strategy'] === RedactionStrategy::Omit->value)
            || ($omittedCount > 0 && $matchedEntry === null)
        ) {
            $omitRuleKey = $matchedEntry['rule_key'] ?? $colKey;
            $omitIsComposite = $matchedEntry['is_composite'] ?? false;

            if ($matchedEntry === null) {
                foreach ($resolvedEntries as $entry) {
                    if ($entry['strategy'] === RedactionStrategy::Omit->value) {
                        $omitRuleKey = $entry['rule_key'];
                        $omitIsComposite = $entry['is_composite'];

                        break;
                    }
                }
            }

            return [
                'strategy' => RedactionStrategy::Omit->value,
                'rule_key' => $omitRuleKey,
                'has_non_allow_non_omit_child' => false,
                'all_children_omitted' => false,
                'is_composite_override' => $omitIsComposite,
            ];
        }

        $bestNonAllow = null;
        $bestRank = -1;

        foreach ($resolvedEntries as $entry) {
            $strat = $entry['strategy'];

            if ($strat === RedactionStrategy::Allow->value || $strat === RedactionStrategy::Omit->value) {
                continue;
            }

            $rank = match ($strat) {
                RedactionStrategy::StaticPlaceholder->value => 5,
                RedactionStrategy::Hash->value => 4,
                RedactionStrategy::Mask->value => 3,
                RedactionStrategy::PartialMask->value => 2,
                'custom' => 1,
                default => 0,
            };

            if ($rank > $bestRank) {
                $bestRank = $rank;
                $bestNonAllow = $entry;
            }
        }

        if ($bestNonAllow !== null) {
            $chosen = ($matchedEntry !== null
                && $matchedEntry['strategy'] !== RedactionStrategy::Allow->value
                && $matchedEntry['strategy'] !== RedactionStrategy::Omit->value)
                ? $matchedEntry
                : $bestNonAllow;

            return [
                'strategy' => $chosen['strategy'],
                'rule_key' => $chosen['rule_key'],
                'has_non_allow_non_omit_child' => true,
                'all_children_omitted' => false,
                'is_composite_override' => $chosen['is_composite'],
            ];
        }

        return [
            'strategy' => RedactionStrategy::Allow->value,
            'rule_key' => $matchedEntry['rule_key'] ?? $colKey,
            'has_non_allow_non_omit_child' => false,
            'all_children_omitted' => false,
            'is_composite_override' => $matchedEntry['is_composite'] ?? false,
        ];
    }

    /**
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @return array{strategy: string, rule_key: string, has_non_allow_non_omit_child: bool, all_children_omitted: bool, is_composite_override: bool}
     */
    private static function resolveEmptyChildSheetRedaction(
        string $colKey,
        string $sheetKey,
        array $allColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
    ): array {
        foreach ([$colKey, $sheetKey] as $candidateKey) {
            $candidateCol = $allColumnsByKey[$candidateKey] ?? null;

            if (! $candidateCol instanceof Column) {
                continue;
            }

            $candidateComp = $candidateCol->getComponent();

            if (
                $candidateComp instanceof MaskedTextCell
                && ! $candidateComp->allowsExportUnmasked($request)
                && ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($candidateKey))
            ) {
                return [
                    'strategy' => RedactionStrategy::Omit->value,
                    'rule_key' => $candidateKey,
                    'has_non_allow_non_omit_child' => false,
                    'all_children_omitted' => true,
                    'is_composite_override' => false,
                ];
            }
        }

        if ($redactionPlan !== null) {
            foreach ([$colKey, $sheetKey] as $candidateKey) {
                if (array_key_exists($candidateKey, $redactionPlan->columnStrategies)) {
                    $strat = $redactionPlan->columnStrategies[$candidateKey];

                    if ($strat !== RedactionStrategy::Allow->value) {
                        return [
                            'strategy' => $strat,
                            'rule_key' => $candidateKey,
                            'has_non_allow_non_omit_child' => $strat !== RedactionStrategy::Omit->value,
                            'all_children_omitted' => $strat === RedactionStrategy::Omit->value,
                            'is_composite_override' => false,
                        ];
                    }
                } elseif ($candidateKey === $sheetKey && isset($allColumnsByKey[$sheetKey])) {
                    $hiddenStrat = self::resolveHiddenColumnStrategy($allColumnsByKey[$sheetKey], $request);

                    if ($hiddenStrat !== RedactionStrategy::Allow->value) {
                        return [
                            'strategy' => $hiddenStrat,
                            'rule_key' => $sheetKey,
                            'has_non_allow_non_omit_child' => $hiddenStrat !== RedactionStrategy::Omit->value,
                            'all_children_omitted' => $hiddenStrat === RedactionStrategy::Omit->value,
                            'is_composite_override' => false,
                        ];
                    }
                }
            }
        }

        return [
            'strategy' => RedactionStrategy::Allow->value,
            'rule_key' => $colKey,
            'has_non_allow_non_omit_child' => false,
            'all_children_omitted' => false,
            'is_composite_override' => false,
        ];
    }

    /**
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     */
    public static function filterActiveChildSheet(
        XlsxChildSheet $childSheet,
        array $allColumnsByKey,
        string $defaultParentKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
    ): ?XlsxChildSheet {
        $sheetKey = $childSheet->getKey();

        if ($redactionPlan !== null && $redactionPlan->isOmitted($sheetKey)) {
            return null;
        }

        $sheetColumn = $allColumnsByKey[$sheetKey] ?? null;

        if ($sheetColumn instanceof Column) {
            $component = $sheetColumn->getComponent();

            if (
                $component instanceof MaskedTextCell
                && ! $component->allowsExportUnmasked($request)
                && ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($sheetKey))
            ) {
                return null;
            }

            if (
                $redactionPlan !== null
                && ! array_key_exists($sheetKey, $redactionPlan->columnStrategies)
                && $sheetColumn->getExportRedaction() === RedactionStrategy::Omit
            ) {
                return null;
            }
        }

        $parentKeyColumn = $childSheet->getParentKeyColumn() ?? $defaultParentKey;

        if (! self::isParentKeyAllowedForExport($parentKeyColumn, $allColumnsByKey, $request, $redactionPlan)) {
            return null;
        }

        $initialColumns = $childSheet->getColumns();

        if ($initialColumns === []) {
            return $childSheet;
        }

        $allowedColumns = [];

        foreach ($initialColumns as $childCol) {
            $resolved = self::resolveChildColumnRedaction(
                sheetKey: $sheetKey,
                attribute: $childCol->getAttribute(),
                allColumnsByKey: $allColumnsByKey,
                request: $request,
                redactionPlan: $redactionPlan,
            );

            if ($resolved['strategy'] === RedactionStrategy::Omit->value) {
                continue;
            }

            $allowedColumns[] = $childCol;
        }

        if ($allowedColumns === []) {
            return null;
        }

        if (count($allowedColumns) === count($initialColumns)) {
            return $childSheet;
        }

        return $childSheet->withColumns($allowedColumns);
    }

    /**
     * @param  Column<mixed>  $column
     */
    public static function resolveHiddenColumnStrategy(
        Column $column,
        Request $request,
        ?ExportRedactionProfile $redactionProfile = null,
    ): string {
        $component = $column->getComponent();
        $profileDefault = $column->isSensitive() ? $redactionProfile?->getDefaultForSensitive() : null;
        $rule = $profileDefault ?? $column->getExportRedaction();

        if ($component instanceof MaskedTextCell && $component->allowsExportUnmasked($request)) {
            if ($rule instanceof Closure) {
                return 'custom';
            }

            return $rule instanceof RedactionStrategy ? $rule->value : RedactionStrategy::Allow->value;
        }

        if ($rule instanceof Closure) {
            return 'custom';
        }

        if ($rule instanceof RedactionStrategy) {
            return $rule->value;
        }

        return $column->isSensitive() ? RedactionStrategy::Mask->value : RedactionStrategy::Allow->value;
    }

    /**
     * @return list<string>
     */
    private static function extractLookupValues(XlsxLookupSheet $lookup): array
    {
        $values = [];
        $seen = [];

        foreach ($lookup->rows as $row) {
            $val = $row[0] ?? null;

            if ($val === null || $val === '') {
                continue;
            }

            $str = is_bool($val) ? ($val ? 'true' : 'false') : (string) $val;

            if ($str !== '' && ! isset($seen[$str])) {
                $seen[$str] = true;
                $values[] = $str;
            }
        }

        return $values;
    }

    private static function sanitizePrimarySheetName(string $sheetName): string
    {
        $cleaned = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '', $sheetName);
        $cleaned = trim($cleaned, " \t\n\r\0\x0B'");

        if ($cleaned === '' || strcasecmp($cleaned, 'History') === 0) {
            $cleaned = 'Data';
        }

        $truncated = mb_substr($cleaned, 0, 31, 'UTF-8');
        $truncated = rtrim($truncated, " \t\n\r\0\x0B'");

        return $truncated !== '' ? $truncated : 'Data';
    }

    /**
     * @param  array<string, true>  $usedNames
     */
    private static function deduplicateSheetName(string $sheetName, array $usedNames, string $prefix): string
    {
        $sanitizer = static function (string $name) use ($prefix): string {
            return match ($prefix) {
                'Rel' => XlsxChildSheet::sanitizeSheetName($name),
                'Matrix' => XlsxMatrixConfig::sanitizeSheetName($name),
                default => XlsxLookupSheet::sanitizeSheetName($name),
            };
        };

        $candidate = $sanitizer($sheetName);

        if (! isset($usedNames[mb_strtolower($candidate, 'UTF-8')])) {
            return $candidate;
        }

        $counter = 2;

        do {
            $suffix = '_'.$counter;
            $base = mb_substr($candidate, 0, max(1, 31 - strlen($suffix)), 'UTF-8');
            $next = $sanitizer($base.$suffix);
            $counter++;
        } while (isset($usedNames[mb_strtolower($next, 'UTF-8')]));

        return $next;
    }

    private static function logWarning(string $message): void
    {
        try {
            $container = Container::getInstance();

            if ($container->bound('log')) {
                $container->make('log')->warning($message);
            }
        } catch (Throwable) {
            // Ignore logging errors during standalone unit tests.
        }
    }
}
