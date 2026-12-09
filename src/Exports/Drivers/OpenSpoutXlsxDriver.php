<?php

declare(strict_types=1);

namespace Tabula\Exports\Drivers;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use SplQueue;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Contracts\ExportDriver;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\XlsxDropdownInjector;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Exports\XlsxSheetValidation;
use Tabula\Exports\XlsxSheetViewOptions;
use Tabula\Exports\XlsxWorkbookPlanner;
use Tabula\Formatting\ConditionalFormattingEvaluator;
use Tabula\Formatting\ExportFormattingContext;
use Tabula\Formatting\ExportStylePalette;

/**
 * Optional streaming OpenSpout XLSX export driver throwing MissingExportDependencyException when openspout/openspout is absent.
 */
final class OpenSpoutXlsxDriver implements ExportDriver
{
    /** @var list<list<scalar|null>> */
    private array $metadataHeader = [];

    private ?string $watermark = null;

    private ?string $password = null;

    /** @var list<XlsxLookupSheet> */
    private array $lookupSheets = [];

    /** @var list<string> */
    private array $columnKeys = [];

    private ?int $headerRowIndex = null;

    private ?XlsxWorkbookPlanner $workbookPlanner = null;

    /** @var array<string, int> */
    private array $slotCounts = [];

    /** @var list<array{sheet_name: string, sheet_index: int, headers: list<string>, rows: iterable<list<scalar|null>>}> */
    private array $companionSheets = [];

    /** @var array<int, list<XlsxSheetValidation>>|null */
    private ?array $validationsBySheet = null;

    /** @var array<int, XlsxSheetViewOptions>|null */
    private ?array $viewOptionsBySheet = null;

    private bool $freezeHeaderRow = false;

    private bool $autoFilter = false;

    private ?ExportFormattingContext $formattingContext = null;

    /** @var SplQueue<array{cells: array<string, mixed>, row_tone: ?string, cell_meta: array<string, array{tone?: string, tooltip?: string}>}>|null */
    private ?SplQueue $formattingRowBuffer = null;

    /** @var array<string, true> */
    private array $maskedColumnKeys = [];

    /** @var array<string, Style> */
    private array $styleCache = [];

