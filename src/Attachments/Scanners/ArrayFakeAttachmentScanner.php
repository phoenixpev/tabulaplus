<?php

declare(strict_types=1);

namespace Tabula\Attachments\Scanners;

use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentScanResult;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Enums\AttachmentScanStatus;

/**
 * Deterministic offline fake attachment scanner for tests via Tabula::fakeAttachmentScanner().
 */
final class ArrayFakeAttachmentScanner implements AttachmentScanner
{
    /** @var array<string, string> */
    private array $quarantineFilenames = [];

    /** @var array<string, string> */
    private array $quarantineMimes = [];

    /** @var array<string, string> */
    private array $failFilenames = [];

    /** @var array<string, string> */
    private array $pendingFilenames = [];

    /** @var list<AttachmentScanResult> */
    private array $sequence = [];

    private ?AttachmentScanResult $defaultResult = null;

    /** @var list<array{name: string, mime: string, size: int, status: string}> */
    private array $scanned = [];

    public function quarantineFilename(string $pattern, string $reason = 'Malware detected'): self
    {
        $this->quarantineFilenames[$pattern] = $reason;

        return $this;
    }

    public function quarantineMime(string $mime, string $reason = 'Disallowed by malware scanner'): self
    {
        $this->quarantineMimes[strtolower(trim($mime))] = $reason;

        return $this;
    }

    public function failFilename(string $pattern, string $reason = 'Scanner failure'): self
    {
        $this->failFilenames[$pattern] = $reason;

        return $this;
    }

    public function pendingFilename(string $pattern, string $reason = 'Scan pending'): self
    {
        $this->pendingFilenames[$pattern] = $reason;

        return $this;
    }

    /**
     * @param  list<AttachmentScanResult|AttachmentScanStatus>  $results
     */
    public function sequence(array $results): self
    {
        foreach ($results as $entry) {
            $this->sequence[] = $entry instanceof AttachmentScanResult
                ? $entry
                : new AttachmentScanResult($entry, engine: 'fake');
        }

        return $this;
    }

    public function defaultResult(AttachmentScanResult $result): self
    {
        $this->defaultResult = $result;

        return $this;
    }

    public function scan(UploadedFile $file, array $context = []): AttachmentScanResult
    {
        $name = (string) ($context['sanitized_name'] ?? $file->getClientOriginalName());
        $mime = strtolower((string) ($context['mime_type'] ?? $file->getMimeType() ?? 'application/octet-stream'));
        $size = (int) ($context['size_bytes'] ?? $file->getSize() ?? 0);

        $result = $this->resolveResult($name, $mime);

        $this->scanned[] = [
            'name' => $name,
            'mime' => $mime,
            'size' => $size,
            'status' => $result->status->value,
        ];

        return $result;
    }

    /**
     * @return list<array{name: string, mime: string, size: int, status: string}>
     */
    public function scanned(): array
    {
        return $this->scanned;
    }

    public function reset(): self
    {
        $this->quarantineFilenames = [];
        $this->quarantineMimes = [];
        $this->failFilenames = [];
        $this->pendingFilenames = [];
        $this->sequence = [];
        $this->defaultResult = null;
        $this->scanned = [];

        return $this;
    }

    private function resolveResult(string $name, string $mime): AttachmentScanResult
    {
        if ($this->sequence !== []) {
            return array_shift($this->sequence);
        }

        foreach ($this->quarantineFilenames as $pattern => $reason) {
            if ($this->matchesPattern($pattern, $name)) {
                return AttachmentScanResult::quarantined($reason, engine: 'fake');
            }
        }

        if (isset($this->quarantineMimes[$mime])) {
            return AttachmentScanResult::quarantined($this->quarantineMimes[$mime], engine: 'fake');
        }

        foreach ($this->failFilenames as $pattern => $reason) {
            if ($this->matchesPattern($pattern, $name)) {
                return AttachmentScanResult::failed($reason, engine: 'fake');
            }
        }

        foreach ($this->pendingFilenames as $pattern => $reason) {
            if ($this->matchesPattern($pattern, $name)) {
                return AttachmentScanResult::pending($reason, engine: 'fake');
            }
        }

        return $this->defaultResult ?? AttachmentScanResult::clean(engine: 'fake');
    }

    private function matchesPattern(string $pattern, string $name): bool
    {
        return $name === $pattern
            || str_contains($name, $pattern)
            || fnmatch($pattern, $name);
    }
}
