<?php

declare(strict_types=1);

namespace Tabula\Exports;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Tabula\Columns\Column;
use Throwable;
use Traversable;
use UnitEnum;

/**
 * Extracts, eager-loads, and normalizes Eloquent relationship values for tabular CSV/XLSX exports.
 */
final class ExportValueExtractor
{
    public static function extract(mixed $row, string $attribute): mixed
    {
        return data_get($row, $attribute);
    }

    /**
     * Extract an eager-load relationship path from a wildcard attribute such as "items.*.sku" or "tags.*.pivot.role".
     */
    public static function extractWildcardEagerLoad(string $attribute): ?string
    {
        if (! str_contains($attribute, '.*')) {
            return null;
        }

        $segments = explode('.', $attribute);
        $pivotIndex = array_search('pivot', $segments, true);

        if ($pivotIndex !== false) {
            $segments = array_slice($segments, 0, (int) $pivotIndex);
        } elseif ($segments !== [] && $segments[array_key_last($segments)] !== '*') {
            array_pop($segments);
        }

        $relations = array_values(array_filter(
            $segments,
            static fn (string $segment): bool => $segment !== '' && $segment !== '*',
        ));

        return $relations !== [] ? implode('.', $relations) : null;
    }

    /**
     * Apply explicit, wildcard, relation-save, optional dot-relation, and morphWith eager loads without clobbering existing constraints.
     *
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $columns
     */
    public static function applyColumnEagerLoads(Builder $query, array $columns, bool $autoLoadDotRelations = false): void
    {
        $existing = $query->getEagerLoads();
        $rootModel = $query->getModel();

        $coveredBases = [];

        foreach (array_keys($existing) as $existingRelation) {
            $coveredBases[explode(':', (string) $existingRelation, 2)[0]] = true;
        }

        $plainRelations = [];
        $constrainedRelations = [];
        $morphMaps = [];

        $addPlain = static function (string $relation) use (&$plainRelations, $coveredBases): void {
            if ($relation === '' || isset($coveredBases[$relation])) {
                return;
            }

            $plainRelations[$relation] = $relation;
        };

        $addConstrained = static function (string $relation) use (&$constrainedRelations, $coveredBases): void {
            $base = explode(':', $relation, 2)[0];

            if ($base === '' || isset($coveredBases[$base])) {
                return;
            }

            $constrainedRelations[] = $relation;
        };

        foreach ($columns as $column) {
            if (! $column instanceof Column) {
                continue;
            }

            $wildcardPath = $column->hasJsonPath()
                ? null
                : self::extractWildcardEagerLoad($column->getAttribute());

            foreach ($column->getEagerLoads() as $relation) {
                $base = explode(':', $relation, 2)[0];

                if ($base === '') {
                    continue;
                }

                if ($wildcardPath !== null && ! str_contains($relation, ':') && $relation === $wildcardPath) {
                    $validPrefix = self::resolveValidRelationPrefix($rootModel, $base);

                    if ($validPrefix !== null) {
                        $addPlain($validPrefix);
                    }

                    continue;
                }

                if (str_contains($relation, ':')) {
                    $addConstrained($relation);
                } else {
                    $addPlain($relation);
                }
            }

            $component = $column->getComponent();

            if (method_exists($component, 'getRelationEagerLoads')) {
                $componentLoads = $component->getRelationEagerLoads($column);

                if (is_array($componentLoads)) {
                    foreach ($componentLoads as $relPath) {
                        if (! is_string($relPath) || $relPath === '') {
                            continue;
                        }

                        $base = explode(':', $relPath, 2)[0];

                        if ($base === '' || ! Column::isValidRelationPath($rootModel, $base)) {
                            continue;
                        }

                        if (str_contains($relPath, ':')) {
                            $addConstrained($relPath);
                        } else {
                            $addPlain($relPath);
                        }
                    }
                }
            }

            if ($component->allowsRelationSave()) {
                $target = $component->resolveSaveRelationTarget($column);

                if ($target !== null) {
                    $relPath = $target['relation'];
                    $validPrefix = $relPath !== '' ? self::resolveValidRelationPrefix($rootModel, $relPath) : null;

                    if ($validPrefix !== null) {
                        $addPlain($validPrefix);
                    }
                }
            }

            if ($autoLoadDotRelations && $column->usesDotRelation()) {
                $attr = $column->getAttribute();
                $dotPath = str_contains($attr, '.*')
                    ? self::extractWildcardEagerLoad($attr)
                    : self::extractDotRelationPath($attr);

                if ($dotPath !== null) {
                    $validPrefix = self::resolveValidRelationPrefix($rootModel, $dotPath);

                    if ($validPrefix !== null) {
                        $addPlain($validPrefix);
                    }
                }
            }

            foreach ($column->getMorphEagerLoads() as $relation => $morphMap) {
                if (! is_string($relation) || $relation === '' || ! is_array($morphMap)) {
                    continue;
                }

                foreach ($morphMap as $morphClass => $nestedRelations) {
                    $existingNested = $morphMaps[$relation][$morphClass] ?? [];
                    $incoming = is_array($nestedRelations) ? $nestedRelations : [$nestedRelations];
                    $morphMaps[$relation][$morphClass] = self::mergeMorphNestedRelations($existingNested, $incoming);
                }
            }
        }

        // Remove plain loads when a constrained load targets the exact same base key.
        foreach ($constrainedRelations as $constrained) {
            $base = explode(':', $constrained, 2)[0];
            unset($plainRelations[$base]);
        }

        $relationsToAdd = array_values(array_unique([
            ...array_values($plainRelations),
            ...$constrainedRelations,
        ]));

        if ($relationsToAdd !== []) {
            $query->with($relationsToAdd);
            // Restore pre-existing query eager-load constraints so Eloquent addNestedWiths() never clobbers them.
            $query->setEagerLoads(array_merge($query->getEagerLoads(), $existing));
        }

        if ($morphMaps !== []) {
            $current = $query->getEagerLoads();
            $morphWiths = [];

            foreach ($morphMaps as $relation => $mergedMorphMap) {
                if (! Column::isValidRelationPath($rootModel, $relation)) {
                    continue;
                }

                $existingConstraint = $current[$relation] ?? null;
                $morphWiths[$relation] = static function (mixed $rel) use ($existingConstraint, $mergedMorphMap): mixed {
                    if ($existingConstraint instanceof Closure) {
                        $existingConstraint($rel);
                    }

                    if ($rel instanceof MorphTo) {
                        $rel->morphWith($mergedMorphMap);
                    }

                    return $rel;
                };
            }

            if ($morphWiths !== []) {
                $snapshot = $query->getEagerLoads();
                $query->with($morphWiths);
                $after = $query->getEagerLoads();

                foreach ($snapshot as $key => $constraint) {
                    if (! isset($morphWiths[$key])) {
                        $after[$key] = $constraint;
                    }
                }

                $query->setEagerLoads($after);
            }
        }
    }

