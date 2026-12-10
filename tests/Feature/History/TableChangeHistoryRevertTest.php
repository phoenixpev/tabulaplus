<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\History;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Contracts\ApprovalStore;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\Events\ApprovalChainCompleted;
use Tabula\Events\TableChangeHistoryReverted;
use Tabula\Events\TableChangeHistoryRevertQueuedForApproval;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\Concerns\TracksTabulaChangeHistory;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;
use Tabula\History\DTO\FieldChange;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableChangeHistoryRevertTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_change_history_table.php.stub',
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }
    }

    public function test_single_field_revert_snapshot_restore_and_custom_writer(): void
    {
        Event::fake([TableChangeHistoryReverted::class]);
        config()->set('tabula.change_history.driver', 'database');

        Route::table('/revert-orders', RevertableOrdersTable::class)->name('revert.orders');

        $admin = new GenericUser(['id' => 1, 'name' => 'Sarah Chen', 'can_revert' => true]);
        $order = Order::create([
            'order_number' => 'ORD-700',
            'status' => 'draft',
            'amount_cents' => 1000,
            'notes' => 'Original note',
            'internal_secret' => 's1',
        ]);

        $list0 = $this->actingAs($admin)->getJson('/revert-orders')->assertOk();
        $rowKey = (string) $list0->json('data.0._key');

        // Edit #1: amount 1000 -> 2500
        $this->actingAs($admin)->postJson('/revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => ['value' => 2500],
        ])->assertOk();

        // Edit #2: status draft -> approved
        $this->actingAs($admin)->postJson('/revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'approved'],
        ])->assertOk();

        $history = $this->actingAs($admin)->getJson("/revert-orders/row/{$rowKey}/history")->assertOk();
        $entries = $history->json('entries');
        $version = (string) $history->json('version');
        $statusEntryId = (string) $entries[0]['id'];
        $amountEntryId = (string) $entries[1]['id'];

        // Validate via ComponentInteraction rules (min:100 on amount_cents rejects 10? Actually before is 1000; test target='after' invalid or inject via driver)
        // First revert status 'before' -> 'draft'
        $revertRes = $this->actingAs($admin)
            ->withHeaders(['Idempotency-Key' => 'rev-key-1'])
            ->postJson("/revert-orders/row/{$rowKey}/history/revert", [
                'entry_id' => $statusEntryId,
                'mode' => 'field',
                'field' => 'status',
                'target' => 'before',
                'version' => $version,
                'reason' => 'Reverting premature approval after review',
                'ticket_id' => 'INC-42',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'reverted')
            ->assertJsonPath('row.cells.status', 'draft')
            ->assertJsonPath('entry.event', 'revert_field')
            ->assertJsonPath('entry.reverted_from_entry_id', $statusEntryId)
            ->assertJsonPath('entry.ticket_id', 'INC-42');

        $this->assertSame('draft', $order->fresh()->status);
        Event::assertDispatched(TableChangeHistoryReverted::class, 1);

        // Idempotent replay does NOT double-revert or throw version conflict
        $this->actingAs($admin)
            ->withHeaders(['Idempotency-Key' => 'rev-key-1'])
            ->postJson("/revert-orders/row/{$rowKey}/history/revert", [
                'entry_id' => $statusEntryId,
                'mode' => 'field',
                'field' => 'status',
                'target' => 'before',
                'version' => $version,
                'reason' => 'Reverting premature approval after review',
                'ticket_id' => 'INC-42',
            ])
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('status', 'reverted');

        $this->flushHeaders();
        Event::assertDispatched(TableChangeHistoryReverted::class, 1);

        // Restore full snapshot back to just after Edit #1 (amount=2500, status=draft)
        $freshVer = (string) $revertRes->json('row._version');
        // Edit #3 sets amount=9999 so restoring snapshot at $amountEntryId changes amount 9999->2500
        $edit3 = $this->actingAs($admin)->postJson('/revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => ['value' => 9999],
        ])->assertOk();

        $verBeforeRestore = (string) $edit3->json('row._version');
        $this->actingAs($admin)->postJson("/revert-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $amountEntryId,
            'mode' => 'snapshot',
            'fields' => ['amount_cents'],
            'version' => $verBeforeRestore,
            'reason' => 'Restore amount to post-Edit #1 value',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'reverted')
            ->assertJsonPath('row.cells.amount_cents', 2500)
            ->assertJsonPath('entry.event', 'restore_snapshot')
            ->assertJsonPath('entry.reverted_from_entry_id', $amountEntryId);

        $this->assertSame(2500, $order->fresh()->amount_cents);

        // Custom revertUsing writer callback works seamlessly
        Route::table('/custom-writer-orders', CustomRevertWriterTable::class)->name('custom.writer.orders');
        $cwList = $this->actingAs($admin)->getJson('/custom-writer-orders')->assertOk();
        $cwKey = (string) $cwList->json('data.0._key');
        $this->actingAs($admin)->postJson('/custom-writer-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $cwKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'archived'],
        ])->assertOk();

        $cwHist = $this->actingAs($admin)->getJson("/custom-writer-orders/row/{$cwKey}/history")->assertOk();
        $this->actingAs($admin)->postJson("/custom-writer-orders/row/{$cwKey}/history/revert", [
            'entry_id' => (string) $cwHist->json('entries.0.id'),
            'mode' => 'field',
            'field' => 'status',
            'version' => (string) $cwHist->json('version'),
        ])->assertOk();
        $this->assertSame('custom_reverted_status', $order->fresh()->notes);
    }

    public function test_revert_enforces_auth_before_lock_423_version_409_reason_and_column_allowlists_422(): void
    {
        config()->set('tabula.change_history.driver', 'database');

        Route::table('/strict-orders', BoundedRevertableOrdersTable::class)->name('strict.orders');

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin', 'can_revert' => true]);
        $otherEditor = new GenericUser(['id' => 2, 'name' => 'Other Editor', 'can_revert' => true]);
        $readOnly = new GenericUser(['id' => 3, 'name' => 'Read Only', 'can_revert' => false]);

        $order = Order::create([
            'order_number' => 'ORD-800',
            'status' => 'pending',
            'amount_cents' => 2000,
            'internal_secret' => 's-secret',
        ]);

        $list = $this->actingAs($admin)->getJson('/strict-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        $this->actingAs($admin)->postJson('/strict-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'approved'],
        ])->assertOk();

        $history = $this->actingAs($admin)->getJson("/strict-orders/row/{$rowKey}/history")->assertOk();
        $entryId = (string) $history->json('entries.0.id');
        $freshVersion = (string) $history->json('version');

        // Other editor acquires active RowLockManager lock AND submit stale version
        $lockManager = $this->app->make(RowLockManager::class);
        $lockReq = Request::create('/strict-orders/set', 'POST');
        $lockReq->setUserResolver(static fn () => $otherEditor);
        $lockManager->acquire('revertable_orders', $order->id, $lockReq, 60, true);

        // 1. Authorization ALWAYS beats lock (403, not 423/409)
        $this->actingAs($readOnly)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'status',
            'version' => 'stale-ver',
            'reason' => 'Unauthorized attempt',
        ])->assertForbidden();

        // 2. Authorized actor blocked by active lock gets 423 Locked with code 'row_locked'
        $this->actingAs($admin)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'status',
            'version' => 'stale-ver',
            'reason' => 'Locked attempt',
        ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'row_locked')
            ->assertJsonPath('locked_by.name', 'Other Editor');

        $lockManager->release('revertable_orders', $order->id, $lockReq);

        // 3. Stale _version gets 409 Conflict with fresh row
        $this->actingAs($admin)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'status',
            'version' => 'stale-version-value',
            'reason' => 'Stale version attempt',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row.cells.status', 'approved');

        // 4. Short/missing reason gets 422 validation_failed
        $this->actingAs($admin)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'status',
            'version' => $freshVersion,
            'reason' => 'no',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        // 5. Reject non-revertible, sensitive, computed, PK, or version columns with 422 field_not_revertible
        foreach (['notes', 'internal_secret', 'computed_total', 'id', 'updated_at'] as $blockedField) {
            $this->actingAs($admin)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
                'entry_id' => $entryId,
                'mode' => 'field',
                'field' => $blockedField,
                'version' => $freshVersion,
                'reason' => 'Valid length reason string',
            ])
                ->assertStatus(422)
                ->assertJsonPath('code', 'field_not_revertible');
        }

        // 6. ComponentInteraction validation rules run on revert target values (e.g. amount_cents min:100 rejects 50)
        $fake = Tabula::fakeChangeHistory();
        $fake->record(new ChangeHistoryEntry(
            id: '01J0000000000000000000BAD1',
            tableName: 'revertable_orders',
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [new FieldChange('amount_cents', 50, 2000)],
            actor: ChangeHistoryActor::system(),
            occurredAt: now()->toImmutable(),
        ));

        $this->actingAs($admin)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
            'entry_id' => '01J0000000000000000000BAD1',
            'mode' => 'field',
            'field' => 'amount_cents',
            'version' => $freshVersion,
            'reason' => 'Valid length reason string',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['value']]);

        // 7. Truncated snapshot fails closed with 422 snapshot_truncated
        $fake->record(new ChangeHistoryEntry(
            id: '01J0000000000000000000OLD1',
            tableName: 'revertable_orders',
            subjectType: $order->getMorphClass(),
            subjectId: (string) $order->getKey(),
            tenantScope: null,
            event: 'inline_edit',
            changes: [new FieldChange('status', 'new', 'pending')],
            actor: ChangeHistoryActor::system(),
            occurredAt: now()->subMinutes(10)->toImmutable(),
        ));

        // Add more newer entries than maxSnapshotWalkEntries(2)
        for ($i = 1; $i <= 3; $i++) {
            $fake->record(new ChangeHistoryEntry(
                id: "01J0000000000000000000NEW{$i}",
                tableName: 'revertable_orders',
                subjectType: $order->getMorphClass(),
                subjectId: (string) $order->getKey(),
                tenantScope: null,
                event: 'inline_edit',
                changes: [new FieldChange('status', 'pending', 'approved')],
                actor: ChangeHistoryActor::system(),
                occurredAt: now()->subMinutes(5 - $i)->toImmutable(),
            ));
        }

        $this->actingAs($admin)->postJson("/strict-orders/row/{$rowKey}/history/revert", [
            'entry_id' => '01J0000000000000000000OLD1',
            'mode' => 'snapshot',
            'version' => $freshVersion,
            'reason' => 'Valid length reason string',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'snapshot_truncated');
    }

    public function test_revert_routes_through_feat_03_approval_chain_and_applies_on_final_approval(): void
    {
        Event::fake([
            TableChangeHistoryRevertQueuedForApproval::class,
            TableChangeHistoryReverted::class,
        ]);

        config()->set('tabula.change_history.driver', 'database');
        config()->set('tabula.approvals.enabled', true);
        config()->set('tabula.approvals.store', 'database');

        Schema::create('approved_revert_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->string('status')->default('draft');
            $table->integer('amount_cents')->default(0);
            $table->string('created_by')->nullable();
            $table->timestamps();
        });

        Route::table('/approved-revert-orders', ApprovalRevertOrdersTable::class)->name('approved.revert.orders');

        $editor = new GenericUser(['id' => 1, 'name' => 'Ops Editor']);
        $manager = new GenericUser(['id' => 2, 'name' => 'Ops Manager', 'role' => 'manager']);
        $director = new GenericUser(['id' => 3, 'name' => 'Finance Director', 'role' => 'director']);

        $order = ApprovedRevertOrder::create([
            'order_number' => 'ORD-APP',
            'status' => 'draft',
            'amount_cents' => 10_000,
            'created_by' => '1',
        ]);

        $list = $this->actingAs($editor)->getJson('/approved-revert-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        // Inline edit raises amount 10_000 -> 50_000
        $editRes = $this->actingAs($editor)->postJson('/approved-revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => ['value' => 50_000],
        ])->assertOk();

        $hist = $this->actingAs($editor)->getJson("/approved-revert-orders/row/{$rowKey}/history")->assertOk();
        $entryId = (string) $hist->json('entries.0.id');
        $version = (string) $editRes->json('row._version');

        // Requesting revert of amount_cents queues via FEAT-03 approval (202 Accepted) WITHOUT mutating model yet
        $queued = $this->actingAs($editor)->postJson("/approved-revert-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'amount_cents',
            'version' => $version,
            'reason' => 'Roll back pricing spike to 10k',
            'ticket_id' => 'CHG-900',
        ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending_approval')
            ->assertJsonPath('approval_chain_key', 'revert_guard_chain');

        $approvalReqId = (string) $queued->json('approval_request_id');
        $this->assertNotSame('', $approvalReqId);
        $this->assertSame(50_000, $order->fresh()->amount_cents);
        Event::assertDispatched(TableChangeHistoryRevertQueuedForApproval::class, 1);

        // Verify meta['tabula_revert'] persisted cleanly via ApprovalEngine::submit() in DatabaseApprovalStore
        $dbReq = DB::table('tabula_approval_requests')->where('id', $approvalReqId)->first();
        $this->assertNotNull($dbReq);
        $decodedMeta = json_decode((string) $dbReq->meta, true);
        $this->assertArrayHasKey('tabula_revert', $decodedMeta);
        $this->assertSame($entryId, $decodedMeta['tabula_revert']['entry_id']);

        // Stage 1 approval (Manager) -> logs intermediate 'approval' entry without executing revert yet
        $this->actingAs($manager)->postJson('/approved-revert-orders/action', [
            'scope' => 'row',
            'action' => 'review_revert_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve', 'reason' => 'Manager signed off'],
        ])->assertOk();

        $this->assertSame(50_000, $order->fresh()->amount_cents);

        // Stage 2 final approval (Director) -> triggers ApprovalChainCompleted -> ApplyApprovedRevertListener executes atomic revert!
        $this->actingAs($director)->postJson('/approved-revert-orders/action', [
            'scope' => 'row',
            'action' => 'review_revert_approval',
            'row_key' => $rowKey,
            'input' => ['decision' => 'approve', 'reason' => 'Director final sign-off'],
        ])->assertOk();

        $this->assertSame(10_000, $order->fresh()->amount_cents);
        Event::assertDispatched(TableChangeHistoryReverted::class, 1);

        // Timeline must contain exact [revert_field (linked to approval + CHG-900), approval (stage 1), inline_edit] — NO duplicate action or completion approval row!
        $timeline = $this->actingAs($editor)->getJson("/approved-revert-orders/row/{$rowKey}/history")->assertOk();
        $entries = $timeline->json('entries');

        $this->assertSame(['revert_field', 'approval', 'inline_edit'], array_column($entries, 'event'));
        $this->assertSame($entryId, $entries[0]['reverted_from_entry_id']);
        $this->assertSame($approvalReqId, $entries[0]['approval']['request_id']);
        $this->assertSame('approved', $entries[0]['approval']['status']);
        $this->assertSame('CHG-900', $entries[0]['ticket_id']);
        $this->assertSame(50_000, $entries[0]['changes'][0]['old_value']);
        $this->assertSame(10_000, $entries[0]['changes'][0]['new_value']);
    }

    public function test_conditional_approval_bypass_executes_revert_directly_and_json_column_store_persists_meta(): void
    {
        config()->set('tabula.change_history.driver', 'database');
        config()->set('tabula.approvals.enabled', true);
        config()->set('tabula.approvals.store', 'json_column');

        Schema::create('approved_revert_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->string('status')->default('draft');
            $table->integer('amount_cents')->default(0);
            $table->json('approval_state')->nullable();
            $table->timestamps();
        });

        Route::table('/json-revert-orders', JsonApprovalRevertOrdersTable::class)->name('json.revert.orders');

        $editor = new GenericUser(['id' => 1, 'name' => 'Editor']);
        $order = JsonApprovedRevertOrder::create([
            'order_number' => 'ORD-JSON',
            'status' => 'draft',
            'amount_cents' => 1000,
        ]);

        $list = $this->actingAs($editor)->getJson('/json-revert-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        // Updating status bypasses approval condition (condition only checks array_key_exists('amount_cents', $targetValues)) -> direct 200 OK
        $editStatus = $this->actingAs($editor)->postJson('/json-revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'review'],
        ])->assertOk();

        $hist1 = $this->actingAs($editor)->getJson("/json-revert-orders/row/{$rowKey}/history")->assertOk();
        $this->actingAs($editor)->postJson("/json-revert-orders/row/{$rowKey}/history/revert", [
            'entry_id' => (string) $hist1->json('entries.0.id'),
            'mode' => 'field',
            'field' => 'status',
            'version' => (string) $editStatus->json('row._version'),
        ])->assertOk()->assertJsonPath('status', 'reverted');

        $this->assertSame('draft', $order->fresh()->status);

        // Updating amount_cents matches approval condition -> 202 + persisted inside JSON approval_state column
        $editAmount = $this->actingAs($editor)->postJson('/json-revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => ['value' => 9000],
        ])->assertOk();

        $hist2 = $this->actingAs($editor)->getJson("/json-revert-orders/row/{$rowKey}/history")->assertOk();
        $this->actingAs($editor)->postJson("/json-revert-orders/row/{$rowKey}/history/revert", [
            'entry_id' => (string) $hist2->json('entries.0.id'),
            'mode' => 'field',
            'field' => 'amount_cents',
            'version' => (string) $editAmount->json('row._version'),
            'reason' => 'Needs approval on JSON column',
        ])->assertStatus(202)->assertJsonPath('status', 'pending_approval');

        $approvalState = $order->fresh()->approval_state;
        $this->assertIsArray($approvalState);
        $this->assertArrayHasKey('tabula_revert', $approvalState['meta'] ?? []);
    }

    public function test_revert_enforces_component_interaction_authorization_and_related_model_policies(): void
    {
        config()->set('tabula.change_history.driver', 'database');

        Gate::policy(Order::class, RevertOrderPolicy::class);
        Gate::policy(Customer::class, RevertCustomerPolicy::class);

        Route::table('/cell-auth-orders', CellAuthAndRelationRevertOrdersTable::class)->name('cell.auth.orders');

        $customer1 = Customer::create(['name' => 'Acme Original', 'email' => 'a@acme.test', 'country' => 'US']);
        $customer2 = Customer::create(['name' => 'Blocked Corp', 'email' => 'b@blocked.test', 'country' => 'US']);
        $order = Order::create([
            'customer_id' => $customer1->id,
            'order_number' => 'ORD-CELL-1',
            'status' => 'pending',
            'notes' => 'Old restricted note',
        ]);

        $restrictedUser = new GenericUser([
            'id' => 10,
            'name' => 'Restricted Editor',
            'can_edit_notes' => false,
            'can_edit_customer' => false,
        ]);
        $privilegedUser = new GenericUser([
            'id' => 11,
            'name' => 'Privileged Editor',
            'can_edit_notes' => true,
            'can_edit_customer' => true,
        ]);

        // Privileged user performs edits on notes, customer_id (FK), and customer.name (relation)
        $list = $this->actingAs($privilegedUser)->getJson('/cell-auth-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        $this->actingAs($privilegedUser)->postJson('/cell-auth-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated restricted note'],
        ])->assertOk();

        $this->actingAs($privilegedUser)->postJson('/cell-auth-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'customer.name',
            'interaction' => 'update',
            'payload' => ['value' => 'Acme Renamed'],
        ])->assertOk();

        $this->actingAs($privilegedUser)->postJson('/cell-auth-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'customer_id',
            'interaction' => 'update',
            'payload' => ['value' => (string) $customer2->id],
        ])->assertOk();

        // Restricted user sees notes & relation/FK columns or gets revertible=false where interaction denies them
        $histRestricted = $this->actingAs($restrictedUser)->getJson("/cell-auth-orders/row/{$rowKey}/history")->assertOk();
        $entries = $histRestricted->json('entries');
        $fkEntryId = (string) $entries[0]['id'];
        $relNameEntryId = (string) $entries[1]['id'];
        $notesEntryId = (string) $entries[2]['id'];
        $freshVersion = (string) $histRestricted->json('version');

        $this->assertFalse($entries[2]['changes'][0]['revertible']);
        $this->assertFalse($entries[1]['changes'][0]['revertible']);

        $snapRestricted = $this->actingAs($restrictedUser)
            ->getJson("/cell-auth-orders/row/{$rowKey}/history/snapshot?entry_id={$notesEntryId}")
            ->assertOk();
        $snapFields = array_column($snapRestricted->json('fields'), null, 'field');
        $this->assertFalse($snapFields['notes']['revertible']);
        $this->assertFalse($snapFields['customer.name']['revertible']);
        $this->assertFalse($snapFields['order_number']['revertible']);
        $this->assertTrue($snapFields['status']['revertible']);

        // Restricted user attempting field revert on 'notes' gets 403 Forbidden (ComponentInteraction::authorize)
        $this->actingAs($restrictedUser)->postJson("/cell-auth-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $notesEntryId,
            'mode' => 'field',
            'field' => 'notes',
            'version' => $freshVersion,
        ])->assertForbidden();
        $this->assertSame('Updated restricted note', $order->fresh()->notes);

        // Restricted user attempting snapshot restore explicitly naming 'notes' also gets 403 Forbidden
        $this->actingAs($restrictedUser)->postJson("/cell-auth-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $notesEntryId,
            'mode' => 'snapshot',
            'fields' => ['notes'],
            'version' => $freshVersion,
        ])->assertForbidden();

        // Restricted user attempting to revert relation column 'customer.name' gets 403 Forbidden
        $this->actingAs($restrictedUser)->postJson("/cell-auth-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $relNameEntryId,
            'mode' => 'field',
            'field' => 'customer.name',
            'version' => $freshVersion,
        ])->assertForbidden();
        $this->assertSame('Acme Renamed', $customer1->fresh()->name);

        // Restricted user attempting to revert FK column 'customer_id' back to $customer1 (denied by CustomerPolicy::view in EditableRelationSaver) gets 403 Forbidden
        $this->actingAs($restrictedUser)->postJson("/cell-auth-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $fkEntryId,
            'mode' => 'field',
            'field' => 'customer_id',
            'version' => $freshVersion,
        ])->assertForbidden();
        $this->assertSame($customer2->id, $order->fresh()->customer_id);

        // Plain non-interactive column without explicit allowlist rejects with 422 field_not_revertible
        DB::table('tabula_change_history')->insert([
            'id' => '01J000000000000000000PLAIN',
            'table_name' => 'orders',
            'subject_type' => $order->getMorphClass(),
            'subject_id' => (string) $order->getKey(),
            'tenant_scope' => null,
            'event' => 'inline_edit',
            'changes' => json_encode([['field' => 'order_number', 'old_value' => 'ORD-0', 'new_value' => 'ORD-CELL-1', 'redacted' => false]], JSON_THROW_ON_ERROR),
            'changed_fields' => json_encode(['order_number'], JSON_THROW_ON_ERROR),
            'actor_id' => '11',
            'actor_label' => 'Privileged Editor',
            'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        $this->actingAs($privilegedUser)->postJson("/cell-auth-orders/row/{$rowKey}/history/revert", [
            'entry_id' => '01J000000000000000000PLAIN',
            'mode' => 'field',
            'field' => 'order_number',
            'version' => $freshVersion,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'field_not_revertible');

        // Privileged user can revert customer_id back to $customer1 (passing EditableRelationSaver policy checks with tabula.config bound)
        $this->actingAs($privilegedUser)->postJson("/cell-auth-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $fkEntryId,
            'mode' => 'field',
            'field' => 'customer_id',
            'version' => $freshVersion,
        ])
            ->assertOk()
            ->assertJsonPath('status', 'reverted');
        $this->assertSame($customer1->id, $order->fresh()->customer_id);
    }

    public function test_revert_maps_approval_submission_and_conflict_exceptions_to_422_and_409(): void
    {
        config()->set('tabula.change_history.driver', 'database');
        config()->set('tabula.approvals.enabled', true);
        config()->set('tabula.approvals.store', 'database');

        Schema::create('approved_revert_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->string('status')->default('draft');
            $table->integer('amount_cents')->default(0);
            $table->string('created_by')->nullable();
            $table->timestamps();
        });

        Route::table('/approved-revert-orders', ApprovalRevertOrdersTable::class)->name('approved.revert.orders');

        $editor = new GenericUser(['id' => 1, 'name' => 'Ops Editor']);
        $order = ApprovedRevertOrder::create([
            'order_number' => 'ORD-ERR',
            'status' => 'draft',
            'amount_cents' => 10_000,
            'created_by' => '1',
        ]);

        $list = $this->actingAs($editor)->getJson('/approved-revert-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        $editRes = $this->actingAs($editor)->postJson('/approved-revert-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'payload' => ['value' => 25_000],
        ])->assertOk();

        $hist = $this->actingAs($editor)->getJson("/approved-revert-orders/row/{$rowKey}/history")->assertOk();
        $entryId = (string) $hist->json('entries.0.id');
        $version = (string) $editRes->json('row._version');

        // First submission succeeds -> 202
        $this->actingAs($editor)->postJson("/approved-revert-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'amount_cents',
            'version' => $version,
            'reason' => 'First approval request',
        ])->assertStatus(202);

        // Duplicate submission while pending -> 422 already_submitted (NOT 500)
        $this->actingAs($editor)->postJson("/approved-revert-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'amount_cents',
            'version' => $version,
            'reason' => 'Duplicate approval request',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_submitted');

        // Concurrent approval conflict -> 409 approval_state_conflict with fresh row (NOT 500)
        Tabula::extendApprovalStore('conflict_test_store', static fn (): ApprovalStore => new ConflictThrowingApprovalStore);
        Route::table('/conflict-revert-orders', ConflictApprovalRevertOrdersTable::class)->name('conflict.revert.orders');

        $cList = $this->actingAs($editor)->getJson('/conflict-revert-orders')->assertOk();
        $cKey = (string) $cList->json('data.0._key');
        $this->actingAs($editor)->postJson("/conflict-revert-orders/row/{$cKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'amount_cents',
            'version' => $version,
            'reason' => 'Conflict test request',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'approval_state_conflict')
            ->assertJsonPath('row.cells.order_number', 'ORD-ERR');
    }

    public function test_revert_is_atomic_with_history_persistence_and_rechecks_version_under_lock(): void
    {
        $sourceEntry = new ChangeHistoryEntry(
            id: '01J0000000000000000ATOMIC1',
            tableName: 'atomic_orders',
            subjectType: Order::class,
            subjectId: '1',
            tenantScope: null,
            event: 'inline_edit',
            changes: [new FieldChange('status', 'draft', 'approved')],
            actor: ChangeHistoryActor::system(),
            occurredAt: CarbonImmutable::now('UTC'),
        );

        Tabula::extendChangeHistoryDriver('failing_write_driver', static fn (): ChangeHistoryDriver => new class($sourceEntry) implements ChangeHistoryDriver
        {
            public function __construct(private readonly ChangeHistoryEntry $entry) {}

            public function record(ChangeHistoryEntry $entry): void
            {
                throw new RuntimeException('Simulated audit log write failure');
            }

            public function listForRow(string $subjectType, string $subjectId, ?string $tenantScope, ChangeHistoryFilter $filter): ChangeHistoryPage
            {
                return new ChangeHistoryPage([$this->entry]);
            }

            public function findEntry(string $entryId, string $subjectType, string $subjectId, ?string $tenantScope): ?ChangeHistoryEntry
            {
                return $entryId === $this->entry->id ? $this->entry : null;
            }

            public function entriesAfter(string $entryId, string $subjectType, string $subjectId, ?string $tenantScope, int $limit): array
            {
                return ['entries' => [], 'truncated' => false];
            }

            public function supportsRecording(): bool
            {
                return true;
            }

            public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
            {
                return 0;
            }
        });

        $order = Order::create([
            'order_number' => 'ORD-ATOMIC',
            'status' => 'approved',
            'amount_cents' => 1000,
        ]);

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin']);
        Route::table('/atomic-fail-orders', AtomicFailureRevertOrdersTable::class)->name('atomic.fail.orders');

        $list = $this->actingAs($admin)->getJson('/atomic-fail-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');
        $version = (string) $list->json('data.0._version');

        // Driver write failure inside transaction must roll back the model mutation completely
        $this->actingAs($admin)->postJson("/atomic-fail-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $sourceEntry->id,
            'mode' => 'field',
            'field' => 'status',
            'version' => $version,
        ])->assertStatus(500);

        $this->assertSame('approved', $order->fresh()->status);

        // Concurrent _version change after pre-check is caught under lockForUpdate() inside transaction -> 409 Conflict
        config()->set('tabula.change_history.driver', 'database');
        Route::table('/toctou-orders', ToctouRaceRevertOrdersTable::class)->name('toctou.orders');

        $tList = $this->actingAs($admin)->getJson('/toctou-orders')->assertOk();
        $tKey = (string) $tList->json('data.0._key');

        $this->actingAs($admin)->postJson('/toctou-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $tKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'processing'],
        ])->assertOk();

        $tHist = $this->actingAs($admin)->getJson("/toctou-orders/row/{$tKey}/history")->assertOk();
        $tEntryId = (string) $tHist->json('entries.0.id');
        $tVersion = (string) $tHist->json('version');

        $this->actingAs($admin)->postJson("/toctou-orders/row/{$tKey}/history/revert", [
            'entry_id' => $tEntryId,
            'mode' => 'field',
            'field' => 'status',
            'version' => $tVersion,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row.cells.status', 'concurrent_win');

        $this->assertSame('concurrent_win', $order->fresh()->status);
        $this->assertSame(0, DB::table('tabula_change_history')->where('event', 'revert_field')->count());
    }

    public function test_observer_and_revert_preserve_array_boolean_and_backed_enum_casts(): void
    {
        config()->set('tabula.change_history.driver', 'database');

        Schema::create('casted_observed_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->json('tags')->nullable();
            $table->boolean('is_priority')->default(false);
            $table->string('phase')->default('draft');
            $table->timestamps();
        });

        Route::table('/casted-observed-orders', CastedObservedOrdersTable::class)->name('casted.observed.orders');

        $admin = new GenericUser(['id' => 1, 'name' => 'Admin']);
        $order = CastedObservedOrder::create([
            'order_number' => 'ORD-CAST-1',
            'tags' => ['alpha'],
            'is_priority' => false,
            'phase' => CastedOrderPhase::Draft,
        ]);

        // Out-of-band update modifying array, boolean, and BackedEnum casted attributes
        $order->forceFill([
            'tags' => ['alpha', 'beta'],
            'is_priority' => true,
            'phase' => CastedOrderPhase::Active,
        ])->save();

        // Save a non-cast change to verify unchanged casted attributes do NOT produce spurious diffs
        $order->forceFill(['order_number' => 'ORD-CAST-2'])->save();

        $list = $this->actingAs($admin)->getJson('/casted-observed-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        $history = $this->actingAs($admin)->getJson("/casted-observed-orders/row/{$rowKey}/history")->assertOk();
        $entries = $history->json('entries');
        $this->assertCount(3, $entries);
        $this->assertSame(['order_number'], array_column($entries[0]['changes'], 'field'));

        $castUpdateEntry = $entries[1];
        $updateChanges = array_column($castUpdateEntry['changes'], null, 'field');
        $this->assertSame(['alpha'], $updateChanges['tags']['old_value']);
        $this->assertSame(['alpha', 'beta'], $updateChanges['tags']['new_value']);
        $this->assertFalse($updateChanges['is_priority']['old_value']);
        $this->assertTrue($updateChanges['is_priority']['new_value']);
        $this->assertSame('draft', $updateChanges['phase']['old_value']);
        $this->assertSame('active', $updateChanges['phase']['new_value']);

        $version = (string) $history->json('version');
        $entryId = (string) $castUpdateEntry['id'];

        $revTags = $this->actingAs($admin)->postJson("/casted-observed-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'tags',
            'target' => 'before',
            'version' => $version,
        ])->assertOk()->assertJsonPath('status', 'reverted');

        $this->assertSame(['alpha'], $order->fresh()->tags);

        $revPriority = $this->actingAs($admin)->postJson("/casted-observed-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'is_priority',
            'target' => 'before',
            'version' => (string) $revTags->json('row._version'),
        ])->assertOk()->assertJsonPath('status', 'reverted');

        $this->assertFalse($order->fresh()->is_priority);

        $this->actingAs($admin)->postJson("/casted-observed-orders/row/{$rowKey}/history/revert", [
            'entry_id' => $entryId,
            'mode' => 'field',
            'field' => 'phase',
            'target' => 'before',
            'version' => (string) $revPriority->json('row._version'),
        ])->assertOk()->assertJsonPath('status', 'reverted');

        $this->assertSame(CastedOrderPhase::Draft, $order->fresh()->phase);
    }
}

