<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable discriminated envelope holding a human-confirmed workflow pre-fill draft (export, schedule, or alert).
 */
final readonly class AiWorkflowPrefill
{
    /**
     * @param  'export'|'schedule'|'alert'  $kind
     * @param  list<array{key: string, label: string, value_label: string}>  $chips
     */
    public function __construct(
        public string $kind,
        public array $chips,
        public ?AiExportPrefill $export = null,
        public ?AiSchedulePrefill $schedule = null,
        public ?AiAlertPrefill $alert = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'kind' => $this->kind,
            'chips' => $this->chips,
            'export' => $this->export?->toArray(),
            'schedule' => $this->schedule?->toArray(),
            'alert' => $this->alert?->toArray(),
        ], static fn (mixed $v): bool => $v !== null);
    }
}
