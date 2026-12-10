<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Attachments;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Attachments\AttachmentScannerManager;
use Tabula\Attachments\AttachmentScanResult;
use Tabula\Attachments\Scanners\ArrayFakeAttachmentScanner;
use Tabula\Attachments\Scanners\ClamAvSocketAttachmentScanner;
use Tabula\Attachments\Scanners\ClosureAttachmentScanner;
use Tabula\Attachments\Scanners\NullAttachmentScanner;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class AttachmentScannerTest extends TestCase
{
    public function test_null_closure_and_fake_scanners(): void
    {
        $file = UploadedFile::fake()->createWithContent('doc.pdf', '%PDF-1.4 test');

        $nullScanner = new NullAttachmentScanner;
        $this->assertTrue($nullScanner->scan($file)->isClean());

        // Closure scanner variants + fail-closed exception handling
        $cleanClosure = new ClosureAttachmentScanner(static fn (): bool => true);
        $this->assertTrue($cleanClosure->scan($file)->isClean());

        $pendingClosure = new ClosureAttachmentScanner(static fn (): AttachmentScanStatus => AttachmentScanStatus::Pending);
        $this->assertTrue($pendingClosure->scan($file)->isPending());

        $quarantineClosure = new ClosureAttachmentScanner(static fn (): bool => false);
        $this->assertTrue($quarantineClosure->scan($file)->isQuarantined());

        $throwingClosure = new ClosureAttachmentScanner(static function (): AttachmentScanResult {
            throw new RuntimeException('Scanner offline');
        });
        $failedResult = $throwingClosure->scan($file);
        $this->assertTrue($failedResult->isFailed());
        $this->assertSame('Scanner offline', $failedResult->reason);

        // ArrayFakeAttachmentScanner + Tabula::fakeAttachmentScanner()
        $fake = Tabula::fakeAttachmentScanner();
        $this->assertInstanceOf(ArrayFakeAttachmentScanner::class, $fake);

        $fake->quarantineFilename('eicar*', 'EICAR test virus')
            ->quarantineMime('application/x-bad', 'Bad MIME')
            ->pendingFilename('pending-*', 'Queued')
            ->failFilename('error-*', 'Daemon crashed');

        $this->assertTrue($fake->scan(UploadedFile::fake()->createWithContent('eicar.pdf', 'x'))->isQuarantined());
        $this->assertTrue($fake->scan(UploadedFile::fake()->createWithContent('pending-1.pdf', 'x'))->isPending());
        $this->assertTrue($fake->scan(UploadedFile::fake()->createWithContent('error-1.pdf', 'x'))->isFailed());
        $this->assertTrue($fake->scan($file, ['mime_type' => 'application/x-bad'])->isQuarantined());
        $this->assertTrue($fake->scan($file, ['mime_type' => 'application/pdf'])->isClean());
        $this->assertCount(5, $fake->scanned());
    }

    public function test_clamav_scanner_instream_protocol_response_parsing_and_fail_closed(): void
    {
        $clamav = new ClamAvSocketAttachmentScanner;

        $this->assertTrue($clamav->parseResponse("stream: OK\0")->isClean());

        $found = $clamav->parseResponse("stream: Eicar-Test-Signature FOUND\0");
        $this->assertTrue($found->isQuarantined());
        $this->assertSame('Eicar-Test-Signature', $found->meta['signature']);

        $this->assertTrue($clamav->parseResponse("stream: Size limit exceeded ERROR\0")->isFailed());
        $this->assertTrue($clamav->parseResponse('')->isFailed());

        // Offline stream_socket_pair INSTREAM protocol verification
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$clientSocket, $serverSocket] = $pair;

        $file = UploadedFile::fake()->createWithContent('payload.txt', 'hello-clamav');

        // Pre-write server response before client reads so single-process stream_socket_pair completes without blocking
        fwrite($serverSocket, "stream: OK\0");

        $pairedScanner = new ClamAvSocketAttachmentScanner(
            socket: 'unix:///unused',
            timeoutMs: 1000,
            chunkBytes: 1024,
            socketOpener: static fn () => $clientSocket,
        );

        $scanResult = $pairedScanner->scan($file);
        $this->assertTrue($scanResult->isClean());

        $received = stream_get_contents($serverSocket);
        fclose($serverSocket);

        $expectedFrame = "zINSTREAM\0".pack('N', strlen('hello-clamav')).'hello-clamav'."\0\0\0\0";
        $this->assertSame($expectedFrame, $received);

        // Connection failure fails closed
        $brokenScanner = new ClamAvSocketAttachmentScanner(
            socket: 'unix:///nonexistent/tabula-clamd-missing.sock',
            timeoutMs: 200,
        );
        $this->assertTrue($brokenScanner->scan($file)->isFailed());
    }

    public function test_custom_scanner_extension_and_invalid_type_rejection(): void
    {
        $custom = new NullAttachmentScanner;
        Tabula::extendAttachmentScanner('custom_av', static fn (): AttachmentScanner => $custom);

        $manager = $this->app->make(AttachmentScannerManager::class);
        $this->assertSame($custom, $manager->driver('custom_av'));

        Tabula::extendAttachmentScanner('broken_av', static fn (): string => 'bad');
        $this->expectException(InvalidArgumentException::class);
        $manager->driver('broken_av');
    }
}
