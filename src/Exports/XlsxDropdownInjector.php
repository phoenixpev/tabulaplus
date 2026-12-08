<?php

declare(strict_types=1);

namespace Tabula\Exports;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Injects OOXML list dataValidations referencing Ref_* lookup sheets into xl/worksheets/sheet1.xml.
 */
final class XlsxDropdownInjector
{
    private const int CHUNK_BYTES = 65536;

    private const int CARRY_BYTES = 32;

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
     * @param  list<array{
     *     column_index: int,
     *     first_data_row: int,
     *     last_data_row: int,
     *     lookup_sheet_name: string,
     *     lookup_last_row: int,
     *     allow_multiple?: bool,
     * }>  $validations
     */
    public static function inject(string $filePath, array $validations): void
    {
        if ($validations === []) {
            return;
        }

        $validEntries = array_values(array_filter(
            $validations,
            static fn (array $entry): bool => $entry['column_index'] >= 0
                && $entry['first_data_row'] >= 1
                && $entry['last_data_row'] >= $entry['first_data_row']
                && $entry['lookup_last_row'] >= 2
                && $entry['lookup_sheet_name'] !== '',
        ));

        if ($validEntries === []) {
            return;
        }

        $zip = new ZipArchive;

        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("Unable to open XLSX archive [{$filePath}] for dropdown injection.");
        }

        $zipClosed = false;
        $tmpPath = null;
        $stream = null;
        $tmpOut = null;

        try {
            $stream = $zip->getStream('xl/worksheets/sheet1.xml');

            if ($stream === false) {
                throw new RuntimeException("Missing [xl/worksheets/sheet1.xml] in XLSX archive [{$filePath}].");
            }

            $tmpPath = self::allocateTempFile($filePath);
            $tmpOut = fopen($tmpPath, 'wb');

            if ($tmpOut === false) {
                throw new RuntimeException("Unable to open temporary file [{$tmpPath}] for dropdown injection.");
            }

            $buffer = '';
            $tail = '';
            $foundSheetDataEnd = false;
            $sawOpeningSheetData = false;
            $bytesRead = 0;

            while (! feof($stream)) {
                $chunk = fread($stream, self::CHUNK_BYTES);

                if ($chunk === false) {
                    throw new RuntimeException("Unable to read [xl/worksheets/sheet1.xml] from XLSX archive [{$filePath}].");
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

                if (! $sawOpeningSheetData) {
                    if (preg_match('/<sheetData(?:\s[^>]*)?\/>/', $buffer, $selfClosingMatch, PREG_OFFSET_CAPTURE) === 1) {
                        $splitAt = $selfClosingMatch[0][1] + strlen($selfClosingMatch[0][0]);
                        self::writeAll($tmpOut, substr($buffer, 0, $splitAt), $filePath);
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
                    self::writeAll($tmpOut, substr($buffer, 0, $splitAt), $filePath);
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
                        self::writeAll($tmpOut, substr($buffer, 0, $flushLen), $filePath);
                        $buffer = substr($buffer, $flushLen);
                    }
                }
            }

            if ($bytesRead === 0) {
                throw new RuntimeException("Missing [xl/worksheets/sheet1.xml] in XLSX archive [{$filePath}].");
            }

            if (! $foundSheetDataEnd) {
                if (strpos($buffer, '</worksheet>') === false) {
                    throw new RuntimeException("Missing [</sheetData>] or [</worksheet>] in [xl/worksheets/sheet1.xml] of [{$filePath}].");
                }

                $tail = $buffer;
                $buffer = '';
            } elseif (strpos($tail, '</worksheet>') === false) {
                throw new RuntimeException("Missing closing [</worksheet>] tag in [xl/worksheets/sheet1.xml] of [{$filePath}].");
            }

            $tail = (string) preg_replace('/<dataValidations\b[^>]*\/>/s', '', $tail);
            $tail = (string) preg_replace('/<dataValidations\b[^>]*>.*?<\/dataValidations>/s', '', $tail);

            $dvXml = self::buildDataValidationsXml($validEntries);
            $postPattern = '/<\s*(?:'.implode('|', self::POST_VALIDATION_ELEMENTS).')(?=[\s\/>])/';
            $insertAt = null;

            if (preg_match($postPattern, $tail, $postMatch, PREG_OFFSET_CAPTURE) === 1) {
                $insertAt = $postMatch[0][1];
            } else {
                $worksheetClosePos = strpos($tail, '</worksheet>');

                if ($worksheetClosePos !== false) {
                    $insertAt = $worksheetClosePos;
                }
            }

            if ($insertAt === null) {
                throw new RuntimeException("Unable to locate insertion offset for <dataValidations> in [{$filePath}].");
            }

            $updatedTail = substr($tail, 0, $insertAt).$dvXml.substr($tail, $insertAt);
            self::writeAll($tmpOut, $updatedTail, $filePath);

            fclose($stream);
            $stream = null;
            fclose($tmpOut);
            $tmpOut = null;

            if (! $zip->addFile($tmpPath, 'xl/worksheets/sheet1.xml')) {
                throw new RuntimeException("Unable to write updated sheet1.xml into [{$filePath}].");
            }

            $zipClosed = true;

            if (! $zip->close()) {
                throw new RuntimeException("Unable to finalize updated XLSX archive [{$filePath}].");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (is_resource($tmpOut)) {
                fclose($tmpOut);
            }

            if (! $zipClosed) {
                @$zip->close();
            }

            if (is_string($tmpPath) && $tmpPath !== '') {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * @param  list<array{
     *     column_index: int,
     *     first_data_row: int,
     *     last_data_row: int,
     *     lookup_sheet_name: string,
     *     lookup_last_row: int,
     *     allow_multiple?: bool,
     * }>  $validEntries
     */
    private static function buildDataValidationsXml(array $validEntries): string
    {
        $xml = '<dataValidations count="'.count($validEntries).'">';

        foreach ($validEntries as $entry) {
            $colLetter = self::columnLetter($entry['column_index']);
            $sqref = sprintf('%s%d:%s%d', $colLetter, $entry['first_data_row'], $colLetter, $entry['last_data_row']);
            $allowMultiple = (bool) ($entry['allow_multiple'] ?? false);

            // Omit showDropDown completely: in OOXML, showDropDown="1" hides the Excel dropdown arrow.
            $attrs = ' type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1"';

            if ($allowMultiple) {
                $attrs .= ' errorStyle="information"'
                    .' promptTitle="'.htmlspecialchars('Select or list values', ENT_XML1 | ENT_QUOTES, 'UTF-8').'"'
                    .' prompt="'.htmlspecialchars('Choose from Ref sheet or enter comma-separated values', ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';
            } else {
                $attrs .= ' errorStyle="stop"';
            }

            $attrs .= ' sqref="'.htmlspecialchars($sqref, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"';

            $escapedSheet = str_replace("'", "''", $entry['lookup_sheet_name']);
            $formulaText = sprintf("'%s'!\$A\$2:\$A\$%d", $escapedSheet, $entry['lookup_last_row']);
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
    private static function writeAll($handle, string $data, string $filePath): void
    {
        if ($data === '') {
            return;
        }

        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            $written = fwrite($handle, substr($data, $offset));

            if ($written === false || $written === 0) {
                throw new RuntimeException("Unable to write streamed sheet1.xml chunk for [{$filePath}].");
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
