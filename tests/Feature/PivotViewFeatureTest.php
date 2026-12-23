<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\DateBucket;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PivotCalculation;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Pivot\PivotDimension;
use Tabula\Pivot\PivotMeasure;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\Modes\TableView;

final class PivotViewFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_pivot_schema_metadata_and_drill_through_bindings(): void
    {
        Order::create(['order_number' => 'PV-S1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);

        Route::table('/pivot-http', PivotHttpOrdersTable::class)->name('pivot.http');

        $res = $this->getJson('/pivot-http');
        $res->assertOk()
            ->assertJsonPath('schema.capabilities.pivot_view', true);

        // Non-pivot mode omits the top-level pivot payload key.
        $this->assertArrayNotHasKey('pivot', $res->json());

        $pivotMode = collect($res->json('schema.view_modes'))->firstWhere('key', 'pivot');
        $this->assertNotNull($pivotMode);
        $this->assertSame('tabula:view-pivot', $pivotMode['component']);
        $this->assertSame('pivot', $pivotMode['icon']);

        $props = $pivotMode['props'];
        $this->assertSame(['status'], $props['default_rows']);
        $this->assertSame(['currency'], $props['default_cols']);
        $this->assertSame(['revenue'], $props['default_measures']);
        $this->assertSame(['value', 'pct_row', 'pct_col', 'pct_grand_total'], $props['allowed_calculations']);
        $this->assertSame('value', $props['default_calculation']);
        $this->assertTrue($props['show_row_totals']);
        $this->assertTrue($props['show_col_totals']);
        $this->assertTrue($props['show_grand_total']);
        $this->assertTrue($props['allow_drill_through']);

        $dimsByKey = array_column($props['dimensions'], null, 'key');
        $this->assertSame(['filter_key' => 'status', 'filter_type' => 'select'], $dimsByKey['status']['drill_through']);
        $this->assertSame(['filter_key' => 'is_priority', 'filter_type' => 'boolean'], $dimsByKey['is_priority']['drill_through']);
        $this->assertSame([
            'filter_key' => 'ordered_at',
            'filter_type' => 'date_range',
            'date_bucket' => 'month',
        ], $dimsByKey['ordered_month']['drill_through']);
        $this->assertNull($dimsByKey['currency']['drill_through']);
    }

    public function test_pivot_mode_skips_paginated_row_query_and_honors_include_pivot(): void
    {
        Order::create(['order_number' => 'PV-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 10:00:00']);
        Order::create(['order_number' => 'PV-2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 2500, 'ordered_at' => '2026-10-02 10:00:00']);
        Order::create(['order_number' => 'PV-3', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 4000, 'ordered_at' => '2026-10-03 10:00:00']);

        Route::table('/pivot-exec', PivotHttpOrdersTable::class)->name('pivot.exec');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->getJson('/pivot-exec?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['currency'],
                'measures' => ['revenue', 'orders'],
            ],
        ]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('pivot.matched_rows', 3)
            ->assertJsonPath('pivot.active_rows', ['status'])
            ->assertJsonPath('pivot.active_cols', ['currency'])
            ->assertJsonPath('pivot.active_measures', ['revenue', 'orders'])
            ->assertJsonPath('pivot.truncated_rows', false)
            ->assertJsonPath('pivot.truncated_columns', false)
            ->assertJsonPath('pivot.truncated_cells', false);

        // Must execute <= 3 bounded SQL pivot queries and never run a paginated row listing query.
        $this->assertLessThanOrEqual(3, count($queries), 'Expected <= 3 SQL queries in pivot mode, got: '.count($queries));
        foreach ($queries as $entry) {
            $sql = strtolower((string) ($entry['query'] ?? ''));
            $this->assertStringNotContainsString('select "orders".*', $sql);
            $this->assertStringNotContainsString('select *', $sql);
        }

        // include=summaries without pivot omits pivot payload.
        $withoutPivot = $this->getJson('/pivot-exec?mode=pivot&include=summaries')->assertOk();
        $this->assertArrayNotHasKey('pivot', $withoutPivot->json());

        // include=counts,pivot includes pivot payload.
        $withPivot = $this->getJson('/pivot-exec?mode=pivot&include=counts,pivot')->assertOk();
        $this->assertSame(3, $withPivot->json('pivot.matched_rows'));
    }

    public function test_disjoint_axis_422_and_view_options_array_and_csv_round_trip(): void
    {
        Order::create(['order_number' => 'PV-D1', 'status' => 'pending', 'currency' => 'USD', 'is_priority' => true, 'amount_cents' => 1500]);
        Order::create(['order_number' => 'PV-D2', 'status' => 'completed', 'currency' => 'USD', 'is_priority' => false, 'amount_cents' => 3500]);

        Route::table('/pivot-val', PivotHttpOrdersTable::class)->name('pivot.val');

        // Disjoint row/col invariant returns 422.
        $this->getJson('/pivot-val?'.http_build_query([
            'mode' => 'pivot',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['status'],
            ],
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['view_options.cols']);

        // Unknown dimension, unknown measure, invalid calc, duplicate dimension, invalid sort_by & sort_dir -> 422.
        $this->getJson('/pivot-val?mode=pivot&view_options[rows][]=nope')
            ->assertStatus(422);
        $this->getJson('/pivot-val?mode=pivot&view_options[measures][]=nope')
            ->assertStatus(422);
        $this->getJson('/pivot-val?mode=pivot&view_options[calc]=pct_invalid')
            ->assertStatus(422);
        $this->getJson('/pivot-val?mode=pivot&view_options[rows][]=status&view_options[rows][]=status')
            ->assertStatus(422);
        $this->getJson('/pivot-val?mode=pivot&view_options[sort_by]=total:unknown')
            ->assertStatus(422);
        $this->getJson('/pivot-val?mode=pivot&view_options[sort_dir]=diagonal')
            ->assertStatus(422);

        // CSV vs Array view_options round-trip produce identical state & pivot envelopes.
        $csvRes = $this->getJson('/pivot-val?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => [
                'rows' => 'status,is_priority',
                'cols' => 'currency',
                'measures' => 'revenue,orders',
                'calc' => 'pct_row',
                'sort_by' => 'total:revenue',
                'sort_dir' => 'desc',
            ],
        ]))->assertOk();

        $arrRes = $this->getJson('/pivot-val?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => [
                'rows' => ['status', 'is_priority'],
                'cols' => ['currency'],
                'measures' => ['revenue', 'orders'],
                'calc' => 'pct_row',
                'sort_by' => 'total:revenue',
                'sort_dir' => 'desc',
            ],
        ]))->assertOk();

        $csvRes->assertJsonPath('state.view_options.rows', ['status', 'is_priority'])
            ->assertJsonPath('state.view_options.cols', ['currency'])
            ->assertJsonPath('state.view_options.measures', ['revenue', 'orders'])
            ->assertJsonPath('state.view_options.calc', 'pct_row')
            ->assertJsonPath('state.view_options.sort_by', 'total:revenue')
            ->assertJsonPath('state.view_options.sort_dir', 'desc');

        $this->assertSame($csvRes->json('state.view_options'), $arrRes->json('state.view_options'));
        $this->assertSame($csvRes->json('pivot'), $arrRes->json('pivot'));

        // Web visit fallback drops invalid pivot view_options safely.
        $table = new PivotHttpOrdersTable;
        $webRequest = Request::create('/pivot-val', 'GET', [
            'mode' => 'pivot',
            'view_options' => [
                'rows' => ['status'],
                'cols' => ['status'],
            ],
        ]);
        $webState = $this->app->make(TableRequestValidator::class)->validate($table, $table->resolveConfig(), $webRequest, isWebPageVisit: true);
        $this->assertSame('pivot', $webState->mode);
        $this->assertArrayNotHasKey('cols', $webState->viewOptions);
        $this->assertSame(['rows' => ['status']], $webState->viewOptions);
    }

    public function test_all_four_pivot_calculations_and_division_by_zero_yields_null(): void
    {
        Order::create(['order_number' => 'PV-C1', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 7500]);
        Order::create(['order_number' => 'PV-C2', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 2500]);
        Order::create(['order_number' => 'PV-C3', 'status' => 'zero', 'currency' => 'USD', 'amount_cents' => 0]);

        Route::table('/pivot-calc', PivotHttpOrdersTable::class)->name('pivot.calc');

        $expected = [
            PivotCalculation::Value->value => ['completed' => 7500, 'pending' => 2500, 'zero' => 0],
            PivotCalculation::PercentOfRow->value => ['completed' => 100.0, 'pending' => 100.0, 'zero' => null],
            PivotCalculation::PercentOfColumn->value => ['completed' => 75.0, 'pending' => 25.0, 'zero' => 0.0],
            PivotCalculation::PercentOfGrandTotal->value => ['completed' => 75.0, 'pending' => 25.0, 'zero' => 0.0],
        ];

        foreach ($expected as $calc => $statusExpectations) {
            $res = $this->getJson('/pivot-calc?'.http_build_query([
                'mode' => 'pivot',
                'include' => 'pivot',
                'view_options' => [
                    'rows' => ['status'],
                    'cols' => ['currency'],
                    'measures' => ['amount_total'],
                    'calc' => $calc,
                    'sort_by' => 'total:amount_total',
                    'sort_dir' => 'desc',
                ],
            ]))->assertOk()
                ->assertJsonPath('pivot.calculation', $calc);

            $rows = collect($res->json('pivot.rows'))->keyBy('key');
            foreach ($statusExpectations as $status => $expectedDisplay) {
                $actual = $rows[$status]['cells']['USD']['amount_total']['display_value'];
                if ($expectedDisplay === null) {
                    $this->assertNull($actual, "Expected null for {$calc} on status={$status}");
                } else {
                    $this->assertEquals($expectedDisplay, $actual, "Mismatch for {$calc} on status={$status}");
                }
            }
        }

        // All-zero denominator dataset yields null for pct_col and pct_grand_total.
        Order::query()->update(['amount_cents' => 0]);
        foreach ([PivotCalculation::PercentOfColumn->value, PivotCalculation::PercentOfGrandTotal->value] as $calc) {
            $zeroRes = $this->getJson('/pivot-calc?'.http_build_query([
                'mode' => 'pivot',
                'include' => 'pivot',
                'view_options' => [
                    'rows' => ['status'],
                    'cols' => ['currency'],
                    'measures' => ['amount_total'],
                    'calc' => $calc,
                ],
            ]))->assertOk();

            foreach ($zeroRes->json('pivot.rows') as $row) {
                $this->assertNull($row['cells']['USD']['amount_total']['display_value'], "Expected null display_value for zero denom in {$calc}");
            }
        }
    }

    public function test_empty_dataset_empty_axes_and_truncation_flags(): void
    {
        Route::table('/pivot-empty', PivotHttpOrdersTable::class)->name('pivot.empty');

        $emptyRes = $this->getJson('/pivot-empty?mode=pivot&include=pivot')->assertOk();
        $emptyRes->assertJsonPath('pivot.matched_rows', 0)
            ->assertJsonPath('pivot.rows', [])
            ->assertJsonPath('pivot.truncated_rows', false)
            ->assertJsonPath('pivot.truncated_columns', false)
            ->assertJsonPath('pivot.truncated_cells', false);

        Order::create(['order_number' => 'PV-E1', 'status' => 's1', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'PV-E2', 'status' => 's2', 'currency' => 'EUR', 'amount_cents' => 200]);
        Order::create(['order_number' => 'PV-E3', 'status' => 's3', 'currency' => 'GBP', 'amount_cents' => 300]);

        // Empty rows -> synthetic __all__ row.
        $noRows = $this->getJson('/pivot-empty?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => ['rows' => '', 'cols' => ['currency'], 'measures' => ['revenue']],
        ]))->assertOk();
        $this->assertSame('__all__', $noRows->json('pivot.rows.0.key'));

        // Empty cols -> synthetic __total__ leaf column.
        $noCols = $this->getJson('/pivot-empty?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => ['rows' => ['status'], 'cols' => '', 'measures' => ['revenue']],
        ]))->assertOk();
        $this->assertSame('__total__', $noCols->json('pivot.leaf_columns.0.path'));

        // Both empty -> single grand total cell.
        $bothEmpty = $this->getJson('/pivot-empty?'.http_build_query([
            'mode' => 'pivot',
            'include' => 'pivot',
            'view_options' => ['rows' => '', 'cols' => '', 'measures' => ['revenue']],
        ]))->assertOk();
        $this->assertSame(3, $bothEmpty->json('pivot.matched_rows'));
        $this->assertSame('__all__', $bothEmpty->json('pivot.rows.0.key'));
        $this->assertSame('__total__', $bothEmpty->json('pivot.leaf_columns.0.path'));

        // Row & column truncation flags.
        Route::table('/pivot-trunc-rc', PivotHttpTruncatedRowsColsTable::class)->name('pivot.trunc.rc');
        $truncRc = $this->getJson('/pivot-trunc-rc?mode=pivot&include=pivot')->assertOk();
        $truncRc->assertJsonPath('pivot.truncated_rows', true)
            ->assertJsonPath('pivot.truncated_columns', true);
        $this->assertCount(1, $truncRc->json('pivot.leaf_columns'));
        $this->assertLessThanOrEqual(2, count($truncRc->json('pivot.rows')));

        // Cell truncation flag (3 rows x 3 cols = 9 > maxCells 2).
        Route::table('/pivot-trunc-cells', PivotHttpTruncatedCellsTable::class)->name('pivot.trunc.cells');
        $truncCells = $this->getJson('/pivot-trunc-cells?mode=pivot&include=pivot')->assertOk();
        $truncCells->assertJsonPath('pivot.truncated_cells', true);
    }

    public function test_saved_view_preserves_pivot_mode_and_view_options(): void
    {
        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        Order::create(['order_number' => 'PV-SV1', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 3000]);
        Order::create(['order_number' => 'PV-SV2', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);

        $user = new class extends User {};
        $user->id = 88;
        $user->exists = true;

        Route::table('/pivot-saved', PivotHttpOrdersTable::class)->name('pivot.saved');

        $saveRes = $this->actingAs($user)->postJson('/pivot-saved/set', [
            'operation' => 'save_view',
            'name' => 'Revenue Share Pivot',
            'state' => [
                'mode' => 'pivot',
                'view_options' => [
                    'rows' => 'status',
                    'cols' => ['currency'],
                    'measures' => ['amount_total'],
                    'calc' => 'pct_grand_total',
                    'sort_by' => 'total:amount_total',
                    'sort_dir' => 'desc',
                ],
            ],
        ], ['Idempotency-Key' => 'pivot-save-1']);

        $saveRes->assertCreated();
        $viewId = (string) $saveRes->json('view.id');
        $this->assertNotSame('', $viewId);

        $reloaded = $this->actingAs($user)->getJson('/pivot-saved?view='.$viewId)->assertOk();
        $reloaded->assertJsonPath('state.mode', 'pivot')
            ->assertJsonPath('state.view_options.rows', ['status'])
            ->assertJsonPath('state.view_options.cols', ['currency'])
            ->assertJsonPath('state.view_options.measures', ['amount_total'])
            ->assertJsonPath('state.view_options.calc', 'pct_grand_total')
            ->assertJsonPath('state.view_options.sort_by', 'total:amount_total')
            ->assertJsonPath('state.view_options.sort_dir', 'desc')
            ->assertJsonPath('pivot.calculation', 'pct_grand_total')
            ->assertJsonPath('pivot.rows.0.cells.USD.amount_total.display_value', 75);
    }

    public function test_pivot_allow_in_embeds_default_false_vs_true_and_sensitive_stripping(): void
    {
        Order::create([
            'order_number' => 'PV-EMB1',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 2000,
            'internal_secret' => 'SECRET-123',
        ]);

        // Default allowInEmbeds() is false -> omitted on table embed, 422 on ?mode=pivot.
        Route::table('/pivot-embed-denied', PivotHttpEmbedDeniedTable::class)->name('pivot.embed.denied');
        $deniedDefault = $this->getJson(PivotHttpEmbedDeniedTable::signedEmbedUrl(ttlMinutes: 10))->assertOk();
        $deniedDefault->assertJsonPath('schema.capabilities.pivot_view', false);
        $this->assertArrayNotHasKey('pivot', $deniedDefault->json());
        $this->assertNull(collect($deniedDefault->json('schema.view_modes'))->firstWhere('key', 'pivot'));

        $this->getJson(PivotHttpEmbedDeniedTable::signedEmbedUrl(params: ['mode' => 'pivot'], ttlMinutes: 10))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);

        // Explicit allowInEmbeds(true) -> allowed, sensitive dims/measures stripped and rejected with 422.
        Route::table('/pivot-embed-allowed', PivotHttpEmbedAllowedTable::class)->name('pivot.embed.allowed');
        $allowedUrl = PivotHttpEmbedAllowedTable::signedEmbedUrl(params: ['mode' => 'pivot', 'include' => 'pivot'], ttlMinutes: 10);
        $allowedRes = $this->getJson($allowedUrl)->assertOk();
        $allowedRes->assertJsonPath('schema.capabilities.pivot_view', true)
            ->assertJsonPath('pivot.matched_rows', 1);

        $pivotMode = collect($allowedRes->json('schema.view_modes'))->firstWhere('key', 'pivot');
        $this->assertNotNull($pivotMode);
        $dimKeys = array_column($pivotMode['props']['dimensions'], 'key');
        $measureKeys = array_column($pivotMode['props']['measures'], 'key');
        $this->assertContains('status', $dimKeys);
        $this->assertNotContains('secret_dim', $dimKeys);
        $this->assertContains('revenue', $measureKeys);
        $this->assertNotContains('secret_sum', $measureKeys);

        $badDimUrl = PivotHttpEmbedAllowedTable::signedEmbedUrl(params: [
            'mode' => 'pivot',
            'view_options' => ['rows' => ['secret_dim']],
        ], ttlMinutes: 10);
        $this->getJson($badDimUrl)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['view_options']);

        $badMeasureUrl = PivotHttpEmbedAllowedTable::signedEmbedUrl(params: [
            'mode' => 'pivot',
            'view_options' => ['measures' => ['secret_sum']],
        ], ttlMinutes: 10);
        $this->getJson($badMeasureUrl)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['view_options']);

        $badSortUrl = PivotHttpEmbedAllowedTable::signedEmbedUrl(params: [
            'mode' => 'pivot',
            'view_options' => ['sort_by' => 'total:secret_sum'],
        ], ttlMinutes: 10);
        $this->getJson($badSortUrl)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['view_options']);
    }

    public function test_pivot_datasource_parity_and_unsupported_datasource(): void
    {
        $seed = [
            ['order_number' => 'PV-DS1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000],
            ['order_number' => 'PV-DS2', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 2500],
        ];

        foreach ($seed as $row) {
            Order::create($row);
        }

        Route::table('/pivot-qb', PivotHttpQueryBuilderTable::class)->name('pivot.qb');
        $this->app->bind(PivotHttpCollectionTable::class, static fn (): PivotHttpCollectionTable => new PivotHttpCollectionTable(collect($seed)));
        Route::table('/pivot-coll', PivotHttpCollectionTable::class)->name('pivot.coll');
        Route::table('/pivot-unsupported', PivotHttpUnsupportedDataSourceTable::class)->name('pivot.unsupported');

        foreach (['/pivot-qb', '/pivot-coll'] as $uri) {
            $res = $this->getJson($uri.'?mode=pivot&include=pivot')->assertOk();
            $res->assertJsonPath('data', [])
                ->assertJsonPath('pivot.matched_rows', 2);
            $completed = collect($res->json('pivot.rows'))->firstWhere('key', 'completed');
            $this->assertSame(['EUR' => 2500], $completed['cells']['EUR']['revenue']['value']);
        }

        $unsupported = $this->getJson('/pivot-unsupported?mode=pivot&include=pivot')->assertOk();
        $unsupported->assertJsonPath('pivot.unsupported_reason', 'unsupported_datasource');
    }
}

