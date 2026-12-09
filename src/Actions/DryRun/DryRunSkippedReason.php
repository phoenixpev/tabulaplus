<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

/**
 * Grouped count of rows skipped during a bulk-action dry-run preview.
 */
final readonly class DryRunSkippedReason
{
    public function __construct(
        public string $code,
        public string $label,
        public int $count,
    ) {}

    public static function make(string $code, string $label, int $count): self
    {
        return new self($code, $label, max(0, $count));
    }

    /**
     * @return array{code: string, label: string, count: int}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'label' => $this->label,
            'count' => $this->count,
        ];
    }
}
