<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Closure;
use Illuminate\Http\Request;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;

/**
 * Compact inline checkbox cell component ("tabula:checkbox") exposing a "toggle" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BooleanCell<TRow>
 */
class CheckboxCell extends BooleanCell
{
    use InteractsWithModelAttribute;

    protected string|Closure|null $label = null;

    public function component(): string
    {
        return 'tabula:checkbox';
    }

    public function label(string|Closure|null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @return array{true_label: string, false_label: string, label: string|null}
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'label' => is_string($this->label) ? $this->label : null,
        ];
    }

    /**
     * @return array{label?: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        if (! $this->label instanceof Closure) {
            return [];
        }

        $resolved = ($this->label)($row, $value, $request);

        return is_string($resolved) && $resolved !== '' ? ['label' => $resolved] : [];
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
