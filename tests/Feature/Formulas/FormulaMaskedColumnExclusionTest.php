<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Formulas;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FormulaMaskedColumnExclusionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_formula_columns_table.php.stub';
        $migration->up();

        Order::create([
            'order_number' => 'ORD-SEC-1',
            'status' => 'paid',
            'amount_cents' => 4200,
            'internal_secret' => 'SECRET-XYZ-999',
        ]);
    }

    public function test_excludes_masked_and_hidden_columns_from_references_validation_gets_exports_and_embeds(): void
    {
        $table = new class extends AbstractTable
        {
            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    NumberColumn::make('hidden_margin', 'Hidden Margin')->attribute('amount_cents')->visible(fn (): bool => false),
                    NumberColumn::make('amount_cents', 'Amount'),
                    // Static formula referencing hidden column must fail closed at runtime
                    FormulaColumn::make('leaky_static', 'Leaky Static')
                        ->expression('hidden_margin * 2')
                        ->formatNumber(decimals: 0)
                        ->summarize(Sum::make('sum_leaky', 'Sum Leaky')),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->publicEmbed(true)
                    ->formulaColumns(static fn (FormulaColumnsConfig $fc) => $fc
                        ->provider(new DatabaseFormulaColumnProvider(requireTenantScope: false))
                        ->requireTenantScope(false)
                        ->authorizeManage(true));
            }

            public function export(): ?ExportConfig
            {
                return ExportConfig::make()->formats(['csv'])->authorize(true);
            }
        };

        Route::table('/sec-orders', $table::class)->name('sec.orders');

        // Persist a formula in DB that references the masked MaskedTextCell column (simulating stale DB row after column became masked)
        DB::table('tabula_formula_columns')->insert([
            'id' => '01JFORMULAEXFIL00000000001',
            'table_name' => $table->name(),
            'tenant_scope' => null,
            'is_shared' => true,
            'key' => 'formula_leak_ssn',
            'label' => 'Leak Secret',
            'expression' => "CONCAT(internal_secret, '')",
            'format' => 'text',
            'sql_sortable' => false,
            'position' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. GET omits masked/hidden columns from schema.formulas.referenceable_columns and omits leaky formulas completely
        $getRes = $this->getJson('/sec-orders?include=schema,rows,summaries');
        $getRes->assertOk();
        $payload = $getRes->json();

        $refKeys = array_column($payload['schema']['formulas']['referenceable_columns'], 'key');
        $this->assertSame(['order_number', 'amount_cents'], $refKeys);

        $colKeys = array_column($payload['schema']['columns'], 'key');
        $this->assertNotContains('formula_leak_ssn', $colKeys);
        $this->assertNotContains('leaky_static', $colKeys);
        $this->assertArrayNotHasKey('formula_leak_ssn', $payload['data'][0]['cells']);
        $this->assertArrayNotHasKey('leaky_static', $payload['data'][0]['cells']);
        $this->assertArrayNotHasKey('leaky_static', $payload['summaries']);

        // 2. Attempting to save a formula referencing MaskedTextCell or hidden column fails with HTTP 422
        $saveMasked = $this->postJson('/sec-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Exfil Secret',
            'expression' => "CONCAT(internal_secret, '')",
            'format' => 'text',
        ]);
        $saveMasked->assertStatus(422)
            ->assertJsonPath('formula_diagnostic.code', 'disallowed_column');

        $saveHidden = $this->postJson('/sec-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Exfil Hidden',
            'expression' => 'IF(hidden_margin > 10, 1, 0)',
            'format' => 'number',
        ]);
        $saveHidden->assertStatus(422)
            ->assertJsonPath('formula_diagnostic.code', 'disallowed_column');

        // 3. ExportRunner excludes fail-closed formulas too
        $exportRequest = Request::create('/sec-orders/export');
        $exportBuilder = TableBuilder::resolve($table, $table->resolveConfig(), $exportRequest);
        $exportCols = ExportRunner::resolveColumns($exportBuilder, $table->resolveConfig(), $exportRequest, null, $table->export());
        $exportColKeys = array_map(static fn ($col): string => $col->getKey(), $exportCols);
        $this->assertNotContains('formula_leak_ssn', $exportColKeys);
        $this->assertNotContains('leaky_static', $exportColKeys);

        // 4. Embed stripping strips schema.formulas and forces formula_columns_manage = false
        $embedRequest = Request::create('/sec-orders/embed');
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $state = new TableQueryState;
        $execution = $engine->execute($table, $table->resolveConfig(), $state, $embedRequest, ['endpoint' => 'embed']);
        $serialized = $serializer->serialize($table, $table->resolveConfig(), $state, $execution, $embedRequest);
        $stripped = $serializer->stripPayloadForEmbed($serialized, $table, $table->resolveConfig(), $embedRequest);

        $this->assertFalse($stripped['schema']['capabilities']['formula_columns_manage']);
        $this->assertArrayNotHasKey('formulas', $stripped['schema']);
    }
}