    /**
     * Extract and format a 2-level relationship hierarchy (e.g. "Parent > Child") joined by $separator.
     */
    public static function extractHierarchy(
        mixed $row,
        string $relationPath,
        string $parentAttr,
        string $childAttr,
        string $pathDelimiter = ' > ',
        string $separator = ', ',
    ): string {
        $segments = explode('.', $relationPath);

        if (count($segments) !== 2 || $segments[0] === '' || $segments[1] === '') {
            return '';
        }

        [$parentRel, $childRel] = $segments;
        $parents = self::readHierarchyBranch($row, $parentRel);

        if ($parents === []) {
            return '';
        }

        $entries = [];

        foreach ($parents as $parent) {
            $parentStr = self::extractHierarchyAttribute($parent, $parentAttr, $separator);

            if ($parentStr === null) {
                continue;
            }

            foreach (self::readHierarchyBranch($parent, $childRel) as $child) {
                $childStr = self::extractHierarchyAttribute($child, $childAttr, $separator);

                if ($childStr === null) {
                    continue;
                }

                $entry = $parentStr.$pathDelimiter.$childStr;

                if (! in_array($entry, $entries, true)) {
                    $entries[] = $entry;
                }
            }
        }

        return implode($separator, $entries);
    }

    /**
     * Normalize extracted scalar, enum, date, Traversable, Eloquent Model, TagListCell, or nested list values for export.
     */
    public static function normalize(mixed $value, string $separator = ', '): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof Traversable) {
            $value = iterator_to_array($value, false);
        }

        if ($value instanceof Model) {
            $display = $value->getAttribute('name')
                ?? $value->getAttribute('title')
                ?? $value->getAttribute('label');

            if ($display !== null && $display !== '') {
                return self::normalize($display, $separator);
            }

            $key = $value->getKey();

            return $key !== null ? (string) $key : '';
        }

        if (is_array($value)) {
            if ($value === []) {
                return '';
            }

            if (! array_is_list($value)) {
                return json_encode($value, JSON_THROW_ON_ERROR);
            }

            $parts = [];
            self::collectNormalizedListItems($value, $separator, $parts);

            return implode($separator, $parts);
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private static function extractDotRelationPath(string $attribute): ?string
    {
        $segments = explode('.', $attribute);

        if (count($segments) < 2) {
            return null;
        }

        $pivotIndex = array_search('pivot', $segments, true);

        if ($pivotIndex !== false) {
            $segments = array_slice($segments, 0, (int) $pivotIndex);
        } else {
            array_pop($segments);
        }

        $relations = array_values(array_filter(
            $segments,
            static fn (string $segment): bool => $segment !== '',
        ));

        return $relations !== [] ? implode('.', $relations) : null;
    }

    private static function resolveValidRelationPrefix(Model $rootModel, string $path): ?string
    {
        $segments = array_values(array_filter(
            explode('.', $path),
            static fn (string $segment): bool => $segment !== '',
        ));

        $current = $rootModel;
        $validSegments = [];

        foreach ($segments as $segment) {
            if (! Column::isSafeRelationMethod($current, $segment)) {
                break;
            }

            try {
                $relation = Relation::noConstraints(static fn (): mixed => $current->{$segment}());
            } catch (Throwable) {
                break;
            }

            if (! $relation instanceof Relation) {
                break;
            }

            $validSegments[] = $segment;

            // Cannot auto-eager-load nested relations beyond a MorphTo hop on a multi-row Builder; callers use withMorph().
            if ($relation instanceof MorphTo) {
                break;
            }

            $current = $relation->getRelated();
        }

        return $validSegments !== [] ? implode('.', $validSegments) : null;
    }

    /**
     * @param  array<array-key, mixed>  $existing
     * @param  array<array-key, mixed>  $incoming
     * @return array<array-key, mixed>
     */
    private static function mergeMorphNestedRelations(array $existing, array $incoming): array
    {
        $merged = $existing;

        foreach ($incoming as $key => $value) {
            if (is_string($key)) {
                $merged[$key] = $value;

                continue;
            }

            if (! in_array($value, $merged, true)) {
                $merged[] = $value;
            }
        }

        return $merged;
    }

    /**
     * @param  list<mixed>  $items
     * @param  list<string>  $parts
     */
    private static function collectNormalizedListItems(array $items, string $separator, array &$parts): void
    {
        foreach ($items as $item) {
            if ($item instanceof Traversable) {
                $item = iterator_to_array($item, false);
            }

            if (is_array($item)) {
                if (array_is_list($item)) {
                    self::collectNormalizedListItems($item, $separator, $parts);

                    continue;
                }

                if (array_key_exists('label', $item)) {
                    $label = self::normalize($item['label'], $separator);
                    self::appendNormalizedLeaf($label, $parts);

                    continue;
                }

                $parts[] = json_encode($item, JSON_THROW_ON_ERROR);

                continue;
            }

            $normalized = self::normalize($item, $separator);
            self::appendNormalizedLeaf($normalized, $parts);
        }
    }

    /**
     * @param  list<string>  $parts
     */
    private static function appendNormalizedLeaf(mixed $leaf, array &$parts): void
    {
        if ($leaf === null || $leaf === '') {
            return;
        }

        if (is_bool($leaf)) {
            $parts[] = $leaf ? 'true' : 'false';

            return;
        }

        if (is_scalar($leaf)) {
            $parts[] = (string) $leaf;

            return;
        }

        $parts[] = json_encode($leaf, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<mixed>
     */
    private static function readHierarchyBranch(mixed $owner, string $relation): array
    {
        if ($owner instanceof Model) {
            if (! Column::isSafeRelationMethod($owner, $relation)) {
                return [];
            }

            $branch = $owner->relationLoaded($relation)
                ? $owner->getRelation($relation)
                : $owner->getRelationValue($relation);
        } else {
            $branch = data_get($owner, $relation);
        }

        if ($branch === null) {
            return [];
        }

        if ($branch instanceof Model || (is_array($branch) && ! array_is_list($branch))) {
            return [$branch];
        }

        if ($branch instanceof Traversable) {
            return iterator_to_array($branch, false);
        }

        return is_array($branch) ? array_values($branch) : [];
    }

    private static function extractHierarchyAttribute(mixed $item, string $attribute, string $separator): ?string
    {
        $raw = ($item instanceof Model && ! str_contains($attribute, '.'))
            ? $item->getAttribute($attribute)
            : data_get($item, $attribute);

        $normalized = self::normalize($raw, $separator);

        if ($normalized === null || $normalized === '') {
            return null;
        }

        if (is_bool($normalized)) {
            return $normalized ? 'true' : 'false';
        }

        return is_scalar($normalized) ? (string) $normalized : null;
    }
}