    public function __construct(
        private string $sheetName = 'Export',
        private bool $sanitizeFormulas = true,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;

        if (isset($options['sheet_name']) && is_string($options['sheet_name']) && $options['sheet_name'] !== '') {
            $clone->sheetName = $options['sheet_name'];
        }

        if (array_key_exists('sanitize_formulas', $options)) {
            $clone->sanitizeFormulas = (bool) $options['sanitize_formulas'];
        }

        if (isset($options['metadata_header']) && is_array($options['metadata_header'])) {
            $rows = [];

            foreach ($options['metadata_header'] as $row) {
                if (is_array($row)) {
                    $rows[] = array_values($row);
                }
            }

            $clone->metadataHeader = $rows;
        }

        if (array_key_exists('watermark', $options)) {
            $clone->watermark = is_string($options['watermark']) && $options['watermark'] !== ''
                ? $options['watermark']
                : null;
        }

        if (array_key_exists('password', $options)) {
            $clone->password = is_string($options['password']) && $options['password'] !== ''
                ? $options['password']
                : null;
        }

        if (isset($options['lookup_sheets']) && is_array($options['lookup_sheets'])) {
            $sheets = [];

            foreach ($options['lookup_sheets'] as $sheet) {
                if ($sheet instanceof XlsxLookupSheet) {
                    $sheets[] = $sheet;
                }
            }

            $clone->lookupSheets = $sheets;
        }

        if (isset($options['column_keys']) && is_array($options['column_keys'])) {
            $clone->columnKeys = array_values(array_map('strval', $options['column_keys']));
        }

        if (array_key_exists('header_row_index', $options)) {
            $clone->headerRowIndex = $options['header_row_index'] !== null
                ? max(1, (int) $options['header_row_index'])
                : null;
        }

        if (array_key_exists('workbook_planner', $options)) {
            $clone->workbookPlanner = $options['workbook_planner'] instanceof XlsxWorkbookPlanner
                ? $options['workbook_planner']
                : null;
        }

        if (isset($options['slot_counts']) && is_array($options['slot_counts'])) {
            $counts = [];

            foreach ($options['slot_counts'] as $k => $v) {
                $counts[(string) $k] = max(1, (int) $v);
            }

            $clone->slotCounts = $counts;
        }

        if (isset($options['companion_sheets']) && is_array($options['companion_sheets'])) {
            $companions = [];

            foreach ($options['companion_sheets'] as $comp) {
                if (
                    is_array($comp)
                    && isset($comp['sheet_name'], $comp['sheet_index'], $comp['headers'], $comp['rows'])
                    && is_string($comp['sheet_name'])
                    && is_array($comp['headers'])
                    && is_iterable($comp['rows'])
                ) {
                    $companions[] = [
                        'sheet_name' => $comp['sheet_name'],
                        'sheet_index' => max(2, (int) $comp['sheet_index']),
                        'headers' => array_values(array_map('strval', $comp['headers'])),
                        'rows' => $comp['rows'],
                    ];
                }
            }

            $clone->companionSheets = $companions;
        }

        if (array_key_exists('validations_by_sheet', $options)) {
            $clone->validationsBySheet = is_array($options['validations_by_sheet'])
                ? $options['validations_by_sheet']
                : null;
        }

        if (array_key_exists('view_options_by_sheet', $options)) {
            $clone->viewOptionsBySheet = is_array($options['view_options_by_sheet'])
                ? $options['view_options_by_sheet']
                : null;
        }

        if (array_key_exists('freeze_header_row', $options)) {
            $clone->freezeHeaderRow = (bool) $options['freeze_header_row'];
        }

        if (array_key_exists('auto_filter', $options)) {
            $clone->autoFilter = (bool) $options['auto_filter'];
        }

        if (array_key_exists('formatting_context', $options)) {
            $clone->formattingContext = $options['formatting_context'] instanceof ExportFormattingContext
                ? $options['formatting_context']
                : null;
        }

        if (array_key_exists('formatting_row_buffer', $options)) {
            $clone->formattingRowBuffer = $options['formatting_row_buffer'] instanceof SplQueue
                ? $options['formatting_row_buffer']
                : null;
        }

        if (isset($options['masked_column_keys']) && is_array($options['masked_column_keys'])) {
            $masked = [];

            foreach ($options['masked_column_keys'] as $maskedKey) {
                if (is_string($maskedKey) && $maskedKey !== '') {
                    $masked[$maskedKey] = true;
                }
            }

            $clone->maskedColumnKeys = $masked;
        }

        return $clone;
    }

    public function format(): string
    {
        return 'xlsx';
    }

    public function extension(): string
    {
        return 'xlsx';
    }

    public function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        $this->assertDependencyInstalled();

        $downloadName = ExportRunner::normalizeFilename($filename, $this->extension());

