<?php

declare(strict_types=1);

namespace App\Tables\Components;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Components\Cells\MoneyCell;

/**
 * Extended MoneyCell ("demo:order-margin") enriching rowProps with estimated net margin and threshold highlight flags.
 *
 * @template TRow of mixed = Model
 *
 * @extends MoneyCell<TRow>
 */
final class OrderMarginCell extends MoneyCell
{
    protected float $marginPercent = 28.0;

    protected int $highlightAboveCents = 50000;

    public function component(): string
    {
        return 'demo:order-margin';
    }

    public function marginPercent(float $percent = 28.0): static
    {
        $this->marginPercent = max(0.0, $percent);

        return $this;
    }

    public function highlightAboveCents(int $threshold = 50000): static
    {
        $this->highlightAboveCents = max(0, $threshold);

        return $this;
    }

    /**
     * @return array{
     *     decimals: int,
     *     prefix: string|null,
     *     suffix: string|null,
     *     locale: string|null,
     *     currency: string,
     *     currency_column: string|null,
     *     in_cents: bool,
     *     margin_percent: float,
     *     highlight_above_cents: int,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'margin_percent' => $this->marginPercent,
            'highlight_above_cents' => $this->highlightAboveCents,
        ];
    }

    /**
     * @param  TRow  $row
     * @return array{currency?: string, margin_cents: int|null, is_high_margin: bool}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        $parentProps = parent::rowProps($row, $value, $request);

        $marginCents = null;

        if (is_numeric($value)) {
            $amountCents = $this->inCents
                ? (int) round((float) $value)
                : (int) round((float) $value * 100);
            $marginCents = (int) round($amountCents * ($this->marginPercent / 100));
        }

        return [
            ...$parentProps,
            'margin_cents' => $marginCents,
            'is_high_margin' => $marginCents !== null && $marginCents >= $this->highlightAboveCents,
        ];
    }
}
