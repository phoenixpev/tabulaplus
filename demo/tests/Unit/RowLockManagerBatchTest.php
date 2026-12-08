<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tests\TestCase;

final class RowLockManagerBatchTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_locks_for_rows_batches_100_ids_into_one_many_call_evicts_expired_and_malformed_and_matches_other_holder(): void
    {
        $spy = $this->installCountingLockStore();
        $manager = $this->app->make(RowLockManager::class);

        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $aliceReq = Request::create('/orders');
        $aliceReq->setUserResolver(static fn (): User => $alice);

        $bobReq = Request::create('/orders');
        $bobReq->setUserResolver(static fn (): User => $bob);

        // Seed locks across 100 IDs:
        // - 1..20: owned by Alice (current actor -> omitted as null)
        // - 21..40: owned by Bob (active -> returned)
        // - 41..55: expired locks (evicted via forget(), returned as null)
        // - 56..65: malformed non-array / incomplete payloads (evicted via forget(), returned as null)
        // - 66..100: cache misses (null without forget())
        for ($i = 1; $i <= 20; $i++) {
            $manager->acquire('orders', $i, $aliceReq, ttlSeconds: 120, blockOtherEditors: true);
        }

        for ($i = 21; $i <= 40; $i++) {
            $manager->acquire('orders', $i, $bobReq, ttlSeconds: 120, blockOtherEditors: true);
        }

        $expiredIso = CarbonImmutable::now('UTC')->subSeconds(30)->toIso8601ZuluString();

        for ($i = 41; $i <= 55; $i++) {
            $spy->put('tabula:row_lock:'.hash('sha256', "orders|{$i}"), [
                'user_id' => $bob->id,
                'name' => 'Bob',
                'expires_at' => $expiredIso,
            ], 60);
        }

        for ($i = 56; $i <= 60; $i++) {
            $spy->put('tabula:row_lock:'.hash('sha256', "orders|{$i}"), 'corrupted-string', 60);
        }

        for ($i = 61; $i <= 65; $i++) {
            $spy->put('tabula:row_lock:'.hash('sha256', "orders|{$i}"), ['user_id' => $bob->id], 60);
        }

        // Include duplicates in input IDs (103 total items -> 100 unique keys).
        $ids = array_merge(range(1, 100), [1, 21, 50]);

        $spy->resetCounters();

        $batch = $manager->locksForRows('orders', $ids, $aliceReq);

        $this->assertSame(1, $spy->manyCalls, 'Expected exactly 1 CacheRepository::many() call.');
        $this->assertSame(0, $spy->getCalls, 'Expected 0 CacheRepository::get() calls.');
        $this->assertCount(100, $spy->manyKeyBatches[0], 'Expected deduplicated 100 keys in many().');
        $this->assertCount(25, $spy->forgottenKeys, 'Expected 15 expired + 10 malformed keys evicted via forget().');

        // Verify exact eviction in underlying store and no forget() on misses (66..100).
        for ($i = 41; $i <= 65; $i++) {
            $key = 'tabula:row_lock:'.hash('sha256', "orders|{$i}");
            $this->assertContains($key, $spy->forgottenKeys);
            $this->assertNull($spy->get($key));
        }

        for ($i = 66; $i <= 100; $i++) {
            $key = 'tabula:row_lock:'.hash('sha256', "orders|{$i}");
            $this->assertNotContains($key, $spy->forgottenKeys);
        }

        // Verify parity with otherHolder() across all 100 IDs.
        $spy->resetCounters();

        foreach (range(1, 100) as $id) {
            $expected = $manager->otherHolder('orders', $id, $aliceReq);
            $this->assertSame($expected, $batch[(string) $id], "Mismatch on row ID {$id}.");
        }
    }

    public function test_batch_component_interaction_prefetches_locks_once_in_both_transactional_and_partial_modes(): void
    {
        $spy = $this->installCountingLockStore();
        $manager = $this->app->make(RowLockManager::class);

        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create(['name' => 'Bob']);

        $orders = Order::factory()->count(5)->create(['customer_name' => 'Original']);

        Route::table('/spec03-batch-tx', Spec03TxBatchLockedTable::class)->name('spec03.batch.tx');
        Route::table('/spec03-batch-partial', Spec03PartialBatchLockedTable::class)->name('spec03.batch.partial');

        // Bob locks order #2 so both endpoints hit row_locked conflict cleanly.
        $bobReq = Request::create('/spec03-batch-tx');
        $bobReq->setUserResolver(static fn (): User => $bob);
        $manager->acquire((new Spec03TxBatchLockedTable)->name(), $orders[1]->id, $bobReq, 120, blockOtherEditors: true);
        $manager->acquire((new Spec03PartialBatchLockedTable)->name(), $orders[1]->id, $bobReq, 120, blockOtherEditors: true);

        $rowsTx = $this->actingAs($alice)->getJson('/spec03-batch-tx')->assertOk()->json('data');
        $changesTx = [];

        foreach ($rowsTx as $r) {
            $changesTx[] = [
                'row_key' => $r['_key'],
                'column' => 'customer_name',
                'interaction' => 'update',
                'payload' => ['value' => 'Updated TX'],
            ];
        }

        // Precognition batch check over 5 unlocked rows: 1 many() call, 0 get() calls!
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

        $this->assertSame(1, $spy->manyCalls, 'Transactional batch edit must pre-fetch locks via 1 many() call.');
        $this->assertSame(0, $spy->getCalls, 'Transactional batch edit must issue 0 per-change get() calls.');

        $spy->resetCounters();

        $this->actingAs($alice)
            ->postJson('/spec03-batch-tx/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $changesTx,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'row_locked')
            ->assertJsonPath('conflicts.0.index', 1);

        $this->assertSame(1, $spy->manyCalls, 'Transactional batch edit must pre-fetch locks via 1 many() call.');
        $this->assertSame(1, $spy->getCalls, 'Only the single serialized conflict row may read cache via serializeRow(); lock check itself issues 0 get() calls.');

        $rowsPartial = $this->actingAs($alice)->getJson('/spec03-batch-partial')->assertOk()->json('data');
        $changesPartial = [];

        foreach ($rowsPartial as $r) {
            $changesPartial[] = [
                'row_key' => $r['_key'],
                'column' => 'customer_name',
                'interaction' => 'update',
                'payload' => ['value' => 'Updated Partial'],
            ];
        }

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

        $this->assertSame(1, $spy->manyCalls, 'Partial batch edit must pre-fetch locks via 1 many() call.');
        $this->assertSame(0, $spy->getCalls, 'Partial batch edit must issue 0 per-change get() calls.');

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
        $this->assertSame(1, $spy->manyCalls, 'Partial batch edit must pre-fetch locks via 1 many() call.');
    }
}

class Spec03TxBatchLockedTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('customer_name')->component(
                EditableTextCell::make()->rules(['required', 'string', 'max:120']),
            ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 20)
            ->lockOnEdit(ttlSeconds: 120, blockOtherEditors: true);
    }
}

final class Spec03PartialBatchLockedTable extends Spec03TxBatchLockedTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(enabled: true, transactional: false, maxChangesPerBatch: 20)
            ->lockOnEdit(ttlSeconds: 120, blockOtherEditors: true);
    }
}
