<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Broadcasting\BroadcastsTableUpdates;
use Tabula\Broadcasting\TableBroadcastHelper;
use Tabula\Broadcasting\TableRowBroadcasted;
use Tabula\Columns\TextColumn;
use Tabula\Enums\BroadcastMode;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\FilterPreset;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BroadcastableTestOrder extends Model
{
    use BroadcastsTableUpdates;

    protected $table = 'orders';

    protected $guarded = [];
}

final class MultiChannelBroadcastOrder extends Model
{
    use BroadcastsTableUpdates;

    protected $table = 'orders';

    protected $guarded = [];

    public function broadcastTableName(): string
    {
        return 'custom_orders';
    }

    public function broadcastTableChannels(string $eventType = 'updated'): array
    {
        return ["private:orders.{$eventType}", 'public:orders.feed'];
    }
}

final class PowerUxUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_row_lock_manager_handles_guest_bypass_atomic_acquire_heartbeat_release_and_visibility(): void
    {
        $manager = $this->app->make(RowLockManager::class);
        $guestReq = Request::create('/orders');

        $this->assertSame('disabled', $manager->acquire('orders', 1, $guestReq)['status']);
        $this->assertSame([], $manager->locksForRows('orders', [1, 2], $guestReq));

        $jane = new GenericUser(['id' => 10, 'name' => 'Jane Doe']);
        $bob = new GenericUser(['id' => 20, 'name' => 'Bob Smith']);

        $janeReq = Request::create('/orders');
        $janeReq->setUserResolver(static fn (): GenericUser => $jane);

        $bobReq = Request::create('/orders');
        $bobReq->setUserResolver(static fn (): GenericUser => $bob);

        $acq = $manager->acquire('orders', 55, $janeReq, ttlSeconds: 60, blockOtherEditors: true);
        $this->assertSame('acquired', $acq['status']);
        $this->assertNull($acq['locked_by']);
        $this->assertNotNull($acq['expires_at']);

        // Lock holder sees null for their own lock; other editor sees Jane's info.
        $janeMap = $manager->locksForRows('orders', [55, 56], $janeReq);
        $bobMap = $manager->locksForRows('orders', [55, 56], $bobReq);
        $this->assertNull($janeMap['55']);
        $this->assertSame('Jane Doe', $bobMap['55']['name']);
        $this->assertNull($bobMap['56']);

        // Bob is blocked when blockOtherEditors = true, advisory when false.
        $this->assertSame('locked', $manager->acquire('orders', 55, $bobReq, 60, blockOtherEditors: true)['status']);
        $this->assertSame('advisory', $manager->acquire('orders', 55, $bobReq, 60, blockOtherEditors: false)['status']);

        // Heartbeat by Jane succeeds; Bob cannot release Jane's lock.
        $this->assertSame('acquired', $manager->heartbeat('orders', 55, $janeReq, 120)['status']);
        $this->assertFalse($manager->release('orders', 55, $bobReq));

        // Release by Jane frees lock cleanly.
        $this->assertTrue($manager->release('orders', 55, $janeReq));
        $this->assertNull($manager->otherHolder('orders', 55, $bobReq));
    }

    public function test_broadcast_ref_encoding_and_model_trait_dispatch_teammate_shared_identifiers(): void
    {
        Event::fake([TableRowBroadcasted::class]);

        $order = BroadcastableTestOrder::create([
            'order_number' => 'ORD-LIVE-1',
            'status' => 'pending',
        ]);

        $refA = TableBroadcastHelper::encodeRef('orders', $order->id);
        $refB = $order->makeTableBroadcastRef('orders');

        $this->assertSame(22, strlen($refA));
        $this->assertSame($refA, $refB);

        $event = $order->broadcastTableRowUpdated('orders', 'private:workspace.1.orders', 'OrderUpdated', ['source' => 'test']);
        $this->assertSame($refA, $event->ref);
        $this->assertStringStartsWith('tb1_', (string) $event->rowKey);
        $this->assertSame('OrderUpdated', $event->broadcastAs());
        $this->assertSame('private:workspace.1.orders', $event->channel);

        Event::assertDispatched(TableRowBroadcasted::class, static function (TableRowBroadcasted $e) use ($refA): bool {
            return $e->ref === $refA && $e->tableName === 'orders';
        });
    }

    public function test_broadcasts_table_updates_lifecycle_hooks_after_commit_and_fail_closed_key(): void
    {
        Event::fake([TableRowBroadcasted::class]);

        // 1. Rolled-back transaction must NOT dispatch TableRowBroadcasted.
        try {
            DB::transaction(static function (): void {
                BroadcastableTestOrder::create([
                    'order_number' => 'ORD-ROLLBACK',
                    'status' => 'pending',
                ]);

                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        Event::assertNotDispatched(TableRowBroadcasted::class);

        // 2. Created, updated, and deleted emit TableRowBroadcasted with event_type and ISO-8601 timestamp.
        $order = BroadcastableTestOrder::create([
            'order_number' => 'ORD-HOOK-1',
            'status' => 'pending',
        ]);

        Event::assertDispatched(TableRowBroadcasted::class, static function (TableRowBroadcasted $e): bool {
            $with = $e->broadcastWith();

            return $e->channel === 'private:table.orders'
                && $e->broadcastAs() === 'RowCreated'
                && ($with['event_type'] ?? null) === 'created'
                && is_string($with['timestamp'] ?? null)
                && str_ends_with((string) $with['timestamp'], 'Z')
                && str_starts_with((string) ($with['_key'] ?? ''), 'tb1_');
        });

        $order->update(['status' => 'paid']);

        Event::assertDispatched(TableRowBroadcasted::class, static function (TableRowBroadcasted $e): bool {
            $with = $e->broadcastWith();

            return $e->broadcastAs() === 'RowUpdated'
                && ($with['event_type'] ?? null) === 'updated';
        });

        $order->delete();

        Event::assertDispatched(TableRowBroadcasted::class, static function (TableRowBroadcasted $e): bool {
            $with = $e->broadcastWith();

            return $e->broadcastAs() === 'RowDeleted'
                && ($with['event_type'] ?? null) === 'deleted';
        });

        // 3. Multi-channel override dispatches one event per channel and respects bind_row_keys_to_table = false.
        config()->set('tabula.security.bind_row_keys_to_table', false);
        MultiChannelBroadcastOrder::create([
            'order_number' => 'ORD-MULTI-CH',
            'status' => 'pending',
        ]);
        Event::assertDispatched(TableRowBroadcasted::class, static fn (TableRowBroadcasted $e): bool => $e->channel === 'private:orders.created' && $e->tableName === 'custom_orders');
        Event::assertDispatched(TableRowBroadcasted::class, static fn (TableRowBroadcasted $e): bool => $e->channel === 'public:orders.feed' && $e->tableName === 'custom_orders');

        // 4. TableBroadcastHelper fails closed when both hmac_key and app.key are empty or malformed.
        $origAppKey = config('app.key');
        $origHmacKey = config('tabula.security.hmac_key');

        try {
            config()->set('tabula.security.hmac_key', '');
            config()->set('app.key', '');

            $threwMissing = false;

            try {
                TableBroadcastHelper::encodeRef('orders', 1);
            } catch (InvalidRowKeyException) {
                $threwMissing = true;
            }
            $this->assertTrue($threwMissing);

            config()->set('app.key', 'base64:!!!invalid!!!');
            $threwInvalid = false;

            try {
                TableBroadcastHelper::encodeRef('orders', 1);
            } catch (InvalidRowKeyException) {
                $threwInvalid = true;
            }
            $this->assertTrue($threwInvalid);
        } finally {
            config()->set('app.key', $origAppKey);
            config()->set('tabula.security.hmac_key', $origHmacKey);
        }
    }

    public function test_filter_presets_validate_against_allowlist_and_compose_with_and(): void
    {
        Order::create(['order_number' => 'ORD-HIGH-PEND', 'status' => 'pending', 'amount_cents' => 80000, 'is_priority' => true]);
        Order::create(['order_number' => 'ORD-LOW-PEND', 'status' => 'pending', 'amount_cents' => 500, 'is_priority' => true]);
        Order::create(['order_number' => 'ORD-HIGH-NORM', 'status' => 'pending', 'amount_cents' => 80000, 'is_priority' => false]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                ];
            }

            public function filterPresets(): array
            {
                return [
                    FilterPreset::make('high_value', 'High Value')
                        ->icon('dollar')
                        ->badge('>$500')
                        ->query(static fn (Builder $q) => $q->where('amount_cents', '>=', 50000)),
                    FilterPreset::make('priority', 'Priority Only')
                        ->query(static fn (Builder $q) => $q->where('is_priority', true)),
                    FilterPreset::make('secret_preset', 'Secret')
                        ->authorize(static fn (Request $req): bool => $req->boolean('allow_secret'))
                        ->query(static fn (Builder $q) => $q->where('status', 'completed')),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowRowPinning()
                    ->pinRowWhen(static fn (Order $o): bool => $o->is_priority)
                    ->commandPalette(true)
                    ->contextMenu(true)
                    ->listen('private:orders', ['.OrderUpdated'], BroadcastMode::PatchRow);
            }
        };

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();

        // ?presets[]=high_value&presets[]=priority composes both with AND.
        $req = Request::create('/orders', 'GET', [
            'presets' => ['high_value', 'priority'],
        ]);
        $state = $validator->validate($table, $config, $req);
        $this->assertSame(['high_value', 'priority'], $state->filterPresets);

        $exec = $engine->execute($table, $config, $state, $req);
        $this->assertCount(1, $exec->result->rows);
        $this->assertSame('ORD-HIGH-PEND', $exec->result->rows->first()->order_number);

        // Unauthorized preset rejects with 422.
        $this->expectException(ValidationException::class);
        $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'presets' => ['secret_preset'],
        ]));
    }
}
