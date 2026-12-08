<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class RowLockManagerBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    private function installCountingLockStore(): CacheRepository
    {
        $spy = new class(new ArrayStore) extends CacheRepository
        {
            public int $getCalls = 0;

            public int $manyCalls = 0;

            /** @var list<list<string>> */
            public array $manyKeyBatches = [];

            /** @var list<string> */
            public array $forgottenKeys = [];

            public function get($key, $default = null): mixed
            {
                $this->getCalls++;

                return parent::get($key, $default);
            }

            /**
             * @param  array<int|string, string>  $keys
             * @return array<string, mixed>
             */
            public function many(array $keys): array
            {
                $this->manyCalls++;
                $this->manyKeyBatches[] = array_values($keys);

                return parent::many($keys);
            }

            public function forget($key): bool
            {
                $this->forgottenKeys[] = (string) $key;

                return parent::forget($key);
            }

            public function resetCounters(): void
            {
                $this->getCalls = 0;
                $this->manyCalls = 0;
                $this->manyKeyBatches = [];
                $this->forgottenKeys = [];
            }
        };

        Cache::extend('spec03_counting_locks', static fn (): CacheRepository => $spy);
        config()->set('cache.stores.spec03_counting_locks', ['driver' => 'spec03_counting_locks']);
        config()->set('tabula.locking.cache_store', 'spec03_counting_locks');
        Cache::forgetDriver('spec03_counting_locks');

        return $spy;
    }

    public function test_locks_for_rows_batches_100_ids_into_one_many_call_evicts_expired_and_matches_other_holder(): void
    {
        $spy = $this->installCountingLockStore();
        $manager = $this->app->make(RowLockManager::class);

        $alice = new GenericUser(['id' => 10, 'name' => 'Alice']);
        $bob = new GenericUser(['id' => 20, 'name' => 'Bob']);

        $aliceReq = Request::create('/orders');
        $aliceReq->setUserResolver(static fn (): GenericUser => $alice);

        $bobReq = Request::create('/orders');
        $bobReq->setUserResolver(static fn (): GenericUser => $bob);

        for ($i = 1; $i <= 20; $i++) {
            $manager->acquire('orders', $i, $aliceReq, ttlSeconds: 120, blockOtherEditors: true);
        }

        for ($i = 21; $i <= 40; $i++) {
            $manager->acquire('orders', $i, $bobReq, ttlSeconds: 120, blockOtherEditors: true);
        }

        $expiredIso = CarbonImmutable::now('UTC')->subSeconds(30)->toIso8601ZuluString();

        for ($i = 41; $i <= 55; $i++) {
            $spy->put('tabula:row_lock:'.hash('sha256', "orders|{$i}"), [
                'user_id' => 20,
                'name' => 'Bob',
                'expires_at' => $expiredIso,
            ], 60);
        }

        for ($i = 56; $i <= 65; $i++) {
            $spy->put('tabula:row_lock:'.hash('sha256', "orders|{$i}"), 'malformed', 60);
        }

        $ids = array_merge(range(1, 100), [1, 21, 50]);
        $spy->resetCounters();

        $batch = $manager->locksForRows('orders', $ids, $aliceReq);

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(0, $spy->getCalls);
        $this->assertCount(100, $spy->manyKeyBatches[0]);
        $this->assertCount(25, $spy->forgottenKeys);

        for ($i = 41; $i <= 65; $i++) {
            $key = 'tabula:row_lock:'.hash('sha256', "orders|{$i}");
            $this->assertContains($key, $spy->forgottenKeys);
            $this->assertNull($spy->get($key));
        }

        for ($i = 66; $i <= 100; $i++) {
            $key = 'tabula:row_lock:'.hash('sha256', "orders|{$i}");
            $this->assertNotContains($key, $spy->forgottenKeys);
        }

        $spy->resetCounters();

        foreach (range(1, 100) as $id) {
            $this->assertSame($manager->otherHolder('orders', $id, $aliceReq), $batch[(string) $id]);
        }
    }

    public function test_batch_component_interaction_prefetches_locks_once_in_both_modes(): void
    {
        $spy = $this->installCountingLockStore();
        $manager = $this->app->make(RowLockManager::class);

        $alice = new GenericUser(['id' => 10, 'name' => 'Alice']);
        $bob = new GenericUser(['id' => 20, 'name' => 'Bob']);

        $orders = [];

        for ($i = 1; $i <= 5; $i++) {
            $orders[] = Order::create(['order_number' => "LOCK-{$i}", 'notes' => 'Original']);
        }

        Route::table('/spec03-batch-tx', Spec03TxBatchLockedOrdersTable::class)->name('spec03.batch.tx');
        Route::table('/spec03-batch-partial', Spec03PartialBatchLockedOrdersTable::class)->name('spec03.batch.partial');

        $bobReq = Request::create('/spec03-batch-tx');
        $bobReq->setUserResolver(static fn (): GenericUser => $bob);
        $manager->acquire((new Spec03TxBatchLockedOrdersTable)->name(), $orders[1]->id, $bobReq, 120, blockOtherEditors: true);
        $manager->acquire((new Spec03PartialBatchLockedOrdersTable)->name(), $orders[1]->id, $bobReq, 120, blockOtherEditors: true);

        $rowsTx = $this->actingAs($alice)->getJson('/spec03-batch-tx')->assertOk()->json('data');
        $changesTx = array_map(static fn (array $r): array => [
            'row_key' => $r['_key'],
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated TX'],
        ], $rowsTx);

        $unlockedChangesTx = array_values(array_filter(
            $changesTx,
            static fn (int $idx): bool => $idx !== 1,
            ARRAY_FILTER_USE_KEY,
        ));
        $spy->resetCounters();

        $this->actingAs($alice)
            ->postJson('/spec03-batch-tx/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $unlockedChangesTx,
            ], ['Precognition' => 'true'])
            ->assertStatus(204);

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(0, $spy->getCalls);

        $spy->resetCounters();

        $this->actingAs($alice)
            ->postJson('/spec03-batch-tx/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $changesTx,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'row_locked')
            ->assertJsonPath('conflicts.0.index', 1);

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(1, $spy->getCalls);

        $rowsPartial = $this->actingAs($alice)->getJson('/spec03-batch-partial')->assertOk()->json('data');
        $changesPartial = array_map(static fn (array $r): array => [
            'row_key' => $r['_key'],
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated Partial'],
        ], $rowsPartial);

        $unlockedChangesPartial = array_values(array_filter(
            $changesPartial,
            static fn (int $idx): bool => $idx !== 1,
            ARRAY_FILTER_USE_KEY,
        ));
        $spy->resetCounters();

        $this->actingAs($alice)
            ->postJson('/spec03-batch-partial/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $unlockedChangesPartial,
            ], ['Precognition' => 'true'])
            ->assertStatus(204);

        $this->assertSame(1, $spy->manyCalls);
        $this->assertSame(0, $spy->getCalls);

        $spy->resetCounters();

        $partialRes = $this->actingAs($alice)
            ->postJson('/spec03-batch-partial/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $changesPartial,
            ])
            ->assertOk()
            ->assertJsonPath('partial', true)
            ->assertJsonPath('count', 4);

        $this->assertCount(1, $partialRes->json('conflicts'));
        $this->assertSame(1, $spy->manyCalls);
    }
}

class Spec03TxBatchLockedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(
                EditableTextCell::make()->rules(['required', 'string', 'max:120']),
            ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowGuestMutations()
            ->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 20)
            ->lockOnEdit(ttlSeconds: 120, blockOtherEditors: true);
    }
}

final class Spec03PartialBatchLockedOrdersTable extends Spec03TxBatchLockedOrdersTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->allowGuestMutations()
            ->allowBatchCellEditing(enabled: true, transactional: false, maxChangesPerBatch: 20)
            ->lockOnEdit(ttlSeconds: 120, blockOtherEditors: true);
    }
}
