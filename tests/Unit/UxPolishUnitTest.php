<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use BadMethodCallException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\RowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\DateBucket;
use Tabula\Enums\FullTextDisplay;
use Tabula\Exceptions\InvalidEditableColumnException;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

final class UxPolishUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_action_group_ellipsis_static_and_instance_methods_and_icon_only_serialize_properly(): void
    {
        $request = Request::create('/orders');
        $a1 = RowAction::make('approve', 'Approve')->handle(static fn () => ActionResult::success());
        $a2 = RowAction::make('archive', 'Archive')->handle(static fn () => ActionResult::success());

        // Static ellipsis() defaults
        $defaultEllipsis = ActionGroup::ellipsis('more', [$a1, $a2]);
        $defaultSchema = $defaultEllipsis->toSchema($request);
        $this->assertNotNull($defaultSchema);
        $this->assertSame('more', $defaultSchema['key']);
        $this->assertSame('More', $defaultSchema['label']);
        $this->assertSame('ellipsis', $defaultSchema['trigger_style']);
        $this->assertTrue($defaultSchema['icon_only']);
        $this->assertCount(2, $defaultSchema['actions']);

        // Static ellipsis() with named arguments
        $namedEllipsis = ActionGroup::ellipsis(actions: [$a1], key: 'row_opts');
        $namedSchema = $namedEllipsis->toSchema($request);
        $this->assertNotNull($namedSchema);
        $this->assertSame('row_opts', $namedSchema['key']);
        $this->assertSame('Row Opts', $namedSchema['label']);
        $this->assertSame('ellipsis', $namedSchema['trigger_style']);
        $this->assertTrue($namedSchema['icon_only']);

        // Instance make()->ellipsis()->iconOnly() fluent toggling
        $group = ActionGroup::make('manage', 'Manage', [$a1]);
        $this->assertSame('button', $group->toSchema($request)['trigger_style']);
        $this->assertFalse($group->toSchema($request)['icon_only']);

        $group->ellipsis();
        $this->assertSame('ellipsis', $group->toSchema($request)['trigger_style']);
        $this->assertFalse($group->toSchema($request)['icon_only']);

        $group->iconOnly();
        $this->assertTrue($group->toSchema($request)['icon_only']);

        $group->ellipsis(enabled: false)->iconOnly(false);
        $this->assertSame('button', $group->toSchema($request)['trigger_style']);
        $this->assertFalse($group->toSchema($request)['icon_only']);

        // Unknown static method throws BadMethodCallException
        try {
            ActionGroup::nonExistentStatic();
            $this->fail('Expected BadMethodCallException for unknown static method.');
        } catch (BadMethodCallException) {
            $this->addToAssertionCount(1);
        }

        // Unknown instance method throws BadMethodCallException
        $this->expectException(BadMethodCallException::class);
        $group->nonExistentInstance();
    }

    public function test_config_defaults_and_table_config_row_actions_menu_history_mode_and_pin_selected_rows(): void
    {
        $this->assertSame('replace', config('tabula.defaults.url_history_mode'));
        $this->assertTrue(config('tabula.defaults.pin_selected_rows'));

        $defaultConfig = TableConfig::make();
        $this->assertSame('replace', $defaultConfig->getUrlHistoryMode());
        $this->assertFalse($defaultConfig->paginatesAsPages());
        $this->assertFalse($defaultConfig->usesRowActionsMenu());
        $this->assertNull($defaultConfig->getRowActionsMenuLabel());
        $this->assertSame('ellipsis', $defaultConfig->getRowActionsMenuTriggerStyle());

        $defaultConfig->paginateAsPages();
        $this->assertSame('push', $defaultConfig->getUrlHistoryMode());
        $this->assertTrue($defaultConfig->paginatesAsPages());

        $defaultConfig->paginateAsPages(false);
        $this->assertSame('replace', $defaultConfig->getUrlHistoryMode());

        $defaultConfig->urlHistoryMode('PUSH');
        $this->assertSame('push', $defaultConfig->getUrlHistoryMode());

        $defaultConfig->rowActionsMenu(true, 'Manage', 'button');
        $this->assertTrue($defaultConfig->usesRowActionsMenu());
        $this->assertSame('Manage', $defaultConfig->getRowActionsMenuLabel());
        $this->assertSame('button', $defaultConfig->getRowActionsMenuTriggerStyle());

        // SelectionConfig reads default from config and allows fluent override
        $selectionDefault = SelectionConfig::make();
        $this->assertTrue($selectionDefault->shouldPinSelectedRows());
        $this->assertTrue($selectionDefault->toSchema(true, true, [])['pin_selected_rows']);

        config()->set('tabula.defaults.pin_selected_rows', false);
        $selectionDisabledByConfig = SelectionConfig::make();
        $this->assertFalse($selectionDisabledByConfig->shouldPinSelectedRows());
        $selectionDisabledByConfig->pinSelectedRows(true);
        $this->assertTrue($selectionDisabledByConfig->shouldPinSelectedRows());
        config()->set('tabula.defaults.pin_selected_rows', true);

        // Invalid urlHistoryMode throws InvalidArgumentException
        try {
            TableConfig::make()->urlHistoryMode('invalid');
            $this->fail('Expected InvalidArgumentException for invalid urlHistoryMode.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Invalid rowActionsMenu triggerStyle throws InvalidArgumentException
        $this->expectException(InvalidArgumentException::class);
        TableConfig::make()->rowActionsMenu(true, null, 'invalid_style');
    }

    public function test_truncated_text_cell_supports_full_text_display_enum_info_button_and_modal_title(): void
    {
        $request = Request::create('/orders');

        $this->assertSame('hover', FullTextDisplay::Hover->value);
        $this->assertSame('popover', FullTextDisplay::Popover->value);
        $this->assertSame('modal', FullTextDisplay::Modal->value);

        $default = TruncatedTextCell::make();
        $this->assertSame([
            'monospace' => false,
            'copyable' => false,
            'empty_text' => '—',
            'max_length' => 40,
            'show_tooltip' => true,
            'tooltip' => true,
            'expandable' => false,
            'info_button' => true,
            'full_text_display' => 'hover',
            'modal_title' => null,
        ], $default->schemaProps($request));

        $modal = TruncatedTextCell::make()
            ->maxLength(80)
            ->tooltip(false)
            ->expandable(false)
            ->infoButton(true)
            ->showFullTextIn(FullTextDisplay::Modal)
            ->modalTitle('Order Notes');

        $this->assertSame([
            'monospace' => false,
            'copyable' => false,
            'empty_text' => '—',
            'max_length' => 80,
            'show_tooltip' => false,
            'tooltip' => false,
            'expandable' => false,
            'info_button' => true,
            'full_text_display' => 'modal',
            'modal_title' => 'Order Notes',
        ], $modal->schemaProps($request));

        $popover = TruncatedTextCell::make()
            ->showFullTextIn(FullTextDisplay::Popover)
            ->infoButton(false);

        $this->assertSame('popover', $popover->schemaProps($request)['full_text_display']);
        $this->assertFalse($popover->schemaProps($request)['info_button']);
    }

    public function test_editable_cells_support_relation_save_validation_execution_reload_and_custom_save_using_reload(): void
    {
        $customer = Customer::create(['name' => 'Acme Corp', 'email' => 'ops@acme.test', 'country' => 'US']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-REL-1',
            'amount_cents' => 1000,
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-1', 'qty' => 2]);

        $request = Request::create('/orders/set', 'POST');

        // All 7 editable cells pass assertValidEditableConfiguration when allowRelationSave() or saveRelation() is set
        $cells = [
            EditableTextCell::make()->allowRelationSave(),
            EditableNumberCell::make()->allowRelationSave(),
            EditableMoneyCell::make()->allowRelationSave(),
            EditableDateCell::make()->allowRelationSave(),
            ToggleCell::make()->allowRelationSave(),
            CheckboxCell::make()->allowRelationSave(),
            SelectCell::make()->options(['US' => 'US', 'CA' => 'CA'])->saveRelation('customer', 'country'),
        ];

        foreach ($cells as $cell) {
            $col = Column::make('customer_field')->attribute('customer.name')->component($cell);
            $col->assertValidEditableConfiguration();
            $this->addToAssertionCount(1);
        }

        // value() closure with explicit saveRelation() passes guard
        $valueClosureWithExplicitRel = Column::make('customer_email')
            ->value(static fn (Order $o): ?string => $o->customer?->email)
            ->with(['customer'])
            ->component(EditableTextCell::make()->saveRelation('customer', 'email'));
        $valueClosureWithExplicitRel->assertValidEditableConfiguration();
        $this->addToAssertionCount(1);

        // value() closure with ONLY allowRelationSave() (no explicit saveRelation) STILL throws
        try {
            Column::make('bad_val')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->component(EditableTextCell::make()->allowRelationSave())
                ->assertValidEditableConfiguration();
            $this->fail('Expected InvalidEditableColumnException for value() without explicit saveRelation().');
        } catch (InvalidEditableColumnException $e) {
            $this->assertSame('value_closure', $e->reason);
        }

        // Direct ComponentInteraction execution updates related model and reloads relation on returned Order
        $orderWithRel = Order::with('customer')->findOrFail($order->id);
        $colName = Column::make('customer_name')
            ->attribute('customer.name')
            ->component(EditableTextCell::make()->allowRelationSave());
        $interaction = $colName->getComponent()->interactions()[0];
        $result = $interaction->execute($orderWithRel, ['value' => 'Updated Acme'], $request, $colName);

        $this->assertSame('Updated Acme', $customer->fresh()->name);
        $this->assertSame('Updated Acme', $result->getRow()->customer->name);

        // Custom saveUsing() reloads column eager loads & dot-relation even when returning $order directly
        $colCustomReturn = Column::make('customer_email')
            ->attribute('customer.email')
            ->with(['customer'])
            ->component(
                EditableTextCell::make()->saveUsing(static function (Order $o, mixed $val): ComponentInteractionResult {
                    Customer::query()->whereKey($o->customer_id)->update(['email' => $val]);

                    return ComponentInteractionResult::updated($o);
                }),
            );
        $customRes = $colCustomReturn->getComponent()->interactions()[0]->execute(
            Order::with('customer')->findOrFail($order->id),
            ['value' => 'new@acme.test'],
            $request,
            $colCustomReturn,
        );
        $this->assertSame('new@acme.test', $customRes->getRow()->customer->email);

        // Custom saveUsing() returning void reloads column eager loads & dot-relation cleanly
        $colCustomVoid = Column::make('customer_country')
            ->attribute('customer.country')
            ->component(
                EditableTextCell::make()->saveUsing(static function (Order $o, mixed $val): void {
                    Customer::query()->whereKey($o->customer_id)->update(['country' => $val]);
                }),
            );
        $voidRes = $colCustomVoid->getComponent()->interactions()[0]->execute(
            Order::with('customer')->findOrFail($order->id),
            ['value' => 'CA'],
            $request,
            $colCustomVoid,
        );
        $this->assertSame('CA', $voidRes->getRow()->customer->country);

        // Null relation aborts with ValidationException (422)
        $orphanOrder = Order::create(['order_number' => 'ORD-ORPHAN']);
        try {
            $interaction->execute($orphanOrder, ['value' => 'Nobody'], $request, $colName);
            $this->fail('Expected ValidationException when related model is null.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('value', $e->errors());
        }

        // HasMany collection relation (non-Model) aborts with ValidationException (422)
        $hasManyCol = Column::make('items_sku')
            ->attribute('items.sku')
            ->component(EditableTextCell::make()->allowRelationSave());
        try {
            $hasManyCol->getComponent()->interactions()[0]->execute($orderWithRel, ['value' => 'X'], $request, $hasManyCol);
            $this->fail('Expected ValidationException when relation resolves to Eloquent Collection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('value', $e->errors());
        }

        // Dangerous Model method name ('delete') is rejected cleanly with 422 and never deletes row
        $dangerCol = Column::make('danger')
            ->value(static fn () => 'x')
            ->component(EditableTextCell::make()->saveRelation('delete', 'name'));
        try {
            $dangerCol->getComponent()->interactions()[0]->execute($orderWithRel, ['value' => 'X'], $request, $dangerCol);
            $this->fail('Expected ValidationException for unsafe Model method relation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('value', $e->errors());
        }
        $this->assertNotNull(Order::find($order->id));

        // DoctorCommand passes cleanly on table with allowRelationSave & saveRelation
        Route::table('/unit-doc-rel', UnitRelationEditableTable::class)->name('unit.doc.rel');
        $this->artisan('tabula:doctor', ['--strict' => true])->assertExitCode(0);
    }

    public function test_date_window_resolver_calendar_timeline_and_chronological_sort(): void
    {
        $cal = CalendarView::make()->dateColumn('ordered_at');
        $tl = TimelineView::make()->startDateColumn('ordered_at')->groupBucket(DateBucket::Quarter);
        $tlCustom = TimelineView::make()->startDateColumn('ordered_at')->defaultPeriod('week');
        $tbl = TableView::make();

        $this->assertFalse($tbl->isDatePaginated());
        $this->assertNull($tbl->defaultSortColumn());

        $this->assertTrue($cal->isDatePaginated());
        $this->assertSame('ordered_at', $cal->defaultSortColumn());
        $this->assertSame('asc', $cal->defaultSortDirection());
        $calProps = $cal->schemaProps(Request::create('/orders'));
        $this->assertTrue($calProps['date_paginated']);
        $this->assertSame('ordered_at', $calProps['date_column']);

        $this->assertTrue($tl->isDatePaginated());
        $this->assertSame('ordered_at', $tl->defaultSortColumn());
        $this->assertSame('quarter', $tl->getDefaultDatePeriod());
        $this->assertSame('week', $tlCustom->getDefaultDatePeriod());
        $tlProps = $tl->schemaProps(Request::create('/orders'));
        $this->assertTrue($tlProps['date_paginated']);
        $this->assertSame('ordered_at', $tlProps['date_column']);
        $this->assertSame('quarter', $tlProps['default_period']);

        $dummyTable = new UnitCalendarTimelineTable;
        $dummyConfig = $dummyTable->resolveConfig();

        // Month default from frozen now = 2026-12-06
        $monthCtx = new TableQueryContext(
            table: $dummyTable,
            config: $dummyConfig,
            state: new TableQueryState(mode: 'calendar', now: '2026-12-06T12:00:00Z', timezone: 'UTC'),
            request: Request::create('/orders'),
        );
        $this->assertSame([
            'period' => 'month',
            'date_column' => 'ordered_at',
            'start' => '2026-12-01',
            'end' => '2026-12-31',
            'prev_start' => '2026-11-01',
            'prev_end' => '2026-11-30',
            'next_start' => '2027-01-01',
            'next_end' => '2027-01-31',
            'label' => 'December 2026',
        ], DateWindowResolver::resolveMeta($monthCtx, $cal));

        // Week window on 2026-12-06 (Sunday -> Nov 30 to Dec 6, 2026)
        $weekCtx = new TableQueryContext(
            table: $dummyTable,
            config: $dummyConfig,
            state: new TableQueryState(mode: 'calendar', now: '2026-12-06T12:00:00Z', timezone: 'UTC', datePeriod: 'week'),
            request: Request::create('/orders'),
        );
        $this->assertSame([
            'period' => 'week',
            'date_column' => 'ordered_at',
            'start' => '2026-11-30',
            'end' => '2026-12-06',
            'prev_start' => '2026-11-23',
            'prev_end' => '2026-11-29',
            'next_start' => '2026-12-07',
            'next_end' => '2026-12-13',
            'label' => 'Nov 30 – Dec 6, 2026',
        ], DateWindowResolver::resolveMeta($weekCtx, $cal));

        // Quarter window on TimelineView
        $qCtx = new TableQueryContext(
            table: $dummyTable,
            config: $dummyConfig,
            state: new TableQueryState(mode: 'timeline', now: '2026-12-06T12:00:00Z', timezone: 'UTC'),
            request: Request::create('/orders'),
        );
        $this->assertSame([
            'period' => 'quarter',
            'date_column' => 'ordered_at',
            'start' => '2026-10-01',
            'end' => '2026-12-31',
            'prev_start' => '2026-07-01',
            'prev_end' => '2026-09-30',
            'next_start' => '2027-01-01',
            'next_end' => '2027-03-31',
            'label' => 'Q4 2026',
        ], DateWindowResolver::resolveMeta($qCtx, $tl));

        // Day window
        $dayCtx = new TableQueryContext(
            table: $dummyTable,
            config: $dummyConfig,
            state: new TableQueryState(mode: 'calendar', now: '2026-12-06T12:00:00Z', timezone: 'UTC', datePeriod: 'day'),
            request: Request::create('/orders'),
        );
        $this->assertSame('Dec 6, 2026', DateWindowResolver::resolveMeta($dayCtx, $cal)['label']);
        $this->assertSame('2026-12-05', DateWindowResolver::resolveMeta($dayCtx, $cal)['prev_start']);
        $this->assertSame('2026-12-07', DateWindowResolver::resolveMeta($dayCtx, $cal)['next_start']);

        // Leap year February window
        $febCtx = new TableQueryContext(
            table: $dummyTable,
            config: $dummyConfig,
            state: new TableQueryState(mode: 'calendar', timezone: 'UTC', dateStart: '2024-02-01', dateEnd: '2024-02-29', datePeriod: 'month'),
            request: Request::create('/orders'),
        );
        $febMeta = DateWindowResolver::resolveMeta($febCtx, $cal);
        $this->assertSame('2024-01-01', $febMeta['prev_start']);
        $this->assertSame('2024-01-31', $febMeta['prev_end']);
        $this->assertSame('2024-03-01', $febMeta['next_start']);
        $this->assertSame('2024-03-31', $febMeta['next_end']);

        // Validator clears defaultSort() on date-paginated modes unless explicit sort is passed
        $validator = $this->app->make(TableRequestValidator::class);
        $tableModeState = $validator->validate($dummyTable, $dummyConfig, Request::create('/orders', 'GET', ['mode' => 'table']));
        $this->assertCount(1, $tableModeState->sort);
        $this->assertSame('amount_cents', $tableModeState->sort[0]->column);

        $calModeState = $validator->validate($dummyTable, $dummyConfig, Request::create('/orders', 'GET', [
            'mode' => 'calendar',
            'date_start' => '2026-11-01',
            'date_end' => '2026-11-30',
            'date_period' => 'month',
        ]));
        $this->assertSame([], $calModeState->sort);
        $this->assertSame('2026-11-01', $calModeState->dateStart);
        $this->assertSame('2026-11-30', $calModeState->dateEnd);
        $this->assertSame('month', $calModeState->datePeriod);

        // TableExecutionContext preserves date_start, date_end, date_period across serialization
        $captured = TableExecutionContext::capture($dummyTable, $dummyConfig, $calModeState, Request::create('/orders'), 'guest:1');
        $rehydrated = unserialize(serialize($captured))->rehydrate();
        $this->assertSame('2026-11-01', $rehydrated['state']->dateStart);
        $this->assertSame('2026-11-30', $rehydrated['state']->dateEnd);
        $this->assertSame('month', $rehydrated['state']->datePeriod);

        // Engine sorts chronologically asc ahead of PK tie-breaker and omits meta.date_window on table mode
        CarbonImmutable::setTestNow('2026-12-06 12:00:00');
        try {
            Order::create(['order_number' => 'DEC-LATE', 'amount_cents' => 999, 'ordered_at' => '2026-12-20 10:00:00']);
            Order::create(['order_number' => 'DEC-TIE-1', 'amount_cents' => 100, 'ordered_at' => '2026-12-05 10:00:00']);
            Order::create(['order_number' => 'DEC-TIE-2', 'amount_cents' => 500, 'ordered_at' => '2026-12-05 10:00:00']);
            Order::create(['order_number' => 'NOV-EXCLUDED', 'amount_cents' => 200, 'ordered_at' => '2026-11-15 10:00:00']);

            $engine = $this->app->make(TableQueryEngine::class);
            $serializer = $this->app->make(TablePayloadSerializer::class);

            $calDefaultState = $validator->validate($dummyTable, $dummyConfig, Request::create('/orders', 'GET', ['mode' => 'calendar']));
            $calExec = $engine->execute($dummyTable, $dummyConfig, $calDefaultState, Request::create('/orders'));
            $calPayload = $serializer->serialize($dummyTable, $dummyConfig, $calDefaultState, $calExec, Request::create('/orders'));

            $this->assertSame(['DEC-TIE-1', 'DEC-TIE-2', 'DEC-LATE'], array_map(
                static fn (array $r): string => (string) $r['cells']['order_number'],
                $calPayload['data'],
            ));
            $this->assertArrayHasKey('date_window', $calPayload['meta']);

            $tblExec = $engine->execute($dummyTable, $dummyConfig, $tableModeState, Request::create('/orders'));
            $tblPayload = $serializer->serialize($dummyTable, $dummyConfig, $tableModeState, $tblExec, Request::create('/orders'));
            $this->assertArrayNotHasKey('date_window', $tblPayload['meta']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_date_window_resolver_supports_json_path_columns_and_ignores_unvalidated_query_params(): void
    {
        CarbonImmutable::setTestNow('2026-12-06 12:00:00');

        try {
            Order::create(['order_number' => 'JSON-DEC-20', 'metadata' => ['due_at' => '2026-12-20 10:00:00']]);
            Order::create(['order_number' => 'JSON-DEC-05', 'metadata' => ['due_at' => '2026-12-05 10:00:00']]);
            Order::create(['order_number' => 'JSON-OCT-15', 'metadata' => ['due_at' => '2026-10-15 10:00:00']]);
            Order::create(['order_number' => 'JSON-NULL', 'metadata' => null]);

            $table = new UnitJsonDateTable;
            $config = $table->resolveConfig();
            $cal = CalendarView::make()->dateColumn('metadata->due_at');
            $tl = TimelineView::make()->startDateColumn('metadata->due_at')->groupBucket(DateBucket::Quarter);

            $validator = $this->app->make(TableRequestValidator::class);
            $engine = $this->app->make(TableQueryEngine::class);
            $serializer = $this->app->make(TablePayloadSerializer::class);

            // Direct DateWindowResolver::applyRangeToQuery() & resolveMeta() on CalendarView with jsonPath
            $calCtx = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(mode: 'calendar', now: '2026-12-06T12:00:00Z', timezone: 'UTC'),
                request: Request::create('/orders'),
            );
            $this->assertSame('metadata->due_at', DateWindowResolver::resolveMeta($calCtx, $cal)['date_column']);

            $calQuery = Order::query();
            DateWindowResolver::applyRangeToQuery($calQuery, $calCtx, $cal);
            $calDirect = $calQuery->orderBy('order_number')->pluck('order_number')->all();
            $this->assertSame(['JSON-DEC-05', 'JSON-DEC-20'], $calDirect);

            // Direct DateWindowResolver::applyRangeToQuery() & resolveMeta() on TimelineView with jsonPath
            $tlCtx = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(mode: 'timeline', now: '2026-12-06T12:00:00Z', timezone: 'UTC'),
                request: Request::create('/orders'),
            );
            $this->assertSame('metadata->due_at', DateWindowResolver::resolveMeta($tlCtx, $tl)['date_column']);

            $tlQuery = Order::query();
            DateWindowResolver::applyRangeToQuery($tlQuery, $tlCtx, $tl);
            $tlDirect = $tlQuery->orderBy('order_number')->pluck('order_number')->all();
            $this->assertSame(['JSON-DEC-05', 'JSON-DEC-20', 'JSON-OCT-15'], $tlDirect);

            // Full engine + serializer pipeline sorts jsonPath chronologically asc
            $calState = $validator->validate($table, $config, Request::create('/orders', 'GET', ['mode' => 'calendar']));
            $calExec = $engine->execute($table, $config, $calState, Request::create('/orders'));
            $calPayload = $serializer->serialize($table, $config, $calState, $calExec, Request::create('/orders'));
            $this->assertSame(['JSON-DEC-05', 'JSON-DEC-20'], array_map(
                static fn (array $r): string => (string) $r['cells']['order_number'],
                $calPayload['data'],
            ));
            $this->assertSame('metadata->due_at', $calPayload['meta']['date_window']['date_column']);

            // DateWindowResolver::resolve() MUST ignore raw unvalidated query params when state strips invalid date_end/date_period
            $fallbackCtx = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    mode: 'calendar',
                    now: '2026-12-06T12:00:00Z',
                    timezone: 'UTC',
                    dateStart: '2026-12-10',
                    dateEnd: null,
                    datePeriod: null,
                ),
                request: Request::create('/orders', 'GET', [
                    'mode' => 'calendar',
                    'date_start' => '2026-12-10',
                    'date_end' => '2026-12-01',
                    'calendar_end' => '2026-12-01',
                    'date_period' => 'day',
                ]),
            );
            $resolvedFallback = DateWindowResolver::resolve($fallbackCtx, $cal);
            $this->assertSame('month', $resolvedFallback['period']);
            $this->assertSame('2026-12-10', $resolvedFallback['start']);
            $this->assertSame('2027-01-09', $resolvedFallback['end']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_policy_resolver_related_model_type_guards_precedence_and_fail_closed_null_relation(): void
    {
        Schema::create('unit_categories', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('unit_categories')->nullOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        $customer = Customer::create(['name' => 'Acme', 'email' => 'ops@acme.test', 'country' => 'US']);
        $markedCustomer = UnitMarkedCustomer::query()->findOrFail($customer->id);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => 'ORD-POL-1']);
        $orphanOrder = Order::create(['customer_id' => null, 'order_number' => 'ORD-POL-ORPHAN']);
        $parentCategory = UnitCategory::create(['name' => 'Parent']);
        $childCategory = UnitCategory::create(['parent_id' => $parentCategory->id, 'name' => 'Child']);

        $user = new GenericUser(['id' => 1]);
        $request = Request::create('/orders', 'POST');
        $request->setUserResolver(static fn (): GenericUser => $user);

        // 1. Non-root parameter exclusions when no Gate policy exists for Customer
        $rejectedPolicies = [
            UnitZeroParamPolicy::class,
            UnitOneParamPolicy::class,
            UnitUntypedPolicy::class,
            UnitObjectParamPolicy::class,
            UnitMixedParamPolicy::class,
            UnitBareModelParamPolicy::class,
            UnitInterfaceParamPolicy::class,
            UnitIntersectionParamPolicy::class,
            UnitAbstractModelParamPolicy::class,
            UnitOrderOnlyPolicy::class,
        ];

        foreach ($rejectedPolicies as $policyClass) {
            $cfg = TableConfig::make()->usePolicy($policyClass);
            $targetModel = in_array($policyClass, [UnitInterfaceParamPolicy::class, UnitIntersectionParamPolicy::class], true)
                ? $markedCustomer
                : ($policyClass === UnitAbstractModelParamPolicy::class
                    ? new UnitConcreteChildModel(['name' => 'Test'])
                    : $customer);

            $this->assertFalse(
                PolicyResolver::allowsRelatedModel($request, $cfg, 'update', $targetModel, Order::class),
                "Expected {$policyClass} to fail closed for non-root related model.",
            );
        }

        // 2. Concrete Customer and union Order|Customer policies are evaluated when no Gate policy exists
        $concreteCustomerCfg = TableConfig::make()->usePolicy(UnitCustomerOnlyPolicy::class);
        $this->assertTrue(PolicyResolver::allowsRelatedModel($request, $concreteCustomerCfg, 'update', $customer, Order::class));

        $denyingConcreteCustomerCfg = TableConfig::make()->usePolicy(UnitDenyingCustomerPolicy::class);
        $this->assertFalse(PolicyResolver::allowsRelatedModel($request, $denyingConcreteCustomerCfg, 'update', $customer, Order::class));

        $unionCfg = TableConfig::make()->usePolicy(UnitOrderOrCustomerPolicy::class);
        $this->assertTrue(PolicyResolver::allowsRelatedModel($request, $unionCfg, 'update', $customer, Order::class));

        // 3. Same-class self-referential relation allows explicit policy (even untyped) & takes precedence over Gate;
        //    also falls back to Gate when no explicit policy is set, and verifies WeakMap cache key includes $rootModelClass.
        Gate::policy(UnitCategory::class, UnitDenyingCategoryPolicy::class);
        $selfRefUntypedCfg = TableConfig::make()->usePolicy(UnitUntypedPolicy::class);
        $selfRefGateOnlyCfg = TableConfig::make()->usePolicy();
        $this->assertFalse(PolicyResolver::allowsRelatedModel($request, $selfRefGateOnlyCfg, 'update', $parentCategory, UnitCategory::class));
        $this->assertFalse(PolicyResolver::allowsRelatedModel($request, $selfRefUntypedCfg, 'update', $parentCategory, null));
        $this->assertTrue(PolicyResolver::allowsRelatedModel($request, $selfRefUntypedCfg, 'update', $parentCategory, UnitCategory::class));

        // 4. InteractsWithModelAttribute passes $row::class as 5th arg to allowsRelatedModel()
        $selfRefCol = Column::make('parent_name')
            ->attribute('parent.name')
            ->component(EditableTextCell::make()->allowRelationSave());
        $selfRefReq = Request::create('/categories/set', 'POST');
        $selfRefReq->setUserResolver(static fn (): GenericUser => $user);
        $selfRefReq->attributes->set('tabula.config', $selfRefUntypedCfg);
        $selfRefInteraction = $selfRefCol->getComponent()->interactions()[0];
        $selfRefInteraction->execute($childCategory->load('parent'), ['value' => 'Parent Renamed'], $selfRefReq, $selfRefCol);
        $this->assertSame('Parent Renamed', $parentCategory->fresh()->name);

        // Non-root InteractsWithModelAttribute execute() fails closed with untyped OrderPolicy
        $relCol = Column::make('customer_name')
            ->attribute('customer.name')
            ->component(EditableTextCell::make()->allowRelationSave());
        $relReq = Request::create('/orders/set', 'POST');
        $relReq->setUserResolver(static fn (): GenericUser => $user);
        $relReq->attributes->set('tabula.config', TableConfig::make()->usePolicy(UnitUntypedPolicy::class));

        try {
            $relCol->getComponent()->interactions()[0]->execute($order->load('customer'), ['value' => 'Blocked'], $relReq, $relCol);
            $this->fail('Expected AuthorizationException when non-root policy is untyped.');
        } catch (AuthorizationException) {
            $this->assertSame('Acme', $customer->fresh()->name);
        }

        // 5. Gate::getPolicyFor(Customer::class) takes precedence over $config->getPolicyClass()
        Gate::policy(Customer::class, UnitDenyingCustomerPolicy::class);
        $freshReq = Request::create('/orders', 'POST');
        $freshReq->setUserResolver(static fn (): GenericUser => $user);
        $this->assertFalse(PolicyResolver::allowsRelatedModel($freshReq, $concreteCustomerCfg, 'update', $customer, Order::class));
        $this->assertFalse(PolicyResolver::allowsRelatedModel($freshReq, $unionCfg, 'update', $customer, Order::class));

        // 6. authorizeInteraction() when $related is null fails closed unless root policy explicitly allows
        $dummyTable = new UnitCalendarTimelineTable;
        $interaction = $relCol->getComponent()->interactions()[0];

        $this->assertFalse(PolicyResolver::authorizeInteraction(
            $interaction,
            $dummyTable,
            TableConfig::make()->usePolicy(UnitPolicyOmittingUpdate::class),
            $freshReq,
            $orphanOrder,
            $relCol,
        ));

        $this->assertFalse(PolicyResolver::authorizeInteraction(
            $interaction,
            $dummyTable,
            TableConfig::make()->usePolicy(),
            $freshReq,
            $orphanOrder,
            $relCol,
        ));

        $this->assertTrue(PolicyResolver::authorizeInteraction(
            $interaction,
            $dummyTable,
            TableConfig::make()->usePolicy(UnitOrderOnlyPolicy::class),
            $freshReq,
            $orphanOrder,
            $relCol,
        ));

        $this->assertTrue(PolicyResolver::authorizeInteraction(
            $interaction,
            $dummyTable,
            TableConfig::make()->usePolicy(UnitBeforeAllowsOmittingUpdatePolicy::class),
            $freshReq,
            $orphanOrder,
            $relCol,
        ));
    }
}

final class UnitRelationEditableTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query()->with('customer');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('customer_name')
                ->attribute('customer.name')
                ->with(['customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('customer_email')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->with(['customer'])
                ->component(EditableTextCell::make()->saveRelation('customer', 'email')),
        ];
    }
}

final class UnitCalendarTimelineTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('amount_cents')->sortable()->defaultSort('desc'),
            TextColumn::make('ordered_at')->sortable(),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('ordered_at'),
            TimelineView::make()->startDateColumn('ordered_at')->groupBucket(DateBucket::Quarter),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([2, 10, 25])->defaultPerPage(2);
    }
}

final class UnitJsonDateTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('due_at')->jsonPath('metadata->due_at')->sortable(),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('metadata->due_at'),
            TimelineView::make()->startDateColumn('metadata->due_at')->groupBucket(DateBucket::Quarter),
        ];
    }
}

