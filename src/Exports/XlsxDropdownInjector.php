<?php

declare(strict_types=1);

namespace Tabula\Exports;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Injects OOXML <sheetViews>, <autoFilter>, and <dataValidations> across arbitrary worksheets in a single O(1) ZipArchive pass.
 */
final class XlsxDropdownInjector
{
    private const int CHUNK_BYTES = 65536;

    private const int CARRY_BYTES = 32;

    /** @var list<string> */
    private const array POST_AUTOFILTER_ELEMENTS = [
        'sortState',
        'dataConsolidate',
        'customSheetViews',
        'mergeCells',
        'phoneticPr',
        'conditionalFormatting',
        'dataValidations',
        'hyperlinks',
        'printOptions',
        'pageMargins',
        'pageSetup',
        'headerFooter',
        'rowBreaks',
        'colBreaks',
        'customProperties',
        'cellWatches',
        'ignoredErrors',
        'smartTags',
        'drawing',
        'drawingHF',
        'picture',
        'oleObjects',
        'controls',
        'webPublishItems',
        'legacyDrawing',
        'tableParts',
        'extLst',
    ];

    /** @var list<string> */
    private const array POST_VALIDATION_ELEMENTS = [
        'hyperlinks',
        'printOptions',
        'pageMargins',
        'pageSetup',
        'headerFooter',
        'rowBreaks',
        'colBreaks',
        'customProperties',
        'cellWatches',
        'ignoredErrors',
        'smartTags',
        'drawing',
        'drawingHF',
        'picture',
        'oleObjects',
        'controls',
        'webPublishItems',
        'legacyDrawing',
        'tableParts',
        'extLst',
    ];

    /**
     * Backwards-compatible single-sheet dropdown injector for xl/worksheets/sheet1.xml.
     *
     * @param  list<array{
     *     column_index: int,
     *     first_data_row: int,
     *     last_data_row: int,
     *     lookup_sheet_name: string,
     *     lookup_last_row: int,
     *     allow_multiple?: bool,
     *     prompt_title?: string|null,
     *     prompt_message?: string|null,
     * }>  $validations
     */
    public static function inject(string $filePath, array $validations): void
    {
        if ($validations === []) {
            return;
        }

        $converted = [];

        foreach ($validations as $entry) {
            if (
                $entry['column_index'] < 0
                || $entry['first_data_row'] < 1
                || $entry['last_data_row'] < $entry['first_data_row']
                || $entry['lookup_last_row'] < 2
                || $entry['lookup_sheet_name'] === ''
            ) {
                continue;
            }

            $converted[] = new XlsxSheetValidation(
                startColumnIndex: $entry['column_index'],
                endColumnIndex: $entry['column_index'],
                firstDataRow: $entry['first_data_row'],
                lastDataRow: $entry['last_data_row'],
                formulaSheetName: $entry['lookup_sheet_name'],
                formulaColumnIndex: 0,
                formulaFirstRow: 2,
                formulaLastRow: $entry['lookup_last_row'],
                allowMultiple: (bool) ($entry['allow_multiple'] ?? false),
                promptTitle: $entry['prompt_title'] ?? null,
                promptMessage: $entry['prompt_message'] ?? null,
            );
        }

        if ($converted === []) {
            return;
        }

        self::injectWorkbook($filePath, [1 => $converted]);
    }

