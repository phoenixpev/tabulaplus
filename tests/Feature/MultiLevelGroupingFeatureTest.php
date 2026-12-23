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
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\DateBucket;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableRequestValidator;
use Tabula\Summaries\Average;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class MultiLevelGroupingFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_single_level_group_by_remains_backwards_compatible_without_tree_keys(): void
    {
        Order::create(['order_number' => 'MLG-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1500]);
        Order::create(['order_number' => 'MLG-2', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 4500]);

        Route::table('/mlg-bc', MlgHttpOrdersTable::class)->name('mlg.bc');

        $res = $this->getJson('/mlg-bc?group_by=status');
        $res->assertOk()
            ->assertJsonPath('state.group_by', 'status')
            ->assertJsonPath('schema.max_group_levels', 3)
            ->assertJsonPath('schema.capabilities.multi_level_grouping', true)
            ->assertJsonCount(2, 'groups');

        $this->assertArrayNotHasKey('group_by_levels', $res->json('state'));
        $this->assertArrayNotHasKey('groups_truncated', $res->json('meta'));

        foreach ($res->json('groups') as $group) {
            $this->assertArrayNotHasKey('depth', $group);
            $this->assertArrayNotHasKey('path', $group);
            $this->assertArrayNotHasKey('path_keys', $group);
            $this->assertArrayNotHasKey('group_by_key', $group);
            $this->assertArrayNotHasKey('children', $group);
        }

        foreach ($res->json('data') as $row) {
            $this->assertArrayNotHasKey('_group_path', $row['meta'] ?? []);
        }
    }

    public function test_csv_and_array_multi_level_group_by_produce_weighted_averages_and_datasource_parity(): void
    {
        // pending: USD = 1 row (1000), EUR = 3 rows (3000 each)
        // Unweighted average of child averages would be (1000 + 3000) / 2 = 2000;
        // weighted average MUST be (1000 + 3000 + 3000 + 3000) / 4 = 2500.
        $seed = [
            ['order_number' => 'MLG-W1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 10:00:00', 'metadata' => ['region' => 'US']],
            ['order_number' => 'MLG-W2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-02 10:00:00', 'metadata' => ['region' => 'EU']],
            ['order_number' => 'MLG-W3', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-03 10:00:00', 'metadata' => ['region' => 'EU']],
            ['order_number' => 'MLG-W4', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 3000, 'ordered_at' => '2026-10-04 10:00:00', 'metadata' => ['region' => 'APAC']],
            ['order_number' => 'MLG-W5', 'status' => 'completed', 'currency' => 'USD', 'amount_cents' => 5000, 'ordered_at' => '2026-10-05 10:00:00', 'metadata' => ['region' => 'US']],
        ];

        foreach ($seed as $row) {
            Order::create($row);
        }

        Route::table('/mlg-multi', MlgHttpOrdersTable::class)->name('mlg.multi');
        Route::table('/mlg-qb', MlgHttpQueryBuilderTable::class)->name('mlg.qb');
        $this->app->bind(MlgHttpCollectionTable::class, static fn (): MlgHttpCollectionTable => new MlgHttpCollectionTable(collect($seed)));
        Route::table('/mlg-coll', MlgHttpCollectionTable::class)->name('mlg.coll');

        $csvRes = $this->getJson('/mlg-multi?group_by=status,currency');
        $arrayRes = $this->getJson('/mlg-multi?group_by[]=status&group_by[]=currency');

        $csvRes->assertOk()
            ->assertJsonPath('state.group_by', 'status,currency')
            ->assertJsonPath('state.group_by_levels', ['status', 'currency']);

        $arrayRes->assertOk()
            ->assertJsonPath('state.group_by', 'status,currency')
            ->assertJsonPath('state.group_by_levels', ['status', 'currency']);

        $this->assertSame($csvRes->json('groups'), $arrayRes->json('groups'));

        foreach (['eloquent' => $csvRes, 'query_builder' => $this->getJson('/mlg-qb?group_by=status,currency')->assertOk(), 'collection' => $this->getJson('/mlg-coll?group_by=status,currency')->assertOk()] as $source => $res) {
            $groups = collect($res->json('groups'));
            $pending = $groups->firstWhere('key', 'pending');
            $this->assertNotNull($pending, $source);
            $this->assertSame(0, $pending['depth'], $source);
            $this->assertSame('pending', $pending['path'], $source);
            $this->assertSame(['pending'], $pending['path_keys'], $source);
            $this->assertSame('status', $pending['group_by_key'], $source);
            $this->assertSame(4, $pending['count'], $source);
            $this->assertSame(10000, $pending['summaries']['amount_cents'][0]['value'], $source);
            $this->assertEquals(2500, $pending['summaries']['amount_cents'][1]['value'], $source);
            $this->assertSame(1000, $pending['summaries']['amount_cents'][2]['value'], $source);
            $this->assertSame(3000, $pending['summaries']['amount_cents'][3]['value'], $source);
            $this->assertCount(2, $pending['children'], $source);

            $eurChild = collect($pending['children'])->firstWhere('key', 'EUR');
            $this->assertNotNull($eurChild, $source);
            $this->assertSame(1, $eurChild['depth'], $source);
            $this->assertSame('pending/EUR', $eurChild['path'], $source);
            $this->assertSame(['pending', 'EUR'], $eurChild['path_keys'], $source);
            $this->assertSame('currency', $eurChild['group_by_key'], $source);
            $this->assertSame(3, $eurChild['count'], $source);
            $this->assertSame(9000, $eurChild['summaries']['amount_cents'][0]['value'], $source);
            $this->assertEquals(3000, $eurChild['summaries']['amount_cents'][1]['value'], $source);
        }

        // Three-level nesting respects maxGroupLevels(3).
        $threeLevel = $this->getJson('/mlg-multi?group_by=status,currency,region');
        $threeLevel->assertOk()
            ->assertJsonPath('state.group_by', 'status,currency,region')
            ->assertJsonPath('state.group_by_levels', ['status', 'currency', 'region']);

        $pendingRoot = collect($threeLevel->json('groups'))->firstWhere('key', 'pending');
        $eurBranch = collect($pendingRoot['children'])->firstWhere('key', 'EUR');
        $this->assertCount(2, $eurBranch['children']);
        $apacLeaf = collect($eurBranch['children'])->firstWhere('key', 'APAC');
        $this->assertSame(2, $apacLeaf['depth']);
        $this->assertSame('pending/EUR/APAC', $apacLeaf['path']);
        $this->assertSame(['pending', 'EUR', 'APAC'], $apacLeaf['path_keys']);
        $this->assertSame('region', $apacLeaf['group_by_key']);
    }

    public function test_date_bucket_json_path_null_and_special_char_paths_match_row_meta(): void
    {
        Order::create([
            'order_number' => 'MLG-P1',
            'status' => 'pending',
            'currency' => 'USD',
            'amount_cents' => 1200,
            'ordered_at' => '2026-10-05 10:00:00',
            'metadata' => ['region' => 'US/East'],
        ]);
        Order::create([
            'order_number' => 'MLG-P2',
            'status' => 'pending',
            'currency' => 'USD',
            'amount_cents' => 800,
            'ordered_at' => '2026-10-18 10:00:00',
            'metadata' => ['region' => 'EU North'],
        ]);
        Order::create([
            'order_number' => 'MLG-P3',
            'status' => 'completed',
            'currency' => 'USD',
            'amount_cents' => 500,
            'ordered_at' => '2026-10-20 10:00:00',
            'metadata' => ['region' => null],
        ]);

        Route::table('/mlg-paths', MlgHttpOrdersTable::class)->name('mlg.paths');

        $res = $this->getJson('/mlg-paths?group_by=ordered_month,region');
        $res->assertOk();

        $october = collect($res->json('groups'))->firstWhere('key', '2026-10');
        $this->assertNotNull($october);
        $this->assertCount(3, $october['children']);

        $leafPaths = array_column($october['children'], 'path');
        sort($leafPaths);
        $this->assertSame([
            '2026-10/EU%20North',
            '2026-10/US%2FEast',
            '2026-10/__null__',
        ], $leafPaths);

        $nullLeaf = collect($october['children'])->firstWhere('path', '2026-10/__null__');
        $this->assertSame(['2026-10', ''], $nullLeaf['path_keys']);

        $slashLeaf = collect($october['children'])->firstWhere('path', '2026-10/US%2FEast');
        $this->assertSame(['2026-10', 'US/East'], $slashLeaf['path_keys']);

        $rowPathsByOrder = collect($res->json('data'))
            ->mapWithKeys(static fn (array $row): array => [
                (string) $row['cells']['order_number'] => (string) ($row['meta']['_group_path'] ?? ''),
            ])
            ->all();

        ksort($rowPathsByOrder);

        $this->assertSame([
            'MLG-P1' => '2026-10/US%2FEast',
            'MLG-P2' => '2026-10/EU%20North',
            'MLG-P3' => '2026-10/__null__',
        ], $rowPathsByOrder);

        // Verify all DateBucket variants execute cleanly on SQLite (:memory:).
        foreach (['ordered_day', 'ordered_week', 'ordered_month', 'ordered_quarter', 'ordered_year'] as $bucketKey) {
            $bucketRes = $this->getJson("/mlg-paths?group_by={$bucketKey},status");
            $bucketRes->assertOk();
            $this->assertNotEmpty($bucketRes->json('groups'), "Expected groups for {$bucketKey}");
            $this->assertNotEmpty($bucketRes->json('data.0.meta._group_path'), "Expected _group_path for {$bucketKey}");
        }
    }

    public function test_validation_rejects_max_levels_duplicates_unknown_unauthorized_and_web_falls_back(): void
    {
        Order::create(['order_number' => 'MLG-V1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 100]);

        Route::table('/mlg-capped', MlgHttpCappedOrdersTable::class)->name('mlg.capped');

        // Exceeds maxGroupLevels(2)
        $this->getJson('/mlg-capped?group_by=status,currency,ordered_month')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_by']);

        // Duplicate keys
        $this->getJson('/mlg-capped?group_by=status,status')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_by.0', 'group_by.1']);

        // Unknown key
        $this->getJson('/mlg-capped?group_by=status,nonexistent')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_by.1']);

        // Unauthorized group
        $this->getJson('/mlg-capped?group_by=status,hidden_group')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_by.1']);

        // Web visit fallback drops invalid group_by instead of throwing 422.
        $table = new MlgHttpCappedOrdersTable;
        $config = $table->resolveConfig();
        $webRequest = Request::create('/mlg-capped?group_by=status,nonexistent', 'GET');
        $webState = $this->app->make(TableRequestValidator::class)->validate($table, $config, $webRequest, isWebPageVisit: true);
        $this->assertNull($webState->groupBy);
        $this->assertSame([], $webState->groupByLevels());
    }

    public function test_max_groups_cap_sets_groups_truncated_and_include_counts_skips_groups(): void
    {
        config()->set('tabula.grouping.max_groups', 2);

        Order::create(['order_number' => 'MLG-T1', 'status' => 'a', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'MLG-T2', 'status' => 'b', 'currency' => 'EUR', 'amount_cents' => 200]);
        Order::create(['order_number' => 'MLG-T3', 'status' => 'c', 'currency' => 'GBP', 'amount_cents' => 300]);
        Order::create(['order_number' => 'MLG-T4', 'status' => 'a', 'currency' => 'JPY', 'amount_cents' => 400]);

        Route::table('/mlg-trunc', MlgHttpOrdersTable::class)->name('mlg.trunc');

        $res = $this->getJson('/mlg-trunc?group_by=status,currency');
        $res->assertOk()
            ->assertJsonPath('meta.groups_truncated', true);

        $leafCount = 0;
        foreach ($res->json('groups') as $parent) {
            $leafCount += count($parent['children'] ?? []);
        }
        $this->assertSame(2, $leafCount);

        $countsOnly = $this->getJson('/mlg-trunc?group_by=status,currency&include=counts');
        $countsOnly->assertOk()
            ->assertJsonPath('groups', []);
    }

    public function test_embed_strips_sensitive_group_options_and_rejects_sensitive_levels(): void
    {
        Order::create([
            'order_number' => 'MLG-E1',
            'status' => 'pending',
            'currency' => 'USD',
            'amount_cents' => 1000,
            'internal_secret' => 'TOP-SECRET',
        ]);

        Route::table('/mlg-embed', MlgHttpEmbedOrdersTable::class)->name('mlg.embed');

        // Default embed payload omits sensitive group option.
        $defaultUrl = MlgHttpEmbedOrdersTable::signedEmbedUrl(ttlMinutes: 10);
        $defaultRes = $this->getJson($defaultUrl)->assertOk();
        $optionKeys = array_column($defaultRes->json('schema.group_by_options'), 'key');
        $this->assertContains('status', $optionKeys);
        $this->assertContains('currency', $optionKeys);
        $this->assertNotContains('secret_group', $optionKeys);

        // Sensitive group at depth 1 or depth 0 is rejected with 422.
        $badSecondLevel = MlgHttpEmbedOrdersTable::signedEmbedUrl(params: ['group_by' => 'status,secret_group'], ttlMinutes: 10);
        $this->getJson($badSecondLevel)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_by']);

        $badFirstLevel = MlgHttpEmbedOrdersTable::signedEmbedUrl(params: ['group_by' => 'secret_group,status'], ttlMinutes: 10);
        $this->getJson($badFirstLevel)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_by']);

        // Non-sensitive multi-level grouping works in embeds.
        $safeUrl = MlgHttpEmbedOrdersTable::signedEmbedUrl(params: ['group_by' => 'status,currency'], ttlMinutes: 10);
        $this->getJson($safeUrl)
            ->assertOk()
            ->assertJsonPath('state.group_by_levels', ['status', 'currency'])
            ->assertJsonPath('groups.0.children.0.path', 'pending/USD');
    }

    public function test_saved_view_persists_and_reloads_multi_level_group_by(): void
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

        Order::create(['order_number' => 'MLG-S1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'MLG-S2', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 2000]);

        $user = new class extends User {};
        $user->id = 77;
        $user->exists = true;

        Route::table('/mlg-saved', MlgHttpOrdersTable::class)->name('mlg.saved');

        $csvSave = $this->actingAs($user)->postJson('/mlg-saved/set', [
            'operation' => 'save_view',
            'name' => 'Status by Currency CSV',
            'state' => [
                'group_by' => 'status,currency',
            ],
        ], ['Idempotency-Key' => 'mlg-save-csv-1']);
        $csvSave->assertCreated();
        $csvViewId = (string) $csvSave->json('view.id');
        $this->assertNotSame('', $csvViewId);

        $this->actingAs($user)->getJson('/mlg-saved?view='.$csvViewId)
            ->assertOk()
            ->assertJsonPath('state.group_by', 'status,currency')
            ->assertJsonPath('state.group_by_levels', ['status', 'currency'])
            ->assertJsonPath('groups.0.children.0.depth', 1);

        $arrSave = $this->actingAs($user)->postJson('/mlg-saved/set', [
            'operation' => 'save_view',
            'name' => 'Status by Currency Array',
            'state' => [
                'group_by' => ['status', 'currency'],
            ],
        ], ['Idempotency-Key' => 'mlg-save-arr-1']);
        $arrSave->assertCreated();
        $arrViewId = (string) $arrSave->json('view.id');

        $this->actingAs($user)->getJson('/mlg-saved?view='.$arrViewId)
            ->assertOk()
            ->assertJsonPath('state.group_by', 'status,currency')
            ->assertJsonPath('state.group_by_levels', ['status', 'currency']);
    }
}

final class MlgHttpOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(3);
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
                    Min::make()->label('Min'),
                    Max::make()->label('Max'),
                ]),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
            RowGroup::make('region', 'Region')->jsonPath('metadata->region'),
            RowGroup::date('ordered_at', 'Order Day', DateBucket::Day, 'ordered_day'),
            RowGroup::date('ordered_at', 'Order Week', DateBucket::Week, 'ordered_week'),
            RowGroup::date('ordered_at', 'Order Month', DateBucket::Month, 'ordered_month'),
            RowGroup::date('ordered_at', 'Order Quarter', DateBucket::Quarter, 'ordered_quarter'),
            RowGroup::date('ordered_at', 'Order Year', DateBucket::Year, 'ordered_year'),
        ];
    }
}

final class MlgHttpCappedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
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
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
            RowGroup::date('ordered_at', 'Order Month', DateBucket::Month, 'ordered_month'),
            RowGroup::make('hidden_group', 'Hidden')->column('status')->authorize(false),
        ];
    }
}

final class MlgHttpEmbedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(3)
            ->publicEmbed(enabled: true, stripSensitiveColumns: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            TextColumn::make('internal_secret')->sensitive(),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
            RowGroup::make('secret_group', 'Secret')->column('internal_secret'),
        ];
    }
}

final class MlgHttpQueryBuilderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders'), 'id');
    }

    public function configure(TableConfig $config): void
    {
        $config->maxGroupLevels(3);
    }

    public function columns(): array
    {
        return (new MlgHttpOrdersTable)->columns();
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
        ];
    }
}

final class MlgHttpCollectionTable extends AbstractTable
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
        $config->maxGroupLevels(3)
            ->rowKey('order_number');
    }

    public function columns(): array
    {
        return (new MlgHttpOrdersTable)->columns();
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::make('currency', 'Currency'),
        ];
    }
}
