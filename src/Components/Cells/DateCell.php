<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Request;
use Tabula\Components\CellComponent;

/**
 * Date/datetime cell component ("tabula:date") normalizing DateTimeInterface values to UTC ISO-8601.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
class DateCell extends CellComponent
{
    protected string $format = 'date';

    protected ?string $timezone = null;

    protected ?string $tooltipFormat = null;

    public function component(): string
    {
        return 'tabula:date';
    }

    public function format(string $format = 'date'): static
    {
        $this->format = $format;

        return $this;
    }

    public function timezone(?string $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function tooltipFormat(?string $tooltipFormat): static
    {
        $this->tooltipFormat = $tooltipFormat;

        return $this;
    }

    /**
     * @return array{format: string, timezone: string|null, tooltip_format: string|null}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'format' => $this->format,
            'timezone' => $this->timezone,
            'tooltip_format' => $this->tooltipFormat,
        ];
    }

    public function serializeValue(mixed $value, mixed $row): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
