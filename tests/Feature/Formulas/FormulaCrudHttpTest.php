<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Formulas;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FormulaCrudHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_formula_columns_table.php.stub';
        $migration->up();

        $alpha = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        Order::create(['team_id' => $alpha->id, 'order_number' => 'A-100', 'status' => 'paid', 'amount_cents' => 8500]);
        Order::create(['team_id' => $beta->id, 'order_number' => 'B-200', 'status' => 'paid', 'amount_cents' => 5000]);

        config()->set('tabula.preferences.drivers.database.scope_resolver', static function (Request $request): ?string {
            return $request->header('X-Tenant-Id');
        });
    }

    public function test_enforces_authorization_precognition_live_validation_crud_and_caps(): void
    {
        $table = new class extends AbstractTable
        {
            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                $tenant = request()->header('X-Tenant-Id');

                return $tenant === 'tenant-a'
                    ? Order::query()->where('order_number', 'A-100')
                    : Order::query()->where('order_number', 'B-200');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->formulaColumns(static fn (FormulaColumnsConfig $fc) => $fc
                    ->provider(DatabaseFormulaColumnProvider::class)
                    ->authorizeManage(static fn (Request $r): bool => $r->header('X-Allow-Manage') === '1')
                    ->allowSqlCompilation(true)
                    ->maxColumns(2));
            }
        };

        Route::table('/crud-orders', $table::class)->name('crud.orders');

        // 1. Unauthorized user cannot manage formulas and schema omits formula capability + block
        $unauthGet = $this->getJson('/crud-orders?include=schema', ['X-Tenant-Id' => 'tenant-a']);
        $unauthGet->assertOk();
        $this->assertArrayNotHasKey('formula_columns_manage', $unauthGet->json('schema.capabilities'));
        $this->assertArrayNotHasKey('formulas', $unauthGet->json('schema'));

        $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Blocked',
            'expression' => 'amount_cents * 2',
            'format' => 'number',
        ], ['X-Tenant-Id' => 'tenant-a'])->assertForbidden();

        // 2. Authorized schema exposes capabilities + functions + referenceable columns
        $authHeaders = ['X-Tenant-Id' => 'tenant-a', 'X-Allow-Manage' => '1'];
        $authGet = $this->getJson('/crud-orders?include=schema', $authHeaders);
        $authGet->assertOk()
            ->assertJsonPath('schema.capabilities.formula_columns_manage', true)
            ->assertJsonPath('schema.formulas.max_columns', 2);
        $initialHash = $authGet->json('schema_hash');

        // 3. validate_formula returns preview on valid formula and diagnostics on invalid formula
        $validPreview = $this->postJson('/crud-orders/set', [
            'operation' => 'validate_formula',
            'expression' => 'ROUND(amount_cents / 100, 1)',
            'format' => 'number',
            'decimals' => 1,
            'suffix' => '%',
        ], $authHeaders);
        $validPreview->assertOk()
            ->assertJsonPath('valid', true)
            ->assertJsonPath('sql_compilable', true)
            ->assertJsonPath('preview_value', 85)
            ->assertJsonPath('preview_formatted', '85.0%');

        $invalidPreview = $this->postJson('/crud-orders/set', [
            'operation' => 'validate_formula',
            'expression' => 'system("id")',
            'format' => 'number',
        ], $authHeaders);
        $invalidPreview->assertOk()
            ->assertJsonPath('valid', false)
            ->assertJsonPath('diagnostic.code', 'unknown_function');

        // 4. Precognition invalid -> 422 with formula_diagnostic; Precognition valid -> 204 without DB insert
        $precogHeaders = array_merge($authHeaders, ['Precognition' => 'true']);
        $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Bad',
            'expression' => 'unknown_col + 1',
            'format' => 'number',
        ], $precogHeaders)->assertStatus(422)
            ->assertJsonPath('formula_diagnostic.code', 'disallowed_column');

        $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Good Margin',
            'expression' => 'amount_cents * 0.5',
            'format' => 'number',
        ], $precogHeaders)->assertNoContent()
            ->assertHeader('Precognition-Success', 'true');
        $this->assertSame(0, DB::table('tabula_formula_columns')->count());

        // 5. Real save creates formula, changes schema_hash, and evaluates on subsequent GET
        $saveRes = $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'key' => 'formula_half_amount',
            'label' => 'Half Amount',
            'expression' => 'amount_cents * 0.5',
            'format' => 'number',
            'decimals' => 0,
            'sql_sortable' => true,
        ], $authHeaders);
        $saveRes->assertOk()
            ->assertJsonPath('formula.key', 'formula_half_amount');
        $formulaId = $saveRes->json('formula.id');
        $this->assertNotSame($initialHash, $saveRes->json('schema_hash'));

        $afterSave = $this->getJson('/crud-orders?include=schema,rows', $authHeaders);
        $afterSave->assertOk()
            ->assertJsonPath('data.0.cells.formula_half_amount', 4250);

        // 6. Static column key collision returns 422
        $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'key' => 'order_number',
            'label' => 'Hijack',
            'expression' => 'amount_cents',
            'format' => 'number',
        ], $authHeaders)->assertStatus(422);

        // 7. Save 2nd formula hits cap=2, 3rd returns 422
        $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Double Amount',
            'expression' => 'amount_cents * 2',
            'format' => 'number',
        ], $authHeaders)->assertOk();

        $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Third Formula',
            'expression' => 'amount_cents * 3',
            'format' => 'number',
        ], $authHeaders)->assertStatus(422);

        // 8. Cross-tenant update returns 404
        $tenantBHeaders = ['X-Tenant-Id' => 'tenant-b', 'X-Allow-Manage' => '1'];
        $this->postJson('/crud-orders/set', [
            'operation' => 'update_formula_column',
            'formula_id' => $formulaId,
            'label' => 'Stolen',
            'expression' => '1',
            'format' => 'number',
        ], $tenantBHeaders)->assertNotFound();

        // 9. Update succeeds for owning tenant and recalculates values
        $this->postJson('/crud-orders/set', [
            'operation' => 'update_formula_column',
            'formula_id' => $formulaId,
            'label' => 'Quarter Amount',
            'expression' => 'amount_cents * 0.25',
            'format' => 'number',
            'decimals' => 0,
            'sql_sortable' => false,
        ], $authHeaders)->assertOk()
            ->assertJsonPath('formula.label', 'Quarter Amount');

        $afterUpdate = $this->getJson('/crud-orders?include=schema,rows', $authHeaders);
        $this->assertEquals(2125, $afterUpdate->json('data.0.cells.formula_half_amount'));

        // 10. Delete removes formula from schema & cells
        $this->postJson('/crud-orders/set', [
            'operation' => 'delete_formula_column',
            'formula_id' => $formulaId,
        ], $authHeaders)->assertOk();

        $afterDelete = $this->getJson('/crud-orders?include=schema,rows', $authHeaders);
        $this->assertArrayNotHasKey('formula_half_amount', $afterDelete->json('data.0.cells'));

        // 11. Multi-argument / nested MIN/MAX with sql_sortable=true never triggers 500 Stored DoS on SQLite
        $nestedSave = $this->postJson('/crud-orders/set', [
            'operation' => 'save_formula_column',
            'key' => 'formula_min_nested',
            'label' => 'Min Nested',
            'expression' => 'MIN(MIN(1, 2, 3, 4), 2, 3, 4)',
            'format' => 'number',
            'decimals' => 0,
            'sql_sortable' => true,
        ], $authHeaders);
        $nestedSave->assertOk()
            ->assertJsonPath('formula.sql_sortable', false);

        // Even if DB row forces sql_sortable=true, GET must fall back cleanly instead of throwing HTTP 500
        DB::table('tabula_formula_columns')
            ->where('id', $nestedSave->json('formula.id'))
            ->update(['sql_sortable' => true]);
        DatabaseFormulaColumnProvider::flushRequestCache();
        DatabaseFormulaColumnProvider::invalidate($table->name(), 'tenant-a');
        TableBuilder::flushRequestCache();

        $afterNestedGet = $this->getJson('/crud-orders?include=schema,rows', $authHeaders);
        $afterNestedGet->assertOk();
        $this->assertEquals(1, $afterNestedGet->json('data.0.cells.formula_min_nested'));
    }
}
