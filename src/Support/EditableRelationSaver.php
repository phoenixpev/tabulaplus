<?php

declare(strict_types=1);

namespace Tabula\Support;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tabula\Columns\Column;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;
use Throwable;

/**
 * Persists inline cell edits across Eloquent relationships with policy enforcement and friendly validation errors.
 */
final class EditableRelationSaver
{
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

        if (! $createIfMissing) {
            self::validationError('related_record_missing', 'There is no linked record to update yet.');
        }

        try {
            $relation = $current->{$terminalSegment}();
        } catch (Throwable) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        if (! ($relation instanceof HasOne || $relation instanceof MorphOne)) {
            self::validationError('relation_not_editable', 'This field cannot be edited directly here.');
        }

        $persistMissing = static function () use (
            $current,
            $terminalSegment,
            $relation,
            $attribute,
            $value,
            $request,
            $config,
            $explicitAuthorize,
            $createDefaults,
            $row,
        ): void {
            $lockedParent = $current->newQuery()->whereKey($current->getKey())->lockForUpdate()->first();

            if (! $lockedParent instanceof Model) {
                self::validationError('related_record_missing', 'There is no linked record to update yet.');
            }

            $freshExisting = $relation->first();

            if ($freshExisting instanceof Model && $freshExisting->exists) {
                self::updateRelatedModel(
                    $row,
                    $current,
                    $terminalSegment,
                    $freshExisting,
                    $attribute,
                    $value,
                    $request,
                    $config,
                    $explicitAuthorize,
                );

                return;
            }

            if ($config instanceof TableConfig && $config->usesPolicy() && ! $explicitAuthorize) {
                if (! PolicyResolver::allowsRelatedModelClass($request, $config, 'create', $relation->getRelated()::class, $row::class)) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }
            }

            $defaults = $createDefaults instanceof Closure
                ? ($createDefaults($value, $request, $row) ?? [])
                : $createDefaults;

            $child = $relation->make();
            $child->forceFill(array_merge(is_array($defaults) ? $defaults : [], [$attribute => $value]));
            $relation->save($child);
            $current->setRelation($terminalSegment, $child);
        };

        $connection = $current->getConnection();

        if ($connection->transactionLevel() === 0) {
            $connection->transaction($persistMissing);
        } else {
            $persistMissing();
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

    private static function validationError(string $key, string $fallback): never
    {
        throw ValidationException::withMessages([
            'value' => [FriendlyValidationMessages::line($key, $fallback)],
        ]);
    }
}
