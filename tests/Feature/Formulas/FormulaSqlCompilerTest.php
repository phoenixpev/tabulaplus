<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Formulas;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Columns\DateColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\NullsPosition;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Formulas\FormulaAst;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaReferenceContext;
use Tabula\Formulas\FormulaSqlCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FormulaSqlCompilerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_executes_parameterized_sql_formula_safely_with_divide_by_zero_returning_null(): void
    {
        Order::create([
            'order_number' => 'ORD-1',
            'status' => "'; DROP TABLE orders;--",
            'amount_cents' => 1000,
        ]);
        Order::create([
            'order_number' => 'ORD-2',
            'status' => 'paid',
            'amount_cents' => 0,
        ]);
        Order::create([
            'order_number' => 'ORD-3',
            'status' => 'paid',
            'amount_cents' => 2500,
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    TextColumn::make('status', 'Status'),
                    NumberColumn::make('amount_cents', 'Amount'),
                    FormulaColumn::make('sql_injection_check', 'Check')
                        ->expression('IF(status = "\'; DROP TABLE orders;--", 999, COALESCE(amount_cents, 0))')
                        ->formatNumber(decimals: 0)
                        ->compileToSql()
                        ->sortable()
                        ->summarize(Sum::make('total_check', 'Total Check')),
                    FormulaColumn::make('safe_div', 'Safe Div')
                        ->expression('1000 / amount_cents')
                        ->formatNumber(decimals: 2)
                        ->compileToSql()
                        ->sortable()
                        ->nulls(NullsPosition::Last),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([10])->defaultPerPage(10);
            }
        };

        $config = $table->resolveConfig();
        $engine = $this->app->make(TableQueryEngine::class);
        $state = new TableQueryState(
            sort: [new SortClause('safe_div', 'asc')],
        );

        $res = $engine->execute($table, $config, $state, Request::create('/orders'));

        // orders table MUST still exist and contain all 3 rows
        $this->assertTrue(Schema::hasTable('orders'));
        $this->assertSame(3, Order::query()->count());

        $orderedNumbers = $res->result->rows->pluck('order_number')->all();
        // safe_div: ORD-3 = 0.4, ORD-1 = 1.0, ORD-2 = NULL (last)
        $this->assertSame(['ORD-3', 'ORD-1', 'ORD-2'], $orderedNumbers);

        $rowsByNumber = $res->result->rows->keyBy('order_number');
        $this->assertEquals(999, $rowsByNumber['ORD-1']->sql_injection_check);
        $this->assertEquals(2500, $rowsByNumber['ORD-3']->sql_injection_check);
        $this->assertNull($rowsByNumber['ORD-2']->safe_div);

        // Filtered SQL summary uses compiled SQL + bound parameters cleanly
        $this->assertEquals(999 + 0 + 2500, $res->summaries['sql_injection_check'][0]['value']);
    }

    public function test_compiles_driver_specific_sql_and_rejects_non_compilable_sources(): void
    {
        $parser = new FormulaParser;
        $compiler = new FormulaSqlCompiler;

        $ctx = new FormulaReferenceContext(
            allowedColumns: [
                'revenue' => NumberColumn::make('revenue', 'Revenue'),
                'cost' => NumberColumn::make('cost', 'Cost'),
                'due_date' => DateColumn::make('due_date', 'Due'),
                'paid_date' => DateColumn::make('paid_date', 'Paid'),
                'closure_col' => NumberColumn::make('closure_col', 'Closure')->value(static fn (): int => 1),
                'rel_col' => TextColumn::make('rel_col', 'Customer')->attribute('customer.name'),
                'eav_col' => NumberColumn::make('eav_col', 'EAV')->meta(['custom_field_storage' => 'eav']),
            ],
            columnMetadata: [],
            metadataByKey: [
                'revenue' => ['key' => 'revenue', 'label' => 'Revenue', 'value_type' => 'number', 'sql_compilable' => true],
                'cost' => ['key' => 'cost', 'label' => 'Cost', 'value_type' => 'number', 'sql_compilable' => true],
                'due_date' => ['key' => 'due_date', 'label' => 'Due', 'value_type' => 'date', 'sql_compilable' => true],
                'paid_date' => ['key' => 'paid_date', 'label' => 'Paid', 'value_type' => 'date', 'sql_compilable' => true],
                'closure_col' => ['key' => 'closure_col', 'label' => 'Closure', 'value_type' => 'number', 'sql_compilable' => false],
                'rel_col' => ['key' => 'rel_col', 'label' => 'Customer', 'value_type' => 'text', 'sql_compilable' => false],
                'eav_col' => ['key' => 'eav_col', 'label' => 'EAV', 'value_type' => 'number', 'sql_compilable' => false],
            ],
        );

        // Non-compilable: CONCAT, closure column, dot-relation, EAV
        $this->assertFalse($compiler->canCompile($parser->parse("CONCAT('a', 'b')"), $ctx, 'sqlite'));
        $this->assertFalse($compiler->canCompile($parser->parse('closure_col + 1'), $ctx, 'sqlite'));
        $this->assertFalse($compiler->canCompile($parser->parse('UPPER(rel_col)'), $ctx, 'pgsql'));
        $this->assertFalse($compiler->canCompile($parser->parse('eav_col * 2'), $ctx, 'mysql'));

        $daysAst = $parser->parse('DAYS_BETWEEN(due_date, paid_date)');
        $roundAst = $parser->parse('ROUND(MIN(revenue, cost, 100), 2)');

        // SQLite compiled check
        $sqliteQuery = DB::table('orders');
        $this->assertSame('(julianday("paid_date") - julianday("due_date"))', $compiler->compile($daysAst, $ctx, $sqliteQuery)->sql);

        // Verify pgsql and mysql dialects compile cleanly with parameter bindings
        $pgsqlSql = $this->compileForDriver($compiler, $roundAst, $ctx, 'pgsql');
        $this->assertStringContainsString('::numeric', $pgsqlSql->sql);
        $this->assertStringContainsString('LEAST(', $pgsqlSql->sql);
        $this->assertSame([100, 2], $pgsqlSql->bindings);

        $mysqlDays = $this->compileForDriver($compiler, $daysAst, $ctx, 'mysql');
        $this->assertStringContainsString('DATEDIFF(', $mysqlDays->sql);
    }

    public function test_rejects_min_max_sql_amplification_on_non_pgsql_and_passes_columns_by_key_in_eloquent_summarize(): void
    {
        $parser = new FormulaParser;
        $compiler = new FormulaSqlCompiler;

        $ctx = new FormulaReferenceContext(
            allowedColumns: [
                'revenue' => NumberColumn::make('revenue', 'Revenue'),
                'cost' => NumberColumn::make('cost', 'Cost'),
            ],
            columnMetadata: [],
            metadataByKey: [
                'revenue' => ['key' => 'revenue', 'label' => 'Revenue', 'value_type' => 'number', 'sql_compilable' => true],
                'cost' => ['key' => 'cost', 'label' => 'Cost', 'value_type' => 'number', 'sql_compilable' => true],
            ],
        );

        $eightArgs = $parser->parse('MIN(1, 2, 3, 4, 5, 6, 7, 8)');
        $nestedMin = $parser->parse('MIN(MIN(1, 2, 3, 4), 2, 3, 4)');
        $deepNested = $parser->parse('MIN(MIN(MIN(MIN(MIN(MIN(1, 2), 3), 4), 5), 6), 7)');
        $heavyFourArg = $parser->parse('MIN(1+1+1+1+1+1+1+1+1+1+1+1+1+1+1, 2+2+2+2+2+2+2+2+2+2+2+2+2+2+2, 3, 4)');

        foreach (['sqlite', 'mysql', 'mariadb'] as $driver) {
            $this->assertFalse($compiler->canCompile($eightArgs, $ctx, $driver));
            $this->assertFalse($compiler->canCompile($nestedMin, $ctx, $driver));
            $this->assertFalse($compiler->canCompile($deepNested, $ctx, $driver));
            $this->assertFalse($compiler->canCompile($heavyFourArg, $ctx, $driver));
        }

        // PostgreSQL native LEAST()/GREATEST() supports O(n) multi-arg and nested MIN/MAX cleanly
        $this->assertTrue($compiler->canCompile($eightArgs, $ctx, 'pgsql'));
        $this->assertTrue($compiler->canCompile($nestedMin, $ctx, 'pgsql'));
        $pgsqlCompiled = $this->compileForDriver($compiler, $eightArgs, $ctx, 'pgsql');
        $this->assertSame(
            'LEAST(CAST(? AS numeric), CAST(? AS numeric), CAST(? AS numeric), CAST(? AS numeric), CAST(? AS numeric), CAST(? AS numeric), CAST(? AS numeric), CAST(? AS numeric))',
            $pgsqlCompiled->sql,
        );
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], $pgsqlCompiled->bindings);

        // EloquentDataSource::summarize() resolves FormulaColumn + JSON custom fields via $columnsByKey
        Order::create(['order_number' => 'ORD-S1', 'status' => 'paid', 'amount_cents' => 1000, 'metadata' => ['seat_count' => 4]]);
        Order::create(['order_number' => 'ORD-S2', 'status' => 'paid', 'amount_cents' => 2500, 'metadata' => ['seat_count' => 6]]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    NumberColumn::make('amount_cents', 'Amount'),
                    NumberColumn::make('cf_seats', 'Seats')->jsonPath('metadata->seat_count'),
                    FormulaColumn::make('net_amount', 'Net')
                        ->expression('amount_cents * 2')
                        ->compileToSql(),
                    FormulaColumn::make('php_only', 'PHP Only')
                        ->expression("CONCAT(order_number, '!')"),
                ];
            }
        };

        $config = $table->resolveConfig();
        $req = Request::create('/summarize');
        $builder = TableBuilder::resolve($table, $config, $req);
        $queryCtx = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState,
            request: $req,
            visibleColumns: $builder->columns(),
            visibleFilters: [],
        );

        $ds = new EloquentDataSource($table);
        $summary = $ds->summarize($queryCtx, [
            'net_total' => ['column' => 'net_amount', 'aggregate' => 'sum'],
            'seats_total' => ['column' => 'cf_seats', 'aggregate' => 'sum'],
            'php_skipped' => ['column' => 'php_only', 'aggregate' => 'sum'],
        ]);

        $this->assertEquals(7000, $summary['net_total']);
        $this->assertEquals(10, $summary['seats_total']);
        $this->assertNull($summary['php_skipped']);

        // FormulaColumn::compileForQuery() / applyFormulaSelect() gracefully catches FormulaSecurityException('non_sql_compilable')
        $longTableModel = new Order;
        $longTableModel->setTable(str_repeat('t', 250));
        $longQuery = $longTableModel->newQuery();
        $edgeFormula = FormulaColumn::make('edge_min', 'Edge Min')
            ->expression('MIN(amount_cents + amount_cents + amount_cents + amount_cents, amount_cents + amount_cents + amount_cents + amount_cents, amount_cents + amount_cents + amount_cents + amount_cents, amount_cents + amount_cents + amount_cents + amount_cents)')
            ->compileToSql();
        $edgeCtx = new FormulaReferenceContext(
            allowedColumns: ['amount_cents' => NumberColumn::make('amount_cents', 'Amount')],
            columnMetadata: [],
            metadataByKey: ['amount_cents' => ['key' => 'amount_cents', 'label' => 'Amount', 'value_type' => 'number', 'sql_compilable' => true]],
        );
        $edgeFormula->bindResolvedContext($req, $edgeCtx, accessible: true, sqlCompilable: true);
        $this->assertTrue($edgeFormula->canCompileForQuery($longQuery, $req));
        $this->assertNull($edgeFormula->compileForQuery($longQuery, $req));
        $edgeFormula->applyFormulaSelect($longQuery, $req);
        $this->assertFalse($edgeFormula->isSqlCompiledForRequest($req));
        $this->assertEquals(400, $edgeFormula->extractValue(['amount_cents' => 100]));
    }

    public function test_casts_numeric_literals_for_pgsql_in_arithmetic_if_and_min_max_and_accounts_for_complexity(): void
    {
        $parser = new FormulaParser;
        $compiler = new FormulaSqlCompiler;

        $ctx = new FormulaReferenceContext(
            allowedColumns: [
                'revenue' => NumberColumn::make('revenue', 'Revenue'),
                'cost' => NumberColumn::make('cost', 'Cost'),
                'status' => TextColumn::make('status', 'Status'),
            ],
            columnMetadata: [],
            metadataByKey: [
                'revenue' => ['key' => 'revenue', 'label' => 'Revenue', 'value_type' => 'number', 'sql_compilable' => true],
                'cost' => ['key' => 'cost', 'label' => 'Cost', 'value_type' => 'number', 'sql_compilable' => true],
                'status' => ['key' => 'status', 'label' => 'Status', 'value_type' => 'text', 'sql_compilable' => true],
            ],
        );

        // Arithmetic with numeric literals
        $arithAst = $parser->parse('revenue * 1.15 + 50');
        $arithPg = $this->compileForDriver($compiler, $arithAst, $ctx, 'pgsql');
        $this->assertSame('(((("revenue") * (CAST(? AS numeric)))) + (CAST(? AS numeric)))', $arithPg->sql);
        $this->assertSame([1.15, 50], $arithPg->bindings);

        // Non-pgsql drivers keep bare ?
        $arithMysql = $this->compileForDriver($compiler, $arithAst, $ctx, 'mysql');
        $this->assertSame('((((`revenue`) * (?))) + (?))', $arithMysql->sql);
        $this->assertSame([1.15, 50], $arithMysql->bindings);

        // IF(...) keeps consistent numeric parameter types on pgsql, while string literals remain bare ?
        $ifAst = $parser->parse('IF(revenue > 100, 10, 0)');
        $ifPg = $this->compileForDriver($compiler, $ifAst, $ctx, 'pgsql');
        $this->assertSame('(CASE WHEN ((("revenue") > (CAST(? AS numeric)))) THEN (CAST(? AS numeric)) ELSE (CAST(? AS numeric)) END)', $ifPg->sql);
        $this->assertSame([100, 10, 0], $ifPg->bindings);

        $strIfAst = $parser->parse('IF(status = "paid", "yes", "no")');
        $strIfPg = $this->compileForDriver($compiler, $strIfAst, $ctx, 'pgsql');
        $this->assertSame('(CASE WHEN ((("status") = (?))) THEN (?) ELSE (?) END)', $strIfPg->sql);
        $this->assertSame(['paid', 'yes', 'no'], $strIfPg->bindings);

        // MIN/MAX on pgsql cast numeric literals cleanly
        $minMaxAst = $parser->parse('MIN(revenue, 500) + MAX(cost, 25, 100)');
        $minMaxPg = $this->compileForDriver($compiler, $minMaxAst, $ctx, 'pgsql');
        $this->assertSame('((LEAST("revenue", CAST(? AS numeric))) + (GREATEST("cost", CAST(? AS numeric), CAST(? AS numeric))))', $minMaxPg->sql);
        $this->assertSame([500, 25, 100], $minMaxPg->bindings);

        // Complexity estimator counts 18 bytes per numeric literal on pgsql (versus 1 byte on sqlite)
        $longAttrCols = [];
        $longAttrMeta = [];

        for ($i = 1; $i <= 10; $i++) {
            $key = "c{$i}";
            $longAttrCols[$key] = NumberColumn::make($key, $key)->attribute(str_repeat('a', 700));
            $longAttrMeta[$key] = ['key' => $key, 'label' => $key, 'value_type' => 'number', 'sql_compilable' => true];
        }

        // 10 cols + 22 numeric literals = 63 AST nodes (under 64 limit); extra 22*17 = 374 bytes crosses 8192 on pgsql only
        $exprParts = array_merge(array_keys($longAttrCols), array_fill(0, 22, '1'));
        $boundaryAst = $parser->parse(implode(' + ', $exprParts));
        $boundaryCtx = new FormulaReferenceContext($longAttrCols, [], $longAttrMeta);

        $this->assertTrue($compiler->canCompile($boundaryAst, $boundaryCtx, 'sqlite'));
        $this->assertFalse($compiler->canCompile($boundaryAst, $boundaryCtx, 'pgsql'));
    }

    private function compileForDriver(
        FormulaSqlCompiler $compiler,
        FormulaAst $ast,
        FormulaReferenceContext $ctx,
        string $driver,
    ): CompiledSqlFormula {
        $grammarClass = match ($driver) {
            'pgsql' => PostgresGrammar::class,
            default => MySqlGrammar::class,
        };

        $pdo = DB::connection()->getPdo();
        $connection = new class($pdo, '', '', ['driver' => $driver], $driver) extends Connection
        {
            public function __construct(mixed $pdo, string $db, string $prefix, array $config, private readonly string $fakeDriver)
            {
                parent::__construct($pdo, $db, $prefix, $config);
            }

            public function getDriverName(): string
            {
                return $this->fakeDriver;
            }
        };
        $grammar = new $grammarClass($connection);
        $query = new \Illuminate\Database\Query\Builder($connection, $grammar);
        $query->from('orders');

        return $compiler->compile($ast, $ctx, $query);
    }
}