        return new StreamedResponse(function () use ($headers, $rows): void {
            $tempPath = tempnam(sys_get_temp_dir(), 'tabula_xlsx_');

            if ($tempPath === false) {
                throw new RuntimeException('Unable to allocate temporary file for XLSX export.');
            }

            $xlsxPath = $tempPath.'.xlsx';
            @unlink($tempPath);

            try {
                $this->writeToFile($xlsxPath, $headers, $rows);
                $handle = fopen($xlsxPath, 'rb');

                if ($handle === false) {
                    throw new RuntimeException("Unable to read generated XLSX export [{$xlsxPath}].");
                }

                try {
                    while (! feof($handle)) {
                        echo fread($handle, 8192);
                    }
                } finally {
                    fclose($handle);
                }
            } finally {
                @unlink($xlsxPath);
            }
        }, 200, [
            'Content-Type' => $this->mimeType(),
            'Content-Disposition' => "attachment; filename=\"{$downloadName}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function writeToFile(string $localPath, array $headers, iterable $rows): void
    {
        $this->assertDependencyInstalled();

        $directory = dirname($localPath);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create export directory [{$directory}].");
        }

        $optionsClass = Options::class;
        $writerClass = Writer::class;
        $rowClass = Row::class;

        $options = new $optionsClass;

        if ($this->password !== null && property_exists($options, 'SHOULD_CREATE_NEW_SHEETS_AUTOMATICALLY')) {
            if (method_exists($options, 'setPassword')) {
                $options->setPassword($this->password);
            }
        }

        $writer = new $writerClass($options);
        $writer->openToFile($localPath);

        $primarySheetName = $this->workbookPlanner !== null
            ? $this->workbookPlanner->getPrimarySheetName()
            : $this->sanitizePrimarySheetName($this->sheetName);

        $computedHeaderRowIndex = 1;
        $dataRowCount = 0;
        $resolvedLookups = [];
        /** @var array<int, int> $companionRowCounts */
        $companionRowCounts = [];

        try {
            if (method_exists($writer, 'getCurrentSheet')) {
                $sheet = $writer->getCurrentSheet();

                if (method_exists($sheet, 'setName')) {
                    $sheet->setName($primarySheetName);
                }
            }

            $rowCursor = 0;

            if ($this->metadataHeader !== []) {
                foreach ($this->metadataHeader as $metaRow) {
                    $writer->addRow($rowClass::fromValues($this->formatRowValues($metaRow)));
                    $rowCursor++;
                }

                $writer->addRow($rowClass::fromValues([]));
                $rowCursor++;
            }

            $computedHeaderRowIndex = $rowCursor + 1;
            $writer->addRow($rowClass::fromValues($this->formatRowValues($headers)));

            foreach ($rows as $row) {
                $formattedValues = $this->formatRowValues($row);

                if ($this->formattingContext !== null) {
                    $styles = $this->resolveRowStyles($row);

                    if ($styles !== []) {
                        $writer->addRow($rowClass::fromValuesWithStyles($formattedValues, $styles));
                        $dataRowCount++;

                        continue;
                    }
                }

                $writer->addRow($rowClass::fromValues($formattedValues));
                $dataRowCount++;
            }

            if ($this->watermark !== null) {
                $writer->addRow($rowClass::fromValues([]));
                $writer->addRow($rowClass::fromValues($this->formatRowValues([$this->watermark])));
            }

            $usedSheetNames = [mb_strtolower($primarySheetName, 'UTF-8') => true];

            foreach ($this->companionSheets as $companion) {
                $compName = $companion['sheet_name'];
                $usedSheetNames[mb_strtolower($compName, 'UTF-8')] = true;

                $compSheet = $writer->addNewSheetAndMakeItCurrent();

                if (method_exists($compSheet, 'setName')) {
                    $compSheet->setName($compName);
                }

                $writer->addRow($rowClass::fromValues($this->formatRowValues($companion['headers'])));
                $compRows = 0;

                foreach ($companion['rows'] as $compRow) {
                    $writer->addRow($rowClass::fromValues($this->formatRowValues($compRow)));
                    $compRows++;
                }

                $companionRowCounts[$companion['sheet_index']] = $compRows;
            }

            $lookupSources = $this->workbookPlanner !== null
                ? $this->workbookPlanner->getLookupSheets()
                : $this->lookupSheets;

            foreach ($lookupSources as $lookup) {
                if ($this->workbookPlanner !== null) {
                    $resolvedLookup = $lookup;
                } else {
                    $uniqueName = $this->deduplicateSheetName($lookup->sheetName, $usedSheetNames);
                    $resolvedLookup = $uniqueName !== $lookup->sheetName ? $lookup->withSheetName($uniqueName) : $lookup;
                }

                $usedSheetNames[mb_strtolower($resolvedLookup->sheetName, 'UTF-8')] = true;
                $resolvedLookups[] = $resolvedLookup;

                $lookupSheet = $writer->addNewSheetAndMakeItCurrent();

                if (method_exists($lookupSheet, 'setName')) {
                    $lookupSheet->setName($resolvedLookup->sheetName);
                }

                $writer->addRow($rowClass::fromValues($this->formatRowValues($resolvedLookup->headers)));

                foreach ($resolvedLookup->rows as $lookupRow) {
                    $writer->addRow($rowClass::fromValues($this->formatRowValues($lookupRow)));
                }
            }
        } finally {
            $writer->close();
        }

        if ($this->password !== null) {
            return;
        }

        $effectiveHeaderRow = $this->headerRowIndex ?? $computedHeaderRowIndex;

        if ($this->validationsBySheet !== null || $this->viewOptionsBySheet !== null) {
            XlsxDropdownInjector::injectWorkbook(
                $localPath,
                $this->validationsBySheet ?? [],
                $this->viewOptionsBySheet ?? [],
            );

            return;
        }

        if ($this->workbookPlanner !== null) {
            $validationsBySheet = $this->workbookPlanner->buildWorkbookValidations(
                slotCounts: $this->slotCounts,
                sheet1HeaderRow: $effectiveHeaderRow,
                sheet1DataRowCount: $dataRowCount,
                companionRowCounts: $companionRowCounts,
            );
            $viewOptionsBySheet = $this->workbookPlanner->buildWorkbookViewOptions(
                sheet1HeaderRow: $effectiveHeaderRow,
                sheet1ColCount: count($headers),
                sheet1DataRowCount: $dataRowCount,
                companionRowCounts: $companionRowCounts,
            );

            if ($validationsBySheet !== [] || $viewOptionsBySheet !== []) {
                XlsxDropdownInjector::injectWorkbook($localPath, $validationsBySheet, $viewOptionsBySheet);
            }

            return;
        }

        $validations = $resolvedLookups !== []
            ? $this->buildDropdownValidations(
                resolvedLookups: $resolvedLookups,
                headers: $headers,
                effectiveHeaderRowIndex: $effectiveHeaderRow,
                dataRowCount: $dataRowCount,
            )
            : [];

        $legacyViews = [];

        if ($this->freezeHeaderRow || $this->autoFilter) {
            $colCount = count($headers);
            $autoFilterRef = ($this->autoFilter && $colCount > 0)
                ? sprintf(
                    'A%d:%s%d',
                    $effectiveHeaderRow,
                    XlsxDropdownInjector::columnLetter($colCount - 1),
                    max($effectiveHeaderRow, $effectiveHeaderRow + $dataRowCount),
                )
                : null;
            $legacyViews[1] = new XlsxSheetViewOptions(
                freezeHeaderRow: $this->freezeHeaderRow,
                headerRowIndex: $effectiveHeaderRow,
                autoFilterRef: $autoFilterRef,
            );
        }

        if ($validations !== [] || $legacyViews !== []) {
            $sheet1Validations = [];

            foreach ($validations as $entry) {
                $sheet1Validations[] = new XlsxSheetValidation(
                    startColumnIndex: $entry['column_index'],
                    endColumnIndex: $entry['column_index'],
                    firstDataRow: $entry['first_data_row'],
                    lastDataRow: $entry['last_data_row'],
                    formulaSheetName: $entry['lookup_sheet_name'],
                    formulaColumnIndex: 0,
                    formulaFirstRow: 2,
                    formulaLastRow: $entry['lookup_last_row'],
                    allowMultiple: $entry['allow_multiple'],
                );
            }

            XlsxDropdownInjector::injectWorkbook(
                $localPath,
                $sheet1Validations !== [] ? [1 => $sheet1Validations] : [],
                $legacyViews,
            );
        }
    }

    /**
     * @param  list<XlsxLookupSheet>  $resolvedLookups
     * @param  list<string>  $headers
     * @return list<array{
     *     column_index: int,
     *     first_data_row: int,
     *     last_data_row: int,
     *     lookup_sheet_name: string,
     *     lookup_last_row: int,
     *     allow_multiple: bool,
     * }>
     */
    private function buildDropdownValidations(
        array $resolvedLookups,
        array $headers,
        int $effectiveHeaderRowIndex,
        int $dataRowCount,
    ): array {
        $columnIndexMap = $this->columnKeys !== []
            ? array_flip($this->columnKeys)
            : array_flip(array_values($headers));

        $firstDataRow = $effectiveHeaderRowIndex + 1;
        $validations = [];

        foreach ($resolvedLookups as $lookup) {
            if (! isset($columnIndexMap[$lookup->columnKey])) {
                continue;
            }

            if ($lookup->rows === []) {
                continue;
            }

            $lookupLastRow = 1 + count($lookup->rows);
            $lastDataRow = max(
                $firstDataRow + $lookup->maxValidationRows - 1,
                $firstDataRow + max(0, $dataRowCount - 1),
            );

            $validations[] = [
                'column_index' => (int) $columnIndexMap[$lookup->columnKey],
                'first_data_row' => $firstDataRow,
                'last_data_row' => $lastDataRow,
                'lookup_sheet_name' => $lookup->sheetName,
                'lookup_last_row' => $lookupLastRow,
                'allow_multiple' => $lookup->allowMultiple,
            ];
        }

        return $validations;
    }

    private function sanitizePrimarySheetName(string $sheetName): string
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
    private function deduplicateSheetName(string $sheetName, array $usedNames): string
    {
        $candidate = $sheetName;

        if (! isset($usedNames[mb_strtolower($candidate, 'UTF-8')])) {
            return $candidate;
        }

        $counter = 2;

        do {
            $suffix = '_'.$counter;
            $base = mb_substr($sheetName, 0, max(1, 31 - strlen($suffix)), 'UTF-8');
            $candidate = XlsxLookupSheet::sanitizeSheetName($base.$suffix);
            $counter++;
        } while (isset($usedNames[mb_strtolower($candidate, 'UTF-8')]));

        return $candidate;
    }

    private function assertDependencyInstalled(): void
    {
        if (! class_exists(Writer::class) || ! class_exists(Row::class)) {
            throw MissingExportDependencyException::forXlsx();
        }
    }

    /**
     * @param  list<mixed>  $row
     * @return list<string|int|float|bool|null>
     */
    private function formatRowValues(array $row): array
    {
        $values = [];

        foreach ($row as $cell) {
            if ($cell === null || is_int($cell) || is_float($cell) || is_bool($cell)) {
                $values[] = $cell;

                continue;
            }

            $str = is_scalar($cell) ? (string) $cell : json_encode($cell, JSON_THROW_ON_ERROR);
            $values[] = $this->sanitizeFormulas ? CsvExportDriver::sanitizeFormula($str) : $str;
        }

        return $values;
    }

    /**
     * @param  list<mixed>  $row
     * @return array<int, Style>
     */
    private function resolveRowStyles(array $row): array
    {
        $ctx = $this->formattingContext;

        if ($ctx === null) {
            return [];
        }

        if ($this->formattingRowBuffer !== null && ! $this->formattingRowBuffer->isEmpty()) {
            $snapshot = $this->formattingRowBuffer->dequeue();
            $cells = $snapshot['cells'];
            $phpRowTone = $snapshot['row_tone'];
            $phpCellMeta = $snapshot['cell_meta'];
        } else {
            $cells = [];
            $rowValues = array_is_list($row) ? $row : array_values($row);

            foreach ($this->columnKeys as $idx => $colKey) {
                if (isset($this->maskedColumnKeys[$colKey]) || ! isset($ctx->fieldsByKey[$colKey])) {
                    continue;
                }

                $cells[$colKey] = array_key_exists($colKey, $row)
                    ? $row[$colKey]
                    : ($rowValues[$idx] ?? null);
            }

            $phpRowTone = null;
            $phpCellMeta = [];
        }

        $evaluated = ConditionalFormattingEvaluator::evaluateRow(
            cells: $cells,
            rules: $ctx->rules,
            fieldsByKey: $ctx->fieldsByKey,
            precedence: $ctx->precedence,
            mergeStrategy: $ctx->mergeStrategy,
            now: $ctx->now,
            timezone: $ctx->timezone,
            phpRowTone: $phpRowTone,
            phpCellMeta: $phpCellMeta,
        );

        $rowResolved = $evaluated['row'];
        $cellResolvedMap = $evaluated['cells'];

        if ($rowResolved === null && $phpRowTone !== null) {
            $rowResolved = [
                'tone' => $phpRowTone,
                'palette' => null,
                'emphasis' => 'subtle',
                'font_weight' => null,
                'text_decoration' => null,
            ];
        }

        if ($rowResolved === null && $cellResolvedMap === [] && $phpCellMeta === []) {
            return [];
        }

        $colCount = $this->columnKeys !== [] ? count($this->columnKeys) : count($row);
        $styles = [];

        for ($idx = 0; $idx < $colCount; $idx++) {
            $colKey = $this->columnKeys[$idx] ?? null;

            if ($colKey !== null && isset($this->maskedColumnKeys[$colKey])) {
                continue;
            }

            $cellStyle = $colKey !== null ? ($cellResolvedMap[$colKey] ?? null) : null;
            $phpCellTone = $colKey !== null && is_string($phpCellMeta[$colKey]['tone'] ?? null)
                ? $phpCellMeta[$colKey]['tone']
                : null;

            $effective = $this->mergeCellAndRowStyle($cellStyle, $rowResolved, $phpCellTone, $ctx->precedence);

            if ($effective === null) {
                continue;
            }

            $openSpoutStyle = $this->resolveCachedOpenSpoutStyle($effective);

            if ($openSpoutStyle !== null) {
                $styles[$idx] = $openSpoutStyle;
            }
        }

        return $styles;
    }

    /**
     * @param  array<string, mixed>|null  $cellStyle
     * @param  array<string, mixed>|null  $rowStyle
     * @return array<string, mixed>|null
     */
    private function mergeCellAndRowStyle(
        ?array $cellStyle,
        ?array $rowStyle,
        ?string $phpCellTone,
        FormattingPrecedence $precedence,
    ): ?array {
        if ($cellStyle === null && $rowStyle === null && $phpCellTone === null) {
            return null;
        }

        if ($cellStyle !== null) {
            $cellTone = is_string($cellStyle['tone'] ?? null) ? $cellStyle['tone'] : null;
            $cellPalette = is_string($cellStyle['palette'] ?? null) ? $cellStyle['palette'] : null;
            $hasCellColor = $cellTone !== null || $cellPalette !== null;

            $tone = $cellTone;
            $palette = $cellPalette;
            $emphasis = is_string($cellStyle['emphasis'] ?? null) ? $cellStyle['emphasis'] : 'subtle';

            if (! $hasCellColor) {
                if ($precedence === FormattingPrecedence::PhpWins && $phpCellTone !== null) {
                    $tone = $phpCellTone;
                } elseif ($rowStyle !== null) {
                    $tone = is_string($rowStyle['tone'] ?? null) ? $rowStyle['tone'] : $phpCellTone;
                    $palette = is_string($rowStyle['palette'] ?? null) ? $rowStyle['palette'] : null;
                    $emphasis = is_string($rowStyle['emphasis'] ?? null) ? $rowStyle['emphasis'] : 'subtle';
                } elseif ($phpCellTone !== null) {
                    $tone = $phpCellTone;
                }
            }

            return [
                'tone' => $tone,
                'palette' => $palette,
                'emphasis' => $emphasis,
                'font_weight' => $cellStyle['font_weight'] ?? ($rowStyle['font_weight'] ?? null),
                'text_decoration' => $cellStyle['text_decoration'] ?? ($rowStyle['text_decoration'] ?? null),
            ];
        }

        if ($phpCellTone !== null && $precedence === FormattingPrecedence::PhpWins) {
            return [
                'tone' => $phpCellTone,
                'palette' => null,
                'emphasis' => 'subtle',
                'font_weight' => $rowStyle['font_weight'] ?? null,
                'text_decoration' => $rowStyle['text_decoration'] ?? null,
            ];
        }

        if ($rowStyle !== null) {
            $rowTone = is_string($rowStyle['tone'] ?? null) ? $rowStyle['tone'] : null;
            $rowPalette = is_string($rowStyle['palette'] ?? null) ? $rowStyle['palette'] : null;

            return [
                'tone' => ($rowTone !== null || $rowPalette !== null) ? $rowTone : $phpCellTone,
                'palette' => $rowPalette,
                'emphasis' => is_string($rowStyle['emphasis'] ?? null) ? $rowStyle['emphasis'] : 'subtle',
                'font_weight' => $rowStyle['font_weight'] ?? null,
                'text_decoration' => $rowStyle['text_decoration'] ?? null,
            ];
        }

        return [
            'tone' => $phpCellTone,
            'palette' => null,
            'emphasis' => 'subtle',
            'font_weight' => null,
            'text_decoration' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $resolved
     */
    private function resolveCachedOpenSpoutStyle(array $resolved): ?Style
    {
        $cacheKey = implode('|', [
            (string) ($resolved['tone'] ?? ''),
            (string) ($resolved['palette'] ?? ''),
            (string) ($resolved['emphasis'] ?? 'subtle'),
            (string) ($resolved['font_weight'] ?? ''),
            (string) ($resolved['text_decoration'] ?? ''),
        ]);

        if (array_key_exists($cacheKey, $this->styleCache)) {
            return $this->styleCache[$cacheKey];
        }

        $built = ExportStylePalette::toOpenSpoutStyle($resolved);

        if ($built !== null) {
            $this->styleCache[$cacheKey] = $built;
        }

        return $built;
    }
}
