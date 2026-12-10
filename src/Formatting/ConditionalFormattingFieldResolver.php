<?php

declare(strict_types=1);

namespace Tabula\Formatting;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\Iso4217;
use Tabula\TableBuilder;

/**
 * Derives FormattingFieldSchema definitions from visible non-sensitive columns while blocking MaskedTextCell targets.
 */
final class ConditionalFormattingFieldResolver
{
    /** @var array<string, list<string>> */
    public const array LITERAL_OPERATORS_BY_TYPE = [
        'number' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'between', 'is_null', 'is_not_null'],
        'date' => ['on', 'before', 'after', 'between', 'within_days', 'in_last_days', 'in_next_days', 'is_today', 'is_past', 'is_future', 'is_null', 'is_not_null'],
        'boolean' => ['is_true', 'is_false', 'is_null', 'is_not_null'],
        'enum' => ['equals', 'not_equals', 'in', 'not_in', 'is_null', 'is_not_null', 'is_empty', 'is_not_empty'],
        'text' => ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with', 'in', 'not_in', 'is_null', 'is_not_null', 'is_empty', 'is_not_empty'],
    ];

    /** @var array<string, list<string>> */
    public const array COLUMN_COMPARE_OPERATORS_BY_TYPE = [
        'number' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
        'date' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
        'boolean' => ['equals', 'not_equals'],
        'enum' => ['equals', 'not_equals'],
        'text' => ['equals', 'not_equals'],
    ];

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array<string, mixed>>
     */
    public static function resolve(
        array $visibleColumns,
        ?TableBuilder $builder = null,
        ?Request $request = null,
        bool $allowColumnComparison = true,
    ): array {
        $effectiveRequest = $request ?? $builder?->request() ?? Request::create('/');
        $sensitiveTargets = self::collectSensitiveTargets($visibleColumns, $builder);
        $sensitiveKeys = $sensitiveTargets['keys'];
        $sensitiveAttributes = $sensitiveTargets['attributes'];

        $fields = [];

        foreach ($visibleColumns as $column) {
            if (! $column->isConditionallyFormattable()) {
                continue;
            }

            $key = $column->getKey();

            if (isset($sensitiveKeys[$key]) || self::isSensitiveAlias($column, $sensitiveAttributes)) {
                continue;
            }

            $component = $column->getComponent();
            $type = self::inferFieldType($column, $component);

            if ($type === null) {
                continue;
            }

            $entry = [
                'key' => $key,
                'label' => $column->getLabel(),
                'type' => $type,
                'operators' => self::LITERAL_OPERATORS_BY_TYPE[$type],
                'column_compare_operators' => $allowColumnComparison
                    ? self::COLUMN_COMPARE_OPERATORS_BY_TYPE[$type]
                    : [],
            ];

            if ($type === 'enum') {
                $options = self::extractEnumOptions($component, $effectiveRequest);

                if ($options !== []) {
                    $entry['options'] = $options;
                }
            }

            if ($type === 'number' && $component instanceof MoneyCell && $component->isInCents()) {
                $exponent = Iso4217::exponent($component->getCurrency());
                $multiplier = (int) (10 ** $exponent);

                if ($multiplier > 1) {
                    $entry['multiplier'] = $multiplier;
                }
            }

            $fields[] = $entry;
        }

        return $fields;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return array<string, array<string, mixed>>
     */
    public static function indexByKey(
        array $visibleColumns,
        ?TableBuilder $builder = null,
        ?Request $request = null,
        bool $allowColumnComparison = true,
    ): array {
        $indexed = [];

        foreach (self::resolve($visibleColumns, $builder, $request, $allowColumnComparison) as $field) {
            $indexed[(string) $field['key']] = $field;
        }

        return $indexed;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    private static function collectSensitiveTargets(array $visibleColumns, ?TableBuilder $builder): array
    {
        if ($builder !== null) {
            return TableQueryEngine::resolveSensitiveColumnTargets($builder);
        }

        $keys = [];
        $attributes = [];

        foreach ($visibleColumns as $col) {
            if ($col->isSensitive()) {
                $keys[$col->getKey()] = true;
                $attributes[$col->getKey()] = true;
                $attributes[$col->getAttribute()] = true;

                if ($col->getJsonPath() !== null) {
                    $attributes[(string) $col->getJsonPath()] = true;
                }
            }
        }

        return [
            'keys' => $keys,
            'attributes' => $attributes,
        ];
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array<string, true>  $sensitiveAttributes
     */
    private static function isSensitiveAlias(Column $column, array $sensitiveAttributes): bool
    {
        if ($sensitiveAttributes === []) {
            return false;
        }

        $attr = $column->getAttribute();
        $jsonPath = $column->getJsonPath();

        if (
            TableQueryEngine::matchesSensitiveTarget($column->getKey(), $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($attr, $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveAttributes)
        ) {
            return true;
        }

        if (str_contains($attr, '->')) {
            return TableQueryEngine::matchesSensitiveTarget(str_replace('->', '.', $attr), $sensitiveAttributes);
        }

        return false;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  CellComponent<mixed>  $component
     */
    private static function inferFieldType(Column $column, CellComponent $component): ?string
    {
        if (
            $column->isSensitive()
            || $component instanceof MaskedTextCell
            || $component instanceof TagListCell
            || ($component instanceof SelectCell && $component->isMultiple())
        ) {
            return null;
        }

        if ($component instanceof NumberCell) {
            return 'number';
        }

        if ($component instanceof DateCell) {
            return 'date';
        }

        if ($component instanceof BooleanCell) {
            return 'boolean';
        }

        if ($component instanceof BadgeCell) {
            return 'enum';
        }

        if ($component instanceof TextCell) {
            return 'text';
        }

        if ($column instanceof NumberColumn) {
            return 'number';
        }

        if ($column instanceof DateColumn) {
            return 'date';
        }

        if ($column instanceof BooleanColumn) {
            return 'boolean';
        }

        if ($column instanceof BadgeColumn) {
            return 'enum';
        }

        return 'text';
    }

    /**
     * @param  CellComponent<mixed>  $component
     * @return list<array{value: string, label: string, tone?: string}>
     */
    private static function extractEnumOptions(CellComponent $component, Request $request): array
    {
        $props = $component->schemaProps($request);
        $colors = is_array($props['colors'] ?? null) ? $props['colors'] : [];
        $labels = is_array($props['labels'] ?? null) ? $props['labels'] : [];

        if ($component instanceof SelectCell && is_array($props['options'] ?? null) && $props['options'] !== []) {
            $options = [];

            foreach ($props['options'] as $rawOption) {
                if (! is_array($rawOption) || ! isset($rawOption['value'])) {
                    continue;
                }

                $value = (string) $rawOption['value'];
                $label = isset($labels[$value]) && is_string($labels[$value]) && $labels[$value] !== ''
                    ? $labels[$value]
                    : (string) ($rawOption['label'] ?? Str::headline($value));
                $tone = $colors[$value] ?? $rawOption['tone'] ?? null;

                $entry = [
                    'value' => $value,
                    'label' => $label,
                ];

                if (is_string($tone) && in_array($tone, ConditionalFormattingStyle::TONES, true)) {
                    $entry['tone'] = $tone;
                }

                $options[] = $entry;
            }

            return $options;
        }

        $seen = [];
        $orderedKeys = [];

        foreach (array_keys($labels) as $k) {
            $strKey = (string) $k;

            if (! isset($seen[$strKey])) {
                $seen[$strKey] = true;
                $orderedKeys[] = $k;
            }
        }

        foreach (array_keys($colors) as $k) {
            $strKey = (string) $k;

            if (! isset($seen[$strKey])) {
                $seen[$strKey] = true;
                $orderedKeys[] = $k;
            }
        }

        $options = [];

        foreach ($orderedKeys as $rawKey) {
            $value = (string) $rawKey;
            $label = isset($labels[$rawKey]) && is_string($labels[$rawKey]) && $labels[$rawKey] !== ''
                ? $labels[$rawKey]
                : Str::headline($value);
            $tone = $colors[$rawKey] ?? null;

            $entry = [
                'value' => $value,
                'label' => $label,
            ];

            if (is_string($tone) && in_array($tone, ConditionalFormattingStyle::TONES, true)) {
                $entry['tone'] = $tone;
            }

            $options[] = $entry;
        }

        return $options;
    }
}
