<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\BulkAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePrefill;
use Tabula\TableConfig;
use Tabula\Testing\InteractsWithTables;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;

final class TablePrefillHttpTest extends TestCase
{
    use InteractsWithTables;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_route_prefill_on_mode_b_inertia_initial_load_and_not_on_data_refresh_or_unauthorized(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-P1', 'status' => 'pending', 'currency' => 'USD', 'notes' => 'orig-1', 'is_priority' => false]);
        $o2 = Order::create(['order_number' => 'ORD-P2', 'status' => 'completed', 'currency' => 'USD', 'notes' => 'orig-2', 'is_priority' => true]);

        PrefillHttpOrdersTable::$routeClosureInvocations = 0;

        Route::table('/prefill-page-orders', PrefillHttpOrdersTable::class)
            ->name('prefill.page')
            ->withPage('Orders/Index')
            ->prefill(static function (Request $request) use ($o1): TablePrefill {
                PrefillHttpOrdersTable::$routeClosureInvocations++;

                return TablePrefill::make()
                    ->withFilters(['status' => 'pending'])
                    ->withRows(new Collection([$o1]), total: 1)
                    ->withSelectedRows([$o1])
                    ->withQuickCreateValues(['order_number' => 'ORD-QC', 'status' => 'pending'])
                    ->withDraftEdits([$o1->id => ['notes' => 'Rush shipping']]);
            });

        // 1. Unauthorized request returns 403 BEFORE route prefill closure is invoked!
        $this->get('/prefill-page-orders?deny=1', ['X-Inertia' => 'true'])
            ->assertStatus(403);
        $this->assertSame(0, PrefillHttpOrdersTable::$routeClosureInvocations);

        // 2. Authorized Mode B Inertia page visit evaluates route prefill, skips SQL rows, and emits dynamic.prefill!
        DB::enableQueryLog();
        DB::flushQueryLog();

        $pageResponse = $this->get('/prefill-page-orders', ['X-Inertia' => 'true']);
        $queries = DB::getQueryLog();

        $pageResponse->assertOk()
            ->assertJsonPath('component', 'Orders/Index')
            ->assertJsonPath('props.prefill_http_ordersTable.state.filters.status', 'pending')
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.rows_prefilled', true)
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.selection_cohort.status', 'pending')
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.selection_cohort.currency', 'USD')
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.quick_create.order_number', 'ORD-QC')
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.draft_edits.0.column', 'notes')
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.draft_edits.0.interaction', 'update')
            ->assertJsonPath('props.prefill_http_ordersTable.dynamic.prefill.draft_edits.0.value', 'Rush shipping')
            ->assertJsonCount(1, 'props.prefill_http_ordersTable.data');

        $this->assertSame([], $queries);
        $this->assertSame(1, PrefillHttpOrdersTable::$routeClosureInvocations);

        $rowKey = (string) $pageResponse->json('props.prefill_http_ordersTable.data.0._key');
        $this->assertSame([$rowKey], $pageResponse->json('props.prefill_http_ordersTable.dynamic.prefill.selected_keys'));
        $this->assertSame($rowKey, $pageResponse->json('props.prefill_http_ordersTable.dynamic.prefill.draft_edits.0.row_key'));

        // 3. Explicit URL query param overrides/merges cleanly on Mode B page load.
        $filteredPage = $this->get('/prefill-page-orders?filters[currency]=USD&per_page=25', ['X-Inertia' => 'true'])->assertOk();
        $this->assertSame('pending', $filteredPage->json('props.prefill_http_ordersTable.state.filters.status'));
        $this->assertSame('USD', $filteredPage->json('props.prefill_http_ordersTable.state.filters.currency'));
        $this->assertSame(25, $filteredPage->json('props.prefill_http_ordersTable.state.per_page'));

        // 4. Mode B /data refresh does NOT invoke route ->prefill() and queries DB normally (returns both orders!).
        $invocationsBeforeData = PrefillHttpOrdersTable::$routeClosureInvocations;
        $dataResponse = $this->getJson('/prefill-page-orders/data')->assertOk();
        $this->assertSame($invocationsBeforeData, PrefillHttpOrdersTable::$routeClosureInvocations);
        $this->assertNull($dataResponse->json('dynamic.prefill'));
        $this->assertCount(2, $dataResponse->json('data'));
        unset($o2);
    }

