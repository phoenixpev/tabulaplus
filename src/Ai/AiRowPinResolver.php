<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiRowPinPreviewItem;
use Tabula\Ai\DTO\AiRowPinProposal;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Columns\Column;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Enums\PaginationMode;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Filters\Filter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless live database resolver for AI row pinning and unpinning proposals.
 */
final class AiRowPinResolver
{
    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array{top: list<string>, bottom: list<string>}  $clientPinnedRows
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiRowPinRule $rule,
        Request $request,
        array $clientPinnedRows = ['top' => [], 'bottom' => []],
    ): AiRowPinProposal {
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        [$currentPinByEncodedKey, $decodedPinnedIdsByBand] = $this->decodeClientPinnedRows(
            clientPinnedRows: $clientPinnedRows,
            encoder: $encoder,
            tableScope: $tableScope,
            routeScope: $routeScope,
            actorScope: $actorScope,
        );

        $builder = TableBuilder::resolve($table, $config, $request);
        $summaryColumns = $this->resolveSafeSummaryColumns($builder, $aiConfig, $request, $table, $config);

        if (! $rule->unpin) {
            return $this->resolvePinProposal(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                builder: $builder,
                rule: $rule,
                request: $request,
                summaryColumns: $summaryColumns,
                currentPinByEncodedKey: $currentPinByEncodedKey,
                encoder: $encoder,
                tableScope: $tableScope,
                routeScope: $routeScope,
                actorScope: $actorScope,
            );
        }

        return $this->resolveUnpinProposal(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            builder: $builder,
            rule: $rule,
            request: $request,
            summaryColumns: $summaryColumns,
            currentPinByEncodedKey: $currentPinByEncodedKey,
            decodedPinnedIdsByBand: $decodedPinnedIdsByBand,
            encoder: $encoder,
            tableScope: $tableScope,
            routeScope: $routeScope,
            actorScope: $actorScope,
        );
    }

    /**
     * @param  array{top: list<string>, bottom: list<string>}  $clientPinnedRows
     * @return array{
     *     0: array<string, 'top'|'bottom'>,
     *     1: array{top: list<string|int>, bottom: list<string|int>},
     * }
     */
    private function decodeClientPinnedRows(
        array $clientPinnedRows,
        RowKeyEncoder $encoder,
        string $tableScope,
        string $routeScope,
        ?string $actorScope,
    ): array {
        $currentPinByEncodedKey = [];
        $idsByBand = [
            'top' => [],
            'bottom' => [],
        ];

        foreach (['top', 'bottom'] as $band) {
            $seen = [];

            foreach ($clientPinnedRows[$band] ?? [] as $rawToken) {
                if (! is_string($rawToken) || $rawToken === '') {
                    continue;
                }

                try {
                    $decodedId = $encoder->decode($rawToken, $tableScope, $routeScope, $actorScope);
                } catch (Throwable) {
                    continue;
                }

                $canonicalKey = $encoder->encode($decodedId, $tableScope, $routeScope, $actorScope);
                $currentPinByEncodedKey[$canonicalKey] ??= $band;
                $seen[(string) $decodedId] = $decodedId;
            }

            $idsByBand[$band] = array_values($seen);
        }

        return [$currentPinByEncodedKey, $idsByBand];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  array<string, 'top'|'bottom'>  $currentPinByEncodedKey
     */
    private function resolvePinProposal(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        AiRowPinRule $rule,
        Request $request,
        array $summaryColumns,
        array $currentPinByEncodedKey,
        RowKeyEncoder $encoder,
        string $tableScope,
        string $routeScope,
        ?string $actorScope,
    ): AiRowPinProposal {
        $resolutionConfig = (clone $config)
            ->paginationMode(PaginationMode::Simple)
            ->virtualize(false);

        $queryState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: $rule->limit,
            sort: $rule->validatedQueryState->sort,
            search: $rule->validatedQueryState->search,
            filters: $rule->validatedQueryState->filters,
            tab: $rule->validatedQueryState->tab,
            filterPresets: $rule->validatedQueryState->filterPresets,
            groupBy: null,
            view: $rule->validatedQueryState->view,
            mode: $rule->validatedQueryState->mode,
            now: $rule->validatedQueryState->now,
            timezone: $rule->validatedQueryState->timezone,
            dateStart: $rule->validatedQueryState->dateStart,
            dateEnd: $rule->validatedQueryState->dateEnd,
            datePeriod: $rule->validatedQueryState->datePeriod,
        );

        $execution = $this->engine->execute($table, $resolutionConfig, $queryState, $request, [
            'endpoint' => 'ai_pin_rows',
            'include_counts' => false,
            'include_summaries' => false,
            'include_groups' => false,
            'include_charts' => false,
        ]);

        $matchedModels = $execution->result->rows->take($rule->limit)->values();
        $hasMoreMatches = $execution->result->hasMore || $execution->result->rows->count() > $rule->limit;

        $serializedRows = $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $queryState,
            models: $matchedModels,
            request: $request,
            builder: $builder,
        );

        $items = [];

        foreach ($matchedModels as $index => $model) {
            $serializedRow = $serializedRows[$index] ?? null;
            $encodedKey = is_array($serializedRow) && is_string($serializedRow['_key'] ?? null)
                ? $serializedRow['_key']
                : $this->encodeModelRowKey($model, $config, $encoder, $tableScope, $routeScope, $actorScope);

            [$primaryLabel, $summaryCells] = $this->buildPreviewLabels($model, $index, $summaryColumns, $request, $table, $config);

            $items[] = new AiRowPinPreviewItem(
                key: $encodedKey,
                primaryLabel: $primaryLabel,
                summaryCells: $summaryCells,
                currentPin: $currentPinByEncodedKey[$encodedKey] ?? null,
                row: is_array($serializedRow) ? $serializedRow : null,
            );
        }

        return new AiRowPinProposal(
            rule: $rule,
            rows: $items,
            matchedCount: count($items),
            hasMoreMatches: $hasMoreMatches,
            maxRows: $aiConfig->getMaxPinRows(),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  array<string, 'top'|'bottom'>  $currentPinByEncodedKey
     * @param  array{top: list<string|int>, bottom: list<string|int>}  $decodedPinnedIdsByBand
     */
    private function resolveUnpinProposal(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        AiRowPinRule $rule,
        Request $request,
        array $summaryColumns,
        array $currentPinByEncodedKey,
        array $decodedPinnedIdsByBand,
        RowKeyEncoder $encoder,
        string $tableScope,
        string $routeScope,
        ?string $actorScope,
    ): AiRowPinProposal {
        $candidateIds = $this->selectCandidateIdsForBand($decodedPinnedIdsByBand, $rule->position);

        if ($candidateIds === []) {
            return new AiRowPinProposal(
                rule: $rule,
                rows: [],
                matchedCount: 0,
                hasMoreMatches: false,
                maxRows: $aiConfig->getMaxPinRows(),
            );
        }

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $pinContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $rule->validatedQueryState,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_pin_rows',
        );

        $customDataSource = $table->dataSource();

        if ($customDataSource === null) {
            $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys(
                $builder,
                $config,
                $request,
                'ai_pin_rows',
            );
            $applyTab = ! ($rule->unpinAll && ! array_key_exists('tab', $rule->rulePatch));

            $query = $this->engine->buildScopedQuery(
                $pinContext,
                forListing: true,
                hiddenColumnKeys: $hiddenColumnKeys,
                applyTab: $applyTab,
            );

            $qualifiedRowKey = $query->getModel()->qualifyColumn($config->getRowKey());
            $query->whereIn($qualifiedRowKey, $candidateIds);

            $fetchLimit = $rule->unpinAll ? count($candidateIds) : ($rule->limit + 1);
            $fetched = $query->limit($fetchLimit)->get();
            $hasMoreMatches = ! $rule->unpinAll && $fetched->count() > $rule->limit;
            $matchedModels = ($rule->unpinAll ? $fetched : $fetched->take($rule->limit))->values();
        } else {
            $candidateSet = [];

            foreach ($candidateIds as $id) {
                $candidateSet[(string) $id] = true;
            }

            $rowKeyColumn = $config->getRowKey();
            $maxNeed = $rule->unpinAll ? count($candidateIds) : ($rule->limit + 1);
            $matched = [];

            foreach ($customDataSource->cursor($pinContext) as $row) {
                $rawKey = data_get($row, $rowKeyColumn);

                if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
                    continue;
                }

                if (! isset($candidateSet[(string) $rawKey])) {
                    continue;
                }

                $matched[] = $row;

                if (count($matched) >= $maxNeed) {
                    break;
                }
            }

            $collection = Collection::make($matched);
            $hasMoreMatches = ! $rule->unpinAll && $collection->count() > $rule->limit;
            $matchedModels = ($rule->unpinAll ? $collection : $collection->take($rule->limit))->values();
        }

        $pageData = $table->afterPaginate($matchedModels, $pinContext);
        $pinContext = $pinContext->withPageData($pageData);
        $table->authorizeMany($matchedModels, $request);

        $items = [];

        foreach ($matchedModels as $index => $model) {
            $encodedKey = $this->encodeModelRowKey($model, $config, $encoder, $tableScope, $routeScope, $actorScope);
            [$primaryLabel, $summaryCells] = $this->buildPreviewLabels($model, $index, $summaryColumns, $request, $table, $config);

            $items[] = new AiRowPinPreviewItem(
                key: $encodedKey,
                primaryLabel: $primaryLabel,
                summaryCells: $summaryCells,
                currentPin: $currentPinByEncodedKey[$encodedKey] ?? null,
                row: null,
            );
        }

        return new AiRowPinProposal(
            rule: $rule,
            rows: $items,
            matchedCount: count($items),
            hasMoreMatches: $hasMoreMatches,
            maxRows: $aiConfig->getMaxPinRows(),
        );
    }

    /**
     * @param  array{top: list<string|int>, bottom: list<string|int>}  $decodedPinnedIdsByBand
     * @return list<string|int>
     */
    private function selectCandidateIdsForBand(array $decodedPinnedIdsByBand, ?string $position): array
    {
        if ($position === 'top') {
            return $decodedPinnedIdsByBand['top'];
        }

        if ($position === 'bottom') {
            return $decodedPinnedIdsByBand['bottom'];
        }

        $seen = [];

        foreach (['top', 'bottom'] as $band) {
            foreach ($decodedPinnedIdsByBand[$band] as $id) {
                $seen[(string) $id] = $id;
            }
        }

        return array_values($seen);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return list<Column<mixed>>
     */
    private function resolveSafeSummaryColumns(
        TableBuilder $builder,
        AiConfig $aiConfig,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        /** @var array<string, Column<mixed>> $safeByKey */
        $safeByKey = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell || $component instanceof ActionButtonCell) {
                continue;
            }

            if ($component instanceof AttachmentCell
                && ($table === null || $config === null || ! PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request))
            ) {
                continue;
            }

            $colKey = $column->getKey();

            if (str_starts_with($colKey, '_')
                || isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || ($column->getJsonPath() !== null && TableQueryEngine::matchesSensitiveTarget((string) $column->getJsonPath(), $sensitiveAttributes))
            ) {
                continue;
            }

            $safeByKey[$colKey] = $column;
        }

        if ($safeByKey === []) {
            return [];
        }

        $preferredKeys = $aiConfig->getPinRowSummaryColumns();

        if ($preferredKeys !== null && $preferredKeys !== []) {
            $selected = [];

            foreach ($preferredKeys as $prefKey) {
                if (isset($safeByKey[$prefKey])) {
                    $selected[] = $safeByKey[$prefKey];
                }
            }

            if ($selected !== []) {
                return array_slice($selected, 0, 3);
            }
        }

        return array_slice(array_values($safeByKey), 0, 3);
    }

    /**
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  AbstractTable<mixed>|null  $table
     * @return array{0: string, 1: list<array{key: string, label: string, value: string}>}
     */
    private function buildPreviewLabels(
        mixed $model,
        int $index,
        array $summaryColumns,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $primaryLabel = null;
        $summaryCells = [];

        foreach ($summaryColumns as $column) {
            $formatted = $this->formatSafeColumnValue($column, $model, $request, $table, $config);

            if ($formatted === null) {
                continue;
            }

            if ($primaryLabel === null) {
                $primaryLabel = mb_substr($formatted, 0, 120);

                continue;
            }

            $summaryCells[] = [
                'key' => $column->getKey(),
                'label' => mb_substr(trim(AiQueryProposalValidator::stripControlBytes($column->getLabel())), 0, 80),
                'value' => mb_substr($formatted, 0, 80),
            ];

            if (count($summaryCells) >= 2) {
                break;
            }
        }

        if ($primaryLabel === null) {
            $primaryLabel = 'Row #'.($index + 1);
        }

        return [$primaryLabel, $summaryCells];
    }

    /**
     * @param  Column<mixed>  $column
     * @param  AbstractTable<mixed>|null  $table
     */
    private function formatSafeColumnValue(
        Column $column,
        mixed $model,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): ?string {
        $component = $column->getComponent();

        if ($component instanceof MaskedTextCell) {
            return null;
        }

        if ($component instanceof AttachmentCell && ($table === null || $config === null)) {
            return null;
        }

        $exported = $column->formatForExport($model, $request, $table, $config);
        $normalized = ExportValueExtractor::normalize($exported);

        if ($normalized === null) {
            return null;
        }

        if (is_bool($normalized)) {
            $str = $normalized ? 'Yes' : 'No';
        } elseif (is_scalar($normalized)) {
            $str = (string) $normalized;
        } else {
            return null;
        }

        $clean = trim(AiQueryProposalValidator::stripControlBytes($str));

        return $clean !== '' ? $clean : null;
    }

    private function encodeModelRowKey(
        mixed $model,
        TableConfig $config,
        RowKeyEncoder $encoder,
        string $tableScope,
        string $routeScope,
        ?string $actorScope,
    ): string {
        $rawKey = data_get($model, $config->getRowKey());

        if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
            throw InvalidRowKeyException::malformed();
        }

        return $encoder->encode($rawKey, $tableScope, $routeScope, $actorScope);
    }
}
