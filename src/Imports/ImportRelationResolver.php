<?php

declare(strict_types=1);

namespace Tabula\Imports;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use Tabula\Columns\Column;
use Tabula\Support\SchemaColumnCache;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Batched dry-run lookup validator and transactional pre-save/post-save Eloquent relationship resolver for imports.
 */
final class ImportRelationResolver
{
    private const int WHERE_IN_CHUNK_SIZE = 500;

    private const int SCOPE_QUERY_ONLY = 0;

    private const int SCOPE_QUERY_REQUEST = 1;

    private const int SCOPE_QUERY_ALIAS = 2;

    private const int SCOPE_QUERY_REQUEST_ALIAS = 3;

    private const int SCOPE_QUERY_ALIAS_REQUEST = 4;

    private const int DEFAULTS_NO_ARGS = 0;

    private const int DEFAULTS_REQUEST_ONLY = 1;

    private const int DEFAULTS_ROW_REQUEST = 2;

    private const int DEFAULTS_VALUE_REQUEST = 3;

    private const int DEFAULTS_VALUE_ROW_REQUEST = 4;

    /** @var WeakMap<Closure, int> */
    private readonly WeakMap $scopeSignatureCache;

    /** @var WeakMap<Closure, int> */
    private readonly WeakMap $createDefaultsSignatureCache;

    /** @var array<string, array<string, bool>> */
    private array $safeRelationMethodCache = [];

    /** @var array<string, string> */
    private array $belongsToFkCache = [];

    /** @var array<string, array{0: string, 1: string}> */
    private array $morphToColumnCache = [];

    public function __construct()
    {
        $this->scopeSignatureCache = new WeakMap;
        $this->createDefaultsSignatureCache = new WeakMap;
    }

