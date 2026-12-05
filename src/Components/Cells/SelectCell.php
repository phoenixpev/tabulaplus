<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;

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
            'placeholder' => $this->placeholder,
            'options' => $resolvedOptions,
        ];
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

                    return [
                        $this->nullable ? 'nullable' : 'required',
                        Rule::in($values),
                    ];
                },
                valueCoercer: fn (mixed $value): string|int|null => ($value === null || ($value === '' && $this->nullable))
                    ? null
                    : (is_int($value) ? $value : (string) $value),
            ),
        ];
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
