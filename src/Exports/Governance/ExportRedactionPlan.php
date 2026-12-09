<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Tabula\Enums\RedactionStrategy;

/**
 * Immutable serializable per-column export redaction plan frozen at request time (contains zero Closures).
 */
final readonly class ExportRedactionPlan
{
    /**
     * @param  array<string, string>  $columnStrategies  Map of columnKey => effective strategy ('allow'|'mask'|'partial_mask'|'hash'|'omit'|'static'|'custom')
     * @param  list<string>  $omittedColumns
     * @param  list<string>  $unmaskedSensitiveColumns
     * @param  list<string>  $permittedMaskedColumns  MaskedTextCell columns unlocked for redacted/unmasked export under governance
     */
    public function __construct(
        public ?string $profileName = null,
        public ?string $profileLabel = null,
        public array $columnStrategies = [],
        public array $omittedColumns = [],
        public array $unmaskedSensitiveColumns = [],
        public array $permittedMaskedColumns = [],
        public int $hashLength = 16,
        public string $placeholder = '[REDACTED]',
    ) {}

    public function strategyFor(string $columnKey): string
    {
        return $this->columnStrategies[$columnKey] ?? RedactionStrategy::Allow->value;
    }

    public function isOmitted(string $columnKey): bool
    {
        return in_array($columnKey, $this->omittedColumns, true)
            || ($this->columnStrategies[$columnKey] ?? null) === RedactionStrategy::Omit->value;
    }

    public function allowsMaskedCell(string $columnKey): bool
    {
        return in_array($columnKey, $this->permittedMaskedColumns, true);
    }

    /**
     * Wire-safe map of non-'allow' column strategies strictly within RedactionStrategy enum values.
     *
     * @return array<string, string>
     */
    public function toSchemaColumnRedactions(): array
    {
        $map = [];

        foreach ($this->columnStrategies as $columnKey => $strategy) {
            if ($strategy === RedactionStrategy::Allow->value) {
                continue;
            }

            $map[$columnKey] = $strategy === 'custom'
                ? RedactionStrategy::StaticPlaceholder->value
                : $strategy;
        }

        return $map;
    }

    /**
     * Redacted columns map restricted to the exported columns list.
     *
     * @param  list<string>  $exportedColumnKeys
     * @return array<string, string>
     */
    public function redactedColumnsForExport(array $exportedColumnKeys): array
    {
        $exportedSet = array_flip($exportedColumnKeys);
        $redacted = [];

        foreach ($this->columnStrategies as $columnKey => $strategy) {
            if ($strategy === RedactionStrategy::Allow->value) {
                continue;
            }

            if ($strategy === RedactionStrategy::Omit->value || isset($exportedSet[$columnKey])) {
                $redacted[$columnKey] = $strategy === 'custom'
                    ? RedactionStrategy::StaticPlaceholder->value
                    : $strategy;
            }
        }

        return $redacted;
    }
}
