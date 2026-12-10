<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use Tabula\Contracts\AttachmentProvider;
use Tabula\Contracts\AttachmentScanner;

/**
 * Optional table-level attachment defaults and route-registration metadata (safe for php artisan route:cache).
 */
final class AttachmentConfig
{
    private bool $enabled = true;

    private bool $allowUpload = false;

    private bool $allowDelete = false;

    private bool $allowDownload = true;

    private ?string $disk = null;

    private ?string $directory = null;

    private ?string $visibility = null;

    private ?int $signedUrlTtlSeconds = null;

    private ?int $maxFileSizeKb = null;

    private ?int $maxFilesPerRow = null;

    /** @var list<string>|null */
    private ?array $acceptedMimes = null;

    private string|AttachmentScanner|null $scanner = null;

    private ?bool $strictScan = null;

    private string|AttachmentProvider|null $provider = null;

    /** @var array<string, mixed> */
    private array $providerOptions = [];

    public static function make(): self
    {
        return new self;
    }

    public function enabled(bool $enabled = true): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function allowUpload(bool $allow = true): self
    {
        $this->allowUpload = $allow;

        return $this;
    }

    public function allowsUpload(): bool
    {
        return $this->enabled && $this->allowUpload;
    }

    public function allowDelete(bool $allow = true): self
    {
        $this->allowDelete = $allow;

        return $this;
    }

    public function allowsDelete(): bool
    {
        return $this->enabled && $this->allowDelete;
    }

    public function allowDownload(bool $allow = true): self
    {
        $this->allowDownload = $allow;

        return $this;
    }

    public function allowsDownload(): bool
    {
        return $this->enabled && $this->allowDownload;
    }

    public function disk(?string $disk): self
    {
        $this->disk = $disk !== null && trim($disk) !== '' ? trim($disk) : null;

        return $this;
    }

    public function getDisk(): ?string
    {
        return $this->disk;
    }

    public function directory(?string $directory): self
    {
        $this->directory = $directory !== null && trim($directory) !== '' ? trim($directory, '/') : null;

        return $this;
    }

    public function getDirectory(): ?string
    {
        return $this->directory;
    }

    public function visibility(?string $visibility): self
    {
        $this->visibility = $visibility !== null && trim($visibility) !== '' ? trim($visibility) : null;

        return $this;
    }

    public function getVisibility(): ?string
    {
        return $this->visibility;
    }

    public function signedUrlTtlSeconds(?int $seconds): self
    {
        $this->signedUrlTtlSeconds = $seconds !== null ? max(30, min(3600, $seconds)) : null;

        return $this;
    }

    public function getSignedUrlTtlSeconds(): ?int
    {
        return $this->signedUrlTtlSeconds;
    }

    public function maxFileSizeKb(?int $kilobytes): self
    {
        $this->maxFileSizeKb = $kilobytes !== null ? max(1, $kilobytes) : null;

        return $this;
    }

    public function getMaxFileSizeKb(): ?int
    {
        return $this->maxFileSizeKb;
    }

    public function maxFilesPerRow(?int $count): self
    {
        $this->maxFilesPerRow = $count !== null ? max(1, $count) : null;

        return $this;
    }

    public function getMaxFilesPerRow(): ?int
    {
        return $this->maxFilesPerRow;
    }

    /**
     * @param  list<string>|null  $mimes
     */
    public function acceptedMimes(?array $mimes): self
    {
        $this->acceptedMimes = $mimes !== null
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $mime): string => strtolower(trim((string) $mime)),
                $mimes,
            ), static fn (string $mime): bool => $mime !== '')))
            : null;

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getAcceptedMimes(): ?array
    {
        return $this->acceptedMimes;
    }

    public function scanner(string|AttachmentScanner|null $scanner): self
    {
        $this->scanner = $scanner;

        return $this;
    }

    public function getScanner(): string|AttachmentScanner|null
    {
        return $this->scanner;
    }

    public function strictScan(?bool $strict): self
    {
        $this->strictScan = $strict;

        return $this;
    }

    public function isStrictScan(): ?bool
    {
        return $this->strictScan;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function provider(string|AttachmentProvider|null $provider, array $options = []): self
    {
        $this->provider = $provider;
        $this->providerOptions = $options;

        return $this;
    }

    public function getProvider(): string|AttachmentProvider|null
    {
        return $this->provider;
    }

    /**
     * @return array<string, mixed>
     */
    public function getProviderOptions(): array
    {
        return $this->providerOptions;
    }
}
