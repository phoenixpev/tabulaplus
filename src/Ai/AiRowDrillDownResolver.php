<?php

declare(strict_types=1);

namespace Tabula\Ai;

use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NumberFormatter;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiRowDrillDownProposal;
use Tabula\Ai\DTO\AiRowDrillDownRule;
use Tabula\Ai\DTO\AiRowDrillDownTarget;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ExpandableRow;
use Tabula\Enums\PaginationMode;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;
use Traversable;

/**
 * Stateless live resolver executing bounded candidate queries via TableQueryEngine,
 * enforcing row-level view policies, ExpandableRow & sub-table authorization,
 * HMAC-SIV tb1_ key encoding, and MaskedTextCell-redacted preview card construction.
 */
final class AiRowDrillDownResolver
{
    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiRowDrillDownRule $rule,
        Request $request,
    ): AiRowDrillDownProposal {
        $boundedConfig = (clone $config)
            ->paginationMode(PaginationMode::Simple);

        $ruleState = $rule->validatedQueryState;
        $hasDateWindow = $ruleState->dateStart !== null
            || $ruleState->dateEnd !== null
            || $ruleState->datePeriod !== null;

        $boundedState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: $aiConfig->getRowDrillDownCandidateLimit(),
            sort: $ruleState->sort,
            search: $ruleState->search,
            filters: $ruleState->filters,
            tab: $ruleState->tab,
            filterPresets: $ruleState->filterPresets,
            groupBy: null,
            view: null,
            mode: $hasDateWindow ? $ruleState->mode : 'table',
            now: $ruleState->now,
            timezone: $ruleState->timezone,
            dateStart: $ruleState->dateStart,
            dateEnd: $ruleState->dateEnd,
            datePeriod: $ruleState->datePeriod,
            rangeOffset: null,
            rangeLimit: null,
        );

        $execution = $this->engine->execute($table, $boundedConfig, $boundedState, $request, [
            'endpoint' => 'ai_row_drill_down',
            'include_counts' => false,
            'include_summaries' => false,
            'include_groups' => false,
            'include_charts' => false,
        ]);

        $rowComponent = $table->rowComponent();
        $requiresDetailAuth = $rule->action === 'open_detail' || $rule->action === 'both';
        $requiresViewPolicy = $config->usesPolicy() && ($rule->action === 'focus_link_bus' || $rule->action === 'both');

        $selectedModel = null;
        $selectedIndex = null;
        $hasMoreMatches = false;
        $rows = $execution->result->rows->values();

        foreach ($rows as $index => $candidate) {
            if ($requiresDetailAuth) {
                if (! $rowComponent instanceof ExpandableRow || ! PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $candidate)) {
                    continue;
                }
            }

            if ($requiresViewPolicy && ! PolicyResolver::allows($request, $config, $table, 'view', $candidate)) {
                continue;
            }

            if ($selectedModel === null) {
                $selectedModel = $candidate;
                $selectedIndex = $index;

                continue;
            }

            $hasMoreMatches = true;
            break;
        }

        if ($selectedModel === null) {
            return new AiRowDrillDownProposal(
                rule: $rule,
                matched: false,
                target: null,
                hasMoreMatches: false,
                droppedFields: [],
            );
        }

        if (! $hasMoreMatches && $selectedIndex === ($rows->count() - 1)) {
            $hasMoreMatches = $execution->result->hasMore;
        }

        $presentation = $requiresDetailAuth && $rowComponent instanceof ExpandableRow
            ? $rowComponent->getPresentation()->value
            : null;

        $resolvedDetailTab = $requiresDetailAuth ? $rule->detailTab : null;
        $resolvedDetailTabLabel = null;
        $resolvedSubTableKey = $requiresDetailAuth ? $rule->subTableKey : null;
        $resolvedSubTableLabel = null;
        $droppedFields = [];

        if ($requiresDetailAuth && $rowComponent instanceof ExpandableRow && ($resolvedSubTableKey !== null || $resolvedDetailTab !== null)) {
            $detail = $rowComponent->buildDetail($selectedModel, $request);
            $sections = $detail->toSectionsArray();
            $schemaDetailTabLabels = $this->mapOptionLabels($schema->detailTabs);
            $schemaSubTableLabels = $this->mapOptionLabels($schema->subTables);

            if ($resolvedSubTableKey !== null) {
                $subDef = $detail->getSubTable($resolvedSubTableKey);

                if ($subDef === null) {
                    $resolvedSubTableKey = null;
                    $droppedFields[] = 'row_drill_down.sub_table_key';
                } else {
                    $parentContext = $table->context();
                    $childContext = $parentContext
                        ->withPrefill(null)
                        ->withBoundParent($table, $selectedModel);

                    $container = Container::getInstance();
                    /** @var AbstractTable<mixed> $subTable */
                    $subTable = $container->make($subDef->tableClass)->withContext($childContext);
                    $subTable = $subDef->apply($subTable, $selectedModel, $request);
                    $subTable = $subTable->withContext(
                        $subTable->context()->withBoundParent($table, $selectedModel),
                    );
                    $subConfig = $subTable->resolveConfig();

                    if (! PolicyResolver::authorizeTable($subTable, $subConfig, $request)) {
                        $resolvedSubTableKey = null;
                        $droppedFields[] = 'row_drill_down.sub_table_key';
                    } else {
                        $rawSubLabel = $subDef->heading
                            ?? $schemaSubTableLabels[$resolvedSubTableKey]
                            ?? Str::headline($resolvedSubTableKey);
                        $resolvedSubTableLabel = $this->stripAndCap($rawSubLabel, 80);

                        if ($resolvedDetailTab === null) {
                            $containingTab = $this->findTabContainingSubTable($sections, $resolvedSubTableKey, $schemaDetailTabLabels);

                            if ($containingTab !== null) {
                                $resolvedDetailTab = $containingTab['key'];
                                $resolvedDetailTabLabel = $this->stripAndCap($containingTab['label'], 80);
                            }
                        }
                    }
                }
            }

            if ($rule->detailTab !== null) {
                $matchedTab = $this->matchDetailTab($sections, $rule->detailTab, $schemaDetailTabLabels);

                if ($matchedTab !== null) {
                    $resolvedDetailTab = $matchedTab['key'];
                    $resolvedDetailTabLabel = $this->stripAndCap($matchedTab['label'], 80);
                } else {
                    $resolvedDetailTab = null;
                    $resolvedDetailTabLabel = null;
                    $droppedFields[] = 'row_drill_down.detail_tab';
                }
            }
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $serializedRows = $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $boundedState,
            models: [$selectedModel],
            request: $request,
            builder: $builder,
            includeEagerDetails: false,
        );
        $serializedRow = $serializedRows[0] ?? [];
        $encodedKey = is_string($serializedRow['_key'] ?? null) ? $serializedRow['_key'] : '';

        if ($encodedKey === '') {
            $rawKey = data_get($selectedModel, $config->getRowKey());

            if ((is_int($rawKey) || is_string($rawKey)) && $rawKey !== '') {
                $encodedKey = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder())->encode(
                    $rawKey,
                    $this->rowKeyEncoders->tableScope($table),
                    $this->rowKeyEncoders->routeScope($table),
                    $this->rowKeyEncoders->actorScope($request),
                );
                $serializedRow['_key'] = $encodedKey;
            }
        }

        [$primaryLabel, $summaryCells] = $this->buildRedactedPreviewCard($builder, $aiConfig, $selectedModel, $request, $table, $config);

        $resolvedLinkedTables = [];

        if ($rule->action === 'focus_link_bus' || $rule->action === 'both') {
            if ($rule->targetLinkedTables !== []) {
                $linkedMap = $this->mapOptionLabels($schema->linkedTables);

                foreach ($rule->targetLinkedTables as $slug) {
                    $resolvedLinkedTables[] = [
                        'key' => $slug,
                        'label' => $linkedMap[$slug] ?? Str::headline($slug),
                    ];
                }
            } else {
                $resolvedLinkedTables = $schema->linkedTables;
            }
        }

        return new AiRowDrillDownProposal(
            rule: $rule,
            matched: true,
            target: new AiRowDrillDownTarget(
                key: $encodedKey,
                primaryLabel: $primaryLabel,
                summaryCells: $summaryCells,
                presentation: $presentation,
                detailTab: $resolvedDetailTab,
                detailTabLabel: $resolvedDetailTabLabel,
                subTableKey: $resolvedSubTableKey,
                subTableLabel: $resolvedSubTableLabel,
                linkedTables: $resolvedLinkedTables,
                row: $serializedRow,
            ),
            hasMoreMatches: $hasMoreMatches,
            droppedFields: array_values(array_unique($droppedFields)),
        );
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array{0: string, 1: list<array{key: string, label: string, value: string}>}
     */
    private function buildRedactedPreviewCard(
        TableBuilder $builder,
        AiConfig $aiConfig,
        mixed $selectedModel,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        /** @var array<string, Column<mixed>> $safeColumnsByKey */
        $safeColumnsByKey = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell) {
                continue;
            }

            if ($component instanceof AttachmentCell
                && ($table === null || $config === null || ! PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request))
            ) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || isset($excludedColumns[$column->getAttribute()])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)) {
                continue;
            }

            $safeColumnsByKey[$colKey] = $column;
        }

        $configuredSummaryCols = $aiConfig->getRowDrillDownSummaryColumns();
        /** @var list<Column<mixed>> $orderedSafeColumns */
        $orderedSafeColumns = [];

        if ($configuredSummaryCols !== null) {
            foreach ($configuredSummaryCols as $colKey) {
                if (isset($safeColumnsByKey[$colKey])) {
                    $orderedSafeColumns[] = $safeColumnsByKey[$colKey];
                }
            }
        } else {
            $tier1 = [];
            $tier2 = [];
            $tier3 = [];

            foreach ($safeColumnsByKey as $column) {
                $tier = $this->columnDisplayTier($column);

                if ($tier === 1) {
                    $tier1[] = $column;
                } elseif ($tier === 2) {
                    $tier2[] = $column;
                } else {
                    $tier3[] = $column;
                }
            }

            $orderedSafeColumns = [...$tier1, ...$tier2, ...$tier3];
        }

        $primaryLabel = null;
        $summaryCells = [];

        foreach ($orderedSafeColumns as $column) {
            $formatted = $this->formatSafeColumnValue($column, $selectedModel, $request, $table, $config);

            if ($formatted === null || $formatted === '') {
                continue;
            }

            if ($primaryLabel === null) {
                $primaryLabel = mb_substr($formatted, 0, 120);

                continue;
            }

            $summaryCells[] = [
                'key' => $column->getKey(),
                'label' => $this->stripAndCap($column->getLabel(), 80),
                'value' => mb_substr($formatted, 0, 80),
            ];

            if (count($summaryCells) >= 3) {
                break;
            }
        }

        if ($primaryLabel === null || $primaryLabel === '') {
            $primaryLabel = $this->stripAndCap((string) trans('tabula::tabula.ai.drill_down_fallback_label'), 120);
        }

        return [$primaryLabel, $summaryCells];
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function columnDisplayTier(Column $column): int
    {
        $component = $column->getComponent();

        if ($column instanceof EnumColumn || $component instanceof BadgeCell) {
            return 2;
        }

        if ($column instanceof BooleanColumn
            || $column instanceof MoneyColumn
            || $column instanceof NumberColumn
            || $column instanceof CountColumn
            || $column instanceof SumColumn
            || $column instanceof DateColumn
            || $component instanceof BooleanCell
            || $component instanceof ToggleCell
            || $component instanceof CheckboxCell
            || $component instanceof MoneyCell
            || $component instanceof NumberCell
            || $component instanceof ProgressCell
            || $component instanceof DateCell) {
            return 3;
        }

        return 1;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  AbstractTable<mixed>|null  $table
     */
    private function formatSafeColumnValue(
        Column $column,
        mixed $row,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): ?string {
        $component = $column->getComponent();

        if ($component instanceof MaskedTextCell) {
            return null;
        }

        if ($component instanceof AttachmentCell) {
            if ($table === null || $config === null) {
                return null;
            }

            $exported = ExportValueExtractor::normalize($column->formatForExport($row, $request, $table, $config));
            $str = ScalarNormalizer::toNullableString($exported);

            if ($str === null) {
                return null;
            }

            $clean = $this->stripAndCap($str, 120);

            return $clean !== '' ? $clean : null;
        }

        $rawValue = $column->extractValue($row);
        $serialized = $component->serializeValue($rawValue, $row);

        if ($serialized === null || $serialized === '') {
            return null;
        }

        if ($component instanceof MoneyCell && is_numeric($serialized)) {
            $props = $component->schemaProps($request);
            $rowProps = $component->rowProps($row, $rawValue, $request);
            $currency = is_string($rowProps['currency'] ?? null)
                ? $rowProps['currency']
                : (string) ($props['currency'] ?? 'USD');
            $major = $component->isInCents() ? ((float) $serialized) / 100.0 : (float) $serialized;
            $formatted = $this->formatCurrency($major, $currency);

            return $this->stripAndCap($formatted, 120);
        }

        if ($component instanceof BadgeCell && (is_string($serialized) || is_int($serialized))) {
            $props = $component->schemaProps($request);
            $labels = is_array($props['labels'] ?? null) ? $props['labels'] : [];
            $display = is_string($labels[$serialized] ?? null)
                ? $labels[$serialized]
                : Str::headline((string) $serialized);

            return $this->stripAndCap($display, 120);
        }

        if ($component instanceof BooleanCell) {
            $props = $component->schemaProps($request);
            $display = $serialized ? (string) ($props['true_label'] ?? 'Yes') : (string) ($props['false_label'] ?? 'No');

            return $this->stripAndCap($display, 120);
        }

        if ($component instanceof DateCell) {
            if ($rawValue instanceof DateTimeInterface) {
                return $this->stripAndCap($rawValue->format('Y-m-d'), 120);
            }

            if (is_scalar($serialized)) {
                return $this->stripAndCap((string) $serialized, 120);
            }
        }

        if ($component instanceof NumberCell && is_numeric($serialized)) {
            $props = $component->schemaProps($request);
            $decimals = max(0, (int) ($props['decimals'] ?? 0));
            $prefix = is_string($props['prefix'] ?? null) ? $props['prefix'] : '';
            $suffix = is_string($props['suffix'] ?? null) ? $props['suffix'] : '';
            $formatted = $prefix.number_format((float) $serialized, $decimals).$suffix;

            return $this->stripAndCap($formatted, 120);
        }

        if ($component instanceof TagListCell && (is_array($serialized) || $serialized instanceof Traversable)) {
            $items = [];

            foreach ($serialized as $item) {
                $str = ScalarNormalizer::toNullableString($item);

                if ($str !== null && trim($str) !== '') {
                    $items[] = trim($str);
                }
            }

            return $items !== [] ? $this->stripAndCap(implode(', ', $items), 120) : null;
        }

        if (is_array($serialized)) {
            $items = [];

            foreach ($serialized as $item) {
                $str = ScalarNormalizer::toNullableString($item);

                if ($str !== null && trim($str) !== '') {
                    $items[] = trim($str);
                }
            }

            return $items !== [] ? $this->stripAndCap(implode(', ', $items), 120) : null;
        }

        $str = ScalarNormalizer::toNullableString($serialized);

        if ($str === null) {
            return null;
        }

        $clean = $this->stripAndCap($str, 120);

        return $clean !== '' ? $clean : null;
    }

    private function formatCurrency(float $amount, string $currency): string
    {
        $code = strtoupper(trim($currency)) ?: 'USD';

        if (class_exists(NumberFormatter::class)) {
            try {
                $formatter = new NumberFormatter(app()->getLocale() ?: 'en', NumberFormatter::CURRENCY);
                $formatted = $formatter->formatCurrency($amount, $code);

                if (is_string($formatted) && $formatted !== '') {
                    return $formatted;
                }
            } catch (Throwable) {
            }
        }

        return number_format($amount, 2).' '.$code;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, string>  $schemaDetailTabLabels
     * @return array{key: string, label: string}|null
     */
    private function findTabContainingSubTable(array $sections, string $subTableKey, array $schemaDetailTabLabels): ?array
    {
        foreach ($sections as $section) {
            $type = $section['type'] ?? null;

            if ($type === 'sub_table'
                && ($section['data']['sub_table_key'] ?? null) === $subTableKey
                && is_string($section['tab'] ?? null)
                && $section['tab'] !== '') {
                $tabKey = $section['tab'];

                return [
                    'key' => $tabKey,
                    'label' => $schemaDetailTabLabels[$tabKey] ?? Str::headline($tabKey),
                ];
            }

            if ($type === 'tabs' && is_array($section['data']['tabs'] ?? null)) {
                foreach ($section['data']['tabs'] as $tabEntry) {
                    if (! is_array($tabEntry) || ! is_string($tabEntry['key'] ?? null)) {
                        continue;
                    }

                    $tabSections = is_array($tabEntry['sections'] ?? null) ? $tabEntry['sections'] : [];

                    if ($this->sectionsContainSubTable($tabSections, $subTableKey)) {
                        $tabKey = $tabEntry['key'];
                        $rawLabel = is_string($tabEntry['label'] ?? null) && $tabEntry['label'] !== ''
                            ? $tabEntry['label']
                            : Str::headline($tabKey);

                        return [
                            'key' => $tabKey,
                            'label' => $schemaDetailTabLabels[$tabKey] ?? $rawLabel,
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     */
    private function sectionsContainSubTable(array $sections, string $subTableKey): bool
    {
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }

            $type = $section['type'] ?? null;

            if ($type === 'sub_table' && ($section['data']['sub_table_key'] ?? null) === $subTableKey) {
                return true;
            }

            if ($type === 'tabs' && is_array($section['data']['tabs'] ?? null)) {
                foreach ($section['data']['tabs'] as $nestedTab) {
                    if (is_array($nestedTab)
                        && is_array($nestedTab['sections'] ?? null)
                        && $this->sectionsContainSubTable($nestedTab['sections'], $subTableKey)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, string>  $schemaDetailTabLabels
     * @return array{key: string, label: string}|null
     */
    private function matchDetailTab(array $sections, string $requestedTab, array $schemaDetailTabLabels): ?array
    {
        $availableTabs = $this->extractDetailTabs($sections, $schemaDetailTabLabels);

        foreach ($availableTabs as $tab) {
            if ($tab['key'] === $requestedTab) {
                return $tab;
            }
        }

        $lower = mb_strtolower($requestedTab);

        foreach ($availableTabs as $tab) {
            if (mb_strtolower($tab['key']) === $lower || mb_strtolower($tab['label']) === $lower) {
                return $tab;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, string>  $schemaDetailTabLabels
     * @return list<array{key: string, label: string}>
     */
    private function extractDetailTabs(array $sections, array $schemaDetailTabLabels): array
    {
        $tabs = [];
        $seen = [];

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }

            if (is_string($section['tab'] ?? null) && $section['tab'] !== '') {
                $tabKey = $section['tab'];

                if (! isset($seen[$tabKey])) {
                    $seen[$tabKey] = true;
                    $tabs[] = [
                        'key' => $tabKey,
                        'label' => $schemaDetailTabLabels[$tabKey] ?? Str::headline($tabKey),
                    ];
                }
            }

            if (($section['type'] ?? null) === 'tabs' && is_array($section['data']['tabs'] ?? null)) {
                foreach ($section['data']['tabs'] as $tabEntry) {
                    if (! is_array($tabEntry) || ! is_string($tabEntry['key'] ?? null) || $tabEntry['key'] === '') {
                        continue;
                    }

                    $tabKey = $tabEntry['key'];

                    if (! isset($seen[$tabKey])) {
                        $seen[$tabKey] = true;
                        $rawLabel = is_string($tabEntry['label'] ?? null) && $tabEntry['label'] !== ''
                            ? $tabEntry['label']
                            : Str::headline($tabKey);
                        $tabs[] = [
                            'key' => $tabKey,
                            'label' => $schemaDetailTabLabels[$tabKey] ?? $rawLabel,
                        ];
                    }

                    if (is_array($tabEntry['sections'] ?? null)) {
                        foreach ($this->extractDetailTabs($tabEntry['sections'], $schemaDetailTabLabels) as $nested) {
                            if (! isset($seen[$nested['key']])) {
                                $seen[$nested['key']] = true;
                                $tabs[] = $nested;
                            }
                        }
                    }
                }
            }
        }

        return $tabs;
    }

    /**
     * @param  list<array{key: string, label: string}>  $options
     * @return array<string, string>
     */
    private function mapOptionLabels(array $options): array
    {
        $map = [];

        foreach ($options as $opt) {
            $map[$opt['key']] = $opt['label'];
        }

        return $map;
    }

    private function stripAndCap(string $value, int $maxLength): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return mb_substr(trim((string) $cleaned), 0, $maxLength);
    }
}