class RevertableOrdersTable extends AbstractTable
{
    protected int $maxWalk = 50;

    public function name(): string
    {
        return 'revertable_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true)
            ->changeHistory(function (ChangeHistoryConfig $ch): void {
                $ch->allowFieldRevert(['status', 'amount_cents', 'internal_secret', 'computed_total', 'id', 'updated_at'])
                    ->allowVersionRestore(true)
                    ->requireRevertReason(true, minLength: 8)
                    ->maxSnapshotWalkEntries($this->maxWalk)
                    ->revertAuthorize(static fn (Request $req): bool => (bool) ($req->user()->can_revert ?? false));
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id', 'ID'),
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (Order $order, mixed $val): mixed => $order->forceFill(['status' => (string) $val])->save()),
                ),
            MoneyColumn::make('amount_cents', 'Amount')
                ->inCents()
                ->currency('USD')
                ->component(
                    EditableMoneyCell::make()
                        ->inCents()
                        ->currency('USD')
                        ->rules(['required', 'integer', 'min:100'])
                        ->saveUsing(static fn (Order $order, mixed $val): mixed => $order->forceFill(['amount_cents' => (int) $val])->save()),
                ),
            TextColumn::make('notes', 'Notes')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (Order $order, mixed $val): mixed => $order->forceFill(['notes' => $val])->save()),
                ),
            TextColumn::make('internal_secret', 'Secret')
                ->component(MaskedTextCell::make()->revealable(true)),
            ComputedColumn::make('computed_total', 'Computed', static fn (Order $o): int => $o->amount_cents * 2),
            TextColumn::make('updated_at', 'Updated At'),
        ];
    }
}

