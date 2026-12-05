<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\HeaderAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Filters\SelectFilter;
use Tabula\Summaries\Sum;
use Tabula\Tabs\TableTab;
use Tabula\Testing\InteractsWithTables;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class InteractsWithTablesTest extends TestCase
{
    use InteractsWithTables;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_interacts_with_tables_exercises_both_unmounted_and_mounted_tables_fluently(): void
    {
        $orderA = Order::create(['order_number' => 'ORD-TEST-1', 'status' => 'pending', 'amount_cents' => 1000, 'notes' => 'alpha']);
        $orderB = Order::create(['order_number' => 'ORD-TEST-2', 'status' => 'pending', 'amount_cents' => 2500, 'notes' => 'beta']);
        $orderC = Order::create(['order_number' => 'ORD-TEST-3', 'status' => 'completed', 'amount_cents' => 4000, 'notes' => 'gamma']);

        $this->actingAs(new GenericUser(['id' => 77]));

        // Works even BEFORE any Route::table() registration (unmounted mode).
        $this->table(HelperOrdersTable::class)
            ->tab('pending')
            ->sort('amount_cents', 'desc')
            ->get()
            ->assertOk()
            ->assertRowCount(2)
            ->assertTotalCount(2)
            ->assertFirstRowHas('order_number', 'ORD-TEST-2')
            ->assertTabCount('pending', 2)
            ->assertTabCount('completed', 1)
            ->assertSummaryEquals('amount_cents', 'sum', 3500);

        // Export serialized payload JSON directly for Vitest / Playwright reuse.
        $json = $this->table(HelperOrdersTable::class)->payload()->toJson();
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $decoded['contract_version']);
        $this->assertCount(3, $decoded['data']);

        // Now mount Route::table() and run the full fluent suite over real HTTP routes!
        Route::table('/helper-orders', HelperOrdersTable::class)->name('helper.orders');

        $this->table(HelperOrdersTable::class)
            ->filter('status', 'completed')
            ->get()
            ->assertOk()
            ->assertRowCount(1)
            ->assertRowContains('order_number', 'ORD-TEST-3')
            ->assertRowMissing('order_number', 'ORD-TEST-1');

        // Auto-encodes models into tb1_... row keys on bulkAction, rowAction, interact, and rowDetails!
        $this->table(HelperOrdersTable::class)
            ->bulkAction('mark_completed', rows: [$orderA, $orderB])
            ->assertActionSucceeded('Updated 2 orders.');

        $this->assertSame('completed', $orderA->fresh()->status);
        $this->assertSame('completed', $orderB->fresh()->status);

        $this->table(HelperOrdersTable::class)
            ->rowAction('bump_amount', $orderA, ['bonus' => 500])
            ->assertActionSucceeded('Bumped');
        $this->assertSame(1500, $orderA->fresh()->amount_cents);

        $this->table(HelperOrdersTable::class)
            ->headerAction('ping')
            ->assertActionSucceeded('Pong');

        $this->table(HelperOrdersTable::class)
            ->interact($orderC, 'notes', 'update', ['value' => 'updated via helper'])
            ->assertOk()
            ->assertJsonPath('row.cells.notes', 'updated via helper');

        $this->table(HelperOrdersTable::class)
            ->rowDetails($orderA)
            ->assertOk()
            ->assertJsonPath('heading', 'Detail ORD-TEST-1');

        $this->table(HelperOrdersTable::class)
            ->filterOptions('status', 'comp')
            ->assertOk()
            ->assertJsonPath('options.0.value', 'completed');
    }
}

final class HelperOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->sortable()->summarize(Sum::make()),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->optionsFromQuery()->searchable(),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
            TableTab::make('completed', 'Completed')->matchesValue('status', 'completed'),
        ];
    }

    public function headerActions(): array
    {
        return [
            HeaderAction::make('ping')->handle(static fn (): ActionResult => ActionResult::success('Pong')),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('bump_amount')
                ->fields([ActionField::number('bonus', 'Bonus')])
                ->handle(static function (Order $row, array $input): ActionResult {
                    $row->increment('amount_cents', (int) ($input['bonus'] ?? 100));

                    return ActionResult::success('Bumped')->refreshRow($row->fresh() ?? $row);
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('mark_completed')->handle(static function ($rows): ActionResult {
                $count = 0;

                foreach ($rows as $order) {
                    $order->update(['status' => 'completed']);
                    $count++;
                }

                return ActionResult::success("Updated {$count} orders.");
            }),
        ];
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, Order $order): void {
            $detail->heading("Detail {$order->order_number}");
        });
    }
}
