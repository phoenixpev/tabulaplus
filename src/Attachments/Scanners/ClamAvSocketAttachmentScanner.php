<?php

declare(strict_types=1);

namespace Tabula\Attachments\Scanners;

use Closure;
use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentScanResult;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * ClamAV clamd INSTREAM socket scanner failing closed on virus detection, daemon error, or timeout.
 */
final class ClamAvSocketAttachmentScanner implements AttachmentScanner
{
    public function __construct(
        private readonly ?string $socket = null,
        private readonly ?string $host = null,
        private readonly ?int $port = null,
        private readonly ?int $timeoutMs = null,
        private readonly ?int $chunkBytes = null,
        private readonly ?Closure $socketOpener = null,
    ) {}

    public function scan(UploadedFile $file, array $context = []): AttachmentScanResult
    {
        $realPath = $file->getRealPath() ?: $file->getPathname();

        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath) || ! is_readable($realPath)) {
            return AttachmentScanResult::failed('Uploaded file is not readable for ClamAV scan.', engine: 'clamav');
        }

        $timeoutMs = $this->timeoutMs ?? ContainerConfig::int('tabula.attachments.scan.timeout_ms', 5000, 100);
        $chunkBytes = max(1024, min(65536, $this->chunkBytes ?? ContainerConfig::int('tabula.attachments.scan.clamav.chunk_bytes', 8192, 1024)));
        $target = $this->resolveTarget();

        $errno = 0;
        $errstr = '';

        try {
            $stream = $this->socketOpener !== null
                ? ($this->socketOpener)($target, $timeoutMs)
                : @stream_socket_client($target, $errno, $errstr, max(0.1, $timeoutMs / 1000));
        } catch (Throwable $e) {
            return AttachmentScanResult::failed('ClamAV connection failed: '.$e->getMessage(), engine: 'clamav');
        }

        if (! is_resource($stream)) {
            return AttachmentScanResult::failed(
                trim("ClamAV connection failed ({$errno}): {$errstr}"),
                engine: 'clamav',
            );
        }

        $fileHandle = @fopen($realPath, 'rb');

        if (! is_resource($fileHandle)) {
            fclose($stream);

            return AttachmentScanResult::failed('Unable to open uploaded file stream for ClamAV.', engine: 'clamav');
        }

        try {
            $sec = intdiv($timeoutMs, 1000);
            $usec = ($timeoutMs % 1000) * 1000;
            @stream_set_timeout($stream, $sec, $usec);

            if (! $this->writeAll($stream, "zINSTREAM\0")) {
                return AttachmentScanResult::failed('Failed to write ClamAV INSTREAM header.', engine: 'clamav');
            }

            while (! feof($fileHandle)) {
                $chunk = fread($fileHandle, $chunkBytes);

                if ($chunk === false) {
                    return AttachmentScanResult::failed('Failed reading file chunk during ClamAV scan.', engine: 'clamav');
                }

                if ($chunk === '') {
                    continue;
                }

                $packet = pack('N', strlen($chunk)).$chunk;

                if (! $this->writeAll($stream, $packet)) {
                    return AttachmentScanResult::failed('Failed streaming file chunk to ClamAV.', engine: 'clamav');
                }
            }

            if (! $this->writeAll($stream, "\0\0\0\0")) {
                return AttachmentScanResult::failed('Failed sending ClamAV INSTREAM terminator.', engine: 'clamav');
            }

            $response = '';
            $maxRead = 16384;

            while (! feof($stream) && strlen($response) < $maxRead) {
                $part = fread($stream, 1024);

                if ($part === false) {
                    break;
                }

                if ($part === '') {
                    $meta = stream_get_meta_data($stream);

                    if ($meta['timed_out'] ?? false) {
                        return AttachmentScanResult::failed('ClamAV scan timed out.', engine: 'clamav');
                    }

                    break;
                }

                $response .= $part;

                if (str_contains($response, "\0") || str_contains($response, "\n")) {
                    break;
                }
            }

            $meta = stream_get_meta_data($stream);

            if ($meta['timed_out'] ?? false) {
                return AttachmentScanResult::failed('ClamAV scan timed out.', engine: 'clamav');
            }

            return $this->parseResponse($response);
        } finally {
            fclose($fileHandle);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function parseResponse(string $rawResponse): AttachmentScanResult
    {
        $clean = trim(str_replace("\0", '', $rawResponse));

        if ($clean === '') {
            return AttachmentScanResult::failed('Empty response from ClamAV daemon.', engine: 'clamav');
        }

        if (preg_match('/^stream:\s*OK$/i', $clean) === 1 || strtoupper($clean) === 'OK') {
            return AttachmentScanResult::clean(engine: 'clamav');
        }

        if (preg_match('/^stream:\s*(.+?)\s+FOUND$/i', $clean, $matches) === 1) {
            $signature = trim($matches[1]);

            return AttachmentScanResult::quarantined(
                reason: "Malware detected ({$signature}).",
                engine: 'clamav',
                meta: ['signature' => $signature],
            );
        }

        return AttachmentScanResult::failed("ClamAV scan error: {$clean}", engine: 'clamav');
    }

    private function resolveTarget(): string
    {
        $socket = $this->socket ?? ContainerConfig::nullableString('tabula.attachments.scan.clamav.socket');

        if (is_string($socket) && trim($socket) !== '') {
            $trimmed = trim($socket);

            if (str_contains($trimmed, '://')) {
                return $trimmed;
            }

            return 'unix://'.$trimmed;
        }

        $host = $this->host ?? ContainerConfig::string('tabula.attachments.scan.clamav.host', '127.0.0.1');
        $port = $this->port ?? ContainerConfig::int('tabula.attachments.scan.clamav.port', 3310, 1);

        return "tcp://{$host}:{$port}";
    }

    /**
     * @param  resource  $stream
     */
    private function writeAll(mixed $stream, string $data): bool
    {
        $total = strlen($data);
        $written = 0;

        while ($written < $total) {
            $bytes = @fwrite($stream, substr($data, $written));

            if ($bytes === false || $bytes === 0) {
                return false;
            }

            $written += $bytes;
        }

        return true;
    }
}
