<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use InvalidArgumentException;
use Tabula\Ai\AiDecimalMath;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Support\Iso4217;
use Tabula\Tests\TestCase;

final class AiDecimalMathTest extends TestCase
{
    public function test_minor_unit_conversions_and_iso4217_exponents(): void
    {
        $this->assertSame('500', AiDecimalMath::toMinorUnits('5.00', Iso4217::exponent('USD')));
        $this->assertSame('5', AiDecimalMath::toMinorUnits('5', Iso4217::exponent('JPY')));
        $this->assertSame('1255', AiDecimalMath::toMinorUnits('1.255', Iso4217::exponent('KWD')));
        $this->assertSame('1256', AiDecimalMath::toMinorUnits('1.2555', Iso4217::exponent('KWD')));
        $this->assertSame('12345', AiDecimalMath::toMinorUnits('1.2345', Iso4217::exponent('CLF')));
        $this->assertSame('-250', AiDecimalMath::toMinorUnits('-2.5', 2));

        $this->assertSame('899.10', AiDecimalMath::fromMinorUnits('89910', 2));
        $this->assertSame('0.05', AiDecimalMath::fromMinorUnits('5', 2));
        $this->assertSame('-0.05', AiDecimalMath::fromMinorUnits('-5', 2));
        $this->assertSame('0.00', AiDecimalMath::fromMinorUnits('0', 2));
        $this->assertSame('2000000', AiDecimalMath::fromMinorUnits('2000000', 0));
        $this->assertSame('12.345', AiDecimalMath::fromMinorUnits('12345', 3));
        $this->assertSame('1.0005', AiDecimalMath::fromMinorUnits('10005', 4));

        $this->assertSame('9.00', AiDecimalMath::formatDisplayDecimal('9', 2));
        $this->assertSame('15', AiDecimalMath::formatDisplayDecimal('15.00', 0));
        $this->assertSame('13.5', AiDecimalMath::formatDisplayDecimal('13.50', 0));
    }

    public function test_half_up_rounding_and_all_seven_operations_match_between_bcmath_and_pure_php(): void
    {
        // 999 * 0.9 = 899.1 -> 899; 995 * 0.9 = 895.5 -> 896; 50 * 1.15 = 57.5 -> 58; -50 * 1.15 = -57.5 -> -58
        $cases = [
            ['999', AiWhatIfOperation::DiscountPercent, '10', null, null, true, '899'],
            ['995', AiWhatIfOperation::DiscountPercent, '10', null, null, true, '896'],
            ['50', AiWhatIfOperation::MarkupPercent, '15', null, null, true, '58'],
            ['-50', AiWhatIfOperation::MarkupPercent, '15', null, null, true, '-58'],
            ['1000', AiWhatIfOperation::MultiplyPercent, '90', null, null, true, '900'],
            ['1000', AiWhatIfOperation::AddConstant, '500', null, null, true, '1500'],
            ['300', AiWhatIfOperation::AddConstant, '-500', '0', null, true, '0'],
            ['1000', AiWhatIfOperation::SetConstant, '2500', null, null, true, '2500'],
            ['3000', AiWhatIfOperation::CapMax, '2500', null, null, true, '2500'],
            ['1500', AiWhatIfOperation::CapMax, '2500', null, null, true, '1500'],
            ['1500', AiWhatIfOperation::FloorMin, '2000', null, null, true, '2000'],
            ['3000', AiWhatIfOperation::FloorMin, '2000', null, null, true, '3000'],
            ['100', AiWhatIfOperation::MarkupPercent, '15', null, null, false, '115'],
            ['9.99', AiWhatIfOperation::DiscountPercent, '10', null, null, false, '8.991'],
            ['100', AiWhatIfOperation::MarkupPercent, '200', null, '250', false, '250'],
            // Huge values beyond 64-bit integer limits
            ['999999999999999999999', AiWhatIfOperation::AddConstant, '1', null, null, true, '1000000000000000000000'],
        ];

        foreach ($cases as [$current, $op, $operand, $clampMin, $clampMax, $roundInt, $expected]) {
            $bcResult = AiDecimalMath::applyOperation($current, $op, $operand, $clampMin, $clampMax, $roundInt, forcePurePhp: false);
            $pureResult = AiDecimalMath::applyOperation($current, $op, $operand, $clampMin, $clampMax, $roundInt, forcePurePhp: true);

            $this->assertSame($expected, $bcResult);
            $this->assertSame($bcResult, $pureResult);
        }
    }

    public function test_delta_percent_and_bcmath_pure_php_parity(): void
    {
        $this->assertNull(AiDecimalMath::deltaPercent('0', '100', forcePurePhp: false));
        $this->assertNull(AiDecimalMath::deltaPercent('0.00', '0', forcePurePhp: true));

        $pairs = [
            ['100000.00', '-6000.00', -6.0],
            ['70000.00', '-4500.00', -6.43],
            ['60000.00', '-6000.00', -10.0],
            ['2000000', '-75000', -3.75],
            ['300', '100', 33.33],
            ['300', '200', 66.67],
            ['100', '0', 0.0],
        ];

        foreach ($pairs as [$before, $delta, $expectedPct]) {
            $bc = AiDecimalMath::deltaPercent($before, $delta, forcePurePhp: false);
            $pure = AiDecimalMath::deltaPercent($before, $delta, forcePurePhp: true);

            $this->assertSame($expectedPct, $bc);
            $this->assertSame($bc, $pure);
        }

        // Verify arithmetic parity on negative & fractional decimals
        $this->assertSame(
            AiDecimalMath::add('123.456', '-23.456', forcePurePhp: false),
            AiDecimalMath::add('123.456', '-23.456', forcePurePhp: true),
        );
        $this->assertSame('100', AiDecimalMath::add('123.456', '-23.456', forcePurePhp: true));
        $this->assertSame('-1000', AiDecimalMath::sub('-500', '500', forcePurePhp: true));
        $this->assertSame('0', AiDecimalMath::sub('5.5', '5.50', forcePurePhp: true));
    }

    public function test_rational_fractions_and_normalization_guards(): void
    {
        $this->assertSame(['num' => '23', 'den' => '20'], AiDecimalMath::toRationalFraction(AiWhatIfOperation::MarkupPercent, '15'));
        $this->assertSame(['num' => '9', 'den' => '10'], AiDecimalMath::toRationalFraction(AiWhatIfOperation::DiscountPercent, '10'));
        $this->assertSame(['num' => '7', 'den' => '8'], AiDecimalMath::toRationalFraction(AiWhatIfOperation::DiscountPercent, '12.5'));
        $this->assertSame(['num' => '0', 'den' => '1'], AiDecimalMath::toRationalFraction(AiWhatIfOperation::MultiplyPercent, '0'));

        $this->assertSame('0.0001', AiDecimalMath::normalizeDecimal('1e-4'));
        $this->assertSame('-2500', AiDecimalMath::normalizeDecimal('-2.5E3'));
        $this->assertSame(100, AiDecimalMath::toJsonNumber('100'));
        $this->assertSame(100.5, AiDecimalMath::toJsonNumber('100.5'));

        $this->expectException(InvalidArgumentException::class);
        AiDecimalMath::normalizeDecimal(INF);
    }
}
