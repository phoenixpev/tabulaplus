<?php

declare(strict_types=1);

namespace Tabula\Support;

use BackedEnum;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;
use Stringable;
use Tabula\Columns\Column;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;
use Throwable;
use UnitEnum;

/**
 * Persists inline cell edits across Eloquent relationships with policy enforcement and friendly validation errors.
 */
final class EditableRelationSaver
{
    /**
     * Cached FK/morph column nullability keyed by connection signature, table reference, and column name.
     *
     * @var array<string, array<string, array<string, bool>>>
     */
    private static array $nullableFkCache = [];

    public static function clearNullableFkCache(): void
    {
        self::$nullableFkCache = [];
    }

    /**
     * Save an attribute on a related model, optionally creating missing HasOne/MorphOne targets.
     *
     * @param  array<string, mixed>|Closure(mixed, Request, Model): array<string, mixed>  $createDefaults
     */
    public static function saveRelatedAttribute(
        Model $row,
        string $relationPath,
        string $attribute,
        mixed $value,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
        bool $createIfMissing,
        array|Closure $createDefaults = [],
    ): void {
        if ($relationPath === '' || $attribute === '') {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        $segments = explode('.', $relationPath);
        $terminalSegment = (string) array_pop($segments);

        if (! $createIfMissing) {
            $current = $row;

            foreach ($segments as $segment) {
                $next = self::readSingleRelationStep($current, $segment);

                if (! $next instanceof Model) {
                    self::validationError('related_record_missing', 'There is no linked record to update yet.');
                }

                $current = $next;
            }

            $existing = self::readSingleRelationStep($current, $terminalSegment);

            if ($existing instanceof Model) {
                self::updateRelatedModel(
                    $row,
                    $current,
                    $terminalSegment,
                    $existing,
                    $attribute,
                    $value,
                    $request,
                    $config,
                    $explicitAuthorize,
                );

                return;
            }

            self::validationError('related_record_missing', 'There is no linked record to update yet.');
        }

        $persistChain = static function () use (
            $row,
            $segments,
            $terminalSegment,
            $attribute,
            $value,
            $request,
            $config,
            $explicitAuthorize,
            $createDefaults,
        ): void {
            $current = $row;
            $justCreatedCurrent = false;

            foreach ($segments as $segment) {
                $hop = self::resolveOrCreateSingleHop(
                    row: $row,
                    current: $current,
                    segment: $segment,
                    justCreatedCurrent: $justCreatedCurrent,
                    isIntermediate: true,
                    request: $request,
                    config: $config,
                    explicitAuthorize: $explicitAuthorize,
                );
                $current = $hop['model'];
                $justCreatedCurrent = $hop['created'];
            }

            $terminal = self::resolveOrCreateSingleHop(
                row: $row,
                current: $current,
                segment: $terminalSegment,
                justCreatedCurrent: $justCreatedCurrent,
                isIntermediate: false,
                request: $request,
                config: $config,
                explicitAuthorize: $explicitAuthorize,
                resolveAttributes: static function () use ($createDefaults, $attribute, $value, $request, $row): array {
                    $defaults = $createDefaults instanceof Closure
                        ? ($createDefaults($value, $request, $row) ?? [])
                        : $createDefaults;

                    return array_merge(is_array($defaults) ? $defaults : [], [$attribute => $value]);
                },
            );

            if (! $terminal['created']) {
                self::updateRelatedModel(
                    $row,
                    $current,
                    $terminalSegment,
                    $terminal['model'],
                    $attribute,
                    $value,
                    $request,
                    $config,
                    $explicitAuthorize,
                );
            }
        };

        $connection = $row->getConnection();

        if ($connection->transactionLevel() === 0) {
            $connection->transaction($persistChain);
        } else {
            $persistChain();
        }
    }

    /**
     * Associate or dissociate a MorphTo relationship using an allowlisted morph map.
     *
     * @param  array<string, class-string<Model>>  $morphMap
     * @param  Closure(Builder<Model>, string, Request): mixed|null  $scope
     */
    public static function saveMorphRelation(
        Model $row,
        string $relation,
        array $morphMap,
        string $delimiter,
        ?string $lookupColumn,
        ?Closure $scope,
        mixed $value,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
    ): void {
        if (! Column::isSafeRelationMethod($row, $relation)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        try {
            $morphRel = $row->{$relation}();
        } catch (Throwable) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if (! $morphRel instanceof MorphTo) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if ($value === null) {
            $morphRel->dissociate();
            $row->save();

            return;
        }

        $rawValue = is_scalar($value) ? (string) $value : '';

        if ($delimiter === '' || ! str_contains($rawValue, $delimiter)) {
            self::validationError('invalid_morph_target', 'Please choose one of the available options.');
        }

        [$alias, $id] = explode($delimiter, $rawValue, 2);

        if ($alias === '' || $id === '' || ! array_key_exists($alias, $morphMap)) {
            self::validationError('invalid_morph_target', 'Please choose one of the available options.');
        }

        $targetClass = $morphMap[$alias];
        /** @var Model $targetInstance */
        $targetInstance = new $targetClass;
        $keyCol = $lookupColumn !== null && $lookupColumn !== ''
            ? $lookupColumn
            : $targetInstance->getKeyName();
        $query = $targetClass::query()->where($targetInstance->qualifyColumn($keyCol), $id);

        if ($scope !== null) {
            $scope($query, $alias, $request);
        }

        $target = $query->first();

        if (! $target instanceof Model) {
            self::validationError('related_record_not_found', 'The selected option could not be found.');
        }

        self::authorizeTargetView($row, $target, $request, $config, $explicitAuthorize);

        $morphRel->associate($target);
        $row->save();
    }

    /**
     * Sync or attach targets on a BelongsToMany, MorphToMany, or MorphedByMany relationship.
     *
     * @param  Closure(Builder<Model>, Request): mixed|null  $scope
     */
    public static function syncManyToMany(
        Model $row,
        string $relation,
        ?string $lookupColumn,
        bool $detach,
        ?Closure $scope,
        mixed $values,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
    ): void {
        if (! Column::isSafeRelationMethod($row, $relation)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        try {
            $rel = $row->{$relation}();
        } catch (Throwable) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if (! $rel instanceof BelongsToMany) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        $requested = self::normalizeRequestedSyncValues($values);

        if ($requested === []) {
            if ($detach) {
                $rel->sync([]);
                $row->unsetRelation($relation);
            }

            return;
        }

        $related = $rel->getRelated();
        $keyCol = $lookupColumn !== null && $lookupColumn !== ''
            ? $lookupColumn
            : $rel->getRelatedKeyName();
        $query = $related->newQuery()->whereIn($related->qualifyColumn($keyCol), $requested);

        if ($scope !== null) {
            $scope($query, $request);
        }

        $foundModels = $query->get();
        $foundByLookup = [];

        foreach ($foundModels as $found) {
            $lookupVal = $found->getAttribute($keyCol);

            if (is_scalar($lookupVal)) {
                $foundByLookup[(string) $lookupVal] = $found;
            }
        }

        foreach ($requested as $reqVal) {
            if (! array_key_exists($reqVal, $foundByLookup)) {
                self::validationError('related_record_not_found', 'The selected option could not be found.');
            }
        }

        foreach ($foundModels as $found) {
            self::authorizeTargetView($row, $found, $request, $config, $explicitAuthorize);
        }

        $pivotIds = [];
        $relatedKeyName = $rel->getRelatedKeyName();

        foreach ($requested as $reqVal) {
            $target = $foundByLookup[$reqVal];
            $pivotId = $target->getAttribute($relatedKeyName);

            if ($pivotId === null) {
                self::validationError('related_record_not_found', 'The selected option could not be found.');
            }

            $pivotIds[] = $pivotId;
        }

        if ($detach) {
            $rel->sync($pivotIds);
        } else {
            $rel->syncWithoutDetaching($pivotIds);
        }

        $row->unsetRelation($relation);
    }

    /**
     * Sync a 2-level nested collection relationship (e.g. "categories.subcategories").
     *
     * @param  Closure(Builder<Model>, Request): mixed|null  $scope
     */
    public static function syncNestedManyToMany(
        Model $row,
        string $relationPath,
        ?string $parentLookup,
        ?string $childLookup,
        string $pathDelimiter,
        bool $detach,
        ?Closure $scope,
        mixed $values,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
        bool $detachChildren = true,
    ): void {
        $segments = explode('.', $relationPath);

        if (count($segments) !== 2 || $segments[0] === '' || $segments[1] === '' || $pathDelimiter === '') {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        [$parentRel, $childRel] = $segments;

        if (! Column::isSafeRelationMethod($row, $parentRel)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        try {
            $rootParentRel = $row->{$parentRel}();
        } catch (Throwable) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if (! ($rootParentRel instanceof BelongsToMany || $rootParentRel instanceof HasMany || $rootParentRel instanceof MorphMany)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        $parentPrototype = $rootParentRel->getRelated();

        if (! Column::isSafeRelationMethod($parentPrototype, $childRel)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        try {
            $parentChildRelProto = Relation::noConstraints(static fn (): mixed => $parentPrototype->{$childRel}());
        } catch (Throwable) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if (! ($parentChildRelProto instanceof BelongsToMany || $parentChildRelProto instanceof HasMany || $parentChildRelProto instanceof MorphMany)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if ($values === null) {
            $values = [];
        } elseif (! is_array($values)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if ($values === []) {
            if ($detach) {
                $clear = static function () use (
                    $row,
                    $parentRel,
                    $rootParentRel,
                    $request,
                    $config,
                    $explicitAuthorize,
                ): void {
                    self::syncCollectionRelation(
                        $row,
                        $parentRel,
                        $rootParentRel,
                        [],
                        true,
                        $request,
                        $config,
                        $explicitAuthorize,
                        $row::class,
                    );
                };
                $connection = $row->getConnection();

                if ($connection->transactionLevel() === 0) {
                    $connection->transaction($clear);
                } else {
                    $clear();
                }
            }

            return;
        }

        /** @var array<string, list<string>> $childrenByParentToken */
        $childrenByParentToken = [];

        foreach ($values as $item) {
            if (! is_scalar($item) || is_bool($item)) {
                self::validationError('invalid_nested_relation_token', 'Please choose a valid option in Parent > Child format.');
            }

            $str = (string) $item;

            if (! str_contains($str, $pathDelimiter)) {
                self::validationError('invalid_nested_relation_token', 'Please choose a valid option in Parent > Child format.');
            }

            $parts = explode($pathDelimiter, $str, 3);

            if (count($parts) !== 2) {
                self::validationError('invalid_nested_relation_token', 'Please choose a valid option in Parent > Child format.');
            }

            $parentToken = trim($parts[0]);
            $childToken = trim($parts[1]);

            if ($parentToken === '' || $childToken === '') {
                self::validationError('invalid_nested_relation_token', 'Please choose a valid option in Parent > Child format.');
            }

            $childrenByParentToken[$parentToken] ??= [];

            if (! in_array($childToken, $childrenByParentToken[$parentToken], true)) {
                $childrenByParentToken[$parentToken][] = $childToken;
            }
        }

        $requestedParentTokens = array_keys($childrenByParentToken);
        $parentKeyCol = $parentLookup !== null && $parentLookup !== ''
            ? $parentLookup
            : ($rootParentRel instanceof BelongsToMany ? $rootParentRel->getRelatedKeyName() : $parentPrototype->getKeyName());

        $parentQuery = $parentPrototype->newQuery()
            ->whereIn($parentPrototype->qualifyColumn($parentKeyCol), $requestedParentTokens);

        if ($rootParentRel instanceof HasMany || $rootParentRel instanceof MorphMany) {
            self::constrainOwnedOrUnassignedParents($parentQuery, $row, $parentPrototype, $rootParentRel);
        }

        if ($scope !== null) {
            $scope($parentQuery, $request);
        }

        $foundParents = $parentQuery->get();
        /** @var array<string, Model> $parentsByToken */
        $parentsByToken = [];

        foreach ($foundParents as $foundParent) {
            $tokenKey = self::normalizeLookupKey($foundParent->getAttribute($parentKeyCol));

            if ($tokenKey === null) {
                continue;
            }

            if ($rootParentRel instanceof HasMany || $rootParentRel instanceof MorphMany) {
                $isOwned = self::isOwnedByOwner($foundParent, $row, $rootParentRel);

                if (! $isOwned && ! self::isUnassignedTarget($foundParent, $rootParentRel)) {
                    continue;
                }

                if (
                    ! isset($parentsByToken[$tokenKey])
                    || ($isOwned && ! self::isOwnedByOwner($parentsByToken[$tokenKey], $row, $rootParentRel))
                ) {
                    $parentsByToken[$tokenKey] = $foundParent;
                }

                continue;
            }

            if (! isset($parentsByToken[$tokenKey])) {
                $parentsByToken[$tokenKey] = $foundParent;
            }
        }

        foreach ($requestedParentTokens as $parentToken) {
            if (! array_key_exists($parentToken, $parentsByToken)) {
                self::validationError('related_record_not_found', 'The selected option could not be found.');
            }
        }

        $orderedParents = [];

        foreach ($requestedParentTokens as $parentToken) {
            $parent = $parentsByToken[$parentToken];
            self::authorizeTargetView($row, $parent, $request, $config, $explicitAuthorize);
            $orderedParents[] = $parent;
        }

        $childPrototype = $parentChildRelProto->getRelated();
        $childKeyCol = $childLookup !== null && $childLookup !== ''
            ? $childLookup
            : ($parentChildRelProto instanceof BelongsToMany ? $parentChildRelProto->getRelatedKeyName() : $childPrototype->getKeyName());

        /** @var array<string, list<Model>> $orderedChildrenByParentToken */
        $orderedChildrenByParentToken = [];

        foreach ($childrenByParentToken as $parentToken => $childTokens) {
            $parent = $parentsByToken[$parentToken];
            /** @var BelongsToMany<Model, Model>|HasMany<Model, Model>|MorphMany<Model, Model> $parentChildRel */
            $parentChildRel = $parent->{$childRel}();
            $foundChildren = $parentChildRel
                ->whereIn($childPrototype->qualifyColumn($childKeyCol), $childTokens)
                ->get();

            /** @var array<string, Model> $childrenByToken */
            $childrenByToken = [];

            foreach ($foundChildren as $foundChild) {
                $childKey = self::normalizeLookupKey($foundChild->getAttribute($childKeyCol));

                if ($childKey !== null) {
                    $childrenByToken[$childKey] = $foundChild;
                }
            }

            $orderedChildren = [];

            foreach ($childTokens as $childToken) {
                if (! array_key_exists($childToken, $childrenByToken)) {
                    self::validationError('related_record_not_found', 'The selected option could not be found.');
                }

                $childModel = $childrenByToken[$childToken];
                self::authorizeTargetView($row, $childModel, $request, $config, $explicitAuthorize);
                $orderedChildren[] = $childModel;
            }

            $orderedChildrenByParentToken[$parentToken] = $orderedChildren;
        }

        $persist = static function () use (
            $row,
            $parentRel,
            $childRel,
            $rootParentRel,
            $orderedParents,
            $parentsByToken,
            $orderedChildrenByParentToken,
            $detach,
            $detachChildren,
            $request,
            $config,
            $explicitAuthorize,
        ): void {
            self::syncCollectionRelation(
                $row,
                $parentRel,
                $rootParentRel,
                $orderedParents,
                $detach,
                $request,
                $config,
                $explicitAuthorize,
                $row::class,
            );

            foreach ($orderedChildrenByParentToken as $parentToken => $orderedChildren) {
                $parent = $parentsByToken[$parentToken];
                /** @var BelongsToMany<Model, Model>|HasMany<Model, Model>|MorphMany<Model, Model> $parentChildRel */
                $parentChildRel = $parent->{$childRel}();
                self::syncCollectionRelation(
                    $parent,
                    $childRel,
                    $parentChildRel,
                    $orderedChildren,
                    $detach && $detachChildren,
                    $request,
                    $config,
                    $explicitAuthorize,
                    $row::class,
                );
            }
        };

        $connection = $row->getConnection();

        if ($connection->transactionLevel() === 0) {
            $connection->transaction($persist);
        } else {
            $persist();
        }
    }

    /**
     * Save a BelongsTo association or raw foreign key column on the root model.
     *
     * @param  Closure(Builder<Model>, Request): mixed|null  $scope
     */
    public static function saveForeignKey(
        Model $row,
        string $foreignKeyOrRelation,
        ?string $lookupColumn,
        ?Closure $scope,
        mixed $value,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
    ): bool {
        if (Column::isSafeRelationMethod($row, $foreignKeyOrRelation)) {
            try {
                $rel = $row->{$foreignKeyOrRelation}();
            } catch (Throwable) {
                self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
            }

            if (! $rel instanceof BelongsTo || $rel instanceof MorphTo) {
                self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
            }

            if ($value === null) {
                $rel->dissociate();
                $row->save();

                return true;
            }

            $related = $rel->getRelated();
            $keyCol = $lookupColumn !== null && $lookupColumn !== ''
                ? $lookupColumn
                : $rel->getOwnerKeyName();
            $query = $related->newQuery()->where($related->qualifyColumn($keyCol), $value);

            if ($scope !== null) {
                $scope($query, $request);
            }

            $target = $query->first();

            if (! $target instanceof Model) {
                self::validationError('related_record_not_found', 'The selected option could not be found.');
            }

            self::authorizeTargetView($row, $target, $request, $config, $explicitAuthorize);

            $rel->associate($target);
            $row->save();

            return true;
        }

        if ($scope !== null || $lookupColumn !== null) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        $row->forceFill([$foreignKeyOrRelation => $value])->save();
        $row->unsetRelations();

        return false;
    }

    /**
     * Resolve an existing single-model hop or lock and create a missing HasOne/MorphOne hop.
     *
     * @param  Closure(): array<string, mixed>|null  $resolveAttributes
     * @return array{model: Model, created: bool}
     */
    private static function resolveOrCreateSingleHop(
        Model $row,
        Model $current,
        string $segment,
        bool $justCreatedCurrent,
        bool $isIntermediate,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
        ?Closure $resolveAttributes = null,
    ): array {
        if (! $justCreatedCurrent) {
            $existing = self::readSingleRelationStep($current, $segment);

            if ($existing instanceof Model) {
                return ['model' => $existing, 'created' => false];
            }
        } elseif (! Column::isSafeRelationMethod($current, $segment)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        try {
            $relation = $current->{$segment}();
        } catch (Throwable) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if ($isIntermediate && $relation instanceof BelongsTo) {
            self::validationError('related_record_missing', 'There is no linked record to update yet.');
        }

        if ($justCreatedCurrent && ($relation instanceof HasMany || $relation instanceof MorphMany)) {
            self::validationError('relation_collection_not_editable', 'Multiple linked items cannot be edited inline in a single cell.');
        }

        if (! ($relation instanceof HasOne || $relation instanceof MorphOne)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if (! $justCreatedCurrent) {
            $lockedParent = $current->newQuery()->whereKey($current->getKey())->lockForUpdate()->first();

            if (! $lockedParent instanceof Model) {
                self::validationError('related_record_missing', 'There is no linked record to update yet.');
            }

            $freshExisting = $relation->first();

            if ($freshExisting instanceof Model && $freshExisting->exists) {
                $current->setRelation($segment, $freshExisting);

                return ['model' => $freshExisting, 'created' => false];
            }
        }

        if ($config instanceof TableConfig && $config->usesPolicy() && ! $explicitAuthorize) {
            if (! PolicyResolver::allowsRelatedModelClass($request, $config, 'create', $relation->getRelated()::class, $row::class)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }

        $child = $relation->make();

        if ($resolveAttributes !== null) {
            $attrs = $resolveAttributes();

            if ($attrs !== []) {
                $child->forceFill($attrs);
            }
        }

        $relation->save($child);
        $current->setRelation($segment, $child);

        return ['model' => $child, 'created' => true];
    }

    private static function updateRelatedModel(
        Model $row,
        Model $current,
        string $terminalSegment,
        Model $target,
        string $attribute,
        mixed $value,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
    ): void {
        if ($config instanceof TableConfig && $config->usesPolicy() && ! $explicitAuthorize) {
            if (! PolicyResolver::allowsRelatedModel($request, $config, 'update', $target, $row::class)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }

        $target->forceFill([$attribute => $value])->save();
        $current->setRelation($terminalSegment, $target);
    }

    private static function readSingleRelationStep(Model $current, string $segment): ?Model
    {
        if (! Column::isSafeRelationMethod($current, $segment)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        try {
            $next = $current->getRelationValue($segment);
        } catch (LogicException) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if ($next instanceof Collection) {
            self::validationError('relation_collection_not_editable', 'Multiple linked items cannot be edited inline in a single cell.');
        }

        return $next instanceof Model && $next->exists ? $next : null;
    }

    /**
     * @return list<string>
     */
    private static function normalizeRequestedSyncValues(mixed $values): array
    {
        if ($values === null) {
            return [];
        }

        if (! is_array($values)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        $requested = [];

        foreach ($values as $item) {
            if (is_scalar($item)) {
                $str = (string) $item;

                if ($str !== '' && ! in_array($str, $requested, true)) {
                    $requested[] = $str;
                }
            }
        }

        return $requested;
    }

    private static function authorizeTargetView(
        Model $row,
        Model $target,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
    ): void {
        if (! $config instanceof TableConfig || ! $config->usesPolicy() || $explicitAuthorize) {
            return;
        }

        $hasSelfExplicitPolicy = $target::class === $row::class
            && is_string($config->getPolicyClass())
            && $config->getPolicyClass() !== '';

        if (Gate::getPolicyFor($target::class) === null && ! $hasSelfExplicitPolicy) {
            return;
        }

        if (! PolicyResolver::allowsRelatedModel($request, $config, 'view', $target, $row::class)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }
    }

    /**
     * @param  BelongsToMany<Model, Model>|HasMany<Model, Model>|MorphMany<Model, Model>  $rel
     * @param  list<Model>  $targets
     * @param  class-string<Model>  $rootModelClass
     */
    private static function syncCollectionRelation(
        Model $owner,
        string $relName,
        BelongsToMany|HasMany|MorphMany $rel,
        array $targets,
        bool $detach,
        Request $request,
        ?TableConfig $config,
        bool $explicitAuthorize,
        string $rootModelClass,
    ): void {
        if ($rel instanceof BelongsToMany) {
            $relatedKeyName = $rel->getRelatedKeyName();
            $pivotIds = [];

            foreach ($targets as $target) {
                $pivotId = $target->getAttribute($relatedKeyName);

                if ($pivotId === null) {
                    self::validationError('related_record_not_found', 'The selected option could not be found.');
                }

                $pivotIds[] = $pivotId;
            }

            if ($detach) {
                $rel->sync($pivotIds);
            } else {
                $rel->syncWithoutDetaching($pivotIds);
            }

            $owner->unsetRelation($relName);

            return;
        }

        $related = $rel->getRelated();
        $keyName = $related->getKeyName();
        $fkCol = $rel->getForeignKeyName();
        $keepIds = [];

        foreach ($targets as $target) {
            $keepKey = $target->getAttribute($keyName);

            if ($keepKey !== null) {
                $keepIds[] = $keepKey;
            }

            $alreadyLinked = self::isOwnedByOwner($target, $owner, $rel);

            if (! $alreadyLinked) {
                if (! self::isUnassignedTarget($target, $rel)) {
                    self::validationError('related_record_not_found', 'The selected option could not be found.');
                }

                $rel->save($target);
            }
        }

        if ($detach) {
            $detachQuery = $owner->{$relName}();

            if ($keepIds !== []) {
                $detachQuery->whereNotIn($related->qualifyColumn($keyName), $keepIds);
            }

            $fkNullable = self::isForeignKeyNullable($related, $fkCol);
            $morphNullable = ! $rel instanceof MorphMany
                || self::isForeignKeyNullable($related, $rel->getMorphType()) === true;

            if ($fkNullable === true && $morphNullable) {
                $updates = [$fkCol => null];

                if ($rel instanceof MorphMany) {
                    $updates[$rel->getMorphType()] = null;
                }

                $detachQuery->update($updates);
            } else {
                $omittedRows = $detachQuery->get();

                if ($omittedRows->isNotEmpty()) {
                    $omittedIds = [];

                    foreach ($omittedRows as $omittedChild) {
                        if ($config instanceof TableConfig && $config->usesPolicy() && ! $explicitAuthorize) {
                            if (! PolicyResolver::allowsRelatedModel($request, $config, 'delete', $omittedChild, $rootModelClass)) {
                                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                            }
                        }

                        $omittedKey = $omittedChild->getAttribute($keyName);

                        if ($omittedKey !== null) {
                            $omittedIds[] = $omittedKey;
                        }
                    }

                    foreach (array_chunk($omittedIds, 500) as $chunk) {
                        (clone $detachQuery)
                            ->whereIn($related->qualifyColumn($keyName), $chunk)
                            ->delete();
                    }
                }
            }
        }

        $owner->unsetRelation($relName);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $rel
     */
    private static function constrainOwnedOrUnassignedParents(
        Builder $query,
        Model $owner,
        Model $prototype,
        HasMany|MorphMany $rel,
    ): void {
        $fkCol = $rel->getForeignKeyName();
        $qualifiedFkCol = $prototype->qualifyColumn($fkCol);
        $ownerKey = $owner->getAttribute($rel->getLocalKeyName());

        $query->where(static function (Builder $ownershipQuery) use (
            $rel,
            $prototype,
            $qualifiedFkCol,
            $ownerKey,
        ): void {
            if ($rel instanceof MorphMany) {
                $qualifiedMorphCol = $prototype->qualifyColumn($rel->getMorphType());
                $morphClass = $rel->getMorphClass();

                if ($ownerKey !== null) {
                    $ownershipQuery->where(static function (Builder $ownedQuery) use (
                        $qualifiedFkCol,
                        $ownerKey,
                        $qualifiedMorphCol,
                        $morphClass,
                    ): void {
                        $ownedQuery->where($qualifiedFkCol, $ownerKey)
                            ->where($qualifiedMorphCol, $morphClass);
                    })->orWhere(static function (Builder $unassignedQuery) use (
                        $qualifiedFkCol,
                        $qualifiedMorphCol,
                    ): void {
                        $unassignedQuery->whereNull($qualifiedFkCol)
                            ->whereNull($qualifiedMorphCol);
                    });
                } else {
                    $ownershipQuery->whereNull($qualifiedFkCol)
                        ->whereNull($qualifiedMorphCol);
                }

                return;
            }

            if ($ownerKey !== null) {
                $ownershipQuery->where($qualifiedFkCol, $ownerKey)
                    ->orWhereNull($qualifiedFkCol);
            } else {
                $ownershipQuery->whereNull($qualifiedFkCol);
            }
        });
    }

    /**
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $rel
     */
    private static function isOwnedByOwner(Model $candidate, Model $owner, HasMany|MorphMany $rel): bool
    {
        return self::keysMatch($candidate->getAttribute($rel->getForeignKeyName()), $owner->getAttribute($rel->getLocalKeyName()))
            && (! $rel instanceof MorphMany || $candidate->getAttribute($rel->getMorphType()) === $rel->getMorphClass());
    }

    /**
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $rel
     */
    private static function isUnassignedTarget(Model $candidate, HasMany|MorphMany $rel): bool
    {
        return $candidate->getAttribute($rel->getForeignKeyName()) === null
            && (! $rel instanceof MorphMany || $candidate->getAttribute($rel->getMorphType()) === null);
    }

    private static function keysMatch(mixed $left, mixed $right): bool
    {
        $leftKey = self::normalizeLookupKey($left);
        $rightKey = self::normalizeLookupKey($right);

        return $leftKey !== null && $rightKey !== null && $leftKey === $rightKey;
    }

    private static function isForeignKeyNullable(Model $model, string $column): ?bool
    {
        $cleanColumn = str_replace(['"', '`', '[', ']'], '', $column);
        $columnParts = array_values(array_filter(
            array_map('trim', explode('.', $cleanColumn)),
            static fn (string $part): bool => $part !== '',
        ));
        $columnName = $columnParts !== [] ? strtolower((string) end($columnParts)) : '';

        if ($columnName === '') {
            return null;
        }

        $cleanTable = str_replace(['"', '`', '[', ']'], '', $model->getTable());
        $tableParts = array_values(array_filter(
            array_map('trim', explode('.', $cleanTable)),
            static fn (string $part): bool => $part !== '',
        ));

        if ($tableParts === []) {
            return null;
        }

        if (count($tableParts) > 2) {
            $tableParts = array_slice($tableParts, -2);
        }

        $tableRef = implode('.', $tableParts);
        $connection = $model->getConnection();
        $connectionKey = implode('|', [
            (string) ($connection->getName() ?? ''),
            $connection->getDriverName(),
            (string) $connection->getDatabaseName(),
            $connection->getTablePrefix(),
        ]);

        if (isset(self::$nullableFkCache[$connectionKey][$tableRef])) {
            return self::$nullableFkCache[$connectionKey][$tableRef][$columnName] ?? null;
        }

        try {
            $columns = $connection->getSchemaBuilder()->getColumns($tableRef);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($columns) || $columns === []) {
            return null;
        }

        /** @var array<string, bool> $columnMap */
        $columnMap = [];

        foreach ($columns as $col) {
            $name = $col['name'] ?? null;

            if (is_string($name) && $name !== '') {
                $columnMap[strtolower($name)] = (bool) ($col['nullable'] ?? false);
            }
        }

        if ($columnMap === [] || ! array_key_exists($columnName, $columnMap)) {
            return null;
        }

        self::$nullableFkCache[$connectionKey][$tableRef] = $columnMap;

        return $columnMap[$columnName];
    }

    private static function normalizeLookupKey(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_scalar($value) && ! is_bool($value)) {
            return (string) $value;
        }

        return null;
    }

    private static function validationError(string $key, string $fallback): never
    {
        throw ValidationException::withMessages([
            'value' => [FriendlyValidationMessages::line($key, $fallback)],
        ]);
    }
}
