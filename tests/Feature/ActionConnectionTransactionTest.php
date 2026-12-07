<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\HeaderAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ActionConnectionTransactionTest extends TestCase
{
    private string $secondaryFile = '';

    private string $readReplicaFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $this->secondaryFile = sys_get_temp_dir().'/tabula_secondary_'.uniqid('', true).'.sqlite';
        touch($this->secondaryFile);

        config()->set('database.connections.secondary', [
            'driver' => 'sqlite',
            'database' => $this->secondaryFile,
            'prefix' => '',
        ]);

        DB::connection('secondary')->statement(
            'CREATE TABLE secondary_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL, status TEXT NOT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
        );
    }

    protected function tearDown(): void
    {
        DB::purge('secondary');

        if ($this->secondaryFile !== '' && file_exists($this->secondaryFile)) {
            @unlink($this->secondaryFile);
        }

        if ($this->readReplicaFile !== '') {
            DB::purge('secondary_read');

            if (file_exists($this->readReplicaFile)) {
                @unlink($this->readReplicaFile);
            }
        }

        parent::tearDown();
    }

    public function test_transactional_row_action_rolls_back_and_commits_on_secondary_connection_and_undo_rolls_back(): void
    {
        $order = SecondaryOrder::create(['code' => 'SEC-ROW-1', 'status' => 'pending']);

        Route::table('/secondary-orders', SecondaryOrdersTable::class)->name('secondary.orders');

        $list = $this->getJson('/secondary-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        // Exception inside transactional RowAction must roll back on 'secondary'.
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/secondary-orders/action', [
                'scope' => 'row',
                'action' => 'row_fail',
                'row_key' => $rowKey,
            ]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('row failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame('pending', $order->fresh()->status);

        // Successful transactional RowAction commits on 'secondary' and issues undo token.
        $actor = new GenericUser(['id' => 1]);
        $res = $this->actingAs($actor)->postJson('/secondary-orders/action', [
            'scope' => 'row',
            'action' => 'row_commit',
            'row_key' => $rowKey,
        ])->assertOk();

        $this->assertSame('updated', $order->fresh()->status);

        $undoToken = (string) $res->json('undo.token');
        $this->assertNotSame('', $undoToken);

        // Failing undo handler must roll back on 'secondary'.
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($actor)->postJson('/secondary-orders/action', [
                'scope' => 'undo',
                'token' => $undoToken,
            ]);
            $this->fail('Expected RuntimeException from undo was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('undo failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame('updated', $order->fresh()->status);

        // Successful undo commits on 'secondary'.
        $okRes = $this->actingAs($actor)->postJson('/secondary-orders/action', [
            'scope' => 'row',
            'action' => 'row_commit_undo_ok',
            'row_key' => $rowKey,
        ])->assertOk();
        $this->assertSame('updated_twice', $order->fresh()->status);

        $okUndoToken = (string) $okRes->json('undo.token');
        $this->actingAs($actor)->postJson('/secondary-orders/action', [
            'scope' => 'undo',
            'token' => $okUndoToken,
        ])->assertOk();

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_transactional_explicit_and_select_all_matching_bulk_actions_roll_back_and_commit_on_secondary_connection(): void
    {
        $o1 = SecondaryOrder::create(['code' => 'SEC-B1', 'status' => 'pending']);
        $o2 = SecondaryOrder::create(['code' => 'SEC-B2', 'status' => 'pending']);

        Route::table('/secondary-orders', SecondaryOrdersTable::class)->name('secondary.orders');

        $list = $this->getJson('/secondary-orders')->assertOk();
        $keys = [
            (string) $list->json('data.0._key'),
            (string) $list->json('data.1._key'),
        ];

        // Explicit keys bulk failure rolls back on 'secondary'.
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/secondary-orders/action', [
                'scope' => 'bulk',
                'action' => 'bulk_fail',
                'select_all_matching' => false,
                'keys' => $keys,
            ]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('bulk failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame('pending', $o1->fresh()->status);
        $this->assertSame('pending', $o2->fresh()->status);

        // Explicit keys bulk commit persists on 'secondary'.
        $this->postJson('/secondary-orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_commit',
            'select_all_matching' => false,
            'keys' => $keys,
        ])->assertOk();

        $this->assertSame('bulk_committed', $o1->fresh()->status);
        $this->assertSame('bulk_committed', $o2->fresh()->status);

        // Select-all-matching bulk failure & commit with a read_connection configured.
        $this->readReplicaFile = sys_get_temp_dir().'/tabula_secondary_read_'.uniqid('', true).'.sqlite';
        touch($this->readReplicaFile);
        config()->set('database.connections.secondary_read', [
            'driver' => 'sqlite',
            'database' => $this->readReplicaFile,
            'prefix' => '',
        ]);
        DB::connection('secondary_read')->statement(
            'CREATE TABLE secondary_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL, status TEXT NOT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
        );
        DB::connection('secondary_read')->table('secondary_orders')->insert([
            ['id' => $o1->id, 'code' => 'SEC-B1', 'status' => 'bulk_committed'],
            ['id' => $o2->id, 'code' => 'SEC-B2', 'status' => 'bulk_committed'],
        ]);

        Route::table('/secondary-replicated-orders', SecondaryReplicatedOrdersTable::class)->name('secondary.replicated');

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/secondary-replicated-orders/action', [
                'scope' => 'bulk',
                'action' => 'bulk_fail',
                'select_all_matching' => true,
                'keys' => [],
                'excluded_keys' => [],
                'query' => ['search' => '', 'filters' => []],
            ]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('bulk failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame('bulk_committed', $o1->fresh()->status);
        $this->assertSame('bulk_committed', $o2->fresh()->status);

        $this->postJson('/secondary-replicated-orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_commit',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['search' => '', 'filters' => []],
        ])->assertOk();

        $this->assertSame('replicated_write_done', $o1->fresh()->status);
        $this->assertSame('replicated_write_done', $o2->fresh()->status);
        $this->assertSame(
            0,
            DB::connection('secondary_read')
                ->table('secondary_orders')
                ->where('status', 'replicated_write_done')
                ->count(),
        );
    }

    public function test_transactional_table_action_and_queued_bulk_action_roll_back_and_commit_on_secondary_connection(): void
    {
        $o1 = SecondaryOrder::create(['code' => 'SEC-T1', 'status' => 'pending']);

        Route::table('/secondary-orders', SecondaryOrdersTable::class)->name('secondary.orders');

        // Header table action failure rolls back on 'secondary'.
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/secondary-orders/action', [
                'scope' => 'table',
                'action' => 'table_fail',
            ]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('table failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame(1, SecondaryOrder::query()->count());

        // Header table action success commits on 'secondary'.
        $this->postJson('/secondary-orders/action', [
            'scope' => 'table',
            'action' => 'table_commit',
        ])->assertOk();

        $this->assertSame(2, SecondaryOrder::query()->count());

        // Queued bulk action runs synchronously under sync queue driver: failure rolls back on 'secondary'.
        config()->set('queue.default', 'sync');

        $list = $this->getJson('/secondary-orders')->assertOk();
        $keys = [
            (string) $list->json('data.0._key'),
            (string) $list->json('data.1._key'),
        ];

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/secondary-orders/action', [
                'scope' => 'bulk',
                'action' => 'queued_bulk_fail',
                'select_all_matching' => false,
                'keys' => $keys,
            ]);
            $this->fail('Expected RuntimeException from queued bulk was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('queued bulk failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame('pending', $o1->fresh()->status);

        $this->postJson('/secondary-orders/action', [
            'scope' => 'bulk',
            'action' => 'queued_bulk_commit',
            'select_all_matching' => false,
            'keys' => $keys,
        ])->assertStatus(202);

        $this->assertSame('queued_committed', $o1->fresh()->status);
    }

    public function test_non_eloquent_collection_datasource_falls_back_to_default_connection_transactions(): void
    {
        Route::table('/collection-tx-orders', CollectionFallbackTable::class)->name('collection.tx');

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/collection-tx-orders/action', [
                'scope' => 'table',
                'action' => 'collection_fail',
            ]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('collection failure', $e->getMessage());
        } finally {
            $this->withExceptionHandling();
        }

        $this->assertSame(0, Order::query()->count());

        $this->postJson('/collection-tx-orders/action', [
            'scope' => 'table',
            'action' => 'collection_commit',
        ])->assertOk();

        $this->assertSame(1, Order::query()->count());
        $this->assertSame('COL-OK', Order::query()->firstOrFail()->order_number);
    }
}

