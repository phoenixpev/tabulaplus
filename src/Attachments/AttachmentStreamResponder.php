<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Enums\AttachmentPreviewKind;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Hardened HTTP attachment streaming responder enforcing scan-status 423 gates, active-content XSS isolation, CSP, nosniff, and Range 206 support.
 */
final class AttachmentStreamResponder
{
    public function __construct(
        private readonly AttachmentMimeSniffer $sniffer = new AttachmentMimeSniffer,
    ) {}

    /**
     * @param  'preview'|'thumbnail'|'download'  $mode
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     */
    public function respond(
        Request $request,
        AttachmentRecord $record,
        AttachmentProvider $provider,
        Column $column,
        AttachmentCell $cell,
        string $mode,
        ?AttachmentConfig $tableConfig = null,
    ): Response {
        $strictScan = $cell->shouldBlockUnscanned($tableConfig);

        if ($record->scanStatus === AttachmentScanStatus::Quarantined) {
            return response()->json([
                'message' => trans('tabula::tabula.attachments.errors.quarantined'),
                'code' => 'attachment_quarantined',
            ], 423);
        }

        if ($record->scanStatus === AttachmentScanStatus::Pending && $strictScan) {
            return response()->json([
                'message' => trans('tabula::tabula.attachments.errors.scan_pending'),
                'code' => 'attachment_scan_pending',
            ], 423);
        }

        if ($record->scanStatus === AttachmentScanStatus::Failed && $strictScan) {
            return response()->json([
                'message' => trans('tabula::tabula.attachments.errors.scan_failed'),
                'code' => 'attachment_scan_failed',
            ], 423);
        }

        $isThumbnail = $mode === 'thumbnail';
        $isActiveContent = $this->sniffer->isActiveContentMime($record->mimeType);

        if ($isThumbnail && ! AttachmentPreviewKind::isSafeInlineImageMime($record->mimeType)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        // Non-clean files in non-strict mode never inline preview, forcing safe attachment download.
        $forceAttachment = $mode === 'download'
            || $isActiveContent
            || $record->scanStatus !== AttachmentScanStatus::Clean
            || (! $isThumbnail && ! AttachmentPreviewKind::fromMime($record->mimeType)->supportsInlinePreview());

        $disposition = $forceAttachment ? 'attachment' : 'inline';

        if (
            $cell->getUrlStrategy() === 'temporary_url'
            && ! $isActiveContent
            && ! $isThumbnail
            && ! $request->headers->has('Range')
            && $record->scanStatus === AttachmentScanStatus::Clean
        ) {
            $redirect = $this->tryTemporaryRedirect($record, $cell, $disposition, $tableConfig);

            if ($redirect !== null) {
                return $redirect;
            }
        }

        $usePreGeneratedThumb = $isThumbnail && $record->thumbnailPath !== null && $record->thumbnailPath !== '';
        $stream = $provider->readStream($record, $column, $cell, $usePreGeneratedThumb);

        if (! is_resource($stream) && $usePreGeneratedThumb) {
            $usePreGeneratedThumb = false;
            $stream = $provider->readStream($record, $column, $cell, false);
        }

        if (! is_resource($stream)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $contentMime = $this->resolveResponseContentType($record, $mode, $usePreGeneratedThumb, $isActiveContent);
        $contentDisposition = $this->buildContentDisposition($disposition, $record->name);
        $csp = $this->buildCspHeader($record->mimeType, $disposition, $isActiveContent);
        $cacheControl = $isThumbnail
            ? 'private, max-age='.ContainerConfig::int('tabula.attachments.thumbnails.cache_ttl_seconds', 300, 1)
            : 'private, no-store, max-age=0';

        $totalSize = $this->resolveStreamSize($stream, $usePreGeneratedThumb ? null : $record->sizeBytes);
        $rangeHeader = $request->headers->get('Range');

        $headers = [
            'Content-Type' => $contentMime,
            'Content-Disposition' => $contentDisposition,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => $cacheControl,
            'Content-Security-Policy' => $csp,
            'Accept-Ranges' => 'bytes',
        ];

        if ($totalSize !== null && is_string($rangeHeader) && trim($rangeHeader) !== '') {
            $parsedRange = $this->parseSingleByteRange($rangeHeader, $totalSize);

            if ($parsedRange === false) {
                fclose($stream);

                return response('', 416, array_merge($headers, [
                    'Content-Range' => "bytes */{$totalSize}",
                ]));
            }

            if (is_array($parsedRange)) {
                [$start, $end] = $parsedRange;
                $length = ($end - $start) + 1;
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$totalSize}";
                $headers['Content-Length'] = (string) $length;

                return new StreamedResponse(static function () use ($stream, $start, $length): void {
                    try {
                        self::streamRange($stream, $start, $length);
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                }, 206, $headers);
            }
        }

        if ($totalSize !== null) {
            $headers['Content-Length'] = (string) $totalSize;
        }

        return new StreamedResponse(static function () use ($stream): void {
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 8192);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, 200, $headers);
    }

    public function resolveEffectiveDisposition(AttachmentRecord $record, AttachmentCell $cell, string $mode): string
    {
        $isThumbnail = $mode === 'thumbnail';
        $isActiveContent = $this->sniffer->isActiveContentMime($record->mimeType);

        if (
            $mode === 'download'
            || $isActiveContent
            || $record->scanStatus !== AttachmentScanStatus::Clean
            || (! $isThumbnail && ! AttachmentPreviewKind::fromMime($record->mimeType)->supportsInlinePreview())
        ) {
            return 'attachment';
        }

        return 'inline';
    }

    private function tryTemporaryRedirect(
        AttachmentRecord $record,
        AttachmentCell $cell,
        string $disposition,
        ?AttachmentConfig $tableConfig = null,
    ): ?Response {
        try {
            $this->sniffer->assertSafeRelativePath($record->path);
            $disk = Storage::disk($record->disk);

            if (! method_exists($disk, 'temporaryUrl')) {
                return null;
            }

            if (method_exists($disk, 'providesTemporaryUrls') && ! $disk->providesTemporaryUrls()) {
                return null;
            }

            $ttl = $cell->getSignedUrlTtlSeconds($tableConfig);
            $url = $disk->temporaryUrl(
                $record->path,
                now()->addSeconds($ttl),
                [
                    'ResponseContentDisposition' => $this->buildContentDisposition($disposition, $record->name),
                    'ResponseContentType' => $record->mimeType,
                ],
            );

            return redirect()->away($url, 302, [
                'Cache-Control' => 'private, no-store, max-age=0',
                'Referrer-Policy' => 'no-referrer',
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveResponseContentType(
        AttachmentRecord $record,
        string $mode,
        bool $usePreGeneratedThumb,
        bool $isActiveContent,
    ): string {
        if ($usePreGeneratedThumb && $record->thumbnailPath !== null) {
            $ext = strtolower(pathinfo($record->thumbnailPath, PATHINFO_EXTENSION));

            return match ($ext) {
                'webp' => 'image/webp',
                'jpg', 'jpeg' => 'image/jpeg',
                default => 'image/png',
            };
        }

        if ($mode === 'preview' && ! $isActiveContent && AttachmentPreviewKind::fromMime($record->mimeType) === AttachmentPreviewKind::Text) {
            return 'text/plain; charset=UTF-8';
        }

        return $record->mimeType;
    }

    private function buildCspHeader(string $mime, string $disposition, bool $isActiveContent): string
    {
        if ($disposition === 'attachment' || $isActiveContent) {
            return "default-src 'none'; sandbox";
        }

        $kind = AttachmentPreviewKind::fromMime($mime);

        return match ($kind) {
            AttachmentPreviewKind::Pdf => "default-src 'none'; object-src 'self'; frame-ancestors 'self'",
            AttachmentPreviewKind::Image => "default-src 'none'; img-src 'self'; frame-ancestors 'self'; sandbox",
            AttachmentPreviewKind::Video, AttachmentPreviewKind::Audio => "default-src 'none'; media-src 'self'; frame-ancestors 'self'; sandbox",
            default => "default-src 'none'; sandbox",
        };
    }

    private function buildContentDisposition(string $disposition, string $rawFilename): string
    {
        $safe = str_replace(["\0", "\r", "\n", '"', ';', '/', '\\'], '', $rawFilename);
        $safe = trim($safe) !== '' ? trim($safe) : 'attachment';
        $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $safe) ?: 'attachment';
        $utf8Encoded = rawurlencode($safe);

        return sprintf('%s; filename="%s"; filename*=UTF-8\'\'%s', $disposition, $asciiFallback, $utf8Encoded);
    }

    /**
     * @param  resource  $stream
     */
    private function resolveStreamSize(mixed $stream, ?int $fallbackSize): ?int
    {
        $stat = @fstat($stream);

        if (is_array($stat) && isset($stat['size']) && is_int($stat['size']) && $stat['size'] >= 0) {
            return $stat['size'];
        }

        return $fallbackSize !== null && $fallbackSize >= 0 ? $fallbackSize : null;
    }

    /**
     * @return array{0: int, 1: int}|false|null
     */
    private function parseSingleByteRange(string $header, int $totalSize): array|false|null
    {
        $trimmed = trim($header);

        if (! str_starts_with(strtolower($trimmed), 'bytes=')) {
            return null;
        }

        $spec = substr($trimmed, 6);

        if ($spec === '' || str_contains($spec, ',')) {
            return null;
        }

        if (preg_match('/^(\d*)-(\d*)$/', trim($spec), $matches) !== 1) {
            return false;
        }

        $rawStart = $matches[1];
        $rawEnd = $matches[2];

        if ($rawStart === '' && $rawEnd === '') {
            return false;
        }

        if ($totalSize <= 0) {
            return false;
        }

        if ($rawStart === '') {
            $suffix = (int) $rawEnd;

            if ($suffix <= 0) {
                return false;
            }

            $start = max(0, $totalSize - $suffix);
            $end = $totalSize - 1;

            return [$start, $end];
        }

        $start = (int) $rawStart;

        if ($start >= $totalSize) {
            return false;
        }

        $end = $rawEnd !== '' ? min($totalSize - 1, (int) $rawEnd) : ($totalSize - 1);

        if ($end < $start) {
            return false;
        }

        return [$start, $end];
    }

    /**
     * @param  resource  $stream
     */
    private static function streamRange(mixed $stream, int $start, int $length): void
    {
        $meta = stream_get_meta_data($stream);

        if ($start > 0) {
            if ($meta['seekable'] ?? false) {
                fseek($stream, $start);
            } else {
                $discarded = 0;

                while ($discarded < $start && ! feof($stream)) {
                    $toRead = min(8192, $start - $discarded);
                    $buf = fread($stream, $toRead);

                    if ($buf === false || $buf === '') {
                        break;
                    }

                    $discarded += strlen($buf);
                }
            }
        }

        $remaining = $length;

        while ($remaining > 0 && ! feof($stream)) {
            $chunk = fread($stream, min(8192, $remaining));

            if ($chunk === false || $chunk === '') {
                break;
            }

            echo $chunk;
            $remaining -= strlen($chunk);
        }
    }
}
