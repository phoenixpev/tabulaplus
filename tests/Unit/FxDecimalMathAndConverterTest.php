<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Processors\Processor;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Fx\FxConfig;
use Tabula\Fx\FxConverter;
use Tabula\Fx\FxDecimalMath;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxRateQuote;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Fx\Providers\StaticFxRateProvider;

final class FxDecimalMathAndConverterTest extends TestCase
{
    public function test_bcmath_and_pure_php_produce_identical_arithmetic_results(): void
    {
        $addCases = [
            ['0', '0', '0'],
            ['123.45', '0.55', '124'],
            ['-10.25', '10.25', '0'],
            ['-10.25', '3.1', '-7.15'],
            ['0.00000001', '0.00000009', '0.0000001'],
            ['99999999999999999999.99', '0.01', '100000000000000000000'],
            ['1.5e-4', '2.5E-4', '0.0004'],
            ['-0.00', '0.00', '0'],
        ];

        foreach ($addCases as [$a, $b, $expected]) {
            $bc = FxDecimalMath::add($a, $b, forcePurePhp: false);
            $pure = FxDecimalMath::add($a, $b, forcePurePhp: true);
            $this->assertSame($expected, $bc, "add({$a}, {$b}) bcmath");
            $this->assertSame($bc, $pure, "add({$a}, {$b}) parity");
        }

        $subCases = [
            ['10', '3.75', '6.25'],
            ['3.75', '10', '-6.25'],
            ['-5.5', '-5.5', '0'],
            ['0.3', '0.1', '0.2'],
        ];

        foreach ($subCases as [$a, $b, $expected]) {
            $bc = FxDecimalMath::sub($a, $b, forcePurePhp: false);
            $pure = FxDecimalMath::sub($a, $b, forcePurePhp: true);
            $this->assertSame($expected, $bc, "sub({$a}, {$b}) bcmath");
            $this->assertSame($bc, $pure, "sub({$a}, {$b}) parity");
        }

        $mulCases = [
            ['1000', '0.0067', '6.7'],
            ['100.50', '1.0845', '108.99225'],
            ['-1000', '1.0845', '-1084.5'],
            ['0.00000123', '1000000', '1.23'],
            ['0', '-99.99', '0'],
            ['12345678901234567890', '2', '24691357802469135780'],
        ];

        foreach ($mulCases as [$a, $b, $expected]) {
            $bc = FxDecimalMath::mul($a, $b, forcePurePhp: false);
            $pure = FxDecimalMath::mul($a, $b, forcePurePhp: true);
            $this->assertSame($expected, $bc, "mul({$a}, {$b}) bcmath");
            $this->assertSame($bc, $pure, "mul({$a}, {$b}) parity");
        }

        $divCases = [
            ['1', '3', 12, '0.333333333333'],
            ['2', '3', 12, '0.666666666667'],
            ['1', '2', 0, '1'],
            ['-1', '2', 0, '-1'],
            ['1', '1.25', 12, '0.8'],
            ['1.20', '1.20', 12, '1'],
            ['-1', '1000', 2, '0'],
            ['0', '7', 4, '0'],
            ['2', '400', 2, '0.01'],
            ['1.23', '0.0001', 0, '12300'],
        ];

        foreach ($divCases as [$a, $b, $scale, $expected]) {
            $bc = FxDecimalMath::div($a, $b, $scale, forcePurePhp: false);
            $pure = FxDecimalMath::div($a, $b, $scale, forcePurePhp: true);
            $this->assertSame($expected, $bc, "div({$a}, {$b}, {$scale}) bcmath");
            $this->assertSame($bc, $pure, "div({$a}, {$b}, {$scale}) parity");
        }

        $pow10Cases = [
            ['0.0067', 2, '0.67'],
            ['3.25', -1, '0.325'],
            ['1000', -2, '10'],
            ['100', 3, '100000'],
            ['-0.0067', 2, '-0.67'],
            ['0', 5, '0'],
            ['1.25', 0, '1.25'],
        ];

        foreach ($pow10Cases as [$val, $exp, $expected]) {
            $bc = FxDecimalMath::scalePow10($val, $exp, forcePurePhp: false);
            $pure = FxDecimalMath::scalePow10($val, $exp, forcePurePhp: true);
            $this->assertSame($expected, $bc, "scalePow10({$val}, {$exp}) bcmath");
            $this->assertSame($bc, $pure, "scalePow10({$val}, {$exp}) parity");
        }

        $cmpCases = [
            ['1.0', '1', 0],
            ['-0.0', '0', 0],
            ['-1.5', '-1.49', -1],
            ['1.0001', '1.00009', 1],
            ['-2', '1', -1],
        ];

        foreach ($cmpCases as [$a, $b, $expected]) {
            $this->assertSame($expected, FxDecimalMath::compare($a, $b, forcePurePhp: false));
            $this->assertSame($expected, FxDecimalMath::compare($a, $b, forcePurePhp: true));
        }
    }

