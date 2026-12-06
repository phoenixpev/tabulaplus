<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DateBucket;
use Tabula\Enums\TimelineOrientation;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\CustomViewMode;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\ListView;
use Tabula\Views\Modes\MapView;
use Tabula\Views\Modes\SplitInboxView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

enum TestOrderBoardStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Queued',
            self::Processing => 'In Progress',
            self::Completed => 'Done',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Processing => 'info',
            self::Completed => 'success',
        };
    }
}

final class ViewModesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_all_built_in_and_custom_view_modes_serialize_schemas_accurately(): void
    {
        $request = Request::create('/orders', 'GET');

        $table = TableView::make()->default();
        $list = ListView::make()
            ->titleColumn('order_number')
            ->subtitleColumn('customer_name')
            ->avatarColumn('avatar')
            ->badgeColumns(['status', 'priority'])
            ->timestampColumn('ordered_at')
            ->metaColumns(['amount_cents']);
        $split = SplitInboxView::make()
            ->listWidth('420px')
            ->titleColumn('order_number')
            ->subtitleColumn('notes')
            ->badgeColumns(['status'])
            ->timestampColumn('ordered_at');
        $grid = GridView::make()
            ->columns(sm: 1, md: 2, lg: 4)
            ->titleColumn('order_number')
            ->subtitleColumn('customer_name')
            ->badgeColumn('status')
            ->coverColumn('cover_url')
            ->metaColumns(['amount_cents', 'ordered_at']);
        $kanban = KanbanView::make()
            ->groupBy('status', TestOrderBoardStatus::class)
            ->cardTitle('order_number')
            ->cardSubtitle('notes')
            ->cardMeta(['amount_cents', 'ordered_at'])
            ->swimlaneBy('team_id')
            ->subtotal('amount_cents', Aggregate::Sum)
            ->perColumnLimit(25)
            ->onMove(static fn (Order $o, string $s) => $o->update(['status' => $s]));
        $calendar = CalendarView::make()
            ->dateColumn('ordered_at')
            ->endDateColumn('due_at')
            ->titleColumn('order_number')
            ->toneColumn('status')
            ->defaultGranularity('week')
            ->onReschedule(static fn (Order $o, string $start) => $o->update(['ordered_at' => $start]));
        $timeline = TimelineView::make()
            ->startDateColumn('ordered_at')
            ->endDateColumn('shipped_at')
            ->titleColumn('order_number')
            ->subtitleColumn('notes')
            ->toneColumn('status')
            ->groupBucket(DateBucket::Week)
            ->orientation(TimelineOrientation::Horizontal);
        $map = MapView::make()
            ->latColumn('lat')
            ->lngColumn('lng')
            ->titleColumn('order_number')
            ->subtitleColumn('notes')
            ->popupDetail(['order_number', 'status'])
            ->cluster(false)
            ->defaultCenter(37.7749, -122.4194, 12)
            ->filterByViewport();
        $custom = CustomViewMode::make('heatmap', 'Revenue Heatmap')
            ->icon('flame')
            ->component('app:orders-heatmap-view')
            ->props(['metric' => 'amount_cents']);

        $this->assertSame('tabula:view-table', $table->toSchema($request, true)['component']);
        $this->assertTrue($table->toSchema($request, true)['default']);

        $listSchema = $list->toSchema($request, false);
        $this->assertSame('list', $listSchema['key']);
        $this->assertSame('tabula:view-list', $listSchema['component']);
        $this->assertSame(['status', 'priority'], $listSchema['props']['badge_columns']);

        $splitSchema = $split->toSchema($request, false);
        $this->assertSame('split', $splitSchema['key']);
        $this->assertSame('tabula:view-split', $splitSchema['component']);
        $this->assertSame('420px', $splitSchema['props']['list_width']);

        $gridSchema = $grid->toSchema($request, false);
        $this->assertSame('tabula:view-grid', $gridSchema['component']);
        $this->assertSame(['sm' => 1, 'md' => 2, 'lg' => 4], $gridSchema['props']['columns']);
        $this->assertSame('cover_url', $gridSchema['props']['cover_column']);

        $kanbanSchema = $kanban->toSchema($request, false);
        $this->assertSame('tabula:view-kanban', $kanbanSchema['component']);
        $this->assertSame('status', $kanbanSchema['props']['group_by']);
        $this->assertSame('Queued', $kanbanSchema['props']['columns'][0]['label']);
        $this->assertSame('warning', $kanbanSchema['props']['columns'][0]['tone']);
        $this->assertSame('sum', $kanbanSchema['props']['subtotal_aggregate']);
        $this->assertTrue($kanbanSchema['props']['can_move']);

        $calSchema = $calendar->toSchema($request, false);
        $this->assertSame('tabula:view-calendar', $calSchema['component']);
        $this->assertSame('week', $calSchema['props']['default_granularity']);
        $this->assertTrue($calSchema['props']['can_reschedule']);

        $tlSchema = $timeline->toSchema($request, false);
        $this->assertSame('tabula:view-timeline', $tlSchema['component']);
        $this->assertSame('week', $tlSchema['props']['group_bucket']);
        $this->assertSame('horizontal', $tlSchema['props']['orientation']);

        $mapSchema = $map->toSchema($request, false);
        $this->assertSame('tabula:view-map', $mapSchema['component']);
        $this->assertSame(['order_number', 'status'], $mapSchema['props']['popup_detail']);
        $this->assertFalse($mapSchema['props']['cluster']);
        $this->assertTrue($mapSchema['props']['viewport_filtering']);

        $customSchema = $custom->toSchema($request, false);
        $this->assertSame('heatmap', $customSchema['key']);
        $this->assertSame('Revenue Heatmap', $customSchema['label']);
        $this->assertSame('flame', $customSchema['icon']);
        $this->assertSame('app:orders-heatmap-view', $customSchema['component']);
        $this->assertSame(['metric' => 'amount_cents'], $customSchema['props']);
    }

    public function test_view_mode_authorization_allowlist_tab_binding_and_modify_query(): void
    {
        Order::create(['order_number' => 'ORD-A', 'status' => 'pending', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-B', 'status' => 'completed', 'amount_cents' => 200]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status'),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')->default(),
                    TableTab::make('board', 'Board')->viewMode('kanban'),
                ];
            }

            public function viewModes(): array
            {
                return [
                    TableView::make(),
                    GridView::make()->default(),
                    KanbanView::make()->groupBy('status'),
                    CustomViewMode::make('secret_heat', 'Secret Heatmap')
                        ->authorize(static fn (Request $req): bool => $req->boolean('allow_secret'))
                        ->modifyQueryUsing(static function ($context): void {
                            $context->query()?->where('status', 'completed');
                        }),
                ];
            }
        };

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();

        // Default resolves to GridView (->default()) when no ?mode= or tab viewMode is active.
        $defaultState = $validator->validate($table, $config, Request::create('/orders'));
        $this->assertSame('grid', $defaultState->mode);

        // Tab binding resolves to tab viewMode('kanban') when ?tab=board and kanban is authorized.
        $tabState = $validator->validate($table, $config, Request::create('/orders', 'GET', ['tab' => 'board']));
        $this->assertSame('kanban', $tabState->mode);

        // Authorized custom mode executes modifyQueryUsing().
        $secretReq = Request::create('/orders', 'GET', ['mode' => 'secret_heat', 'allow_secret' => '1']);
        $secretState = $validator->validate($table, $config, $secretReq);
        $this->assertSame('secret_heat', $secretState->mode);
        $exec = $engine->execute($table, $config, $secretState, $secretReq);
        $this->assertCount(1, $exec->result->rows);
        $this->assertSame('ORD-B', $exec->result->rows->first()->order_number);

        // Unauthorized mode is rejected by API validator (422 ValidationException).
        $this->expectException(ValidationException::class);
        $validator->validate($table, $config, Request::create('/orders', 'GET', ['mode' => 'secret_heat']));
    }

    public function test_date_bucket_enum_generates_driver_sql_and_formats_labels(): void
    {
        $sqliteQuarter = DateBucket::Quarter->sqlExpression('sqlite', '"ordered_at"');
        $pgsqlWeek = DateBucket::Week->sqlExpression('pgsql', '"ordered_at"');
        $mysqlMonth = DateBucket::Month->sqlExpression('mysql', '`ordered_at`');

        $this->assertStringContainsString('CASE WHEN "ordered_at" IS NULL THEN NULL', $sqliteQuarter);
        $this->assertStringContainsString('TO_CHAR', $pgsqlWeek);
        $this->assertStringContainsString('DATE_FORMAT', $mysqlMonth);

        $date = CarbonImmutable::parse('2026-11-15 10:00:00', 'UTC');
        $this->assertSame('2026-Q4', DateBucket::Quarter->formatKey($date));
        $this->assertSame('Q4 2026', DateBucket::Quarter->formatLabel('2026-Q4'));
        $this->assertSame('Nov 2026', DateBucket::Month->formatLabel('2026-11'));
    }

    public function test_calendar_execute_reschedule_dispatches_three_param_end_date_vs_request_accurately(): void
    {
        $order = Order::create(['order_number' => 'CAL-3P', 'status' => 'pending']);
        $request = Request::create('/orders/set', 'POST');

        // 1. 3-param handler expecting ?string $endDate receives null when end_date is omitted.
        $capturedEnd = 'sentinel';
        $calNullableEnd = CalendarView::make()
            ->dateColumn('ordered_at')
            ->onReschedule(static function (Order $o, string $date, ?string $endDate) use (&$capturedEnd): ComponentInteractionResult {
                $capturedEnd = $endDate;

                return ComponentInteractionResult::updated($o);
            });
        $calNullableEnd->executeReschedule($order, '2026-12-01', null, $request);
        $this->assertNull($capturedEnd);

        $calNullableEnd->executeReschedule($order, '2026-12-01', '2026-12-05', $request);
        $this->assertSame('2026-12-05', $capturedEnd);

        // 2. 3-param handler expecting Request receives $request even when end_date is provided.
        $capturedRequest = null;
        $calWithRequest = CalendarView::make()
            ->dateColumn('ordered_at')
            ->onReschedule(static function (Order $o, string $date, Request $req) use (&$capturedRequest): ComponentInteractionResult {
                $capturedRequest = $req;

                return ComponentInteractionResult::updated($o);
            });
        $calWithRequest->executeReschedule($order, '2026-12-01', '2026-12-05', $request);
        $this->assertSame($request, $capturedRequest);

        // 3. 4-param handler receives null endDate and $request when end_date is omitted.
        $capturedFour = [];
        $calFourParams = CalendarView::make()
            ->dateColumn('ordered_at')
            ->onReschedule(static function (Order $o, string $date, ?string $endDate, Request $req) use (&$capturedFour): ComponentInteractionResult {
                $capturedFour = [$date, $endDate, $req];

                return ComponentInteractionResult::updated($o);
            });
        $calFourParams->executeReschedule($order, '2026-12-02', null, $request);
        $this->assertSame(['2026-12-02', null, $request], $capturedFour);
    }

    public function test_grid_view_items_per_row_and_rows_per_page_configuration_and_schema_serialization(): void
    {
        $request = Request::create('/orders', 'GET');
        $defaultConfig = TableConfig::make();

        $this->assertSame(50, $defaultConfig->getMaxPerPage());
        $this->assertSame(100, TableConfig::make()->maxPerPage(100)->getMaxPerPage());
        $this->assertSame(20, TableConfig::make()->perPageOptions([10, 20])->defaultPerPage(10)->getMaxPerPage());
        $this->assertSame(30, TableConfig::make()->perPageOptions([10, 20])->defaultPerPage(30)->getMaxPerPage());

        $configured = GridView::make()
            ->itemsPerRow(4)
            ->rowsPerPageOptions([5, 2, 3, 2])
            ->defaultRowsPerPage(3);

        $configuredSchema = $configured->toSchema($request, false, config: $defaultConfig);
        $this->assertSame(4, $configuredSchema['props']['items_per_row']);
        $this->assertSame(['sm' => 1, 'md' => 2, 'lg' => 4], $configuredSchema['props']['columns']);
        $this->assertSame([2, 3, 5], $configuredSchema['props']['rows_per_page_options']);
        $this->assertSame(3, $configuredSchema['props']['default_rows_per_page']);

        // Clamping itemsPerRow to 1..6 and responsive overrides.
        $clampedLow = GridView::make()->itemsPerRow(0);
        $this->assertSame(1, $clampedLow->getItemsPerRow());
        $this->assertSame(['sm' => 1, 'md' => 1, 'lg' => 1], $clampedLow->schemaProps($request)['columns']);

        $clampedHigh = GridView::make()->itemsPerRow(9);
        $this->assertSame(6, $clampedHigh->getItemsPerRow());
        $this->assertSame(['sm' => 1, 'md' => 2, 'lg' => 6], $clampedHigh->schemaProps($request)['columns']);

        $customBreakpoints = GridView::make()->itemsPerRow(5, sm: 2, md: 3, lg: 5);
        $this->assertSame(5, $customBreakpoints->getItemsPerRow());
        $this->assertSame(['sm' => 2, 'md' => 3, 'lg' => 5], $customBreakpoints->schemaProps($request)['columns']);

        // columns() clamps 1..6 and synchronizes itemsPerRow from lg.
        $viaColumns = GridView::make()->columns(sm: 0, md: 8, lg: 5);
        $this->assertSame(5, $viaColumns->getItemsPerRow());
        $this->assertSame(['sm' => 1, 'md' => 6, 'lg' => 5], $viaColumns->schemaProps($request)['columns']);

        // Filtering by maxPerPage, merging defaultRowsPerPage, tie-breaking smaller, and [1] fallback.
        $gridThree = GridView::make()->itemsPerRow(3);
        $this->assertSame([2, 3, 4, 6], $gridThree->getRowsPerPageOptions($defaultConfig));
        $this->assertSame(3, $gridThree->getDefaultRowsPerPage($defaultConfig));

        $tightConfig = TableConfig::make()->perPageOptions([5, 10])->defaultPerPage(10);
        $this->assertSame([2, 3], $gridThree->getRowsPerPageOptions($tightConfig));
        $this->assertSame(3, $gridThree->getDefaultRowsPerPage($tightConfig));

        $tinyConfig = TableConfig::make()->perPageOptions([4])->defaultPerPage(4);
        $this->assertSame([1], GridView::make()->itemsPerRow(6)->getRowsPerPageOptions($tinyConfig));

        // Tie on distance to target (10 / 2 = 5 -> tie between 4 and 6) prefers smaller (4).
        $gridTwo = GridView::make()->itemsPerRow(2);
        $this->assertSame(4, $gridTwo->getDefaultRowsPerPage($defaultConfig));

        // Explicit defaultRowsPerPage without explicit rowsPerPageOptions merges into defaults.
        $mergedDefault = GridView::make()->itemsPerRow(3)->defaultRowsPerPage(5);
        $this->assertSame([2, 3, 4, 5, 6], $mergedDefault->getRowsPerPageOptions($defaultConfig));
        $this->assertSame(5, $mergedDefault->getDefaultRowsPerPage($defaultConfig));

        // Empty array resets explicit rowsPerPageOptions back to defaults.
        $resetOptions = GridView::make()->itemsPerRow(3)->rowsPerPageOptions([2, 5])->rowsPerPageOptions([]);
        $this->assertSame([2, 3, 4, 6], $resetOptions->getRowsPerPageOptions($defaultConfig));

        // Explicit maxPerPage caps explicit rowsPerPageOptions and clamps defaultRowsPerPage to valid options.
        $cappedConfig = TableConfig::make()->maxPerPage(12);
        $cappedGrid = GridView::make()->itemsPerRow(4)->rowsPerPageOptions([2, 3, 5])->defaultRowsPerPage(5);
        $this->assertSame([2, 3], $cappedGrid->getRowsPerPageOptions($cappedConfig));
        $this->assertSame(3, $cappedGrid->getDefaultRowsPerPage($cappedConfig));
        $this->assertSame([8, 12], $cappedGrid->getAllowedPerPageOptions($cappedConfig));
        $this->assertSame(12, $cappedGrid->getDefaultPerPage($cappedConfig));
    }
}
