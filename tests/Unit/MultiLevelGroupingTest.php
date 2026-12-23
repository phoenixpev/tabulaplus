<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\DateBucket;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Fx\FxConfig;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Query\QueryCacheBuffer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Summaries\Average;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\SavedViewData;

final class MultiLevelGroupingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_single_level_grouping_remains_backwards_compatible_without_tree_keys(): void
    {
        Order::create(['order_number' => 'O-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'O-2', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 3000]);

        $table = new MultiGroupOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $req = Request::create('/orders', 'GET', ['group_by' => 'status']);
        $state = $validator->validate($table, $config, $req);

        $this->assertSame('status', $state->groupBy);
        $this->assertSame(['status'], $state->groupByLevels());
        $this->assertArrayNotHasKey('group_by_levels', $state->toArray());

        $exec = $engine->execute($table, $config, $state, $req);
        $this->assertFalse($exec->groupsTruncated);
        $this->assertCount(2, $exec->groups);

        foreach ($exec->groups as $group) {
            $this->assertArrayNotHasKey('depth', $group);
            $this->assertArrayNotHasKey('path', $group);
            $this->assertArrayNotHasKey('path_keys', $group);
            $this->assertArrayNotHasKey('group_by_key', $group);
            $this->assertArrayNotHasKey('children', $group);
        }
    }

    public function test_validator_accepts_csv_and_array_group_by_and_enforces_rules(): void
    {
        $table = new MultiGroupOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);

        $csvState = $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'group_by' => 'status,currency',
        ]));
        $this->assertSame('status,currency', $csvState->groupBy);
        $this->assertSame(['status', 'currency'], $csvState->groupByLevels());
        $this->assertSame(['status', 'currency'], $csvState->toArray()['group_by_levels']);

        $arrayState = $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'group_by' => ['status', 'currency'],
        ]));
        $this->assertSame('status,currency', $arrayState->groupBy);
        $this->assertSame(['status', 'currency'], $arrayState->groupByLevels());

        // Exceeds maxGroupLevels (2) -> 422
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'group_by' => ['status', 'currency', 'ordered_month'],
            ]));
            $this->fail('Expected ValidationException when exceeding maxGroupLevels.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('group_by', $e->errors());
        }

        // Duplicate group keys -> 422
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'group_by' => ['status', 'status'],
            ]));
            $this->fail('Expected ValidationException for duplicate group_by keys.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Unknown / unauthorized group keys -> 422
        foreach (['nonexistent', 'secret_group'] as $bad) {
            try {
                $validator->validate($table, $config, Request::create('/orders', 'GET', [
                    'group_by' => ['status', $bad],
                ]));
                $this->fail("Expected ValidationException for group_by [{$bad}].");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_weighted_average_rollups_match_across_eloquent_query_builder_and_collection(): void
    {
        // Group pending: USD has 1 row (1000), EUR has 3 rows (3000, 3000, 3000) ->
        // unweighted avg of child avgs would be (1000+3000)/2 = 2000;
        // exact weighted avg MUST be (1000+3000+3000+3000)/4 = 2500.
        $seed = [
            ['order_number' => 'O-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 10:00:00'],
            ['order_number' => 'O-2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-02 10:00:00'],
            ['order_number' => 'O-3', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-03 10:00:00'],
            ['order_number' => 'O-4', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-04 10:00:00'],
            ['order_number' => 'O-5', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 5000, 'ordered_at' => '2026-10-05 10:00:00'],
        ];

        foreach ($seed as $row) {
            Order::create($row);
        }

        $tables = [
            'eloquent' => new MultiGroupOrdersTable,
            'query_builder' => new MultiGroupQueryBuilderTable,
            'collection' => new MultiGroupCollectionTable(collect($seed)),
        ];

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        foreach ($tables as $label => $table) {
            $config = $table->resolveConfig();
            $req = Request::create('/orders', 'GET', ['group_by' => 'status,currency']);
            $state = $validator->validate($table, $config, $req);
            $exec = $engine->execute($table, $config, $state, $req);

            $this->assertFalse($exec->groupsTruncated, $label);
            $this->assertCount(2, $exec->groups, $label);

            $pending = collect($exec->groups)->firstWhere('key', 'pending');
            $this->assertNotNull($pending, $label);
            $this->assertSame(0, $pending['depth'], $label);
            $this->assertSame('pending', $pending['path'], $label);
            $this->assertSame(['pending'], $pending['path_keys'], $label);
            $this->assertSame('status', $pending['group_by_key'], $label);
            $this->assertSame(4, $pending['count'], $label);
            $this->assertSame(10000, $pending['summaries']['amount_cents'][0]['value'], $label);
            $this->assertEquals(2500, $pending['summaries']['amount_cents'][1]['value'], $label);
            $this->assertCount(2, $pending['children'], $label);

            $eur = collect($pending['children'])->firstWhere('key', 'EUR');
            $this->assertNotNull($eur, $label);
            $this->assertSame(1, $eur['depth'], $label);
            $this->assertSame('pending/EUR', $eur['path'], $label);
            $this->assertSame(['pending', 'EUR'], $eur['path_keys'], $label);
            $this->assertSame('currency', $eur['group_by_key'], $label);
            $this->assertSame(3, $eur['count'], $label);
            $this->assertSame(9000, $eur['summaries']['amount_cents'][0]['value'], $label);
            $this->assertEquals(3000, $eur['summaries']['amount_cents'][1]['value'], $label);
        }
    }

    public function test_date_bucket_json_path_grouping_and_pgsql_timestamp_cast(): void
    {
        Order::create([
            'order_number' => 'O-1',
            'status' => 'pending',
            'currency' => 'USD',
            'amount_cents' => 1200,
            'ordered_at' => '2026-10-05 10:00:00',
            'metadata' => ['region' => 'US/East'],
        ]);
        Order::create([
            'order_number' => 'O-2',
            'status' => 'pending',
            'currency' => 'USD',
            'amount_cents' => 800,
            'ordered_at' => '2026-10-18 10:00:00',
            'metadata' => ['region' => null],
        ]);

        $table = new MultiGroupOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $req = Request::create('/orders', 'GET', ['group_by' => 'ordered_month,region']);
        $state = $validator->validate($table, $config, $req);
        $exec = $engine->execute($table, $config, $state, $req);

        $this->assertCount(1, $exec->groups);
        $oct = $exec->groups[0];
        $this->assertSame('2026-10', $oct['key']);
        $this->assertCount(2, $oct['children']);

        $paths = array_column($oct['children'], 'path');
        sort($paths);
        $this->assertSame(['2026-10/US%2FEast', '2026-10/__null__'], $paths);

        // Verify computeRowGroupPath() matches encoded leaf paths without mutating models.
        $activeGroups = TableQueryEngine::resolveActiveGroups($exec->context);
        $row1 = Order::where('order_number', 'O-1')->firstOrFail();
        $row2 = Order::where('order_number', 'O-2')->firstOrFail();
        $this->assertSame('2026-10/US%2FEast', TableQueryEngine::computeRowGroupPath($row1, $activeGroups));
        $this->assertSame('2026-10/__null__', TableQueryEngine::computeRowGroupPath($row2, $activeGroups));

        // Raw stdClass with JSON string works identically.
        $rawRow = (object) ['ordered_at' => '2026-10-05 10:00:00', 'metadata' => json_encode(['region' => 'US/East'])];
        $this->assertSame('2026-10/US%2FEast', TableQueryEngine::computeRowGroupPath($rawRow, $activeGroups));
        $this->assertSame('__null__/a%2Fb%20c', GroupSummaryResolver::encodePath(['', 'a/b c']));

        // Postgres driver adds ::timestamp cast for JSON DateBucket expressions.
        $pdo = DB::connection()->getPdo();
        $pgConn = new Connection($pdo, 'pgtest', '', ['driver' => 'pgsql']);
        $pgConn->setQueryGrammar(new PostgresGrammar($pgConn));
        $pgConn->setPostProcessor(new PostgresProcessor);
        $pgQuery = $pgConn->table('orders');
        $pgGroup = RowGroup::date('meta_date', 'ordered_at', DateBucket::Month)->jsonPath('metadata->created_at');
        $pgExpr = (new GroupSummaryResolver)->resolveGroupExpression($pgQuery, 'pgsql', $pgGroup);
        $this->assertStringContainsString('::timestamp', $pgExpr);
        $this->assertStringContainsString('TO_CHAR', $pgExpr);
    }

    public function test_max_groups_truncation_flag_and_saved_view_and_cache_key_isolation(): void
    {
        config()->set('tabula.grouping.max_groups', 2);

        Order::create(['order_number' => 'O-1', 'status' => 'a', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'O-2', 'status' => 'b', 'currency' => 'EUR', 'amount_cents' => 200]);
        Order::create(['order_number' => 'O-3', 'status' => 'c', 'currency' => 'GBP', 'amount_cents' => 300]);

        $table = new MultiGroupOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $req = Request::create('/orders', 'GET', ['group_by' => 'status,currency']);
        $state = $validator->validate($table, $config, $req);
        $exec = $engine->execute($table, $config, $state, $req);

        $this->assertTrue($exec->groupsTruncated);
        $this->assertCount(2, $exec->groups);

        // SavedViewData::sanitizeState() clamps and validates multi-level group_by + preserves currency.
        $builder = TableBuilder::resolve($table, $config, $req);
        $sanitized = SavedViewData::sanitizeState([
            'group_by' => ['status', 'currency', 'ordered_month', 'secret_group'],
            'currency' => 'eur',
            'view_options' => ['calc' => 'value', '__proto__' => 'bad'],
        ], $config, $builder->columns(), $builder->filters(), $table, $req, $builder);
        $this->assertSame('status,currency', $sanitized['group_by']);
        $this->assertSame('EUR', $sanitized['currency']);
        $this->assertArrayNotHasKey('__proto__', $sanitized['view_options'] ?? []);
        $ctxUsd = new TableQueryContext($table, $config, new TableQueryState(groupBy: 'status,currency', currency: 'USD'), $req, $builder->columns(), []);
        $ctxEur = new TableQueryContext($table, $config, new TableQueryState(groupBy: 'status,currency', currency: 'EUR'), $req, $builder->columns(), []);
        $ctxStatus = new TableQueryContext($table, $config, new TableQueryState(groupBy: 'status', currency: 'USD'), $req, $builder->columns(), []);

        $this->assertNotSame(
            QueryCacheBuffer::buildScopedKey($ctxUsd, 'tabula:count:', 'rows', includeTab: true),
            QueryCacheBuffer::buildScopedKey($ctxEur, 'tabula:count:', 'rows', includeTab: true),
        );
        $this->assertNotSame(
            QueryCacheBuffer::buildScopedKey($ctxUsd, 'tabula:count:', 'rows', includeTab: true),
            QueryCacheBuffer::buildScopedKey($ctxStatus, 'tabula:count:', 'rows', includeTab: true),
        );
    }

    public function test_fx_normalized_multi_level_groups_spot_keep_native_omit_and_fail(): void
    {
        Order::create(['order_number' => 'O-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'O-2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'O-3', 'status' => 'pending', 'currency' => 'JPY', 'amount_cents' => 1000]);

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        // OmitUnconvertible: JPY missing -> omitted, EUR converted @ 2.0 = 2000, USD = 1000 => 3000 USD.
        $omitTable = new MultiGroupFxOrdersTable(FxFallbackBehavior::OmitUnconvertible, new StaticFxRateProvider(['EUR/USD' => '2']));
        $omitReq = Request::create('/orders', 'GET', ['group_by' => 'status,currency', 'currency' => 'USD']);
        $omitExec = $engine->execute($omitTable, $omitTable->resolveConfig(), $validator->validate($omitTable, $omitTable->resolveConfig(), $omitReq), $omitReq);
        $this->assertSame(3000, $omitExec->groups[0]['summaries']['amount_cents'][0]['value']);
        $this->assertSame('USD', $omitExec->groups[0]['summaries']['amount_cents'][0]['currency']);
        $this->assertTrue($omitExec->groups[0]['summaries']['amount_cents'][0]['fx_normalized']);

        // KeepNative: USD consolidated (1000 + 2000 = 3000), JPY segregated (1000).
        $keepTable = new MultiGroupFxOrdersTable(FxFallbackBehavior::KeepNative, new StaticFxRateProvider(['EUR/USD' => '2']));
        $keepReq = Request::create('/orders', 'GET', ['group_by' => 'status,currency', 'currency' => 'USD']);
        $keepExec = $engine->execute($keepTable, $keepTable->resolveConfig(), $validator->validate($keepTable, $keepTable->resolveConfig(), $keepReq), $keepReq);
        $this->assertSame(['JPY' => 1000, 'USD' => 3000], $keepExec->groups[0]['summaries']['amount_cents'][0]['value']);
        $this->assertFalse($keepExec->groups[0]['summaries']['amount_cents'][0]['fx_normalized']);

        // Fail: missing JPY rate throws FxRateUnavailableException.
        $failTable = new MultiGroupFxOrdersTable(FxFallbackBehavior::Fail, new StaticFxRateProvider(['EUR/USD' => '2']));
        $failReq = Request::create('/orders', 'GET', ['group_by' => 'status,currency', 'currency' => 'USD']);
        $this->expectException(FxRateUnavailableException::class);
        $engine->execute($failTable, $failTable->resolveConfig(), $validator->validate($failTable, $failTable->resolveConfig(), $failReq), $failReq);
    }
}

final class MultiGroupOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(2)
            ->fx(FxConfig::make()->allowedCurrencies(['USD', 'EUR', 'GBP']));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([
                    Sum::make()->label('Total'),
                    Average::make()->label('Avg'),
                ]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
            RowGroup::date('ordered_month', 'Order Month', DateBucket::Month)->column('ordered_at'),
            RowGroup::make('region', 'Region')->jsonPath('metadata->region'),
            RowGroup::make('secret_group', 'Secret')->column('status')->authorize(false),
        ];
    }
}

final class MultiGroupQueryBuilderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(fn () => DB::table('orders'), 'id');
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(2);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total'), Average::make()->label('Avg')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
        ];
    }
}

final class MultiGroupCollectionTable extends AbstractTable
{
    /** @param Collection<int, array<string, mixed>> $rows */
    public function __construct(private readonly Collection $rows) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return CollectionDataSource::make(fn () => $this->rows, 'order_number');
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(2);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total'), Average::make()->label('Avg')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
        ];
    }
}

final class MultiGroupFxOrdersTable extends AbstractTable
{
    public function __construct(
        private readonly FxFallbackBehavior $fallback,
        private readonly StaticFxRateProvider $provider,
    ) {}

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(2)
            ->fx(
                FxConfig::make()
                    ->reportingCurrency('USD')
                    ->allowedCurrencies(['USD', 'EUR', 'JPY'])
                    ->fxColumn('currency')
                    ->fallbackBehavior($this->fallback)
                    ->provider($this->provider),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currencyColumn('currency')
                ->summarize([Sum::make()->label('Total'), Average::make()->label('Avg')]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
        ];
    }
}
