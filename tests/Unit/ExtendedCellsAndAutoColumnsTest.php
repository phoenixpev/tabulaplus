<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\AutoColumns;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\LinkCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\StackCell;
use Tabula\Components\Cells\StatusDotCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\CustomCell;
use Tabula\Enums\ActionVariant;
use Tabula\Exceptions\InvalidEditableColumnException;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Support\Iso4217;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExtendedCellsAndAutoColumnsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_all_24_built_in_cells_and_custom_cell_serialize_expected_keys_props_and_values(): void
    {
        $request = Request::create('/orders');

        $builtIns = [
            TextCell::class => 'tabula:text',
            TruncatedTextCell::class => 'tabula:truncated-text',
            StackCell::class => 'tabula:stack',
            AvatarCell::class => 'tabula:avatar',
            CodeCell::class => 'tabula:code',
            LinkCell::class => 'tabula:link',
            NumberCell::class => 'tabula:number',
            MoneyCell::class => 'tabula:money',
            ProgressCell::class => 'tabula:progress',
            DateCell::class => 'tabula:date',
            BooleanCell::class => 'tabula:boolean',
            BadgeCell::class => 'tabula:badge',
            EnumCell::class => 'tabula:badge',
            StatusDotCell::class => 'tabula:status-dot',
            TagListCell::class => 'tabula:tag-list',
            EditableTextCell::class => 'tabula:editable-text',
            EditableNumberCell::class => 'tabula:editable-number',
            EditableMoneyCell::class => 'tabula:editable-money',
            EditableDateCell::class => 'tabula:editable-date',
            ToggleCell::class => 'tabula:toggle',
            CheckboxCell::class => 'tabula:checkbox',
            SelectCell::class => 'tabula:select',
            ActionButtonCell::class => 'tabula:action-button',
            MaskedTextCell::class => 'tabula:masked-text',
        ];

        $this->assertCount(24, $builtIns);

        foreach ($builtIns as $class => $expectedKey) {
            /** @var CellComponent<mixed> $instance */
            $instance = $class::make();
            $this->assertSame($expectedKey, $instance->component());
        }

        // Macroable support on CellComponent.
        CellComponent::macro('withTestTag', fn (string $tag): array => ['tag' => $tag]);
        $this->assertSame(['tag' => 'ok'], TextCell::make()->withTestTag('ok'));

        $truncated = TruncatedTextCell::make()->maxLength(25)->tooltip(false)->expandable();
        $this->assertSame([
            'monospace' => false,
            'copyable' => false,
            'empty_text' => '—',
            'max_length' => 25,
            'show_tooltip' => false,
            'tooltip' => false,
            'expandable' => true,
            'info_button' => true,
            'full_text_display' => 'hover',
            'modal_title' => null,
        ], $truncated->schemaProps($request));

        $stack = StackCell::make()->subtitle('email')->subtitleMonospace()->truncate(false);
        $this->assertTrue($stack->schemaProps($request)['subtitle_monospace']);
        $this->assertFalse($stack->schemaProps($request)['truncate']);
        $this->assertSame(['subtitle' => 'a@example.com'], $stack->rowProps(['email' => 'a@example.com'], 'Alice', $request));
        $this->assertSame([], $stack->rowProps(['email' => null], 'Alice', $request));

        $avatar = AvatarCell::make()->subtitle('email')->image('avatar_url')->size('lg')->shape('rounded')->alt('Avatar');
        $this->assertSame('lg', $avatar->schemaProps($request)['size']);
        $this->assertSame('rounded', $avatar->schemaProps($request)['shape']);
        $this->assertSame([
            'subtitle' => 'a@b.test',
            'image_url' => '/img/a.png',
            'initials' => 'AM',
            'alt' => 'Avatar',
        ], $avatar->rowProps(['email' => 'a@b.test', 'avatar_url' => '/img/a.png'], 'Alice Mercer', $request));

        $code = CodeCell::make()->mask(4)->prefix('#')->suffix('!');
        $this->assertTrue($code->schemaProps($request)['monospace']);
        $this->assertTrue($code->schemaProps($request)['copyable']);
        $this->assertSame(4, $code->schemaProps($request)['mask_tail']);
        $this->assertSame('#', $code->schemaProps($request)['prefix']);
        $this->assertSame('!', $code->schemaProps($request)['suffix']);

        $link = LinkCell::make()->url(static fn (array $r): string => '/orders/'.$r['id'])->external();
        $this->assertFalse($link->schemaProps($request)['inertia']);
        $this->assertTrue($link->schemaProps($request)['external']);
        $this->assertSame(['url' => '/orders/9'], $link->rowProps(['id' => 9], 'ORD-9', $request));

        $progress = ProgressCell::make()->min(10)->max(200)->showValue(false)->asPercentage(false)->thresholds([
            80 => 'success',
            0 => 'danger',
        ]);
        $progressProps = $progress->schemaProps($request);
        $this->assertSame([
            ['min' => 0, 'tone' => 'danger'],
            ['min' => 80, 'tone' => 'success'],
        ], $progressProps['thresholds']);
        $this->assertFalse($progressProps['show_value']);
        $this->assertFalse($progressProps['as_percentage']);

        $dot = StatusDotCell::make()->colors(['active' => 'success'])->pulse(['active']);
        $this->assertSame(['active'], $dot->schemaProps($request)['pulse_values']);
        $this->assertSame([], $dot->rowProps([], 'active', $request));

        $dotDynamic = StatusDotCell::make()->pulse(static fn (array $r): bool => (bool) $r['busy']);
        $this->assertSame(['pulse' => true], $dotDynamic->rowProps(['busy' => true], 'syncing', $request));

        $tags = TagListCell::make()->maxVisible(2)->separator(',')->colors(['vip' => 'success']);
        $this->assertSame(['max_visible' => 2, 'default_tone' => 'neutral'], $tags->schemaProps($request));
        $this->assertSame([
            ['value' => 'vip', 'label' => 'vip', 'tone' => 'success'],
            ['value' => 'fast', 'label' => 'fast', 'tone' => 'neutral'],
        ], $tags->serializeValue('vip, fast', []));

        // ActionButtonCell
        $btn = ActionButtonCell::make()
            ->label(static fn (array $r): string => 'Approve '.$r['code'])
            ->variant(ActionVariant::Primary)
            ->icon('check')
            ->fallbackText('N/A')
            ->hiddenWhen(static fn (array $r): bool => $r['done']);

        $this->assertSame(['label' => 'Approve A1', 'hidden' => true], $btn->rowProps(['code' => 'A1', 'done' => true], null, $request));
        $this->assertFalse($btn->interactions()[0]->isAuthorized($request, ['code' => 'A1', 'done' => true]));
        $this->assertTrue($btn->interactions()[0]->isAuthorized($request, ['code' => 'A1', 'done' => false]));

        // CustomCell
        $custom = CustomCell::for('app:custom-widget')
            ->props(['foo' => 'bar'])
            ->rowPropsUsing(static fn (array $row): array => ['row_id' => $row['id']])
            ->serializeUsing(static fn (mixed $v): string => strtoupper((string) $v))
            ->interaction('ping', static fn (ComponentInteraction $i) => $i->handle(
                static fn (): ComponentInteractionResult => ComponentInteractionResult::none()->meta(['pong' => true]),
            ));

        $this->assertSame('app:custom-widget', $custom->component());
        $this->assertSame(['foo' => 'bar'], $custom->schemaProps($request));
        $this->assertSame(['row_id' => 5], $custom->rowProps(['id' => 5], 'abc', $request));
        $this->assertSame('ABC', $custom->serializeValue('abc', []));
        $this->assertCount(1, $custom->interactions());
    }

    public function test_editable_money_cell_enforces_iso4217_exponents_and_bounds(): void
    {
        $request = Request::create('/orders');

        $this->assertSame(0, Iso4217::exponent('JPY'));
        $this->assertSame(0, Iso4217::exponent('krw'));
        $this->assertSame(2, Iso4217::exponent('USD'));
        $this->assertSame(3, Iso4217::exponent('KWD'));
        $this->assertSame(4, Iso4217::exponent('CLF'));

        $cell = EditableMoneyCell::make()
            ->currency('JPY')
            ->currencyColumn('currency')
            ->inCents()
            ->min(100)
            ->max(5000);

        $schema = $cell->schemaProps($request);
        $this->assertSame(0, $schema['currency_exponent']);
        $this->assertSame(100, $schema['min']);
        $this->assertSame(5000, $schema['max']);
        $this->assertFalse($schema['allow_negative']);

        $this->assertSame(['currency' => 'KWD', 'currency_exponent' => 3], $cell->rowProps(['currency' => 'KWD'], 1000, $request));
        $this->assertSame([], $cell->rowProps(['currency' => null], 1000, $request));

        $interaction = $cell->interactions()[0];
        $validated = $interaction->validatePayload(['value' => 1500], new Order, $request);
        $this->assertSame(1500, $validated['value']);

        $this->expectException(ValidationException::class);
        $interaction->validatePayload(['value' => -10], new Order, $request);
    }

    public function test_masked_text_cell_obeys_zero_leak_invariant_and_reveals_via_interaction(): void
    {
        $request = Request::create('/orders');
        $order = Order::create([
            'order_number' => 'ORD-MASK',
            'internal_secret' => 'SSN-123-45-6789',
        ]);

        $cell = MaskedTextCell::make()
            ->maskUsing(static fn (string $raw): string => '***-**-'.substr($raw, -4))
            ->revealable(
                authorize: static fn (Request $req): bool => $req->query('can_view') === '1',
                autoHideSeconds: 20,
                auditEvent: true,
            );

        $column = Column::make('internal_secret', 'Secret')->component($cell);

        // Zero-leak invariant on serialization.
        $serialized = $cell->serializeValue($column->extractValue($order), $order);
        $this->assertSame('***-**-6789', $serialized);
        $this->assertStringNotContainsString('123-45', (string) $serialized);

        $props = $cell->schemaProps($request);
        $this->assertTrue($props['revealable']);
        $this->assertSame(20, $props['auto_hide_seconds']);

        $reveal = $cell->interactions()[0];
        $this->assertFalse($reveal->isAuthorized(Request::create('/orders'), $order));
        $this->assertTrue($reveal->isAuthorized(Request::create('/orders?can_view=1'), $order));

        $result = $reveal->execute($order, [], Request::create('/orders?can_view=1'), $column);
        $this->assertSame('none', $result->getRefresh());
        $this->assertSame(['revealed_value' => 'SSN-123-45-6789'], $result->getMeta());
    }

    public function test_safe_force_fill_guard_rejects_invalid_editable_columns_and_allows_plain_and_json_path(): void
    {
        $request = Request::create('/orders');

        // Plain attribute is allowed without saveUsing().
        $plain = Column::make('order_number')->component(EditableTextCell::make());
        $this->assertSame('order_number', $plain->toSchema($request)['key']);

        // Explicit jsonPath() is allowed without saveUsing() and resolves nested data.
        $jsonCol = Column::make('priority_tier')
            ->jsonPath('metadata->priority_tier')
            ->component(EditableTextCell::make());
        $this->assertSame('priority_tier', $jsonCol->toSchema($request)['key']);
        $order = new Order(['metadata' => ['priority_tier' => 'vip']]);
        $this->assertSame('vip', $jsonCol->extractValue($order));

        // Providing saveUsing() bypasses guard safely on dot-relation / value() / computed.
        $safeWithHook = Column::make('customer_name')
            ->attribute('customer.name')
            ->component(EditableTextCell::make()->saveUsing(static fn () => null));
        $this->assertSame('customer_name', $safeWithHook->toSchema($request)['key']);

        $invalidColumns = [
            'dot_relation' => Column::make('customer.name')->component(EditableTextCell::make()),
            'value_closure' => Column::make('computed_label')->value(static fn (): string => 'x')->component(EditableTextCell::make()),
            'computed_column' => ComputedColumn::make('margin')->selectRaw('1 AS margin')->component(EditableNumberCell::make()),
            'count_column' => CountColumn::make('items_count')->relation('items')->component(EditableNumberCell::make()),
            'sum_column' => SumColumn::make('paid_cents')->relation('payments', 'amount_cents')->component(EditableMoneyCell::make()),
            'exists_column' => ExistsColumn::make('has_invoice')->relation('invoice')->component(ToggleCell::make()),
        ];

        foreach ($invalidColumns as $label => $col) {
            try {
                $col->toSchema($request);
                $this->fail("Expected InvalidEditableColumnException for [{$label}] in toSchema().");
            } catch (InvalidEditableColumnException) {
                $this->addToAssertionCount(1);
            }

            $badTable = new class($col) extends AbstractTable
            {
                public function __construct(private readonly Column $col) {}

                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [$this->col];
                }
            };

            $config = $badTable->resolveConfig();

            foreach ([
                fn () => $this->app->make(TableRequestValidator::class)->validate($badTable, $config, $request),
                fn () => $this->app->make(TableQueryEngine::class)->execute($badTable, $config, new TableQueryState, $request),
            ] as $gate) {
                try {
                    $gate();
                    $this->fail("Expected InvalidEditableColumnException for [{$label}] in table pipeline.");
                } catch (InvalidEditableColumnException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_cell_tone_tooltip_and_highlight_when_emit_sparse_cell_meta(): void
    {
        Order::create([
            'order_number' => 'ORD-NEG',
            'amount_cents' => -500,
            'due_at' => CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        ]);
        Order::create([
            'order_number' => 'ORD-SOON',
            'amount_cents' => 60000,
            'due_at' => CarbonImmutable::parse('2026-12-06T12:00:00Z'),
        ]);
        Order::create([
            'order_number' => 'ORD-MID',
            'amount_cents' => 500,
            'due_at' => null,
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')
                        ->cellTooltip(static fn (Order $o): ?string => $o->amount_cents < 0 ? 'Needs review' : null),
                    MoneyColumn::make('amount_cents')
                        ->highlightWhen('<', 0, 'danger', 'Negative amount')
                        ->highlightWhen('between', [50000, 100000], 'success', 'High value')
                        ->cellTone(static fn (Order $o): ?string => $o->amount_cents === 500 ? 'info' : null),
                    DateColumn::make('due_at')
                        ->highlightWhenPast('danger', 'Overdue')
                        ->highlightWhenWithinDays(3, 'warning', 'Due soon'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T12:00:00Z', timezone: 'UTC');
        $request = Request::create('/orders');

        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $request);
        $payload = $this->app->make(TablePayloadSerializer::class)->serialize($table, $config, $state, $execution, $request);

        $this->assertSame([
            'order_number' => ['tooltip' => 'Needs review'],
            'amount_cents' => ['tone' => 'danger', 'tooltip' => 'Negative amount'],
            'due_at' => ['tone' => 'danger', 'tooltip' => 'Overdue'],
        ], $payload['data'][0]['_cell_meta']);

        $this->assertSame([
            'amount_cents' => ['tone' => 'success', 'tooltip' => 'High value'],
            'due_at' => ['tone' => 'warning', 'tooltip' => 'Due soon'],
        ], $payload['data'][1]['_cell_meta']);

        $this->assertSame([
            'amount_cents' => ['tone' => 'info'],
        ], $payload['data'][2]['_cell_meta']);
    }

    public function test_auto_columns_introspects_casts_excludes_hidden_and_supports_modifiers(): void
    {
        $columns = AutoColumns::from(AutoColumnsSampleModel::class)
            ->except(['id', 'deleted_at'])
            ->sortable(['order_number', 'amount_cents'])
            ->searchable(['order_number'])
            ->override('status', static fn (): Column => Column::make('status', 'Order Status')->component(SelectCell::make()))
            ->toArray();

        $keys = array_map(static fn (Column $c): string => $c->getKey(), $columns);

        $this->assertNotContains('hidden_token', $keys);
        $this->assertNotContains('id', $keys);
        $this->assertContains('order_number', $keys);
        $this->assertContains('status', $keys);
        $this->assertContains('is_priority', $keys);
        $this->assertContains('ordered_at', $keys);

        $byKey = [];

        foreach ($columns as $col) {
            $byKey[$col->getKey()] = $col;
        }

        $this->assertInstanceOf(TextColumn::class, $byKey['order_number']);
        $this->assertTrue($byKey['order_number']->isSortable());
        $this->assertTrue($byKey['order_number']->isSearchable());
        $this->assertInstanceOf(NumberColumn::class, $byKey['amount_cents']);
        $this->assertTrue($byKey['amount_cents']->isSortable());
        $this->assertInstanceOf(BooleanColumn::class, $byKey['is_priority']);
        $this->assertInstanceOf(DateColumn::class, $byKey['ordered_at']);
        $this->assertInstanceOf(SelectCell::class, $byKey['status']->getComponent());

        $enumAuto = AutoColumns::from(AutoColumnsEnumModel::class)
            ->only(['status', 'is_active'])
            ->toArray();
        $this->assertCount(2, $enumAuto);
        $this->assertInstanceOf(EnumColumn::class, $enumAuto[0]);
        $this->assertInstanceOf(BooleanColumn::class, $enumAuto[1]);
    }
}

enum AutoSampleStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}

final class AutoColumnsSampleModel extends Model
{
    protected $table = 'orders';

    protected $hidden = ['hidden_token'];

    protected $fillable = ['order_number', 'amount_cents', 'status', 'is_priority', 'ordered_at', 'hidden_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'is_priority' => 'boolean',
            'ordered_at' => 'immutable_datetime',
            'hidden_token' => 'string',
        ];
    }
}

final class AutoColumnsEnumModel extends Model
{
    protected $hidden = ['secret_key'];

    protected $fillable = ['status', 'is_active', 'secret_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AutoSampleStatus::class,
            'is_active' => 'boolean',
            'secret_key' => 'string',
        ];
    }
}
