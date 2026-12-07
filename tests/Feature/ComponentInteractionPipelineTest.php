<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Events\TableComponentInteracted;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Exceptions\InvalidEditableColumnException;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\ResolvesTableRowKeys;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ComponentInteractionPipelineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_route_macro_registers_set_action_modal_and_status_endpoints_with_scoped_params(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        Order::create(['team_id' => $acme->id, 'order_number' => 'ORD-EP']);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', ScopedInteractionOrdersTable::class)
            ->name('teams.orders')
            ->scopeBindings();

        $res = $this->getJson('/teams/acme/orders');
        $res->assertOk()
            ->assertJsonPath('endpoints.get', '/teams/acme/orders')
            ->assertJsonPath('endpoints.set', '/teams/acme/orders/set')
            ->assertJsonPath('endpoints.action', '/teams/acme/orders/action')
            ->assertJsonPath('endpoints.action_modal', '/teams/acme/orders/action/{action}/modal')
            ->assertJsonPath('endpoints.action_status', '/teams/acme/orders/action/{batchId}');
    }

    public function test_component_interaction_enforces_strict_nine_step_pipeline_precognition_and_idempotency(): void
    {
        Event::fake([TableComponentInteracted::class, TableSensitiveValueRevealed::class]);

        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $other = Team::create(['name' => 'Other', 'slug' => 'other']);

        $order = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'ORD-1',
            'status' => 'pending',
            'amount_cents' => 1500,
            'currency' => 'USD',
            'is_priority' => false,
            'notes' => 'Initial note',
            'internal_secret' => 'TAX-99-4242',
            'metadata' => ['priority_tier' => 'standard'],
        ]);

        $otherOrder = Order::create([
            'team_id' => $other->id,
            'order_number' => 'ORD-OTHER',
            'status' => 'pending',
        ]);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', ScopedInteractionOrdersTable::class)
            ->name('teams.orders')
            ->scopeBindings();

        // Auto Inertia history encryption when MaskedTextCell is present on a withPage route.
        Route::table('/masked-page', MaskedPageOrdersTable::class)
            ->name('masked.page')
            ->withPage('Orders/Masked');
        $this->get('/masked-page', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('encryptHistory', true);

        $listResponse = $this->getJson('/teams/acme/orders?allow_edit=1&allow_reveal=1');
        $listResponse->assertOk();

        $row = $listResponse->json('data.0');
        $rowKey = $row['_key'];
        $version = $row['_version'];

        // MaskedTextCell zero-leak invariant on GET.
        $this->assertSame('***-**-4242', $row['cells']['internal_secret']);
        $this->assertStringNotContainsString('TAX-99', json_encode($row, JSON_THROW_ON_ERROR));

        // Step 1: Table authorize() failure -> 403.
        $this->postJson('/teams/acme/orders/set?deny=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Blocked'],
        ])->assertStatus(403);

        // Step 3: Unknown or hidden column / unknown interaction -> 404.
        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'hidden_notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Nope'],
        ])->assertStatus(404);

        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'missing',
            'payload' => [],
        ])->assertStatus(404);

        // Step 4: Tampered or cross-team tb1_ key -> 403; out-of-scope ID -> 404.
        $otherList = $this->getJson('/teams/other/orders');
        $otherRowKey = $otherList->json('data.0._key');

        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $otherRowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'IDOR'],
        ])->assertStatus(403);

        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => 'tb1_tampered',
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Tamper'],
        ])->assertStatus(403);

        // Step 5 BEFORE Step 6: Unauthorized user sending stale _version receives 403 WITHOUT leaking fresh row data!
        $unauthConflict = $this->postJson('/teams/acme/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Unauthorized edit'],
            'version' => '1999-01-01T00:00:00+00:00',
        ]);
        $unauthConflict->assertStatus(403)
            ->assertJsonMissingPath('row');

        // Step 6: Authorized user with stale _version receives 409 version_conflict with fresh row.
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Stale edit'],
            'version' => '1999-01-01T00:00:00+00:00',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row._key', $rowKey)
            ->assertJsonPath('row.cells.notes', 'Initial note');

        // Step 7a: Validation failure -> 422 (EditableMoneyCell integer minor units + bounds).
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => ['value' => -50],
            'version' => $version,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value']);

        // Step 7b: Precognition: true -> 204 Precognition-Success: true with ZERO DB mutation & bypasses IdempotencyStore!
        $precogKey = 'precog-key-1';
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Precog preview'],
            'version' => $version,
        ], [
            'Precognition' => 'true',
            'Idempotency-Key' => $precogKey,
        ])->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');

        $this->assertSame('Initial note', $order->fresh()->notes);

        // Step 2 + 8 + 9: Idempotency-Key succeeds once, replays with Idempotent-Replayed: true, rejects hash mismatch (422), and rejects in-flight lock (409).
        $actor = new GenericUser(['id' => 42]);
        $this->actingAs($actor);

        $idemPayload = [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated note'],
            'version' => $version,
        ];

        $first = $this->postJson('/teams/acme/orders/set?allow_edit=1', $idemPayload, [
            'Idempotency-Key' => $precogKey,
        ]);
        $first->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('refresh', 'row')
            ->assertJsonPath('row.cells.notes', 'Updated note');
        $this->assertFalse($first->headers->has('Idempotent-Replayed'));
        $this->assertSame('Updated note', $order->fresh()->notes);

        Event::assertDispatched(TableComponentInteracted::class, static function (TableComponentInteracted $event): bool {
            return $event->columnKey === 'notes' && $event->interaction === 'update';
        });

        // Replay with same key + same payload (even though DB version moved!) replays cached 200.
        $replay = $this->postJson('/teams/acme/orders/set?allow_edit=1', $idemPayload, [
            'Idempotency-Key' => $precogKey,
        ]);
        $replay->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('row.cells.notes', 'Updated note');

        // Same key + different payload -> 422 idempotency_key_reused.
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            ...$idemPayload,
            'payload' => ['value' => 'Different note'],
        ], [
            'Idempotency-Key' => $precogKey,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');

        // Lock contention -> 409 idempotency_in_flight.
        $scopeHash = IdempotencyStore::scopeHash(
            'user:42',
            'scoped_interaction_orders',
            'set',
            'teams/acme/orders/set',
            null,
            'busy-key',
        );
        $lock = Cache::store()->lock("tabula:idempotency:lock:{$scopeHash}", 30);
        $this->assertTrue($lock->get());

        try {
            $this->postJson('/teams/acme/orders/set?allow_edit=1', $idemPayload, [
                'Idempotency-Key' => 'busy-key',
            ])->assertStatus(409)
                ->assertJsonPath('code', 'idempotency_in_flight');
        } finally {
            $lock->release();
        }

        $this->app['auth']->forgetGuards();

        // jsonPath() inline save works via default forceFill guard.
        $latestVersion = $this->getJson('/teams/acme/orders?allow_edit=1')->json('data.0._version');
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'priority_tier',
            'interaction' => 'update',
            'payload' => ['value' => 'platinum'],
            'version' => $latestVersion,
        ])->assertOk()
            ->assertJsonPath('row.cells.priority_tier', 'platinum');
        $this->assertSame('platinum', $order->fresh()->metadata['priority_tier']);

        // MaskedTextCell reveal interaction checks authorize() and dispatches TableSensitiveValueRevealed.
        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'internal_secret',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertStatus(403);

        $this->postJson('/teams/acme/orders/set?allow_reveal=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'internal_secret',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertOk()
            ->assertJsonPath('meta.revealed_value', 'TAX-99-4242');

        Event::assertDispatched(TableSensitiveValueRevealed::class, static function (TableSensitiveValueRevealed $event) use ($rowKey): bool {
            return $event->rowKey === $rowKey && $event->columnKey === 'internal_secret';
        });

        $this->assertNotNull($otherOrder);
    }

    public function test_batch_component_interaction_authorizes_all_rows_before_version_and_validation_and_commits_atomically(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $o1 = Order::create(['team_id' => $acme->id, 'order_number' => 'B-1', 'notes' => 'One', 'is_priority' => false]);
        $o2 = Order::create(['team_id' => $acme->id, 'order_number' => 'B-2', 'notes' => 'Two', 'is_priority' => false]);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', ScopedInteractionOrdersTable::class)->name('teams.orders');

        $rows = $this->getJson('/teams/acme/orders?allow_edit=1')->json('data');
        $k1 = $rows[0]['_key'];
        $v1 = $rows[0]['_version'];
        $k2 = $rows[1]['_key'];
        $v2 = $rows[1]['_version'];

        // Authorization runs on ALL rows BEFORE version check (stale version on row 1 still returns 403 when unauthorized).
        $this->postJson('/teams/acme/orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'X'], 'version' => 'stale'],
                ['row_key' => $k2, 'column' => 'is_priority', 'interaction' => 'toggle', 'payload' => ['value' => true], 'version' => $v2],
            ],
        ])->assertStatus(403);

        // Validation error rolls back atomically (zero changes persisted).
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'Valid'], 'version' => $v1],
                ['row_key' => $k2, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => ''], 'version' => $v2],
            ],
        ])->assertStatus(422);

        $this->assertSame('One', $o1->fresh()->notes);
        $this->assertSame('Two', $o2->fresh()->notes);

        // Precognition returns 204 without mutating.
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'Updated 1'], 'version' => $v1],
                ['row_key' => $k2, 'column' => 'is_priority', 'interaction' => 'toggle', 'payload' => ['value' => true], 'version' => $v2],
            ],
        ], ['Precognition' => 'true'])->assertStatus(204);

        $this->assertSame('One', $o1->fresh()->notes);

        // Atomic batch commit succeeds.
        $this->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'Updated 1'], 'version' => $v1],
                ['row_key' => $k2, 'column' => 'is_priority', 'interaction' => 'toggle', 'payload' => ['value' => true], 'version' => $v2],
            ],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'updated_rows');

        $this->assertSame('Updated 1', $o1->fresh()->notes);
        $this->assertTrue($o2->fresh()->is_priority);
    }

    public function test_resolves_table_row_keys_trait_decodes_scoped_keys_for_host_controllers(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $other = Team::create(['name' => 'Other', 'slug' => 'other']);
        $o1 = Order::create(['team_id' => $acme->id, 'order_number' => 'H-1']);
        $o2 = Order::create(['team_id' => $other->id, 'order_number' => 'H-2']);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', ScopedInteractionOrdersTable::class)->name('teams.orders');
        Route::post('/teams/{team}/host-sync', [HostSyncController::class, 'sync'])->middleware('web');

        $acmeKey = $this->getJson('/teams/acme/orders')->json('data.0._key');
        $otherKey = $this->getJson('/teams/other/orders')->json('data.0._key');

        $this->postJson('/teams/acme/host-sync', ['keys' => [$acmeKey]])
            ->assertOk()
            ->assertJsonPath('ids', [$o1->id]);

        // Cross-team key fails signature verification.
        $this->postJson('/teams/acme/host-sync', ['keys' => [$otherKey]])
            ->assertStatus(500);
        $this->assertNotEquals($o1->id, $o2->id);
    }

    public function test_json_path_editable_cell_persists_dot_path_and_undoable_interaction_reverts(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $order = Order::create([
            'team_id' => $acme->id,
            'order_number' => 'JSON-1',
            'metadata' => ['priority_tier' => 'standard', 'note' => 'Before'],
        ]);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', ScopedInteractionOrdersTable::class)->name('teams.orders');

        $payload = $this->getJson('/teams/acme/orders')->assertOk()->json();
        $rowKey = $payload['data'][0]['_key'];
        $version = $payload['data'][0]['_version'];

        $actor = new GenericUser(['id' => 77]);

        // Default forceFill persists dot-syntax jsonPath without custom saveUsing.
        $dotRes = $this->actingAs($actor)->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'dot_tier',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => 'gold'],
        ])->assertOk()
            ->assertJsonPath('row.cells.dot_tier', 'gold');

        $this->assertSame('gold', $order->fresh()->metadata['dot_tier'] ?? null);
        $nextVersion = $dotRes->json('row._version');

        // Custom saveUsing interaction updates JSON attribute and returns undo token.
        $res = $this->actingAs($actor)->postJson('/teams/acme/orders/set?allow_edit=1', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'meta_note',
            'interaction' => 'update',
            'version' => $nextVersion,
            'payload' => ['value' => 'After'],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row.cells.meta_note', 'After');

        $this->assertSame('After', $order->fresh()->metadata['note'] ?? null);

        $undoToken = (string) $res->json('undo.token');
        $this->assertNotEmpty($undoToken);

        $this->actingAs($actor)->postJson('/teams/acme/orders/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertOk()
            ->assertJsonPath('refresh', 'row')
            ->assertJsonPath('message', 'Reverted note.')
            ->assertJsonPath('row.cells.meta_note', 'Before');

        $this->assertSame('Before', $order->fresh()->metadata['note'] ?? null);
    }

    public function test_invalid_editable_column_configuration_rejects_at_table_boot(): void
    {
        Order::create(['order_number' => 'BAD-EDIT']);
        Route::table('/broken-editable', BrokenEditableOrdersTable::class)->name('broken.editable');

        $this->withoutExceptionHandling();
        $this->expectException(InvalidEditableColumnException::class);

        $this->getJson('/broken-editable');
    }
}

