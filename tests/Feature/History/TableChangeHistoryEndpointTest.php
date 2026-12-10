<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\History;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\RowAction;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\Concerns\TracksTabulaChangeHistory;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;

final class TableChangeHistoryEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_change_history_table.php.stub';
        $migration->up();
    }

    public function test_opt_out_by_default_registers_zero_routes_emits_null_capabilities_and_executes_zero_history_queries(): void
    {
        Route::table('/plain-orders', PlainNoHistoryOrdersTable::class)->name('plain.orders');

        $this->assertFalse(Route::has('plain.orders.row.history'));
        $this->assertFalse(Route::has('plain.orders.row.history.snapshot'));
        $this->assertFalse(Route::has('plain.orders.row.history.revert'));
        $this->assertFalse(Route::has('plain.orders.scoped.row.history'));

        $order = Order::create([
            'order_number' => 'ORD-PLAIN',
            'status' => 'pending',
            'amount_cents' => 1000,
        ]);

        $user = new GenericUser(['id' => 1, 'name' => 'Operator']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $getResponse = $this->actingAs($user)->getJson('/plain-orders')->assertOk();
        $rowKey = (string) $getResponse->json('data.0._key');

        $getResponse
            ->assertJsonPath('schema.capabilities.change_history', false)
            ->assertJsonPath('schema.change_history', null)
            ->assertJsonPath('endpoints.row_history', null)
            ->assertJsonPath('endpoints.row_history_snapshot', null)
            ->assertJsonPath('endpoints.row_history_revert', null);

        $this->actingAs($user)->postJson('/plain-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'approved'],
        ])->assertOk();

        $queries = array_map(static fn (array $q): string => $q['query'], DB::getQueryLog());
        DB::disableQueryLog();

        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('tabula_change_history', $sql);
        }

        $this->assertSame(0, DB::table('tabula_change_history')->count());

        // Probing history URL directly returns 404 when disabled
        $this->actingAs($user)->getJson("/plain-orders/row/{$rowKey}/history")->assertNotFound();

        // Explicit route exclusion also suppresses registration even when table configures changeHistory
        Route::table('/no-history-route', EnabledHistoryOrdersTable::class)
            ->name('no.history.route')
            ->withoutChangeHistory();

        $this->assertFalse(Route::has('no.history.route.row.history'));
        $this->assertFalse(Route::has('no.history.route.row.history.revert'));
        $this->assertFalse(Route::has('no.history.route.scoped.row.history'));
    }

    public function test_write_paths_record_automatically_without_observer_duplicates_and_serve_filtered_timeline_and_snapshot(): void
    {
        config()->set('tabula.change_history.driver', 'database');

        Schema::create('observed_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->integer('amount_cents')->default(0);
            $table->boolean('is_priority')->default(false);
            $table->string('internal_secret')->nullable();
            $table->timestamps();
        });

        Route::table('/tracked-orders', EnabledHistoryOrdersTable::class)->name('tracked.orders');

        $alice = new GenericUser(['id' => 11, 'name' => 'Alice Admin']);
        $bob = new GenericUser(['id' => 22, 'name' => 'Bob Reviewer']);

        // 1. Quick-create records 'created' without duplicate observer entry
        $createRes = $this->actingAs($alice)->postJson('/tracked-orders/set', [
            'operation' => 'create_row',
            'values' => [
                'order_number' => 'ORD-500',
                'status' => 'pending',
                'amount_cents' => 2500,
                'reason' => 'Initial sales import',
                'ticket_id' => 'CRM-101',
            ],
        ])->assertStatus(201);

        $rowKey = (string) $createRes->json('row._key');

        // 2. Inline edit records 'inline_edit' with reason & ticket_id
        $this->actingAs($bob)->postJson('/tracked-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => [
                'value' => 5000,
                'reason' => 'Volume tier discount correction',
                'ticket_id' => 'FIN-202',
            ],
        ])->assertOk();

        // 3. MaskedTextCell read-only 'reveal' interaction MUST NOT record change history
        $this->actingAs($alice)->postJson('/tracked-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'internal_secret',
            'interaction' => 'reveal',
            'payload' => [],
        ])->assertOk();

        // 4. Batch edit on two rows consolidates multi-cell changes per row with a shared ULID batch_id
        $second = ObservedOrder::create([
            'order_number' => 'ORD-501',
            'status' => 'draft',
            'amount_cents' => 1000,
            'internal_secret' => 's2',
        ]);
        $listRes = $this->actingAs($alice)->getJson('/tracked-orders')->assertOk();
        $listRes
            ->assertJsonPath('schema.capabilities.change_history', true)
            ->assertJsonPath('schema.change_history.enabled', true)
            ->assertJsonPath('schema.change_history.can_revert_field', true)
            ->assertJsonPath('schema.change_history.can_restore_version', true)
            ->assertJsonPath('endpoints.row_history', '/tracked-orders/row/{rowKey}/history')
            ->assertJsonPath('endpoints.row_history_snapshot', '/tracked-orders/row/{rowKey}/history/snapshot')
            ->assertJsonPath('endpoints.row_history_revert', '/tracked-orders/row/{rowKey}/history/revert');

        $rowKey2 = null;

        foreach ((array) $listRes->json('data') as $row) {
            if (($row['cells']['order_number'] ?? null) === 'ORD-501') {
                $rowKey2 = (string) $row['_key'];

                break;
            }
        }

        $this->assertNotNull($rowKey2);

        $this->actingAs($alice)->postJson('/tracked-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $rowKey,
                    'column' => 'status',
                    'interaction' => 'update',
                    'payload' => ['value' => 'processing'],
                ],
                [
                    'row_key' => $rowKey,
                    'column' => 'amount_cents',
                    'interaction' => 'update',
                    'payload' => ['value' => 7500],
                ],
                [
                    'row_key' => $rowKey2,
                    'column' => 'status',
                    'interaction' => 'update',
                    'payload' => ['value' => 'processing'],
                ],
            ],
        ])->assertOk();

        // 5. Row action records 'action' with meta/reason
        $this->actingAs($bob)->postJson('/tracked-orders/action', [
            'scope' => 'row',
            'action' => 'escalate',
            'row_key' => $rowKey,
            'input' => ['reason' => 'Customer escalated', 'ticket_id' => 'SUP-9'],
        ])->assertOk();

        // 6. Bulk action (with partial failures enabled) & Kanban view-mode move record 'bulk_action' & 'inline_edit'
        $this->actingAs($alice)->postJson('/tracked-orders/action', [
            'scope' => 'bulk',
            'action' => 'sync_bulk_mark',
            'keys' => [$rowKey, $rowKey2],
            'input' => [],
        ])->assertOk();

        $this->actingAs($bob)->postJson('/tracked-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $rowKey,
            'payload' => ['to' => 'completed'],
        ])->assertOk();

        // Verify timeline endpoint returns non-duplicated ordered entries & filters work cleanly
        $timeline = $this->actingAs($alice)->getJson("/tracked-orders/row/{$rowKey}/history")->assertOk();
        $entries = $timeline->json('entries');

        // Expect exact 6 Tabula write events (created, inline_edit, batch_edit, action, bulk_action, inline_edit[kanban]) — ZERO observer duplicates, ZERO reveal entries
        $events = array_column($entries, 'event');
        $this->assertSame(['inline_edit', 'bulk_action', 'action', 'batch_edit', 'inline_edit', 'created'], $events);

        // Batch edit consolidated both 'status' & 'amount_cents' under one entry sharing batch_id with ORD-501
        $batchEntry = $entries[3];
        $batchFields = array_column($batchEntry['changes'], 'field');
        $this->assertSame(['status', 'amount_cents'], $batchFields);
        $this->assertNotNull($batchEntry['batch_id']);

        $row2Timeline = $this->actingAs($alice)->getJson("/tracked-orders/row/{$rowKey2}/history?event=batch_edit")->assertOk();
        $this->assertSame($batchEntry['batch_id'], $row2Timeline->json('entries.0.batch_id'));

        // Filter by column & actor
        $filteredCol = $this->actingAs($alice)->getJson("/tracked-orders/row/{$rowKey}/history?column=amount_cents&actor=22")->assertOk();
        $this->assertCount(1, $filteredCol->json('entries'));
        $this->assertSame('Volume tier discount correction', $filteredCol->json('entries.0.reason'));
        $this->assertSame('FIN-202', $filteredCol->json('entries.0.ticket_id'));

        // Hidden / unknown column filter returns 422
        $this->actingAs($alice)->getJson("/tracked-orders/row/{$rowKey}/history?column=hidden_cost")->assertStatus(422);

        // Tampered tb1_ key returns 403
        $this->actingAs($alice)->getJson('/tracked-orders/row/tb1_tampered/history')->assertStatus(403);

        // Snapshot endpoint reconstructs point-in-time state cleanly
        $inlineAmountEntryId = (string) $filteredCol->json('entries.0.id');
        $snapRes = $this->actingAs($alice)->getJson("/tracked-orders/row/{$rowKey}/history/snapshot?entry_id={$inlineAmountEntryId}")
            ->assertOk()
            ->assertJsonPath('truncated', false);
        $snapFields = array_column($snapRes->json('fields'), null, 'field');
        $this->assertSame(5000, $snapFields['amount_cents']['snapshot_value']);
        $this->assertSame(7500, $snapFields['amount_cents']['compare_value']);
        $this->assertSame('pending', $snapFields['status']['snapshot_value']);
        $this->assertSame('completed', $snapFields['status']['compare_value']);
        $this->assertTrue($snapFields['internal_secret']['redacted']);

        // Retention prune command removes aged entries safely
        DB::table('tabula_change_history')
            ->where('id', $inlineAmountEntryId)
            ->update(['occurred_at' => CarbonImmutable::now('UTC')->subDays(45)->format('Y-m-d H:i:s.u')]);

        config()->set('tabula.change_history.retention_days', 30);
        Artisan::call('tabula:prune');
        $this->assertNull(DB::table('tabula_change_history')->where('id', $inlineAmountEntryId)->first());
    }

    public function test_queued_bulk_action_records_with_batch_id_and_row_detail_and_embed_strip_correctly(): void
    {
        config()->set('tabula.change_history.driver', 'database');
        config()->set('queue.default', 'sync');

        Schema::create('observed_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->integer('amount_cents')->default(0);
            $table->boolean('is_priority')->default(false);
            $table->string('internal_secret')->nullable();
            $table->timestamps();
        });

        Route::table('/queued-orders', QueuedHistoryOrdersTable::class)->name('queued.orders');

        $user = new GenericUser(['id' => 7, 'name' => 'Queue Admin']);
        $o1 = ObservedOrder::create(['order_number' => 'Q-1', 'status' => 'pending', 'amount_cents' => 100]);
        $o2 = ObservedOrder::create(['order_number' => 'Q-2', 'status' => 'pending', 'amount_cents' => 200]);

        $list = $this->actingAs($user)->getJson('/queued-orders')->assertOk();
        $k1 = (string) $list->json('data.0._key');
        $k2 = (string) $list->json('data.1._key');

        $this->actingAs($user)->postJson('/queued-orders/action', [
            'scope' => 'bulk',
            'action' => 'queued_prioritize',
            'keys' => [$k1, $k2],
            'input' => [],
        ])->assertStatus(202);

        $h1 = $this->actingAs($user)->getJson("/queued-orders/row/{$k1}/history")->assertOk();
        $h2 = $this->actingAs($user)->getJson("/queued-orders/row/{$k2}/history")->assertOk();

        $this->assertSame('bulk_action', $h1->json('entries.0.event'));
        $this->assertSame('bulk_action', $h2->json('entries.0.event'));
        $this->assertSame($h1->json('entries.0.batch_id'), $h2->json('entries.0.batch_id'));

        // RowDetail includes change_history section with lazy=true on normal detail endpoint
        $detail = $this->actingAs($user)->getJson("/queued-orders/row/{$k1}/details")->assertOk();
        $sections = $detail->json('sections');
        $types = array_column($sections, 'type');
        $this->assertContains('change_history', $types);

        // Signed public embed strips all change history capabilities, schema, endpoints, and detail sections
        $embedUrl = (string) QueuedHistoryOrdersTable::signedEmbedUrl();
        $embedRes = $this->getJson($embedUrl)->assertOk();
        $embedRes
            ->assertJsonPath('schema.capabilities.change_history', false)
            ->assertJsonPath('schema.change_history', null)
            ->assertJsonPath('endpoints.row_history', null)
            ->assertJsonPath('endpoints.row_history_snapshot', null)
            ->assertJsonPath('endpoints.row_history_revert', null);

        $stripped = $this->app->make(TablePayloadSerializer::class)->stripPayloadForEmbed(
            [
                'schema' => [
                    'capabilities' => ['change_history' => true],
                    'change_history' => ['enabled' => true],
                    'columns' => [],
                ],
                'detail' => [
                    'heading' => 'Order',
                    'sections' => $sections,
                ],
                'endpoints' => ['get' => '/queued-orders', 'row_history' => '/x'],
            ],
            new QueuedHistoryOrdersTable,
            TableConfig::make()->publicEmbed(enabled: true)->changeHistory(),
            Request::create('/queued-orders'),
        );

        $this->assertFalse($stripped['schema']['capabilities']['change_history']);
        $this->assertNull($stripped['schema']['change_history']);
        $this->assertNull($stripped['endpoints']['row_history']);
        $this->assertSame(['stats'], array_column($stripped['detail']['sections'], 'type'));
    }

    public function test_policy_gates_and_scoped_subtable_change_history_endpoints_work_end_to_end(): void
    {
        config()->set('tabula.change_history.driver', 'database');

        Route::table('/scoped-orders', ParentOrdersWithSubHistoryTable::class)->name('scoped.orders');

        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $order = Order::create([
            'team_id' => $team->id,
            'order_number' => 'ORD-PAR',
            'status' => 'pending',
            'amount_cents' => 3000,
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id,
            'sku' => 'SKU-A',
            'qty' => 2,
        ]);

        // Denied viewer -> schema.change_history null, endpoints null, 403 HTTP probe
        $deniedViewer = new GenericUser(['id' => 90, 'name' => 'Guest', 'can_view_history' => false, 'can_revert_history' => false]);
        $viewOnlyUser = new GenericUser(['id' => 91, 'name' => 'Auditor', 'can_view_history' => true, 'can_revert_history' => false]);

        $parentListDenied = $this->actingAs($deniedViewer)->getJson('/scoped-orders')->assertOk();
        $parentListDenied
            ->assertJsonPath('schema.change_history', null)
            ->assertJsonPath('endpoints.row_history', null)
            ->assertJsonPath('endpoints.row_history_revert', null);

        $parentKey = (string) $parentListDenied->json('data.0._key');
        $this->actingAs($deniedViewer)->getJson("/scoped-orders/row/{$parentKey}/history")->assertForbidden();

        // View-only user sees row_history & snapshot, but row_history_revert is null
        $parentListAllowed = $this->actingAs($viewOnlyUser)->getJson('/scoped-orders')->assertOk();
        $parentListAllowed
            ->assertJsonPath('endpoints.row_history', '/scoped-orders/row/{rowKey}/history')
            ->assertJsonPath('endpoints.row_history_revert', null)
            ->assertJsonPath('schema.change_history.can_revert_field', false);

        // Open detail on parent order to resolve signed scoped sub-table endpoints
        $details = $this->actingAs($viewOnlyUser)->getJson("/scoped-orders/row/{$parentKey}/details")->assertOk();
        $subEndpoints = $details->json('sub_tables.items.endpoints');
        $this->assertNotNull($subEndpoints['row_history']);
        $this->assertStringContainsString('/scoped/', $subEndpoints['row_history']);

        $subRows = $this->actingAs($viewOnlyUser)->getJson((string) $subEndpoints['get'])->assertOk();
        $itemKey = (string) $subRows->json('data.0._key');

        // Edit child item inline through scoped /set endpoint -> records history under scoped route
        $this->actingAs($viewOnlyUser)->postJson((string) $subEndpoints['set'], [
            'operation' => 'component_interaction',
            'row_key' => $itemKey,
            'column' => 'qty',
            'interaction' => 'update',
            'payload' => ['value' => 5],
        ])->assertOk();

        $scopedHistoryUrl = str_replace('{rowKey}', $itemKey, (string) $subEndpoints['row_history']);
        $scopedHistory = $this->actingAs($viewOnlyUser)->getJson($scopedHistoryUrl)->assertOk();
        $this->assertCount(1, $scopedHistory->json('entries'));
        $this->assertSame(2, $scopedHistory->json('entries.0.changes.0.old_value'));
        $this->assertSame(5, $scopedHistory->json('entries.0.changes.0.new_value'));
        $this->assertSame('qty', $scopedHistory->json('entries.0.changes.0.field'));
    }

    public function test_endpoint_isolates_facets_from_hidden_only_entries_and_rejects_malformed_cursor_with_422(): void
    {
        config()->set('tabula.change_history.driver', 'database');

        Schema::create('observed_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->integer('amount_cents')->default(0);
            $table->boolean('is_priority')->default(false);
            $table->string('internal_secret')->nullable();
            $table->timestamps();
        });

        Route::table('/facet-orders', EnabledHistoryOrdersTable::class)->name('facet.orders');

        $alice = new GenericUser(['id' => 11, 'name' => 'Alice Visible']);
        $order = ObservedOrder::withoutEvents(static fn (): ObservedOrder => ObservedOrder::create([
            'order_number' => 'ORD-FACET',
            'status' => 'pending',
            'amount_cents' => 1000,
        ]));

        $list = $this->actingAs($alice)->getJson('/facet-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        DB::table('tabula_change_history')->insert([
            [
                'id' => '01J00000000000000000VIS001',
                'table_name' => 'observed_orders',
                'subject_type' => $order->getMorphClass(),
                'subject_id' => (string) $order->getKey(),
                'tenant_scope' => null,
                'event' => 'inline_edit',
                'changes' => json_encode([['field' => 'status', 'old_value' => 'draft', 'new_value' => 'pending', 'redacted' => false]], JSON_THROW_ON_ERROR),
                'changed_fields' => json_encode(['status'], JSON_THROW_ON_ERROR),
                'actor_id' => '11',
                'actor_label' => 'Alice Visible',
                'occurred_at' => '2026-12-08 10:00:00.000000',
            ],
            [
                'id' => '01J00000000000000000HID001',
                'table_name' => 'observed_orders',
                'subject_type' => $order->getMorphClass(),
                'subject_id' => (string) $order->getKey(),
                'tenant_scope' => null,
                'event' => 'bulk_action',
                'changes' => json_encode([['field' => 'hidden_cost', 'old_value' => 10, 'new_value' => 99, 'redacted' => false]], JSON_THROW_ON_ERROR),
                'changed_fields' => json_encode(['hidden_cost'], JSON_THROW_ON_ERROR),
                'actor_id' => '999',
                'actor_label' => 'Hidden Margin Bot',
                'occurred_at' => '2026-12-08 11:00:00.000000',
            ],
        ]);

        $res = $this->actingAs($alice)->getJson("/facet-orders/row/{$rowKey}/history")->assertOk();
        $this->assertCount(1, $res->json('entries'));
        $this->assertSame(['11'], array_column($res->json('available_actors'), 'id'));
        $this->assertSame(['inline_edit'], $res->json('available_events'));

        $badJsonCursor = rtrim(strtr(base64_encode('{"o":"invalid","i":"1"}'), '+/', '-_'), '=');

        $this->actingAs($alice)
            ->getJson("/facet-orders/row/{$rowKey}/history?cursor={$badJsonCursor}")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cursor']);

        $this->actingAs($alice)
            ->getJson("/facet-orders/row/{$rowKey}/history?cursor=malformed-raw-cursor")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cursor']);

        // Custom drivers continue to receive opaque cursors without 422 rejection
        Tabula::extendChangeHistoryDriver('opaque_cursor_driver', static fn (): ChangeHistoryDriver => new class implements ChangeHistoryDriver
        {
            public function record(ChangeHistoryEntry $entry): void {}

            public function listForRow(string $subjectType, string $subjectId, ?string $tenantScope, ChangeHistoryFilter $filter): ChangeHistoryPage
            {
                return new ChangeHistoryPage([], nextCursor: $filter->cursor);
            }

            public function findEntry(string $entryId, string $subjectType, string $subjectId, ?string $tenantScope): ?ChangeHistoryEntry
            {
                return null;
            }

            public function entriesAfter(string $entryId, string $subjectType, string $subjectId, ?string $tenantScope, int $limit): array
            {
                return ['entries' => [], 'truncated' => false];
            }

            public function supportsRecording(): bool
            {
                return false;
            }

            public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
            {
                return 0;
            }
        });
        Route::table('/custom-cursor-orders', CustomDriverHistoryOrdersTable::class)->name('custom.cursor.orders');
        $customList = $this->actingAs($alice)->getJson('/custom-cursor-orders')->assertOk();
        $customKey = (string) $customList->json('data.0._key');
        $this->actingAs($alice)
            ->getJson("/custom-cursor-orders/row/{$customKey}/history?cursor=opaque-token-123")
            ->assertOk()
            ->assertJsonPath('next_cursor', 'opaque-token-123');
    }

    public function test_batch_edit_and_bulk_actions_preserve_eager_loads_and_avoid_n_plus_one_under_prevent_lazy_loading(): void
    {
        config()->set('tabula.change_history.driver', 'database');
        config()->set('queue.default', 'sync');

        Route::table('/eager-history-orders', EagerRelationHistoryOrdersTable::class)->name('eager.history.orders');

        $admin = new GenericUser(['id' => 1, 'name' => 'Eager Admin']);
        $customer = Customer::create(['name' => 'Acme Co', 'email' => 'ops@acme.test', 'country' => 'US']);

        for ($i = 1; $i <= 5; $i++) {
            Order::create([
                'customer_id' => $customer->id,
                'order_number' => "ORD-E{$i}",
                'status' => 'draft',
                'amount_cents' => 1000 * $i,
                'is_priority' => false,
            ]);
        }

        $list = $this->actingAs($admin)->getJson('/eager-history-orders')->assertOk();
        $rows = (array) $list->json('data');
        $this->assertCount(5, $rows);
        $keys = array_map(static fn (array $row): string => (string) $row['_key'], $rows);
        $versions = array_map(static fn (array $row): string => (string) $row['_version'], $rows);

        Model::preventLazyLoading(true);

        try {
            // 1. Batch edit 5 rows -> single scoped batch reload, zero N+1 fresh() queries, zero lazy-loading violations
            $batchChanges = [];

            foreach ($keys as $idx => $key) {
                $batchChanges[] = [
                    'row_key' => $key,
                    'column' => 'status',
                    'interaction' => 'update',
                    'payload' => ['value' => 'reviewed'],
                    'version' => $versions[$idx],
                ];
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $batchRes = $this->actingAs($admin)->postJson('/eager-history-orders/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $batchChanges,
            ])->assertOk();
            $batchQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertCount(5, $batchRes->json('updated_rows'));

            $orderSelects = array_values(array_filter(
                $batchQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"'),
            ));
            $customerSelects = array_values(array_filter(
                $batchQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"customers"'),
            ));
            // 1 initial loadScopedModelsById + 1 post-transaction loadScopedModelsById = 2 batch SELECTs total (NOT 7+)
            $this->assertCount(2, $orderSelects);
            $this->assertCount(2, $customerSelects);

            // 2. Partial batch edit (4 valid + 1 stale version) -> zero lazy-loading violations
            Route::table('/partial-eager-history-orders', PartialEagerRelationHistoryOrdersTable::class)->name('partial.eager.history.orders');
            $partialVersions = array_column((array) $batchRes->json('updated_rows'), '_version', '_key');
            $partialChanges = [];

            foreach ($keys as $idx => $key) {
                $partialChanges[] = [
                    'row_key' => $key,
                    'column' => 'status',
                    'interaction' => 'update',
                    'payload' => ['value' => 'approved'],
                    'version' => $idx === 4 ? 'stale-ver' : ($partialVersions[$key] ?? ''),
                ];
            }

            $this->actingAs($admin)->postJson('/partial-eager-history-orders/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $partialChanges,
            ])->assertOk()->assertJsonPath('partial', true)->assertJsonPath('count', 4);

            // 3. Sync bulk action across 5 rows -> single batch reload for history diffing, zero N+1 fresh()
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->postJson('/eager-history-orders/action', [
                'scope' => 'bulk',
                'action' => 'bulk_prioritize',
                'keys' => $keys,
                'input' => [],
            ])->assertOk();
            $bulkQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $bulkOrderSelects = array_values(array_filter(
                $bulkQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"'),
            ));
            $bulkCustomerSelects = array_values(array_filter(
                $bulkQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"customers"'),
            ));
            // 1 initial bulk load + 1 reloadModelsForHistory batch WHERE IN = 2 batch SELECTs total (NOT 6+)
            $this->assertCount(2, $bulkOrderSelects);
            $this->assertCount(2, $bulkCustomerSelects);

            // 3.5 Partial-failure bulk action across 5 rows (4 succeed, 1 fails) -> single batch reload, zero N+1 fresh()
            $partialBulkBefore = DB::table('tabula_change_history')
                ->where('table_name', 'eager_relation_history_orders')
                ->where('event', 'bulk_action')
                ->count();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->postJson('/eager-history-orders/action', [
                'scope' => 'bulk',
                'action' => 'partial_bulk_status',
                'keys' => $keys,
                'input' => [],
            ])->assertOk()
                ->assertJsonPath('meta.succeeded_count', 4)
                ->assertJsonPath('meta.failed_count', 1);
            $partialBulkQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $partialBulkOrderSelects = array_values(array_filter(
                $partialBulkQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"'),
            ));
            $partialBulkCustomerSelects = array_values(array_filter(
                $partialBulkQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"customers"'),
            ));
            // 1 initial bulk load + 1 reloadModelsForHistory batch WHERE IN = 2 batch SELECTs total (NOT 5+)
            $this->assertCount(2, $partialBulkOrderSelects);
            $this->assertCount(2, $partialBulkCustomerSelects);

            $partialBulkAfter = DB::table('tabula_change_history')
                ->where('table_name', 'eager_relation_history_orders')
                ->where('event', 'bulk_action')
                ->count();
            $this->assertSame(4, $partialBulkAfter - $partialBulkBefore);

            // 4. Queued bulk action across 5 rows -> single batch reload inside RunBulkActionJob
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->postJson('/eager-history-orders/action', [
                'scope' => 'bulk',
                'action' => 'queued_unprioritize',
                'keys' => $keys,
                'input' => [],
            ])->assertStatus(202);
            $queuedQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $queuedOrderSelects = array_values(array_filter(
                $queuedQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"'),
            ));
            // 1 chunkById query + 1 reloadModelsForHistory batch WHERE IN (+ 1 empty trailing chunk check by chunkById)
            $this->assertLessThanOrEqual(3, count($queuedOrderSelects));

            // 4.5 Select-all-matching bulk action -> single batch reload per chunk under preventLazyLoading
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->postJson('/eager-history-orders/action', [
                'scope' => 'bulk',
                'action' => 'bulk_prioritize',
                'select_all_matching' => true,
                'query' => [],
                'input' => [],
            ])->assertOk();
            $selectAllQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $selectAllOrderSelects = array_values(array_filter(
                $selectAllQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"') && ! str_contains($sql, 'count('),
            ));
            $this->assertLessThanOrEqual(3, count($selectAllOrderSelects));

            // 5. Hard-deleted rows in bulk action skip per-row fallback queries cleanly
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->postJson('/eager-history-orders/action', [
                'scope' => 'bulk',
                'action' => 'force_purge',
                'keys' => [$keys[0], $keys[1]],
                'input' => [],
            ])->assertOk();
            $deleteQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $deleteOrderSelects = array_values(array_filter(
                $deleteQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"'),
            ));
            // 1 initial load + 1 reloadModelsForHistory batch WHERE IN (returning 0 rows) = 2 SELECTs total
            $this->assertCount(2, $deleteOrderSelects);

            // 6. Multi-row batch edit where rows fall out of scoped table query -> single batch fallback WHERE IN reload
            Route::table('/scoped-eager-history-orders', ScopedEagerRelationHistoryOrdersTable::class)->name('scoped.eager.history.orders');
            $scopedList = $this->actingAs($admin)->getJson('/scoped-eager-history-orders')->assertOk();
            $scopedRows = (array) $scopedList->json('data');
            $this->assertCount(3, $scopedRows);

            $scopedChanges = [];

            foreach ($scopedRows as $scopedRow) {
                $scopedChanges[] = [
                    'row_key' => (string) $scopedRow['_key'],
                    'column' => 'status',
                    'interaction' => 'update',
                    'payload' => ['value' => 'archived'],
                    'version' => (string) $scopedRow['_version'],
                ];
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->postJson('/scoped-eager-history-orders/set', [
                'operation' => 'batch_component_interaction',
                'changes' => $scopedChanges,
            ])->assertOk()->assertJsonPath('count', 0);
            $outOfScopeQueries = array_map(static fn (array $q): string => strtolower($q['query']), DB::getQueryLog());
            DB::disableQueryLog();

            $outOfScopeOrderSelects = array_values(array_filter(
                $outOfScopeQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"orders"'),
            ));
            $outOfScopeCustomerSelects = array_values(array_filter(
                $outOfScopeQueries,
                static fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, '"customers"'),
            ));
            // 1 initial loadScopedModelsById + 1 post-tx loadScopedModelsById (0 rows) + 1 batch fallback WHERE IN = 3 SELECTs (NOT 5+)
            $this->assertCount(3, $outOfScopeOrderSelects);
            $this->assertCount(2, $outOfScopeCustomerSelects);
            $this->assertSame(
                3,
                DB::table('tabula_change_history')
                    ->where('table_name', 'scoped_eager_relation_history_orders')
                    ->where('event', 'batch_edit')
                    ->count(),
            );
        } finally {
            Model::preventLazyLoading(false);
        }
    }
}

