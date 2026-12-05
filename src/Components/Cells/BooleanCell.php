<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\CellComponent;

/**
 * Boolean cell component ("tabula:boolean").
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
class BooleanCell extends CellComponent
{
    protected string $trueLabel = 'Yes';

    protected string $falseLabel = 'No';

    public function component(): string
    {
        return 'tabula:boolean';
    }

    public function trueLabel(string $label): static
    {
        $this->trueLabel = $label;

        return $this;
    }

    public function falseLabel(string $label): static
    {
        $this->falseLabel = $label;

        return $this;
    }

    /**
     * @return array{true_label: string, false_label: string}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'true_label' => $this->trueLabel,
            'false_label' => $this->falseLabel,
        ];
    }

    public function serializeValue(mixed $value, mixed $row): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $filtered = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            if ($filtered !== null) {
                return $filtered;
            }
        }

        return (bool) $value;
    }
}