final class BoundedRevertableOrdersTable extends RevertableOrdersTable
{
    protected int $maxWalk = 2;
}

final class CustomRevertWriterTable extends AbstractTable
{
    public function name(): string
    {
        return 'revertable_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['status'])
                ->revertUsing(static function (Order $order, $column, mixed $value): void {
                    $order->forceFill([
                        $column->getAttribute() => $value,
                        'notes' => 'custom_reverted_'.$column->getKey(),
                    ])->save();
                });
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (Order $order, mixed $val): mixed => $order->forceFill(['status' => (string) $val])->save()),
                ),
        ];
    }
}

final class ApprovedRevertOrder extends Model
{
    protected $table = 'approved_revert_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}

final class JsonApprovedRevertOrder extends Model
{
    protected $table = 'approved_revert_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'approval_state' => 'array',
        ];
    }
}

final class ApprovalRevertOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return ApprovedRevertOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['amount_cents', 'status'])
                ->allowVersionRestore(true)
                ->routeRevertsThroughApproval($this->chain());
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->inCents()
                ->currency('USD')
                ->component(
                    EditableMoneyCell::make()
                        ->inCents()
                        ->currency('USD')
                        ->saveUsing(static fn (ApprovedRevertOrder $o, mixed $v): mixed => $o->forceFill(['amount_cents' => (int) $v])->save()),
                ),
        ];
    }

    public function rowActions(): array
    {
        return [
            $this->chain()->toAction('review_revert_approval'),
        ];
    }

    private function chain(): ApprovalChain
    {
        return ApprovalChain::make('revert_guard_chain')
            ->store('database')
            ->pendingStatus('pending_approval')
            ->approvedStatus('draft')
            ->stages([
                ApprovalStage::make('manager', 'Ops Manager')
                    ->authorizeRole('manager'),
                ApprovalStage::make('director', 'Finance Director')
                    ->authorizeRole('director'),
            ]);
    }
}

