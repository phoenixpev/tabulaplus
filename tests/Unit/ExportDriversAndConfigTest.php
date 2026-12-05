<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Http\Request;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\ExportDriver;
use Tabula\Enums\ExecutionMode;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\Drivers\OpenSpoutXlsxDriver;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class ExportDriversAndConfigTest extends TestCase
{
    public function test_csv_export_driver_streams_utf8_bom_neutralizes_formulas_and_writes_metadata_and_watermark(): void
    {
        $driver = (new CsvExportDriver(delimiter: ',', enclosure: '"', includeBom: true, sanitizeFormulas: true))
            ->withOptions([
                'metadata_header' => [
                    ['Report', '=Orders'],
                    ['Exported By', 'alice@acme.test'],
                ],
                'watermark' => 'Confidential — Internal Only',
            ]);

        $response = $driver->stream(
            'orders-report',
            ['Order #', 'Note', 'Amount', 'Active'],
            [
                ['ORD-1', "=cmd|'/C calc'!A0", -42, false],
                ['ORD-2', '+1+1', 1500, true],
                ['ORD-3', '-2+3', -3.5, null],
                ['ORD-4', '@SUM(A1:A2)', 0, true],
                ['ORD-5', "\tinjected", 10, false],
                ['ORD-6', "\rinjected", 20, true],
            ],
        );

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="orders-report.csv"', $response->headers->get('Content-Disposition'));

        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $withoutBom = substr($csv, 3);

        $this->assertStringContainsString("Report,'=Orders", $withoutBom);
        $this->assertStringContainsString("ORD-1,\"'=cmd|'/C calc'!A0\",-42,false", $withoutBom);
        $this->assertStringContainsString("ORD-2,'+1+1,1500,true", $withoutBom);
        $this->assertStringContainsString("ORD-3,'-2+3,-3.5,", $withoutBom);
        $this->assertStringContainsString("ORD-4,'@SUM(A1:A2),0,true", $withoutBom);
        $this->assertStringContainsString("ORD-5,\"'\tinjected\",10,false", $withoutBom);
        $this->assertStringContainsString("ORD-6,\"'\rinjected\",20,true", $withoutBom);
        $this->assertStringContainsString('"Confidential — Internal Only"', $withoutBom);

        // writeToFile writes identical CSV to disk path.
        $tempPath = sys_get_temp_dir().'/tabula_csv_test_'.uniqid('', true).'.csv';

        try {
            $driver->writeToFile($tempPath, ['Col'], [['=1+1']]);
            $written = file_get_contents($tempPath);
            $this->assertIsString($written);
            $this->assertStringContainsString("'=1+1", $written);
        } finally {
            @unlink($tempPath);
        }

        // With sanitize_formulas disabled, '=' is left unquoted.
        $rawDriver = new CsvExportDriver(includeBom: false, sanitizeFormulas: false);
        $rawTemp = sys_get_temp_dir().'/tabula_csv_raw_'.uniqid('', true).'.csv';

        try {
            $rawDriver->writeToFile($rawTemp, ['Col'], [['=1+1']]);
            $written = file_get_contents($rawTemp);
            $this->assertSame("Col\n=1+1\n", $written);
        } finally {
            @unlink($rawTemp);
        }
    }

    public function test_open_spout_xlsx_driver_throws_clear_exception_when_dependency_is_absent(): void
    {
        $driver = new OpenSpoutXlsxDriver;
        $this->assertSame('xlsx', $driver->format());
        $this->assertSame('xlsx', $driver->extension());

        if (! class_exists(Writer::class)) {
            $this->expectException(MissingExportDependencyException::class);
            $this->expectExceptionMessage('openspout/openspout');
            $driver->stream('orders', ['Order #'], [['ORD-1']]);
        } else {
            $this->assertSame(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $driver->mimeType(),
            );
        }
    }

    public function test_export_config_and_custom_driver_extension_and_column_export_formatting(): void
    {
        $config = ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->filename(static fn (): string => 'custom-orders')
            ->mode(ExecutionMode::Queued)
            ->queueThreshold(500)
            ->chunkSize(250)
            ->maxRows(10000)
            ->allowColumnSelection(false)
            ->allowScopeSelection(false)
            ->withMetadataHeader(true)
            ->watermark('Internal')
            ->password('secret');

        $req = Request::create('/orders');
        $this->assertSame(['csv', 'xlsx'], $config->getFormatKeys());
        $this->assertSame('custom-orders', $config->resolveFilename($req));
        $this->assertSame(ExecutionMode::Queued, $config->getMode());
        $this->assertSame(500, $config->getQueueThreshold());
        $this->assertSame(250, $config->getChunkSize());
        $this->assertSame(10000, $config->getMaxRows());
        $this->assertFalse($config->allowsColumnSelection());
        $this->assertFalse($config->allowsScopeSelection());
        $this->assertTrue($config->hasMetadataHeader());
        $this->assertSame('Internal', $config->resolveWatermark($req));
        $this->assertSame('secret', $config->resolvePassword($req));

        $customDriver = new class implements ExportDriver
        {
            public function format(): string
            {
                return 'pdf';
            }

            public function extension(): string
            {
                return 'pdf';
            }

            public function mimeType(): string
            {
                return 'application/pdf';
            }

            public function stream(string $filename, array $headers, iterable $rows): StreamedResponse
            {
                return new StreamedResponse(static fn () => null);
            }

            public function writeToFile(string $localPath, array $headers, iterable $rows): void {}
        };

        Tabula::extendExportDriver('pdf', static fn (): ExportDriver => $customDriver);
        $this->assertSame($customDriver, $this->app->make(ExportManager::class)->driver('pdf'));

        // Column export formatting & MaskedTextCell zero-leak guard.
        $row = (object) [
            'order_number' => 'ORD-10',
            'amount_cents' => 2550,
            'is_priority' => false,
            'tax_id' => '123-45-6789',
        ];

        $textCol = TextColumn::make('order_number');
        $moneyCol = MoneyColumn::make('amount_cents')->exportFormat(static fn (mixed $v): string => '$'.number_format(((int) $v) / 100, 2));
        $boolCol = BooleanColumn::make('is_priority')->exportable(false);
        $maskedClosed = Column::make('tax_id')->component(MaskedTextCell::make()->maskUsing(static fn (string $v): string => '***-**-'.substr($v, -4)));
        $maskedOpen = Column::make('tax_id')->component(MaskedTextCell::make()->exportUnmasked(true));

        $this->assertSame('ORD-10', $textCol->formatForExport($row, $req));
        $this->assertSame('$25.50', $moneyCol->formatForExport($row, $req));
        $this->assertFalse($boolCol->isExportable());
        $this->assertSame('***-**-6789', $maskedClosed->formatForExport($row, $req));
        $this->assertSame('123-45-6789', $maskedOpen->formatForExport($row, $req));
    }
}
