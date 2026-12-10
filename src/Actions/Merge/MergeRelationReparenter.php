<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Columns\Column;
use Tabula\Exceptions\MergeConflictException;

/**
 * Batched 1-query relation impact counter and atomic transactional re-parenter for HasMany, MorphMany, BelongsToMany, and HasOne/MorphOne.
 *
 * @internal
 */
final class MergeRelationReparenter
{
    /**
     * @param  array<string, string>  $duplicateRowKeysById
     * @return array{
     *     relation: string,
     *     label: string,
     *     count: int,
     *     overlap_count: int,
     *     description: string|null,
     *     counts_by_row: array<string, int>,
     *     conflicts: list<MergeConflict>,
     * }
     */
    public static function preview(
        MergeRelationImpact $impact,
        Model $master,
        EloquentCollection $duplicates,
        array $duplicateRowKeysById,
        Request $request,
    ): array {
        $relationName = $impact->getRelation();
        $label = $impact->getLabel();
        $countCallback = $impact->getCountCallback();

        if ($countCallback !== null) {
            $raw = $countCallback($master, $duplicates, $request);

            if (is_array($raw)) {
                $count = max(0, (int) ($raw['count'] ?? 0));
                $overlap = max(0, (int) ($raw['overlap_count'] ?? 0));
                /** @var array<string, int> $countsByRow */
                $countsByRow = is_array($raw['counts_by_row'] ?? null) ? $raw['counts_by_row'] : [];
                /** @var list<MergeConflict> $conflicts */
                $conflicts = is_array($raw['conflicts'] ?? null) ? array_values($raw['conflicts']) : [];

                return [
                    'relation' => $relationName,
                    'label' => $label,
                    'count' => $count,
                    'overlap_count' => $overlap,
                    'description' => $impact->getDescription(),
                    'counts_by_row' => $countsByRow,
                    'conflicts' => $conflicts,
                ];
            }

            $count = max(0, (int) $raw);
            $countsByRow = [];

            if ($duplicates->count() === 1) {
                $onlyRowKey = reset($duplicateRowKeysById);

                if (is_string($onlyRowKey) && $onlyRowKey !== '' && $count > 0) {
                    $countsByRow[$onlyRowKey] = $count;
                }
            }

            return [
                'relation' => $relationName,
                'label' => $label,
                'count' => $count,
                'overlap_count' => 0,
                'description' => $impact->getDescription(),
                'counts_by_row' => $countsByRow,
                'conflicts' => [],
            ];
        }

        $relation = self::resolveSupportedRelation($master, $relationName);

        if ($relation instanceof BelongsToMany) {
            return self::previewBelongsToMany($impact, $relation, $master, $duplicates, $duplicateRowKeysById);
        }

        if ($relation instanceof HasOneOrMany) {
            return self::previewHasOneOrMany($impact, $relation, $master, $duplicates, $duplicateRowKeysById);
        }

        throw new InvalidArgumentException(
            "Relation [{$relationName}] on ".$master::class.' is not directly supported by MergeRelationReparenter. Provide countUsing() and reparentUsing() closures.',
        );
    }

    public static function reparent(
        MergeRelationImpact $impact,
        MergeExecutionContext $context,
    ): int {
        $customReparent = $impact->getReparentCallback();

        if ($customReparent !== null) {
            return max(0, (int) self::invokeCustomReparent($customReparent, $context));
        }

        $relationName = $impact->getRelation();
        $relation = self::resolveSupportedRelation($context->master, $relationName);

        if ($relation instanceof BelongsToMany) {
            return self::reparentBelongsToMany($impact, $relation, $context->master, $context->duplicates);
        }

        if ($relation instanceof HasOneOrMany) {
            return self::reparentHasOneOrMany($impact, $relation, $context->master, $context->duplicates);
        }

        throw new InvalidArgumentException(
            "Relation [{$relationName}] on ".$context->master::class.' is not directly supported by MergeRelationReparenter. Provide countUsing() and reparentUsing() closures.',
        );
    }

