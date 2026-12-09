<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Formatting;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\LinkCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\StackCell;
use Tabula\Components\Cells\StatusDotCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Formatting\ConditionalFormattingConfig;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\Formatting\ConditionalFormattingSanitizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

enum SampleFormattingStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting Payment',
            self::Paid => 'Paid in Full',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Paid => 'success',
        };
    }
}

final class ConditionalFormattingSanitizerTest extends TestCase
{
    public function test_table_config_defaults_and_clamped_formatting_ceilings(): void
    {
        $defaultConfig = TableConfig::make();
        $this->assertFalse($defaultConfig->allowsConditionalFormatting());
        $this->assertFalse($defaultConfig->canManageConditionalFormatting(Request::create('/')));
        $this->assertSame(20, $defaultConfig->getFormattingMaxRules());
        $this->assertSame(2, $defaultConfig->getFormattingMaxConditionDepth());
        $this->assertSame(10, $defaultConfig->getFormattingMaxPredicatesPerRule());
        $this->assertSame(50, $defaultConfig->getFormattingMaxInValues());
        $this->assertSame(FormattingPrecedence::PhpWins, $defaultConfig->getFormattingPrecedence());
        $this->assertSame(FormattingMergeStrategy::FirstMatch, $defaultConfig->getFormattingMergeStrategy());

        $clampedConfig = TableConfig::make()->allowConditionalFormatting(
            enabled: true,
            maxRules: 999,
            maxConditionDepth: 99,
            maxPredicatesPerRule: 500,
            precedence: FormattingPrecedence::UserWins,
            mergeStrategy: FormattingMergeStrategy::Merge,
            allowRowScope: false,
            allowCellScope: true,
            allowColumnComparison: false,
            allowCuratedPalette: false,
            allowExportStyling: true,
            authorize: static fn (Request $req): bool => $req->query('can') === '1',
            maxInValues: 999,
        );

        $this->assertTrue($clampedConfig->allowsConditionalFormatting());
        $this->assertSame(ConditionalFormattingConfig::MAX_RULES_CEILING, $clampedConfig->getFormattingMaxRules());
        $this->assertSame(ConditionalFormattingConfig::MAX_DEPTH_CEILING, $clampedConfig->getFormattingMaxConditionDepth());
        $this->assertSame(ConditionalFormattingConfig::MAX_PREDICATES_CEILING, $clampedConfig->getFormattingMaxPredicatesPerRule());
        $this->assertSame(ConditionalFormattingConfig::MAX_IN_VALUES_CEILING, $clampedConfig->getFormattingMaxInValues());
        $this->assertFalse($clampedConfig->canManageConditionalFormatting(Request::create('/')));
        $this->assertTrue($clampedConfig->canManageConditionalFormatting(Request::create('/?can=1')));
        $this->assertFalse($clampedConfig->allowsFormattingRowScope());
        $this->assertTrue($clampedConfig->allowsFormattingCellScope());
        $this->assertFalse($clampedConfig->allowsFormattingColumnComparison());
        $this->assertFalse($clampedConfig->allowsFormattingCuratedPalette());
        $this->assertTrue($clampedConfig->allowsFormattingExportStyling());
    }

