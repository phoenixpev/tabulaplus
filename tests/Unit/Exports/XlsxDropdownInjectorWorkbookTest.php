<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Exports;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tabula\Exports\XlsxDropdownInjector;
use Tabula\Exports\XlsxSheetValidation;
use Tabula\Exports\XlsxSheetViewOptions;
use ZipArchive;

final class XlsxDropdownInjectorWorkbookTest extends TestCase
{
    private const string NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const string R_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public function test_inject_workbook_modifies_multiple_sheets_with_ecma_376_element_ordering_in_one_pass(): void
    {
        $sheet1Xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="'.self::NS.'" xmlns:r="'.self::R_NS.'">'
            .'<dimension ref="A1:D5"/>'
            .'<sheetViews><sheetView tabSelected="1" workbookViewId="0"/></sheetViews>'
            .'<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Order</t></is></c></row></sheetData>'
            .'<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            .'<legacyDrawing r:id="rId1"/>'
            .'</worksheet>';

        $sheet2Xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="'.self::NS.'">'
            .'<dimension ref="A1:E10"/>'
            .'<cols><col min="1" max="5" width="15" customWidth="true"/></cols>'
            .'<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Order #</t></is></c></row></sheetData>'
            .'<mergeCells count="1"><mergeCell ref="D1:E1"/></mergeCells>'
            .'<extLst/>'
            .'</worksheet>';

        $sheet3Xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="'.self::NS.'">'
            .'<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Email</t></is></c></row></sheetData>'
            .'</worksheet>';

        $path = $this->createWorkbook([
            'xl/workbook.xml' => '<workbook xmlns="'.self::NS.'"><sheets><sheet name="Orders" sheetId="1"/><sheet name="Rel_OrderItems" sheetId="2"/><sheet name="Matrix_Roles" sheetId="3"/></sheets></workbook>',
            'xl/styles.xml' => '<styleSheet xmlns="'.self::NS.'"/>',
            'xl/worksheets/sheet1.xml' => $sheet1Xml,
            'xl/worksheets/sheet2.xml' => $sheet2Xml,
            'xl/worksheets/sheet3.xml' => $sheet3Xml,
        ]);

        try {
            XlsxDropdownInjector::injectWorkbook(
                filePath: $path,
                validationsBySheetIndex: [
                    1 => [
                        new XlsxSheetValidation(
                            startColumnIndex: 2,
                            endColumnIndex: 2,
                            firstDataRow: 6,
                            lastDataRow: 105,
                            formulaSheetName: 'Ref_Status',
                            formulaColumnIndex: 0,
                            formulaFirstRow: 2,
                            formulaLastRow: 4,
                            allowMultiple: false,
                        ),
                    ],
                    2 => [
                        new XlsxSheetValidation(
                            startColumnIndex: 0,
                            endColumnIndex: 0,
                            firstDataRow: 2,
                            lastDataRow: 2001,
                            formulaSheetName: 'Orders',
                            formulaColumnIndex: 1,
                            formulaFirstRow: 6,
                            formulaLastRow: 1005,
                            allowMultiple: false,
                        ),
                        new XlsxSheetValidation(
                            startColumnIndex: 1,
                            endColumnIndex: 1,
                            firstDataRow: 2,
                            lastDataRow: 2001,
                            formulaSheetName: "Ref_O'Brien & Products",
                            formulaColumnIndex: 0,
                            formulaFirstRow: 2,
                            formulaLastRow: 50,
                            allowMultiple: false,
                        ),
                    ],
                    3 => [
                        new XlsxSheetValidation(
                            startColumnIndex: 0,
                            endColumnIndex: 0,
                            firstDataRow: 2,
                            lastDataRow: 1001,
                            formulaSheetName: 'Orders',
                            formulaColumnIndex: 0,
                            formulaFirstRow: 2,
                            formulaLastRow: 1001,
                            allowMultiple: false,
                        ),
                        new XlsxSheetValidation(
                            startColumnIndex: 1,
                            endColumnIndex: 4,
                            firstDataRow: 2,
                            lastDataRow: 1001,
                            formulaSheetName: 'Ref_Toggle',
                            formulaColumnIndex: 0,
                            formulaFirstRow: 2,
                            formulaLastRow: 3,
                            allowMultiple: false,
                        ),
                    ],
                ],
                viewOptionsBySheetIndex: [
                    1 => new XlsxSheetViewOptions(freezeHeaderRow: true, headerRowIndex: 5, autoFilterRef: 'A5:D105'),
                    2 => new XlsxSheetViewOptions(freezeHeaderRow: true, headerRowIndex: 1, autoFilterRef: 'A1:E10'),
                    3 => new XlsxSheetViewOptions(freezeHeaderRow: true, headerRowIndex: 1),
                ],
            );

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);

            try {
                // Verify workbook.xml & styles.xml untouched
                $this->assertStringContainsString('Rel_OrderItems', (string) $zip->getFromName('xl/workbook.xml'));
                $this->assertSame('<styleSheet xmlns="'.self::NS.'"/>', $zip->getFromName('xl/styles.xml'));

                // Sheet 1: preserves tabSelected="1", ySplit="5", topLeftCell="A6", autoFilter before dataValidations, dataValidations before pageMargins/legacyDrawing
                $s1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
                $this->assertStringNotContainsString('showDropDown', $s1);

                $dom1 = new DOMDocument;
                $this->assertTrue($dom1->loadXML($s1));
                $this->assertSame(
                    ['dimension', 'sheetViews', 'sheetData', 'autoFilter', 'dataValidations', 'pageMargins', 'legacyDrawing'],
                    $this->childElementNames($dom1),
                );
                $xp1 = $this->xpath($dom1);
                $this->assertSame('1', $xp1->query('/x:worksheet/x:sheetViews/x:sheetView')->item(0)?->attributes?->getNamedItem('tabSelected')?->nodeValue);
                $this->assertSame('5', $xp1->query('/x:worksheet/x:sheetViews/x:sheetView/x:pane')->item(0)?->attributes?->getNamedItem('ySplit')?->nodeValue);
                $this->assertSame('A6', $xp1->query('/x:worksheet/x:sheetViews/x:sheetView/x:pane')->item(0)?->attributes?->getNamedItem('topLeftCell')?->nodeValue);
                $this->assertSame('A5:D105', $xp1->query('/x:worksheet/x:autoFilter')->item(0)?->attributes?->getNamedItem('ref')?->nodeValue);
                $this->assertSame('C6:C105', $xp1->query('/x:worksheet/x:dataValidations/x:dataValidation')->item(0)?->attributes?->getNamedItem('sqref')?->nodeValue);

                // Sheet 2: sheetViews injected before cols & sheetData, autoFilter before mergeCells & dataValidations, dataValidations before extLst
                $s2 = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
                $this->assertStringNotContainsString('showDropDown', $s2);
                $dom2 = new DOMDocument;
                $this->assertTrue($dom2->loadXML($s2));
                $this->assertSame(
                    ['dimension', 'sheetViews', 'cols', 'sheetData', 'autoFilter', 'mergeCells', 'dataValidations', 'extLst'],
                    $this->childElementNames($dom2),
                );
                $xp2 = $this->xpath($dom2);
                $this->assertNull($xp2->query('/x:worksheet/x:sheetViews/x:sheetView')->item(0)?->attributes?->getNamedItem('tabSelected'));
                $this->assertSame('1', $xp2->query('/x:worksheet/x:sheetViews/x:sheetView/x:pane')->item(0)?->attributes?->getNamedItem('ySplit')?->nodeValue);
                $this->assertSame("'Orders'!\$B\$6:\$B\$1005", $xp2->query('/x:worksheet/x:dataValidations/x:dataValidation[1]/x:formula1')->item(0)?->nodeValue);
                $this->assertSame("'Ref_O''Brien & Products'!\$A\$2:\$A\$50", $xp2->query('/x:worksheet/x:dataValidations/x:dataValidation[2]/x:formula1')->item(0)?->nodeValue);

                // Sheet 3: Matrix range B2:E1001 referencing Ref_Toggle
                $s3 = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
                $this->assertStringNotContainsString('showDropDown', $s3);
                $dom3 = new DOMDocument;
                $this->assertTrue($dom3->loadXML($s3));
                $this->assertSame(
                    ['sheetViews', 'sheetData', 'dataValidations'],
                    $this->childElementNames($dom3),
                );
                $xp3 = $this->xpath($dom3);
                $this->assertSame('B2:E1001', $xp3->query('/x:worksheet/x:dataValidations/x:dataValidation[2]')->item(0)?->attributes?->getNamedItem('sqref')?->nodeValue);
                $this->assertSame("'Ref_Toggle'!\$A\$2:\$A\$3", $xp3->query('/x:worksheet/x:dataValidations/x:dataValidation[2]/x:formula1')->item(0)?->nodeValue);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    public function test_streaming_injection_keeps_peak_memory_flat_on_20mb_sheet_with_frozen_header_and_autofilter(): void
    {
        $rowTemplate = '<row r="%d"><c r="A%d" t="inlineStr"><is><t>ORD-%06d-Payload-Data-Padding-For-Large-File-Test-0001</t></is></c>'
            .'<c r="B%d" t="inlineStr"><is><t>Customer-Division-Enterprise-Region-%d-Padding-Text-0002</t></is></c>'
            .'<c r="C%d"><v>%d</v></c></row>';

        $tmpXml = tempnam(sys_get_temp_dir(), 'tabula_20mb_');
        $this->assertIsString($tmpXml);
        $handle = fopen($tmpXml, 'wb');
        $this->assertIsResource($handle);

        fwrite($handle, '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.self::NS.'"><dimension ref="A1:C80000"/><sheetData>');

        // ~20 MB XML across ~80,000 rows
        for ($i = 1; $i <= 80000; $i++) {
            fwrite($handle, sprintf($rowTemplate, $i, $i, $i, $i, $i % 10, $i, $i));
        }

        fwrite($handle, '</sheetData><pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>');
        fclose($handle);

        $this->assertGreaterThan(18 * 1024 * 1024, filesize($tmpXml));

        $xlsxPath = tempnam(sys_get_temp_dir(), 'tabula_20mb_xlsx_').'.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $this->assertTrue($zip->addFile($tmpXml, 'xl/worksheets/sheet1.xml'));
        $zip->close();
        @unlink($tmpXml);

        try {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $baseline = memory_get_usage(false);

            XlsxDropdownInjector::injectWorkbook(
                filePath: $xlsxPath,
                validationsBySheetIndex: [
                    1 => [
                        new XlsxSheetValidation(
                            startColumnIndex: 1,
                            endColumnIndex: 1,
                            firstDataRow: 2,
                            lastDataRow: 80000,
                            formulaSheetName: 'Ref_Regions',
                            formulaColumnIndex: 0,
                            formulaFirstRow: 2,
                            formulaLastRow: 11,
                            allowMultiple: true,
                            promptMessage: 'Choose from Ref sheet or enter values separated by |',
                        ),
                    ],
                ],
                viewOptionsBySheetIndex: [
                    1 => new XlsxSheetViewOptions(freezeHeaderRow: true, headerRowIndex: 1, autoFilterRef: 'A1:C80000'),
                ],
            );

            $peakDelta = memory_get_peak_usage(false) - $baseline;
            $this->assertLessThan(4 * 1024 * 1024, $peakDelta, "Peak memory delta {$peakDelta} bytes exceeded 4 MB on 20MB sheet.");

            $verifyZip = new ZipArchive;
            $this->assertTrue($verifyZip->open($xlsxPath) === true);
            $stream = $verifyZip->getStream('xl/worksheets/sheet1.xml');
            $this->assertIsResource($stream);
            $head = fread($stream, 512);
            fclose($stream);
            $verifyZip->close();

            $this->assertIsString($head);
            $this->assertStringContainsString('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2"', $head);
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_inject_workbook_throws_and_cleans_up_all_temp_files_when_secondary_sheet_is_missing(): void
    {
        $dir = sys_get_temp_dir().'/tabula_wb_err_'.uniqid('', true);
        mkdir($dir, 0775, true);
        $path = $dir.'/missing_sheet2.xlsx';

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="'.self::NS.'"><sheetData><row r="1"/></sheetData></worksheet>');
        $zip->close();

        try {
            $this->expectException(RuntimeException::class);
            XlsxDropdownInjector::injectWorkbook($path, [
                1 => [new XlsxSheetValidation(0, 0, 2, 10, 'Ref_A', 0, 2, 3)],
                2 => [new XlsxSheetValidation(0, 0, 2, 10, 'Ref_B', 0, 2, 3)],
            ]);
        } finally {
            $leftover = glob($dir.'/tabula_xlsx_*') ?: [];
            @unlink($path);
            @rmdir($dir);
            $this->assertSame([], $leftover);
        }
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function createWorkbook(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_wb_').'.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    }

    /**
     * @return list<string>
     */
    private function childElementNames(DOMDocument $dom): array
    {
        $names = [];
        $root = $dom->documentElement;
        $this->assertInstanceOf(DOMElement::class, $root);

        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $names[] = $child->localName;
            }
        }

        return $names;
    }

    private function xpath(DOMDocument $dom): DOMXPath
    {
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', self::NS);

        return $xp;
    }
}
