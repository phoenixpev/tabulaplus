<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Frontend viewer category for an attachment MIME type.
 */
enum AttachmentPreviewKind: string
{
    case Image = 'image';
    case Pdf = 'pdf';
    case Video = 'video';
    case Audio = 'audio';
    case Text = 'text';
    case Office = 'office';
    case Archive = 'archive';
    case Generic = 'generic';

    /** @var list<string> */
    private const array SAFE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    /** @var list<string> */
    private const array SAFE_TEXT_MIMES = [
        'text/plain',
        'text/csv',
        'application/csv',
        'application/json',
        'text/markdown',
    ];

    /** @var list<string> */
    private const array OFFICE_MIMES = [
        'application/msword',
        'application/vnd.ms-excel',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'application/rtf',
    ];

    /** @var list<string> */
    private const array ARCHIVE_MIMES = [
        'application/zip',
        'application/x-zip-compressed',
        'application/x-tar',
        'application/gzip',
        'application/x-7z-compressed',
        'application/vnd.rar',
    ];

    public static function fromMime(string $mime): self
    {
        $normalized = strtolower(trim(explode(';', $mime, 2)[0]));

        if (in_array($normalized, self::SAFE_IMAGE_MIMES, true)) {
            return self::Image;
        }

        if ($normalized === 'application/pdf') {
            return self::Pdf;
        }

        if (str_starts_with($normalized, 'video/')) {
            return self::Video;
        }

        if (str_starts_with($normalized, 'audio/')) {
            return self::Audio;
        }

        if (in_array($normalized, self::SAFE_TEXT_MIMES, true)) {
            return self::Text;
        }

        if (in_array($normalized, self::OFFICE_MIMES, true)) {
            return self::Office;
        }

        if (in_array($normalized, self::ARCHIVE_MIMES, true)) {
            return self::Archive;
        }

        return self::Generic;
    }

    public static function isSafeInlineImageMime(string $mime): bool
    {
        return in_array(strtolower(trim(explode(';', $mime, 2)[0])), self::SAFE_IMAGE_MIMES, true);
    }

    public function supportsInlinePreview(): bool
    {
        return match ($this) {
            self::Image, self::Pdf, self::Video, self::Audio, self::Text => true,
            self::Office, self::Archive, self::Generic => false,
        };
    }
}
