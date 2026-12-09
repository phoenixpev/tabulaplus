<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Shared state-patch sanitization, iterative validation, prototype-pollution protection,
 * and preview chip formatting helpers for AI Query and What-If Simulation validators.
 *
 * @internal
 */
final class AiStatePatchHelper
{
    public static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (self::isPrototypePollutionKey($key)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reject prototype-pollution keys anywhere in untrusted client request arrays.
     *
     * @param  array<mixed>  $data
     */
    public static function assertNoPrototypePollution(array $data, string $field = 'state'): void
    {
        if (self::hasPrototypePollutionKeys($data)) {
            throw ValidationException::withMessages([
                $field => ['Invalid prototype key in request payload.'],
            ]);
        }
    }

    public static function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    public static function sanitizeText(string $text, int $maxLength): string
    {
        return mb_substr(trim(self::stripControlBytes($text)), 0, $maxLength);
    }

    /**
     * @param  list<mixed>  $ambiguities
     * @return list<string>
     */
    public static function sanitizeAmbiguities(array $ambiguities): array
    {
        $cleaned = [];

        foreach ($ambiguities as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = self::sanitizeText((string) $item, 240);

            if ($text !== '') {
                $cleaned[] = $text;
            }

            if (count($cleaned) >= 10) {
                break;
            }
        }

        return $cleaned;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string>
     */
    public static function mapLabels(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            if (is_string($item['key'] ?? null)) {
                $map[$item['key']] = is_string($item['label'] ?? null) ? $item['label'] : $item['key'];
            }
        }

        return $map;
    }

    /**
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, true>>}
     */
    public static function indexSchemaFilters(AiTableSchema $schema): array
    {
        $filtersByKey = [];
        $qbAllowedFields = [];

        foreach ($schema->filters as $filterSchema) {
            $fKey = is_string($filterSchema['key'] ?? null) ? $filterSchema['key'] : '';

            if ($fKey === '') {
                continue;
            }

            $filtersByKey[$fKey] = $filterSchema;

            if (($filterSchema['type'] ?? null) === 'query_builder' && is_array($filterSchema['fields'] ?? null)) {
                $allowed = [];

                foreach ($filterSchema['fields'] as $fieldSchema) {
                    if (is_array($fieldSchema) && is_string($fieldSchema['key'] ?? null)) {
                        $allowed[$fieldSchema['key']] = true;
                    }
                }

                $qbAllowedFields[$fKey] = $allowed;
            }
        }

        return [$filtersByKey, $qbAllowedFields];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $allowedFieldKeys
     */
    public static function queryBuilderNodeHasDisallowedField(array $node, array $allowedFieldKeys): bool
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if (self::queryBuilderNodeHasDisallowedField($child, $allowedFieldKeys)) {
                    return true;
                }

                continue;
            }

            $fieldKey = $child['field'] ?? null;

            if (! is_string($fieldKey) || ! isset($allowedFieldKeys[$fieldKey])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guard TrashedFilter scope overrides so an affected subset can never widen past base SoftDeletingScope.
     */
    public static function isNonWideningTrashedTransition(mixed $baseVal, mixed $patchVal): bool
    {
        if (! is_string($patchVal) || $patchVal === '') {
            return true;
        }

        $base = is_string($baseVal) ? trim($baseVal) : '';

        if ($base === 'with') {
            return in_array($patchVal, ['with', 'only'], true);
        }

        if ($base === 'only') {
            return $patchVal === 'only';
        }

        return false;
    }

    /**
     * @param  array<mixed>  $values
     * @param  array<string, string>  $presetLabels
     * @param  list<string>  $droppedFields
     * @return list<string>
     */
    public static function sanitizePresetList(array $values, array $presetLabels, array &$droppedFields): array
    {
        $validPresets = [];

        foreach ($values as $presetKey) {
            if (! is_string($presetKey) || ! isset($presetLabels[$presetKey])) {
                $suffix = is_scalar($presetKey) && (string) $presetKey !== '' ? '.'.(string) $presetKey : '';
                $droppedFields[] = "filter_presets{$suffix}";

                continue;
            }

            $validPresets[] = $presetKey;
        }

        return array_values(array_unique($validPresets));
    }

    /**
     * @param  list<string>  $droppedFields
     */
    public static function sanitizeDateValue(string $key, mixed $value, array &$droppedFields): ?string
    {
        if (! is_string($value)) {
            $droppedFields[] = $key;

            return null;
        }

        $trimmedDate = trim(self::stripControlBytes($value));

        if ($trimmedDate === '') {
            $droppedFields[] = $key;

            return null;
        }

        if ($key === 'date_period') {
            $lower = strtolower($trimmedDate);

            if (! in_array($lower, DateWindowResolver::PERIODS, true)) {
                $droppedFields[] = 'date_period';

                return null;
            }

            return $lower;
        }

        return $trimmedDate;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     * @param  list<string>  $allowedKeys
     * @return array<string, mixed>
     */
    public static function sanitizeBaseState(
        TableRequestValidator $requestValidator,
        AbstractTable $table,
        TableConfig $config,
        array $rawState,
        Request $request,
        array $allowedKeys,
    ): array {
        $filtered = [];

        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $rawState)) {
                $filtered[$key] = $rawState[$key];
            }
        }

        if ($filtered === []) {
            return [];
        }

        try {
            $validated = $requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $filtered,
                $request,
            );

            $arr = $validated->toArray();
            $sanitized = [];

            foreach ($allowedKeys as $key) {
                if (array_key_exists($key, $arr)) {
                    $sanitized[$key] = $arr[$key];
                }
            }

            return $sanitized;
        } catch (ValidationException) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public static function mergePatchOntoBase(array $baseState, array $patch, string $mergeMode = 'merge'): array
    {
        if ($mergeMode === 'replace') {
            $candidate = $patch;
            $candidate['page'] = 1;
            $candidate['cursor'] = null;

            return $candidate;
        }

        $candidate = $baseState;

        foreach ($patch as $key => $value) {
            if ($key === 'filters' && is_array($value)) {
                $baseFilters = is_array($candidate['filters'] ?? null) ? $candidate['filters'] : [];
                $mergedFilters = array_merge($baseFilters, $value);

                foreach ($mergedFilters as $fKey => $fVal) {
                    if ($fVal === null || $fVal === '' || $fVal === []) {
                        unset($mergedFilters[$fKey]);
                    }
                }

                $candidate['filters'] = $mergedFilters;

                continue;
            }

            if ($key === 'filter_presets' && is_array($value)) {
                $basePresets = is_array($candidate['filter_presets'] ?? null) ? $candidate['filter_presets'] : [];
                $candidate['filter_presets'] = array_values(array_unique(array_merge($basePresets, $value)));

                continue;
            }

            $candidate[$key] = $value;
        }

        $candidate['page'] = 1;
        $candidate['cursor'] = null;

        return $candidate;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $baseState
     * @param  array<string, mixed>  $patch
     * @param  list<string>  $droppedFields
     */
    public static function validatePatchIteratively(
        TableRequestValidator $requestValidator,
        AbstractTable $table,
        TableConfig $strictConfig,
        array $baseState,
        array &$patch,
        string $mergeMode,
        Request $request,
        array &$droppedFields,
    ): ?TableQueryState {
        for ($attempt = 0; $attempt < 40; $attempt++) {
            if ($patch === []) {
                return null;
            }

            $candidate = self::mergePatchOntoBase($baseState, $patch, $mergeMode);

            try {
                return $requestValidator->validateQueryStateArray($table, $strictConfig, $candidate, $request);
            } catch (ValidationException $e) {
                $changed = self::stripFailingFields($patch, $baseState, $e->errors(), $droppedFields);

                if (! $changed) {
                    foreach (array_keys($patch) as $remainingKey) {
                        $droppedFields[] = $remainingKey;
                    }
                    $patch = [];

                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Strip failing fields from the AI patch (or base state) so valid sibling fields survive.
     *
     * Specific field errors (e.g. filters.currency, sort.1, search) run first; aggregate collection
     * errors (e.g. maxFilterCount on "filters" or maxItems on "sort") only run when no specific
     * error was stripped in that round so an invalid sibling never evicts a valid filter or sort.
     *
     * @param  array<string, mixed>  $patch
     * @param  array<string, mixed>  $baseState
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $droppedFields
     */
    public static function stripFailingFields(array &$patch, array &$baseState, array $errors, array &$droppedFields): bool
    {
        $changed = false;
        $aggregateErrors = [];

        foreach (array_keys($errors) as $errorKey) {
            if (in_array($errorKey, ['filters', 'sort', 'filter_presets'], true)) {
                $aggregateErrors[] = $errorKey;

                continue;
            }

            if (preg_match('/^filters\.([^.]+)/', $errorKey, $matches) === 1) {
                $fKey = $matches[1];

                if (isset($patch['filters']) && is_array($patch['filters']) && array_key_exists($fKey, $patch['filters'])) {
                    unset($patch['filters'][$fKey]);
                    $droppedFields[] = "filters.{$fKey}";
                    $changed = true;

                    if ($patch['filters'] === []) {
                        unset($patch['filters']);
                    }

                    continue;
                }

                if (isset($baseState['filters']) && is_array($baseState['filters']) && array_key_exists($fKey, $baseState['filters'])) {
                    unset($baseState['filters'][$fKey]);
                    $changed = true;
                }

                continue;
            }

            if (preg_match('/^sort\.(\d+)/', $errorKey, $matches) === 1) {
                $idx = (int) $matches[1];

                if (isset($patch['sort']) && is_array($patch['sort']) && isset($patch['sort'][$idx])) {
                    $col = is_array($patch['sort'][$idx]) ? ($patch['sort'][$idx]['column'] ?? null) : null;
                    unset($patch['sort'][$idx]);
                    $patch['sort'] = array_values($patch['sort']);
                    $droppedFields[] = is_string($col) && $col !== '' ? "sort.{$col}" : 'sort';
                    $changed = true;

                    if ($patch['sort'] === []) {
                        unset($patch['sort']);
                    }

                    continue;
                }

                if (isset($baseState['sort']) && is_array($baseState['sort']) && isset($baseState['sort'][$idx])) {
                    unset($baseState['sort'][$idx]);
                    $baseState['sort'] = array_values($baseState['sort']);
                    $changed = true;

                    if ($baseState['sort'] === []) {
                        unset($baseState['sort']);
                    }
                }

                continue;
            }

            if (preg_match('/^filter_presets\.(\d+)/', $errorKey, $matches) === 1) {
                $idx = (int) $matches[1];

                if (isset($patch['filter_presets']) && is_array($patch['filter_presets']) && isset($patch['filter_presets'][$idx])) {
                    $preset = $patch['filter_presets'][$idx];
                    unset($patch['filter_presets'][$idx]);
                    $patch['filter_presets'] = array_values($patch['filter_presets']);
                    $droppedFields[] = is_string($preset) && $preset !== '' ? "filter_presets.{$preset}" : 'filter_presets';
                    $changed = true;

                    if ($patch['filter_presets'] === []) {
                        unset($patch['filter_presets']);
                    }

                    continue;
                }

                if (isset($baseState['filter_presets']) && is_array($baseState['filter_presets']) && isset($baseState['filter_presets'][$idx])) {
                    unset($baseState['filter_presets'][$idx]);
                    $baseState['filter_presets'] = array_values($baseState['filter_presets']);
                    $changed = true;

                    if ($baseState['filter_presets'] === []) {
                        unset($baseState['filter_presets']);
                    }
                }

                continue;
            }

            $rootKey = explode('.', $errorKey)[0];

            if (array_key_exists($rootKey, $patch)) {
                unset($patch[$rootKey]);
                $droppedFields[] = $rootKey;
                $changed = true;

                continue;
            }

            if (array_key_exists($rootKey, $baseState)) {
                unset($baseState[$rootKey]);
                $changed = true;
            }
        }

        if ($changed) {
            return true;
        }

        foreach ($aggregateErrors as $errorKey) {
            if ($errorKey === 'filters') {
                if (isset($patch['filters']) && is_array($patch['filters']) && $patch['filters'] !== []) {
                    $lastKey = (string) array_key_last($patch['filters']);
                    unset($patch['filters'][$lastKey]);
                    $droppedFields[] = "filters.{$lastKey}";
                    $changed = true;

                    if ($patch['filters'] === []) {
                        unset($patch['filters']);
                    }

                    continue;
                }

                if (isset($baseState['filters']) && is_array($baseState['filters']) && $baseState['filters'] !== []) {
                    $baseLastKey = (string) array_key_last($baseState['filters']);
                    unset($baseState['filters'][$baseLastKey]);
                    $changed = true;

                    continue;
                }
            }

            if ($errorKey === 'sort') {
                if (isset($patch['sort']) && is_array($patch['sort']) && $patch['sort'] !== []) {
                    if (count($patch['sort']) > 1) {
                        $removed = array_pop($patch['sort']);
                        $col = is_array($removed) ? ($removed['column'] ?? null) : null;
                        $droppedFields[] = is_string($col) && $col !== '' ? "sort.{$col}" : 'sort';
                    } else {
                        unset($patch['sort']);
                        $droppedFields[] = 'sort';
                    }
                    $changed = true;

                    continue;
                }

                if (isset($baseState['sort']) && is_array($baseState['sort']) && $baseState['sort'] !== []) {
                    array_pop($baseState['sort']);
                    $changed = true;

                    if ($baseState['sort'] === []) {
                        unset($baseState['sort']);
                    }

                    continue;
                }
            }

            if ($errorKey === 'filter_presets') {
                if (isset($patch['filter_presets']) && is_array($patch['filter_presets']) && $patch['filter_presets'] !== []) {
                    $removed = array_pop($patch['filter_presets']);
                    $droppedFields[] = is_string($removed) && $removed !== '' ? "filter_presets.{$removed}" : 'filter_presets';
                    $changed = true;

                    if ($patch['filter_presets'] === []) {
                        unset($patch['filter_presets']);
                    }
                } elseif (isset($baseState['filter_presets']) && is_array($baseState['filter_presets']) && $baseState['filter_presets'] !== []) {
                    array_pop($baseState['filter_presets']);
                    $changed = true;

                    if ($baseState['filter_presets'] === []) {
                        unset($baseState['filter_presets']);
                    }
                }
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, string>  $colLabels
     * @param  array<string, string>  $tabLabels
     * @param  array<string, string>  $presetLabels
     * @param  array<string, string>  $groupLabels
     * @param  array<string, string>  $modeLabels
     * @return list<array{type: string, key: string, label: string, value_label: string}>
     */
    public static function buildAppliedChips(
        array $patch,
        array $filtersByKey,
        array $colLabels = [],
        array $tabLabels = [],
        array $presetLabels = [],
        array $groupLabels = [],
        array $modeLabels = [],
    ): array {
        $chips = [];

        if (array_key_exists('search', $patch)) {
            $chips[] = [
                'type' => 'search',
                'key' => 'search',
                'label' => 'Search',
                'value_label' => is_string($patch['search']) && $patch['search'] !== '' ? $patch['search'] : 'Cleared',
            ];
        }

        if (isset($patch['filters']) && is_array($patch['filters'])) {
            foreach ($patch['filters'] as $filterKey => $filterValue) {
                $schema = $filtersByKey[$filterKey] ?? [];
                $label = is_string($schema['label'] ?? null) ? $schema['label'] : Str::headline((string) $filterKey);
                $chips[] = [
                    'type' => 'filter',
                    'key' => (string) $filterKey,
                    'label' => $label,
                    'value_label' => self::formatFilterChipValue($schema, $filterValue),
                ];
            }
        }

        if (isset($patch['sort']) && is_array($patch['sort'])) {
            foreach ($patch['sort'] as $clause) {
                if (! is_array($clause) || ! is_string($clause['column'] ?? null)) {
                    continue;
                }

                $col = $clause['column'];
                $dir = strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'Desc' : 'Asc';
                $chips[] = [
                    'type' => 'sort',
                    'key' => $col,
                    'label' => $colLabels[$col] ?? Str::headline($col),
                    'value_label' => $dir,
                ];
            }
        }

        if (array_key_exists('tab', $patch)) {
            $tabKey = is_string($patch['tab']) ? $patch['tab'] : '';
            $chips[] = [
                'type' => 'tab',
                'key' => $tabKey !== '' ? $tabKey : 'default',
                'label' => 'Tab',
                'value_label' => $tabKey !== '' ? ($tabLabels[$tabKey] ?? Str::headline($tabKey)) : 'Cleared',
            ];
        }

        if (isset($patch['filter_presets']) && is_array($patch['filter_presets'])) {
            foreach ($patch['filter_presets'] as $presetKey) {
                if (! is_string($presetKey)) {
                    continue;
                }

                $chips[] = [
                    'type' => 'preset',
                    'key' => $presetKey,
                    'label' => 'Preset',
                    'value_label' => $presetLabels[$presetKey] ?? Str::headline($presetKey),
                ];
            }
        }

        if (array_key_exists('group_by', $patch)) {
            $groupKey = is_string($patch['group_by']) ? $patch['group_by'] : '';
            $chips[] = [
                'type' => 'group_by',
                'key' => $groupKey !== '' ? $groupKey : 'none',
                'label' => 'Group by',
                'value_label' => $groupKey !== '' ? ($groupLabels[$groupKey] ?? Str::headline($groupKey)) : 'Cleared',
            ];
        }

        if (isset($patch['mode']) && is_string($patch['mode'])) {
            $modeKey = $patch['mode'];
            $chips[] = [
                'type' => 'mode',
                'key' => $modeKey,
                'label' => 'View',
                'value_label' => $modeLabels[$modeKey] ?? Str::headline($modeKey),
            ];
        }

        if (array_key_exists('date_start', $patch) || array_key_exists('date_end', $patch) || array_key_exists('date_period', $patch)) {
            $parts = [];

            if (is_string($patch['date_period'] ?? null) && $patch['date_period'] !== '') {
                $parts[] = ucfirst($patch['date_period']);
            }

            if (is_string($patch['date_start'] ?? null) || is_string($patch['date_end'] ?? null)) {
                $parts[] = sprintf('%s to %s', (string) ($patch['date_start'] ?? '...'), (string) ($patch['date_end'] ?? '...'));
            }

            $chips[] = [
                'type' => 'date_window',
                'key' => 'date_window',
                'label' => 'Date window',
                'value_label' => $parts !== [] ? implode(' · ', $parts) : 'Cleared',
            ];
        }

        return $chips;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public static function formatFilterChipValue(array $schema, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return 'Cleared';
        }

        $type = (string) ($schema['type'] ?? '');

        if ($type === 'boolean') {
            return (bool) $value ? 'Yes' : 'No';
        }

        if (in_array($type, ['select', 'multi_select', 'trashed'], true)) {
            $optionMap = [];

            foreach (is_array($schema['options'] ?? null) ? $schema['options'] : [] as $opt) {
                if (is_array($opt) && isset($opt['value'])) {
                    $optionMap[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
                }
            }

            if (is_array($value)) {
                $labels = array_map(
                    static fn (mixed $v): string => $optionMap[(string) $v] ?? (string) $v,
                    $value,
                );

                return implode(', ', $labels);
            }

            $scalar = (string) $value;

            return $optionMap[$scalar] ?? $scalar;
        }

        if ($type === 'number_range' && is_array($value)) {
            $min = $value['min'] ?? null;
            $max = $value['max'] ?? null;

            if ($min !== null && $max !== null) {
                return "{$min} – {$max}";
            }

            if ($min !== null) {
                return ">= {$min}";
            }

            if ($max !== null) {
                return "<= {$max}";
            }
        }

        if ($type === 'date_range' && is_array($value)) {
            if (is_string($value['preset'] ?? null) && $value['preset'] !== '') {
                return Str::headline($value['preset']);
            }

            $from = is_string($value['from'] ?? null) ? $value['from'] : '...';
            $to = is_string($value['to'] ?? null) ? $value['to'] : '...';

            return "{$from} – {$to}";
        }

        if ($type === 'has_relation' && is_array($value)) {
            return sprintf('%s %s', (string) ($value['op'] ?? ''), (string) ($value['count'] ?? ''));
        }

        if ($type === 'query_builder' && is_array($value)) {
            $count = self::countQueryBuilderLeaves($value);

            return $count === 1 ? '1 rule' : "{$count} rules";
        }

        if (is_scalar($value)) {
            return mb_substr((string) $value, 0, 80);
        }

        $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return is_string($encoded) ? mb_substr($encoded, 0, 80) : '';
    }

    /**
     * @param  array<string, mixed>  $node
     */
    public static function countQueryBuilderLeaves(array $node): int
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return 0;
        }

        $count = 0;

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child)) {
                $count += self::countQueryBuilderLeaves($child);
            } else {
                $count++;
            }
        }

        return $count;
    }
}