    private static function resolveSupportedRelation(Model $master, string $relationName): Relation
    {
        if (! Column::isSafeRelationMethod($master, $relationName) && ! method_exists($master, $relationName)) {
            throw new InvalidArgumentException(
                "Relation [{$relationName}] does not exist on ".$master::class.'. Provide countUsing() and reparentUsing() closures.',
            );
        }

        $relation = Relation::noConstraints(static fn (): mixed => $master->{$relationName}());

        if (! $relation instanceof Relation) {
            throw new InvalidArgumentException(
                "Method [{$relationName}] on ".$master::class.' must return an Eloquent Relation or use countUsing()/reparentUsing() closures.',
            );
        }

        if (! ($relation instanceof HasOneOrMany) && ! ($relation instanceof BelongsToMany)) {
            throw new InvalidArgumentException(
                "Relation [{$relationName}] (".$relation::class.') is not supported automatically. Provide countUsing() and reparentUsing() closures.',
            );
        }

        return $relation;
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, string>  $duplicateRowKeysById
     * @return array{
     *     relation: string,
     *     label: string,
     *     count: int,
     *     overlap_count: int,
     *     description: string|null,
     *     counts_by_row: array<string, int>,
     *     conflicts: list<MergeConflict>,
     * }
     */
    private static function previewHasOneOrMany(
        MergeRelationImpact $impact,
        HasOneOrMany $relation,
        Model $master,
        EloquentCollection $duplicates,
        array $duplicateRowKeysById,
    ): array {
        $isHasOne = $relation instanceof HasOne || $relation instanceof MorphOne;
        $localKeyName = $relation->getLocalKeyName();
        $masterParentKey = $master->getAttribute($localKeyName);
        $masterRowKeyId = (string) $master->getKey();

        $dupParentKeyByDupId = [];
        $dupRowKeyByParentKey = [];
        $dupParentKeys = [];

        foreach ($duplicates as $duplicate) {
            $pKey = $duplicate->getAttribute($localKeyName);

            if ($pKey === null || $pKey === '') {
                continue;
            }

            $dupIdStr = (string) $duplicate->getKey();
            $dupParentKeyByDupId[$dupIdStr] = $pKey;
            $dupParentKeys[] = $pKey;

            if (isset($duplicateRowKeysById[$dupIdStr])) {
                $dupRowKeyByParentKey[(string) $pKey] = $duplicateRowKeysById[$dupIdStr];
            }
        }

        $dupParentKeys = array_values(array_unique($dupParentKeys, SORT_REGULAR));
        $qualifiedForeignKey = $relation->getQualifiedForeignKeyName();
        $relatedQuery = $relation->getRelated()->newQuery();

        if ($relation instanceof MorphOneOrMany) {
            $relatedQuery->where($relation->getQualifiedMorphType(), $relation->getMorphClass());
        }

        $queryKeys = $isHasOne
            ? array_values(array_unique(array_filter([$masterParentKey, ...$dupParentKeys], static fn (mixed $v): bool => $v !== null && $v !== ''), SORT_REGULAR))
            : $dupParentKeys;

        $countsByParentKey = [];

        if ($queryKeys !== []) {
            $grammar = $relatedQuery->getQuery()->getGrammar();
            $wrappedFk = $grammar->wrap($qualifiedForeignKey);

            $rows = $relatedQuery
                ->whereIn($qualifiedForeignKey, $queryKeys)
                ->selectRaw("{$wrappedFk} as tabula_fk, COUNT(*) as tabula_cnt")
                ->groupBy($qualifiedForeignKey)
                ->get();

            foreach ($rows as $row) {
                $fkVal = $row->tabula_fk ?? null;

                if ($fkVal !== null) {
                    $countsByParentKey[(string) $fkVal] = (int) ($row->tabula_cnt ?? 0);
                }
            }
        }

        $countsByRow = [];
        $totalDupCount = 0;
        $conflictDupRowKeys = [];

        foreach ($dupParentKeyByDupId as $dupIdStr => $pKey) {
            $cnt = $countsByParentKey[(string) $pKey] ?? 0;

            if ($cnt > 0) {
                $totalDupCount += $cnt;

                if (isset($duplicateRowKeysById[$dupIdStr])) {
                    $countsByRow[$duplicateRowKeysById[$dupIdStr]] = $cnt;
                    $conflictDupRowKeys[] = $duplicateRowKeysById[$dupIdStr];
                }
            }
        }

        $conflicts = [];

        if ($isHasOne && $impact->getReparentCallback() === null) {
            $masterCount = ($masterParentKey !== null && $masterParentKey !== '')
                ? ($countsByParentKey[(string) $masterParentKey] ?? 0)
                : 0;

            if (($masterCount > 0 && $totalDupCount > 0) || ($masterCount === 0 && $totalDupCount > 1)) {
                $conflicts[] = MergeConflict::blocker(
                    code: 'has_one_conflict',
                    message: "Cannot automatically re-parent [{$impact->getLabel()}] because multiple selected records own a linked child record.",
                    field: $impact->getRelation(),
                    rowKeys: $conflictDupRowKeys !== [] ? $conflictDupRowKeys : [$masterRowKeyId],
                );
            }
        }

        return [
            'relation' => $impact->getRelation(),
            'label' => $impact->getLabel(),
            'count' => $totalDupCount,
            'overlap_count' => 0,
            'description' => $impact->getDescription(),
            'counts_by_row' => $countsByRow,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, string>  $duplicateRowKeysById
     * @return array{
     *     relation: string,
     *     label: string,
     *     count: int,
     *     overlap_count: int,
     *     description: string|null,
     *     counts_by_row: array<string, int>,
     *     conflicts: list<MergeConflict>,
     * }
     */
    private static function previewBelongsToMany(
        MergeRelationImpact $impact,
        BelongsToMany $relation,
        Model $master,
        EloquentCollection $duplicates,
        array $duplicateRowKeysById,
    ): array {
        $parentKeyName = $relation->getParentKeyName();
        $foreignPivotKey = $relation->getForeignPivotKeyName();
        $relatedPivotKey = $relation->getRelatedPivotKeyName();
        $masterPivotKey = $master->getAttribute($parentKeyName);

        $dupPivotKeys = [];
        $dupRowKeyByPivotKey = [];

        foreach ($duplicates as $duplicate) {
            $pKey = $duplicate->getAttribute($parentKeyName);

            if ($pKey === null || $pKey === '') {
                continue;
            }

            $dupPivotKeys[] = $pKey;
            $dupIdStr = (string) $duplicate->getKey();

            if (isset($duplicateRowKeysById[$dupIdStr])) {
                $dupRowKeyByPivotKey[(string) $pKey] = $duplicateRowKeysById[$dupIdStr];
            }
        }

        $dupPivotKeys = array_values(array_unique($dupPivotKeys, SORT_REGULAR));

        if ($dupPivotKeys === []) {
            return [
                'relation' => $impact->getRelation(),
                'label' => $impact->getLabel(),
                'count' => 0,
                'overlap_count' => 0,
                'description' => $impact->getDescription(),
                'counts_by_row' => [],
                'conflicts' => [],
            ];
        }

        $masterQuery = $relation->newPivotStatement()
            ->where($foreignPivotKey, $masterPivotKey);

        if ($relation instanceof MorphToMany) {
            $masterQuery->where($relation->getMorphType(), $relation->getMorphClass());
        }

        $masterRelatedSet = [];

        if ($masterPivotKey !== null && $masterPivotKey !== '') {
            foreach ($masterQuery->pluck($relatedPivotKey) as $relId) {
                $masterRelatedSet[(string) $relId] = true;
            }
        }

        $dupQuery = $relation->newPivotStatement()
            ->whereIn($foreignPivotKey, $dupPivotKeys);

        if ($relation instanceof MorphToMany) {
            $dupQuery->where($relation->getMorphType(), $relation->getMorphClass());
        }

        $dupRows = $dupQuery->get([$foreignPivotKey, $relatedPivotKey]);

        $countsByRow = [];
        $migratableRelated = [];
        $overlapCount = 0;
        $overlapRowKeys = [];

        foreach ($dupRows as $row) {
            $fkStr = (string) ($row->{$foreignPivotKey} ?? '');
            $relStr = (string) ($row->{$relatedPivotKey} ?? '');

            if ($relStr === '') {
                continue;
            }

            if (isset($dupRowKeyByPivotKey[$fkStr])) {
                $rKey = $dupRowKeyByPivotKey[$fkStr];
                $countsByRow[$rKey] = ($countsByRow[$rKey] ?? 0) + 1;
            }

            if (isset($masterRelatedSet[$relStr]) || isset($migratableRelated[$relStr])) {
                $overlapCount++;

                if (isset($dupRowKeyByPivotKey[$fkStr])) {
                    $overlapRowKeys[$dupRowKeyByPivotKey[$fkStr]] = true;
                }
            } else {
                $migratableRelated[$relStr] = true;
            }
        }

        $migratableCount = count($migratableRelated);
        $conflicts = [];

        if ($impact->getPivotConflictMode() === 'fail' && $overlapCount > 0) {
            $conflicts[] = MergeConflict::blocker(
                code: 'pivot_conflict',
                message: "Relation [{$impact->getLabel()}] has {$overlapCount} overlapping link(s) between the selected records.",
                field: $impact->getRelation(),
                rowKeys: array_keys($overlapRowKeys),
            );
        }

        return [
            'relation' => $impact->getRelation(),
            'label' => $impact->getLabel(),
            'count' => $migratableCount,
            'overlap_count' => $overlapCount,
            'description' => $impact->getDescription(),
            'counts_by_row' => $countsByRow,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     */
    private static function reparentHasOneOrMany(
        MergeRelationImpact $impact,
        HasOneOrMany $relation,
        Model $master,
        EloquentCollection $duplicates,
    ): int {
        $isHasOne = $relation instanceof HasOne || $relation instanceof MorphOne;
        $localKeyName = $relation->getLocalKeyName();
        $foreignKeyName = $relation->getForeignKeyName();
        $qualifiedForeignKey = $relation->getQualifiedForeignKeyName();
        $masterParentKey = $master->getAttribute($localKeyName);

        $dupParentKeys = [];

        foreach ($duplicates as $duplicate) {
            $pKey = $duplicate->getAttribute($localKeyName);

            if ($pKey !== null && $pKey !== '') {
                $dupParentKeys[] = $pKey;
            }
        }

        $dupParentKeys = array_values(array_unique($dupParentKeys, SORT_REGULAR));

        if ($dupParentKeys === [] || $masterParentKey === null || $masterParentKey === '') {
            return 0;
        }

        if ($isHasOne) {
            $masterHasChildQuery = $relation->getRelated()->newQuery()
                ->where($qualifiedForeignKey, $masterParentKey);
            $dupChildQuery = $relation->getRelated()->newQuery()
                ->whereIn($qualifiedForeignKey, $dupParentKeys);

            if ($relation instanceof MorphOneOrMany) {
                $masterHasChildQuery->where($relation->getQualifiedMorphType(), $relation->getMorphClass());
                $dupChildQuery->where($relation->getQualifiedMorphType(), $relation->getMorphClass());
            }

            $masterCount = $masterHasChildQuery->count();
            $dupCount = $dupChildQuery->count();

            if (($masterCount > 0 && $dupCount > 0) || ($masterCount === 0 && $dupCount > 1)) {
                throw MergeConflictException::planMismatch(
                    "Cannot automatically re-parent [{$impact->getLabel()}] because multiple selected records own a linked child record.",
                );
            }

            if ($dupCount === 0) {
                return 0;
            }
        }

        $updateQuery = $relation->getRelated()->newQuery()
            ->whereIn($qualifiedForeignKey, $dupParentKeys);

        if ($relation instanceof MorphOneOrMany) {
            $updateQuery->where($relation->getQualifiedMorphType(), $relation->getMorphClass());
        }

        return (int) $updateQuery->update([
            $foreignKeyName => $masterParentKey,
        ]);
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     */
    private static function reparentBelongsToMany(
        MergeRelationImpact $impact,
        BelongsToMany $relation,
        Model $master,
        EloquentCollection $duplicates,
    ): int {
        $parentKeyName = $relation->getParentKeyName();
        $foreignPivotKey = $relation->getForeignPivotKeyName();
        $relatedPivotKey = $relation->getRelatedPivotKeyName();
        $masterPivotKey = $master->getAttribute($parentKeyName);

        $dupPivotKeys = [];
        $dupOrderIndex = [];

        foreach ($duplicates as $idx => $duplicate) {
            $pKey = $duplicate->getAttribute($parentKeyName);

            if ($pKey !== null && $pKey !== '') {
                $dupPivotKeys[] = $pKey;
                $dupOrderIndex[(string) $pKey] = $idx;
            }
        }

        $dupPivotKeys = array_values(array_unique($dupPivotKeys, SORT_REGULAR));

        if ($dupPivotKeys === [] || $masterPivotKey === null || $masterPivotKey === '') {
            return 0;
        }

        $masterQuery = $relation->newPivotStatement()
            ->where($foreignPivotKey, $masterPivotKey);

        if ($relation instanceof MorphToMany) {
            $masterQuery->where($relation->getMorphType(), $relation->getMorphClass());
        }

        $existingRelated = [];

        foreach ($masterQuery->pluck($relatedPivotKey) as $relId) {
            $existingRelated[(string) $relId] = true;
        }

        $dupQuery = $relation->newPivotStatement()
            ->whereIn($foreignPivotKey, $dupPivotKeys);

        if ($relation instanceof MorphToMany) {
            $dupQuery->where($relation->getMorphType(), $relation->getMorphClass());
        }

        $dupRows = $dupQuery->get()->all();

        // Sort deterministically by duplicate selection order so earlier duplicate wins extra pivot columns on conflict.
        usort($dupRows, static function (object $a, object $b) use ($foreignPivotKey, $dupOrderIndex): int {
            $ia = $dupOrderIndex[(string) ($a->{$foreignPivotKey} ?? '')] ?? PHP_INT_MAX;
            $ib = $dupOrderIndex[(string) ($b->{$foreignPivotKey} ?? '')] ?? PHP_INT_MAX;

            return $ia <=> $ib;
        });

        $explicitPivotCols = $relation->getPivotColumns();
        $dropAutoId = $foreignPivotKey !== 'id'
            && $relatedPivotKey !== 'id'
            && ! in_array('id', $explicitPivotCols, true);

        $rowsToInsert = [];
        $overlapCount = 0;

        foreach ($dupRows as $row) {
            $relVal = $row->{$relatedPivotKey} ?? null;
            $relStr = (string) ($relVal ?? '');

            if ($relStr === '') {
                continue;
            }

            if (isset($existingRelated[$relStr])) {
                $overlapCount++;

                continue;
            }

            $existingRelated[$relStr] = true;
            $attributes = (array) $row;

            if ($dropAutoId) {
                unset($attributes['id']);
            }

            $attributes[$foreignPivotKey] = $masterPivotKey;
            $rowsToInsert[] = $attributes;
        }

        if ($impact->getPivotConflictMode() === 'fail' && $overlapCount > 0) {
            throw MergeConflictException::planMismatch(
                "Relation [{$impact->getLabel()}] has {$overlapCount} overlapping link(s) between the selected records.",
            );
        }

        if ($rowsToInsert !== []) {
            foreach (array_chunk($rowsToInsert, 200) as $chunk) {
                $relation->newPivotStatement()->insert($chunk);
            }
        }

        $deleteQuery = $relation->newPivotStatement()
            ->whereIn($foreignPivotKey, $dupPivotKeys);

        if ($relation instanceof MorphToMany) {
            $deleteQuery->where($relation->getMorphType(), $relation->getMorphClass());
        }

        $deleteQuery->delete();

        return count($rowsToInsert);
    }

    private static function invokeCustomReparent(Closure $callback, MergeExecutionContext $context): mixed
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params !== []) {
            $firstType = $params[0]->getType();

            if ($firstType instanceof ReflectionNamedType && is_a(MergeExecutionContext::class, $firstType->getName(), true)) {
                return $callback($context);
            }
        }

        return $callback($context->master, $context->duplicates, $context, $context->request);
    }
}