final class JsonApprovalRevertOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return JsonApprovedRevertOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['amount_cents', 'status'])
                ->routeRevertsThroughApproval(
                    ApprovalChain::make('json_revert_chain')
                        ->store('json_column')
                        ->stages([
                            ApprovalStage::make('reviewer', 'Reviewer')
                                ->authorize(static fn (): bool => true),
                        ]),
                    when: static fn (JsonApprovedRevertOrder $o, array $targetValues): bool => array_key_exists('amount_cents', $targetValues),
                );
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (JsonApprovedRevertOrder $o, mixed $v): mixed => $o->forceFill(['status' => (string) $v])->save()),
                ),
            MoneyColumn::make('amount_cents', 'Amount')
                ->inCents()
                ->currency('USD')
                ->component(
                    EditableMoneyCell::make()
                        ->inCents()
                        ->currency('USD')
                        ->saveUsing(static fn (JsonApprovedRevertOrder $o, mixed $v): mixed => $o->forceFill(['amount_cents' => (int) $v])->save()),
                ),
        ];
    }
}

final class RevertOrderPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function view(mixed $user, Order $order): bool
    {
        return true;
    }

    public function update(mixed $user, Order $order): bool
    {
        return true;
    }
}

final class RevertCustomerPolicy
{
    public function view(mixed $user, Customer $customer): bool
    {
        return (bool) ($user->can_edit_customer ?? false);
    }