    /**
     * Single-pass ZipArchive O(1) streaming injector across arbitrary worksheets (1-based sheet index).
     *
     * @param  array<int, list<XlsxSheetValidation>>  $validationsBySheetIndex
     * @param  array<int, XlsxSheetViewOptions>  $viewOptionsBySheetIndex
     */
    public static function injectWorkbook(
        string $filePath,
        array $validationsBySheetIndex,
        array $viewOptionsBySheetIndex = [],
    ): void {
        /** @var array<int, list<XlsxSheetValidation>> $filteredValidations */
        $filteredValidations = [];

        foreach ($validationsBySheetIndex as $sheetIndex => $entries) {
            $idx = (int) $sheetIndex;

            if ($idx < 1) {
                continue;
            }

            $valid = [];

            foreach ($entries as $entry) {
                if (self::isValidSheetValidation($entry)) {
                    $valid[] = $entry;
                }
            }

            if ($valid !== []) {
                $filteredValidations[$idx] = $valid;
            }
        }

        /** @var array<int, XlsxSheetViewOptions> $filteredViews */
        $filteredViews = [];

        foreach ($viewOptionsBySheetIndex as $sheetIndex => $options) {
            $idx = (int) $sheetIndex;

            if ($idx < 1) {
                continue;
            }

            if ($options->freezeHeaderRow || ($options->autoFilterRef !== null && trim($options->autoFilterRef) !== '')) {
                $filteredViews[$idx] = $options;
            }
        }

        $targetSheetIndices = array_values(array_unique([
            ...array_keys($filteredValidations),
            ...array_keys($filteredViews),
        ]));
        sort($targetSheetIndices);

        if ($targetSheetIndices === []) {
            return;
        }

        $zip = new ZipArchive;

        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("Unable to open XLSX archive [{$filePath}] for dropdown injection.");
        }

        $zipClosed = false;
        /** @var list<string> $tmpPaths */
        $tmpPaths = [];
        $activeStream = null;
        $activeOut = null;