    public function test_half_up_rounding_parity_and_fixed_trailing_zeros(): void
    {
        $cases = [
            ['0.5', 0, true, '1'],
            ['1.5', 0, true, '2'],
            ['2.5', 0, true, '3'],
            ['-0.5', 0, true, '-1'],
            ['-1084.5', 0, true, '-1085'],
            ['-1084.4999', 0, true, '-1084'],
            ['108.995', 2, true, '109'],
            ['108.995', 2, false, '109.00'],
            ['108.994', 2, false, '108.99'],
            ['0.004', 0, true, '0'],
            ['-0.004', 2, false, '0.00'],
            ['-0.004', 2, true, '0'],
            ['1.005', 2, true, '1.01'],
        ];

        foreach ($cases as [$value, $scale, $trim, $expected]) {
            $bc = FxDecimalMath::roundHalfUp($value, $scale, $trim, forcePurePhp: false);
            $pure = FxDecimalMath::roundHalfUp($value, $scale, $trim, forcePurePhp: true);
            $this->assertSame($expected, $bc, "roundHalfUp({$value}, {$scale}) bcmath");
            $this->assertSame($bc, $pure, "roundHalfUp({$value}, {$scale}) parity");
        }
    }

    public function test_decimal_math_rejects_invalid_inputs(): void
    {
        foreach (['', '   ', 'abc', '1.2.3', '1e1001'] as $invalid) {
            try {
                FxDecimalMath::normalize($invalid);
                $this->fail("Expected InvalidArgumentException for [{$invalid}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([NAN, INF, -INF] as $invalidFloat) {
            try {
                FxDecimalMath::normalize($invalidFloat);
                $this->fail('Expected InvalidArgumentException for non-finite float.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        FxDecimalMath::div('10', '0');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function mathEngineProvider(): iterable
    {
        yield 'default (bcmath when loaded)' => [false];
        yield 'forced pure-PHP fallback' => [true];
    }

    #[DataProvider('mathEngineProvider')]
    public function test_converter_handles_iso4217_minor_units_major_units_and_negatives(bool $forcePurePhp): void
    {
        $converter = new FxConverter(forcePurePhp: $forcePurePhp);

        // JPY (0) -> USD (2), in_cents = true: 1000 * 0.0067 * 10^(2-0) = 670 cents ($6.70)
        $this->assertSame(670, $converter->convertAmount(1000, 'JPY', 'USD', '0.0067', inCents: true));
        $this->assertSame('0.67', $converter->sqlMultiplier('0.0067', 'JPY', 'USD', inCents: true));

        // KWD (3) -> USD (2), in_cents = true: 1000 * 3.25 * 10^(2-3) = 325 cents ($3.25)
        $this->assertSame(325, $converter->convertAmount(1000, 'KWD', 'USD', '3.25', inCents: true));
        $this->assertSame('0.325', $converter->sqlMultiplier('3.25', 'KWD', 'USD', inCents: true));

        // UYI (0) -> EUR (2), in_cents = true: 100 * 0.025 * 10^(2-0) = 250 cents (€2.50)
        $this->assertSame(250, $converter->convertAmount(100, 'UYI', 'EUR', '0.025', inCents: true));
        $this->assertSame('2.5', $converter->sqlMultiplier('0.025', 'UYI', 'EUR', inCents: true));

        // CLF (4) -> USD (2), in_cents = true: 10000 * 38.5 * 10^(2-4) = 3850 cents ($38.50)
        $this->assertSame(3850, $converter->convertAmount(10000, 'CLF', 'USD', '38.5', inCents: true));

        // in_cents = false (major decimal units): 100.50 EUR * 1.0845 = 108.99225 -> 108.99 USD
        $this->assertSame(108.99, $converter->convertAmount('100.50', 'EUR', 'USD', '1.0845', inCents: false));
        $this->assertSame('1.0845', $converter->sqlMultiplier('1.0845', 'EUR', 'USD', inCents: false));

        // Negative amounts preserve sign with half-up magnitude rounding: -1000 * 1.0845 = -1084.5 -> -1085
        $this->assertSame(-1085, $converter->convertAmount(-1000, 'EUR', 'USD', '1.0845', inCents: true));
        $this->assertSame(-108.99, $converter->convertAmount('-100.50', 'EUR', 'USD', '1.0845', inCents: false));
        $this->assertSame(-670, $converter->convertAmount(-1000, 'JPY', 'USD', '0.0067', inCents: true));
        $this->assertSame(-325, $converter->convertAmount(-1000, 'KWD', 'USD', '3.25', inCents: true));

        // Same currency returns exact amount untouched.
        $this->assertSame(1234, $converter->convertAmount(1234, 'USD', 'USD', '999', inCents: true));
        $this->assertSame('1', $converter->sqlMultiplier('999', 'USD', 'USD', inCents: true));

        // Null amount returns null.
        $this->assertNull($converter->convertAmount(null, 'EUR', 'USD', '1.0845', inCents: true));
        $this->assertNull($converter->buildCellMeta(null, 'EUR', 'USD', null));

        // Cell metadata for converted, same-currency, and unconvertible rows.
        $quote = new FxRateQuote('EUR', 'USD', '1.0845', 'ecb', CarbonImmutable::parse('2026-01-15T00:00:00Z'));
        $convertedMeta = $converter->buildCellMeta(-1000, 'EUR', 'USD', $quote, inCents: true);
        $this->assertSame([
            'converted' => -1085,
            'currency' => 'USD',
            'in_cents' => true,
            'native_amount' => -1000,
            'native_currency' => 'EUR',
            'rate' => '1.0845',
            'source' => 'ecb',
            'as_of' => '2026-01-15T00:00:00+00:00',
            'stale' => false,
            'unconvertible' => false,
        ], $convertedMeta);

        $identityMeta = $converter->buildCellMeta(500, 'usd', 'USD', null, inCents: true);
        $this->assertNotNull($identityMeta);
        $this->assertSame(500, $identityMeta['converted']);
        $this->assertSame('identity', $identityMeta['source']);
        $this->assertSame('1', $identityMeta['rate']);
        $this->assertFalse($identityMeta['unconvertible']);

        $missingMeta = $converter->buildCellMeta(500, 'XYZ', 'USD', null, inCents: true);
        $this->assertNotNull($missingMeta);
        $this->assertNull($missingMeta['converted']);
        $this->assertNull($missingMeta['rate']);
        $this->assertTrue($missingMeta['unconvertible']);
    }

    public function test_fx_config_validation_and_schema_shape(): void
    {
        $config = FxConfig::make()
            ->reportingCurrency('usd')
            ->allowedCurrencies(['eur', 'gbp', 'EUR'])
            ->allowNative(true)
            ->rateMode('transaction_date')
            ->fallbackBehavior('keep_native')
            ->allowUserToggle(true)
            ->fxColumn('currency')
            ->dateColumn('issued_at')
            ->allowInEmbeds(false)
            ->showNativeSubtitle(true);

        $this->assertSame('USD', $config->getReportingCurrency());
        $this->assertSame(['EUR', 'GBP'], $config->getAllowedCurrencies());
        $this->assertSame(['USD', 'EUR', 'GBP'], $config->getEffectiveAllowedCurrencies());
        $this->assertSame(['native', 'USD', 'EUR', 'GBP'], $config->getAllowedCurrencyValues());
        $this->assertTrue($config->allowsCurrency('native'));
        $this->assertTrue($config->allowsCurrency('usd'));
        $this->assertFalse($config->allowsCurrency('JPY'));
        $this->assertSame(FxRateMode::TransactionDate, $config->getRateMode());
        $this->assertSame(FxFallbackBehavior::KeepNative, $config->getFallbackBehavior());

        $this->assertSame([
            'enabled' => true,
            'default_currency' => 'USD',
            'active_currency' => 'USD',
            'allowed_currencies' => ['USD', 'EUR', 'GBP'],
            'allow_native' => true,
            'allow_user_toggle' => true,
            'rate_mode' => 'transaction_date',
            'fallback_behavior' => 'keep_native',
            'show_native_subtitle' => true,
        ], $config->toSchema(Request::create('/')));
    }

    public function test_sql_compiler_threshold_plan_row_limit_and_chunked_accumulation(): void
    {
        $config = FxConfig::make()
            ->reportingCurrency('USD')
            ->rateMode(FxRateMode::TransactionDate)
            ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible);

        $context = FxExecutionContext::fromConfig($config, 'USD');

        $plan100 = FxSqlCompiler::buildExecutionPlan($context, 100);
        $this->assertSame('sql_case', $plan100['strategy']);
        $this->assertFalse($plan100['pair_limit_exceeded']);

        $plan101 = FxSqlCompiler::buildExecutionPlan($context, 101);
        $this->assertSame('chunked_php', $plan101['strategy']);
        $this->assertFalse($plan101['pair_limit_exceeded']);
        $this->assertSame('sql_case_pair_threshold_exceeded', $plan101['reason']);

        $plan500 = FxSqlCompiler::buildExecutionPlan($context, 500);
        $this->assertSame('chunked_php', $plan500['strategy']);
        $this->assertFalse($plan500['pair_limit_exceeded']);

        $plan501 = FxSqlCompiler::buildExecutionPlan($context, 501);
        $this->assertSame('chunked_php', $plan501['strategy']);
        $this->assertTrue($plan501['pair_limit_exceeded']);
        $this->assertSame('max_distinct_rate_pairs_exceeded', $plan501['reason']);

        // 50,000 rows passes; 50,001 throws FxRateUnavailableException.
        FxSqlCompiler::assertRowLimit(50000, $context);
        try {
            FxSqlCompiler::assertRowLimit(50001, $context);
            $this->fail('Expected FxRateUnavailableException when exceeding 50,000 rows.');
        } catch (FxRateUnavailableException $e) {
            $this->assertSame('row_limit_exceeded', $e->reason);
            $this->assertSame(422, $e->getCode());
        }

        // Fail mode throws on > 500 pairs.
        $failContext = FxExecutionContext::fromConfig(
            FxConfig::make()->reportingCurrency('USD')->rateMode(FxRateMode::TransactionDate)->fallbackBehavior(FxFallbackBehavior::Fail),
            'USD',
        );

        try {
            FxSqlCompiler::buildExecutionPlan($failContext, 501);
            $this->fail('Expected FxRateUnavailableException in fail mode above 500 pairs.');
        } catch (FxRateUnavailableException $e) {
            $this->assertSame('pair_limit_exceeded', $e->reason);
            $this->assertSame(422, $e->getCode());
        }

        // Chunked PHP accumulation with mixed convertible, same-currency, null, and unconvertible rows.
        $provider = new StaticFxRateProvider([
            '2026-01-01' => ['EUR:USD' => '1.10'],
            '2026-01-02' => ['JPY:USD' => '0.0067'],
        ], source: 'static');

        $batchContext = FxExecutionContext::resolveBatch(
            $provider,
            FxConfig::make()->reportingCurrency('USD')->rateMode(FxRateMode::TransactionDate)->fallbackBehavior(FxFallbackBehavior::KeepNative),
            'USD',
            datedPairs: [
                ['currency' => 'EUR', 'date' => '2026-01-01'],
                ['currency' => 'JPY', 'date' => '2026-01-02'],
                ['currency' => 'XYZ', 'date' => '2026-01-02'],
            ],
        );

        $rows = [
            [
                ['amount' => 1000, 'currency' => 'EUR', 'date' => '2026-01-01'], // 1100 USD cents
                ['amount' => 1000, 'currency' => 'JPY', 'date' => '2026-01-02'], // 670 USD cents
            ],
            [
                ['amount' => 230, 'currency' => 'USD', 'date' => '2026-01-02'],  // 230 USD cents
                ['amount' => null, 'currency' => 'XYZ', 'date' => '2026-01-02'], // null ignored
                ['amount' => 500, 'currency' => 'XYZ', 'date' => '2026-01-02'],  // unconvertible native
            ],
        ];

        $acc = FxSqlCompiler::accumulateChunked(
            $rows,
            static fn (array $row): array => $row,
            $batchContext,
            inCents: true,
        );

        $this->assertSame(3, $acc['count']);
        $this->assertSame('2000', $acc['sum']);
        $this->assertSame('667', $acc['avg']);
        $this->assertSame('230', $acc['min']);
        $this->assertSame('1100', $acc['max']);
        $this->assertSame(1, $acc['unconvertible_count']);
        $this->assertSame(['USD' => '2000', 'XYZ' => '500'], $acc['native_sums']);
        $this->assertSame(5, $acc['processed_rows']);
    }

    public function test_sql_compiler_emits_portable_parameterized_case_expressions(): void
    {
        $quote = new FxRateQuote('JPY', 'USD', '0.0067', 'static', CarbonImmutable::parse('2026-01-01T00:00:00Z'));
        $context = FxExecutionContext::fromConfig(
            FxConfig::make()->reportingCurrency('USD')->rateMode(FxRateMode::Spot),
            'USD',
            quotes: [FxRateKey::make('JPY', 'USD') => $quote],
        );

        $sqliteQuery = $this->makeQueryBuilder('sqlite', new SQLiteGrammar($this->makeConnection('sqlite')));
        $convertedSqlite = FxSqlCompiler::compileConvertedExpression(
            $sqliteQuery,
            new CompiledSqlFormula('("amount" + ?)', [10]),
            'currency',
            $context,
            inCents: true,
        );

        $this->assertSame(
            '(("amount" + ?)) * (CASE WHEN UPPER(TRIM("currency")) = ? THEN 1 WHEN UPPER(TRIM("currency")) = ? THEN CAST(? AS REAL) ELSE NULL END)',
            $convertedSqlite->sql,
        );
        $this->assertSame([10, 'USD', 'JPY', '0.67'], $convertedSqlite->bindings);

        $mysqlQuery = $this->makeQueryBuilder('mysql', new MySqlGrammar($this->makeConnection('mysql')));
        $convertedMysql = FxSqlCompiler::compileConvertedExpression($mysqlQuery, '`amount`', 'currency', $context);
        $this->assertStringContainsString('CAST(? AS DECIMAL(28, 12))', $convertedMysql->sql);
        $this->assertSame(['USD', 'JPY', '0.67'], $convertedMysql->bindings);

        $pgsqlQuery = $this->makeQueryBuilder('pgsql', new PostgresGrammar($this->makeConnection('pgsql')));
        $convertedPgsql = FxSqlCompiler::compileConvertedExpression($pgsqlQuery, '"amount"', 'currency', $context);
        $this->assertStringContainsString('CAST(? AS NUMERIC)', $convertedPgsql->sql);
        $this->assertSame(['USD', 'JPY', '0.67'], $convertedPgsql->bindings);

        $unconvertible = FxSqlCompiler::compileUnconvertibleCountExpression($sqliteQuery, '"amount"', 'currency', $context);
        $this->assertSame(
            'COALESCE(SUM(CASE WHEN ("amount") IS NULL THEN 0 WHEN UPPER(TRIM("currency")) = ? THEN 0 WHEN UPPER(TRIM("currency")) = ? THEN 0 ELSE 1 END), 0)',
            $unconvertible->sql,
        );
        $this->assertSame(['USD', 'JPY'], $unconvertible->bindings);

        // Transaction-date mode above threshold refuses SQL CASE compilation explicitly.
        $quotes = [];
        for ($i = 0; $i < 101; $i++) {
            $day = CarbonImmutable::parse('2026-01-01', 'UTC')->addDays($i);
            $quotes[FxRateKey::make('EUR', 'USD', $day)] = new FxRateQuote('EUR', 'USD', '1.1', 'static', $day);
        }

        $largeDatedContext = FxExecutionContext::fromConfig(
            FxConfig::make()->reportingCurrency('USD')->rateMode(FxRateMode::TransactionDate),
            'USD',
            quotes: $quotes,
        );

        $this->expectException(LogicException::class);
        FxSqlCompiler::compileConvertedExpression($sqliteQuery, '"amount"', 'currency', $largeDatedContext, true, 'issued_at');
    }

    public function test_execution_context_fail_mode_meta_truncation_and_cache_fingerprint(): void
    {
        $provider = new StaticFxRateProvider(['EUR:USD' => '1.10']);
        $failConfig = FxConfig::make()->reportingCurrency('USD')->fallbackBehavior(FxFallbackBehavior::Fail);

        try {
            FxExecutionContext::resolveBatch($provider, $failConfig, 'USD', currencies: ['EUR', 'XYZ']);
            $this->fail('Expected FxRateUnavailableException for missing XYZ->USD rate.');
        } catch (FxRateUnavailableException $e) {
            $this->assertSame(['XYZ->USD'], $e->missingPairs);
            $this->assertSame('USD', $e->reportingCurrency);
        }

        $quotes = [];
        for ($i = 0; $i < 3; $i++) {
            $from = ['EUR', 'GBP', 'JPY'][$i];
            $quotes[FxRateKey::make($from, 'USD')] = new FxRateQuote($from, 'USD', '1.1', 'static', CarbonImmutable::parse('2026-01-01T00:00:00Z'));
        }

        $context = FxExecutionContext::fromConfig(FxConfig::make()->reportingCurrency('USD'), 'USD', quotes: $quotes);
        $meta = $context->toMetaArray(maxRatesUsed: 2);
        $this->assertTrue($meta['active']);
        $this->assertCount(2, $meta['rates_used']);
        $this->assertTrue($meta['rates_used_truncated'] ?? false);

        $other = FxExecutionContext::fromConfig(FxConfig::make()->reportingCurrency('USD'), 'USD', quotes: array_reverse($quotes, true));
        $this->assertSame($context->cacheFingerprint(), $other->cacheFingerprint());
    }

    private function makeConnection(string $driver): Connection
    {
        return new class($driver) extends Connection
        {
            public function __construct(private readonly string $driverName)
            {
                parent::__construct(static fn () => null);
            }

            public function getDriverName(): string
            {
                return $this->driverName;
            }
        };
    }

    private function makeQueryBuilder(string $driver, mixed $grammar): QueryBuilder
    {
        return new QueryBuilder($this->makeConnection($driver), $grammar, new Processor);
    }
}
