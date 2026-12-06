<?php

declare(strict_types=1);

namespace Tabula\Exports;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Injects OOXML list dataValidations referencing Ref_* lookup sheets into xl/worksheets/sheet1.xml.
 */
final class XlsxDropdownInjector
{
    private const string SPREADSHEET_ML_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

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

        try {
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');

            if (! is_string($xml) || $xml === '') {
                throw new RuntimeException("Missing [xl/worksheets/sheet1.xml] in XLSX archive [{$filePath}].");
            }

            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->preserveWhiteSpace = true;
            $dom->formatOutput = false;

            if (! $dom->loadXML($xml)) {
                throw new RuntimeException("Unable to parse [xl/worksheets/sheet1.xml] in XLSX archive [{$filePath}].");
            }

            $worksheet = $dom->documentElement;

            if (! $worksheet instanceof DOMElement) {
                throw new RuntimeException("Missing root <worksheet> element in [{$filePath}].");
            }

            foreach ($worksheet->getElementsByTagNameNS(self::SPREADSHEET_ML_NS, 'dataValidations') as $existingNode) {
                if ($existingNode->parentNode === $worksheet) {
                    $worksheet->removeChild($existingNode);
                    break;
                }
            }

            $dataValidations = $dom->createElementNS(self::SPREADSHEET_ML_NS, 'dataValidations');
            $dataValidations->setAttribute('count', (string) count($validEntries));

            foreach ($validEntries as $entry) {
                $colLetter = self::columnLetter($entry['column_index']);
                $sqref = sprintf('%s%d:%s%d', $colLetter, $entry['first_data_row'], $colLetter, $entry['last_data_row']);
                $allowMultiple = (bool) ($entry['allow_multiple'] ?? false);

                $validation = $dom->createElementNS(self::SPREADSHEET_ML_NS, 'dataValidation');
                $validation->setAttribute('type', 'list');
                $validation->setAttribute('allowBlank', '1');
                $validation->setAttribute('showInputMessage', '1');
                $validation->setAttribute('showErrorMessage', '1');

                // Omit showDropDown completely: in OOXML, showDropDown="1" hides the Excel dropdown arrow.
                if ($allowMultiple) {
                    $validation->setAttribute('errorStyle', 'information');
                    $validation->setAttribute('promptTitle', 'Select or list values');
                    $validation->setAttribute('prompt', 'Choose from Ref sheet or enter comma-separated values');
                } else {
                    $validation->setAttribute('errorStyle', 'stop');
                }

                $validation->setAttribute('sqref', $sqref);

                $escapedSheet = str_replace("'", "''", $entry['lookup_sheet_name']);
                $formulaText = sprintf("'%s'!\$A\$2:\$A\$%d", $escapedSheet, $entry['lookup_last_row']);

                $formula1 = $dom->createElementNS(self::SPREADSHEET_ML_NS, 'formula1');
                $formula1->appendChild($dom->createTextNode($formulaText));
                $validation->appendChild($formula1);

                $dataValidations->appendChild($validation);
            }

            $insertBefore = null;

            foreach ($worksheet->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, self::POST_VALIDATION_ELEMENTS, true)) {
                    $insertBefore = $child;

                    break;
                }
            }

            if ($insertBefore !== null) {
                $worksheet->insertBefore($dataValidations, $insertBefore);
            } else {
                $worksheet->appendChild($dataValidations);
            }

            $updatedXml = $dom->saveXML();

            if (! is_string($updatedXml)) {
                throw new RuntimeException("Unable to serialize updated sheet1.xml for [{$filePath}].");
            }

            if (! $zip->addFromString('xl/worksheets/sheet1.xml', $updatedXml)) {
                throw new RuntimeException("Unable to write updated sheet1.xml into [{$filePath}].");
            }
        } finally {
            $zip->close();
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
