<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Tabula\Support\ScalarNormalizer;

/**
 * Compact status dot + label cell component ("tabula:status-dot") with optional pulse animation.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BadgeCell<TRow>
 */
class StatusDotCell extends BadgeCell
{
    /** @var list<string> */
    protected array $pulseValues = [];

    protected ?Closure $pulseResolver = null;

    public function component(): string
    {
        return 'tabula:status-dot';
    }

    /**
     * @param  list<string|BackedEnum>|Closure  $values
     */
    public function pulse(array|Closure $values): static
    {
        if ($values instanceof Closure) {
            $this->pulseResolver = $values;
            $this->pulseValues = [];

            return $this;
        }

        $this->pulseResolver = null;
        $this->pulseValues = array_values(array_map(
            static fn (mixed $item): string => ScalarNormalizer::toString($item),
            $values,
        ));

        return $this;
    }

    /**
     * @return array{
     *     colors: array<int|string, string>,
     *     labels: array<int|string, string>,
     *     default_tone: string,
     *     pulse_values: list<string>,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'pulse_values' => $this->pulseValues,
        ];
    }

    /**
     * @return array{pulse?: bool}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        if ($this->pulseResolver === null) {
            return [];
        }

        return ['pulse' => (bool) ($this->pulseResolver)($row, $value, $request)];
    }
}
