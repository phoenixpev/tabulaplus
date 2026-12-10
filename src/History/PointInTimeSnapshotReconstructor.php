<?php

declare(strict_types=1);

namespace Tabula\History;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\DTO\PointInTimeDiff;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Reconstructs historical row state by bounded reverse-walking newer change history entries from live state.
 */
final class PointInTimeSnapshotReconstructor
{
    public function __construct(
        private readonly ChangeHistoryManager $manager,
        private readonly ChangeHistoryRecorder $recorder,
        private readonly ChangeHistorySerializer $serializer,
    ) {}

    public function reconstruct(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Model $row,
        string $targetEntryId,
        ?string $compareEntryId,
        Request $request,
    ): ?PointInTimeDiff {
        $history = $config->getChangeHistoryConfig();

        if ($history === null || ! $history->allowsPointInTimeDiff()) {
            return null;
        }

        $driver = $this->manager->driver($history->getDriver());
        $subjectType = $row->getMorphClass();
        $subjectId = (string) $row->getKey();
        $tenantScope = $this->manager->resolveTenantScope($request, $history);

        $targetEntry = $driver->findEntry($targetEntryId, $subjectType, $subjectId, $tenantScope);

        if ($targetEntry === null) {
            return null;
        }

        $compareEntry = null;

        if ($compareEntryId !== null && $compareEntryId !== '') {
            $compareEntry = $driver->findEntry($compareEntryId, $subjectType, $subjectId, $tenantScope);

            if ($compareEntry === null) {
                return null;
            }
        }

        $visibleColumns = $this->serializer->resolveVisibleTrackedColumns($builder, $history, $request);
        $liveMap = [];

        foreach ($visibleColumns as $field => $column) {
            $liveMap[$field] = $this->recorder->extractTrackableValue($row, $column, $field);
        }

        $maxWalk = $history->getMaxSnapshotWalkEntries();
        $targetWalk = $this->walkBackwards($driver, $targetEntry->id, $subjectType, $subjectId, $tenantScope, $maxWalk, $liveMap, $visibleColumns, $history);

        if ($compareEntry !== null) {
            $compareWalk = $this->walkBackwards($driver, $compareEntry->id, $subjectType, $subjectId, $tenantScope, $maxWalk, $liveMap, $visibleColumns, $history);
            $compareMap = $compareWalk['values'];
            $compareRedactedFields = $compareWalk['redacted_fields'];
            $compareRedacted = $compareWalk['touched_redacted'];
            $compareOccurredAt = $compareEntry->occurredAt;
            $walkedEntries = $targetWalk['walked'] + $compareWalk['walked'];
            $truncated = $targetWalk['truncated'] || $compareWalk['truncated'];
        } else {
            $compareMap = $liveMap;
            $compareRedactedFields = [];
            $compareRedacted = [];
            $compareOccurredAt = CarbonImmutable::now('UTC');
            $walkedEntries = $targetWalk['walked'];
            $truncated = $targetWalk['truncated'];
        }

        $canRevertRow = PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request, $row)
            && $history->allowsVersionRestore()
            && ! $truncated;

        $fieldsPayload = [];

        foreach ($visibleColumns as $field => $column) {
            $label = $column?->getLabel() ?? Str::headline($field);
            $isSensitive = $this->serializer->isFieldSensitive($field, $column, $history)
                || isset($targetWalk['redacted_fields'][$field])
                || isset($compareRedactedFields[$field]);

            if ($isSensitive) {
                $touchedDuringWalk = isset($targetWalk['touched_redacted'][$field]) || isset($compareRedacted[$field]);

                $fieldsPayload[] = [
                    'field' => $field,
                    'label' => $label,
                    'snapshot_value' => null,
                    'snapshot_display' => null,
                    'compare_value' => null,
                    'compare_display' => null,
                    'changed' => $touchedDuringWalk,
                    'redacted' => true,
                    'redacted_label' => $history->getRedactLabel(),
                    'revertible' => false,
                    'reconstructed' => false,
                ];

                continue;
            }

            $snapVal = $targetWalk['values'][$field] ?? null;
            $compVal = $compareMap[$field] ?? null;
            $changed = ! ChangeHistoryRecorder::valuesEqual($snapVal, $compVal);

            $revertible = $canRevertRow
                && $column !== null
                && $this->serializer->canActorRevertField($column, $table, $config, $history, $row, $request);

            $fieldsPayload[] = [
                'field' => $field,
                'label' => $label,
                'snapshot_value' => $snapVal,
                'snapshot_display' => $this->serializer->formatDisplayValue($column, $snapVal, $row, $request),
                'compare_value' => $compVal,
                'compare_display' => $this->serializer->formatDisplayValue($column, $compVal, $row, $request),
                'changed' => $changed,
                'redacted' => false,
                'redacted_label' => null,
                'revertible' => $revertible,
                'reconstructed' => ! $truncated,
            ];
        }

        return new PointInTimeDiff(
            targetEntryId: $targetEntry->id,
            targetOccurredAt: $targetEntry->occurredAt,
            compareEntryId: $compareEntry?->id,
            compareOccurredAt: $compareOccurredAt,
            truncated: $truncated,
            walkedEntries: $walkedEntries,
            fields: $fieldsPayload,
        );
    }

    /**
     * @param  array<string, mixed>  $liveMap
     * @param  array<string, ?Column<mixed>>  $visibleColumns
     * @return array{
     *     values: array<string, mixed>,
     *     redacted_fields: array<string, true>,
     *     touched_redacted: array<string, true>,
     *     walked: int,
     *     truncated: bool,
     * }
     */
    private function walkBackwards(
        ChangeHistoryDriver $driver,
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        int $limit,
        array $liveMap,
        array $visibleColumns,
        ChangeHistoryConfig $history,
    ): array {
        $result = $driver->entriesAfter($entryId, $subjectType, $subjectId, $tenantScope, $limit);
        $entries = $result['entries'];
        $truncated = $result['truncated'];

        $snapshotMap = $liveMap;
        $redactedFields = [];
        $touchedRedacted = [];

        foreach ($entries as $laterEntry) {
            foreach ($laterEntry->changes as $change) {
                $field = $change->field;

                if (! array_key_exists($field, $visibleColumns)) {
                    continue;
                }

                $column = $visibleColumns[$field];

                if ($change->redacted || $this->serializer->isFieldSensitive($field, $column, $history)) {
                    $redactedFields[$field] = true;
                    $touchedRedacted[$field] = true;
                    $snapshotMap[$field] = null;

                    continue;
                }

                $snapshotMap[$field] = $change->oldValue;
            }
        }

        return [
            'values' => $snapshotMap,
            'redacted_fields' => $redactedFields,
            'touched_redacted' => $touchedRedacted,
            'walked' => count($entries),
            'truncated' => $truncated,
        ];
    }
}
