<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Formulas;

use PHPUnit\Framework\TestCase;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Formulas\FormulaEvaluator;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaReferenceContext;

final class FormulaEngineTest extends TestCase
{
    private FormulaParser $parser;

    private FormulaEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();

        FormulaParser::flushCache();
        $this->parser = new FormulaParser;
        $this->evaluator = new FormulaEvaluator;
    }

    public function test_evaluates_operator_precedence_and_grouping(): void
    {
        $ctx = FormulaReferenceContext::empty();

        $this->assertSame(7, $this->evaluator->evaluate($this->parser->parse('1 + 2 * 3'), [], $ctx));
        $this->assertSame(9, $this->evaluator->evaluate($this->parser->parse('(1 + 2) * 3'), [], $ctx));
        $this->assertSame(-5, $this->evaluator->evaluate($this->parser->parse('-5'), [], $ctx));
        $this->assertSame(-1, $this->evaluator->evaluate($this->parser->parse('-(3 - 2)'), [], $ctx));
        $this->assertTrue($this->evaluator->evaluate($this->parser->parse('NOT FALSE AND (10 > 2 OR 1 = 2)'), [], $ctx));
        $this->assertFalse($this->evaluator->evaluate($this->parser->parse('NOT (10 > 2)'), [], $ctx));
        $this->assertSame('fallback', $this->evaluator->evaluate($this->parser->parse("NULL ?? 'fallback'"), [], $ctx));
        $this->assertSame(0, $this->evaluator->evaluate($this->parser->parse('0 ?? 42'), [], $ctx));
    }

    public function test_evaluates_all_ten_allowlisted_functions(): void
    {
        $ctx = $this->contextFromColumns([
            MoneyColumn::make('revenue', 'Revenue'),
            MoneyColumn::make('cost', 'Cost'),
            NumberColumn::make('qty', 'Quantity'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('tier', 'Tier'),
            DateColumn::make('due_date', 'Due Date'),
            DateColumn::make('paid_date', 'Paid Date'),
        ]);

        $row = [
            'revenue' => 150,
            'cost' => 60,
            'qty' => 0,
            'status' => 'Paid',
            'tier' => null,
            'due_date' => '2026-01-01',
            'paid_date' => '2026-01-06',
        ];

        // Lazy IF: division by zero in unchosen branch still safe anyway, verify branch selection
        $this->assertSame(
            60.0,
            $this->evaluator->evaluate(
                $this->parser->parse('ROUND(IF(revenue > 0, ((revenue - cost) / revenue) * 100, 0), 1)'),
                $row,
                $ctx,
            ),
        );
        $this->assertSame('default', $this->evaluator->evaluate($this->parser->parse("COALESCE(tier, NULL, 'default')"), $row, $ctx));
        $this->assertSame(3.14, $this->evaluator->evaluate($this->parser->parse('ROUND(3.14159, 2)'), $row, $ctx));
        $this->assertSame(42, $this->evaluator->evaluate($this->parser->parse('ABS(-42)'), $row, $ctx));
        $this->assertSame(10, $this->evaluator->evaluate($this->parser->parse('MIN(NULL, 10, 25, 100)'), $row, $ctx));
        $this->assertSame(100, $this->evaluator->evaluate($this->parser->parse('MAX(NULL, 10, 25, 100)'), $row, $ctx));
        $this->assertNull($this->evaluator->evaluate($this->parser->parse('MIN(NULL, NULL)'), $row, $ctx));
        $this->assertSame(5, $this->evaluator->evaluate($this->parser->parse('DAYS_BETWEEN(due_date, paid_date)'), $row, $ctx));
        $this->assertSame(-5, $this->evaluator->evaluate($this->parser->parse('DAYS_BETWEEN(paid_date, due_date)'), $row, $ctx));
        $this->assertSame('Paid-', $this->evaluator->evaluate($this->parser->parse("CONCAT(status, '-', tier)"), $row, $ctx));
        $this->assertSame('paid', $this->evaluator->evaluate($this->parser->parse('LOWER(status)'), $row, $ctx));
        $this->assertSame('PAID', $this->evaluator->evaluate($this->parser->parse('UPPER(status)'), $row, $ctx));
    }

    public function test_divide_and_modulo_by_zero_return_null_instead_of_throwing(): void
    {
        $ctx = $this->contextFromColumns([
            NumberColumn::make('revenue', 'Revenue'),
            NumberColumn::make('quantity', 'Quantity'),
        ]);

        $row = ['revenue' => 500, 'quantity' => 0];

        $this->assertNull($this->evaluator->evaluate($this->parser->parse('10 / 0'), $row, $ctx));
        $this->assertNull($this->evaluator->evaluate($this->parser->parse('10 / 0.0'), $row, $ctx));
        $this->assertNull($this->evaluator->evaluate($this->parser->parse('10 % 0'), $row, $ctx));
        $this->assertNull($this->evaluator->evaluate($this->parser->parse('revenue / quantity'), $row, $ctx));
    }

    public function test_handles_null_propagation_malformed_dates_and_bracketed_columns(): void
    {
        $ctx = $this->contextFromColumns([
            NumberColumn::make('a', 'A'),
            DateColumn::make('start_at', 'Start'),
            DateColumn::make('end_at', 'End'),
        ]);

        $row = ['a' => null, 'start_at' => 'not-a-date', 'end_at' => '2026-01-10'];

        $this->assertNull($this->evaluator->evaluate($this->parser->parse('[a] + 5'), $row, $ctx));
        $this->assertFalse($this->evaluator->evaluate($this->parser->parse('a > 10'), $row, $ctx));
        $this->assertTrue($this->evaluator->evaluate($this->parser->parse('a = NULL'), $row, $ctx));
        $this->assertNull($this->evaluator->evaluate($this->parser->parse('DAYS_BETWEEN(start_at, end_at)'), $row, $ctx));
    }

    public function test_caches_column_extraction_per_row_and_skips_lazy_if_branch(): void
    {
        $revenueCalls = 0;
        $costCalls = 0;

        $ctx = $this->contextFromColumns([
            NumberColumn::make('revenue', 'Revenue')->value(static function () use (&$revenueCalls): int {
                $revenueCalls++;

                return 200;
            }),
            NumberColumn::make('cost', 'Cost')->value(static function () use (&$costCalls): int {
                $costCalls++;

                return 50;
            }),
        ]);

        $ast = $this->parser->parse('IF(revenue > 0, (revenue - cost) / revenue, cost)');
        $result = $this->evaluator->evaluate($ast, ['id' => 1], $ctx);

        $this->assertSame(0.75, $result);
        $this->assertSame(1, $revenueCalls);
        $this->assertSame(1, $costCalls);

        $branchCalls = 0;
        $ctxLazy = $this->contextFromColumns([
            NumberColumn::make('flag', 'Flag'),
            NumberColumn::make('heavy', 'Heavy')->value(static function () use (&$branchCalls): int {
                $branchCalls++;

                return 99;
            }),
        ]);

        $this->assertSame(1, $this->evaluator->evaluate($this->parser->parse('IF(flag = 1, 1, heavy)'), ['flag' => 1], $ctxLazy));
        $this->assertSame(0, $branchCalls);
    }

    public function test_reports_exact_utf8_offset_and_length_on_syntax_errors(): void
    {
        try {
            $this->parser->parse("'héllo' + BOGUS_FN(1)");
            $this->fail('Expected FormulaSyntaxException.');
        } catch (FormulaSyntaxException $e) {
            $this->assertSame('unknown_function', $e->diagnosticCode);
            $this->assertSame(10, $e->offset);
            $this->assertSame(8, $e->length);
        }

        try {
            $this->parser->parse('IF(1 = 1, 2)');
            $this->fail('Expected FormulaSyntaxException for wrong arity.');
        } catch (FormulaSyntaxException $e) {
            $this->assertSame('invalid_arity', $e->diagnosticCode);
            $this->assertSame(0, $e->offset);
        }
    }

    /**
     * @param  list<Column<mixed>>  $columns
     */
    private function contextFromColumns(array $columns): FormulaReferenceContext
    {
        $allowed = [];
        $meta = [];

        foreach ($columns as $column) {
            $key = $column->getKey();
            $allowed[$key] = $column;
            $meta[$key] = [
                'key' => $key,
                'label' => $column->getLabel(),
                'value_type' => 'unknown',
                'sql_compilable' => false,
            ];
        }

        return new FormulaReferenceContext($allowed, array_values($meta), $meta);
    }
}
