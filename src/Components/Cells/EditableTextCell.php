<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;

/**
 * Inline editable text cell component ("tabula:editable-text") exposing an "update" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends TextCell<TRow>
 */
class EditableTextCell extends TextCell
{
    use InteractsWithModelAttribute;

    protected ?string $placeholder = null;

    protected bool $multiline = false;

    protected bool $nullable = false;

    public function component(): string
    {
        return 'tabula:editable-text';
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function multiline(bool $enabled = true): static
    {
        $this->multiline = $enabled;

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     placeholder: string|null,
     *     multiline: bool,
     *     nullable: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'placeholder' => $this->placeholder,
            'multiline' => $this->multiline,
            'nullable' => $this->nullable,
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
                defaultRules: fn (): array => [$this->nullable ? 'nullable' : 'required', 'string'],
                valueCoercer: fn (mixed $value): ?string => ($value === null || ($value === '' && $this->nullable))
                    ? null
                    : (string) $value,
            ),
        ];
    }
}
