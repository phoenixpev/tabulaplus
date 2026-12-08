<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tabula\Exports\XlsxDropdownInjector;
use ZipArchive;

final class XlsxDropdownInjectorTest extends TestCase
{
    private const string NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const string R_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public function test_injects_single_and_multi_select_validations_with_quoted_sheet_names_and_proper_escaping(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="'.self::NS.'">'
            .'<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Order</t></is></c></row></sheetData>'
            .'<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            .'</worksheet>';

        $path = $this->createXlsxWithSheet($xml);

        try {
            XlsxDropdownInjector::inject($path, [
                [
                    'column_index' => 1,
                    'first_data_row' => 2,
                    'last_data_row' => 25,
                    'lookup_sheet_name' => "Ref_O'Brien & Co",
                    'lookup_last_row' => 8,
                    'allow_multiple' => false,
                ],
                [
                    'column_index' => 26,
                    'first_data_row' => 2,
                    'last_data_row' => 1001,
                    'lookup_sheet_name' => 'Ref_Tags',
                    'lookup_last_row' => 4,
                    'allow_multiple' => true,
                ],
            ]);

            $updatedXml = $this->readSheetXml($path);

            // Literal single quotes in formula1 match DOMDocument output (not &apos; / &#039;).
            $this->assertStringContainsString("'Ref_O''Brien &amp; Co'!\$A\$2:\$A\$8", $updatedXml);
            $this->assertStringNotContainsString('showDropDown', $updatedXml);

            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($updatedXml));

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('x', self::NS);

            $childNames = $this->childElementNames($dom);
            $this->assertSame(['sheetData', 'dataValidations', 'pageMargins'], $childNames);

            $nodes = $xpath->query('/x:worksheet/x:dataValidations/x:dataValidation');
            $this->assertNotFalse($nodes);
            $this->assertSame(2, $nodes->length);

            $single = $nodes->item(0);
            $this->assertInstanceOf(DOMElement::class, $single);
            $this->assertSame('list', $single->getAttribute('type'));
            $this->assertSame('1', $single->getAttribute('allowBlank'));
            $this->assertSame('1', $single->getAttribute('showInputMessage'));
            $this->assertSame('1', $single->getAttribute('showErrorMessage'));
            $this->assertSame('stop', $single->getAttribute('errorStyle'));
            $this->assertSame('B2:B25', $single->getAttribute('sqref'));
            $this->assertFalse($single->hasAttribute('showDropDown'));
            $this->assertSame("'Ref_O''Brien & Co'!\$A\$2:\$A\$8", $xpath->query('x:formula1', $single)->item(0)?->nodeValue);

            $multi = $nodes->item(1);
            $this->assertInstanceOf(DOMElement::class, $multi);
            $this->assertSame('information', $multi->getAttribute('errorStyle'));
            $this->assertSame('Select or list values', $multi->getAttribute('promptTitle'));
            $this->assertSame('Choose from Ref sheet or enter comma-separated values', $multi->getAttribute('prompt'));
            $this->assertSame('AA2:AA1001', $multi->getAttribute('sqref'));
            $this->assertSame("'Ref_Tags'!\$A\$2:\$A\$4", $xpath->query('x:formula1', $multi)->item(0)?->nodeValue);
        } finally {
            @unlink($path);
        }
    }

    public function test_handles_self_closing_sheet_data_and_boundary_splitting(): void
    {
        foreach (['<sheetData/>', '<sheetData />'] as $tag) {
            $padding = str_repeat(' ', 65530);
            $xml = '<?xml version="1.0" encoding="UTF-8"?>'
                .'<worksheet xmlns="'.self::NS.'" xmlns:r="'.self::R_NS.'">'
                .'<sheetViews><!-- '.$padding.' --></sheetViews>'
                .$tag
                .'<tableParts count="1"><tablePart r:id="rId1"/></tableParts>'
                .'</worksheet>';

            $path = $this->createXlsxWithSheet($xml);

            try {
                XlsxDropdownInjector::inject($path, [[
                    'column_index' => 0,
                    'first_data_row' => 2,
                    'last_data_row' => 10,
                    'lookup_sheet_name' => 'Ref_Status',
                    'lookup_last_row' => 5,
                ]]);

                $updatedXml = $this->readSheetXml($path);
                $dom = new DOMDocument;
                $this->assertTrue($dom->loadXML($updatedXml));
                $this->assertSame(
                    ['sheetViews', 'sheetData', 'dataValidations', 'tableParts'],
                    $this->childElementNames($dom),
                );
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_replaces_existing_data_validations_and_inserts_before_post_elements_or_closing_worksheet(): void
    {
        $xmlWithExistingAndLegacy = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="'.self::NS.'" xmlns:r="'.self::R_NS.'">'
            .'<sheetData><row r="1"/></sheetData>'
            .'<dataValidations count="1"><dataValidation type="list" sqref="A2:A5"><formula1>\'Old\'!$A$2:$A$3</formula1></dataValidation></dataValidations>'
            .'<legacyDrawing r:id="rId1"/>'
            .'</worksheet>';

        $path1 = $this->createXlsxWithSheet($xmlWithExistingAndLegacy);

        try {
            XlsxDropdownInjector::inject($path1, [[
                'column_index' => 2,
                'first_data_row' => 2,
                'last_data_row' => 20,
                'lookup_sheet_name' => 'Ref_New',
                'lookup_last_row' => 4,
            ]]);

            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($this->readSheetXml($path1)));
            $this->assertSame(['sheetData', 'dataValidations', 'legacyDrawing'], $this->childElementNames($dom));

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('x', self::NS);
            $nodes = $xpath->query('/x:worksheet/x:dataValidations/x:dataValidation');
            $this->assertSame(1, $nodes->length);
            $this->assertSame('C2:C20', $nodes->item(0)?->attributes?->getNamedItem('sqref')?->nodeValue);
        } finally {
            @unlink($path1);
        }

        // Self-closing existing <dataValidations/> and no POST_VALIDATION_ELEMENTS falls back to </worksheet>.
        $xmlSelfClosingDv = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="'.self::NS.'">'
            .'<sheetData><row r="1"/></sheetData>'
            .'<dataValidations count="0"/>'
            .'</worksheet>';

        $path2 = $this->createXlsxWithSheet($xmlSelfClosingDv);

        try {
            XlsxDropdownInjector::inject($path2, [[
                'column_index' => 0,
                'first_data_row' => 2,
                'last_data_row' => 5,
                'lookup_sheet_name' => 'Ref_Fallback',
                'lookup_last_row' => 3,
            ]]);

            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($this->readSheetXml($path2)));
            $this->assertSame(['sheetData', 'dataValidations'], $this->childElementNames($dom));
        } finally {
            @unlink($path2);
        }
    }

    public function test_streaming_injection_keeps_peak_memory_delta_under_4mb_on_10000_plus_rows(): void
    {
        $rowTemplate = '<row r="%d"><c r="A%d" t="inlineStr"><is><t>ORD-%05d-Customer-Payload-Value</t></is></c>'
            .'<c r="B%d" t="inlineStr"><is><t>Team-Alpha-Division-%d</t></is></c>'
            .'<c r="C%d"><v>%d</v></c></row>';

        $tmpXml = tempnam(sys_get_temp_dir(), 'tabula_big_sheet_');
        $this->assertIsString($tmpXml);
        $handle = fopen($tmpXml, 'wb');
        $this->assertIsResource($handle);

        fwrite($handle, '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.self::NS.'"><sheetData>');

        for ($i = 1; $i <= 12000; $i++) {
            fwrite($handle, sprintf($rowTemplate, $i, $i, $i, $i, $i % 10, $i, $i * 100));
        }

        fwrite($handle, '</sheetData><pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>');
        fclose($handle);

        $xlsxPath = tempnam(sys_get_temp_dir(), 'tabula_big_xlsx_').'.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $this->assertTrue($zip->addFile($tmpXml, 'xl/worksheets/sheet1.xml'));
        $zip->close();
        @unlink($tmpXml);

        try {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $baseline = memory_get_usage(false);

            XlsxDropdownInjector::inject($xlsxPath, [[
                'column_index' => 1,
                'first_data_row' => 2,
                'last_data_row' => 12001,
                'lookup_sheet_name' => 'Ref_Teams',
                'lookup_last_row' => 11,
            ]]);

            $peakDelta = memory_get_peak_usage(false) - $baseline;
            $this->assertLessThan(4 * 1024 * 1024, $peakDelta, "Peak memory delta {$peakDelta} bytes exceeded 4 MB.");

            $updatedXml = $this->readSheetXml($xlsxPath);
            $this->assertStringContainsString('<dataValidations count="1">', $updatedXml);
            $this->assertStringContainsString('sqref="B2:B12001"', $updatedXml);
            $this->assertStringContainsString("'Ref_Teams'!\$A\$2:\$A\$11", $updatedXml);
            $this->assertStringContainsString('</dataValidations><pageMargins', $updatedXml);
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_throws_on_empty_or_malformed_sheet_xml_and_cleans_up_temp_files(): void
    {
        $dir = sys_get_temp_dir().'/tabula_inj_err_'.uniqid('', true);
        mkdir($dir, 0775, true);
        $path = $dir.'/broken.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $this->assertTrue($zip->addFromString('xl/worksheets/sheet1.xml', ''));
        $zip->close();

        try {
            $this->expectException(RuntimeException::class);
            XlsxDropdownInjector::inject($path, [[
                'column_index' => 0,
                'first_data_row' => 2,
                'last_data_row' => 5,
                'lookup_sheet_name' => 'Ref_Test',
                'lookup_last_row' => 3,
            ]]);
        } finally {
            $leftover = glob($dir.'/tabula_xlsx_*') ?: [];
            @unlink($path);
            @rmdir($dir);
            $this->assertSame([], $leftover);
        }
    }

    private function createXlsxWithSheet(string $sheetXml): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_ut_').'.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $this->assertTrue($zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml));
        $zip->close();

        return $path;
    }

    private function readSheetXml(string $xlsxPath): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($xlsxPath) === true);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertIsString($xml);

        return $xml;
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
}