    /**
     * Prefetch belongsTo, morphTo, and belongsToMany lookup maps plus relation metadata once per chunk.
     *
     * @param  list<array<string, mixed>>  $chunkRows
     */
    public function prefetchForChunk(
        ImportConfig $config,
        array $chunkRows,
        Request $request,
        ?Model $rootModel,
        ImportChunkContext $context,
    ): void {
        if ($chunkRows === []) {
            return;
        }

        foreach ($config->getColumns() as $column) {
            $spec = $column->getRelationSpec();

            if ($spec === null) {
                continue;
            }

            $colKey = $column->getKey();

            if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO) {
                $this->resolveBelongsToForeignKey($colKey, $spec, $rootModel, $context);
                $context->prefetchedBelongsToColumns[$colKey] = true;
                $context->belongsToMaps[$colKey] = [];

                $tokens = [];

                foreach ($chunkRows as $row) {
                    $val = $row[$colKey] ?? null;

                    if ($val === null || $val === '') {
                        continue;
                    }

                    $norm = $this->normalizeScalarLookupValue($val);

                    if ($norm !== null) {
                        $tokens[$norm] = $val instanceof UnitEnum ? $norm : $val;
                    }
                }

                if ($tokens === []) {
                    continue;
                }

                /** @var class-string<Model> $modelClass */
                $modelClass = $spec->modelClass;
                $targetPrototype = new $modelClass;
                $qualifiedLookup = $targetPrototype->qualifyColumn($spec->lookupColumn);

                foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                    $query = $modelClass::query();
                    $this->applyScope($query, $spec->scope, $request);

                    foreach ($query->whereIn($qualifiedLookup, $batch)->get() as $found) {
                        $norm = $this->normalizeScalarLookupValue($found->getAttribute($spec->lookupColumn));

                        if ($norm !== null && ! isset($context->belongsToMaps[$colKey][$norm])) {
                            $context->belongsToMaps[$colKey][$norm] = $found;
                        }
                    }
                }

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_MORPH_TO) {
                $this->resolveMorphToColumns($spec, $rootModel, $context);
                $context->prefetchedMorphToColumns[$colKey] = true;
                $context->morphToMaps[$colKey] = [];

                /** @var array<string, array<string, string>> $tokensByAlias */
                $tokensByAlias = [];

                foreach ($chunkRows as $row) {
                    $parsed = $this->parseMorphToValue($row[$colKey] ?? null, $spec->delimiter);

                    if ($parsed === null) {
                        continue;
                    }

                    [$alias, $lookupValue] = $parsed;

                    if (! array_key_exists($alias, $spec->morphMap)) {
                        continue;
                    }

                    $tokensByAlias[$alias][$lookupValue] = $lookupValue;
                }

                foreach ($tokensByAlias as $alias => $tokens) {
                    $targetClass = $spec->morphMap[$alias];
                    $targetPrototype = new $targetClass;
                    $qualifiedLookup = $targetPrototype->qualifyColumn($spec->lookupColumn);
                    $morphAlias = Relation::getMorphAlias($targetClass);
                    $context->morphToMaps[$colKey][$alias] = [];

                    foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                        $query = $targetClass::query();
                        $this->applyScope($query, $spec->scope, $request, $alias);

                        foreach ($query->whereIn($qualifiedLookup, $batch)->get() as $found) {
                            $norm = $this->normalizeScalarLookupValue($found->getAttribute($spec->lookupColumn));

                            if ($norm !== null && ! isset($context->morphToMaps[$colKey][$alias][$norm])) {
                                $context->morphToMaps[$colKey][$alias][$norm] = [$morphAlias, $found->getKey()];
                            }
                        }
                    }
                }

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY) {
                $context->prefetchedBelongsToManyColumns[$colKey] = true;
                $context->belongsToManyMaps[$colKey] = [];

                $tokens = [];

                foreach ($chunkRows as $row) {
                    foreach ($this->tokenizeMultiValue($row[$colKey] ?? null, $spec->separator) as $token) {
                        $tokens[$token] = $token;
                    }
                }

                if ($tokens === []) {
                    continue;
                }

                /** @var class-string<Model> $modelClass */
                $modelClass = $spec->modelClass;
                $relatedPrototype = new $modelClass;
                $qualifiedLookup = $relatedPrototype->qualifyColumn($spec->lookupColumn);

                foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                    $query = $modelClass::query();
                    $this->applyScope($query, $spec->scope, $request);

                    foreach ($query->whereIn($qualifiedLookup, $batch)->get() as $found) {
                        $norm = $this->normalizeScalarLookupValue($found->getAttribute($spec->lookupColumn));

                        if ($norm !== null && ! array_key_exists($norm, $context->belongsToManyMaps[$colKey])) {
                            $context->belongsToManyMaps[$colKey][$norm] = $found->getKey();
                        }
                    }
                }
            }
        }
    }

    /**
     * Prefetch lookup existence sets using one batched whereIn() query per relation column (or per morphTo alias).
     *
     * @param  list<array<string, mixed>>  $mappedRows
     * @return array<string, array<string, mixed>>
     */
    public function prefetchLookups(ImportConfig $importConfig, array $mappedRows, Request $request): array
    {
        if ($mappedRows === []) {
            return [];
        }

        $prefetched = [];

        foreach ($importConfig->getColumns() as $column) {
            $spec = $column->getRelationSpec();

            if ($spec === null) {
                continue;
            }

            $colKey = $column->getKey();

            if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO) {
                if ($spec->createIfMissing) {
                    continue;
                }

                $tokens = [];

                foreach ($mappedRows as $row) {
                    $val = $row[$colKey] ?? null;

                    if ($val === null || $val === '' || ! is_scalar($val) || is_bool($val)) {
                        continue;
                    }

                    $tokens[(string) $val] = $val;
                }

                if ($tokens === []) {
                    continue;
                }

                /** @var class-string<Model> $modelClass */
                $modelClass = $spec->modelClass;
                $prefetched[$colKey] = $this->fetchLookupSet(
                    $modelClass,
                    $spec->lookupColumn,
                    array_values($tokens),
                    $spec->scope,
                    $request,
                );

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY) {
                if ($spec->createIfMissing) {
                    continue;
                }

                $tokens = [];

                foreach ($mappedRows as $row) {
                    foreach ($this->tokenizeMultiValue($row[$colKey] ?? null, $spec->separator) as $token) {
                        $tokens[$token] = $token;
                    }
                }

                if ($tokens === []) {
                    continue;
                }

                /** @var class-string<Model> $modelClass */
                $modelClass = $spec->modelClass;
                $prefetched[$colKey] = $this->fetchLookupSet(
                    $modelClass,
                    $spec->lookupColumn,
                    array_values($tokens),
                    $spec->scope,
                    $request,
                );

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_MORPH_TO) {
                /** @var array<string, array<string, string>> $tokensByAlias */
                $tokensByAlias = [];

                foreach ($mappedRows as $row) {
                    $parsed = $this->parseMorphToValue($row[$colKey] ?? null, $spec->delimiter);

                    if ($parsed === null) {
                        continue;
                    }

                    [$alias, $lookupValue] = $parsed;

                    if (! array_key_exists($alias, $spec->morphMap)) {
                        continue;
                    }

                    $tokensByAlias[$alias][$lookupValue] = $lookupValue;
                }

                foreach ($tokensByAlias as $alias => $tokens) {
                    $targetClass = $spec->morphMap[$alias];
                    $prefetched[$colKey][$alias] = $this->fetchLookupSet(
                        $targetClass,
                        $spec->lookupColumn,
                        array_values($tokens),
                        $spec->scope,
                        $request,
                        $alias,
                    );
                }

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_NESTED_RELATION) {
                if ($spec->createIfMissing) {
                    continue;
                }

                $parentTokens = [];
                $childTokens = [];

                foreach ($mappedRows as $row) {
                    foreach ($this->tokenizeMultiValue($row[$colKey] ?? null, $spec->separator) as $item) {
                        $parsed = $this->parseNestedValue($item, $spec->pathDelimiter);

                        if ($parsed === null) {
                            continue;
                        }

                        [$pToken, $cToken] = $parsed;
                        $parentTokens[$pToken] = $pToken;
                        $childTokens[$cToken] = $cToken;
                    }
                }

                if ($parentTokens === [] || $childTokens === []) {
                    continue;
                }

                [$parentRel, $childRel] = explode('.', (string) $spec->relation, 2);
                /** @var class-string<Model> $parentClass */
                $parentClass = $spec->parentModelClass;
                /** @var class-string<Model> $childClass */
                $childClass = $spec->childModelClass;
                $parentPrototype = new $parentClass;
                $childPrototype = new $childClass;

                $parentQuery = $parentClass::query();
                $this->applyScope($parentQuery, $spec->scope, $request);
                $parents = $parentQuery
                    ->whereIn($parentPrototype->qualifyColumn($spec->parentLookup), array_values($parentTokens))
                    ->get();

                $childTokenValues = array_values($childTokens);

                if ($parents->isNotEmpty() && $this->isSafeRelation($parentPrototype, $childRel)) {
                    $qualifiedChildLookup = $childPrototype->qualifyColumn($spec->childLookup);
                    $parents->load([
                        $childRel => static function (Relation $rel) use ($qualifiedChildLookup, $childTokenValues): void {
                            $rel->whereIn($qualifiedChildLookup, $childTokenValues);
                        },
                    ]);
                }

                $lookup = [
                    'parents' => [],
                    'children_by_parent' => [],
                ];

                foreach ($parents as $parent) {
                    $parentKey = $this->normalizeScalarLookupValue($parent->getAttribute($spec->parentLookup));

                    if ($parentKey === null) {
                        continue;
                    }

                    $lookup['parents'][$parentKey] = true;
                    $lookup['children_by_parent'][$parentKey] ??= [];

                    if ($parent->relationLoaded($childRel)) {
                        $children = $parent->getRelation($childRel);

                        if ($children instanceof Model) {
                            $children = [$children];
                        }

                        if (is_iterable($children)) {
                            foreach ($children as $child) {
                                if (! $child instanceof Model) {
                                    continue;
                                }

                                $childKey = $this->normalizeScalarLookupValue($child->getAttribute($spec->childLookup));

                                if ($childKey !== null) {
                                    $lookup['children_by_parent'][$parentKey][$childKey] = true;
                                }
                            }
                        }
                    }
                }

                $prefetched[$colKey] = $lookup;
            }
        }

        return $prefetched;
    }

    /**
     * Validate a single column value against prefetched lookup sets using plain-English error messages.
     *
     * @param  array<string, array<string, mixed>>  $prefetched
     * @return list<string>
     */
    public function validateRowColumn(ImportColumn $column, mixed $value, array $prefetched): array
    {
        $spec = $column->getRelationSpec();

        if ($spec === null || $value === null || $value === '') {
            return [];
        }

        $colKey = $column->getKey();
        $label = $column->getLabel();

        if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO) {
            if ($spec->createIfMissing) {
                return [];
            }

            $token = is_scalar($value) && ! is_bool($value) ? (string) $value : '';

            if ($token === '' || ! isset($prefetched[$colKey][$token])) {
                return ["No matching {$label} found for '{$token}'."];
            }

            return [];
        }

        if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY) {
            if ($spec->createIfMissing) {
                return [];
            }

            $tokens = $this->tokenizeMultiValue($value, $spec->separator);

            if ($tokens === []) {
                return [];
            }

            $missing = [];

            foreach ($tokens as $token) {
                if (! isset($prefetched[$colKey][$token])) {
                    $missing[] = $token;
                }
            }

            if ($missing !== []) {
                $missingList = implode(', ', $missing);

                return ["Unknown {$label}: {$missingList}."];
            }

            return [];
        }

        if ($spec->kind === ImportRelationSpec::KIND_MORPH_TO) {
            $parsed = $this->parseMorphToValue($value, $spec->delimiter);

            if ($parsed === null) {
                return ["Invalid {$label} format. Expected 'type{$spec->delimiter}value'."];
            }

            [$alias, $lookupValue] = $parsed;

            if (! array_key_exists($alias, $spec->morphMap)) {
                return ["Unknown {$label} type '{$alias}'."];
            }

            if (! isset($prefetched[$colKey][$alias][$lookupValue])) {
                return ["No matching {$alias} found for '{$lookupValue}'."];
            }

            return [];
        }

        if ($spec->kind === ImportRelationSpec::KIND_NESTED_RELATION) {
            $tokens = $this->tokenizeMultiValue($value, $spec->separator);

            if ($tokens === []) {
                return [];
            }

            $errors = [];

            foreach ($tokens as $token) {
                $parsed = $this->parseNestedValue($token, $spec->pathDelimiter);

                if ($parsed === null) {
                    $errors[] = "Invalid {$label} format '{$token}'. Expected 'Parent{$spec->pathDelimiter}Child'.";

                    continue;
                }

                if ($spec->createIfMissing) {
                    continue;
                }

                [$pToken, $cToken] = $parsed;

                if (! isset($prefetched[$colKey]['parents'][$pToken])) {
                    $errors[] = "Unknown {$label} parent '{$pToken}'.";
                } elseif (! isset($prefetched[$colKey]['children_by_parent'][$pToken][$cToken])) {
                    $errors[] = "Unknown {$label} child '{$cToken}' under '{$pToken}'.";
                }
            }

            return array_values(array_unique($errors));
        }

        return [];
    }

    /**
     * Separate post-save relation payloads and resolve pre-save belongsTo/morphTo columns into root model attributes.
     *
     * @param  array<string, mixed>  $validatedRow
     * @return array{
     *     attributes: array<string, mixed>,
     *     post_save: list<array{column: ImportColumn, value: mixed}>,
     * }
     */
    public function prepareRow(
        ImportConfig $importConfig,
        array $validatedRow,
        Request $request,
        ?Model $rootModel = null,
        ?ImportChunkContext $context = null,
    ): array {
        $attributes = $validatedRow;
        $postSave = [];

        foreach ($importConfig->getColumns() as $column) {
            $spec = $column->getRelationSpec();

            if ($spec === null) {
                continue;
            }

            $colKey = $column->getKey();

            if (! array_key_exists($colKey, $attributes)) {
                continue;
            }

            if ($spec->isPostSave()) {
                $postSave[] = [
                    'column' => $column,
                    'value' => $attributes[$colKey],
                ];
                unset($attributes[$colKey]);

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO) {
                $rawValue = $attributes[$colKey];
                $foreignKey = $this->resolveBelongsToForeignKey($colKey, $spec, $rootModel, $context);

                if ($colKey !== $foreignKey) {
                    unset($attributes[$colKey]);
                }

                if ($rawValue === null || $rawValue === '') {
                    $attributes[$foreignKey] = null;

                    continue;
                }

                $related = $this->resolveOrCreateBelongsTo($column, $spec, $rawValue, $validatedRow, $request, $context);
                $attributes[$foreignKey] = $related->getKey();

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_MORPH_TO) {
                $rawValue = $attributes[$colKey];
                [$typeColumn, $idColumn] = $this->resolveMorphToColumns($spec, $rootModel, $context);
                unset($attributes[$colKey]);

                if ($rawValue === null || $rawValue === '') {
                    $attributes[$typeColumn] = null;
                    $attributes[$idColumn] = null;

                    continue;
                }

                [$morphType, $morphId] = $this->resolveMorphToTarget($column, $spec, $rawValue, $request, $context);
                $attributes[$typeColumn] = $morphType;
                $attributes[$idColumn] = $morphId;
            }
        }

        return [
            'attributes' => $attributes,
            'post_save' => $postSave,
        ];
    }

    /**
     * Persist post-save child and pivot relationships on the saved root model inside the active transaction.
     *
     * @param  list<array{column: ImportColumn, value: mixed}>  $postSaveItems
     * @param  array<string, mixed>  $rowAttributes
     */
    public function applyPostSave(
        Model $model,
        array $postSaveItems,
        bool $wasUpdated,
        array $rowAttributes,
        Request $request,
        ?ImportChunkContext $context = null,
    ): void {
        /** @var array<string, list<array{column: ImportColumn, spec: ImportRelationSpec, value: mixed}>> $singleChildGroups */
        $singleChildGroups = [];
        /** @var list<array{column: ImportColumn, spec: ImportRelationSpec, value: mixed}> $otherItems */
        $otherItems = [];

        foreach ($postSaveItems as $item) {
            $column = $item['column'];
            $spec = $column->getRelationSpec();

            if ($spec === null) {
                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_HAS_ONE || $spec->kind === ImportRelationSpec::KIND_MORPH_ONE) {
                $singleChildGroups[(string) $spec->relation][] = [
                    'column' => $column,
                    'spec' => $spec,
                    'value' => $item['value'],
                ];

                continue;
            }

            $otherItems[] = [
                'column' => $column,
                'spec' => $spec,
                'value' => $item['value'],
            ];
        }

        foreach ($singleChildGroups as $relation => $items) {
            $this->applySingleChildRelation($model, $relation, $items, $rowAttributes, $request);
        }

        foreach ($otherItems as $item) {
            $spec = $item['spec'];

            if ($spec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY) {
                $this->applyBelongsToManyRelation($model, $item['column'], $spec, $item['value'], $rowAttributes, $request, $context);
            } elseif ($spec->kind === ImportRelationSpec::KIND_HAS_MANY || $spec->kind === ImportRelationSpec::KIND_MORPH_MANY) {
                $this->applyHasManyRelation($model, $spec, $item['value'], $wasUpdated, $rowAttributes, $request);
            } elseif ($spec->kind === ImportRelationSpec::KIND_NESTED_RELATION) {
                $this->applyNestedRelation($model, $item['column'], $spec, $item['value'], $rowAttributes, $request);
            }
        }
    }

    /**
     * @param  list<array{column: ImportColumn, spec: ImportRelationSpec, value: mixed}>  $items
     * @param  array<string, mixed>  $rowAttributes
     */
    private function applySingleChildRelation(
        Model $model,
        string $relation,
        array $items,
        array $rowAttributes,
        Request $request,
    ): void {
        $attrs = [];
        $mergedDefaults = [];
        $hasNonNull = false;

        foreach ($items as $item) {
            $spec = $item['spec'];
            $val = $item['value'];

            if ($val !== null) {
                $hasNonNull = true;
            }

            $attrs[(string) $spec->attribute] = $val;
            $mergedDefaults = array_merge(
                $mergedDefaults,
                $this->resolveCreateDefaults($spec->createDefaults, $val, $rowAttributes, $request),
            );
        }

        if (! $hasNonNull) {
            return;
        }

        /** @var HasOne<Model, Model>|MorphOne<Model, Model> $rel */
        $rel = $this->resolveValidatedRelation($model, $relation, [HasOne::class, MorphOne::class]);
        $existingChild = $rel->first();

        if ($existingChild instanceof Model) {
            $existingChild->forceFill($attrs)->save();

            return;
        }

        $child = $rel->make();
        $child->forceFill(array_merge($mergedDefaults, $attrs));
        $rel->save($child);
    }

    /**
     * @param  array<string, mixed>  $rowAttributes
     */
    private function applyBelongsToManyRelation(
        Model $model,
        ImportColumn $column,
        ImportRelationSpec $spec,
        mixed $value,
        array $rowAttributes,
        Request $request,
        ?ImportChunkContext $context = null,
    ): void {
        $relation = (string) $spec->relation;
        /** @var BelongsToMany<Model, Model> $rel */
        $rel = $this->resolveValidatedRelation($model, $relation, [BelongsToMany::class]);

        if ($value === null || $value === '') {
            return;
        }

        $tokens = $this->tokenizeMultiValue($value, $spec->separator);

        if ($tokens === [] && ! is_array($value)) {
            return;
        }

        $ids = [];

        if ($tokens !== []) {
            $colKey = $column->getKey();
            /** @var class-string<Model> $modelClass */
            $modelClass = $spec->modelClass;

            if ($context !== null && isset($context->prefetchedBelongsToManyColumns[$colKey])) {
                foreach ($tokens as $token) {
                    if (array_key_exists($token, $context->belongsToManyMaps[$colKey])) {
                        $ids[] = $context->belongsToManyMaps[$colKey][$token];

                        continue;
                    }

                    if ($spec->createIfMissing) {
                        $defaults = $this->resolveCreateDefaults($spec->createDefaults, $token, $rowAttributes, $request);
                        /** @var Model $created */
                        $created = new $modelClass;
                        $created->forceFill(array_merge($defaults, [$spec->lookupColumn => $token]));
                        $created->save();

                        $key = $created->getKey();
                        $context->belongsToManyMaps[$colKey][$token] = $key;
                        $ids[] = $key;

                        continue;
                    }

                    throw ValidationException::withMessages([
                        $colKey => ["Unknown {$column->getLabel()}: {$token}."],
                    ]);
                }
            } else {
                $relatedPrototype = new $modelClass;
                $qualifiedLookup = $relatedPrototype->qualifyColumn($spec->lookupColumn);

                /** @var array<string, mixed> $idByToken */
                $idByToken = [];

                foreach (array_chunk($tokens, self::WHERE_IN_CHUNK_SIZE) as $batch) {
                    $query = $modelClass::query();
                    $this->applyScope($query, $spec->scope, $request);

                    foreach ($query->whereIn($qualifiedLookup, $batch)->get() as $found) {
                        $normalized = $this->normalizeScalarLookupValue($found->getAttribute($spec->lookupColumn));

                        if ($normalized !== null) {
                            $idByToken[$normalized] = $found->getKey();
                        }
                    }
                }

                foreach ($tokens as $token) {
                    if (array_key_exists($token, $idByToken)) {
                        $ids[] = $idByToken[$token];

                        continue;
                    }

                    if ($spec->createIfMissing) {
                        $defaults = $this->resolveCreateDefaults($spec->createDefaults, $token, $rowAttributes, $request);
                        /** @var Model $created */
                        $created = new $modelClass;
                        $created->forceFill(array_merge($defaults, [$spec->lookupColumn => $token]));
                        $created->save();

                        $key = $created->getKey();
                        $idByToken[$token] = $key;
                        $ids[] = $key;

                        continue;
                    }

                    throw ValidationException::withMessages([
                        $colKey => ["Unknown {$column->getLabel()}: {$token}."],
                    ]);
                }
            }

            $ids = array_values(array_unique($ids, SORT_REGULAR));
        }

        if ($spec->detach) {
            $rel->sync($ids);
        } else {
            $rel->syncWithoutDetaching($ids);
        }
    }

    /**
     * @param  array<string, mixed>  $rowAttributes
     */
    private function applyHasManyRelation(
        Model $model,
        ImportRelationSpec $spec,
        mixed $value,
        bool $wasUpdated,
        array $rowAttributes,
        Request $request,
    ): void {
        $relation = (string) $spec->relation;
        /** @var HasMany<Model, Model>|MorphMany<Model, Model> $rel */
        $rel = $this->resolveValidatedRelation($model, $relation, [HasMany::class, MorphMany::class]);

        if ($value === null || $value === '') {
            return;
        }

        $tokens = $this->tokenizeMultiValue($value, $spec->separator);

        if ($tokens === [] && ! is_array($value)) {
            return;
        }

        if ($spec->mode === 'replace' && $wasUpdated) {
            $rel->delete();
        }

        foreach ($tokens as $token) {
            $defaults = $this->resolveCreateDefaults($spec->createDefaults, $token, $rowAttributes, $request);
            $child = $rel->make();
            $child->forceFill(array_merge($defaults, [(string) $spec->attribute => $token]));
            $rel->save($child);
        }
    }

    /**
     * @param  array<string, mixed>  $rowAttributes
     */
    private function applyNestedRelation(
        Model $model,
        ImportColumn $column,
        ImportRelationSpec $spec,
        mixed $value,
        array $rowAttributes,
        Request $request,
    ): void {
        [$parentRel, $childRel] = explode('.', (string) $spec->relation, 2);
        /** @var BelongsToMany<Model, Model>|HasMany<Model, Model>|MorphMany<Model, Model> $rootParentRel */
        $rootParentRel = $this->resolveValidatedRelation($model, $parentRel, [
            BelongsToMany::class,
            HasMany::class,
            MorphMany::class,
        ]);

        /** @var class-string<Model> $parentClass */
        $parentClass = $spec->parentModelClass;
        $parentPrototype = new $parentClass;
        /** @var class-string<Model> $childClass */
        $childClass = $spec->childModelClass;
        $childPrototype = new $childClass;

        $this->resolveValidatedRelation($parentPrototype, $childRel, [
            BelongsToMany::class,
            HasMany::class,
            MorphMany::class,
        ]);

        if ($value === null || $value === '') {
            return;
        }

        $tokens = $this->tokenizeMultiValue($value, $spec->separator);

        if ($tokens === [] && ! is_array($value)) {
            return;
        }

        if ($tokens === []) {
            if ($spec->detach) {
                if ($rootParentRel instanceof BelongsToMany) {
                    $rootParentRel->sync([]);
                } else {
                    $this->detachRemainingHasManyChildren($model, $parentRel, $rootParentRel, []);
                }

                $model->unsetRelation($parentRel);
            }

            return;
        }

        /** @var array<string, list<string>> $requestedByParent */
        $requestedByParent = [];

        foreach ($tokens as $token) {
            $parsed = $this->parseNestedValue($token, $spec->pathDelimiter);

            if ($parsed === null) {
                throw ValidationException::withMessages([
                    $column->getKey() => ["Invalid {$column->getLabel()} format '{$token}'. Expected 'Parent{$spec->pathDelimiter}Child'."],
                ]);
            }

            [$pToken, $cToken] = $parsed;
            $requestedByParent[$pToken] ??= [];

            if (! in_array($cToken, $requestedByParent[$pToken], true)) {
                $requestedByParent[$pToken][] = $cToken;
            }
        }

        $parentTokens = array_keys($requestedByParent);
        $qualifiedParentLookup = $parentPrototype->qualifyColumn($spec->parentLookup);

        if ($rootParentRel instanceof BelongsToMany) {
            $parentQuery = $parentClass::query();
            $this->applyScope($parentQuery, $spec->scope, $request);
            $existingParents = $parentQuery->whereIn($qualifiedParentLookup, $parentTokens)->get();
        } else {
            /** @var Builder<Model> $ownedParentQuery */
            $ownedParentQuery = $model->{$parentRel}()->getQuery();
            $this->applyScope($ownedParentQuery, $spec->scope, $request);
            $existingParents = $ownedParentQuery->whereIn($qualifiedParentLookup, $parentTokens)->get();
        }

        /** @var array<string, Model> $parentsByToken */
        $parentsByToken = [];

        foreach ($existingParents as $foundParent) {
            $norm = $this->normalizeScalarLookupValue($foundParent->getAttribute($spec->parentLookup));

            if ($norm !== null) {
                $parentsByToken[$norm] = $foundParent;
            }
        }

        $orderedParents = [];

        foreach ($parentTokens as $pToken) {
            if (array_key_exists($pToken, $parentsByToken)) {
                $orderedParents[] = $parentsByToken[$pToken];

                continue;
            }

            if (! $spec->createIfMissing) {
                throw ValidationException::withMessages([
                    $column->getKey() => ["Unknown {$column->getLabel()} parent '{$pToken}'."],
                ]);
            }

            $pDefaults = $this->resolveCreateDefaults($spec->parentDefaults, $pToken, $rowAttributes, $request);
            /** @var Model $createdParent */
            $createdParent = new $parentClass;
            $createdParent->forceFill(array_merge($pDefaults, [$spec->parentLookup => $pToken]));

            if ($rootParentRel instanceof BelongsToMany) {
                $createdParent->save();
            } else {
                $rootParentRel->save($createdParent);
            }

            $parentsByToken[$pToken] = $createdParent;
            $orderedParents[] = $createdParent;
        }

        if ($rootParentRel instanceof BelongsToMany) {
            $relatedKeyName = $rootParentRel->getRelatedKeyName();
            $parentIds = array_values(array_unique(
                array_map(static fn (Model $p): mixed => $p->getAttribute($relatedKeyName), $orderedParents),
                SORT_REGULAR,
            ));

            if ($spec->detach) {
                $rootParentRel->sync($parentIds);
            } else {
                $rootParentRel->syncWithoutDetaching($parentIds);
            }
        } elseif ($spec->detach) {
            $keepIds = array_values(array_unique(
                array_map(static fn (Model $p): mixed => $p->getKey(), $orderedParents),
                SORT_REGULAR,
            ));
            $this->detachRemainingHasManyChildren($model, $parentRel, $rootParentRel, $keepIds);
        }

        $model->unsetRelation($parentRel);

        $qualifiedChildLookup = $childPrototype->qualifyColumn($spec->childLookup);

        foreach ($requestedByParent as $pToken => $childTokens) {
            $parent = $parentsByToken[$pToken];
            /** @var BelongsToMany<Model, Model>|HasMany<Model, Model>|MorphMany<Model, Model> $parentChildRel */
            $parentChildRel = $this->resolveValidatedRelation($parent, $childRel, [
                BelongsToMany::class,
                HasMany::class,
                MorphMany::class,
            ]);

            $attachedChildren = $parentChildRel
                ->whereIn($qualifiedChildLookup, $childTokens)
                ->get();

            /** @var array<string, Model> $attachedByToken */
            $attachedByToken = [];

            foreach ($attachedChildren as $foundChild) {
                $norm = $this->normalizeScalarLookupValue($foundChild->getAttribute($spec->childLookup));

                if ($norm !== null) {
                    $attachedByToken[$norm] = $foundChild;
                }
            }

            $missingTokens = [];

            foreach ($childTokens as $cToken) {
                if (! array_key_exists($cToken, $attachedByToken)) {
                    $missingTokens[] = $cToken;
                }
            }

            if ($missingTokens !== []) {
                if (! $spec->createIfMissing) {
                    throw ValidationException::withMessages([
                        $column->getKey() => ["Unknown {$column->getLabel()} child '{$missingTokens[0]}' under '{$pToken}'."],
                    ]);
                }

                if ($parentChildRel instanceof BelongsToMany) {
                    $existingGlobalChildren = $childClass::query()
                        ->whereIn($qualifiedChildLookup, $missingTokens)
                        ->get();

                    /** @var array<string, Model> $globalByToken */
                    $globalByToken = [];

                    foreach ($existingGlobalChildren as $existingChild) {
                        $norm = $this->normalizeScalarLookupValue($existingChild->getAttribute($spec->childLookup));

                        if ($norm !== null) {
                            $globalByToken[$norm] = $existingChild;
                        }
                    }

                    $childRelatedKey = $parentChildRel->getRelatedKeyName();
                    $toAttachIds = [];

                    foreach ($missingTokens as $cToken) {
                        if (isset($globalByToken[$cToken])) {
                            $childModel = $globalByToken[$cToken];
                        } else {
                            $cDefaults = $this->resolveCreateDefaults($spec->childDefaults, $cToken, $rowAttributes, $request);
                            /** @var Model $childModel */
                            $childModel = new $childClass;
                            $childModel->forceFill(array_merge($cDefaults, [$spec->childLookup => $cToken]));
                            $childModel->save();
                            $globalByToken[$cToken] = $childModel;
                        }

                        $toAttachIds[] = $childModel->getAttribute($childRelatedKey);
                    }

                    // Never detach existing children from shared parent categories during row-by-row import.
                    $parentChildRel->syncWithoutDetaching(array_values(array_unique($toAttachIds, SORT_REGULAR)));
                } else {
                    foreach ($missingTokens as $cToken) {
                        $cDefaults = $this->resolveCreateDefaults($spec->childDefaults, $cToken, $rowAttributes, $request);
                        $childModel = $parentChildRel->make();
                        $childModel->forceFill(array_merge($cDefaults, [$spec->childLookup => $cToken]));
                        $parentChildRel->save($childModel);
                    }
                }
            }

            $parent->unsetRelation($childRel);
        }
    }

    /**
     * @param  array<string, mixed>  $validatedRow
     */
    private function resolveOrCreateBelongsTo(
        ImportColumn $column,
        ImportRelationSpec $spec,
        mixed $rawValue,
        array $validatedRow,
        Request $request,
        ?ImportChunkContext $context = null,
    ): Model {
        $colKey = $column->getKey();
        /** @var class-string<Model> $modelClass */
        $modelClass = $spec->modelClass;

        if ($context !== null && isset($context->prefetchedBelongsToColumns[$colKey])) {
            $token = $this->normalizeScalarLookupValue($rawValue);

            if ($token !== null && isset($context->belongsToMaps[$colKey][$token])) {
                return $context->belongsToMaps[$colKey][$token];
            }

            if ($spec->createIfMissing) {
                $defaults = $this->resolveCreateDefaults($spec->createDefaults, $rawValue, $validatedRow, $request);
                /** @var Model $created */
                $created = new $modelClass;
                $created->forceFill(array_merge($defaults, [$spec->lookupColumn => $rawValue]));
                $created->save();

                if ($token !== null) {
                    $context->belongsToMaps[$colKey][$token] = $created;
                }

                return $created;
            }

            $display = is_scalar($rawValue) ? (string) $rawValue : '';

            throw ValidationException::withMessages([
                $colKey => ["No matching {$column->getLabel()} found for '{$display}'."],
            ]);
        }

        $targetPrototype = new $modelClass;
        $query = $modelClass::query();
        $this->applyScope($query, $spec->scope, $request);

        $related = $query->where($targetPrototype->qualifyColumn($spec->lookupColumn), $rawValue)->first();

        if ($related instanceof Model) {
            return $related;
        }

        if ($spec->createIfMissing) {
            $defaults = $this->resolveCreateDefaults($spec->createDefaults, $rawValue, $validatedRow, $request);
            /** @var Model $created */
            $created = new $modelClass;
            $created->forceFill(array_merge($defaults, [$spec->lookupColumn => $rawValue]));
            $created->save();

            return $created;
        }

        $display = is_scalar($rawValue) ? (string) $rawValue : '';

        throw ValidationException::withMessages([
            $colKey => ["No matching {$column->getLabel()} found for '{$display}'."],
        ]);
    }

    /**
     * @return array{0: string, 1: mixed}
     */
    private function resolveMorphToTarget(
        ImportColumn $column,
        ImportRelationSpec $spec,
        mixed $rawValue,
        Request $request,
        ?ImportChunkContext $context = null,
    ): array {
        $colKey = $column->getKey();
        $label = $column->getLabel();
        $parsed = $this->parseMorphToValue($rawValue, $spec->delimiter);

        if ($parsed === null) {
            throw ValidationException::withMessages([
                $colKey => ["Invalid {$label} format. Expected 'type{$spec->delimiter}value'."],
            ]);
        }

        [$alias, $lookupValue] = $parsed;

        if (! array_key_exists($alias, $spec->morphMap)) {
            throw ValidationException::withMessages([
                $colKey => ["Unknown {$label} type '{$alias}'."],
            ]);
        }

        if ($context !== null && isset($context->prefetchedMorphToColumns[$colKey])) {
            if (isset($context->morphToMaps[$colKey][$alias][$lookupValue])) {
                return $context->morphToMaps[$colKey][$alias][$lookupValue];
            }

            throw ValidationException::withMessages([
                $colKey => ["No matching {$alias} found for '{$lookupValue}'."],
            ]);
        }

        $targetClass = $spec->morphMap[$alias];
        $targetPrototype = new $targetClass;
        $query = $targetClass::query();
        $this->applyScope($query, $spec->scope, $request, $alias);

        $target = $query->where($targetPrototype->qualifyColumn($spec->lookupColumn), $lookupValue)->first();

        if (! $target instanceof Model) {
            throw ValidationException::withMessages([
                $colKey => ["No matching {$alias} found for '{$lookupValue}'."],
            ]);
        }

        return [Relation::getMorphAlias($targetClass), $target->getKey()];
    }

    public function resolveBelongsToForeignKey(
        string $colKey,
        ImportRelationSpec $spec,
        ?Model $rootModel,
        ?ImportChunkContext $context = null,
    ): string {
        if ($spec->foreignKey !== null) {
            return $spec->foreignKey;
        }

        if (str_ends_with($colKey, '_id')) {
            return $colKey;
        }

        $cacheKey = ($rootModel !== null ? $rootModel::class : '').'|'.$colKey.'|'.($spec->modelClass ?? '');

        if ($context !== null && isset($context->relationFkCache[$cacheKey])) {
            return $context->relationFkCache[$cacheKey];
        }

        if (isset($this->belongsToFkCache[$cacheKey])) {
            $fk = $this->belongsToFkCache[$cacheKey];

            if ($context !== null) {
                $context->relationFkCache[$cacheKey] = $fk;
            }

            return $fk;
        }

        $fk = null;

        if ($rootModel instanceof Model) {
            $rel = $this->inspectRelation($rootModel, $colKey, BelongsTo::class);

            if ($rel instanceof BelongsTo) {
                $fk = $rel->getForeignKeyName();
            }
        }

        if ($fk === null) {
            /** @var class-string<Model> $modelClass */
            $modelClass = $spec->modelClass;
            $fk = (new $modelClass)->getForeignKey();
        }

        $this->belongsToFkCache[$cacheKey] = $fk;

        if ($context !== null) {
            $context->relationFkCache[$cacheKey] = $fk;
        }

        return $fk;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveMorphToColumns(
        ImportRelationSpec $spec,
        ?Model $rootModel,
        ?ImportChunkContext $context = null,
    ): array {
        $relation = (string) $spec->relation;
        $cacheKey = ($rootModel !== null ? $rootModel::class : '').'|'.$relation.'|'.($spec->typeColumn ?? '').'|'.($spec->idColumn ?? '');

        if ($context !== null && isset($context->morphToColumnCache[$cacheKey])) {
            return $context->morphToColumnCache[$cacheKey];
        }

        if (isset($this->morphToColumnCache[$cacheKey])) {
            $columns = $this->morphToColumnCache[$cacheKey];

            if ($context !== null) {
                $context->morphToColumnCache[$cacheKey] = $columns;
            }

            return $columns;
        }

        $rel = ($spec->typeColumn === null || $spec->idColumn === null) && $rootModel instanceof Model
            ? $this->inspectRelation($rootModel, $relation, MorphTo::class)
            : null;

        $snake = Str::snake($relation);

        $columns = [
            $spec->typeColumn ?? $rel?->getMorphType() ?? "{$snake}_type",
            $spec->idColumn ?? $rel?->getForeignKeyName() ?? "{$snake}_id",
        ];

        $this->morphToColumnCache[$cacheKey] = $columns;

        if ($context !== null) {
            $context->morphToColumnCache[$cacheKey] = $columns;
        }

        return $columns;
    }

    /**
     * @template TRelation of Relation<Model, Model, mixed>
     *
     * @param  class-string<TRelation>  $expectedClass
     * @return TRelation|null
     */
    private function inspectRelation(Model $rootModel, string $name, string $expectedClass): ?Relation
    {
        foreach (array_values(array_unique([$name, Str::camel($name)])) as $method) {
            if (! $this->isSafeRelation($rootModel, $method)) {
                continue;
            }

            try {
                $rel = Relation::noConstraints(static fn (): mixed => $rootModel->newInstance()->{$method}());
            } catch (Throwable) {
                continue;
            }

            if ($rel instanceof $expectedClass) {
                return $rel;
            }
        }

        return null;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<mixed>  $tokens
     * @return array<string, true>
     */
    private function fetchLookupSet(
        string $modelClass,
        string $lookupColumn,
        array $tokens,
        ?Closure $scope,
        Request $request,
        ?string $morphAlias = null,
    ): array {
        $model = new $modelClass;
        $qualified = $model->qualifyColumn($lookupColumn);
        $found = [];

        foreach (array_chunk($tokens, self::WHERE_IN_CHUNK_SIZE) as $batch) {
            $query = $modelClass::query();
            $this->applyScope($query, $scope, $request, $morphAlias);

            foreach ($query->whereIn($qualified, $batch)->pluck($qualified) as $val) {
                $normalized = $this->normalizeScalarLookupValue($val);

                if ($normalized !== null) {
                    $found[$normalized] = true;
                }
            }
        }

        return $found;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyScope(Builder $query, ?Closure $scope, Request $request, ?string $morphAlias = null): void
    {
        if ($scope === null) {
            return;
        }

        if ($morphAlias === null) {
            $scope($query, $request);

            return;
        }

        $signature = $this->scopeSignatureCache[$scope] ??= $this->detectScopeSignature($scope);

        match ($signature) {
            self::SCOPE_QUERY_ONLY => $scope($query),
            self::SCOPE_QUERY_REQUEST => $scope($query, $request),
            self::SCOPE_QUERY_ALIAS => $scope($query, $morphAlias),
            self::SCOPE_QUERY_REQUEST_ALIAS => $scope($query, $request, $morphAlias),
            default => $scope($query, $morphAlias, $request),
        };
    }

    private function detectScopeSignature(Closure $scope): int
    {
        $params = (new ReflectionFunction($scope))->getParameters();

        if (count($params) <= 1) {
            return self::SCOPE_QUERY_ONLY;
        }

        if (count($params) === 2) {
            return $this->isRequestParameter($params[1])
                ? self::SCOPE_QUERY_REQUEST
                : self::SCOPE_QUERY_ALIAS;
        }

        return $this->isRequestParameter($params[1])
            ? self::SCOPE_QUERY_REQUEST_ALIAS
            : self::SCOPE_QUERY_ALIAS_REQUEST;
    }

    /**
     * @param  array<string, mixed>|Closure  $createDefaults
     * @param  array<string, mixed>  $rowAttributes
     * @return array<string, mixed>
     */
    private function resolveCreateDefaults(
        array|Closure $createDefaults,
        mixed $value,
        array $rowAttributes,
        Request $request,
    ): array {
        if (is_array($createDefaults)) {
            return $createDefaults;
        }

        $signature = $this->createDefaultsSignatureCache[$createDefaults] ??= $this->detectCreateDefaultsSignature($createDefaults);

        $result = match ($signature) {
            self::DEFAULTS_NO_ARGS => $createDefaults(),
            self::DEFAULTS_REQUEST_ONLY => $createDefaults($request),
            self::DEFAULTS_ROW_REQUEST => $createDefaults($rowAttributes, $request),
            self::DEFAULTS_VALUE_REQUEST => $createDefaults($value, $request),
            default => $createDefaults($value, $rowAttributes, $request),
        };

        return is_array($result) ? $result : [];
    }

    private function detectCreateDefaultsSignature(Closure $createDefaults): int
    {
        $params = (new ReflectionFunction($createDefaults))->getParameters();

        if ($params === []) {
            return self::DEFAULTS_NO_ARGS;
        }

        $first = $params[0];
        $firstType = $first->getType();

        if ($this->isRequestParameter($first)) {
            return self::DEFAULTS_REQUEST_ONLY;
        }

        if (
            ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'array')
            || ($firstType === null && in_array($first->getName(), ['row', 'rowAttributes', 'attributes'], true))
        ) {
            return self::DEFAULTS_ROW_REQUEST;
        }

        if (isset($params[1]) && $this->isRequestParameter($params[1])) {
            return self::DEFAULTS_VALUE_REQUEST;
        }

        return self::DEFAULTS_VALUE_ROW_REQUEST;
    }

    private function isRequestParameter(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && is_a($type->getName(), Request::class, true)) {
            return true;
        }

        return $type === null && in_array($parameter->getName(), ['request', 'req'], true);
    }

    /**
     * @return list<string>
     */
    private function tokenizeMultiValue(mixed $value, string $separator): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $parts = is_array($value)
            ? $value
            : (is_scalar($value) && ! is_bool($value) ? explode($separator, (string) $value) : []);

        $tokens = [];

        foreach ($parts as $part) {
            if (! is_scalar($part) || is_bool($part)) {
                continue;
            }

            $trimmed = trim((string) $part);

            if ($trimmed !== '') {
                $tokens[] = $trimmed;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function parseMorphToValue(mixed $value, string $delimiter): ?array
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }

        $raw = (string) $value;

        if (! str_contains($raw, $delimiter)) {
            return null;
        }

        [$rawAlias, $rawLookupValue] = explode($delimiter, $raw, 2);
        $alias = trim($rawAlias);
        $lookupValue = trim($rawLookupValue);

        if ($alias === '' || $lookupValue === '') {
            return null;
        }

        return [$alias, $lookupValue];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function parseNestedValue(mixed $value, string $delimiter): ?array
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }

        $raw = (string) $value;

        if ($delimiter === '' || ! str_contains($raw, $delimiter)) {
            return null;
        }

        $parts = explode($delimiter, $raw, 3);

        if (count($parts) !== 2) {
            return null;
        }

        $parent = trim($parts[0]);
        $child = trim($parts[1]);

        if ($parent === '' || $child === '') {
            return null;
        }

        return [$parent, $child];
    }

    /**
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $rel
     * @param  list<mixed>  $keepIds
     */
    private function detachRemainingHasManyChildren(
        Model $owner,
        string $relName,
        HasMany|MorphMany $rel,
        array $keepIds,
    ): void {
        $related = $rel->getRelated();
        $fkCol = $rel->getForeignKeyName();
        $detachQuery = $owner->{$relName}();

        if ($keepIds !== []) {
            $detachQuery->whereNotIn($related->qualifyColumn($related->getKeyName()), $keepIds);
        }

        $nullable = SchemaColumnCache::isColumnNullable($related->getConnection(), $related->getTable(), $fkCol);

        if ($nullable) {
            $updates = [$fkCol => null];

            if ($rel instanceof MorphMany) {
                $updates[$rel->getMorphType()] = null;
            }

            $detachQuery->update($updates);
        } else {
            $detachQuery->delete();
        }
    }

    private function normalizeScalarLookupValue(mixed $val): ?string
    {
        if ($val instanceof BackedEnum) {
            return (string) $val->value;
        }

        if ($val instanceof UnitEnum) {
            return $val->name;
        }

        if (is_scalar($val)) {
            return (string) $val;
        }

        return null;
    }

    /**
     * @param  list<class-string<Relation<Model, Model, mixed>>>  $allowedTypes
     * @return Relation<Model, Model, mixed>
     */
    private function resolveValidatedRelation(Model $model, string $relation, array $allowedTypes): Relation
    {
        if (! $this->isSafeRelation($model, $relation)) {
            throw new InvalidArgumentException("Relation method [{$relation}] is not a safe Eloquent relation on ".$model::class.'.');
        }

        $rel = $model->{$relation}();

        foreach ($allowedTypes as $type) {
            if ($rel instanceof $type) {
                return $rel;
            }
        }

        throw new InvalidArgumentException("Relation [{$relation}] on ".$model::class.' does not return an expected relation type.');
    }

    private function isSafeRelation(Model $model, string $method): bool
    {
        $class = $model::class;

        return $this->safeRelationMethodCache[$class][$method] ??= Column::isSafeRelationMethod($model, $method);
    }
}
