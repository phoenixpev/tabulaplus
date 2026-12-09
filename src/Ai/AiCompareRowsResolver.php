<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiCompareRowsPreviewItem;
use Tabula\Ai\DTO\AiCompareRowsProposal;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\PaginationMode;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless live resolver executing validated comparison rules strictly through $table->query()
 * (TableQueryEngine) and serializing redacted TableRow payloads with HMAC-SIV tb1_ keys.
 */
final class AiCompareRowsResolver
{
    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly ?TableRequestValidator $requestValidator = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiCompareRowsSettings $settings,
        AiCompareRowsRule $rule,
        Request $request,
        ?TableBuilder $builder = null,
    ): AiCompareRowsProposal {
        $builder ??= TableBuilder::resolve($table, $config, $request);

        $execConfig = (clone $config)
            ->paginationMode(PaginationMode::Simple)
            ->virtualize(false);

        $baseValidated = $this->resolveBaseQueryState($table, $execConfig, $rule, $request);

        if ($rule->searchTerms !== []) {
            [$resolvedModels, $termForModelIndex, $resolutionNotes, $hasMoreMatches] = $this->resolveNamedTerms(
                table: $table,
                config: $config,
                execConfig: $execConfig,
                baseValidated: $baseValidated,
                rule: $rule,
                request: $request,
            );
        } else {
            [$resolvedModels, $hasMoreMatches] = $this->resolveRankedQuery(
                table: $table,
                execConfig: $execConfig,
                baseValidated: $baseValidated,
                rule: $rule,
                request: $request,
            );
            $termForModelIndex = [];
            $resolutionNotes = [];
        }

        $matchedCount = count($resolvedModels);

        if ($matchedCount < $rule->minRows) {
            return new AiCompareRowsProposal(
                status: 'insufficient_rows',
                rule: $rule,
                rows: [],
                matchedCount: $matchedCount,
                hasMoreMatches: false,
                compareColumns: $settings->compareColumns,
                resolutionNotes: $resolutionNotes,
                error: $this->formatInsufficientRowsError($matchedCount, $rule->minRows),
            );
        }

        $serializationState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: max(1, $matchedCount),
            sort: $baseValidated->sort,
            search: $baseValidated->search,
            filters: $baseValidated->filters,
            tab: $baseValidated->tab,
            filterPresets: $baseValidated->filterPresets,
            groupBy: null,
            view: null,
            mode: 'table',
            now: $baseValidated->now,
            timezone: $baseValidated->timezone,
            dateStart: $baseValidated->dateStart,
            dateEnd: $baseValidated->dateEnd,
            datePeriod: $baseValidated->datePeriod,
        );

        $serializedRows = $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $serializationState,
            models: $resolvedModels,
            request: $request,
            builder: $builder,
        );

        $previewColumns = $this->resolveSafePreviewColumns($builder, $aiConfig, $settings, $request);
        $primaryColumn = $previewColumns[0] ?? null;
        $summaryColumns = array_slice($previewColumns, 1, 3);

        $items = [];

        foreach ($serializedRows as $idx => $serializedRow) {
            $primaryRaw = $primaryColumn !== null
                ? $this->formatPreviewCellValue($primaryColumn, $serializedRow, $baseValidated->timezone, $request, 120)
                : '';
            $primaryLabel = $primaryRaw !== ''
                ? $primaryRaw
                : trans('tabula::tabula.ai.compare_rows_row_fallback', ['number' => $idx + 1]);

            $summaryCells = [];

            foreach ($summaryColumns as $summaryColumn) {
                $formatted = $this->formatPreviewCellValue($summaryColumn, $serializedRow, $baseValidated->timezone, $request, 80);

                if ($formatted === '') {
                    continue;
                }

                $summaryCells[] = [
                    'key' => $summaryColumn->getKey(),
                    'label' => $summaryColumn->getLabel(),
                    'value' => $formatted,
                ];
            }

            $items[] = new AiCompareRowsPreviewItem(
                key: (string) ($serializedRow['_key'] ?? ''),
                primaryLabel: $primaryLabel,
                summaryCells: $summaryCells,
                row: $serializedRow,
                matchedTerm: $termForModelIndex[$idx] ?? null,
            );
        }

        return new AiCompareRowsProposal(
            status: 'ready',
            rule: $rule,
            rows: $items,
            matchedCount: count($items),
            hasMoreMatches: $hasMoreMatches,
            compareColumns: $settings->compareColumns,
            resolutionNotes: $resolutionNotes,
            error: null,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveBaseQueryState(
        AbstractTable $table,
        TableConfig $execConfig,
        AiCompareRowsRule $rule,
        Request $request,
    ): TableQueryState {
        $input = [];

        if ($rule->filterState !== []) {
            $input['filters'] = $rule->filterState;
        }

        if ($rule->search !== null && $rule->search !== '') {
            $input['search'] = $rule->search;
        }

        if ($rule->sort !== []) {
            $input['sort'] = $rule->sort;
        }

        if ($rule->tab !== null && $rule->tab !== '') {
            $input['tab'] = $rule->tab;
        }

        if ($rule->filterPresets !== []) {
            $input['filter_presets'] = $rule->filterPresets;
        }

        if ($rule->dateStart !== null) {
            $input['date_start'] = $rule->dateStart;
        }

        if ($rule->dateEnd !== null) {
            $input['date_end'] = $rule->dateEnd;
        }

        if ($rule->datePeriod !== null) {
            $input['date_period'] = $rule->datePeriod;
        }

        $validator = $this->requestValidator ?? new TableRequestValidator;

        return $validator->validateQueryStateArray(
            $table,
            (clone $execConfig)->strictApiValidation(false),
            $input,
            $request,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: list<mixed>, 1: array<int, string>, 2: list<string>, 3: bool}
     */
    private function resolveNamedTerms(
        AbstractTable $table,
        TableConfig $config,
        TableConfig $execConfig,
        TableQueryState $baseValidated,
        AiCompareRowsRule $rule,
        Request $request,
    ): array {
        $resolvedModels = [];
        $seenRawKeys = [];
        $termForModelIndex = [];
        $resolutionNotes = [];
        $hasMoreMatches = false;
        $rowKeyColumn = $config->getRowKey();

        $termsToRun = array_slice($rule->searchTerms, 0, max(1, $rule->maxRows));
        $totalTerms = count($termsToRun);

        foreach ($termsToRun as $termIndex => $term) {
            $termState = new TableQueryState(
                page: 1,
                cursor: null,
                perPage: 2,
                sort: $baseValidated->sort,
                search: $term,
                filters: $baseValidated->filters,
                tab: $baseValidated->tab,
                filterPresets: $baseValidated->filterPresets,
                groupBy: null,
                view: null,
                mode: 'table',
                now: $baseValidated->now,
                timezone: $baseValidated->timezone,
                dateStart: $baseValidated->dateStart,
                dateEnd: $baseValidated->dateEnd,
                datePeriod: $baseValidated->datePeriod,
            );

            $execution = $this->engine->execute($table, $execConfig, $termState, $request, [
                'endpoint' => 'ai_compare_rows',
                'include_counts' => false,
                'include_summaries' => false,
                'include_groups' => false,
                'include_charts' => false,
            ]);

            $termModels = $execution->result->rows->values()->all();

            if ($termModels === []) {
                $resolutionNotes[] = "No authorized row matched '{$term}'.";

                continue;
            }

            if (count($termModels) > 1 || $execution->result->hasMore) {
                $hasMoreMatches = true;
                $resolutionNotes[] = "Multiple rows matched '{$term}'; selected the top match.";
            }

            $pickedModel = null;
            $pickedDedupKey = null;

            foreach ($termModels as $candidate) {
                $rawKey = data_get($candidate, $rowKeyColumn);
                $dedupKey = (is_int($rawKey) || is_string($rawKey)) && $rawKey !== ''
                    ? (is_int($rawKey) ? 'i:'.$rawKey : 's:'.$rawKey)
                    : (is_object($candidate) ? 'o:'.spl_object_id($candidate) : null);

                if ($dedupKey !== null && isset($seenRawKeys[$dedupKey])) {
                    continue;
                }

                $pickedModel = $candidate;
                $pickedDedupKey = $dedupKey;

                break;
            }

            if ($pickedModel === null) {
                continue;
            }

            if ($pickedDedupKey !== null) {
                $seenRawKeys[$pickedDedupKey] = true;
            }

            $termForModelIndex[count($resolvedModels)] = $term;
            $resolvedModels[] = $pickedModel;

            if (count($resolvedModels) >= $rule->limit) {
                if ($termIndex < $totalTerms - 1) {
                    $hasMoreMatches = true;
                }

                break;
            }
        }

        return [$resolvedModels, $termForModelIndex, $resolutionNotes, $hasMoreMatches];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: list<mixed>, 1: bool}
     */
    private function resolveRankedQuery(
        AbstractTable $table,
        TableConfig $execConfig,
        TableQueryState $baseValidated,
        AiCompareRowsRule $rule,
        Request $request,
    ): array {
        $queryState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: max(1, $rule->limit),
            sort: $baseValidated->sort,
            search: $baseValidated->search,
            filters: $baseValidated->filters,
            tab: $baseValidated->tab,
            filterPresets: $baseValidated->filterPresets,
            groupBy: null,
            view: null,
            mode: 'table',
            now: $baseValidated->now,
            timezone: $baseValidated->timezone,
            dateStart: $baseValidated->dateStart,
            dateEnd: $baseValidated->dateEnd,
            datePeriod: $baseValidated->datePeriod,
        );

        $execution = $this->engine->execute($table, $execConfig, $queryState, $request, [
            'endpoint' => 'ai_compare_rows',
            'include_counts' => false,
            'include_summaries' => false,
            'include_groups' => false,
            'include_charts' => false,
        ]);

        $resolvedModels = array_slice($execution->result->rows->values()->all(), 0, $rule->limit);

        return [$resolvedModels, $execution->result->hasMore];
    }

    /**
     * @return list<Column<mixed>>
     */
    private function resolveSafePreviewColumns(
        TableBuilder $builder,
        AiConfig $aiConfig,
        AiCompareRowsSettings $settings,
        Request $request,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $allowedCompare = $settings->compareColumns !== null ? array_flip($settings->compareColumns) : null;

        $safeByKey = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();

            if ($colKey === '' || str_starts_with($colKey, '_')) {
                continue;
            }

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || ($column->getJsonPath() !== null && TableQueryEngine::matchesSensitiveTarget((string) $column->getJsonPath(), $sensitiveAttributes))) {
                continue;
            }

            if ($allowedCompare !== null && ! isset($allowedCompare[$colKey])) {
                continue;
            }

            $safeByKey[$colKey] = $column;
        }

        $configured = $aiConfig->getCompareRowSummaryColumns();

        if ($configured !== null) {
            $ordered = [];

            foreach ($configured as $key) {
                if (isset($safeByKey[$key])) {
                    $ordered[] = $safeByKey[$key];
                }
            }

            if ($ordered !== []) {
                return $ordered;
            }
        }

        return array_slice(array_values($safeByKey), 0, 4);
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array<string, mixed>  $serializedRow
     */
    private function formatPreviewCellValue(
        Column $column,
        array $serializedRow,
        string $timezone,
        Request $request,
        int $maxLength,
    ): string {
        $colKey = $column->getKey();
        $cells = is_array($serializedRow['cells'] ?? null) ? $serializedRow['cells'] : [];

        if (! array_key_exists($colKey, $cells)) {
            return '';
        }

        $rawValue = $cells[$colKey];

        if ($rawValue === null || $rawValue === '' || $rawValue === []) {
            return '';
        }

        $component = $column->getComponent();
        $componentName = $component->component();
        $rowProps = is_array($serializedRow['_component_props'][$colKey] ?? null)
            ? $serializedRow['_component_props'][$colKey]
            : [];
        $props = array_merge($component->schemaProps($request), $rowProps);

        $formatted = match ($componentName) {
            'tabula:money', 'tabula:editable-money' => $this->formatMoneyValue($rawValue, $props),
            'tabula:number', 'tabula:editable-number' => $this->formatNumberValue($rawValue, $props),
            'tabula:progress' => $this->formatProgressValue($rawValue, $props),
            'tabula:date', 'tabula:editable-date' => $this->formatDateValue($rawValue, $props, $timezone),
            'tabula:boolean', 'tabula:checkbox', 'tabula:toggle' => $this->formatBooleanValue($rawValue, $componentName, $props),
            'tabula:badge', 'tabula:select', 'tabula:status-dot' => $this->formatBadgeOrSelectValue($rawValue, $props),
            'tabula:tag-list' => $this->formatTagListValue($rawValue),
            default => $this->stringifyScalar($rawValue),
        };

        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $formatted));

        if ($clean === '') {
            return '';
        }

        return mb_substr($clean, 0, $maxLength);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function formatMoneyValue(mixed $rawValue, array $props): string
    {
        if (! is_numeric($rawValue)) {
            return $this->stringifyScalar($rawValue);
        }

        $currency = strtoupper(is_string($props['currency'] ?? null) && $props['currency'] !== '' ? $props['currency'] : 'USD');
        $inCents = ! isset($props['in_cents']) || (bool) $props['in_cents'];
        $minorUnits = match ($currency) {
            'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' => 0,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
            'CLF', 'UYW' => 4,
            default => 2,
        };

        $major = $inCents ? ((float) $rawValue) / (10 ** $minorUnits) : (float) $rawValue;
        $negative = $major < 0;
        $formatted = number_format(abs($major), $minorUnits, '.', ',');
        $symbol = match ($currency) {
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'JPY' => '¥',
            default => $currency.' ',
        };

        return ($negative ? '-' : '').$symbol.$formatted;
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function formatNumberValue(mixed $rawValue, array $props): string
    {
        if (! is_numeric($rawValue)) {
            return $this->stringifyScalar($rawValue);
        }

        $decimals = is_int($props['decimals'] ?? null) ? max(0, $props['decimals']) : 0;
        $prefix = is_string($props['prefix'] ?? null) ? $props['prefix'] : '';
        $suffix = is_string($props['suffix'] ?? null) ? $props['suffix'] : '';

        return $prefix.number_format((float) $rawValue, $decimals, '.', ',').$suffix;
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function formatProgressValue(mixed $rawValue, array $props): string
    {
        if (! is_numeric($rawValue)) {
            return $this->stringifyScalar($rawValue);
        }

        $numeric = (float) $rawValue;
        $decimals = is_int($props['decimals'] ?? null) ? max(0, $props['decimals']) : 0;

        if (($props['as_percentage'] ?? true) !== false) {
            $min = is_numeric($props['min'] ?? null) ? (float) $props['min'] : 0.0;
            $max = is_numeric($props['max'] ?? null) ? (float) $props['max'] : 100.0;
            $span = $max - $min;
            $pct = $span > 0 ? min(100.0, max(0.0, (($numeric - $min) / $span) * 100.0)) : 0.0;

            return number_format($pct, $decimals, '.', ',').'%';
        }

        return $this->formatNumberValue($rawValue, $props);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function formatDateValue(mixed $rawValue, array $props, string $defaultTimezone): string
    {
        $str = $this->stringifyScalar($rawValue);

        if ($str === '') {
            return '';
        }

        $tz = is_string($props['timezone'] ?? null) && $props['timezone'] !== '' ? $props['timezone'] : $defaultTimezone;
        $format = is_string($props['format'] ?? null) ? $props['format'] : 'date';

        try {
            $carbon = CarbonImmutable::parse($str)->setTimezone($tz);

            return $format === 'datetime'
                ? $carbon->format('Y-m-d H:i')
                : $carbon->format('Y-m-d');
        } catch (Throwable) {
            return $str;
        }
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function formatBooleanValue(mixed $rawValue, string $componentName, array $props): string
    {
        $isTruthy = is_bool($rawValue)
            ? $rawValue
            : (is_numeric($rawValue) ? ((float) $rawValue) !== 0.0 : in_array(strtolower(trim((string) $rawValue)), ['1', 'true', 'yes', 'on'], true));

        if ($componentName === 'tabula:toggle') {
            return $isTruthy
                ? (string) ($props['on_label'] ?? $props['true_label'] ?? 'On')
                : (string) ($props['off_label'] ?? $props['false_label'] ?? 'Off');
        }

        return $isTruthy
            ? (string) ($props['true_label'] ?? $props['on_label'] ?? 'Yes')
            : (string) ($props['false_label'] ?? $props['off_label'] ?? 'No');
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function formatBadgeOrSelectValue(mixed $rawValue, array $props): string
    {
        $rawKey = $this->stringifyScalar($rawValue);

        if ($rawKey === '') {
            return '';
        }

        if (is_array($props['labels'] ?? null) && array_key_exists($rawKey, $props['labels']) && is_string($props['labels'][$rawKey])) {
            return $props['labels'][$rawKey];
        }

        if (is_array($props['options'] ?? null)) {
            foreach ($props['options'] as $opt) {
                if (is_array($opt) && isset($opt['value']) && (string) $opt['value'] === $rawKey && is_string($opt['label'] ?? null)) {
                    return $opt['label'];
                }
            }
        }

        return $rawKey;
    }

    private function formatTagListValue(mixed $rawValue): string
    {
        if (! is_array($rawValue)) {
            return $this->stringifyScalar($rawValue);
        }

        $parts = [];

        foreach ($rawValue as $entry) {
            if (is_string($entry) && $entry !== '') {
                $parts[] = $entry;
            } elseif (is_array($entry)) {
                $label = $entry['label'] ?? $entry['value'] ?? null;

                if (is_scalar($label) && (string) $label !== '') {
                    $parts[] = (string) $label;
                }
            } elseif (is_scalar($entry) && (string) $entry !== '') {
                $parts[] = (string) $entry;
            }
        }

        return implode(', ', $parts);
    }

    private function stringifyScalar(mixed $value): string
    {
        $normalized = ExportValueExtractor::normalize($value);

        if ($normalized === null || $normalized === '') {
            return '';
        }

        if (is_bool($normalized)) {
            return $normalized ? 'true' : 'false';
        }

        return is_scalar($normalized) ? (string) $normalized : '';
    }

    private function formatInsufficientRowsError(int $matchedCount, int $minRows): string
    {
        if ($matchedCount <= 0) {
            return trans('tabula::tabula.ai.compare_rows_insufficient_zero', ['min' => $minRows]);
        }

        $key = $matchedCount === 1
            ? 'tabula::tabula.ai.compare_rows_insufficient'
            : 'tabula::tabula.ai.compare_rows_insufficient_plural';

        return trans($key, [
            'found' => $matchedCount,
            'min' => $minRows,
        ]);
    }
}
