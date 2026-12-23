<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BatchCellEditingGateAndSpreadsheetSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        config()->set('tabula.security.strict_batch_cell_editing_gate', false);
    }

    public function test_default_table_omits_spreadsheet_capabilities_and_batch_editing_schema(): void
    {
        Order::create(['order_number' => 'SP-1', 'notes' => 'Initial']);
        Route::table('/sp-default', SpreadsheetDefaultOrdersTable::class)->name('sp.default');

        $this->getJson('/sp-default')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.batch_cell_editing', false)
            ->assertJsonPath('schema.capabilities.range_selection', false)
            ->assertJsonPath('schema.capabilities.fill_handle', false)
            ->assertJsonPath('schema.capabilities.multi_cell_paste', false)
            ->assertJsonPath('schema.capabilities.find_replace', false)
            ->assertJsonPath('schema.capabilities.find_replace_edit', false)
            ->assertJsonMissingPath('schema.batch_editing');
    }

    public function test_allow_spreadsheet_editing_serializes_all_capabilities_and_batch_editing_schema(): void
    {
        Order::create(['order_number' => 'SP-2', 'notes' => 'Initial']);
        Route::table('/sp-full', SpreadsheetFullOrdersTable::class)->name('sp.full');
        Route::table('/sp-partial', SpreadsheetPartialOrdersTable::class)->name('sp.partial');

        $this->getJson('/sp-full')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.batch_cell_editing', true)
            ->assertJsonPath('schema.capabilities.range_selection', true)
            ->assertJsonPath('schema.capabilities.fill_handle', true)
            ->assertJsonPath('schema.capabilities.multi_cell_paste', true)
            ->assertJsonPath('schema.capabilities.find_replace', true)
            ->assertJsonPath('schema.capabilities.find_replace_edit', true)
            ->assertJsonPath('schema.batch_editing.max_changes_per_batch', 75)
            ->assertJsonPath('schema.batch_editing.transactional', false);

        // Partial configuration: range selection + find-only without batch editing disables fill/paste/replace-edit.
        $this->getJson('/sp-partial')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.batch_cell_editing', false)
            ->assertJsonPath('schema.capabilities.range_selection', true)
            ->assertJsonPath('schema.capabilities.fill_handle', false)
            ->assertJsonPath('schema.capabilities.multi_cell_paste', false)
            ->assertJsonPath('schema.capabilities.find_replace', true)
            ->assertJsonPath('schema.capabilities.find_replace_edit', false)
            ->assertJsonMissingPath('schema.batch_editing');
    }

    public function test_public_embed_strips_all_group_c_spreadsheet_and_batch_capabilities(): void
    {
        Order::create(['order_number' => 'SP-EMB', 'notes' => 'Public']);
        Route::table('/sp-full', SpreadsheetFullOrdersTable::class)->name('sp.full');

        $embedUrl = SpreadsheetFullOrdersTable::signedEmbedUrl(ttlMinutes: 15);
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.batch_cell_editing', false)
            ->assertJsonPath('schema.capabilities.range_selection', false)
            ->assertJsonPath('schema.capabilities.fill_handle', false)
            ->assertJsonPath('schema.capabilities.multi_cell_paste', false)
            ->assertJsonPath('schema.capabilities.find_replace', false)
            ->assertJsonPath('schema.capabilities.find_replace_edit', false)
            ->assertJsonPath('schema.capabilities.data_hygiene', false)
            ->assertJsonPath('schema.capabilities.duplicate_detection', false)
            ->assertJsonMissingPath('schema.batch_editing')
            ->assertJsonMissingPath('schema.hygiene')
            ->assertJsonMissingPath('dynamic.hygiene')
            ->assertJsonPath('endpoints.hygiene', null)
            ->assertJsonPath('endpoints.hygiene_scan', null)
            ->assertJsonPath('endpoints.hygiene_duplicate_dismiss', null);
    }

    public function test_batch_cell_editing_gate_honors_default_bc_strict_mode_and_explicit_disable(): void
    {
        $order = Order::create(['order_number' => 'GATE-1', 'notes' => 'Original']);

        Route::table('/sp-implicit', SpreadsheetDefaultOrdersTable::class)->name('sp.implicit');
        Route::table('/sp-explicit-off', SpreadsheetExplicitlyDisabledBatchTable::class)->name('sp.off');
        Route::table('/sp-explicit-on', SpreadsheetFullOrdersTable::class)->name('sp.on');

        $implicitRow = $this->getJson('/sp-implicit')->assertOk()->json('data.0');
        $offRow = $this->getJson('/sp-explicit-off')->assertOk()->json('data.0');
        $onRow = $this->getJson('/sp-explicit-on')->assertOk()->json('data.0');

        // 1. Default strict_batch_cell_editing_gate = false preserves 1.x BC for tables that omit allowBatchCellEditing().
        $this->assertFalse((bool) config('tabula.security.strict_batch_cell_editing_gate'));
        $this->postJson('/sp-implicit/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $implicitRow['_key'],
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Updated via BC'],
                    'version' => $implicitRow['_version'],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 1);
        $this->assertSame('Updated via BC', $order->fresh()->notes);

        // 2. Explicit allowBatchCellEditing(false) returns 403 ALWAYS, even when strict gate is false.
        $this->postJson('/sp-explicit-off/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $offRow['_key'],
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Must fail'],
                    'version' => $offRow['_version'],
                ],
            ],
        ])->assertStatus(403);
        $this->assertSame('Updated via BC', $order->fresh()->notes);

        // 3. When strict_batch_cell_editing_gate = true, implicit omission returns 403.
        config()->set('tabula.security.strict_batch_cell_editing_gate', true);
        $latestImplicitRow = $this->getJson('/sp-implicit')->assertOk()->json('data.0');
        $this->postJson('/sp-implicit/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $latestImplicitRow['_key'],
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Blocked by strict'],
                    'version' => $latestImplicitRow['_version'],
                ],
            ],
        ])->assertStatus(403);
        $this->assertSame('Updated via BC', $order->fresh()->notes);

        // 4. Explicit allowBatchCellEditing(true) / allowSpreadsheetEditing(true) succeeds under strict mode.
        $this->postJson('/sp-explicit-on/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $onRow['_key'],
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Allowed under strict'],
                    'version' => $latestImplicitRow['_version'],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 1);
        $this->assertSame('Allowed under strict', $order->fresh()->notes);
    }
}

final class SpreadsheetDefaultOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('notes')->component(EditableTextCell::make()),
        ];
    }
}

final class SpreadsheetExplicitlyDisabledBatchTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(false);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('notes')->component(EditableTextCell::make()),
        ];
    }
}

final class SpreadsheetPartialOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->allowRangeSelection(true)
            ->allowFindAndReplace(true, false);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('notes')->component(EditableTextCell::make()),
        ];
    }
}

final class SpreadsheetFullOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->allowSpreadsheetEditing(
            allow: true,
            fillHandle: true,
            multiCellPaste: true,
            findReplace: true,
            transactional: false,
            maxChangesPerBatch: 75,
        )->publicEmbed(true);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('notes')->component(EditableTextCell::make()),
        ];
    }
}
