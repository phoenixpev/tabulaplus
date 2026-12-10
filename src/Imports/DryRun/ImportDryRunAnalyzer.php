<?php

declare(strict_types=1);

namespace Tabula\Imports\DryRun;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Enums\ImportMatchMode;
use Tabula\Events\ImportDryRunCompleted;
use Tabula\Imports\ImportChunkContext;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportRelationResolver;
use Tabula\Imports\ImportRelationSpec;
use Tabula\Support\ScalarNormalizer;

/**
 * Computes read-only insert/update/skip breakdowns for validated import rows without modifying the database.
 */
final class ImportDryRunAnalyzer
{
    private const int UPSERT_WHERE_IN_CHUNK_SIZE = 500;

    public function __construct(
        private readonly ImportRelationResolver $relationResolver = new ImportRelationResolver,
    ) {}

    /**
     * Analyze validated and invalid row counts under the resolved ImportMatchMode using scoped read-only queries.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $validRows
     * @return array{
     *     total: int,
     *     inserts: int,
     *     updates: int,
     *     skips: int,
     *     invalid: int,
     *     computed_at: string,
     *     approximate?: bool,
     * }
     */
    public function analyze(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $validRows,
        int $invalidCount,
        ImportMatchMode $matchMode,
        Request $request,
        ?string $profileId = null,
        ?string $tenantScope = null,
    ): array {
        $total = count($validRows) + max(0, $invalidCount);
        $upsertBy = $importConfig->getUpsertBy();
        $computedAt = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        if ($validRows === []) {
            $result = [
                'total' => $total,
                'inserts' => 0,
                'updates' => 0,
                'skips' => 0,
                'invalid' => max(0, $invalidCount),
                'computed_at' => $computedAt,
            ];

            $this->dispatchCompleted($table->name(), $matchMode, $result, false, $profileId, $tenantScope, $request);

            return $result;
        }

        if ($upsertBy === [] || $matchMode === ImportMatchMode::InsertOnly) {
            $result = [
                'total' => $total,
                'inserts' => count($validRows),
                'updates' => 0,
                'skips' => 0,
                'invalid' => max(0, $invalidCount),
                'computed_at' => $computedAt,
            ];

            $this->dispatchCompleted($table->name(), $matchMode, $result, false, $profileId, $tenantScope, $request);

            return $result;
        }

        $scopeAttributes = $importConfig->resolveFillScope($request);
        $inserts = 0;
        $updates = 0;
        $skips = 0;

        if (count($upsertBy) === 1) {
            [$inserts, $updates, $skips] = $this->analyzeSingleUpsertColumn(
                $table,
                $importConfig,
                $validRows,
                $upsertBy[0],
                $scopeAttributes,
                $matchMode,
                $request,
            );
        } else {
            [$inserts, $updates, $skips] = $this->analyzeCompositeUpsert(
                $table,
                $importConfig,
                $validRows,
                $upsertBy,
                $scopeAttributes,
                $matchMode,
                $request,
            );
        }

        $result = [
            'total' => $total,
            'inserts' => $inserts,
            'updates' => $updates,
            'skips' => $skips,
            'invalid' => max(0, $invalidCount),
            'computed_at' => $computedAt,
        ];

        $this->dispatchCompleted($table->name(), $matchMode, $result, false, $profileId, $tenantScope, $request);

        return $result;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $validRows
     * @param  array<string, mixed>  $scopeAttributes
     * @return array{0: int, 1: int, 2: int}
     */
    private function analyzeSingleUpsertColumn(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $validRows,
        string $upsertColumn,
        array $scopeAttributes,
        ImportMatchMode $matchMode,
        Request $request,
    ): array {
        $baseQuery = $table->query();
        $rootModel = $baseQuery->getModel();
        $qualified = $rootModel->qualifyColumn($upsertColumn);
        $hasRelations = $this->configHasRelations($importConfig);

        $context = new ImportChunkContext(
            hasRelations: $hasRelations,
            rootModel: $rootModel,
            scopeAttributes: $scopeAttributes,
            upsertColumn: $upsertColumn,
        );

        if ($hasRelations) {
            $this->relationResolver->prefetchForChunk($importConfig, $validRows, $request, $rootModel, $context);
        }

        $rowKeys = [];
        $keysToFetch = [];

        foreach ($validRows as $idx => $row) {
            $attributes = $this->resolveReadOnlyRowAttributes($importConfig, $row, $rootModel, $context, $scopeAttributes);
            $val = $attributes[$upsertColumn] ?? null;
            $norm = ImportExecutor::normalizeUpsertKey($val);
            $rowKeys[$idx] = $norm;

            if ($norm !== null) {
                $keysToFetch[$norm] = $val;
            }
        }

        /** @var array<string, true> $existingInDb */
        $existingInDb = [];

        foreach (array_chunk(array_keys($keysToFetch), self::UPSERT_WHERE_IN_CHUNK_SIZE) as $normBatch) {
            $rawBatch = [];

            foreach ($normBatch as $normKey) {
                $rawBatch[] = ImportExecutor::unwrapUpsertQueryValue($keysToFetch[$normKey]);
            }

            $found = (clone $baseQuery)->whereIn($qualified, $rawBatch)->get([$qualified]);

            foreach ($found as $model) {
                $attrNorm = ImportExecutor::normalizeUpsertKey($model->getAttribute($upsertColumn));
                $rawNorm = ImportExecutor::normalizeUpsertKey($model->getRawOriginal($upsertColumn));

                if ($attrNorm !== null) {
                    $existingInDb[$attrNorm] = true;
                }

                if ($rawNorm !== null) {
                    $existingInDb[$rawNorm] = true;
                }
            }
        }

        $inserts = 0;
        $updates = 0;
        $skips = 0;
        /** @var array<string, true> $createdInBatch */
        $createdInBatch = [];

        foreach ($validRows as $idx => $_) {
            $norm = $rowKeys[$idx] ?? null;
            $existsInDb = $norm !== null && isset($existingInDb[$norm]);
            $seenAsCreated = $norm !== null && isset($createdInBatch[$norm]);

            [$action, $createsNew] = $this->classifyRow($existsInDb || $seenAsCreated, $matchMode);

            if ($action === 'insert') {
                $inserts++;

                if ($createsNew && $norm !== null) {
                    $createdInBatch[$norm] = true;
                }
            } elseif ($action === 'update') {
                $updates++;
            } else {
                $skips++;
            }
        }

        return [$inserts, $updates, $skips];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>  $validRows
     * @param  list<string>  $upsertBy
     * @param  array<string, mixed>  $scopeAttributes
     * @return array{0: int, 1: int, 2: int}
     */
    private function analyzeCompositeUpsert(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $validRows,
        array $upsertBy,
        array $scopeAttributes,
        ImportMatchMode $matchMode,
        Request $request,
    ): array {
        $baseQuery = $table->query();
        $rootModel = $baseQuery->getModel();
        $hasRelations = $this->configHasRelations($importConfig);

        $context = new ImportChunkContext(
            hasRelations: $hasRelations,
            rootModel: $rootModel,
            scopeAttributes: $scopeAttributes,
            upsertColumn: null,
        );

        if ($hasRelations) {
            $this->relationResolver->prefetchForChunk($importConfig, $validRows, $request, $rootModel, $context);
        }

        /** @var array<int, array<string, mixed>> $rowAttributes */
        $rowAttributes = [];
        /** @var array<int, string|null> $rowSignatures */
        $rowSignatures = [];
        /** @var array<int, array<string, string>> $rowTupleParts */
        $rowTupleParts = [];
        /** @var list<int> $completeIndices */
        $completeIndices = [];

        foreach ($validRows as $idx => $row) {
            $attributes = $this->resolveReadOnlyRowAttributes($importConfig, $row, $rootModel, $context, $scopeAttributes);
            $rowAttributes[$idx] = $attributes;

            $tupleParts = [];
            $complete = true;

            foreach ($upsertBy as $keyColumn) {
                $norm = array_key_exists($keyColumn, $attributes)
                    ? ImportExecutor::normalizeUpsertKey($attributes[$keyColumn])
                    : null;

                if ($norm === null) {
                    $complete = false;

                    break;
                }

                $tupleParts[$keyColumn] = $norm;
            }

            if (! $complete) {
                $rowSignatures[$idx] = null;

                continue;
            }

            $rowTupleParts[$idx] = $tupleParts;
            $rowSignatures[$idx] = implode("\0", array_values($tupleParts));
            $completeIndices[] = $idx;
        }

        /** @var array<string, true> $existingTuples */
        $existingTuples = [];

        if ($completeIndices !== []) {
            $selectCols = array_values(array_unique(array_map(
                static fn (string $col): string => $rootModel->qualifyColumn($col),
                $upsertBy,
            )));

            foreach (array_chunk($completeIndices, self::UPSERT_WHERE_IN_CHUNK_SIZE) as $batchIndices) {
                /** @var array<string, array<string, mixed>> $distinctByCol */
                $distinctByCol = [];

                foreach ($upsertBy as $keyColumn) {
                    $distinctByCol[$keyColumn] = [];
                }

                foreach ($batchIndices as $idx) {
                    $attrs = $rowAttributes[$idx];

                    foreach ($upsertBy as $keyColumn) {
                        $norm = $rowTupleParts[$idx][$keyColumn];
                        $distinctByCol[$keyColumn][$norm] = ImportExecutor::unwrapUpsertQueryValue($attrs[$keyColumn]);
                    }
                }

                $lookupQuery = clone $baseQuery;

                foreach ($upsertBy as $keyColumn) {
                    $qualified = $rootModel->qualifyColumn($keyColumn);
                    $vals = array_values($distinctByCol[$keyColumn]);

                    if (count($vals) === 1) {
                        $lookupQuery->where($qualified, $vals[0]);
                    } else {
                        $lookupQuery->whereIn($qualified, $vals);
                    }
                }

                foreach ($lookupQuery->get($selectCols) as $foundModel) {
                    $this->registerModelTupleSignatures($foundModel, $upsertBy, $existingTuples);
                }
            }
        }

        $inserts = 0;
        $updates = 0;
        $skips = 0;
        /** @var array<string, true> $createdInBatch */
        $createdInBatch = [];

        foreach ($validRows as $idx => $_) {
            $signature = $rowSignatures[$idx] ?? null;

            if ($signature === null) {
                [$action] = $this->classifyRow(false, $matchMode);

                if ($action === 'insert') {
                    $inserts++;
                } elseif ($action === 'update') {
                    $updates++;
                } else {
                    $skips++;
                }

                continue;
            }

            $exists = isset($existingTuples[$signature]) || isset($createdInBatch[$signature]);
            [$action, $createsNew] = $this->classifyRow($exists, $matchMode);

            if ($action === 'insert') {
                $inserts++;

                if ($createsNew) {
                    $createdInBatch[$signature] = true;
                }
            } elseif ($action === 'update') {
                $updates++;
            } else {
                $skips++;
            }
        }

        return [$inserts, $updates, $skips];
    }

    /**
     * Resolve root model attributes strictly from read-only prefetched relation maps, targetAttribute remapping, and fillScope.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $scopeAttributes
     * @return array<string, mixed>
     */
    private function resolveReadOnlyRowAttributes(
        ImportConfig $importConfig,
        array $row,
        Model $rootModel,
        ImportChunkContext $context,
        array $scopeAttributes,
    ): array {
        $attributes = $row;
        unset($attributes['_child_sheets']);

        foreach ($importConfig->getColumns() as $column) {
            $colKey = $column->getKey();
            $spec = $column->getRelationSpec();

            if ($spec !== null) {
                if (! array_key_exists($colKey, $attributes)) {
                    continue;
                }

                if ($spec->isPostSave()) {
                    unset($attributes[$colKey]);

                    continue;
                }

                if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO) {
                    $rawValue = $attributes[$colKey];
                    $foreignKey = $this->relationResolver->resolveBelongsToForeignKey($colKey, $spec, $rootModel, $context);

                    if ($colKey !== $foreignKey) {
                        unset($attributes[$colKey]);
                    }

                    if ($rawValue === null || $rawValue === '') {
                        $attributes[$foreignKey] = null;

                        continue;
                    }

                    $token = ScalarNormalizer::toNullableString($rawValue);
                    $parent = $token !== null ? ($context->belongsToMaps[$colKey][$token] ?? null) : null;
                    $attributes[$foreignKey] = $parent instanceof Model ? $parent->getKey() : null;

                    continue;
                }

                if ($spec->kind === ImportRelationSpec::KIND_MORPH_TO) {
                    $rawValue = $attributes[$colKey];
                    $cacheKey = $rootModel::class.'|'.((string) $spec->relation).'|'.($spec->typeColumn ?? '').'|'.($spec->idColumn ?? '');
                    $snake = Str::snake((string) $spec->relation);
                    [$typeColumn, $idColumn] = $context->morphToColumnCache[$cacheKey] ?? [
                        $spec->typeColumn ?? "{$snake}_type",
                        $spec->idColumn ?? "{$snake}_id",
                    ];
                    unset($attributes[$colKey]);

                    if ($rawValue !== null && $rawValue !== '' && is_scalar($rawValue) && ! is_bool($rawValue) && str_contains((string) $rawValue, $spec->delimiter)) {
                        [$rawAlias, $rawLookup] = explode($spec->delimiter, (string) $rawValue, 2);
                        $alias = trim($rawAlias);
                        $lookupValue = trim($rawLookup);
                        $resolvedMorph = ($alias !== '' && $lookupValue !== '')
                            ? ($context->morphToMaps[$colKey][$alias][$lookupValue] ?? null)
                            : null;

                        if (is_array($resolvedMorph)) {
                            $attributes[$typeColumn] = $resolvedMorph[0];
                            $attributes[$idColumn] = $resolvedMorph[1];
                        } else {
                            $attributes[$typeColumn] = null;
                            $attributes[$idColumn] = null;
                        }
                    } else {
                        $attributes[$typeColumn] = null;
                        $attributes[$idColumn] = null;
                    }
                }

                continue;
            }

            if ($column->isAfterSaveOnly()) {
                unset($attributes[$colKey]);

                continue;
            }

            $targetAttr = $column->getTargetAttribute();

            if ($targetAttr !== null && array_key_exists($colKey, $attributes)) {
                $val = $attributes[$colKey];

                if ($targetAttr !== $colKey) {
                    unset($attributes[$colKey]);
                }

                $attributes[$targetAttr] = $val;
            }
        }

        return array_merge($attributes, $scopeAttributes);
    }

    /**
     * @param  list<string>  $upsertBy
     * @param  array<string, true>  $existingTuples
     */
    private function registerModelTupleSignatures(Model $model, array $upsertBy, array &$existingTuples): void
    {
        $signatures = [''];

        foreach ($upsertBy as $col) {
            $candidates = [];
            $attrNorm = ImportExecutor::normalizeUpsertKey($model->getAttribute($col));
            $rawNorm = ImportExecutor::normalizeUpsertKey($model->getRawOriginal($col));

            if ($attrNorm !== null) {
                $candidates[$attrNorm] = $attrNorm;
            }

            if ($rawNorm !== null) {
                $candidates[$rawNorm] = $rawNorm;
            }

            if ($candidates === []) {
                return;
            }

            $nextSignatures = [];

            foreach ($signatures as $prefix) {
                foreach ($candidates as $candidate) {
                    $nextSignatures[] = $prefix === '' ? $candidate : $prefix."\0".$candidate;

                    if (count($nextSignatures) >= 32) {
                        break 2;
                    }
                }
            }

            $signatures = $nextSignatures;
        }

        foreach ($signatures as $sig) {
            $existingTuples[$sig] = true;
        }
    }

    private function configHasRelations(ImportConfig $importConfig): bool
    {
        foreach ($importConfig->getColumns() as $column) {
            if ($column->hasRelationSpec()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: 'insert'|'update'|'skip', 1: bool}
     */
    private function classifyRow(bool $exists, ImportMatchMode $matchMode): array
    {
        return match ($matchMode) {
            ImportMatchMode::InsertOnly => ['insert', false],
            ImportMatchMode::Upsert => $exists ? ['update', false] : ['insert', true],
            ImportMatchMode::UpdateOnly => $exists ? ['update', false] : ['skip', false],
            ImportMatchMode::SkipDuplicates => $exists ? ['skip', false] : ['insert', true],
        };
    }

    /**
     * @param  array{total: int, inserts: int, updates: int, skips: int, invalid: int, computed_at: string}  $result
     */
    private function dispatchCompleted(
        string $tableName,
        ImportMatchMode $matchMode,
        array $result,
        bool $approximate,
        ?string $profileId,
        ?string $tenantScope,
        Request $request,
    ): void {
        ImportDryRunCompleted::dispatch(
            tableName: $tableName,
            matchMode: $matchMode->value,
            total: $result['total'],
            inserts: $result['inserts'],
            updates: $result['updates'],
            skips: $result['skips'],
            invalid: $result['invalid'],
            approximate: $approximate,
            profileId: $profileId,
            tenantScope: $tenantScope,
            user: $request->user(),
        );
    }
}