interface UnitMarkerInterface {}

abstract class UnitAbstractBaseModel extends Model
{
    protected $table = 'customers';

    protected $guarded = [];
}

final class UnitConcreteChildModel extends UnitAbstractBaseModel {}

final class UnitMarkedCustomer extends Model implements UnitMarkerInterface
{
    protected $table = 'customers';

    protected $guarded = [];
}

final class UnitCategory extends Model
{
    protected $table = 'unit_categories';

    protected $guarded = [];

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}

final class UnitZeroParamPolicy
{
    public function update(): bool
    {
        return true;
    }
}

final class UnitOneParamPolicy
{
    public function update(GenericUser $user): bool
    {
        return true;
    }
}

final class UnitUntypedPolicy
{
    public function update(GenericUser $user, $record): bool
    {
        return true;
    }
}

final class UnitObjectParamPolicy
{
    public function update(GenericUser $user, object $record): bool
    {
        return true;
    }
}

final class UnitMixedParamPolicy
{
    public function update(GenericUser $user, mixed $record): bool
    {
        return true;
    }
}

final class UnitBareModelParamPolicy
{
    public function update(GenericUser $user, Model $record): bool
    {
        return true;
    }
}

final class UnitInterfaceParamPolicy
{
    public function update(GenericUser $user, UnitMarkerInterface $record): bool
    {
        return true;
    }
}

final class UnitIntersectionParamPolicy
{
    public function update(GenericUser $user, UnitMarkedCustomer&UnitMarkerInterface $record): bool
    {
        return true;
    }
}

final class UnitAbstractModelParamPolicy
{
    public function update(GenericUser $user, UnitAbstractBaseModel $record): bool
    {
        return true;
    }
}

final class UnitOrderOnlyPolicy
{
    public function update(GenericUser $user, Order $order): bool
    {
        return true;
    }
}

final class UnitCustomerOnlyPolicy
{
    public function update(GenericUser $user, Customer $customer): bool
    {
        return true;
    }
}

final class UnitOrderOrCustomerPolicy
{
    public function update(GenericUser $user, Order|Customer $record): bool
    {
        return true;
    }
}

final class UnitDenyingCustomerPolicy
{
    public function update(GenericUser $user, Customer $customer): bool
    {
        return false;
    }
}

final class UnitDenyingCategoryPolicy
{
    public function update(GenericUser $user, UnitCategory $category): bool
    {
        return false;
    }
}

final class UnitPolicyOmittingUpdate
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }
}

final class UnitBeforeAllowsOmittingUpdatePolicy
{
    public function before(?GenericUser $user, string $ability): ?bool
    {
        return true;
    }
}
