<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Comparison;

use Tabula\Comparison\VarianceCalculator;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Tests\TestCase;

final class VarianceCalculatorTest extends TestCase
{
    public function test_computes_higher_lower_and_neutral_polarities_and_negative_baselines(): void
    {
        $upGood = VarianceCalculator::compute(125, 100, ComparisonPolarity::HigherIsBetter);
        $this->assertSame(25, $upGood['delta']);
        $this->assertSame(25.0, $upGood['delta_percent']);
        $this->assertSame('up', $upGood['direction']);
        $this->assertSame('positive', $upGood['sentiment']);
        $this->assertSame('ok', $upGood['status']);

        $downBad = VarianceCalculator::compute(80, 100, ComparisonPolarity::HigherIsBetter);
        $this->assertSame(-20, $downBad['delta']);
        $this->assertSame(-20.0, $downBad['delta_percent']);
        $this->assertSame('down', $downBad['direction']);
        $this->assertSame('negative', $downBad['sentiment']);

        $upBad = VarianceCalculator::compute(5.0, 4.0, ComparisonPolarity::LowerIsBetter);
        $this->assertSame(1.0, $upBad['delta']);
        $this->assertSame(25.0, $upBad['delta_percent']);
        $this->assertSame('up', $upBad['direction']);
        $this->assertSame('negative', $upBad['sentiment']);

        $downGood = VarianceCalculator::compute(3.0, 4.0, ComparisonPolarity::LowerIsBetter);
        $this->assertSame(-1.0, $downGood['delta']);
        $this->assertSame(-25.0, $downGood['delta_percent']);
        $this->assertSame('down', $downGood['direction']);
        $this->assertSame('positive', $downGood['sentiment']);

        $neutral = VarianceCalculator::compute(150, 100, ComparisonPolarity::Neutral);
        $this->assertSame('up', $neutral['direction']);
        $this->assertSame('neutral', $neutral['sentiment']);

        // Uses abs($prior) so -100 -> -50 correctly shows +50.0% improvement.
        $negBaseline = VarianceCalculator::compute(-50, -100, ComparisonPolarity::HigherIsBetter);
        $this->assertSame(50, $negBaseline['delta']);
        $this->assertSame(50.0, $negBaseline['delta_percent']);
        $this->assertSame('up', $negBaseline['direction']);
        $this->assertSame('positive', $negBaseline['sentiment']);
    }

    public function test_handles_zero_baselines_missing_current_and_non_coerced_avg_prior(): void
    {
        $na = VarianceCalculator::compute(50, 0, ComparisonPolarity::HigherIsBetter, ZeroBaselineBehavior::Na);
        $this->assertSame(50, $na['delta']);
        $this->assertNull($na['delta_percent']);
        $this->assertSame('up', $na['direction']);
        $this->assertSame('positive', $na['sentiment']);
        $this->assertSame('zero_baseline', $na['status']);

        $new = VarianceCalculator::compute(50, 0, ComparisonPolarity::HigherIsBetter, ZeroBaselineBehavior::New);
        $this->assertSame(50, $new['delta']);
        $this->assertNull($new['delta_percent']);
        $this->assertSame('new', $new['status']);

        $capPos = VarianceCalculator::compute(50, 0, ComparisonPolarity::HigherIsBetter, ZeroBaselineBehavior::InfinityCap, 999.9);
        $this->assertSame(999.9, $capPos['delta_percent']);
        $this->assertSame('capped', $capPos['status']);

        $capNeg = VarianceCalculator::compute(-50, 0, ComparisonPolarity::HigherIsBetter, ZeroBaselineBehavior::InfinityCap, 999.9);
        $this->assertSame(-999.9, $capNeg['delta_percent']);
        $this->assertSame('capped', $capNeg['status']);

        $bothZero = VarianceCalculator::compute(0, 0, ComparisonPolarity::HigherIsBetter, ZeroBaselineBehavior::New);
        $this->assertSame(0, $bothZero['delta']);
        $this->assertSame(0.0, $bothZero['delta_percent']);
        $this->assertSame('flat', $bothZero['direction']);
        $this->assertSame('neutral', $bothZero['sentiment']);
        $this->assertSame('ok', $bothZero['status']);

        $missingCurrent = VarianceCalculator::compute(null, 100);
        $this->assertSame('none', $missingCurrent['direction']);
        $this->assertSame('neutral', $missingCurrent['sentiment']);
        $this->assertSame('missing_current', $missingCurrent['status']);

        // For AVG/MIN/MAX metrics with empty prior window ($coerceNullPriorToZero = false)
        $avgNullPrior = VarianceCalculator::compute(4.5, null, ComparisonPolarity::LowerIsBetter, ZeroBaselineBehavior::Na, 999.9, false);
        $this->assertNull($avgNullPrior['prior']);
        $this->assertNull($avgNullPrior['delta']);
        $this->assertNull($avgNullPrior['delta_percent']);
        $this->assertSame('none', $avgNullPrior['direction']);
        $this->assertSame('zero_baseline', $avgNullPrior['status']);
    }

    public function test_computes_segregated_multi_currency_variance_without_summing(): void
    {
        $multi = VarianceCalculator::computeMultiCurrency(
            currentByCurrency: ['USD' => 18420000, 'GBP' => 120000],
            priorByCurrency: ['USD' => 16150000, 'CAD' => 5000],
            polarity: ComparisonPolarity::HigherIsBetter,
            format: ComparisonFormat::DeltaAndPercent,
            zeroBaseline: ZeroBaselineBehavior::New,
            infinityCapPercent: 999.9,
            coerceNullPriorToZero: true,
            sparklineRequested: true,
            sparklinesByCurrency: null,
        );

        $this->assertSame(['CAD', 'GBP', 'USD'], array_keys($multi['by_currency']));
        $this->assertSame('multi_currency', $multi['sparkline_omitted_reason']);

        $this->assertSame(-5000, $multi['by_currency']['CAD']['delta']);
        $this->assertSame(-100.0, $multi['by_currency']['CAD']['delta_percent']);
        $this->assertSame('down', $multi['by_currency']['CAD']['direction']);
        $this->assertSame('negative', $multi['by_currency']['CAD']['sentiment']);

        $this->assertSame(120000, $multi['by_currency']['GBP']['delta']);
        $this->assertNull($multi['by_currency']['GBP']['delta_percent']);
        $this->assertSame('new', $multi['by_currency']['GBP']['status']);

        $this->assertSame(2270000, $multi['by_currency']['USD']['delta']);
        $this->assertSame(14.06, $multi['by_currency']['USD']['delta_percent']);
        $this->assertSame('positive', $multi['by_currency']['USD']['sentiment']);
    }
}