final class ObservedOrder extends Model
{
    use TracksTabulaChangeHistory;

    protected $table = 'observed_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'is_priority' => 'boolean',
        ];
    }
}

final class PlainNoHistoryOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->allowRowSelection();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (Order $order, string $value): mixed => $order->forceFill(['status' => $value])->save()),
                ),
        ];
    }
}

final class EnabledHistoryOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return ObservedOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(enabled: true)
            ->allowRowSelection(true)
            ->changeHistory(function (ChangeHistoryConfig $ch): void {
                $ch->allowFieldRevert(['status', 'amount_cents'])
                    ->allowVersionRestore(true)
                    ->showIp(true);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (ObservedOrder $order, mixed $value): mixed => $order->forceFill(['status' => (string) $value])->save()),
                ),
            MoneyColumn::make('amount_cents', 'Amount')
                ->inCents()
                ->currency('USD')
                ->component(
                    EditableMoneyCell::make()
                        ->inCents()
                        ->currency('USD')
                        ->saveUsing(static fn (ObservedOrder $order, mixed $value): mixed => $order->forceFill(['amount_cents' => (int) $value])->save()),
                ),
            BooleanColumn::make('is_priority', 'Priority'),
            TextColumn::make('internal_secret', 'Secret')
                ->component(MaskedTextCell::make()->revealable(true)),
            TextColumn::make('hidden_cost', 'Cost')->visible(static fn (): bool => false),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([
            ActionField::text('order_number', 'Order #')->required(),
            ActionField::text('status', 'Status')->required(),
            ActionField::number('amount_cents', 'Amount'),
        ]);
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make('kanban')
                ->groupBy('status')
                ->onMove(static function (ObservedOrder $order, string $to): ComponentInteractionResult {
                    $order->forceFill(['status' => $to])->save();

                    return ComponentInteractionResult::updated($order->fresh() ?? $order);
                }),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('escalate', 'Escalate')
                ->fields([
                    ActionField::textarea('reason', 'Reason')->required(),
                    ActionField::text('ticket_id', 'Ticket'),
                ])
                ->handle(static function (ObservedOrder $order): ActionResult {
                    $order->forceFill(['is_priority' => true])->save();

                    return ActionResult::success()->refreshRow($order);
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('sync_bulk_mark', 'Mark Bulk')
                ->mode(ExecutionMode::Sync)
                ->allowPartialFailures(true)
                ->handle(static function (ObservedOrder $order): void {
                    $order->forceFill(['status' => 'reviewed'])->save();
                }),
        ];
    }
}

