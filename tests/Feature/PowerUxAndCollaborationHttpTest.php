<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\BroadcastMode;
use Tabula\Filters\FilterPreset;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class PowerUxAndCollaborationHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_schema_row_flags_and_deep_links_emit_pinning_palette_context_broadcast_and_hidden_page_rows(): void
    {
        Order::create(['order_number' => 'ORD-P1', 'status' => 'pending', 'amount_cents' => 1, 'is_priority' => true]);
        $page2Order = Order::create(['order_number' => 'ORD-P2', 'status' => 'completed', 'amount_cents' => 2, 'is_priority' => false]);

        Route::table('/collab-orders', CollaborativeOrdersTable::class)->name('collab.orders');

        $jane = new GenericUser(['id' => 1, 'name' => 'Jane']);

        // Get page 2 to obtain encoded key for off-page-1 order.
        $page2 = $this->actingAs($jane)->getJson('/collab-orders?per_page=1&page=2')->assertOk();
        $page2Key = (string) $page2->json('data.0._key');
        $this->assertNotEmpty($page2Key);

        // Request page 1 with deep-link ?highlight=...&open=... pointing to page 2 order + verify tampered key silently ignored.
        $res = $this->actingAs($jane)->getJson('/collab-orders?per_page=1&page=1&highlight='.$page2Key.'&open='.$page2Key);
        $res->assertOk()
            ->assertJsonPath('schema.capabilities.batch_cell_editing', true)
            ->assertJsonPath('schema.capabilities.row_pinning', true)
            ->assertJsonPath('schema.capabilities.context_menu', true)
            ->assertJsonPath('schema.capabilities.command_palette', true)
            ->assertJsonPath('schema.capabilities.reorderable', true)
            ->assertJsonPath('schema.command_palette', true)
            ->assertJsonPath('schema.broadcast.channel', 'private:orders.1')
            ->assertJsonPath('schema.broadcast.mode', 'patch_row')
            ->assertJsonPath('schema.locking.enabled', true)
            ->assertJsonPath('schema.filter_presets.0.key', 'escalated')
            ->assertJsonPath('data.0._pinned', 'top')
            ->assertJsonPath('dynamic.deep_link.highlight_key', $page2Key)
            ->assertJsonPath('dynamic.deep_link.highlight_row.cells.order_number', 'ORD-P2')
            ->assertJsonPath('dynamic.deep_link.open_key', $page2Key)
            ->assertJsonPath('dynamic.deep_link.open_detail.heading', 'Order ORD-P2');

        $this->assertSame(22, strlen((string) $res->json('data.0._ref')));

        // Invalid/tampered ?highlight= key does not error (silently ignored as null).
        $badDeep = $this->actingAs($jane)->getJson('/collab-orders?per_page=1&highlight=tb1_tampered');
        $badDeep->assertOk()
            ->assertJsonPath('dynamic.deep_link.highlight_key', null)
            ->assertJsonPath('dynamic.deep_link.highlight_row', null);

        // Guest request disables soft locking metadata cleanly.
        $this->app['auth']->forgetGuards();
        $guestRes = $this->getJson('/collab-orders?per_page=1');
        $guestRes->assertOk()
            ->assertJsonPath('schema.locking', null)
            ->assertJsonPath('data.0._locked_by', null);
    }

    public function test_soft_row_locks_block_concurrent_edits_and_release_via_signed_beacon(): void
    {
        $order = Order::create(['order_number' => 'ORD-LOCK', 'notes' => 'Original', 'amount_cents' => 1]);

        Route::table('/collab-orders', CollaborativeOrdersTable::class)->name('collab.orders');

        $jane = new GenericUser(['id' => 11, 'name' => 'Jane Doe']);
        $bob = new GenericUser(['id' => 22, 'name' => 'Bob Smith']);

        // Guest cannot acquire lock (403).
        $rowKeyGuest = $this->getJson('/collab-orders')->json('data.0._key');
        $this->postJson('/collab-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKeyGuest,
        ])->assertStatus(403);

        // Jane acquires lock and gets signed release_url.
        $janeList = $this->actingAs($jane)->getJson('/collab-orders')->assertOk();
        $rowKey = $janeList->json('data.0._key');
        $version = $janeList->json('data.0._version');

        $acq = $this->actingAs($jane)->postJson('/collab-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ]);
        $acq->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('acquired', true);

        $releaseUrl = (string) $acq->json('release_url');
        $this->assertNotEmpty($releaseUrl);

        // Bob sees _locked_by in GET payload and is blocked from acquiring or editing -> 409 row_locked.
        $bobList = $this->actingAs($bob)->getJson('/collab-orders')->assertOk();
        $this->assertSame('Jane Doe', $bobList->json('data.0._locked_by.name'));

        $this->actingAs($bob)->postJson('/collab-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        $this->actingAs($bob)->postJson('/collab-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => 'Hijack'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        // Unsigned release POST fails 403; signed beacon release POST without CSRF succeeds.
        $this->actingAs($jane)->post('/collab-orders/lock/release', ['row_key' => $rowKey])
            ->assertStatus(403);

        $this->actingAs($jane)->post($releaseUrl, ['row_key' => $rowKey])
            ->assertOk()
            ->assertJsonPath('released', true);

        // Now Bob can edit cleanly!
        $this->actingAs($bob)->postJson('/collab-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => 'Updated by Bob'],
        ])->assertOk();

        $this->assertSame('Updated by Bob', $order->fresh()->notes);
    }

    public function test_partial_batch_cell_editing_and_row_reordering_enforce_max_changes_scopes_and_guardrails(): void
    {
        $acme = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $other = Team::create(['name' => 'Other', 'slug' => 'other']);

        $o1 = Order::create(['team_id' => $acme->id, 'order_number' => 'R-1', 'notes' => 'One', 'amount_cents' => 1]);
        $o2 = Order::create(['team_id' => $acme->id, 'order_number' => 'R-2', 'notes' => 'Two', 'amount_cents' => 2]);
        $o3 = Order::create(['team_id' => $acme->id, 'order_number' => 'R-3', 'notes' => 'Three', 'amount_cents' => 3]);
        $outsider = Order::create(['team_id' => $other->id, 'order_number' => 'R-OUT', 'notes' => 'Out', 'amount_cents' => 4]);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/partial', PartialBatchAndReorderTable::class)->name('teams.partial');

        $rows = $this->getJson('/teams/acme/partial')->assertOk()->json('data');
        $k1 = $rows[0]['_key'];
        $v1 = $rows[0]['_version'];
        $k2 = $rows[1]['_key'];
        $v2 = $rows[1]['_version'];
        $k3 = $rows[2]['_key'];

        $otherKey = $this->getJson('/teams/other/partial')->json('data.0._key');

        // Exceeding maxChangesPerBatch (3) rejects with 422.
        $this->postJson('/teams/acme/partial/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'A']],
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'B']],
                ['row_key' => $k2, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'C']],
                ['row_key' => $k3, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'D']],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['changes']);

        // Partial commit (transactional: false): row 1 commits, row 2 fails validation, returning 200 partial + cell_errors map.
        $partial = $this->postJson('/teams/acme/partial/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                ['row_key' => $k1, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => 'Saved Partially'], 'version' => $v1],
                ['row_key' => $k2, 'column' => 'notes', 'interaction' => 'update', 'payload' => ['value' => ''], 'version' => $v2],
            ],
        ]);
        $partial->assertOk()
            ->assertJsonPath('partial', true)
            ->assertJsonPath('count', 1);
        $this->assertArrayHasKey("{$k2}:notes", $partial->json('cell_errors'));

        $this->assertSame('Saved Partially', $o1->fresh()->notes);
        $this->assertSame('Two', $o2->fresh()->notes);

        // Reorder blocks when search/filters are active unless allowWhileFiltered(true).
        $this->postJson('/teams/acme/partial/set?allow_reorder=1', [
            'operation' => 'reorder',
            'ordered_keys' => [$k3, $k1, $k2],
            'state' => ['search' => 'R-1'],
        ])->assertStatus(422);

        // Reorder enforces authorization BEFORE mutation.
        $this->postJson('/teams/acme/partial/set', [
            'operation' => 'reorder',
            'ordered_keys' => [$k3, $k1, $k2],
        ])->assertStatus(403);

        // Cross-tenant outsider key fails 403.
        $this->postJson('/teams/acme/partial/set?allow_reorder=1', [
            'operation' => 'reorder',
            'ordered_keys' => [$k3, $otherKey, $k1],
        ])->assertStatus(403);

        // Valid reorder persists contiguous sort_order values cleanly inside DB transaction.
        $this->postJson('/teams/acme/partial/set?allow_reorder=1', [
            'operation' => 'reorder',
            'ordered_keys' => [$k3, $k1, $k2],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 3);

        $this->assertSame(1, $o3->fresh()->amount_cents);
        $this->assertSame(2, $o1->fresh()->amount_cents);
        $this->assertSame(3, $o2->fresh()->amount_cents);
        $this->assertSame(4, $outsider->fresh()->amount_cents);
    }
}