    public function test_route_prefill_on_mode_a_and_embed_stripping_and_pending_table_test_helpers(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-A1', 'status' => 'pending', 'currency' => 'USD', 'notes' => 'alpha', 'is_priority' => false]);
        $o2 = Order::create(['order_number' => 'ORD-A2', 'status' => 'completed', 'currency' => 'EUR', 'notes' => 'beta', 'is_priority' => true]);

        Route::table('/prefill-api-orders', PrefillHttpOrdersTable::class)
            ->name('prefill.api')
            ->prefill(
                TablePrefill::make()
                    ->withFilters(['status' => 'pending', 'unknown_stale' => 'ignore'])
                    ->withSort('secret_col', 'desc')
                    ->withSelectedRows([$o1])
                    ->withQuickCreateValues(['order_number' => 'NEW-A', 'bogus' => 'strip'])
                    ->withDraftEdits([['row' => $o1, 'column' => 'notes', 'value' => 'Updated A']]),
            );

        // Mode A GET applies route ->prefill(), strips stale/hidden prefill fields without 422, filters to pending!
        $apiRes = $this->getJson('/prefill-api-orders')->assertOk();
        $apiRes->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-A1')
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonPath('state.sort', [])
            ->assertJsonPath('dynamic.prefill.quick_create', ['order_number' => 'NEW-A'])
            ->assertJsonPath('dynamic.prefill.draft_edits.0.value', 'Updated A');

        // Explicit ?view= overrides route ->prefill() query state in Mode A.
        $this->getJson('/prefill-api-orders?view=preset:completed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-A2')
            ->assertJsonPath('state.filters.status', 'completed');

        // Invalid explicit URL params still fail with 422 on Mode A.
        $this->getJson('/prefill-api-orders?filters[bogus_url]=1')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filters.bogus_url']);

        // Signed public embed NEVER leaks selected_keys, quick_create, or draft_edits (even if subclass prefill configures them!).
        Route::table('/prefill-embed-orders', SubclassPrefillEmbedTable::class)->name('prefill.embed');
        $embedUrl = SubclassPrefillEmbedTable::signedEmbedUrl();
        $embedRes = $this->getJson($embedUrl)->assertOk();
        $this->assertNull($embedRes->json('dynamic.prefill'));

        // InteractsWithTables / PendingTableTest helpers work on BOTH mounted and unmounted tables!
        $this->actingAs(new GenericUser(['id' => 1]));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->table(PrefillHttpOrdersTable::class)
            ->withPrefill(TablePrefill::make()->withFilters(['status' => 'completed']))
            ->withRows(new Collection([$o2]), total: 1)
            ->withSelectedRows([$o2])
            ->withQuickCreateValues(['order_number' => 'TEST-QC'])
            ->withDraftEdits([$o2->id => ['notes' => 'Edited via test helper']])
            ->get()
            ->assertOk()
            ->assertRowCount(1)
            ->assertFirstRowHas('order_number', 'ORD-A2')
            ->assertJsonPath('dynamic.prefill.rows_prefilled', true)
            ->assertJsonPath('dynamic.prefill.quick_create.order_number', 'TEST-QC')
            ->assertJsonPath('dynamic.prefill.draft_edits.0.value', 'Edited via test helper');
        $this->assertSame([], DB::getQueryLog());

        $this->table(PrefillHttpOrdersTable::class)
            ->withRows(new Collection([$o1]))
            ->withSelectedRows([$o1])
            ->payload()
            ->assertRowCount(1)
            ->assertJsonPath('dynamic.prefill.rows_prefilled', true)
            ->assertJsonCount(1, 'dynamic.prefill.selected_keys');
    }
}

final class PrefillHttpOrdersTable extends AbstractTable
{
    public static int $routeClosureInvocations = 0;

    public function authorize(Request $request): bool
    {
        return ! $request->boolean('deny');
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('notes')->component(EditableTextCell::make()),
            BooleanColumn::make('is_priority')->component(ToggleCell::make()),
            TextColumn::make('secret_col')->sortable()->visible(false),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('completed')->filters(['status' => 'completed']),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([
            QuickCreateField::text('order_number')->required(),
            QuickCreateField::select('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed']),
        ]);
    }

    public function bulkActions(): array
    {
        return [BulkAction::make('archive')->handle(static fn () => null)];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(true)
            ->perPageOptions([10, 25, 50])
            ->selection(static fn (SelectionConfig $selection) => $selection->matchSelectedBy(['status', 'currency']));
    }
}

final class SubclassPrefillEmbedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([
            QuickCreateField::text('order_number'),
        ]);
    }

    public function prefill(Request $request): ?TablePrefill
    {
        $first = Order::query()->first();

        return TablePrefill::make()
            ->withSelectedRows($first !== null ? [$first] : [])
            ->withQuickCreateValues(['order_number' => 'SECRET-DRAFT'])
            ->withDraftEdits($first !== null ? [[
                'row' => $first,
                'column' => 'notes',
                'value' => 'Private Draft',
            ]] : []);
    }

    public function configure(TableConfig $config): void
    {
        $config->allowRowSelection(true)
            ->allowBatchCellEditing(true)
            ->publicEmbed(true);
    }
}
