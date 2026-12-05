<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Http\Request;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;

/**
 * Inline editable date/datetime cell component ("tabula:editable-date") exposing an "update" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends DateCell<TRow>
 */
class EditableDateCell extends DateCell
{
    use InteractsWithModelAttribute;

    protected bool $withTime = false;

    protected string|DateTimeInterface|Closure|null $minDate = null;

    protected string|DateTimeInterface|Closure|null $maxDate = null;

    protected bool $nullable = false;

    public function component(): string
    {
        return 'tabula:editable-date';
    }

    public function withTime(bool $enabled = true): static
    {
        $this->withTime = $enabled;

        return $this;
    }

    public function minDate(string|DateTimeInterface|Closure|null $date): static
    {
        $this->minDate = $date;

        return $this;
    }

    public function maxDate(string|DateTimeInterface|Closure|null $date): static
    {
        $this->maxDate = $date;

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    /**
     * @return array{
     *     format: string,
     *     timezone: string|null,
     *     tooltip_format: string|null,
     *     with_time: bool,
     *     min_date: string|null,
     *     max_date: string|null,
     *     nullable: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'with_time' => $this->withTime,
            'min_date' => $this->minDate instanceof Closure ? null : $this->normalizeDateBound($this->minDate),
            'max_date' => $this->maxDate instanceof Closure ? null : $this->normalizeDateBound($this->maxDate),
            'nullable' => $this->nullable,
        ];
    }

    /**
     * @return array{min_date?: string, max_date?: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        $props = [];

        if ($this->minDate instanceof Closure) {
            $min = $this->normalizeDateBound(($this->minDate)($row, $value, $request));

            if ($min !== null) {
                $props['min_date'] = $min;
            }
        }

        if ($this->maxDate instanceof Closure) {
            $max = $this->normalizeDateBound(($this->maxDate)($row, $value, $request));

            if ($max !== null) {
                $props['max_date'] = $max;
            }
        }

        return $props;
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
                    $rules = [$this->nullable ? 'nullable' : 'required', 'date'];

                    $min = $this->resolveBoundForRow($this->minDate, $row, $request);
                    $max = $this->resolveBoundForRow($this->maxDate, $row, $request);

                    if ($min !== null) {
                        $rules[] = "after_or_equal:{$min}";
                    }

                    if ($max !== null) {
                        $rules[] = "before_or_equal:{$max}";
                    }

                    return $rules;
                },
                valueCoercer: function (mixed $value): ?CarbonImmutable {
                    if ($value === null || $value === '') {
                        return null;
                    }

                    $tz = $this->timezone ?? 'UTC';

                    return CarbonImmutable::parse((string) $value, $tz)->utc();
                },
            ),
        ];
    }

    private function resolveBoundForRow(string|DateTimeInterface|Closure|null $bound, mixed $row, Request $request): ?string
    {
        if ($bound instanceof Closure) {
            return $this->normalizeDateBound($bound($row, null, $request));
        }

        return $this->normalizeDateBound($bound);
    }

    private function normalizeDateBound(mixed $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        if ($date instanceof DateTimeInterface) {
            return CarbonImmutable::instance($date)->format($this->withTime ? 'Y-m-d\TH:i' : 'Y-m-d');
        }

        return is_string($date) ? $date : null;
    }
}
