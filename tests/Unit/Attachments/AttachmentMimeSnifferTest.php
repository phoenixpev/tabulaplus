<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Attachments;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tabula\Attachments\AttachmentMimeSniffer;
use Tabula\Tests\TestCase;
use ZipArchive;

final class AttachmentMimeSnifferTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_rejects_php_or_html_spoofed_as_pdf_with_magic_byte_inspection(): void
    {
        $sniffer = new AttachmentMimeSniffer;

        $tmpPhp = $this->writeTempFile("<?php echo 'pwn'; ?>");
        $spoofedPdf = new UploadedFile($tmpPhp, 'invoice.pdf', 'application/pdf', null, true);

        $result = $sniffer->tryInspect($spoofedPdf, ['application/pdf']);

        $this->assertFalse($result['valid']);
        $this->assertSame('attachment_mime_rejected', $result['code']);
        $this->assertArrayHasKey('file', $result['errors']);

        try {
            $sniffer->inspect($spoofedPdf, ['application/pdf']);
            $this->fail('Expected HttpResponseException for spoofed PDF.');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
            $body = json_decode((string) $e->getResponse()->getContent(), true);
            $this->assertSame('attachment_mime_rejected', $body['code']);
        }
    }

    public function test_accepts_valid_pdf_and_raster_images_and_forces_canonical_extensions(): void
    {
        $sniffer = new AttachmentMimeSniffer;

        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< >>\n%%EOF\n";
        $pdfPath = $this->writeTempFile($pdfBytes);
        $pdfFile = new UploadedFile($pdfPath, '../../weird\name.exe', 'application/octet-stream', null, true);

        $pdfResult = $sniffer->inspect($pdfFile, ['application/pdf']);
        $this->assertSame('application/pdf', $pdfResult['mime']);
        $this->assertSame('pdf', $pdfResult['extension']);
        $this->assertSame('name.exe', $pdfResult['sanitized_name']);
        $this->assertSame('weirdname.pdf', $sniffer->sanitizeFilename("weird\0\r\nname.pdf"));
        $this->assertFalse($pdfResult['is_active_content']);

        // Valid 1x1 PNG
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        $this->assertIsString($pngBytes);
        $pngPath = $this->writeTempFile($pngBytes);
        $pngFile = new UploadedFile($pngPath, 'photo.png', 'image/png', null, true);

        $pngResult = $sniffer->inspect($pngFile, ['image/*']);
        $this->assertSame('image/png', $pngResult['mime']);
        $this->assertSame('png', $pngResult['extension']);
        $this->assertSame(1, $pngResult['width']);
        $this->assertSame(1, $pngResult['height']);
    }

    public function test_ooxml_disambiguation_accepts_real_docx_and_rejects_plain_zip_disguised_as_docx(): void
    {
        $sniffer = new AttachmentMimeSniffer;

        // Real minimal OOXML .docx archive
        $docxPath = $this->tempPath('.docx');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($docxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Hello</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $docxUpload = new UploadedFile($docxPath, 'contract.docx', 'application/octet-stream', null, true);
        $docxResult = $sniffer->inspect($docxUpload, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $docxResult['mime']);
        $this->assertSame('docx', $docxResult['extension']);

        // Plain ZIP renamed to fake.docx
        $plainZipPath = $this->tempPath('.docx');
        $plainZip = new ZipArchive;
        $this->assertTrue($plainZip->open($plainZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $plainZip->addFromString('hello.txt', 'not a docx');
        $plainZip->close();

        $fakeDocxUpload = new UploadedFile($plainZipPath, 'fake.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $rejected = $sniffer->tryInspect($fakeDocxUpload, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
        $this->assertFalse($rejected['valid']);
        $this->assertSame('attachment_mime_rejected', $rejected['code']);
    }

    public function test_svg_excluded_from_image_wildcard_and_classified_as_active_content(): void
    {
        $sniffer = new AttachmentMimeSniffer;

        $svgContent = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><foreignObject></foreignObject><a href="javascript:alert(3)">x</a></svg>';
        $svgPath = $this->writeTempFile($svgContent);
        $svgFile = new UploadedFile($svgPath, 'diagram.svg', 'image/svg+xml', null, true);

        // Excluded by image/* wildcard
        $wildcardResult = $sniffer->tryInspect($svgFile, ['image/*']);
        $this->assertFalse($wildcardResult['valid']);
        $this->assertSame('attachment_mime_rejected', $wildcardResult['code']);

        // Explicitly allowed SVG is still classified as active content
        $explicitResult = $sniffer->inspect($svgFile, ['image/svg+xml']);
        $this->assertSame('image/svg+xml', $explicitResult['mime']);
        $this->assertTrue($explicitResult['is_active_content']);
        $this->assertTrue($explicitResult['has_svg_active_content']);
        $this->assertTrue($sniffer->containsActiveSvgContent($svgContent));
    }

    public function test_rejects_oversized_files_pixel_bombs_zip_bombs_and_traversal_paths(): void
    {
        $sniffer = new AttachmentMimeSniffer;

        // 1. File size exceeded
        $largePath = $this->writeTempFile("%PDF-1.4\n".str_repeat('A', 4096));
        $largeFile = new UploadedFile($largePath, 'big.pdf', 'application/pdf', null, true);
        $sizeResult = $sniffer->tryInspect($largeFile, ['application/pdf'], maxFileSizeKb: 2);
        $this->assertFalse($sizeResult['valid']);
        $this->assertSame('attachment_size_exceeded', $sizeResult['code']);

        // 2. Image pixel bomb (synthetic PNG header declaring 10000 x 10000 = 100M pixels without decoding)
        $pngHeader = "\x89PNG\r\n\x1a\n"
            .pack('N', 13).'IHDR'
            .pack('N', 10000).pack('N', 10000)
            ."\x08\x02\x00\x00\x00"
            .pack('N', 0);
        $bombPngPath = $this->writeTempFile($pngHeader);
        $bombPng = new UploadedFile($bombPngPath, 'bomb.png', 'image/png', null, true);
        $pixelResult = $sniffer->tryInspect($bombPng, ['image/png'], maxImagePixels: 25000000);
        $this->assertFalse($pixelResult['valid']);
        $this->assertSame('attachment_pixel_limit_exceeded', $pixelResult['code']);

        // 3. ZIP bomb (high compression ratio / uncompressed size cap)
        $bombZipPath = $this->tempPath('.zip');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($bombZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('bomb.txt', str_repeat('0', 300_000));
        $zip->close();

        $bombZip = new UploadedFile($bombZipPath, 'bomb.zip', 'application/zip', null, true);
        $zipResult = $sniffer->tryInspect($bombZip, ['application/zip'], maxZipUncompressedBytes: 100_000);
        $this->assertFalse($zipResult['valid']);
        $this->assertSame('attachment_invalid_archive', $zipResult['code']);

        // 4. ZIP path traversal entry
        $traversalZipPath = $this->tempPath('.zip');
        $tZip = new ZipArchive;
        $this->assertTrue($tZip->open($traversalZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $tZip->addFromString('../../etc/cron.d/pwn', 'boom');
        $tZip->close();

        $traversalZip = new UploadedFile($traversalZipPath, 'trav.zip', 'application/zip', null, true);
        $travResult = $sniffer->tryInspect($traversalZip, ['application/zip']);
        $this->assertFalse($travResult['valid']);
        $this->assertSame('attachment_invalid_archive', $travResult['code']);

        // 5. Filename sanitization & path traversal validation
        $this->assertSame('passwd', $sniffer->sanitizeFilename("../../etc/\0passwd\r\n"));
        $longName = str_repeat('a', 200).'.pdf';
        $sanitizedLong = $sniffer->sanitizeFilename($longName);
        $this->assertSame(180, mb_strlen($sanitizedLong, 'UTF-8'));
        $this->assertStringEndsWith('.pdf', $sanitizedLong);

        $this->expectException(InvalidArgumentException::class);
        $sniffer->assertSafeRelativePath('tabula/attachments/../../secret');
    }

    public function test_hard_max_file_size_kb_caps_higher_column_or_config_limits(): void
    {
        $sniffer = new AttachmentMimeSniffer;
        $originalHardMax = config('tabula.attachments.hard_max_file_size_kb');

        try {
            config()->set('tabula.attachments.hard_max_file_size_kb', 2);

            $overHardCapPath = $this->writeTempFile("%PDF-1.4\n".str_repeat('B', 4096));
            $overHardCapFile = new UploadedFile($overHardCapPath, 'over-hard-cap.pdf', 'application/pdf', null, true);

            $rejected = $sniffer->tryInspect($overHardCapFile, ['application/pdf'], maxFileSizeKb: 10240);
            $this->assertFalse($rejected['valid']);
            $this->assertSame('attachment_size_exceeded', $rejected['code']);
            $this->assertStringContainsString('2', $rejected['message']);

            $underHardCapPath = $this->writeTempFile("%PDF-1.4\n".str_repeat('C', 512));
            $underHardCapFile = new UploadedFile($underHardCapPath, 'under-hard-cap.pdf', 'application/pdf', null, true);

            $accepted = $sniffer->tryInspect($underHardCapFile, ['application/pdf'], maxFileSizeKb: 10240);
            $this->assertTrue($accepted['valid']);
        } finally {
            config()->set('tabula.attachments.hard_max_file_size_kb', $originalHardMax);
        }
    }

    private function writeTempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tabula_att_');
        $this->assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function tempPath(string $suffix): string
    {
        $base = tempnam(sys_get_temp_dir(), 'tabula_att_');
        $this->assertIsString($base);
        $this->tempFiles[] = $base;
        $path = $base.$suffix;
        $this->tempFiles[] = $path;

        return $path;
    }
}
