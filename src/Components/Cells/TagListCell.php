<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Traversable;
use UnitEnum;

/**
 * Multi-tag pill cell component ("tabula:tag-list") normalizing arrays, collections, or delimited strings.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BadgeCell<TRow>
 */
class TagListCell extends BadgeCell
{
    protected int $maxVisible = 3;

    protected ?string $separator = null;

    protected ?string $labelAttribute = null;

    protected ?string $valueAttribute = null;

    protected ?Closure $colorResolver = null;

    public function component(): string
    {
        return 'tabula:tag-list';
    }

    public function maxVisible(int $count = 3): static
    {
        $this->maxVisible = max(1, $count);

        return $this;
    }

    public function separator(?string $delimiter = null): static
    {
        $this->separator = $delimiter;

        return $this;
    }

    public function labelAttribute(?string $attr = null): static
    {
        $this->labelAttribute = $attr;

        return $this;
    }

    public function valueAttribute(?string $attr = null): static
    {
        $this->valueAttribute = $attr;

        return $this;
    }

    public function getValueAttribute(): ?string
    {
        return $this->valueAttribute;
    }

    public function getLabelAttribute(): ?string
    {
        return $this->labelAttribute;
    }

    public function getSeparator(): ?string
    {
        return $this->separator;
    }

    /**
     * @param  array<int|string, string>|Closure  $colors
     */
    public function colors(array|Closure $colors): static
    {
        if ($colors instanceof Closure) {
            $this->colorResolver = $colors;
            $this->colors = [];

            return $this;
        }

        $this->colorResolver = null;
        $this->colors = $colors;

        return $this;
    }

    /**
     * @return array{max_visible: int, default_tone: string}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'max_visible' => $this->maxVisible,
            'default_tone' => $this->defaultTone,
        ];
    }

    /**
     * @return list<array{value: string, label: string, tone: string}>
     */
    public function serializeValue(mixed $value, mixed $row): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_string($value)) {
            if ($this->separator !== null && $this->separator !== '') {
                $items = array_values(array_filter(
                    array_map('trim', explode($this->separator, $value)),
                    static fn (string $part): bool => $part !== '',
                ));
            } else {
                $items = [$value];
            }
        } elseif ($value instanceof Traversable) {
            $items = iterator_to_array($value, false);
        } elseif (is_array($value)) {
            $items = array_values($value);
        } else {
            $items = [$value];
        }

        $tags = [];

        foreach ($items as $item) {
            if ($item === null || $item === '') {
                continue;
            }

            if ($item instanceof BackedEnum) {
                $itemValue = (string) $item->value;
                $itemLabel = method_exists($item, 'label')
                    ? (string) $item->label()
                    : ($this->labels[$itemValue] ?? Str::headline($item->name));
                $enumTone = method_exists($item, 'tone') ? $item->tone() : (method_exists($item, 'color') ? $item->color() : null);
                $tone = $this->resolveTagTone($itemValue, $itemLabel, $item, $row)
                    ?? (is_string($enumTone) && $enumTone !== '' ? $enumTone : $this->defaultTone);
            } elseif ($item instanceof UnitEnum) {
                $itemValue = $item->name;
                $itemLabel = $this->labels[$itemValue] ?? Str::headline($item->name);
                $tone = $this->resolveTagTone($itemValue, $itemLabel, $item, $row) ?? $this->defaultTone;
            } elseif (is_array($item) || is_object($item)) {
                $labelKey = $this->labelAttribute ?? 'label';
                $rawLabel = data_get($item, $labelKey) ?? data_get($item, 'name') ?? data_get($item, 'title') ?? '';
                $itemLabel = is_scalar($rawLabel) ? (string) $rawLabel : '';

                $valKey = $this->valueAttribute ?? 'value';
                $rawValue = data_get($item, $valKey) ?? data_get($item, 'id') ?? $itemLabel;
                $itemValue = is_scalar($rawValue) ? (string) $rawValue : $itemLabel;

                if ($itemLabel === '' && $itemValue === '') {
                    continue;
                }

                if ($itemLabel === '') {
                    $itemLabel = $itemValue;
                }

                $explicitTone = data_get($item, 'tone');
                $tone = $this->resolveTagTone($itemValue, $itemLabel, $item, $row)
                    ?? (is_string($explicitTone) && $explicitTone !== '' ? $explicitTone : $this->defaultTone);
            } else {
                $itemValue = (string) $item;
                $itemLabel = $this->labels[$itemValue] ?? $itemValue;
                $tone = $this->resolveTagTone($itemValue, $itemLabel, $item, $row) ?? $this->defaultTone;
            }

            $tags[] = [
                'value' => $itemValue,
                'label' => $itemLabel,
                'tone' => $tone,
            ];
        }

        return $tags;
    }

    private function resolveTagTone(string $value, string $label, mixed $item, mixed $row): ?string
    {
        if ($this->colorResolver !== null) {
            $resolved = ($this->colorResolver)($value, $item, $row);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        return $this->colors[$value] ?? $this->colors[$label] ?? null;
    }
}
