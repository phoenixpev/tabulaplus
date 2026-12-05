<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;

/**
 * Inline boolean switch cell component ("tabula:toggle") exposing a "toggle" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BooleanCell<TRow>
 */
class ToggleCell extends BooleanCell
{
    use InteractsWithModelAttribute;

    protected string $onLabel = 'On';

    protected string $offLabel = 'Off';

    public function component(): string
    {
        return 'tabula:toggle';
    }

    public function onLabel(string $label): static
    {
        $this->onLabel = $label;

        return $this;
    }

    public function offLabel(string $label): static
    {
        $this->offLabel = $label;

        return $this;
    }

    /**
     * @return array{true_label: string, false_label: string, on_label: string, off_label: string}
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'on_label' => $this->onLabel,
            'off_label' => $this->offLabel,
        ];
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        return [
            $this->buildAttributeInteraction(
                name: 'toggle',
                defaultRules: ['required', 'boolean'],
                valueCoercer: static fn (mixed $value): bool => (bool) filter_var($value, FILTER_VALIDATE_BOOL),
            ),
        ];
    }
}