    public function update(mixed $user, Customer $customer): bool
    {
        return (bool) ($user->can_edit_customer ?? false);
    }
}

final class CellAuthAndRelationRevertOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with('customer');
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy()
            ->changeHistory(function (ChangeHistoryConfig $ch): void {
                $ch->allowFieldRevert(true)->allowVersionRestore(true);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->saveUsing(static fn (Order $o, mixed $v): mixed => $o->forceFill(['status' => (string) $v])->save()),
                ),
            TextColumn::make('notes', 'Notes')
                ->component(
                    EditableTextCell::make()
                        ->authorize(static fn (Order $o, Request $req): bool => (bool) ($req->user()->can_edit_notes ?? false))
                        ->saveUsing(static fn (Order $o, mixed $v): mixed => $o->forceFill(['notes' => (string) $v])->save()),
                ),
            TextColumn::make('customer.name', 'Customer Name')
                ->component(
                    EditableTextCell::make()->allowRelationSave(),
                ),
            TextColumn::make('customer_id', 'Customer')
                ->component(
                    SelectCell::make()
                        ->options(static fn (): array => Customer::query()->pluck('name', 'id')->all())
                        ->saveForeignKey('customer'),
                ),
        ];
    }
}

final class ConflictThrowingApprovalStore implements ApprovalStore
{
    public function findForModel(ApprovalChain $chain, Model $model, ?string $tenantScope, bool $lockForUpdate = false): ?ApprovalRequestData
    {
        return null;
    }