final class PivotHttpOrdersTable extends AbstractTable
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
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount')->currencyColumn('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed', 'zero' => 'Zero']),
            BooleanFilter::make('is_priority'),
            DateRangeFilter::make('ordered_at'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('currency', 'Currency'),
                    PivotDimension::make('is_priority', 'Priority'),
                    PivotDimension::date('ordered_at', 'Order Month', DateBucket::Month, 'ordered_month'),
                ])
                ->measures([
                    PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')->format('money')->currencyColumn('currency')->inCents(true),
                    PivotMeasure::sum('amount_total', 'amount_cents', 'Amount Total')->format('number'),
                    PivotMeasure::count('orders', null, 'Orders'),
                ])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue']),
        ];
    }
}

final class PivotHttpTruncatedRowsColsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return (new PivotHttpOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return [
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('currency', 'Currency'),
                ])
                ->measures([PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue'])
                ->maxRows(2)
                ->maxColumns(1)
                ->maxCells(10),
        ];
    }
}

final class PivotHttpTruncatedCellsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return (new PivotHttpOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return [
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('currency', 'Currency'),
                ])
                ->measures([PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue'])
                ->maxRows(5)
                ->maxColumns(5)
                ->maxCells(2),
        ];
    }
}

final class PivotHttpEmbedDeniedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function viewModes(): array
    {
        return [
            PivotView::make()
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('currency', 'Currency'),
                ])
                ->measures([PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue']),
        ];
    }
}

final class PivotHttpEmbedAllowedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(enabled: true, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('internal_secret')->sensitive(),
        ];
    }

    public function viewModes(): array
    {
        return [
            PivotView::make()
                ->allowInEmbeds(true)
                ->dimensions([
                    PivotDimension::make('status', 'Status'),
                    PivotDimension::make('currency', 'Currency'),
                    PivotDimension::make('secret_dim', 'Secret', 'internal_secret'),
                ])
                ->measures([
                    PivotMeasure::sum('revenue', 'amount_cents', 'Revenue'),
                    PivotMeasure::sum('secret_sum', 'internal_secret', 'Secret Sum'),
                ])
                ->defaultRows(['status'])
                ->defaultColumns(['currency'])
                ->defaultMeasures(['revenue']),
        ];
    }
}

final class PivotHttpQueryBuilderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders'), 'id');
    }

    public function columns(): array
    {
        return (new PivotHttpOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotHttpOrdersTable)->viewModes();
    }
}

final class PivotHttpCollectionTable extends AbstractTable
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

    public function columns(): array
    {
        return (new PivotHttpOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotHttpOrdersTable)->viewModes();
    }
}

final class PivotHttpUnsupportedDataSourceTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return new class implements DataSource
        {
            public function capabilities(): DataSourceCapabilities
            {
                return new DataSourceCapabilities;
            }

            public function execute(object $context): DataSourceResult
            {
                return new DataSourceResult(collect(), PaginationMode::None, 1, 0, 0, false, false, 1, null, null, null, null, false, false);
            }

            public function findRow(string $rowKey, object $context): mixed
            {
                return null;
            }

            public function cursor(object $context): iterable
            {
                return [];
            }

            public function summarize(object $context, array $summaries): array
            {
                return [];
            }

            public function groupCounts(object $context, object $group, array $summaries): array
            {
                return [];
            }

            public function tabCounts(object $context, array $tabs): array
            {
                return [];
            }

            public function chartSeries(object $context, array $charts): array
            {
                return [];
            }

            public function distinctOptions(object $context, string $column, string $search, int $limit): array
            {
                return [];
            }
        };
    }

    public function columns(): array
    {
        return (new PivotHttpOrdersTable)->columns();
    }

    public function viewModes(): array
    {
        return (new PivotHttpOrdersTable)->viewModes();
    }
}
