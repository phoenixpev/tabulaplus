<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;
use Throwable;
use Traversable;

/**
 * Inline select picker cell component ("tabula:select") exposing an "update" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BadgeCell<TRow>
 */
class SelectCell extends BadgeCell
{
    use InteractsWithModelAttribute;

    /** @var array<int|string, mixed>|Closure|string */
    protected array|Closure|string $options = [];

    protected bool $nullable = false;

    protected bool $multiple = false;

    protected ?string $placeholder = null;

    public function component(): string
    {
        return 'tabula:select';
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $options
     */
    public function options(array|Closure|string $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /**
     * @return array{
     *     colors: array<int|string, string>,
     *     labels: array<int|string, string>,
     *     default_tone: string,
     *     nullable: bool,
     *     multiple: bool,
     *     placeholder: string|null,
     *     options: list<array{value: string, label: string, tone?: string}>,
     * }
     */
    public function schemaProps(Request $request): array
    {
        $resolvedOptions = $this->resolveNormalizedOptions($request);

        $derivedColors = [];
        $derivedLabels = [];

        foreach ($resolvedOptions as $option) {
            $derivedLabels[$option['value']] = $option['label'];

            if (isset($option['tone'])) {
                $derivedColors[$option['value']] = $option['tone'];
            }
        }

        return [
            'colors' => array_replace($derivedColors, $this->colors),
            'labels' => array_replace($derivedLabels, $this->labels),
            'default_tone' => $this->defaultTone,
            'nullable' => $this->nullable,
            'multiple' => $this->multiple,
            'placeholder' => $this->placeholder,
            'options' => $resolvedOptions,
        ];
    }

    /**
     * @param  TRow  $row
     */
    public function serializeValue(mixed $value, mixed $row): mixed
    {
        if ($this->multiple) {
            return $this->serializeMultipleValue($value, $row);
        }

        if ($this->morphRelation !== null && $row instanceof Model) {
            return $this->serializeMorphValue($row);
        }

        if ($this->foreignKeyTarget !== null && $row instanceof Model) {
            return $this->serializeForeignKeyValue($row);
        }

        return parent::serializeValue($value, $row);
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        return [
            $this->buildAttributeInteraction(
                name: 'update',
                defaultRules: function (mixed $row, Request $request): array {
                    $values = array_map(
                        static fn (array $opt): string => $opt['value'],
                        $this->resolveNormalizedOptions($request),
                    );

                    if ($this->multiple) {
                        $itemRules = ($this->syncNestedRelationPath !== null && $this->options === [])
                            ? ['string']
                            : ['string', Rule::in($values)];

                        return [
                            'value' => [$this->nullable ? 'nullable' : 'present', 'array'],
                            'value.*' => $itemRules,
                        ];
                    }

                    return [
                        $this->nullable ? 'nullable' : 'required',
                        Rule::in($values),
                    ];
                },
                valueCoercer: function (mixed $value): string|int|array|null {
                    if ($this->multiple) {
                        if ($value === null) {
                            return $this->nullable ? null : [];
                        }

                        if (! is_array($value)) {
                            return [];
                        }

                        $coerced = [];

                        foreach ($value as $item) {
                            if (is_scalar($item)) {
                                $coerced[] = (string) $item;
                            }
                        }

                        return array_values(array_unique($coerced));
                    }

                    return ($value === null || ($value === '' && $this->nullable))
                        ? null
                        : (is_int($value) ? $value : (string) $value);
                },
            ),
        ];
    }

    /**
     * @return list<string>
     */
    private function serializeMultipleValue(mixed $value, mixed $row): array
    {
        if ($this->syncNestedRelationPath !== null && $row instanceof Model) {
            return $this->serializeNestedMultipleValue($row);
        }

        $source = $value;

        if (
            $this->syncRelation !== null
            && $row instanceof Model
            && ! ($source instanceof Traversable)
            && ! is_array($source)
            && Column::isSafeRelationMethod($row, $this->syncRelation)
        ) {
            $source = $row->relationLoaded($this->syncRelation)
                ? $row->getRelation($this->syncRelation)
                : $row->getRelationValue($this->syncRelation);
        }

        if (! is_array($source) && ! $source instanceof Traversable) {
            return [];
        }

        $items = [];

        foreach ($source as $item) {
            if ($item instanceof Model) {
                $lookupCol = $this->syncLookupColumn !== null && $this->syncLookupColumn !== ''
                    ? $this->syncLookupColumn
                    : $item->getKeyName();
                $rawItem = $item->getAttribute($lookupCol);
            } else {
                $rawItem = $item;
            }

            $normalized = parent::serializeValue($rawItem, $row);

            if (is_scalar($normalized) && (string) $normalized !== '') {
                $str = (string) $normalized;

                if (! in_array($str, $items, true)) {
                    $items[] = $str;
                }
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function serializeNestedMultipleValue(Model $row): array
    {
        $segments = explode('.', (string) $this->syncNestedRelationPath);

        if (count($segments) !== 2 || ! Column::isSafeRelationMethod($row, $segments[0])) {
            return [];
        }

        [$parentRel, $childRel] = $segments;
        $parents = $row->relationLoaded($parentRel)
            ? $row->getRelation($parentRel)
            : $row->getRelationValue($parentRel);

        if ($parents instanceof Model) {
            $parents = [$parents];
        } elseif (! is_array($parents) && ! $parents instanceof Traversable) {
            return [];
        }

        $items = [];

        foreach ($parents as $parent) {
            if (! $parent instanceof Model) {
                continue;
            }

            $parentLookupCol = $this->syncNestedParentLookup ?? $parent->getKeyName();
            $normalizedParent = parent::serializeValue($parent->getAttribute($parentLookupCol), $row);

            if (! is_scalar($normalizedParent) || (string) $normalizedParent === '') {
                continue;
            }

            if (! Column::isSafeRelationMethod($parent, $childRel)) {
                continue;
            }

            $children = $parent->relationLoaded($childRel)
                ? $parent->getRelation($childRel)
                : $parent->getRelationValue($childRel);

            if ($children instanceof Model) {
                $children = [$children];
            } elseif (! is_array($children) && ! $children instanceof Traversable) {
                continue;
            }

            foreach ($children as $child) {
                if (! $child instanceof Model) {
                    continue;
                }

                $childLookupCol = $this->syncNestedChildLookup ?? $child->getKeyName();
                $normalizedChild = parent::serializeValue($child->getAttribute($childLookupCol), $row);

                if (! is_scalar($normalizedChild) || (string) $normalizedChild === '') {
                    continue;
                }

                $token = (string) $normalizedParent.$this->syncNestedPathDelimiter.(string) $normalizedChild;

                if (! in_array($token, $items, true)) {
                    $items[] = $token;
                }
            }
        }

        return $items;
    }

    private function serializeMorphValue(Model $row): ?string
    {
        if ($this->morphRelation === null || ! Column::isSafeRelationMethod($row, $this->morphRelation)) {
            return null;
        }

        try {
            $morphRelation = $this->morphRelation;
            $morphRel = Relation::noConstraints(static fn (): mixed => $row->{$morphRelation}());
        } catch (Throwable) {
            return null;
        }

        if (! $morphRel instanceof MorphTo) {
            return null;
        }

        $rawType = $row->getAttribute($morphRel->getMorphType());
        $rawId = $row->getAttribute($morphRel->getForeignKeyName());

        if (! is_string($rawType) || $rawType === '' || $rawId === null || $rawId === '') {
            return null;
        }

        $resolvedClass = Relation::getMorphedModel($rawType) ?? $rawType;
        $alias = array_search($resolvedClass, $this->morphMap, true);

        if ($alias === false && array_key_exists($rawType, $this->morphMap)) {
            $alias = $rawType;
        }

        if (! is_string($alias) || $alias === '') {
            return null;
        }

        if ($this->morphLookupColumn !== null && $this->morphLookupColumn !== '') {
            $relatedModel = $row->relationLoaded($this->morphRelation)
                ? $row->getRelation($this->morphRelation)
                : $row->getRelationValue($this->morphRelation);

            if (! $relatedModel instanceof Model) {
                return null;
            }

            $lookupOrKey = parent::serializeValue($relatedModel->getAttribute($this->morphLookupColumn), $row);
        } else {
            $relatedModel = $row->relationLoaded($this->morphRelation)
                ? $row->getRelation($this->morphRelation)
                : null;
            $rawLookup = $relatedModel instanceof Model ? $relatedModel->getKey() : $rawId;
            $lookupOrKey = parent::serializeValue($rawLookup, $row);
        }

        if (! is_scalar($lookupOrKey) || (string) $lookupOrKey === '') {
            return null;
        }

        return $alias.$this->morphDelimiter.(string) $lookupOrKey;
    }

    private function serializeForeignKeyValue(Model $row): mixed
    {
        if ($this->foreignKeyTarget === null) {
            return null;
        }

        if (Column::isSafeRelationMethod($row, $this->foreignKeyTarget)) {
            try {
                $foreignKeyTarget = $this->foreignKeyTarget;
                $rel = Relation::noConstraints(static fn (): mixed => $row->{$foreignKeyTarget}());
            } catch (Throwable) {
                $rel = null;
            }

            if ($rel instanceof BelongsTo && ! $rel instanceof MorphTo) {
                $fkValue = $row->getAttribute($rel->getForeignKeyName());

                if ($fkValue === null || $fkValue === '') {
                    return null;
                }

                if ($this->foreignKeyLookupColumn !== null && $this->foreignKeyLookupColumn !== '') {
                    $relatedModel = $row->relationLoaded($this->foreignKeyTarget)
                        ? $row->getRelation($this->foreignKeyTarget)
                        : $row->getRelationValue($this->foreignKeyTarget);

                    if (! $relatedModel instanceof Model) {
                        return null;
                    }

                    return parent::serializeValue($relatedModel->getAttribute($this->foreignKeyLookupColumn), $row);
                }

                return parent::serializeValue($fkValue, $row);
            }
        }

        return parent::serializeValue($row->getAttribute($this->foreignKeyTarget), $row);
    }

    /**
     * @return list<array{value: string, label: string, tone?: string}>
     */
    protected function resolveNormalizedOptions(Request $request): array
    {
        $source = $this->options instanceof Closure
            ? ($this->options)($request)
            : $this->options;

        if (is_string($source) && enum_exists($source) && is_subclass_of($source, BackedEnum::class)) {
            $items = [];

            foreach ($source::cases() as $case) {
                $entry = [
                    'value' => (string) $case->value,
                    'label' => method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name),
                ];

                $tone = method_exists($case, 'tone')
                    ? $case->tone()
                    : (method_exists($case, 'color') ? $case->color() : null);

                if (is_string($tone) && $tone !== '') {
                    $entry['tone'] = $tone;
                }

                $items[] = $entry;
            }

            return $items;
        }

        if (! is_array($source)) {
            return [];
        }

        $items = [];

        foreach ($source as $key => $value) {
            if (is_array($value) && array_key_exists('value', $value) && array_key_exists('label', $value)) {
                $entry = [
                    'value' => (string) $value['value'],
                    'label' => (string) $value['label'],
                ];

                if (isset($value['tone']) && is_string($value['tone']) && $value['tone'] !== '') {
                    $entry['tone'] = $value['tone'];
                }

                $items[] = $entry;

                continue;
            }

            if (is_scalar($value)) {
                $items[] = [
                    'value' => (string) $key,
                    'label' => (string) $value,
                ];
            }
        }

        return $items;
    }
}