    public function test_column_throws_on_masked_text_cell_opt_in_and_excludes_non_comparable_cells_by_default(): void
    {
        $this->assertFalse(Column::make('actions')->component(ActionButtonCell::make())->isConditionallyFormattable());
        $this->assertFalse(Column::make('avatar')->component(AvatarCell::make())->isConditionallyFormattable());
        $this->assertFalse(Column::make('tags')->component(TagListCell::make())->isConditionallyFormattable());
        $this->assertFalse(Column::make('multi_select')->component(SelectCell::make()->multiple())->isConditionallyFormattable());
        $this->assertFalse(Column::make('ssn')->component(MaskedTextCell::make())->isConditionallyFormattable());
        $this->assertFalse(TextColumn::make('notes')->allowConditionalFormatting(false)->isConditionallyFormattable());
        $this->assertTrue(TextColumn::make('order_number')->isConditionallyFormattable());

        try {
            Column::make('ssn')->component(MaskedTextCell::make())->allowConditionalFormatting(true);
            $this->fail('Expected InvalidArgumentException when opting MaskedTextCell into conditional formatting.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('MaskedTextCell', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        Column::make('ssn')->allowConditionalFormatting(true)->component(MaskedTextCell::make());
    }

    public function test_field_resolver_classifies_all_column_and_cell_types_and_blocks_masked_aliases(): void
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
                    NumberColumn::make('qty'),
                    MoneyColumn::make('amount_cents')->currency('USD'),
                    MoneyColumn::make('amount_jpy')->currency('JPY'),
                    MoneyColumn::make('amount_bhd')->currency('BHD'),
                    MoneyColumn::make('amount_major')->currency('USD')->inCents(false),
                    Column::make('progress')->component(ProgressCell::make()),
                    Column::make('edit_num')->component(EditableNumberCell::make()),
                    Column::make('edit_money')->component(EditableMoneyCell::make()->currency('USD')),
                    CountColumn::make('items_count')->relation('items'),
                    SumColumn::make('payments_sum')->relation('payments', 'amount_cents'),
                    DateColumn::make('ordered_at'),
                    Column::make('edit_date')->component(EditableDateCell::make()),
                    BooleanColumn::make('is_priority'),
                    Column::make('toggle_flag')->component(ToggleCell::make()),
                    Column::make('check_flag')->component(CheckboxCell::make()),
                    ExistsColumn::make('has_items')->relation('items'),
                    BadgeColumn::make('status')->colors(['pending' => 'warning', 'paid' => 'success'])->labels(['pending' => 'Pending']),
                    EnumColumn::make('enum_status')->enum(SampleFormattingStatus::class),
                    Column::make('dot_status')->component(StatusDotCell::make()->colors(['ok' => 'success'])),
                    Column::make('select_status')->component(SelectCell::make()->options(['open' => 'Open', 'closed' => 'Closed'])),
                    TextColumn::make('order_number'),
                    Column::make('link_col')->component(LinkCell::make()),
                    Column::make('code_col')->component(CodeCell::make()),
                    Column::make('edit_text')->component(EditableTextCell::make()),
                    Column::make('trunc_text')->component(TruncatedTextCell::make()),
                    Column::make('stack_text')->component(StackCell::make()),
                    // Excluded columns:
                    Column::make('masked_ssn')->attribute('tax_id')->component(MaskedTextCell::make()),
                    TextColumn::make('tax_id_alias')->attribute('tax_id'),
                    Column::make('masked_json')->jsonPath('meta.ssn')->component(MaskedTextCell::make()),
                    TextColumn::make('meta_ssn_alias')->attribute('meta.ssn'),
                    TextColumn::make('hidden_col')->visible(false),
                    TextColumn::make('disabled_col')->allowConditionalFormatting(false),
                    Column::make('avatar')->component(AvatarCell::make()),
                    Column::make('btn')->component(ActionButtonCell::make()),
                    Column::make('tags')->component(TagListCell::make()),
                ];
            }
        };

        $config = TableConfig::make()->allowConditionalFormatting();
        $request = Request::create('/');
        $builder = TableBuilder::resolve($table, $config, $request);
        $visible = array_values(array_filter($builder->columns(), static fn (Column $c): bool => $c->isVisible($request)));

        $fields = ConditionalFormattingFieldResolver::indexByKey($visible, $builder, $request, allowColumnComparison: true);

        foreach (['qty', 'amount_cents', 'amount_jpy', 'amount_bhd', 'amount_major', 'progress', 'edit_num', 'edit_money', 'items_count', 'payments_sum'] as $numKey) {
            $this->assertSame('number', $fields[$numKey]['type'], "Expected number for {$numKey}");
        }

        $this->assertSame(100, $fields['amount_cents']['multiplier']);
        $this->assertSame(100, $fields['edit_money']['multiplier']);
        $this->assertSame(1000, $fields['amount_bhd']['multiplier']);
        $this->assertArrayNotHasKey('multiplier', $fields['amount_jpy']);
        $this->assertArrayNotHasKey('multiplier', $fields['amount_major']);

        $this->assertSame('date', $fields['ordered_at']['type']);
        $this->assertSame('date', $fields['edit_date']['type']);

        foreach (['is_priority', 'toggle_flag', 'check_flag', 'has_items'] as $boolKey) {
            $this->assertSame('boolean', $fields[$boolKey]['type']);
        }

        foreach (['status', 'enum_status', 'dot_status', 'select_status'] as $enumKey) {
            $this->assertSame('enum', $fields[$enumKey]['type']);
        }

        $this->assertSame([
            ['value' => 'pending', 'label' => 'Pending', 'tone' => 'warning'],
            ['value' => 'paid', 'label' => 'Paid', 'tone' => 'success'],
        ], $fields['status']['options']);

        $this->assertSame([
            ['value' => 'pending', 'label' => 'Awaiting Payment', 'tone' => 'warning'],
            ['value' => 'paid', 'label' => 'Paid in Full', 'tone' => 'success'],
        ], $fields['enum_status']['options']);

        foreach (['order_number', 'link_col', 'code_col', 'edit_text', 'trunc_text', 'stack_text'] as $textKey) {
            $this->assertSame('text', $fields[$textKey]['type']);
        }

        foreach (['masked_ssn', 'tax_id_alias', 'masked_json', 'meta_ssn_alias', 'hidden_col', 'disabled_col', 'avatar', 'btn', 'tags'] as $blockedKey) {
            $this->assertArrayNotHasKey($blockedKey, $fields, "Blocked column {$blockedKey} leaked into field resolver");
        }

        // Disabling column comparison empties column_compare_operators.
        $noCompare = ConditionalFormattingFieldResolver::indexByKey($visible, $builder, $request, allowColumnComparison: false);
        $this->assertSame([], $noCompare['amount_cents']['column_compare_operators']);
    }

    public function test_validate_or_fail_accepts_fluent_rules_and_enforces_all_guardrails_and_security_rejections(): void
    {
        $table = $this->makeSampleTable();
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $builder = TableBuilder::resolve($table, $config, $request);
        $visible = $builder->columns();

        $rule1 = ConditionalFormattingRule::cell('high_val', "High\nValue\x07", 'amount_cents')
            ->when('amount_cents', '>=', 100)
            ->andWhen('status', 'in', ['pending', 'paid'])
            ->palette('amber')
            ->emphasis('tinted')
            ->fontWeight('semibold')
            ->indicator('icon', icon: 'alertCircle', label: "Check\tMe")
            ->tooltip("Requires\x00 review")
            ->priority(5);

        $rule2 = ConditionalFormattingRule::row('over_budget', 'Over Budget')
            ->whenColumn('amount_cents', '>', 'budget_cents')
            ->orWhen('is_priority', 'is_true')
            ->tone('danger')
            ->emphasis('border_start')
            ->priority(1);

        $validated = ConditionalFormattingSanitizer::validateOrFail(
            [$rule1->toArray(), $rule2->toArray()],
            $config,
            $visible,
            $builder,
            'formatting_rules',
            $request,
        );

        $this->assertCount(2, $validated);
        // Sorted by priority ASC and re-indexed 0..1: rule2 (priority 1) comes first!
        $this->assertSame('over_budget', $validated[0]['id']);
        $this->assertSame(0, $validated[0]['priority']);
        $this->assertSame('high_val', $validated[1]['id']);
        $this->assertSame(1, $validated[1]['priority']);
        $this->assertSame('HighValue', $validated[1]['name']);
        $this->assertSame('CheckMe', $validated[1]['style']['indicator']['label']);
        $this->assertSame('Requires review', $validated[1]['style']['tooltip']);

        // Reject CSS injection / unknown tone / unknown style key / tone+palette conflict / missing visual effect
        $validBase = $rule1->toArray();

        $invalidPayloads = [
            'unknown tone' => [array_replace_recursive($validBase, ['style' => ['palette' => null, 'tone' => 'danger; background:url(javascript:alert(1))']])],
            'tailwind class as tone' => [array_replace_recursive($validBase, ['style' => ['palette' => null, 'tone' => 'bg-red-500']])],
            'hex color as palette' => [array_replace_recursive($validBase, ['style' => ['palette' => '#ff0000']])],
            'tone + palette conflict' => [array_replace_recursive($validBase, ['style' => ['tone' => 'danger', 'palette' => 'rose']])],
            'disallowed css key' => [array_replace_recursive($validBase, ['style' => ['css' => 'color:red']])],
            'missing visual effect' => [array_replace_recursive($validBase, ['style' => ['tone' => null, 'palette' => null, 'emphasis' => 'subtle', 'font_weight' => null, 'text_decoration' => 'none', 'indicator' => null]])],
            'masked target_column' => [array_merge($validBase, ['target_column' => 'ssn'])],
            'masked field' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'ssn', 'operator' => 'starts_with', 'value' => '4111']]]])],
            'masked alias field' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'tax_id_alias', 'operator' => 'contains', 'value' => '41']]]])],
            'masked compare_column' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'order_number', 'operator' => 'equals', 'value_type' => 'column', 'compare_column' => 'ssn']]]])],
            'prototype pollution' => [array_merge($validBase, ['__proto__' => ['polluted' => true]])],
            'empty condition' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => []]])],
            'depth > 2' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['combinator' => 'or', 'rules' => [['combinator' => 'and', 'rules' => [['combinator' => 'or', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'pending']]]]]]]]]])],
            'too many rules' => [$validBase, $validBase, $validBase, $validBase],
            'non-list in values' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'in', 'value' => ['k' => 'pending']]]]])],
            'non-integer within_days' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'ordered_at', 'operator' => 'within_days', 'value' => '3.5']]]])],
            'negative in_last_days' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'ordered_at', 'operator' => 'in_last_days', 'value' => -5]]]])],
            'too many in values' => [array_merge($validBase, ['condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'in', 'value' => ['a', 'b', 'c', 'd']]]]])],
            'overlong tooltip' => [array_replace_recursive($validBase, ['style' => ['tooltip' => str_repeat('x', 161)]])],
        ];

        foreach ($invalidPayloads as $label => $badRules) {
            try {
                ConditionalFormattingSanitizer::validateOrFail($badRules, $config, $visible, $builder, 'formatting_rules', $request);
                $this->fail("Expected ValidationException for [{$label}].");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors(), "Missing validation errors for [{$label}]");
            }
        }

        // Depth === 2 (root=0 -> child=1 -> grandchild=2) IS allowed!
        $depth2 = array_merge($validBase, [
            'condition' => [
                'combinator' => 'and',
                'rules' => [[
                    'combinator' => 'or',
                    'rules' => [[
                        'combinator' => 'and',
                        'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'pending']],
                    ]],
                ]],
            ],
        ]);
        $acceptedDepth2 = ConditionalFormattingSanitizer::validateOrFail([$depth2], $config, $visible, $builder, 'formatting_rules', $request);
        $this->assertCount(1, $acceptedDepth2);
    }

    public function test_sanitize_for_read_silently_prunes_stale_masked_and_over_cap_rules(): void
    {
        $table = $this->makeSampleTable();
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $builder = TableBuilder::resolve($table, $config, $request);
        $visible = $builder->columns();

        $good = ConditionalFormattingRule::row('r_ok', str_repeat('a', 95))
            ->when('amount_cents', '>', 50)
            ->tone('success')
            ->tooltip(str_repeat('t', 180))
            ->toArray();

        $staleCol = ConditionalFormattingRule::cell('r_stale', 'Deleted', 'deleted_column')
            ->when('deleted_column', 'equals', 'x')
            ->tone('info')
            ->toArray();

        $maskedRule = ConditionalFormattingRule::row('r_masked', 'Oracle')
            ->when('ssn', 'starts_with', '411')
            ->tone('danger')
            ->toArray();

        $sanitized = ConditionalFormattingSanitizer::sanitizeForRead(
            [$staleCol, $maskedRule, $good, ['__proto__' => 'bad']],
            $config,
            $visible,
            $builder,
            $request,
        );

        $this->assertCount(1, $sanitized);
        $this->assertSame('r_ok', $sanitized[0]['id']);
        $this->assertSame(80, mb_strlen($sanitized[0]['name'], 'UTF-8'));
        $this->assertSame(160, mb_strlen($sanitized[0]['style']['tooltip'], 'UTF-8'));

        // Disabled config always returns []
        $this->assertSame([], ConditionalFormattingSanitizer::sanitizeForRead([$good], TableConfig::make(), $visible, $builder, $request));
    }

    private function makeSampleTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    BadgeColumn::make('status')->colors(['pending' => 'warning', 'paid' => 'success']),
                    MoneyColumn::make('amount_cents')->currency('USD'),
                    MoneyColumn::make('budget_cents')->currency('USD'),
                    BooleanColumn::make('is_priority'),
                    DateColumn::make('ordered_at'),
                    Column::make('ssn')->attribute('tax_id')->component(MaskedTextCell::make()),
                    TextColumn::make('tax_id_alias')->attribute('tax_id'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->allowConditionalFormatting(
                    enabled: true,
                    maxRules: 3,
                    maxConditionDepth: 2,
                    maxPredicatesPerRule: 5,
                    maxInValues: 3,
                );
            }
        };
    }
}