final class SecondaryOrder extends Model
{
    protected $connection = 'secondary';

    protected $table = 'secondary_orders';

    protected $guarded = [];
}

class SecondaryOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->allowGuestMutations()
            ->allowRowSelection(true, allowSelectAllMatching: true);
    }

    public function query(): Builder
    {
        return SecondaryOrder::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('code'),
            TextColumn::make('status'),
        ];
    }

    public function headerActions(): array
    {
        return [
            HeaderAction::make('table_fail', 'Table Fail')
                ->handle(static function (): ActionResult {
                    SecondaryOrder::create(['code' => 'SEC-ROLLED-BACK', 'status' => 'pending']);

                    throw new RuntimeException('table failure');
                }),
            HeaderAction::make('table_commit', 'Table Commit')
                ->handle(static function (): ActionResult {
                    SecondaryOrder::create(['code' => 'SEC-COMMITTED', 'status' => 'pending']);

                    return ActionResult::success('Committed.');
                }),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('row_fail', 'Row Fail')
                ->handle(static function (SecondaryOrder $order): ActionResult {
                    $order->update(['status' => 'should_rollback']);

                    throw new RuntimeException('row failure');
                }),
            RowAction::make('row_commit', 'Row Commit')
                ->handle(static function (SecondaryOrder $order): ActionResult {
                    $order->update(['status' => 'updated']);

                    return ActionResult::success('Updated.')
                        ->undoable(label: 'Undo', ttlSeconds: 60, handler: 'revert_fail', payload: ['id' => $order->id]);
                })
                ->undo('revert_fail', static function (array $payload): ActionResult {
                    SecondaryOrder::query()->whereKey($payload['id'])->update(['status' => 'reverted_should_rollback']);

                    throw new RuntimeException('undo failure');
                }),
            RowAction::make('row_commit_undo_ok', 'Row Commit Undo OK')
                ->handle(static function (SecondaryOrder $order): ActionResult {
                    $order->update(['status' => 'updated_twice']);

                    return ActionResult::success('Updated twice.')
                        ->undoable(label: 'Undo', ttlSeconds: 60, handler: 'revert_ok', payload: ['id' => $order->id]);
                })
                ->undo('revert_ok', static function (array $payload): ActionResult {
                    SecondaryOrder::query()->whereKey($payload['id'])->update(['status' => 'pending']);

                    return ActionResult::success('Reverted.');
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_fail', 'Bulk Fail')
                ->handle(static function (Collection $rows): ActionResult {
                    SecondaryOrder::query()->whereKey($rows->modelKeys())->update(['status' => 'should_rollback']);

                    throw new RuntimeException('bulk failure');
                }),
            BulkAction::make('bulk_commit', 'Bulk Commit')
                ->handle(static function (Collection $rows): ActionResult {
                    SecondaryOrder::query()->whereKey($rows->modelKeys())->update(['status' => 'bulk_committed']);

                    return ActionResult::success('Committed.');
                }),
            BulkAction::make('queued_bulk_fail', 'Queued Bulk Fail')
                ->mode(ExecutionMode::Queued)
                ->handle(static function (Collection $rows): ActionResult {
                    SecondaryOrder::query()->whereKey($rows->modelKeys())->update(['status' => 'queued_rollback']);

                    throw new RuntimeException('queued bulk failure');
                }),
            BulkAction::make('queued_bulk_commit', 'Queued Bulk Commit')
                ->mode(ExecutionMode::Queued)
                ->handle(static function (Collection $rows): ActionResult {
                    SecondaryOrder::query()->whereKey($rows->modelKeys())->update(['status' => 'queued_committed']);

                    return ActionResult::success('Queued committed.');
                }),
        ];
    }
}

final class SecondaryReplicatedOrdersTable extends SecondaryOrdersTable
{
    public function configure(TableConfig $config): void
    {
        parent::configure($config);
        $config->connection('secondary_read');
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_fail', 'Bulk Fail')
                ->handle(static function (Collection $rows): ActionResult {
                    SecondaryOrder::query()->whereKey($rows->modelKeys())->update(['status' => 'should_rollback']);

                    throw new RuntimeException('bulk failure');
                }),
            BulkAction::make('bulk_commit', 'Bulk Commit')
                ->handle(static function (Collection $rows): ActionResult {
                    SecondaryOrder::query()->whereKey($rows->modelKeys())->update(['status' => 'replicated_write_done']);

                    return ActionResult::success('Committed.');
                }),
        ];
    }
}

final class CollectionFallbackTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->allowGuestMutations();
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'code' => 'MEM-1'],
        ]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('code'),
        ];
    }

    public function headerActions(): array
    {
        return [
            HeaderAction::make('collection_fail', 'Collection Fail')
                ->handle(static function (): ActionResult {
                    Order::create(['order_number' => 'COL-FAIL', 'status' => 'pending']);

                    throw new RuntimeException('collection failure');
                }),
            HeaderAction::make('collection_commit', 'Collection Commit')
                ->handle(static function (): ActionResult {
                    Order::create(['order_number' => 'COL-OK', 'status' => 'pending']);

                    return ActionResult::success('Committed.');
                }),
        ];
    }
}