        try {
            foreach ($targetSheetIndices as $sheetIndex) {
                $entryName = "xl/worksheets/sheet{$sheetIndex}.xml";
                $stream = $zip->getStream($entryName);

                if ($stream === false) {
                    throw new RuntimeException("Missing [{$entryName}] in XLSX archive [{$filePath}].");
                }

                $activeStream = $stream;
                $tmpPath = self::allocateTempFile($filePath);
                $tmpPaths[] = $tmpPath;
                $tmpOut = fopen($tmpPath, 'wb');

                if ($tmpOut === false) {
                    throw new RuntimeException("Unable to open temporary file [{$tmpPath}] for dropdown injection.");
                }

                $activeOut = $tmpOut;

                self::processSheetStream(
                    stream: $stream,
                    tmpOut: $tmpOut,
                    validations: $filteredValidations[$sheetIndex] ?? [],
                    viewOptions: $filteredViews[$sheetIndex] ?? null,
                    entryName: $entryName,
                    filePath: $filePath,
                );

                fclose($stream);
                $activeStream = null;
                fclose($tmpOut);
                $activeOut = null;

                if (! $zip->addFile($tmpPath, $entryName)) {
                    throw new RuntimeException("Unable to write updated {$entryName} into [{$filePath}].");
                }
            }

            $zipClosed = true;

            if (! $zip->close()) {
                throw new RuntimeException("Unable to finalize updated XLSX archive [{$filePath}].");
            }
        } finally {
            if (is_resource($activeStream)) {
                fclose($activeStream);
            }

            if (is_resource($activeOut)) {
                fclose($activeOut);
            }

            if (! $zipClosed) {
                @$zip->close();
            }

            foreach ($tmpPaths as $tmpPath) {
                if ($tmpPath !== '') {
                    @unlink($tmpPath);
                }
            }
        }
    }

    /**
     * @param  resource  $stream
     * @param  resource  $tmpOut
     * @param  list<XlsxSheetValidation>  $validations
     */
    private static function processSheetStream(
        $stream,
        $tmpOut,
        array $validations,
        ?XlsxSheetViewOptions $viewOptions,
        string $entryName,
        string $filePath,
    ): void {
        $needsFreezeHeader = $viewOptions !== null && $viewOptions->freezeHeaderRow;
        $buffer = '';
        $tail = '';
        $preSheetDataInjected = ! $needsFreezeHeader;
        $foundSheetDataEnd = false;
        $sawOpeningSheetData = false;
        $bytesRead = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, self::CHUNK_BYTES);

            if ($chunk === false) {
                throw new RuntimeException("Unable to read [{$entryName}] from XLSX archive [{$filePath}].");
            }

            if ($chunk === '') {
                continue;
            }

            $bytesRead += strlen($chunk);

            if ($foundSheetDataEnd) {
                $tail .= $chunk;

                continue;
            }

            $buffer .= $chunk;

            if (! $preSheetDataInjected) {
                if (preg_match('/<sheetData(?=[\s\/>])/', $buffer, $sdMatch, PREG_OFFSET_CAPTURE) === 1) {
                    $sdPos = $sdMatch[0][1];
                    $preSheetData = substr($buffer, 0, $sdPos);
                    $buffer = substr($buffer, $sdPos);
                    self::writeAll(
                        $tmpOut,
                        self::injectFrozenSheetView($preSheetData, $viewOptions),
                        $filePath,
                        $entryName,
                    );
                    $preSheetDataInjected = true;
                } else {
                    continue;
                }
            }

            if (! $sawOpeningSheetData) {
                if (preg_match('/<sheetData(?:\s[^>]*)?\/>/', $buffer, $selfClosingMatch, PREG_OFFSET_CAPTURE) === 1) {
                    $splitAt = $selfClosingMatch[0][1] + strlen($selfClosingMatch[0][0]);
                    self::writeAll($tmpOut, substr($buffer, 0, $splitAt), $filePath, $entryName);
                    $tail = substr($buffer, $splitAt);
                    $buffer = '';
                    $foundSheetDataEnd = true;

                    continue;
                }

                if (preg_match('/<sheetData(?:\s[^>]*)?>/', $buffer) === 1) {
                    $sawOpeningSheetData = true;
                }
            }

            $endPos = strpos($buffer, '</sheetData>');

            if ($endPos !== false) {
                $splitAt = $endPos + 12;
                self::writeAll($tmpOut, substr($buffer, 0, $splitAt), $filePath, $entryName);
                $tail = substr($buffer, $splitAt);
                $buffer = '';
                $foundSheetDataEnd = true;

                continue;
            }

            if (strlen($buffer) > self::CARRY_BYTES) {
                $keep = self::CARRY_BYTES;

                if (! $sawOpeningSheetData) {
                    $openPos = strpos($buffer, '<sheetData');

                    if ($openPos !== false && (strlen($buffer) - $openPos) <= 4096) {
                        $keep = max(self::CARRY_BYTES, strlen($buffer) - $openPos);
                    }
                }

                $flushLen = strlen($buffer) - $keep;

                if ($flushLen > 0) {
                    self::writeAll($tmpOut, substr($buffer, 0, $flushLen), $filePath, $entryName);
                    $buffer = substr($buffer, $flushLen);
                }
            }
        }

        if ($bytesRead === 0) {
            throw new RuntimeException("Missing [{$entryName}] in XLSX archive [{$filePath}].");
        }

        if (! $foundSheetDataEnd) {
            if (strpos($buffer, '</worksheet>') === false) {
                throw new RuntimeException("Missing [</sheetData>] or [</worksheet>] in [{$entryName}] of [{$filePath}].");
            }

            $tail = $buffer;
            $buffer = '';
        } elseif (strpos($tail, '</worksheet>') === false) {
            throw new RuntimeException("Missing closing [</worksheet>] tag in [{$entryName}] of [{$filePath}].");
        }

        if ($viewOptions !== null && $viewOptions->autoFilterRef !== null && trim($viewOptions->autoFilterRef) !== '') {
            $tail = self::injectAutoFilter($tail, trim($viewOptions->autoFilterRef), $filePath, $entryName);
        }

        if ($validations !== []) {
            $tail = self::injectDataValidations($tail, $validations, $filePath, $entryName);
        }

        self::writeAll($tmpOut, $tail, $filePath, $entryName);
    }

    private static function injectFrozenSheetView(string $preSheetData, XlsxSheetViewOptions $viewOptions): string
    {
        $headerRow = max(1, $viewOptions->headerRowIndex);
        $topLeftCell = 'A'.($headerRow + 1);
        $hasTabSelected = false;

        if (preg_match('/<sheetViews\b[^>]*>.*?<\/sheetViews>|<sheetViews\b[^>]*\/>/s', $preSheetData, $existingMatch, PREG_OFFSET_CAPTURE) === 1) {
            $hasTabSelected = preg_match('/\btabSelected="1"/', $existingMatch[0][0]) === 1;
            $sheetViewsXml = self::buildSheetViewsXml($headerRow, $topLeftCell, $hasTabSelected);

            return substr($preSheetData, 0, $existingMatch[0][1])
                .$sheetViewsXml
                .substr($preSheetData, $existingMatch[0][1] + strlen($existingMatch[0][0]));
        }

        $sheetViewsXml = self::buildSheetViewsXml($headerRow, $topLeftCell, false);

        if (preg_match('/<\s*(?:sheetFormatPr|cols)(?=[\s\/>])/', $preSheetData, $insertMatch, PREG_OFFSET_CAPTURE) === 1) {
            $insertAt = $insertMatch[0][1];

            return substr($preSheetData, 0, $insertAt).$sheetViewsXml.substr($preSheetData, $insertAt);
        }

        return $preSheetData.$sheetViewsXml;
    }

    private static function buildSheetViewsXml(int $headerRow, string $topLeftCell, bool $tabSelected): string
    {
        $tabAttr = $tabSelected ? ' tabSelected="1"' : '';

        return '<sheetViews>'
            .'<sheetView'.$tabAttr.' workbookViewId="0">'
            .'<pane ySplit="'.$headerRow.'" topLeftCell="'.$topLeftCell.'" activePane="bottomLeft" state="frozen"/>'
            .'<selection pane="bottomLeft" activeCell="'.$topLeftCell.'" sqref="'.$topLeftCell.'"/>'
            .'</sheetView>'
            .'</sheetViews>';
    }

    private static function injectAutoFilter(string $tail, string $autoFilterRef, string $filePath, string $entryName): string
    {
        $tail = (string) preg_replace('/<autoFilter\b[^>]*\/>/s', '', $tail);
        $tail = (string) preg_replace('/<autoFilter\b[^>]*>.*?<\/autoFilter>/s', '', $tail);

        $afXml = '<autoFilter ref="'.htmlspecialchars($autoFilterRef, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"/>';
        $postPattern = '/<\s*(?:'.implode('|', self::POST_AUTOFILTER_ELEMENTS).')(?=[\s\/>])/';
        $insertAt = self::findInsertOffset($tail, $postPattern);

        if ($insertAt === null) {
            throw new RuntimeException("Unable to locate insertion offset for <autoFilter> in [{$entryName}] of [{$filePath}].");
        }

        return substr($tail, 0, $insertAt).$afXml.substr($tail, $insertAt);
    }

    /**
     * @param  list<XlsxSheetValidation>  $validations
     */
    private static function injectDataValidations(string $tail, array $validations, string $filePath, string $entryName): string
    {
        $tail = (string) preg_replace('/<dataValidations\b[^>]*\/>/s', '', $tail);
        $tail = (string) preg_replace('/<dataValidations\b[^>]*>.*?<\/dataValidations>/s', '', $tail);

        $dvXml = self::buildDataValidationsXml($validations);
        $postPattern = '/<\s*(?:'.implode('|', self::POST_VALIDATION_ELEMENTS).')(?=[\s\/>])/';
        $insertAt = self::findInsertOffset($tail, $postPattern);

        if ($insertAt === null) {
            throw new RuntimeException("Unable to locate insertion offset for <dataValidations> in [{$entryName}] of [{$filePath}].");
        }

        return substr($tail, 0, $insertAt).$dvXml.substr($tail, $insertAt);
    }

    private static function findInsertOffset(string $tail, string $postPattern): ?int
    {
        if (preg_match($postPattern, $tail, $postMatch, PREG_OFFSET_CAPTURE) === 1) {
            return $postMatch[0][1];
        }

        $worksheetClosePos = strpos($tail, '</worksheet>');

        return $worksheetClosePos !== false ? $worksheetClosePos : null;
    }

    private static function isValidSheetValidation(XlsxSheetValidation $entry): bool
    {
        return $entry->startColumnIndex >= 0
            && $entry->endColumnIndex >= $entry->startColumnIndex
            && $entry->firstDataRow >= 1
            && $entry->lastDataRow >= $entry->firstDataRow
            && $entry->formulaColumnIndex >= 0
            && $entry->formulaFirstRow >= 1
            && $entry->formulaLastRow >= $entry->formulaFirstRow
            && $entry->formulaSheetName !== '';
    }

    /**
     * @param  list<XlsxSheetValidation>  $validEntries
     */
    private static function buildDataValidationsXml(array $validEntries): string
    {
        $xml = '<dataValidations count="'.count($validEntries).'">';

        foreach ($validEntries as $entry) {
            $startLetter = self::columnLetter($entry->startColumnIndex);
            $endLetter = self::columnLetter($entry->endColumnIndex);
            $sqref = sprintf('%s%d:%s%d', $startLetter, $entry->firstDataRow, $endLetter, $entry->lastDataRow);

            // Omit showDropDown completely: in OOXML, showDropDown="1" hides the Excel dropdown arrow.
            $attrs = ' type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1"';

            if ($entry->allowMultiple) {
                $promptTitle = $entry->promptTitle ?? 'Select or list values';
                $promptMessage = $entry->promptMessage ?? 'Choose from Ref sheet or enter comma-separated values';
                $attrs .= ' errorStyle="information"'
                    .' promptTitle="'.htmlspecialchars($promptTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"'
                    .' prompt="'.htmlspecialchars($promptMessage, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';
            } else {
                $attrs .= ' errorStyle="stop"';

                if ($entry->promptTitle !== null && $entry->promptTitle !== '') {
                    $attrs .= ' promptTitle="'.htmlspecialchars($entry->promptTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';
                }

                if ($entry->promptMessage !== null && $entry->promptMessage !== '') {
                    $attrs .= ' prompt="'.htmlspecialchars($entry->promptMessage, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';
                }
            }

            if ($entry->errorTitle !== null && $entry->errorTitle !== '') {
                $attrs .= ' errorTitle="'.htmlspecialchars($entry->errorTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';
            }

            if ($entry->errorMessage !== null && $entry->errorMessage !== '') {
                $attrs .= ' error="'.htmlspecialchars($entry->errorMessage, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';
            }

            $attrs .= ' sqref="'.htmlspecialchars($sqref, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';

            $escapedSheet = str_replace("'", "''", $entry->formulaSheetName);
            $formulaColLetter = self::columnLetter($entry->formulaColumnIndex);
            $formulaText = sprintf(
                "'%s'!\$%s\$%d:\$%s\$%d",
                $escapedSheet,
                $formulaColLetter,
                $entry->formulaFirstRow,
                $formulaColLetter,
                $entry->formulaLastRow,
            );
            $encodedFormula = htmlspecialchars($formulaText, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');

            $xml .= '<dataValidation'.$attrs.'><formula1>'.$encodedFormula.'</formula1></dataValidation>';
        }

        return $xml.'</dataValidations>';
    }

    private static function allocateTempFile(string $filePath): string
    {
        $tmpPath = @tempnam(dirname($filePath), 'tabula_xlsx_');

        if ($tmpPath === false) {
            $tmpPath = tempnam(sys_get_temp_dir(), 'tabula_xlsx_');
        }

        if ($tmpPath === false) {
            throw new RuntimeException("Unable to create temporary file for dropdown injection on [{$filePath}].");
        }

        return $tmpPath;
    }

    /**
     * @param  resource  $handle
     */
    private static function writeAll($handle, string $data, string $filePath, string $entryName = 'sheet1.xml'): void
    {
        if ($data === '') {
            return;
        }

        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            $written = fwrite($handle, substr($data, $offset));

            if ($written === false || $written === 0) {
                throw new RuntimeException("Unable to write streamed {$entryName} chunk for [{$filePath}].");
            }

            $offset += $written;
        }
    }

    public static function columnLetter(int $zeroBasedIndex): string
    {
        if ($zeroBasedIndex < 0) {
            throw new InvalidArgumentException("Column index must be non-negative, [{$zeroBasedIndex}] given.");
        }

        $index = $zeroBasedIndex;
        $letter = '';

        while ($index >= 0) {
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26) - 1;
        }

        return $letter;
    }
}
