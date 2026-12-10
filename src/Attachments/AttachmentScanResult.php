<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use Tabula\Enums\AttachmentScanStatus;

/**
 * Immutable result returned by an AttachmentScanner driver.
 */
final readonly class AttachmentScanResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public AttachmentScanStatus $status,
        public ?string $reason = null,
        public ?string $engine = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function clean(?string $engine = null, array $meta = []): self
    {
        return new self(AttachmentScanStatus::Clean, null, $engine, $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function pending(?string $reason = null, ?string $engine = null, array $meta = []): self
    {
        return new self(AttachmentScanStatus::Pending, $reason, $engine, $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function quarantined(string $reason = 'Malware detected', ?string $engine = null, array $meta = []): self
    {
        return new self(AttachmentScanStatus::Quarantined, $reason, $engine, $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failed(string $reason = 'Scanner failed', ?string $engine = null, array $meta = []): self
    {
        return new self(AttachmentScanStatus::Failed, $reason, $engine, $meta);
    }

    public function isClean(): bool
    {
        return $this->status === AttachmentScanStatus::Clean;
    }

    public function isPending(): bool
    {
        return $this->status === AttachmentScanStatus::Pending;
    }

    public function isQuarantined(): bool
    {
        return $this->status === AttachmentScanStatus::Quarantined;
    }

    public function isFailed(): bool
    {
        return $this->status === AttachmentScanStatus::Failed;
    }
}
