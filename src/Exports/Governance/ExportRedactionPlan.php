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
     * @param  array<string, string>  $resolvedRuleKeys  Map of owning columnKey => effective rule key (e.g. 'sheetKey.attr' or 'attr')
     * @param  list<string>  $sensitiveColumns  All sensitive or sensitive-derived column keys tracked across the plan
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
        public array $resolvedRuleKeys = [],
        public array $sensitiveColumns = [],
    ) {}

    public function strategyFor(string $columnKey): string
    {
        return $this->columnStrategies[$columnKey] ?? RedactionStrategy::Allow->value;
    }

    public function ruleKeyFor(string $columnKey): ?string
    {
        return $this->resolvedRuleKeys[$columnKey] ?? null;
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

    public function withColumnStrategy(string $columnKey, string $strategy, ?string $ruleKey = null): self
    {
        $strategies = $this->columnStrategies;
        $strategies[$columnKey] = $strategy;

        $omitted = array_values(array_filter(
            $this->omittedColumns,
            static fn (string $k): bool => $k !== $columnKey,
        ));

        if ($strategy === RedactionStrategy::Omit->value) {
            $omitted[] = $columnKey;
        }

        $ruleKeys = $this->resolvedRuleKeys;

        if ($ruleKey !== null) {
            $ruleKeys[$columnKey] = $ruleKey;
        } else {
            unset($ruleKeys[$columnKey]);
        }

        return new self(
            profileName: $this->profileName,
            profileLabel: $this->profileLabel,
            columnStrategies: $strategies,
            omittedColumns: $omitted,
            unmaskedSensitiveColumns: $this->unmaskedSensitiveColumns,
            permittedMaskedColumns: $this->permittedMaskedColumns,
            hashLength: $this->hashLength,
            placeholder: $this->placeholder,
            resolvedRuleKeys: $ruleKeys,
            sensitiveColumns: $this->sensitiveColumns,
        );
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
