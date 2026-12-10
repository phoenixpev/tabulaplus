<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Centralized 4-layer MaskedTextCell, hidden-column, and excluded-column value redactor for AI diagnostics.
 */
final readonly class AiDiagnosticValueRedactor
{
    /** @var list<Column<mixed>> */
    private array $visibleColumns;

    /** @var array<string, Column<mixed>> */
    private array $visibleColumnsByKey;

    /** @var array<string, Column<mixed>> */
    private array $visibleColumnsByAttribute;

    /** @var array<string, Column<mixed>> */
    private array $allColumnsByKey;

    /** @var array<string, true> */
    private array $maskedAttributes;

    /** @var array<string, true> */
    private array $excludedTargets;

    /** @var array<string, true> */
    private array $sensitiveTargets;

    /** @var AbstractTable<mixed>|null */
    private ?AbstractTable $table;

    /**
     * @param  AbstractTable<mixed>|null  $table
     */
    public function __construct(
        ?TableBuilder $builder = null,
        ?AiConfig $aiConfig = null,
        private ?Request $request = null,
        ?AbstractTable $table = null,
        private ?TableConfig $config = null,
    ) {
        $this->table = $table ?? $builder?->table();

        if ($builder === null || $request === null) {
            $this->visibleColumns = [];
            $this->visibleColumnsByKey = [];
            $this->visibleColumnsByAttribute = [];
            $this->allColumnsByKey = [];
            $this->maskedAttributes = [];
            $this->excludedTargets = [];
            $this->sensitiveTargets = [];

            return;
        }

        $excludedRaw = array_flip($aiConfig?->getExcludedColumns() ?? []);
        $maskedTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $maskedAttributes = $maskedTargets['attributes'];

        $visibleCols = [];
        $visibleByKey = [];
        $visibleByAttr = [];
        $allByKey = [];
        $exposedNonSensitiveAttrs = [];
        $excludedTargets = [];
        $hiddenKeys = [];
        $hiddenAttrs = [];

        foreach ($excludedRaw as $key => $_) {
            $excludedTargets[(string) $key] = true;
        }

        foreach ($builder->columns() as $col) {
            $colKey = $col->getKey();
            $colAttr = $col->getAttribute();
            $colJson = $col->getJsonPath();
            $allByKey[$colKey] = $col;

            $isExcluded = isset($excludedRaw[$colKey])
                || isset($excludedRaw[$colAttr])
                || ($colJson !== null && isset($excludedRaw[(string) $colJson]));

            if ($isExcluded) {
                $excludedTargets[$colKey] = true;
                $excludedTargets[$colAttr] = true;

                if ($colJson !== null) {
                    $excludedTargets[(string) $colJson] = true;
                }
            }

            $isRestrictedAttachment = $col->getComponent() instanceof AttachmentCell
                && ($this->table === null
                    || $this->config === null
                    || ! PolicyResolver::authorizeAttachmentAction('view', $col->getComponent(), $this->table, $this->config, $request));

            if ($isRestrictedAttachment) {
                $hiddenKeys[$colKey] = true;
                $hiddenAttrs[$colAttr] = true;

                if ($colJson !== null) {
                    $hiddenAttrs[(string) $colJson] = true;
                }
            }

            if ($col->isVisible($request)) {
                $visibleCols[] = $col;
                $visibleByKey[$colKey] = $col;

                if (! isset($visibleByAttr[$colAttr])) {
                    $visibleByAttr[$colAttr] = $col;
                }

                if ($colJson !== null && ! isset($visibleByAttr[(string) $colJson])) {
                    $visibleByAttr[(string) $colJson] = $col;
                }

                if (! $col->getComponent() instanceof MaskedTextCell && ! $isExcluded && ! $isRestrictedAttachment) {
                    $exposedNonSensitiveAttrs[$colAttr] = true;

                    if ($colJson !== null) {
                        $exposedNonSensitiveAttrs[(string) $colJson] = true;
                    }
                }
            } else {
                $hiddenKeys[$colKey] = true;
                $hiddenAttrs[$colAttr] = true;

                if ($colJson !== null) {
                    $hiddenAttrs[(string) $colJson] = true;
                }
            }
        }

        $sensitiveTargets = $maskedTargets['keys'] + $maskedAttributes + $excludedTargets + $hiddenKeys;

        foreach ($hiddenAttrs as $attr => $_) {
            if (! isset($exposedNonSensitiveAttrs[$attr])) {
                $sensitiveTargets[$attr] = true;
            }
        }

        $this->visibleColumns = $visibleCols;
        $this->visibleColumnsByKey = $visibleByKey;
        $this->visibleColumnsByAttribute = $visibleByAttr;
        $this->allColumnsByKey = $allByKey;
        $this->maskedAttributes = $maskedAttributes;
        $this->excludedTargets = $excludedTargets;
        $this->sensitiveTargets = $sensitiveTargets;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function forTable(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): self {
        return new self(
            builder: TableBuilder::resolve($table, $config, $request),
            aiConfig: $aiConfig,
            request: $request,
            table: $table,
            config: $config,
        );
    }

    public function isSensitiveTarget(string $keyOrAttribute): bool
    {
        if ($keyOrAttribute === '' || $this->sensitiveTargets === []) {
            return false;
        }

        return TableQueryEngine::matchesSensitiveTarget($keyOrAttribute, $this->sensitiveTargets);
    }

    /**
     * @return Column<mixed>|null
     */
    public function findVisibleColumn(string $keyOrAttribute): ?Column
    {
        if ($keyOrAttribute === '') {
            return null;
        }

        return $this->visibleColumnsByKey[$keyOrAttribute]
            ?? $this->visibleColumnsByAttribute[$keyOrAttribute]
            ?? null;
    }

    /**
     * Format a column value for diagnostic display, enforcing 4-layer MaskedTextCell and hidden/excluded protection.
     *
     * @param  Column<mixed>|null  $column
     * @return array{value: ?string, redacted: bool}
     */
    public function formatValueForColumn(mixed $row, ?Column $column, string $attributeOrKey): array
    {
        if ($column === null) {
            return ['value' => null, 'redacted' => true];
        }

        if ($this->request !== null && ! $column->isVisible($this->request)) {
            return ['value' => null, 'redacted' => true];
        }

        $colKey = $column->getKey();
        $colAttr = $column->getAttribute();
        $colJson = $column->getJsonPath();

        if (isset($this->excludedTargets[$colKey])
            || isset($this->excludedTargets[$colAttr])
            || ($colJson !== null && isset($this->excludedTargets[(string) $colJson]))
            || ($attributeOrKey !== '' && TableQueryEngine::matchesSensitiveTarget($attributeOrKey, $this->excludedTargets))) {
            return ['value' => null, 'redacted' => true];
        }

        $component = $column->getComponent();

        if ($component instanceof MaskedTextCell) {
            $masked = $component->serializeValue($column->extractValue($row), $row);

            return [
                'value' => $masked !== null && trim((string) $masked) !== ''
                    ? $this->sanitizeMessage((string) $masked, 80)
                    : null,
                'redacted' => true,
            ];
        }

        if ($component instanceof AttachmentCell) {
            if ($this->request === null || $this->table === null || $this->config === null) {
                return ['value' => null, 'redacted' => true];
            }

            if (! PolicyResolver::authorizeAttachmentAction('view', $component, $this->table, $this->config, $this->request, $row)) {
                return ['value' => null, 'redacted' => true];
            }

            $names = $component->extractExportFilenames($column, $row, $this->request, $this->table, $this->config);

            if ($names === []) {
                return ['value' => null, 'redacted' => $component->hasExplicitAuthorization('view')];
            }

            return [
                'value' => $this->formatSerializedScalar(implode(', ', $names)),
                'redacted' => false,
            ];
        }

        if (TableQueryEngine::matchesSensitiveTarget($colAttr, $this->maskedAttributes)
            || ($colJson !== null && TableQueryEngine::matchesSensitiveTarget((string) $colJson, $this->maskedAttributes))
            || ($attributeOrKey !== '' && TableQueryEngine::matchesSensitiveTarget($attributeOrKey, $this->maskedAttributes))) {
            return ['value' => null, 'redacted' => true];
        }

        if ($this->request !== null && $this->isSensitiveTarget($colKey)) {
            return ['value' => null, 'redacted' => true];
        }

        $raw = $column->extractValue($row);
        $serialized = $component->serializeValue($raw, $row);

        $formatted = $this->formatSerializedScalar($serialized);

        return [
            'value' => $formatted,
            'redacted' => false,
        ];
    }

    /**
     * Redact or safely format a cohort attribute value emitted inside matchSelectedBy explanations.
     *
     * @return array{value: ?string, redacted: bool}
     */
    public function formatCohortValue(mixed $row, string $cohortKey, mixed $rawValue = null): array
    {
        $column = $this->findVisibleColumn($cohortKey);

        if ($column !== null) {
            return $this->formatValueForColumn($row, $column, $cohortKey);
        }

        if ($this->isSensitiveTarget($cohortKey) || isset($this->allColumnsByKey[$cohortKey])) {
            return ['value' => null, 'redacted' => true];
        }

        return [
            'value' => $this->formatSerializedScalar($rawValue),
            'redacted' => false,
        ];
    }

    /**
     * Resolve a safe, MaskedTextCell-redacted row label for Mode 2 row reports.
     */
    public function formatRowLabel(mixed $row, string $encodedRowKey, int $index, string $rowKeyName = 'id'): string
    {
        $fallback = 'Row #'.($index + 1);

        if ($row === null || $this->visibleColumns === []) {
            return $fallback;
        }

        $passes = [
            // Pass 1: visible, searchable, non-masked, non-excluded, non-primary-key string identifier.
            function (Column $col) use ($row, $rowKeyName): ?string {
                if (! $col->isSearchable() || $col->getKey() === $rowKeyName || $col->getAttribute() === $rowKeyName) {
                    return null;
                }

                $formatted = $this->formatSafeNonMaskedLabel($row, $col);

                if ($formatted === null || is_numeric($formatted)) {
                    return null;
                }

                return $formatted;
            },
            // Pass 2: any visible, searchable, non-masked, non-excluded column (including numeric identifiers).
            function (Column $col) use ($row): ?string {
                if (! $col->isSearchable()) {
                    return null;
                }

                return $this->formatSafeNonMaskedLabel($row, $col);
            },
            // Pass 3: any non-ID visible, non-masked, non-excluded string column.
            function (Column $col) use ($row, $rowKeyName): ?string {
                if ($col->getKey() === $rowKeyName || $col->getAttribute() === $rowKeyName) {
                    return null;
                }

                $formatted = $this->formatSafeNonMaskedLabel($row, $col);

                if ($formatted === null || is_numeric($formatted)) {
                    return null;
                }

                return $formatted;
            },
            // Pass 4: any visible non-masked, non-excluded column as a last resort before Row #N.
            fn (Column $col): ?string => $this->formatSafeNonMaskedLabel($row, $col),
        ];

        foreach ($passes as $resolver) {
            foreach ($this->visibleColumns as $col) {
                $candidate = $resolver($col);

                if ($candidate !== null && $candidate !== '') {
                    return $candidate;
                }
            }
        }

        return $fallback;
    }

    public function sanitizeMessage(string $message, int $maxLength = 240): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $message);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $message);
        }

        $trimmed = trim((string) $cleaned);

        return $trimmed !== '' ? mb_substr($trimmed, 0, max(1, $maxLength)) : '';
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function formatSafeNonMaskedLabel(mixed $row, Column $column): ?string
    {
        if ($column->getComponent() instanceof MaskedTextCell) {
            return null;
        }

        $result = $this->formatValueForColumn($row, $column, $column->getAttribute());

        if ($result['redacted'] || $result['value'] === null || $result['value'] === '') {
            return null;
        }

        return $result['value'];
    }

    private function formatSerializedScalar(mixed $serialized): ?string
    {
        if ($serialized === null) {
            return null;
        }

        if (is_bool($serialized)) {
            return $serialized ? 'true' : 'false';
        }

        if (is_array($serialized)) {
            $parts = [];

            foreach ($serialized as $item) {
                $str = ScalarNormalizer::toNullableString($item);

                if ($str !== null && trim($str) !== '') {
                    $parts[] = trim($str);
                }
            }

            if ($parts === []) {
                return null;
            }

            return $this->sanitizeMessage(implode(', ', $parts), 80);
        }

        $raw = ScalarNormalizer::toNullableString($serialized);

        if ($raw === null) {
            if (is_string($serialized)) {
                return null;
            }

            return null;
        }

        if (str_contains($raw, "\0")) {
            return null;
        }

        $clean = $this->sanitizeMessage($raw, 80);

        return $clean !== '' ? $clean : null;
    }

    /**
     * Check whether a column JSON path normalized to dot notation collides with sensitive targets.
     */
    public function isJsonOrAttrSensitive(Column $column): bool
    {
        $jsonPath = $column->getJsonPath();

        if ($jsonPath !== null && $this->isSensitiveTarget($jsonPath)) {
            return true;
        }

        if ($jsonPath !== null && JsonPathSql::isJsonPath($jsonPath)) {
            return $this->isSensitiveTarget(JsonPathSql::toEloquentAttribute($jsonPath));
        }

        return false;
    }
}