final class QueuedHistoryOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return ObservedOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->allowRowSelection(true)
            ->publicEmbed(enabled: true)
            ->changeHistory(function (ChangeHistoryConfig $ch): void {
                $ch->allowFieldRevert(['status']);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            BooleanColumn::make('is_priority', 'Priority'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail, ObservedOrder $order): void {
                $detail
                    ->heading($order->order_number)
                    ->stats(['Status' => $order->status])
                    ->changeHistory(perPage: 15, showPointInTimeDiff: true);
            });
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('queued_prioritize', 'Prioritize Queued')
                ->mode(ExecutionMode::Queued)
                ->handle(static function (Collection $orders): void {
                    foreach ($orders as $order) {
                        if ($order instanceof ObservedOrder) {
                            $order->forceFill(['is_priority' => true])->save();
                        }
                    }
                }),
        ];
    }
}

final class ParentOrdersWithSubHistoryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->viewAuthorize(static fn (Request $req): bool => (bool) ($req->user()->can_view_history ?? false))
                ->revertAuthorize(static fn (Request $req): bool => (bool) ($req->user()->can_revert_history ?? false))
                ->allowFieldRevert(['status']);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail): void {
                $detail->subTable('items', ChildOrderItemsHistoryTable::class);
            });
    }
}

final class ChildOrderItemsHistoryTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return OrderItem::query()->where('order_id', $order instanceof Order ? $order->id : 0);
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->viewAuthorize(static fn (Request $req): bool => (bool) ($req->user()->can_view_history ?? false))
                ->allowFieldRevert(['qty']);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU'),
            TextColumn::make('qty', 'Qty')
                ->component(
                    EditableNumberCell::make()
                        ->saveUsing(static fn (OrderItem $item, mixed $val): mixed => $item->forceFill(['qty' => (int) $val])->save()),
                ),
        ];
    }
}

class EagerRelationHistoryOrdersTable extends AbstractTable
{
    protected bool $transactionalBatch = true;

    public function name(): string
    {
        return 'eager_relation_history_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with('customer');
    }

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(enabled: true, transactional: $this->transactionalBatch)
            ->allowRowSelection(enabled: true, allowSelectAllMatching: true)
            ->changeHistory(function (ChangeHistoryConfig $ch): void {
                $ch->allowFieldRevert(['status', 'is_priority']);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('customer.name', 'Customer'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static function (Order $order, mixed $value): ComponentInteractionResult {
                            $order->forceFill(['status' => (string) $value])->save();

                            return ComponentInteractionResult::updated($order);
                        }),
                ),
            BooleanColumn::make('is_priority', 'Priority'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_prioritize', 'Prioritize')
                ->mode(ExecutionMode::Sync)
                ->handle(static function (Collection $orders): void {
                    foreach ($orders as $order) {
                        if ($order instanceof Order) {
                            $order->forceFill(['is_priority' => true])->save();
                        }
                    }
                }),
            BulkAction::make('queued_unprioritize', 'Queued Unprioritize')
                ->mode(ExecutionMode::Queued)
                ->handle(static function (Collection $orders): void {
                    foreach ($orders as $order) {
                        if ($order instanceof Order) {
                            $order->forceFill(['is_priority' => false])->save();
                        }
                    }
                }),
            BulkAction::make('partial_bulk_status', 'Partial Status')
                ->mode(ExecutionMode::Sync)
                ->allowPartialFailures(true)
                ->handle(static function (Order $order): void {
                    if ($order->order_number === 'ORD-E5') {
                        throw new \RuntimeException('Simulated failure for ORD-E5');
                    }

                    $order->forceFill(['status' => 'escalated'])->save();
                }),
            ForceDeleteAction::make('force_purge', 'Purge'),
        ];
    }
}

final class PartialEagerRelationHistoryOrdersTable extends EagerRelationHistoryOrdersTable
{
    protected bool $transactionalBatch = false;
}

final class ScopedEagerRelationHistoryOrdersTable extends EagerRelationHistoryOrdersTable
{
    public function name(): string
    {
        return 'scoped_eager_relation_history_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with('customer')->where('status', '!=', 'archived');
    }
}

final class CustomDriverHistoryOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return ObservedOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->driver('opaque_cursor_driver');
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }
}
