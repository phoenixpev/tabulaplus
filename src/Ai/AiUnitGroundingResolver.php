<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Tabula\Columns\Column;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Support\Iso4217;

/**
 * Resolves AI-only unit, minor-unit scale, currency, and scale-note grounding metadata for a Column.
 */
final class AiUnitGroundingResolver
{
    /**
     * @param  Column<mixed>  $column
     * @return array{
     *     unit?: string,
     *     minor_unit_scale?: int,
     *     currency_code?: string,
     *     currency_column?: string,
     *     scale_note?: string,
     * }|null
     */
    public function resolve(Column $column): ?array
    {
        $component = $column->getComponent();
        $isMoney = $component instanceof MoneyCell;

        $unit = $column->getAiUnit() ?? $column->getUnit();
        if (is_string($unit)) {
            $unit = trim($unit);
            if ($unit === '') {
                $unit = null;
            }
        }

        $currencyColumn = null;
        if ($isMoney) {
            $rawCurrencyColumn = $component->getCurrencyColumn();
            if (is_string($rawCurrencyColumn) && trim($rawCurrencyColumn) !== '') {
                $currencyColumn = trim($rawCurrencyColumn);
            }
        }

        $minorUnitScale = $column->getAiMinorUnitScale();
        if ($minorUnitScale === null && $isMoney) {
            if (! $component->isInCents()) {
                $minorUnitScale = 1;
            } elseif ($currencyColumn !== null) {
                $minorUnitScale = 100;
            } else {
                $exponent = Iso4217::exponent($component->getCurrency());
                $minorUnitScale = max(1, (int) (10 ** $exponent));
            }
        }

        $currencyCode = $column->getAiCurrencyCode();
        if ($currencyCode === null && $isMoney && $currencyColumn === null) {
            $rawCurrency = strtoupper(trim($component->getCurrency()));
            if (preg_match('/^[A-Z]{3}$/', $rawCurrency) === 1) {
                $currencyCode = $rawCurrency;
            }
        }

        $scaleNote = $column->getAiScaleNote();
        if ($scaleNote === null && $minorUnitScale !== null && $minorUnitScale > 1) {
            $scaleNote = "Stored in minor units (scale {$minorUnitScale}); divide by {$minorUnitScale} for display values.";
        }

        $result = [];

        if ($unit !== null) {
            $result['unit'] = $unit;
        }

        if ($minorUnitScale !== null) {
            $result['minor_unit_scale'] = $minorUnitScale;
        }

        if ($currencyCode !== null) {
            $result['currency_code'] = $currencyCode;
        }

        if ($currencyColumn !== null) {
            $result['currency_column'] = $currencyColumn;
        }

        if ($scaleNote !== null) {
            $result['scale_note'] = $scaleNote;
        }

        return $result === [] ? null : $result;
    }
}