final class CollaborativeOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('amount_cents');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('notes')->component(
                EditableTextCell::make()->rules(['required', 'string', 'max:100']),
            ),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(function (RowDetail $detail, Order $order): void {
            $detail->heading("Order {$order->order_number}");
        });
    }

    public function filterPresets(): array
    {
        return [
            FilterPreset::make('escalated', 'Escalated')
                ->query(static fn (Builder $q) => $q->where('is_priority', true)),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->perPageOptions([1, 10, 25])
            ->allowGuestMutations()
            ->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 100)
            ->allowRowPinning()
            ->pinRowWhen(static fn (Order $o): bool => $o->is_priority)
            ->commandPalette()
            ->contextMenu()
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true)
            ->listen(static fn (Request $req): ?string => $req->user() ? 'private:orders.'.$req->user()->getAuthIdentifier() : null, ['.OrderUpdated'], BroadcastMode::PatchRow)
            ->reorderable('amount_cents');
    }
}

final class PartialBatchAndReorderTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId)->orderBy('amount_cents');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('notes')->component(
                EditableTextCell::make()->rules(['required', 'string', 'max:100']),
            ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->perPageOptions([1, 10, 25])
            ->allowGuestMutations()
            ->allowBatchCellEditing(enabled: true, transactional: false, maxChangesPerBatch: 3)
            ->reorderable(
                column: 'amount_cents',
                authorize: static fn (Request $req): bool => $req->boolean('allow_reorder'),
            );
    }
}