    public function findManyForModels(ApprovalChain $chain, iterable $models, ?string $tenantScope): array
    {
        return [];
    }

    public function createRequest(ApprovalChain $chain, Model $model, ApprovalRequestData $requestData, ?string $tenantScope): ApprovalRequestData
    {
        throw ApprovalConflictException::stateConflict($model->fresh());
    }

    public function recordStepAndUpdateRequest(ApprovalChain $chain, Model $model, ApprovalRequestData $updatedRequest, ApprovalStepData $step, ?string $tenantScope): ApprovalRequestData
    {
        return $updatedRequest;
    }

    public function listSteps(ApprovalChain $chain, Model $model, ?string $tenantScope): array
    {
        return [];
    }

    public function applyPendingFilter(Builder $query, ApprovalChain $chain, array $stageKeys, ?string $tenantScope, ?string $excludeMakerActorId = null, ?string $excludeMakerColumn = null, bool $onlyOverdue = false, ?string $excludeVotedActorId = null): bool
    {
        return false;
    }

    public function pruneCompletedBefore(CarbonImmutable $cutoff): int
    {
        return 0;
    }
}

final class ConflictApprovalRevertOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return ApprovedRevertOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['amount_cents'])
                ->routeRevertsThroughApproval(
                    ApprovalChain::make('conflict_chain')
                        ->store('conflict_test_store')
                        ->stages([
                            ApprovalStage::make('mgr', 'Manager')->authorize(static fn (): bool => true),
                        ]),
                );
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->inCents()
                ->currency('USD')
                ->component(
                    EditableMoneyCell::make()->inCents()->currency('USD'),
                ),
        ];
    }
}

