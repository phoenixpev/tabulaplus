<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Formatting;

use Carbon\CarbonImmutable;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Formatting\ConditionalFormattingEvaluator;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\Tests\TestCase;

final class ConditionalFormattingEvaluatorTest extends TestCase
{
    /**
     * @return array<string, array<string, mixed>>
     */
    private function sampleFields(): array
    {
        return [
            'amount_cents' => [
                'key' => 'amount_cents',
                'label' => 'Amount',
                'type' => 'number',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['number'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['number'],
                'multiplier' => 100,
            ],
            'budget_dollars' => [
                'key' => 'budget_dollars',
                'label' => 'Budget',
                'type' => 'number',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['number'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['number'],
            ],
            'due_at' => [
                'key' => 'due_at',
                'label' => 'Due At',
                'type' => 'date',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['date'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['date'],
            ],
            'promised_at' => [
                'key' => 'promised_at',
                'label' => 'Promised At',
                'type' => 'date',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['date'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['date'],
            ],
            'status' => [
                'key' => 'status',
                'label' => 'Status',
                'type' => 'enum',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['enum'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['enum'],
            ],
            'order_number' => [
                'key' => 'order_number',
                'label' => 'Order #',
                'type' => 'text',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['text'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['text'],
            ],
            'is_priority' => [
                'key' => 'is_priority',
                'label' => 'Priority',
                'type' => 'boolean',
                'operators' => ConditionalFormattingFieldResolver::LITERAL_OPERATORS_BY_TYPE['boolean'],
                'column_compare_operators' => ConditionalFormattingFieldResolver::COLUMN_COMPARE_OPERATORS_BY_TYPE['boolean'],
            ],
        ];
    }

    public function test_evaluates_numeric_multiplier_null_safety_and_column_comparisons(): void
    {
        $fields = $this->sampleFields();
        $now = CarbonImmutable::parse('2026-12-08T15:00:00Z');

        $rules = [
            ConditionalFormattingRule::cell('exact_245', 'Exact 245', 'amount_cents')
                ->when('amount_cents', '=', 245)
                ->tone('success')
                ->toArray(),
            ConditionalFormattingRule::row('over_budget', 'Over Budget')
                ->whenColumn('amount_cents', '>', 'budget_dollars')
                ->tone('danger')
                ->toArray(),
        ];

        $res = ConditionalFormattingEvaluator::evaluateRow(
            cells: ['amount_cents' => 24500, 'budget_dollars' => 200],
            rules: $rules,
            fieldsByKey: $fields,
            precedence: FormattingPrecedence::UserWins,
            mergeStrategy: FormattingMergeStrategy::FirstMatch,
            now: $now,
            timezone: 'UTC',
        );

        $this->assertSame('success', $res['cells']['amount_cents']['tone']);
        $this->assertSame('danger', $res['row']['tone']);

        // Null / empty / boolean / NaN never match number comparison operators (even not_equals).
        foreach ([null, '', true, false, NAN, INF] as $badNumeric) {
            foreach (['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'between'] as $op) {
                $val = $op === 'between' ? [0, 1000] : 100;
                $matched = ConditionalFormattingEvaluator::matchesCondition(
                    ['combinator' => 'and', 'rules' => [['field' => 'amount_cents', 'operator' => $op, 'value' => $val]]],
                    ['amount_cents' => $badNumeric],
                    $fields,
                    $now,
                    'UTC',
                );
                $this->assertFalse($matched, "Expected false for number op [{$op}] on non-numeric value");
            }
        }
    }

    public function test_evaluates_text_enum_boolean_and_null_semantics_without_regex(): void
    {
        $fields = $this->sampleFields();
        $now = CarbonImmutable::parse('2026-12-08T15:00:00Z');

        // Substring check is linear UTF-8 case-insensitive (regex metacharacters treated literally).
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'order_number', 'operator' => 'contains', 'value' => '[VIP]+']]],
            ['order_number' => 'ORD-[vip]+-01'],
            $fields,
            $now,
            'UTC',
        ));
        $this->assertFalse(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'order_number', 'operator' => 'contains', 'value' => '[a-z]+']]],
            ['order_number' => 'abc'],
            $fields,
            $now,
            'UTC',
        ));

        // Null text semantics: equals/in/contains/starts_with/ends_with => false; not_equals/not_in/not_contains => true
        foreach (['equals', 'in', 'contains', 'starts_with', 'ends_with'] as $op) {
            $val = $op === 'in' ? ['foo'] : 'foo';
            $this->assertFalse(ConditionalFormattingEvaluator::matchesCondition(
                ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => $op, 'value' => $val]]],
                ['status' => null],
                $fields,
                $now,
                'UTC',
            ));
        }

        foreach (['not_equals', 'not_in', 'not_contains'] as $op) {
            $val = $op === 'not_in' ? ['foo'] : 'foo';
            $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
                ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => $op, 'value' => $val]]],
                ['status' => null],
                $fields,
                $now,
                'UTC',
            ));
        }

        // Column-compare not_equals is true iff one side is null and the other is non-null.
        $this->assertFalse(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'order_number', 'operator' => 'not_equals', 'value_type' => 'column', 'compare_column' => 'status']]],
            ['order_number' => null, 'status' => null],
            $fields,
            $now,
            'UTC',
        ));
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'order_number', 'operator' => 'not_equals', 'value_type' => 'column', 'compare_column' => 'status']]],
            ['order_number' => null, 'status' => 'pending'],
            $fields,
            $now,
            'UTC',
        ));

        // Boolean is_true/is_false return false on null or empty string.
        $this->assertFalse(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'is_priority', 'operator' => 'is_false']]],
            ['is_priority' => null],
            $fields,
            $now,
            'UTC',
        ));
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'is_priority', 'operator' => 'is_true']]],
            ['is_priority' => true],
            $fields,
            $now,
            'UTC',
        ));
    }

    public function test_evaluates_timezone_aware_date_operators_and_relative_windows(): void
    {
        $fields = $this->sampleFields();
        // 2026-12-09T03:00:00Z is 2026-12-08 22:00:00 in America/New_York!
        $nowUtc = CarbonImmutable::parse('2026-12-09T03:00:00Z');
        $tz = 'America/New_York';

        // Date-only '2026-12-08' matches is_today in America/New_York, while '2026-12-09' does not.
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'is_today']]],
            ['due_at' => '2026-12-08'],
            $fields,
            $nowUtc,
            $tz,
        ));
        $this->assertFalse(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'is_today']]],
            ['due_at' => '2026-12-09'],
            $fields,
            $nowUtc,
            $tz,
        ));

        // within_days(+3) and within_days(-3)
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'within_days', 'value' => 3]]],
            ['due_at' => '2026-12-10T03:00:00Z'],
            $fields,
            $nowUtc,
            $tz,
        ));
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'within_days', 'value' => -3]]],
            ['due_at' => '2026-12-07T03:00:00Z'],
            $fields,
            $nowUtc,
            $tz,
        ));

        // in_last_days(0) => today only; in_last_days(3) => [today-2, today]
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'in_last_days', 'value' => 0]]],
            ['due_at' => '2026-12-08'],
            $fields,
            $nowUtc,
            $tz,
        ));
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'in_last_days', 'value' => 3]]],
            ['due_at' => '2026-12-06'],
            $fields,
            $nowUtc,
            $tz,
        ));
        $this->assertFalse(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'in_last_days', 'value' => 3]]],
            ['due_at' => '2026-12-05'],
            $fields,
            $nowUtc,
            $tz,
        ));

        // in_next_days(2) => [today, today+2]
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'in_next_days', 'value' => 2]]],
            ['due_at' => '2026-12-10'],
            $fields,
            $nowUtc,
            $tz,
        ));

        // Date column-to-column gt
        $this->assertTrue(ConditionalFormattingEvaluator::matchesCondition(
            ['combinator' => 'and', 'rules' => [['field' => 'due_at', 'operator' => 'gt', 'value_type' => 'column', 'compare_column' => 'promised_at']]],
            ['due_at' => '2026-12-10T10:00:00Z', 'promised_at' => '2026-12-09T10:00:00Z'],
            $fields,
            $nowUtc,
            $tz,
        ));
    }

    public function test_precedence_and_merge_strategies_match_contract(): void
    {
        $fields = $this->sampleFields();
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');

        $rules = [
            ConditionalFormattingRule::row('r_disabled', 'Disabled')
                ->enabled(false)
                ->when('status', '=', 'pending')
                ->tone('info')
                ->priority(0)
                ->toArray(),
            ConditionalFormattingRule::row('r_color', 'Color Rule')
                ->when('status', '=', 'pending')
                ->palette('rose')
                ->emphasis('tinted')
                ->tooltip('User tooltip')
                ->priority(1)
                ->toArray(),
            ConditionalFormattingRule::row('r_weight', 'Weight Rule')
                ->when('amount_cents', '>=', 100)
                ->fontWeight('bold')
                ->textDecoration('underline')
                ->indicator('icon', icon: 'alertCircle')
                ->priority(2)
                ->toArray(),
        ];

        $cells = ['status' => 'pending', 'amount_cents' => 25000];

        // 1. first_match + php_wins with PHP baseline tone => returns null (PHP untouched)
        $firstPhpWins = ConditionalFormattingEvaluator::evaluateRow(
            $cells,
            $rules,
            $fields,
            FormattingPrecedence::PhpWins,
            FormattingMergeStrategy::FirstMatch,
            $now,
            'UTC',
            phpRowTone: 'warning',
        );
        $this->assertNull($firstPhpWins['row']);

        // 2. merge + php_wins with PHP baseline tone => locks PHP tone, keeps user fontWeight/decoration/indicator/matchedRuleIds
        $mergePhpWins = ConditionalFormattingEvaluator::evaluateRow(
            $cells,
            $rules,
            $fields,
            FormattingPrecedence::PhpWins,
            FormattingMergeStrategy::Merge,
            $now,
            'UTC',
            phpRowTone: 'warning',
        );
        $this->assertSame('warning', $mergePhpWins['row']['tone']);
        $this->assertNull($mergePhpWins['row']['palette']);
        $this->assertSame('subtle', $mergePhpWins['row']['emphasis']);
        $this->assertSame('bold', $mergePhpWins['row']['font_weight']);
        $this->assertSame('underline', $mergePhpWins['row']['text_decoration']);
        $this->assertSame('icon', $mergePhpWins['row']['indicator']['type']);
        $this->assertSame(['r_color', 'r_weight'], $mergePhpWins['row']['matched_rule_ids']);

        // 3. merge + user_wins => user palette wins over PHP baseline tone
        $mergeUserWins = ConditionalFormattingEvaluator::evaluateRow(
            $cells,
            $rules,
            $fields,
            FormattingPrecedence::UserWins,
            FormattingMergeStrategy::Merge,
            $now,
            'UTC',
            phpRowTone: 'warning',
        );
        $this->assertNull($mergeUserWins['row']['tone']);
        $this->assertSame('rose', $mergeUserWins['row']['palette']);
        $this->assertSame('tinted', $mergeUserWins['row']['emphasis']);
        $this->assertSame('bold', $mergeUserWins['row']['font_weight']);

        // 4. first_match + user_wins with weight-only rule preserves PHP cell tone fallback
        $weightOnlyRule = [
            ConditionalFormattingRule::cell('c_weight', 'Bold Amount', 'amount_cents')
                ->when('amount_cents', '>=', 100)
                ->fontWeight('bold')
                ->toArray(),
        ];
        $cellFallback = ConditionalFormattingEvaluator::evaluateRow(
            $cells,
            $weightOnlyRule,
            $fields,
            FormattingPrecedence::UserWins,
            FormattingMergeStrategy::FirstMatch,
            $now,
            'UTC',
            phpCellMeta: ['amount_cents' => ['tone' => 'info', 'tooltip' => 'PHP cell tip']],
        );
        $this->assertSame('info', $cellFallback['cells']['amount_cents']['tone']);
        $this->assertSame('bold', $cellFallback['cells']['amount_cents']['font_weight']);
        $this->assertSame('PHP cell tip', $cellFallback['cells']['amount_cents']['tooltip']);

        // 5. first_match + php_wins when phpTone is null prefers phpTooltip over user tooltip
        $tipRule = [
            ConditionalFormattingRule::cell('c_tip', 'Tip Amount', 'amount_cents')
                ->when('amount_cents', '>=', 100)
                ->tone('success')
                ->tooltip('User tip')
                ->toArray(),
        ];
        $phpTipWins = ConditionalFormattingEvaluator::evaluateRow(
            $cells,
            $tipRule,
            $fields,
            FormattingPrecedence::PhpWins,
            FormattingMergeStrategy::FirstMatch,
            $now,
            'UTC',
            phpCellMeta: ['amount_cents' => ['tooltip' => 'PHP server tip']],
        );
        $this->assertSame('success', $phpTipWins['cells']['amount_cents']['tone']);
        $this->assertSame('PHP server tip', $phpTipWins['cells']['amount_cents']['tooltip']);
    }
}
