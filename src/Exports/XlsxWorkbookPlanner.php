<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportRelationSpec;
use Tabula\Support\ContainerConfig;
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

        // Resolve base lookup sheets (explicit + auto) only for XLSX exports
        $columnKeys = array_map(static fn (Column $c): string => $c->getKey(), $exportColumns);
        /** @var array<string, XlsxLookupSheet> $lookupByKey */
        $lookupByKey = [];

        if ($format === 'xlsx') {
            $explicitLookupSheets = $exportConfig->resolveLookupSheets($request);
            $baseLookups = XlsxLookupSheet::resolveForColumns(
                columns: $exportColumns,
                explicitSheets: $explicitLookupSheets,
                request: $request,
                includeAutoLookups: $exportConfig->shouldIncludeRelationLookups(),
                allowedColumnKeys: $columnKeys,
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
                    if (! isset($lookupByKey[$impLookup->columnKey]) && in_array($impLookup->columnKey, $columnKeys, true)) {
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
                $pendingChildSheets[] = $cfgChild;
            }
        }

        foreach ($exportColumns as $column) {
            $colKey = $column->getKey();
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
            } elseif ($effectiveMode === XlsxMultiSelectMode::ChildSheet && $format === 'xlsx') {
                $colChild = $column->getExportChildSheet();

                if ($colChild !== null) {
                    $alreadyQueued = false;

                    foreach ($pendingChildSheets as $existingChild) {
                        if ($existingChild->getKey() === $colChild->getKey()) {
                            $alreadyQueued = true;

                            break;
                        }
                    }

                    if (! $alreadyQueued) {
                        $pendingChildSheets[] = $colChild;
                    }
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

                $pKeyCol = $resolvedChild->getParentKeyColumn() ?? $defaultParentKey;
                $pKeyHeader = $resolvedChild->resolveParentKeyHeader($pKeyCol, $exportLabelsByKey[$pKeyCol] ?? null);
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
                /** @var XlsxMatrixConfig $matrixCfg */
                $matrixCfg = $matrixEntry['matrix'];
                $uniqueName = self::deduplicateSheetName($matrixCfg->sheetName, $usedSheetNames, 'Matrix');
                $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
                $resolvedMatrix = $uniqueName !== $matrixCfg->sheetName
                    ? $matrixCfg->withSheetName($uniqueName)
                    : $matrixCfg;

                $pKeyCol = $resolvedMatrix->parentKeyColumn ?? $defaultParentKey;
                $pKeyHeader = $exportLabelsByKey[$pKeyCol] ?? Str::headline($pKeyCol);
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
    private static function resolveDefaultParentKey(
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