final class ScopedInteractionOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->query('deny') !== '1';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('notes')->component(
                EditableTextCell::make()
                    ->rules(['required', 'string', 'max:120'])
                    ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1'),
            ),
            Column::make('hidden_notes')
                ->visible(false)
                ->component(EditableTextCell::make()),
            Column::make('amount_cents')->component(
                EditableMoneyCell::make()
                    ->currency('USD')
                    ->min(0)
                    ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1'),
            ),
            Column::make('is_priority')->component(
                ToggleCell::make()
                    ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1'),
            ),
            Column::make('status')->component(
                SelectCell::make()
                    ->options(['pending' => 'Pending', 'completed' => 'Completed'])
                    ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1'),
            ),
            Column::make('priority_tier')
                ->jsonPath('metadata->priority_tier')
                ->component(
                    EditableTextCell::make()
                        ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1'),
                ),
            Column::make('dot_tier')
                ->jsonPath('metadata.dot_tier')
                ->component(
                    EditableTextCell::make()
                        ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1'),
                ),
            Column::make('meta_note')
                ->jsonPath('metadata.note')
                ->component(
                    EditableTextCell::make()
                        ->authorize(static fn (Request $req): bool => $req->query('allow_edit') === '1')
                        ->saveUsing(static function (Order $order, mixed $value): ComponentInteractionResult {
                            $prev = $order->metadata['note'] ?? null;
                            $meta = $order->metadata ?? [];
                            $meta['note'] = $value;
                            $order->forceFill(['metadata' => $meta])->save();

                            return ComponentInteractionResult::updated($order->fresh() ?? $order)
                                ->undoable('Undo note', 30, 'revert_note', ['id' => $order->id, 'prev' => $prev]);
                        })
                        ->undo('revert_note', static function (array $payload): ComponentInteractionResult {
                            $target = Order::findOrFail($payload['id']);
                            $meta = $target->metadata ?? [];
                            $meta['note'] = $payload['prev'];
                            $target->forceFill(['metadata' => $meta])->save();

                            return ComponentInteractionResult::updated($target->fresh() ?? $target)
                                ->message('Reverted note.');
                        }),
                ),
            Column::make('internal_secret')->component(
                MaskedTextCell::make()
                    ->maskUsing(static fn (string $raw): string => '***-**-'.substr($raw, -4))
                    ->revealable(
                        authorize: static fn (Request $req): bool => $req->query('allow_reveal') === '1',
                        autoHideSeconds: 15,
                        auditEvent: true,
                    ),
            ),
        ];
    }
}

final class MaskedPageOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->encryptInertiaHistory('auto');
    }
}

final class HostSyncController
{
    use ResolvesTableRowKeys;

    public function sync(Request $request): JsonResponse
    {
        $models = $this->resolveTableRowKeys($request, ScopedInteractionOrdersTable::class, 'keys');

        return response()->json([
            'ids' => $models->pluck('id')->values()->all(),
        ]);
    }
}

final class BrokenEditableOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('customer.name')->component(EditableTextCell::make()),
        ];
    }
}
