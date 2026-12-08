<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;
use Tests\TestCase;

final class QueryBuilderTabCountsBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('spec03_tab_items');
        Schema::create('spec03_tab_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('status')->nullable();
            $table->boolean('is_priority')->default(false);
            $table->json('metadata')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::disableQueryLog();
        DB::flushQueryLog();
        Schema::dropIfExists('spec03_tab_items');

        parent::tearDown();
    }

    public function test_six_status_tabs_plus_all_execute_one_sql_query_and_match_eloquent_tab_count_resolver(): void
    {
        DB::table('spec03_tab_items')->insert([
            ['code' => 'A1', 'status' => 'pending', 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'gold'])],
            ['code' => 'A2', 'status' => 'pending', 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'gold'])],
            ['code' => 'A3', 'status' => 'processing', 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'silver'])],
            ['code' => 'A4', 'status' => 'completed', 'is_priority' => 0, 'metadata' => json_encode(['tier' => null])],
            ['code' => 'A5', 'status' => 'completed', 'is_priority' => 1, 'metadata' => null],
            ['code' => 'A6', 'status' => 'cancelled', 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'gold'])],
            ['code' => 'A7', 'status' => null, 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'bronze'])],
            ['code' => 'A8', 'status' => null, 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'silver'])],
            ['code' => 'A9', 'status' => '', 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'bronze'])],
        ]);

        $qbTable = new class extends AbstractTable
        {
            public function dataSource(): DataSource
            {
                return QueryBuilderDataSource::make(DB::table('spec03_tab_items'));
            }

            public function columns(): array
            {
                return [TextColumn::make('code')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')->default(),
                    TableTab::make('pending', 'Pending')->matchesValue('status', OrderStatus::Pending),
                    TableTab::make('processing', 'Processing')->matchesValue('status', OrderStatus::Processing),
                    TableTab::make('completed', 'Completed')->matchesValue('status', 'completed'),
                    TableTab::make('cancelled', 'Cancelled')->matchesValue('status', 'cancelled'),
                    TableTab::make('refunded', 'Refunded')->matchesValue('status', 'refunded'),
                    TableTab::make('unassigned', 'Unassigned')->matchesValue('status', null),
                ];
            }
        };

        $eloquentTable = new class extends AbstractTable
        {
            public function query(): EloquentBuilder
            {
                return Spec03TabItemModel::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('code')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')->default()->withCounts(true),
                    TableTab::make('pending', 'Pending')->matchesValue('status', OrderStatus::Pending),
                    TableTab::make('processing', 'Processing')->matchesValue('status', OrderStatus::Processing),
                    TableTab::make('completed', 'Completed')->matchesValue('status', 'completed'),
                    TableTab::make('cancelled', 'Cancelled')->matchesValue('status', 'cancelled'),
                    TableTab::make('refunded', 'Refunded')->matchesValue('status', 'refunded'),
                    TableTab::make('unassigned', 'Unassigned')->matchesValue('status', null),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/items');

        $qbCtx = new TableQueryContext($qbTable, $qbTable->resolveConfig(), new TableQueryState, $request, $qbTable->columns(), []);
        $qbDs = $qbTable->dataSource();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $qbCounts = $qbDs->tabCounts($qbCtx, $qbTable->tabs());
        $qbQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $qbQueries, 'Expected 1 SQL GROUP BY query for 6 status tabs + all.');

        $eloquentCtx = new TableQueryContext($eloquentTable, $eloquentTable->resolveConfig(), new TableQueryState, $request, $eloquentTable->columns(), []);
        $eloquentCounts = (new TabCountResolver)->resolve($engine, $eloquentCtx, $eloquentTable->tabs());

        $this->assertSame([
            'all' => 9,
            'pending' => 2,
            'processing' => 1,
            'completed' => 2,
            'cancelled' => 1,
            'refunded' => 0,
            'unassigned' => 2,
        ], $qbCounts);
        foreach ($qbCounts as $key => $count) {
            $this->assertSame($eloquentCounts[$key] ?? null, $count, "Mismatch for tab [{$key}].");
        }
        $this->assertCount(count($eloquentCounts), $qbCounts);
    }

    public function test_batches_booleans_json_paths_empty_strings_closure_tabs_and_grouped_base_fallbacks(): void
    {
        DB::table('spec03_tab_items')->insert([
            ['code' => 'B1', 'status' => '', 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'gold'])],
            ['code' => 'B2', 'status' => null, 'is_priority' => 0, 'metadata' => json_encode(['tier' => null])],
            ['code' => 'B3', 'status' => 'paid', 'is_priority' => 1, 'metadata' => null],
        ]);

        $table = new class extends AbstractTable
        {
            public function dataSource(): DataSource
            {
                return QueryBuilderDataSource::make(DB::table('spec03_tab_items'));
            }

            public function columns(): array
            {
                return [TextColumn::make('code')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('empty_status', 'Empty')->matchesValue('status', ''),
                    TableTab::make('null_status', 'Null')->matchesValue('status', null),
                    TableTab::make('priority', 'Priority')->matchesValue('is_priority', true),
                    TableTab::make('standard', 'Standard')->matchesValue('is_priority', false),
                    TableTab::make('tier_gold', 'Gold')->matchesValue('metadata->tier', 'gold'),
                    TableTab::make('tier_none', 'No Tier')->matchesValue('metadata->tier', null),
                    TableTab::make('custom_b', 'Custom')->query(static fn ($q) => $q->where('code', 'like', 'B%')),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/items');
        $ctx = new TableQueryContext($table, $table->resolveConfig(), new TableQueryState, $request, $table->columns(), []);

        // 3 distinct match columns (status, is_priority, metadata->tier) + 1 closure tab = 4 queries (instead of 8), 0 extra for 'all'.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $counts = $table->dataSource()->tabCounts($ctx, $table->tabs());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(4, $queries);
        $this->assertSame([
            'all' => 3,
            'empty_status' => 1,
            'null_status' => 1,
            'priority' => 2,
            'standard' => 1,
            'tier_gold' => 1,
            'tier_none' => 2,
            'custom_b' => 3,
        ], $counts);

        // Verify clicking a JSON-path null tab filters rows accurately (IS NULL, not = NULL).
        $nullTierExec = $engine->execute(
            $table,
            $table->resolveConfig(),
            new TableQueryState(tab: 'tier_none'),
            $request,
        );
        $this->assertSame(2, $nullTierExec->result->total);
        $this->assertSame(['B2', 'B3'], $nullTierExec->result->rows->pluck('code')->all());

        // Distinct/grouped base queries fall back cleanly to individual COUNT(*) queries.
        $distinctDs = QueryBuilderDataSource::make(DB::table('spec03_tab_items')->select('status')->distinct());
        $distinctCounts = $distinctDs->tabCounts($ctx, [
            TableTab::make('all', 'All'),
            TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
            TableTab::make('null_status', 'Null')->matchesValue('status', null),
        ]);
        $this->assertSame(['all' => 3, 'paid' => 1, 'null_status' => 1], $distinctCounts);
    }
}

final class Spec03TabItemModel extends Model
{
    protected $table = 'spec03_tab_items';

    public $timestamps = false;

    protected $guarded = [];
}
