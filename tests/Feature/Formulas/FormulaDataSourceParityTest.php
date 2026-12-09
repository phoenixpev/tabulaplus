<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Formulas;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\SummaryScope;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FormulaDataSourceParityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Order::create(['order_number' => 'ORD-A', 'status' => 'paid', 'amount_cents' => 2000]);
        Order::create(['order_number' => 'ORD-B', 'status' => 'pending', 'amount_cents' => 0]);
        Order::create(['order_number' => 'ORD-C', 'status' => 'paid', 'amount_cents' => 5000]);
    }

    public function test_formula_columns_produce_identical_outputs_across_eloquent_query_builder_and_collection_datasources(): void
    {
        $eloquentTable = $this->makeParityTable(null);
        $qbTable = $this->makeParityTable(QueryBuilderDataSource::make(DB::table('orders'), 'id'));
        $collectionTable = $this->makeParityTable(CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'ORD-A', 'status' => 'paid', 'amount_cents' => 2000],
            ['id' => 2, 'order_number' => 'ORD-B', 'status' => 'pending', 'amount_cents' => 0],
            ['id' => 3, 'order_number' => 'ORD-C', 'status' => 'paid', 'amount_cents' => 5000],
        ], 'id'));

        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $state = new TableQueryState(
            sort: [new SortClause('order_number', 'asc')],
        );

        $results = [];

        foreach (['eloquent' => $eloquentTable, 'qb' => $qbTable, 'collection' => $collectionTable] as $driver => $table) {
            $config = $table->resolveConfig();
            $req = Request::create('/parity');
            $exec = $engine->execute($table, $config, $state, $req);
            $payload = $serializer->serialize($table, $config, $state, $exec, $req);

            $results[$driver] = [
                'cells' => array_map(
                    static fn (array $row): array => [
                        'order_number' => $row['cells']['order_number'],
                        'net_amount' => $row['cells']['net_amount'],
                        'unit_ratio' => $row['cells']['unit_ratio'],
                    ],
                    $payload['data'],
                ),
                'summary_net' => $payload['summaries']['net_amount'][0]['value'],
            ];
        }

        $expectedCells = [
            ['order_number' => 'ORD-A', 'net_amount' => 1800, 'unit_ratio' => 5.0],
            ['order_number' => 'ORD-B', 'net_amount' => 0, 'unit_ratio' => null],
            ['order_number' => 'ORD-C', 'net_amount' => 4500, 'unit_ratio' => 2.0],
        ];

        foreach (['eloquent', 'qb', 'collection'] as $driver) {
            $this->assertSame($expectedCells[0]['order_number'], $results[$driver]['cells'][0]['order_number']);
            $this->assertEquals($expectedCells[0]['net_amount'], $results[$driver]['cells'][0]['net_amount']);
            $this->assertEquals($expectedCells[0]['unit_ratio'], $results[$driver]['cells'][0]['unit_ratio']);

            $this->assertNull($results[$driver]['cells'][1]['unit_ratio']);
            $this->assertEquals(4500, $results[$driver]['cells'][2]['net_amount']);
            $this->assertEquals(2.0, $results[$driver]['cells'][2]['unit_ratio']);

            $this->assertEquals(6300, $results[$driver]['summary_net']);
        }
    }

    /**
     * @param  DataSource<mixed>|null  $dataSource
     * @return AbstractTable<mixed>
     */
    private function makeParityTable(?DataSource $dataSource): AbstractTable
    {
        return new class($dataSource) extends AbstractTable
        {
            /**
             * @param  DataSource<mixed>|null  $ds
             */
            public function __construct(private readonly ?DataSource $ds) {}

            public function dataSource(): ?DataSource
            {
                return $this->ds;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    TextColumn::make('status', 'Status'),
                    NumberColumn::make('amount_cents', 'Amount'),
                    FormulaColumn::make('net_amount', 'Net')
                        ->expression('ROUND(amount_cents * 0.9, 0)')
                        ->formatNumber(decimals: 0)
                        ->compileToSql()
                        ->summarize(Sum::make('total_net', 'Total Net')->scope(SummaryScope::Both)),
                    FormulaColumn::make('unit_ratio', 'Ratio')
                        ->expression('10000 / amount_cents')
                        ->formatNumber(decimals: 2)
                        ->compileToSql(),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([10])->defaultPerPage(10);
            }
        };
    }
}
