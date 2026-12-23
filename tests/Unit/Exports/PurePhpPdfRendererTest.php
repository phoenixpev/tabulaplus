<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Exports;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Contracts\DnsResolver;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Exports\Pdf\PdfDocument;
use Tabula\Exports\Pdf\PdfHtmlTemplateBuilder;
use Tabula\Exports\Pdf\PdfLogoValidator;
use Tabula\Exports\Pdf\Renderers\DompdfRenderer;
use Tabula\Exports\Pdf\Renderers\GotenbergRenderer;
use Tabula\Exports\Pdf\Renderers\PurePhpPdfRenderer;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Tests\TestCase;

final class PurePhpPdfRendererTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tabula_pdf_test_'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_renders_valid_pdf_14_with_exact_xref_offsets_branding_filters_summaries_and_watermark(): void
    {
        $brand = PdfBrandConfig::make()
            ->brandName('Acme Corp')
            ->brandColor('#0f172a')
            ->accentColor('#2563eb')
            ->footerText('Confidential Financial Report')
            ->paper('a4')
            ->orientation('portrait');

        $document = new PdfDocument(
            title: 'Q4 Invoice Report',
            headers: ['Invoice #', 'Customer', 'Total'],
            rows: [
                ['INV-001', 'Northwind Traders', '$1,250.00'],
                ['INV-002', 'Contoso Ltd.', '$840.50'],
            ],
            brand: $brand,
            activeFilters: [
                ['label' => 'Status', 'value' => 'Paid'],
                ['label' => 'Region', 'value' => 'EMEA'],
            ],
            summaries: [
                ['label' => 'Count', 'value' => '2'],
                ['label' => 'Total', 'value' => '$2,090.50'],
            ],
            watermark: 'DRAFT',
            generatedAt: '2026-12-23 19:00 UTC',
            subtitle: 'Audited summary export',
        );

        $pdf = (new PurePhpPdfRenderer)->renderToString($document);

        $this->assertValidPdfStructure($pdf);
        $this->assertStringContainsString('ACME CORP', $pdf);
        $this->assertStringContainsString('Q4 Invoice Report', $pdf);
        $this->assertStringContainsString('Audited summary export', $pdf);
        $this->assertStringContainsString('Generated 2026-12-23 19:00 UTC', $pdf);
        $this->assertStringContainsString('Status: Paid', $pdf);
        $this->assertStringContainsString('Region: EMEA', $pdf);
        $this->assertStringContainsString('INV-001', $pdf);
        $this->assertStringContainsString('Northwind Traders', $pdf);
        $this->assertStringContainsString('Count: 2', $pdf);
        $this->assertStringContainsString('Total: $2,090.50', $pdf);
        $this->assertStringContainsString('DRAFT', $pdf);
        $this->assertStringContainsString('Confidential Financial Report', $pdf);
        $this->assertStringContainsString('Page 1 of 1', $pdf);
        $this->assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $pdf);
    }

    public function test_multi_page_report_repeats_table_headers_and_numbers_all_pages(): void
    {
        $rows = [];
        for ($i = 1; $i <= 85; $i++) {
            $rows[] = ["ORD-{$i}", "Customer {$i}", '$'.number_format($i * 10, 2)];
        }

        $document = new PdfDocument(
            title: 'Orders Ledger',
            headers: ['Order Code', 'Buyer Name', 'Gross Amount'],
            rows: $rows,
            brand: PdfBrandConfig::make()->repeatHeaders(true)->pageNumbers(true),
        );

        $pdf = (new PurePhpPdfRenderer)->renderToString($document);

        $this->assertValidPdfStructure($pdf);
        preg_match('/\/Count (\d+)/', $pdf, $matches);
        $pageCount = (int) ($matches[1] ?? 0);
        $this->assertGreaterThanOrEqual(2, $pageCount);

        for ($page = 1; $page <= $pageCount; $page++) {
            $this->assertStringContainsString("Page {$page} of {$pageCount}", $pdf);
        }

        $this->assertSame($pageCount, substr_count($pdf, '(Order Code) Tj'));
        $this->assertSame($pageCount, substr_count($pdf, '(Buyer Name) Tj'));
    }

    public function test_paper_sizes_and_auto_landscape_orientation_set_expected_media_boxes(): void
    {
        $renderer = new PurePhpPdfRenderer;

        $letterPortrait = $renderer->renderToString(new PdfDocument(
            title: 'Letter Portrait',
            headers: ['A', 'B', 'C'],
            rows: [['1', '2', '3']],
            brand: PdfBrandConfig::make()->paper('letter')->orientation('portrait'),
        ));
        $this->assertStringContainsString('/MediaBox [0 0 612.00 792.00]', $letterPortrait);
        $this->assertValidPdfStructure($letterPortrait);

        $legalLandscape = $renderer->renderToString(new PdfDocument(
            title: 'Legal Landscape',
            headers: ['A', 'B', 'C'],
            rows: [['1', '2', '3']],
            brand: PdfBrandConfig::make()->paper('legal')->orientation('landscape'),
        ));
        $this->assertStringContainsString('/MediaBox [0 0 1008.00 612.00]', $legalLandscape);
        $this->assertValidPdfStructure($legalLandscape);

        $autoWide = $renderer->renderToString(new PdfDocument(
            title: 'Wide Auto Table',
            headers: ['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8'],
            rows: [['1', '2', '3', '4', '5', '6', '7', '8']],
            brand: PdfBrandConfig::make()->paper('a4')->orientation('auto'),
        ));
        $this->assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $autoWide);
        $this->assertValidPdfStructure($autoWide);
    }

    public function test_zero_row_report_renders_empty_state_message(): void
    {
        $pdf = (new PurePhpPdfRenderer)->renderToString(new PdfDocument(
            title: 'Empty Export',
            headers: ['ID', 'Name'],
            rows: [],
            brand: PdfBrandConfig::make(),
            emptyMessage: 'No records match the current filters.',
        ));

        $this->assertValidPdfStructure($pdf);
        $this->assertStringContainsString('No records match the current filters.', $pdf);
        $this->assertStringContainsString('Page 1 of 1', $pdf);
    }

    public function test_transliterates_unicode_and_escapes_pdf_literal_special_characters_safely(): void
    {
        $pdf = (new PurePhpPdfRenderer)->renderToString(new PdfDocument(
            title: 'Special (Chars) \\ Test',
            headers: ['Field', 'Value'],
            rows: [
                ['Parens', 'Hello (world) \\ path'],
                ['Symbols', "Price: \u{20AC}100 \u{2014} \u{201C}quoted\u{201D} \u{2026}"],
                ['Unicode', "Rocket \u{1F680} and CJK \u{65E5}\u{672C}\u{8A9E}"],
            ],
            brand: PdfBrandConfig::make(),
        ));

        $this->assertValidPdfStructure($pdf);
        $this->assertStringContainsString('Special \\(Chars\\) \\\\ Test', $pdf);
        $this->assertStringContainsString('Hello \\(world\\) \\\\ path', $pdf);
        $this->assertStringNotContainsString("\u{1F680}", $pdf);
    }

    public function test_embeds_validated_png_and_jpeg_logos_and_writes_to_nested_file_path(): void
    {
        $pngPath = $this->createSamplePng($this->tempDir.DIRECTORY_SEPARATOR.'logo.png');
        $jpegPath = $this->createSampleJpeg($this->tempDir.DIRECTORY_SEPARATOR.'logo.jpg');
        $renderer = new PurePhpPdfRenderer;

        $pngPdf = $renderer->renderToString(new PdfDocument(
            title: 'PNG Logo Report',
            headers: ['Col A'],
            rows: [['Val A']],
            brand: PdfBrandConfig::make()
                ->logoPath($pngPath)
                ->allowedLogoDirectories([$this->tempDir]),
        ));
        $this->assertValidPdfStructure($pngPdf);
        $this->assertStringContainsString('/Subtype /Image', $pngPdf);
        $this->assertStringContainsString('/Filter /FlateDecode', $pngPdf);
        $this->assertStringContainsString('/Im1 Do', $pngPdf);

        $jpegPdf = $renderer->renderToString(new PdfDocument(
            title: 'JPEG Logo Report',
            headers: ['Col A'],
            rows: [['Val A']],
            brand: PdfBrandConfig::make()
                ->logoPath($jpegPath)
                ->allowedLogoDirectories([$this->tempDir]),
        ));
        $this->assertValidPdfStructure($jpegPdf);
        $this->assertStringContainsString('/Subtype /Image', $jpegPdf);
        $this->assertStringContainsString('/Filter /DCTDecode', $jpegPdf);

        $outputPath = $this->tempDir.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'report.pdf';
        $renderer->renderToFile($outputPath, new PdfDocument(
            title: 'Saved PDF',
            headers: ['ID'],
            rows: [['1']],
            brand: PdfBrandConfig::make(),
        ));
        $this->assertFileExists($outputPath);
        $this->assertValidPdfStructure((string) file_get_contents($outputPath));
    }

    public function test_logo_validator_accepts_valid_images_and_rejects_svg_urls_traversal_and_oversized_files(): void
    {
        $pngPath = $this->createSamplePng($this->tempDir.DIRECTORY_SEPARATOR.'ok.png');
        $validated = PdfLogoValidator::validate($pngPath, [$this->tempDir]);
        $this->assertNotNull($validated);
        $this->assertSame('image/png', $validated['mime']);
        $this->assertStringStartsWith('data:image/png;base64,', $validated['data_uri']);

        $dataUriValidated = PdfLogoValidator::validate($validated['data_uri']);
        $this->assertNotNull($dataUriValidated);
        $this->assertSame('image/png', $dataUriValidated['mime']);

        $svgPath = $this->tempDir.DIRECTORY_SEPARATOR.'evil.svg';
        file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $disguisedPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake.png';
        file_put_contents($disguisedPath, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $outsideDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tabula_pdf_outside_'.bin2hex(random_bytes(4));
        mkdir($outsideDir, 0775, true);
        $outsidePng = $this->createSamplePng($outsideDir.DIRECTORY_SEPARATOR.'outside.png');

        $rejectedCases = [
            'svg file' => [$svgPath, [$this->tempDir], 524_288],
            'disguised svg' => [$disguisedPath, [$this->tempDir], 524_288],
            'svg data uri' => ['data:image/svg+xml;base64,'.base64_encode('<svg/>'), null, 524_288],
            'remote https' => ['https://evil.example.com/logo.png', [$this->tempDir], 524_288],
            'remote http' => ['http://169.254.169.254/latest/meta-data', [$this->tempDir], 524_288],
            'file wrapper' => ['file:///etc/passwd', [$this->tempDir], 524_288],
            'phar wrapper' => ['phar://archive.phar/logo.png', [$this->tempDir], 524_288],
            'path traversal' => [$this->tempDir.'/sub/../ok.png', [$this->tempDir], 524_288],
            'outside allowed dir' => [$outsidePng, [$this->tempDir], 524_288],
            'exceeds max bytes' => [$pngPath, [$this->tempDir], 10],
        ];

        try {
            foreach ($rejectedCases as $label => [$source, $dirs, $maxBytes]) {
                try {
                    PdfLogoValidator::validate($source, $dirs, $maxBytes);
                    $this->fail("Expected PdfLogoValidator to reject case [{$label}].");
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }

            // Decompression bomb header (5000x5000 PNG exceeds 4096 side limit).
            $bombBytes = $this->buildPngHeaderBytes(5000, 5000);
            $bombPath = $this->tempDir.DIRECTORY_SEPARATOR.'bomb.png';
            file_put_contents($bombPath, $bombBytes);
            $this->expectException(InvalidArgumentException::class);
            PdfLogoValidator::validate($bombPath, [$this->tempDir]);
        } finally {
            $this->removeDirectory($outsideDir);
        }
    }

    public function test_html_template_builder_escapes_xss_and_sets_strict_csp(): void
    {
        $html = (new PdfHtmlTemplateBuilder)->build(new PdfDocument(
            title: '<script>alert("xss")</script>',
            headers: ['<b>Col</b>'],
            rows: [['<img src=x onerror=alert(1)>']],
            brand: PdfBrandConfig::make()->brandColor('#1e293b')->accentColor('#3b82f6'),
            activeFilters: [['label' => 'Owner', 'value' => '"><script>evil()</script>']],
            watermark: '<em>SECRET</em>',
        ));

        $this->assertStringContainsString("default-src 'none'; style-src 'unsafe-inline'; img-src data:;", $html);
        $this->assertStringContainsString('thead { display: table-header-group; }', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x onerror=', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function test_pdf_brand_config_rejects_invalid_hex_color_paper_and_orientation(): void
    {
        $this->assertThrows(fn () => PdfBrandConfig::make()->brandColor('red'), InvalidArgumentException::class);
        $this->assertThrows(fn () => PdfBrandConfig::make()->accentColor('#123'), InvalidArgumentException::class);
        $this->assertThrows(fn () => PdfBrandConfig::make()->paper('tabloid'), InvalidArgumentException::class);
        $this->assertThrows(fn () => PdfBrandConfig::make()->orientation('diagonal'), InvalidArgumentException::class);
    }

    public function test_dompdf_renderer_throws_missing_export_dependency_exception_when_absent(): void
    {
        if (class_exists('Dompdf\\Dompdf')) {
            $this->markTestSkipped('dompdf/dompdf is installed in this environment.');
        }

        $renderer = new DompdfRenderer;
        $this->expectException(MissingExportDependencyException::class);
        $this->expectExceptionMessage('dompdf/dompdf');

        $renderer->renderToString(new PdfDocument(
            title: 'Test',
            headers: ['A'],
            rows: [['1']],
            brand: PdfBrandConfig::make(),
        ));
    }

    public function test_gotenberg_renderer_enforces_outbound_url_guard_validates_pdf_magic_retries_and_redacts_token(): void
    {
        $fakeDns = new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'pdf.example.com' => ['93.184.216.34'],
                    'internal.example.com' => ['127.0.0.1'],
                    default => [],
                };
            }
        };
        $guard = new OutboundUrlGuard($fakeDns);

        $doc = new PdfDocument(
            title: 'Gotenberg Export',
            headers: ['Name'],
            rows: [['Alice']],
            brand: PdfBrandConfig::make()->paper('letter')->orientation('landscape'),
        );

        // Blocks insecure HTTP by default.
        $httpRenderer = new GotenbergRenderer(
            baseUrl: 'http://pdf.example.com',
            urlGuard: $guard,
        );
        $this->assertThrows(fn () => $httpRenderer->renderToString($doc), UnsafeOutboundUrlException::class);

        // Blocks loopback/private IP resolution.
        $ssrfRenderer = new GotenbergRenderer(
            baseUrl: 'https://internal.example.com',
            urlGuard: $guard,
        );
        $this->assertThrows(fn () => $ssrfRenderer->renderToString($doc), UnsafeOutboundUrlException::class);

        // Redacts authToken in debug output.
        $secretToken = 'super-secret-gotenberg-token';
        $validRenderer = new GotenbergRenderer(
            baseUrl: 'https://pdf.example.com',
            authToken: $secretToken,
            maxRetries: 1,
            retrySleepMs: 0,
            urlGuard: $guard,
        );
        $debug = $validRenderer->__debugInfo();
        $this->assertSame('[REDACTED]', $debug['authToken']);
        $this->assertStringNotContainsString($secretToken, json_encode($debug, JSON_THROW_ON_ERROR));

        // Retries transient 503 once and accepts valid %PDF- bytes.
        $attempts = 0;
        $returnInvalidBody = false;
        Http::fake(static function (HttpRequest $request) use (&$attempts, &$returnInvalidBody, $secretToken) {
            if ($returnInvalidBody) {
                return Http::response('<html>Not a PDF</html>', 200, ['Content-Type' => 'text/html']);
            }

            $attempts++;
            if ($attempts === 1) {
                return Http::response('Busy', 503);
            }

            if ($request->header('Authorization')[0] !== "Bearer {$secretToken}") {
                return Http::response('Unauthorized', 401);
            }

            return Http::response("%PDF-1.4\n%fake\n%%EOF\n", 200, ['Content-Type' => 'application/pdf']);
        });

        $result = $validRenderer->renderToString($doc);
        $this->assertStringStartsWith('%PDF-', $result);
        $this->assertSame(2, $attempts);

        // Rejects non-PDF response body.
        $returnInvalidBody = true;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a valid PDF');
        $validRenderer->renderToString($doc);
    }

    private function assertValidPdfStructure(string $pdf): void
    {
        $this->assertStringStartsWith("%PDF-1.4\n", $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);

        $matches = [];
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $matches), 'Missing startxref trailer.');
        $xrefOffset = (int) $matches[1];
        $this->assertSame("xref\n", substr($pdf, $xrefOffset, 5), 'startxref does not point to xref keyword.');

        $xrefSection = substr($pdf, $xrefOffset);
        $lines = explode("\n", $xrefSection);
        $this->assertSame('xref', $lines[0]);
        [$firstObj, $count] = array_map('intval', explode(' ', $lines[1]));
        $this->assertSame(0, $firstObj);
        $this->assertGreaterThan(5, $count);

        $this->assertSame('0000000000 65535 f ', $lines[2]);
        $this->assertSame(20, strlen($lines[2]."\n"));

        for ($objId = 1; $objId < $count; $objId++) {
            $entry = $lines[2 + $objId] ?? '';
            $this->assertSame(19, strlen($entry), "Invalid xref entry length for object {$objId}.");
            $this->assertSame(1, preg_match('/^(\d{10}) 00000 n $/', $entry, $entryMatches), "Invalid xref entry format for object {$objId}.");
            $offset = (int) $entryMatches[1];
            $expectedHeader = "{$objId} 0 obj\n";
            $this->assertSame(
                $expectedHeader,
                substr($pdf, $offset, strlen($expectedHeader)),
                "xref byte offset mismatch for object {$objId}.",
            );
        }
    }

    private function createSamplePng(string $path): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(24, 12);
            $color = imagecolorallocate($img, 37, 99, 235);
            imagefill($img, 0, 0, $color);
            imagepng($img, $path);
            unset($img);

            return $path;
        }

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true,
        );
        file_put_contents($path, $png);

        return $path;
    }

    private function createSampleJpeg(string $path): string
    {
        $img = imagecreatetruecolor(20, 10);
        $color = imagecolorallocate($img, 15, 23, 42);
        imagefill($img, 0, 0, $color);
        imagejpeg($img, $path, 85);
        unset($img);

        return $path;
    }

    private function buildPngHeaderBytes(int $width, int $height): string
    {
        $signature = "\x89PNG\r\n\x1a\n";
        $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $ihdrChunk = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
        $iendChunk = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

        return $signature.$ihdrChunk.$iendChunk;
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