final class AtomicFailureRevertOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'atomic_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->driver('failing_write_driver')->allowFieldRevert(['status']);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(EditableTextCell::make()),
        ];
    }
}

final class ToctouRaceRevertOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['status']);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status')
                ->component(
                    EditableTextCell::make()
                        ->rules(static function (Order $order): array {
                            // Simulate a concurrent commit after the controller pre-check when reverting back to 'pending'
                            if ($order->status === 'processing') {
                                DB::table('orders')
                                    ->where('id', $order->id)
                                    ->update([
                                        'status' => 'concurrent_win',
                                        'updated_at' => CarbonImmutable::now('UTC')->addMinutes(5)->format('Y-m-d H:i:s'),
                                    ]);
                            }

                            return ['required', 'string'];
                        }),
                ),
        ];
    }
}

enum CastedOrderPhase: string
{
    case Draft = 'draft';
    case Active = 'active';
}

final class CastedObservedOrder extends Model
{
    use TracksTabulaChangeHistory;

    protected $table = 'casted_observed_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'is_priority' => 'boolean',
            'phase' => CastedOrderPhase::class,
        ];
    }
}

final class CastedObservedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return CastedObservedOrder::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->changeHistory(function (ChangeHistoryConfig $ch): void {
            $ch->allowFieldRevert(['tags', 'is_priority', 'phase'])
                ->allowVersionRestore(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('tags', 'Tags'),
            BooleanColumn::make('is_priority', 'Priority'),
            TextColumn::make('phase', 'Phase'),
        ];
    }
}
