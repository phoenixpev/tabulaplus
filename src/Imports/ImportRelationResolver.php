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
use Throwable;
use UnitEnum;

/**
 * Batched dry-run lookup validator and transactional pre-save/post-save Eloquent relationship resolver for imports.
 */
final class ImportRelationResolver
{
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
                $foreignKey = $this->resolveBelongsToForeignKey($colKey, $spec, $rootModel);

                if ($colKey !== $foreignKey) {
                    unset($attributes[$colKey]);
                }

                if ($rawValue === null || $rawValue === '') {
                    $attributes[$foreignKey] = null;

                    continue;
                }

                $related = $this->resolveOrCreateBelongsTo($column, $spec, $rawValue, $validatedRow, $request);
                $attributes[$foreignKey] = $related->getKey();

                continue;
            }

            if ($spec->kind === ImportRelationSpec::KIND_MORPH_TO) {
                $rawValue = $attributes[$colKey];
                [$typeColumn, $idColumn] = $this->resolveMorphToColumns($spec, $rootModel);
                unset($attributes[$colKey]);

                if ($rawValue === null || $rawValue === '') {
                    $attributes[$typeColumn] = null;
                    $attributes[$idColumn] = null;

                    continue;
                }

                [$morphType, $morphId] = $this->resolveMorphToTarget($column, $spec, $rawValue, $request);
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
                $this->applyBelongsToManyRelation($model, $item['column'], $spec, $item['value'], $rowAttributes, $request);
            } elseif ($spec->kind === ImportRelationSpec::KIND_HAS_MANY || $spec->kind === ImportRelationSpec::KIND_MORPH_MANY) {
                $this->applyHasManyRelation($model, $spec, $item['value'], $wasUpdated, $rowAttributes, $request);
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
            /** @var class-string<Model> $modelClass */
            $modelClass = $spec->modelClass;
            $relatedPrototype = new $modelClass;
            $qualifiedLookup = $relatedPrototype->qualifyColumn($spec->lookupColumn);
            $query = $modelClass::query();
            $this->applyScope($query, $spec->scope, $request);

            /** @var array<string, mixed> $idByToken */
            $idByToken = [];

            foreach ($query->whereIn($qualifiedLookup, $tokens)->get() as $found) {
                $normalized = $this->normalizeScalarLookupValue($found->getAttribute($spec->lookupColumn));

                if ($normalized !== null) {
                    $idByToken[$normalized] = $found->getKey();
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
                    $column->getKey() => ["Unknown {$column->getLabel()}: {$token}."],
                ]);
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
     * @param  array<string, mixed>  $validatedRow
     */
    private function resolveOrCreateBelongsTo(
        ImportColumn $column,
        ImportRelationSpec $spec,
        mixed $rawValue,
        array $validatedRow,
        Request $request,
    ): Model {
        /** @var class-string<Model> $modelClass */
        $modelClass = $spec->modelClass;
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
            $column->getKey() => ["No matching {$column->getLabel()} found for '{$display}'."],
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

    private function resolveBelongsToForeignKey(string $colKey, ImportRelationSpec $spec, ?Model $rootModel): string
    {
        if ($spec->foreignKey !== null) {
            return $spec->foreignKey;
        }

        if (str_ends_with($colKey, '_id')) {
            return $colKey;
        }

        if ($rootModel instanceof Model) {
            $rel = $this->inspectRelation($rootModel, $colKey, BelongsTo::class);

            if ($rel instanceof BelongsTo) {
                return $rel->getForeignKeyName();
            }
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $spec->modelClass;

        return (new $modelClass)->getForeignKey();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveMorphToColumns(ImportRelationSpec $spec, ?Model $rootModel): array
    {
        $relation = (string) $spec->relation;
        $rel = ($spec->typeColumn === null || $spec->idColumn === null) && $rootModel instanceof Model
            ? $this->inspectRelation($rootModel, $relation, MorphTo::class)
            : null;

        $snake = Str::snake($relation);

        return [
            $spec->typeColumn ?? $rel?->getMorphType() ?? "{$snake}_type",
            $spec->idColumn ?? $rel?->getForeignKeyName() ?? "{$snake}_id",
        ];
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
            if (! Column::isSafeRelationMethod($rootModel, $method)) {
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
        $query = $modelClass::query();
        $this->applyScope($query, $scope, $request, $morphAlias);
        $qualified = $model->qualifyColumn($lookupColumn);

        $found = [];

        foreach ($query->whereIn($qualified, $tokens)->pluck($qualified) as $val) {
            $normalized = $this->normalizeScalarLookupValue($val);

            if ($normalized !== null) {
                $found[$normalized] = true;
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

        $params = (new ReflectionFunction($scope))->getParameters();

        if (count($params) <= 1) {
            $scope($query);

            return;
        }

        if (count($params) === 2) {
            if ($this->isRequestParameter($params[1])) {
                $scope($query, $request);
            } else {
                $scope($query, $morphAlias);
            }

            return;
        }

        if ($this->isRequestParameter($params[1])) {
            $scope($query, $request, $morphAlias);
        } else {
            $scope($query, $morphAlias, $request);
        }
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

        $params = (new ReflectionFunction($createDefaults))->getParameters();

        if ($params === []) {
            $result = $createDefaults();
        } else {
            $first = $params[0];
            $firstType = $first->getType();

            if ($this->isRequestParameter($first)) {
                $result = $createDefaults($request);
            } elseif (
                ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'array')
                || ($firstType === null && in_array($first->getName(), ['row', 'rowAttributes', 'attributes'], true))
            ) {
                $result = $createDefaults($rowAttributes, $request);
            } elseif (isset($params[1]) && $this->isRequestParameter($params[1])) {
                $result = $createDefaults($value, $request);
            } else {
                $result = $createDefaults($value, $rowAttributes, $request);
            }
        }

        return is_array($result) ? $result : [];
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
        if (! Column::isSafeRelationMethod($model, $relation)) {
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
}
