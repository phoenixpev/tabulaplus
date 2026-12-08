<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Query\QueryCacheBuffer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class QueryCacheBufferBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    private function installCountingCacheStore(): object
    {
        $spy = new class(new ArrayStore) extends CacheRepository
        {
            public int $getCalls = 0;

            public int $nonIndexGetCalls = 0;

            public int $manyCalls = 0;

            /** @var list<list<string>> */
            public array $manyBatches = [];

            public function get($key, $default = null): mixed
            {
                $this->getCalls++;

                if (! str_starts_with((string) $key, 'tabula:query_cache_index:')) {
                    $this->nonIndexGetCalls++;
                }

                return parent::get($key, $default);
            }

            /**
             * @param  array<int|string, string>  $keys
             * @return array<string, mixed>
             */
            public function many(array $keys): array
            {
                $this->manyCalls++;
                $this->manyBatches[] = array_values($keys);

                return parent::many($keys);
            }

            public function resetCounters(): void
            {
                $this->getCalls = 0;
                $this->nonIndexGetCalls = 0;
                $this->manyCalls = 0;
                $this->manyBatches = [];
            }
        };

        $factory = $this->app->make('cache');
        $storeResolves = 0;

        $wrappedFactory = new class($factory, $spy, $storeResolves) implements CacheFactory
        {
            public function __construct(
                private readonly CacheFactory $inner,
                private readonly CacheRepository $spy,
                public int &$storeResolves,
            ) {}

            public function store($name = null): CacheRepository
            {
                if ($name === 'spec03_counting_qcb') {
                    $this->storeResolves++;

                    return $this->spy;
                }

                return $this->inner->store($name);
            }
        };

        $this->app->instance('cache', $wrappedFactory);
        Cache::swap($wrappedFactory);
        config()->set('tabula.cache.store', 'spec03_counting_qcb');

        return (object) [
            'spy' => $spy,
            'storeResolves' => &$storeResolves,
        ];
    }

    public function test_query_cache_buffer_memoizes_store_batches_preload_many_and_tracks_misses(): void
    {
        $harness = $this->installCountingCacheStore();
        $spy = $harness->spy;

        $spy->put('k_hit_1', ['pending' => 5], 60);
        $spy->put('k_hit_2', 42, 60);

        $buffer = new QueryCacheBuffer('orders_test', 'spec03_counting_qcb');

        // 1. Preload 4 keys (2 hits, 2 misses, plus duplicate) -> 1 many() call, 0 get() calls, 1 store() resolve.
        $buffer->preloadMany(['k_hit_1', 'k_miss_1', 'k_hit_2', 'k_miss_2', 'k_hit_1']);

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(0, $spy->getCalls);
        $this->assertSame(1, $harness->storeResolves);
        $this->assertSame(['k_hit_1', 'k_miss_1', 'k_hit_2', 'k_miss_2'], $spy->manyBatches[0]);

        // 2. Repeated preload / preloadMany on already-seen hits and misses skips store reads completely.
        $buffer->preload('k_hit_1');
        $buffer->preload('k_miss_1');
        $buffer->preloadMany(['k_hit_1', 'k_hit_2', 'k_miss_1', 'k_miss_2']);

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(0, $spy->getCalls);

        // 3. resolveOrDefer serves hits without invoking resolver and defers misses.
        $resolverCalls = 0;
        $hitVal = $buffer->resolveOrDefer('k_hit_1', 60, static function () use (&$resolverCalls): array {
            $resolverCalls++;

            return [];
        });
        $this->assertSame(['pending' => 5], $hitVal);
        $this->assertSame(0, $resolverCalls);

        $missVal = $buffer->resolveOrDefer('k_miss_1', 60, static function () use (&$resolverCalls): int {
            $resolverCalls++;

            return 99;
        });
        $this->assertSame(99, $missVal);
        $this->assertSame(1, $resolverCalls);

        // Store is still resolved only once across preloadMany + resolveOrDefer + flushWrites.
        $buffer->flushWrites();
        $this->assertSame(1, $harness->storeResolves);

        // 4. After flushWrites(), k_miss_1 is no longer tracked as a miss so preload() reads the newly flushed value.
        $spy->resetCounters();
        $buffer->preload('k_miss_1');
        $this->assertSame(1, $spy->getCalls);
        $this->assertSame(99, $buffer->resolveOrDefer('k_miss_1', 60, static fn (): int => -1));
    }

    public function test_tab_count_resolver_preload_cache_batches_all_group_and_individual_keys_into_one_many_call(): void
    {
        $harness = $this->installCountingCacheStore();
        $spy = $harness->spy;

        for ($i = 1; $i <= 3; $i++) {
            Order::create([
                'order_number' => "QCB-P-{$i}",
                'status' => 'pending',
                'currency' => 'USD',
                'amount_cents' => 2500,
            ]);
        }

        for ($i = 1; $i <= 2; $i++) {
            Order::create([
                'order_number' => "QCB-C-{$i}",
                'status' => 'completed',
                'currency' => 'EUR',
                'amount_cents' => 2500,
            ]);
        }

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')
                        ->query(static fn (Builder $q): Builder => $q)
                        ->withCounts(true)
                        ->cacheCountsSeconds(60),
                    TableTab::make('high_value', 'High Value')
                        ->query(static fn (Builder $q): Builder => $q->where('amount_cents', '>=', 1000))
                        ->withCounts(true)
                        ->cacheCountsSeconds(60),
                    TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->cacheCountsSeconds(60),
                    TableTab::make('completed', 'Completed')->matchesValue('status', 'completed')->cacheCountsSeconds(60),
                    TableTab::make('usd', 'USD')->matchesValue('currency', 'USD')->cacheCountsSeconds(60),
                ];
            }
        };

        $config = $table->resolveConfig();
        $request = Request::create('/orders', 'GET');
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState,
            request: $request,
            visibleColumns: $table->columns(),
            visibleFilters: [],
        );

        $resolver = new TabCountResolver;
        $engine = $this->app->make(TableQueryEngine::class);

        // Cold cache: 2 grouped columns (status, currency) + 2 individual tabs (all, high_value) = 4 keys in 1 many() call.
        $spy->resetCounters();
        $counts = $resolver->resolve($engine, $context, $table->tabs());

        $this->assertSame(1, $spy->manyCalls, 'TabCountResolver::preloadCache must issue 1 many() call.');
        $this->assertSame(0, $spy->nonIndexGetCalls, 'TabCountResolver::preloadCache must issue 0 tab-key get() calls.');
        $this->assertCount(4, $spy->manyBatches[0]);
        $this->assertSame(5, $counts['all']);
        $this->assertSame(3, $counts['pending']);
        $this->assertSame(2, $counts['completed']);
        $this->assertSame(3, $counts['usd']);

        // Warm cache: 1 many() call, 0 get() calls, 0 SQL queries.
        $spy->resetCounters();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $warmCounts = $resolver->resolve($engine, $context, $table->tabs());

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(0, $spy->getCalls);
        $this->assertCount(0, $queries);
        $this->assertSame($counts, $warmCounts);
    }
}
