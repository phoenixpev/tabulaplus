<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertCondition;
use Tabula\Alerts\AlertMetric;
use Tabula\Alerts\TableAlert;
use Tabula\Columns\MoneyColumn;
use Tabula\Enums\AlertOperator;
use Tabula\Summaries\Average;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Sum;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

final class AlertConditionTest extends TestCase
{
    public function test_evaluates_scalar_operators_and_null_values_safely(): void
    {
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::Gt, 10))->isMet(11));
        $this->assertFalse((new AlertCondition('row_count', AlertOperator::Gt, 10))->isMet(10));
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::Gte, 10))->isMet(10));
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::Lt, 5))->isMet(4));
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::Lte, 5))->isMet(5));
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::Eq, 5))->isMet(5.0));
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::Neq, 5))->isMet(6));

        foreach (AlertOperator::scalars() as $op) {
            $res = (new AlertCondition('sum:amount_cents', $op, 0))->evaluate(null);
            $this->assertFalse($res['triggered']);
            $this->assertFalse($res['requires_baseline']);
        }
    }

    public function test_evaluates_delta_operators_baseline_and_zero_previous_safely(): void
    {
        $deltaGt = new AlertCondition('row_count', AlertOperator::DeltaGt, 20);
        $baseline = $deltaGt->evaluate(50, null);
        $this->assertFalse($baseline['triggered']);
        $this->assertTrue($baseline['requires_baseline']);

        $this->assertTrue($deltaGt->isMet(80, 50));
        $this->assertFalse($deltaGt->isMet(65, 50));

        $deltaLt = new AlertCondition('row_count', AlertOperator::DeltaLt, -10);
        $this->assertTrue($deltaLt->isMet(30, 50));
        $this->assertFalse($deltaLt->isMet(45, 50));

        $pctGt = new AlertCondition('row_count', AlertOperator::DeltaPctGt, 25);
        $this->assertTrue($pctGt->isMet(130, 100));
        $this->assertFalse($pctGt->isMet(120, 100));

        $pctLt = new AlertCondition('row_count', AlertOperator::DeltaPctLt, -25);
        $this->assertTrue($pctLt->isMet(70, 100));
        $this->assertFalse($pctLt->isMet(80, 100));

        // Zero-baseline edge cases: never throws DivisionByZeroError or produces INF/NAN.
        $this->assertFalse($pctGt->isMet(0, 0));
        $this->assertFalse($pctGt->isMet(50, 0));
        $this->assertFalse($pctLt->isMet(50, 0));
        $this->assertTrue((new AlertCondition('row_count', AlertOperator::DeltaPctGt, -1))->isMet(0, 0));
    }

    public function test_validates_condition_constraints_and_rejects_disallowed_options(): void
    {
        try {
            AlertCondition::validateInput(
                ['metric' => 'row_count', 'operator' => 'delta_gt', 'threshold' => 10],
                ['row_count'],
                AlertOperator::scalars(),
                allowRecoveryNotification: true,
                minCooldownMinutes: 15,
                defaultCooldownMinutes: 60,
            );
            $this->fail('Expected delta operator rejection');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('condition.operator', $e->errors());
        }

        try {
            AlertCondition::validateInput(
                ['metric' => 'row_count', 'operator' => 'gt', 'threshold' => 10, 'notify_on_recovery' => true],
                ['row_count'],
                AlertOperator::all(),
                allowRecoveryNotification: false,
                minCooldownMinutes: 15,
                defaultCooldownMinutes: 60,
            );
            $this->fail('Expected recovery notification rejection');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('condition.notify_on_recovery', $e->errors());
        }

        try {
            AlertCondition::validateInput(
                ['metric' => 'row_count', 'operator' => 'gt', 'threshold' => 10, 'cooldown_minutes' => 5],
                ['row_count'],
                AlertOperator::all(),
                allowRecoveryNotification: true,
                minCooldownMinutes: 15,
                defaultCooldownMinutes: 60,
            );
            $this->fail('Expected cooldown floor rejection');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('condition.cooldown_minutes', $e->errors());
        }

        $withNullBooleans = AlertCondition::validateInput(
            [
                'metric' => 'row_count',
                'operator' => 'gt',
                'threshold' => 10,
                'only_on_state_change' => null,
                'notify_on_recovery' => null,
            ],
            ['row_count'],
            AlertOperator::all(),
            allowRecoveryNotification: true,
            minCooldownMinutes: 15,
            defaultCooldownMinutes: 60,
        );
        $this->assertTrue($withNullBooleans->onlyOnStateChange);
        $this->assertFalse($withNullBooleans->notifyOnRecovery);

        try {
            AlertCondition::validateInput(
                ['metric' => 'row_count', 'operator' => 'gt', 'threshold' => 10, 'only_on_state_change' => ['bad']],
                ['row_count'],
                AlertOperator::all(),
                allowRecoveryNotification: true,
                minCooldownMinutes: 15,
                defaultCooldownMinutes: 60,
            );
            $this->fail('Expected non-scalar boolean rejection');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('condition.only_on_state_change', $e->errors());
        }
    }

    public function test_alert_metric_from_columns_expands_built_in_summarizers_and_rejects_custom_summary(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    MoneyColumn::make('amount_cents', 'Amount')
                        ->currency('USD')
                        ->inCents(true)
                        ->summarize([Sum::make('Total'), Average::make('Average')]),
                ];
            }
        };

        $deferred = AlertMetric::fromColumns(['amount_cents']);
        $expanded = $deferred[0]->expandForTable($table, $table->resolveConfig(), Request::create('/'));

        $this->assertCount(2, $expanded);
        $this->assertSame('sum:amount_cents', $expanded[0]->key);
        $this->assertSame('sum', $expanded[0]->aggregate);
        $this->assertSame('$123.45', $expanded[0]->formatValue(12345));
        $this->assertSame('avg:amount_cents', $expanded[1]->key);

        $customTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    MoneyColumn::make('amount_cents', 'Amount')
                        ->summarize([CustomSummary::make('weighted', 'Weighted', static fn (): int => 1)]),
                ];
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $deferred[0]->expandForTable($customTable, $customTable->resolveConfig(), Request::create('/'));
    }

    public function test_code_defined_table_alert_rejects_delta_operators(): void
    {
        $tableClass = (new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [];
            }
        })::class;

        $this->expectException(InvalidArgumentException::class);
        TableAlert::make('invalid_delta_code_alert', $tableClass)
            ->whenMet(AlertOperator::DeltaGt, 5);
    }
}
