<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Enum-aware badge cell component ("tabula:badge") deriving labels and tones from a BackedEnum.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BadgeCell<TRow>
 */
class EnumCell extends BadgeCell
{
    /** @var class-string<BackedEnum>|null */
    protected ?string $enumClass = null;

    /**
     * @param  class-string<BackedEnum>  $enumClass
     */
    public function enum(string $enumClass): static
    {
        $this->enumClass = $enumClass;

        return $this;
    }

    /**
     * @return class-string<BackedEnum>|null
     */
    public function getEnumClass(): ?string
    {
        return $this->enumClass;
    }

    /**
     * @return array{colors: array<int|string, string>, labels: array<int|string, string>, default_tone: string}
     */
    public function schemaProps(Request $request): array
    {
        if ($this->enumClass === null) {
            return parent::schemaProps($request);
        }

        $autoLabels = [];
        $autoColors = [];

        foreach ($this->enumClass::cases() as $case) {
            $key = $case->value;
            $autoLabels[$key] = method_exists($case, 'label')
                ? (string) $case->label()
                : Str::headline($case->name);

            $tone = null;

            if (method_exists($case, 'tone')) {
                $tone = $case->tone();
            } elseif (method_exists($case, 'color')) {
                $tone = $case->color();
            }

            if (is_string($tone) && $tone !== '') {
                $autoColors[$key] = $tone;
            }
        }

        return [
            'colors' => array_replace($autoColors, $this->colors),
            'labels' => array_replace($autoLabels, $this->labels),
            'default_tone' => $this->defaultTone,
        ];
    }
}
