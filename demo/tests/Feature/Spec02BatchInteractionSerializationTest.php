<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Http\Controllers\TableSetController;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tests\TestCase;

final class Spec02BatchInteractionSerializationTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_component_interaction_preserves_touched_order_and_matches_single_row_serialization_in_transactional_and_partial_modes(): void
    {
        $orders = Order::factory()->count(4)->create([
            'customer_name' => 'Initial Name',
        ]);

        $actor = User::factory()->create(['name' => 'Editor']);
        $otherUser = User::factory()->create(['name' => 'Blocker']);

        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $controller = $this->app->make(TableSetController::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $makeTable = static fn (bool $transactional): AbstractTable => new class($transactional) extends AbstractTable
        {
            public int $columnsCalls = 0;

            public function __construct(private readonly bool $transactional) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                $this->columnsCalls++;

                return [
                    TextColumn::make('order_number'),
                    Column::make('customer_name')->component(EditableTextCell::make()),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowBatchCellEditing(enabled: true, transactional: $this->transactional)
                    ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true)
                    ->allowRowSelection(false);
            }
        };

        $txTable = $makeTable(true);
        $txConfig = $txTable->resolveConfig();
        $encoder = $encoders->encoder($txConfig->getRowKeyEncoder());
        $tableScope = $encoders->tableScope($txTable);
        $routeScope = $encoders->routeScope($txTable);

        // Submit in reverse order (index 2 then index 0) to verify $touchedIds order is preserved.
        $key0 = $encoder->encode($orders[0]->id, $tableScope, $routeScope);
        $key2 = $encoder->encode($orders[2]->id, $tableScope, $routeScope);

        $txRequest = Request::create('/orders/set', 'POST', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $key2,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Updated Two'],
                ],
                [
                    'row_key' => $key0,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Updated Zero'],
                ],
            ],
        ]);
        $txRequest->setUserResolver(static fn (): User => $actor);

        $txResponse = $controller->handleForTable($txTable, $txRequest);
        $this->assertSame(200, $txResponse->getStatusCode());

        $txData = json_decode((string) $txResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($txData['ok']);
        $this->assertSame(2, $txData['count']);
        $this->assertSame([$key2, $key0], array_column($txData['updated_rows'], '_key'));
        $this->assertSame('Updated Two', $txData['updated_rows'][0]['cells']['customer_name']);
        $this->assertSame('Updated Zero', $txData['updated_rows'][1]['cells']['customer_name']);

        // SPEC-01 WeakMap memoization + $builder forwarding keeps total columns() calls at 1 across the batch request (0 extra during serializeRowModels()).
        $this->assertSame(1, $txTable->columnsCalls);
        $this->assertSame(
            $serializer->serializeRow($txTable, $txConfig, $orders[2]->fresh(), $txRequest)['cells'],
            $txData['updated_rows'][0]['cells'],
        );

        // Partial mode: lock row 3 by another user, succeed on row 1, preserve partial response & conflict.
        $partialTable = $makeTable(false);
        $partialConfig = $partialTable->resolveConfig();
        $partialEncoder = $encoders->encoder($partialConfig->getRowKeyEncoder());
        $partialScope = $encoders->tableScope($partialTable);

        $key1 = $partialEncoder->encode($orders[1]->id, $partialScope, $routeScope);
        $key3 = $partialEncoder->encode($orders[3]->id, $partialScope, $routeScope);

        $otherReq = Request::create('/orders/set');
        $otherReq->setUserResolver(static fn (): User => $otherUser);
        $this->app->make(RowLockManager::class)->acquire($partialTable->name(), $orders[3]->id, $otherReq, 60, true);

        $partialRequest = Request::create('/orders/set', 'POST', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $key3,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Blocked Three'],
                ],
                [
                    'row_key' => $key1,
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Updated One'],
                ],
            ],
        ]);
        $partialRequest->setUserResolver(static fn (): User => $actor);

        $partialResponse = $controller->handleForTable($partialTable, $partialRequest);
        $this->assertSame(200, $partialResponse->getStatusCode());

        $partialData = json_decode((string) $partialResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($partialData['ok']);
        $this->assertTrue($partialData['partial']);
        $this->assertSame(1, $partialData['count']);
        $this->assertSame([$key1], array_column($partialData['updated_rows'], '_key'));
        $this->assertSame('Updated One', $partialData['updated_rows'][0]['cells']['customer_name']);
        $this->assertCount(1, $partialData['conflicts']);
        $this->assertSame('row_locked', $partialData['conflicts'][0]['code']);
    }
}
