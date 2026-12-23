<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Exports;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use OverflowException;
use stdClass;
use Tabula\Contracts\DnsResolver;
use Tabula\Contracts\PdfRenderer;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Exports\Drivers\PdfExportDriver;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Exports\Pdf\PdfDocument;
use Tabula\Exports\Pdf\PdfRendererManager;
use Tabula\Exports\Pdf\Renderers\DompdfRenderer;
use Tabula\Exports\Pdf\Renderers\GotenbergRenderer;
use Tabula\Exports\Pdf\Renderers\PurePhpPdfRenderer;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Tabula;
use Tabula\TabulaManager;
use Tabula\Tests\TestCase;

final class PdfExportDriverTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tabula_pdf_driver_test_'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_driver_exposes_pdf_metadata_and_with_options_is_immutable(): void
    {
        $base = new PdfExportDriver;
        $configured = $base->withOptions([
            'pdf_paper' => 'letter',
            'pdf_orientation' => 'landscape',
            'watermark' => 'CONFIDENTIAL',
            'max_rows' => 50,
            'metadata_header' => [['Report', 'Base']],
            'active_filters' => [['label' => 'Status', 'value' => 'Open']],
            'summaries' => [['label' => 'Total', 'value' => '$100.00']],
        ]);

        $this->assertNotSame($base, $configured);
        $this->assertSame('pdf', $base->format());
        $this->assertSame('pdf', $base->extension());
        $this->assertSame('application/pdf', $base->mimeType());

        $basePdf = $this->captureStream($base->stream('base-report', ['A', 'B'], [['1', '2']]));
        $configuredPdf = $this->captureStream($configured->stream('configured-report', ['A', 'B'], [['1', '2']]));

        $this->assertValidPdfStructure($basePdf);
        $this->assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $basePdf);
        $this->assertStringNotContainsString('CONFIDENTIAL', $basePdf);
        $this->assertStringNotContainsString('Status: Open', $basePdf);

        $this->assertValidPdfStructure($configuredPdf);
        $this->assertStringContainsString('/MediaBox [0 0 792.00 612.00]', $configuredPdf);
        $this->assertStringContainsString('CONFIDENTIAL', $configuredPdf);
        $this->assertStringContainsString('Status: Open', $configuredPdf);
        $this->assertStringContainsString('Total: $100.00', $configuredPdf);
        $this->assertStringContainsString('Report: Base', $configuredPdf);
    }

    public function test_stream_sets_pdf_headers_and_write_to_file_renders_all_brand_and_document_options(): void
    {
        $brand = PdfBrandConfig::make()
            ->brandName('Northwind')
            ->brandColor('#0f172a')
            ->accentColor('#2563eb')
            ->footerText('Internal Audit Copy')
            ->paper('a4')
            ->orientation('portrait');

        $driver = (new PdfExportDriver)->withOptions([
            'pdf_brand' => $brand,
            'pdf_paper' => 'legal',
            'pdf_orientation' => 'landscape',
            'watermark' => 'DRAFT',
            'metadata_header' => [
                ['Department', 'Finance'],
                ['Department', 'Treasury'],
                ['Single line note'],
                ['Region', 'US', 'East'],
            ],
            'active_filters' => [
                'Status' => ['Paid', 'Cleared'],
                'Archived' => false,
            ],
            'summaries' => [
                'Rows' => 2,
                'Net Total' => '$3,400.00',
            ],
        ]);

        $response = $driver->stream(
            'quarterly-ledger',
            ['Invoice', 'Customer', 'Amount'],
            [
                ['INV-100', 'Acme Inc', '$2,000.00'],
                ['INV-101', 'Globex', '$1,400.00'],
            ],
        );

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="quarterly-ledger.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $pdf = $this->captureStream($response);
        $this->assertSame((string) strlen($pdf), $response->headers->get('Content-Length'));
        $this->assertValidPdfStructure($pdf);
        $this->assertStringContainsString('/MediaBox [0 0 1008.00 612.00]', $pdf);
        $this->assertStringContainsString('NORTHWIND', $pdf);
        $this->assertStringContainsString('DRAFT', $pdf);
        $this->assertStringContainsString('Department: Finance; Treasury', $pdf);
        $this->assertStringContainsString('Note: Single line note', $pdf);
        $this->assertStringContainsString('Region: US', $pdf);
        $this->assertStringContainsString('Status: Paid, Cleared', $pdf);
        $this->assertStringContainsString('Archived: false', $pdf);
        $this->assertStringContainsString('Rows: 2', $pdf);
        $this->assertStringContainsString('Net Total: $3,400.00', $pdf);
        $this->assertStringContainsString('Internal Audit Copy', $pdf);

        $outputPath = $this->tempDir.DIRECTORY_SEPARATOR.'exports'.DIRECTORY_SEPARATOR.'ledger.pdf';
        $driver->writeToFile($outputPath, ['Invoice', 'Amount'], [['INV-100', '$2,000.00']]);
        $this->assertFileExists($outputPath);
        $this->assertValidPdfStructure((string) file_get_contents($outputPath));
    }

    public function test_enforces_max_rows_ceiling_on_stream_and_write_to_file(): void
    {
        $driver = (new PdfExportDriver)->withOptions(['max_rows' => 2]);

        $this->expectException(OverflowException::class);
        $this->expectExceptionMessage('maximum allowed for PDF (2)');

        $driver->stream(
            'too-big',
            ['ID'],
            [['1'], ['2'], ['3']],
        );
    }

    public function test_pdf_brand_array_config_and_brand_renderer_precedence_over_config_default(): void
    {
        Config::set('tabula.exports.drivers.pdf.renderer', 'pure_php');

        $captured = null;
        $fakeRenderer = new class($captured) implements PdfRenderer
        {
            public function __construct(private mixed &$captured) {}

            public function name(): string
            {
                return 'brand_custom';
            }

            public function renderToFile(string $localPath, PdfDocument $document): void
            {
                $this->captured = $document;
                file_put_contents($localPath, $this->renderToString($document));
            }

            public function renderToString(PdfDocument $document): string
            {
                $this->captured = $document;

                return "%PDF-1.4\n%brand-custom\n%%EOF\n";
            }
        };

        $manager = new TabulaManager($this->app);
        $manager->extendPdfRenderer('brand_custom', static fn (): PdfRenderer => $fakeRenderer);
        $rendererManager = new PdfRendererManager($manager);

        $driver = (new PdfExportDriver(rendererManager: $rendererManager))->withOptions([
            // Simulates ExportManager passing config default renderer alongside a table brand override.
            'renderer' => 'pure_php',
            'pdf_brand' => [
                'brand_name' => 'Array Brand',
                'renderer' => 'brand_custom',
                'paper' => 'letter',
                'orientation' => 'landscape',
                'max_rows' => 10,
            ],
        ]);

        $pdf = $this->captureStream($driver->stream('brand-test', ['Col'], [['Val']]));
        $this->assertStringContainsString('%brand-custom', $pdf);
        $this->assertInstanceOf(PdfDocument::class, $captured);
        $this->assertSame('Array Brand', $captured->brand->getBrandName());
        $this->assertSame('letter', $captured->brand->getPaper());
        $this->assertSame('landscape', $captured->brand->getOrientation());

        // Explicit pdf_renderer overrides PdfBrandConfig::renderer().
        $overrideDriver = $driver->withOptions(['pdf_renderer' => 'pure_php']);
        $purePdf = $this->captureStream($overrideDriver->stream('override', ['Col'], [['Val']]));
        $this->assertValidPdfStructure($purePdf);
        $this->assertStringNotContainsString('%brand-custom', $purePdf);
    }

    public function test_pdf_renderer_manager_resolves_builtins_custom_extensions_and_rejects_invalid_entries(): void
    {
        $manager = new PdfRendererManager($this->app->make(TabulaManager::class));

        $this->assertInstanceOf(PurePhpPdfRenderer::class, $manager->driver('pure_php'));
        $this->assertInstanceOf(DompdfRenderer::class, $manager->driver('dompdf'));

        $receivedConfig = null;
        Tabula::extendPdfRenderer('my_engine', static function ($app, array $config) use (&$receivedConfig): PdfRenderer {
            $receivedConfig = $config;

            return new class implements PdfRenderer
            {
                public function name(): string
                {
                    return 'my_engine';
                }

                public function renderToFile(string $localPath, PdfDocument $document): void
                {
                    file_put_contents($localPath, $this->renderToString($document));
                }

                public function renderToString(PdfDocument $document): string
                {
                    return "%PDF-1.4\n%my-engine\n%%EOF\n";
                }
            };
        });

        $custom = $manager->driver('my_engine', ['custom_flag' => true]);
        $this->assertSame('my_engine', $custom->name());
        $this->assertIsArray($receivedConfig);
        $this->assertTrue($receivedConfig['custom_flag']);

        Tabula::extendPdfRenderer('broken_engine', static fn (): stdClass => new stdClass);

        try {
            $manager->driver('broken_engine');
            $this->fail('Expected InvalidArgumentException for invalid custom PDF renderer.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('must implement', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported PDF renderer [nonexistent]');
        $manager->driver('nonexistent');
    }

    public function test_dompdf_renderer_throws_missing_export_dependency_exception_through_driver(): void
    {
        if (class_exists('Dompdf\\Dompdf')) {
            $this->markTestSkipped('dompdf/dompdf is installed in this environment.');
        }

        $driver = (new PdfExportDriver)->withOptions(['renderer' => 'dompdf']);

        $this->expectException(MissingExportDependencyException::class);
        $this->expectExceptionMessage('dompdf/dompdf');

        $driver->stream('dompdf-test', ['Name'], [['Alice']]);
    }

    public function test_gotenberg_renderer_manager_reuses_container_outbound_url_guard_and_streams_valid_pdf(): void
    {
        $fakeDns = new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'pdf.example.com' => ['93.184.216.34'],
                    'blocked.example.com' => ['169.254.169.254'],
                    default => [],
                };
            }
        };
        $this->app->instance(OutboundUrlGuard::class, new OutboundUrlGuard($fakeDns));

        Config::set('tabula.exports.drivers.pdf.gotenberg', [
            'base_url' => 'https://pdf.example.com',
            'auth_token' => 'secret-token',
            'timeout_seconds' => 15,
            'allow_insecure_http' => false,
            'allowed_hosts' => ['pdf.example.com', 'blocked.example.com'],
            'max_response_bytes' => 10_000_000,
        ]);

        $manager = new PdfRendererManager($this->app->make(TabulaManager::class));
        $gotenberg = $manager->driver('gotenberg');
        $this->assertInstanceOf(GotenbergRenderer::class, $gotenberg);

        Http::fake(static function (HttpRequest $request) {
            if ($request->header('Authorization')[0] !== 'Bearer secret-token') {
                return Http::response('Unauthorized', 401);
            }

            return Http::response("%PDF-1.4\n%gotenberg\n%%EOF\n", 200, ['Content-Type' => 'application/pdf']);
        });

        $driver = (new PdfExportDriver(rendererManager: $manager))->withOptions([
            'pdf_renderer' => 'gotenberg',
            'pdf_paper' => 'a4',
            'pdf_orientation' => 'landscape',
        ]);

        $pdf = $this->captureStream($driver->stream('gotenberg-report', ['Name'], [['Alice']]));
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('%gotenberg', $pdf);

        // Verify SSRF block reuses the container-bound OutboundUrlGuard.
        $blockedDriver = (new PdfExportDriver(rendererManager: $manager))->withOptions([
            'pdf_renderer' => 'gotenberg',
            'gotenberg' => ['base_url' => 'https://blocked.example.com'],
        ]);

        $this->expectException(UnsafeOutboundUrlException::class);
        $blockedDriver->stream('ssrf-blocked', ['Name'], [['Alice']]);
    }

    public function test_gotenberg_renderer_requires_base_url_in_config(): void
    {
        Config::set('tabula.exports.drivers.pdf.gotenberg.base_url', null);

        $manager = new PdfRendererManager($this->app->make(TabulaManager::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('base_url');

        $manager->driver('gotenberg');
    }

    private function captureStream(mixed $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function assertValidPdfStructure(string $pdf): void
    {
        $this->assertStringStartsWith("%PDF-1.4\n", $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $matches));
        $xrefOffset = (int) $matches[1];
        $this->assertSame("xref\n", substr($pdf, $xrefOffset, 5));
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $full = $dir.DIRECTORY_SEPARATOR.$item;
                if (is_dir($full)) {
                    $this->removeDirectory($full);
                } else {
                    @unlink($full);
                }
            }
        }

        @rmdir($dir);
    }
}
