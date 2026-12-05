<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DownloadAction;
use Tabula\Actions\DuplicateAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\EmptyState;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\ToggleAction;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableActionExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\TableQueryContext;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ActionsQueuedBulkAndUndoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_header_row_modal_download_and_preset_actions_with_precognition_and_undo(): void
    {
        Event::fake([TableActionExecuted::class]);

        $order = Order::create([
            'order_number' => 'ORD-ACT-1',
            'status' => 'pending',
            'amount_cents' => 2500,
            'currency' => 'USD',
            'is_priority' => false,
            'notes' => 'Original',
        ]);

        Route::table('/orders', FullActionsOrdersTable::class)->name('orders');

        $payload = $this->getJson('/orders')->assertOk()->json();
        $rowKey = $payload['data'][0]['_key'];

        // Header CreateAction + Precognition.
        $this->postJson('/orders/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => ['order_number' => ''],
        ], ['Precognition' => 'true'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['input.order_number']);

        $this->postJson('/orders/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => ['order_number' => 'ORD-NEW', 'amount_cents' => 900],
        ], ['Precognition' => 'true'])
            ->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');
        $this->assertSame(1, Order::count());

        $this->actingAs(new GenericUser(['id' => 55]));

        $this->postJson('/orders/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => ['order_number' => 'ORD-NEW', 'amount_cents' => 900],
        ], ['Idempotency-Key' => 'create-1'])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame(2, Order::count());

        // Idempotency replay does NOT duplicate creation.
        $this->postJson('/orders/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => ['order_number' => 'ORD-NEW', 'amount_cents' => 900],
        ], ['Idempotency-Key' => 'create-1'])
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(2, Order::count());

        $this->app['auth']->forgetGuards();

        // EditAction modalProps hydrates current values & updates row.
        $this->getJson("/orders/action/edit/modal?row_key={$rowKey}")
            ->assertOk()
            ->assertJsonPath('values.notes', 'Original');

        $this->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'edit',
            'row_key' => $rowKey,
            'input' => ['notes' => 'Edited notes'],
        ])->assertOk()
            ->assertJsonPath('refresh', 'row')
            ->assertJsonPath('row.cells.notes', 'Edited notes');
        $this->assertSame('Edited notes', $order->fresh()->notes);

        // TableModalAction hydrates child table payload via GET action.modal.
        $this->getJson("/orders/action/related_modal/modal?row_key={$rowKey}")
            ->assertOk()
            ->assertJsonPath('contract_version', 1)
            ->assertJsonPath('schema.name', 'child_modal_orders');

        // ToggleAction flips boolean and refreshes row.
        $this->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'priority',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk()
            ->assertJsonPath('row.cells.is_priority', true);

        // DuplicateAction replicates record.
        $this->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'duplicate',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();
        $this->assertSame(3, Order::count());

        // DownloadAction streams attachment directly.
        $dl = $this->post('/orders/action', [
            'scope' => 'row',
            'action' => 'receipt',
            'row_key' => $rowKey,
            'input' => [],
        ]);
        $dl->assertOk();
        $this->assertStringContainsString('attachment', (string) $dl->headers->get('content-disposition'));

        // Archive row action returns undoable token; single-use undo restores status and rejects replay / wrong actor.
        $owner = new GenericUser(['id' => 55]);
        $archive = $this->actingAs($owner)->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'archive',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();

        $undoToken = (string) $archive->json('undo.token');
        $this->assertNotEmpty($undoToken);
        $this->assertSame('cancelled', $order->fresh()->status);

        // Different actor cannot consume token (403) and token remains intact for owner.
        $this->actingAs(new GenericUser(['id' => 999]))
            ->postJson('/orders/action', [
                'scope' => 'undo',
                'token' => $undoToken,
            ])->assertStatus(403);

        // Owner consumes undo token.
        $this->actingAs($owner)->postJson('/orders/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertOk()
            ->assertJsonPath('message', 'Order restored.');
        $this->assertSame('pending', $order->fresh()->status);

        // Single-use replay fails with 404.
        $this->actingAs($owner)->postJson('/orders/action', [
            'scope' => 'undo',
            'token' => $undoToken,
        ])->assertStatus(404);

        // Soft delete + RestoreAction + ForceDeleteAction.
        $del = $this->actingAs($owner)->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'delete',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();
        $this->assertSoftDeleted('orders', ['id' => $order->id]);
        $delUndo = (string) $del->json('undo.token');
        $this->actingAs($owner)->postJson('/orders/action', ['scope' => 'undo', 'token' => $delUndo])->assertOk();
        $this->assertNotSoftDeleted('orders', ['id' => $order->id]);

        $order->delete();
        $this->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'restore',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();
        $this->assertNotSoftDeleted('orders', ['id' => $order->id]);

        $this->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'force_delete',
            'row_key' => $rowKey,
            'input' => [],
        ])->assertOk();
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
    }

    public function test_bulk_edit_selection_constraints_and_toctou_expected_count_guard(): void
    {
        Event::fake([TableActionExecuted::class]);

        $o1 = Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'currency' => 'USD', 'is_priority' => false, 'notes' => 'Keep']);
        $o2 = Order::create(['order_number' => 'ORD-2', 'status' => 'pending', 'currency' => 'USD', 'is_priority' => false, 'notes' => 'Keep2']);
        $oEur = Order::create(['order_number' => 'ORD-3', 'status' => 'pending', 'currency' => 'EUR']);
        $oCancel = Order::create(['order_number' => 'ORD-4', 'status' => 'cancelled', 'currency' => 'USD']);

        Route::table('/orders', FullActionsOrdersTable::class)->name('orders');

        $rows = $this->getJson('/orders')->json('data');
        $k1 = $rows[0]['_key'];
        $k2 = $rows[1]['_key'];
        $kEur = $rows[2]['_key'];
        $kCancel = $rows[3]['_key'];

        // Unselectable row (cancelled) rejected with 422.
        $this->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => false,
            'keys' => [$k1, $kCancel],
            'excluded_keys' => [],
            'input' => ['fields' => ['status' => 'completed']],
        ])->assertStatus(422);

        // Mixed cohort (USD + EUR) rejected with 422.
        $this->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => false,
            'keys' => [$k1, $kEur],
            'excluded_keys' => [],
            'input' => ['fields' => ['status' => 'completed']],
        ])->assertStatus(422);

        // Unknown field in input.fields rejected with 422.
        $this->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => false,
            'keys' => [$k1, $k2],
            'excluded_keys' => [],
            'input' => ['fields' => ['order_number' => 'HACKED']],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['input.fields.order_number']);

        // BulkEditAction applies ONLY checked fields (notes remains untouched!).
        $this->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => false,
            'keys' => [$k1, $k2],
            'excluded_keys' => [],
            'input' => ['fields' => ['status' => 'completed']],
        ])->assertOk()
            ->assertJsonPath('clear_selection', true);

        $this->assertSame('completed', $o1->fresh()->status);
        $this->assertSame('Keep', $o1->fresh()->notes);
        $this->assertFalse($o1->fresh()->is_priority);

        Event::assertDispatched(TableActionExecuted::class, static function (TableActionExecuted $event): bool {
            return $event->actionKey === 'bulk_edit' && $event->changedFields === ['status'];
        });

        // TOCTOU expected_count mismatch on select_all_matching -> 409 selection_drift.
        Order::create(['order_number' => 'ORD-5', 'status' => 'pending', 'currency' => 'USD']);

        $this->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 99,
            'cohort' => ['status' => 'pending', 'currency' => 'USD'],
            'query' => ['search' => '', 'filters' => []],
            'input' => ['fields' => ['is_priority' => true]],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('expected_count', 99)
            ->assertJsonPath('actual_count', 1);

        // Exceeding maxRecords -> 422.
        $this->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'capped_bulk',
            'select_all_matching' => false,
            'keys' => [$k1, $k2],
            'excluded_keys' => [],
            'input' => [],
        ])->assertStatus(422);
    }

    public function test_queued_bulk_action_dispatches_job_runs_chunked_after_paginate_and_verifies_status_ownership(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Order::create([
                'order_number' => "Q-{$i}",
                'status' => 'pending',
                'currency' => 'USD',
            ]);
        }

        Route::table('/orders', QueuedBulkOrdersTable::class)->name('orders');

        $owner = new GenericUser(['id' => 101]);
        $stranger = new GenericUser(['id' => 202]);

        // Capture real Bus dispatcher before faking.
        $realBus = Bus::getFacadeRoot();

        // First test 202 response without immediately executing via Bus::fake().
        Bus::fake([RunBulkActionJob::class]);

        $queuedResponse = $this->actingAs($owner)->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'queued_complete',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 5,
            'cohort' => ['status' => 'pending', 'currency' => 'USD'],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ]);

        $queuedResponse->assertStatus(202)
            ->assertJsonPath('mode', 'queued')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('total_rows', 5)
            ->assertJsonPath('poll_interval_ms', 1500);

        $batchId = (string) $queuedResponse->json('batch_id');
        $statusUrl = (string) $queuedResponse->json('status_url');
        $this->assertSame("/orders/action/{$batchId}", $statusUrl);

        Bus::assertDispatched(RunBulkActionJob::class, function (RunBulkActionJob $job) use ($batchId): bool {
            return $job->batchId === $batchId && $job->totalRows === 5 && $job->chunkSize === 2;
        });

        // Status polling: owner sees pending, stranger gets 403, missing gets 404.
        $this->actingAs($owner)->getJson($statusUrl)
            ->assertOk()
            ->assertJsonPath('batch_id', $batchId)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('total_rows', 5);

        $this->actingAs($stranger)->getJson($statusUrl)->assertStatus(403);
        $this->actingAs($owner)->getJson('/orders/action/nonexistent-batch')->assertStatus(404);

        // Restore real Bus dispatcher to execute sync queue job and verify chunkById + afterPaginate per chunk + completion status!
        Bus::swap($realBus);
        $this->app->instance(Dispatcher::class, $realBus);

        $liveResponse = $this->actingAs($owner)->postJson('/orders/action', [
            'scope' => 'bulk',
            'action' => 'queued_complete',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 5,
            'cohort' => ['status' => 'pending', 'currency' => 'USD'],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertStatus(202);

        $liveStatusUrl = (string) $liveResponse->json('status_url');
        $this->actingAs($owner)->getJson($liveStatusUrl)
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('processed_rows', 5)
            ->assertJsonPath('total_rows', 5);

        $this->assertSame(5, Order::where('status', 'completed')->count());
        $this->assertSame(3, QueuedBulkOrdersTable::$afterPaginateChunks);
    }

    public function test_precognition_validate_only_and_reactive_field_stripping_on_action(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-REACTIVE',
            'status' => 'pending',
            'notes' => 'Initial',
        ]);

        Route::table('/orders', FullActionsOrdersTable::class)->name('orders');
        $rowKey = $this->getJson('/orders')->json('data.0._key');

        // Precognition-Validate-Only validates only listed field (passing even though order_number is empty).
        $this->postJson('/orders/action', [
            'scope' => 'table',
            'action' => 'create',
            'input' => ['order_number' => '', 'amount_cents' => 250],
        ], [
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'amount_cents',
        ])->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');

        // Reactive ActionField visibleWhen('kind', 'refund') strips hidden 'reason' when kind='note'.
        $this->postJson('/orders/action', [
            'scope' => 'row',
            'action' => 'reactive_update',
            'row_key' => $rowKey,
            'input' => [
                'kind' => 'note',
                'reason' => 'should_be_stripped',
            ],
        ])->assertOk()
            ->assertJsonPath('message', 'keys:kind');

        $this->assertSame('Initial', $order->fresh()->notes);
    }

    public function test_modal_props_enforces_header_vs_row_key_and_rejects_bulk_or_non_string_row_keys(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-MOD-1',
            'status' => 'pending',
            'notes' => 'Modal note',
        ]);

        Route::table('/modal-orders', FullActionsOrdersTable::class)->name('modal.orders');

        $rowKey = (string) $this->getJson('/modal-orders')->assertOk()->json('data.0._key');

        // Non-string row_key[] returns 422.
        $this->getJson('/modal-orders/action/edit/modal?row_key[]=bad')
            ->assertStatus(422);

        // Row modal without or with empty row_key returns 404.
        $this->getJson('/modal-orders/action/edit/modal')
            ->assertStatus(404);
        $this->getJson('/modal-orders/action/edit/modal?row_key=')
            ->assertStatus(404);

        // Bulk modal is always rejected (with or without row_key) -> 404.
        $this->getJson('/modal-orders/action/bulk_edit/modal')
            ->assertStatus(404);
        $this->getJson("/modal-orders/action/bulk_edit/modal?row_key={$rowKey}")
            ->assertStatus(404);

        // Empty-state modal is never matched via /action/{action}/modal -> 404.
        $this->getJson('/modal-orders/action/empty_modal/modal')
            ->assertStatus(404);
        $this->getJson("/modal-orders/action/empty_modal/modal?row_key={$rowKey}")
            ->assertStatus(404);

        // Header modal works ONLY when row_key is omitted/empty; fails with 404 when row_key is sent.
        $this->getJson('/modal-orders/action/header_modal/modal')
            ->assertOk()
            ->assertJsonPath('title', 'Header modal');
        $this->getJson('/modal-orders/action/header_modal/modal?row_key=')
            ->assertOk()
            ->assertJsonPath('title', 'Header modal');
        $this->getJson("/modal-orders/action/header_modal/modal?row_key={$rowKey}")
            ->assertStatus(404);

        // Row modal works with valid non-empty row_key.
        $this->getJson("/modal-orders/action/edit/modal?row_key={$rowKey}")
            ->assertOk()
            ->assertJsonPath('values.notes', 'Modal note');
        $this->assertSame('ORD-MOD-1', $order->order_number);
    }

    public function test_select_all_matching_bulk_download_enforces_use_policy_and_row_scoped_authorize(): void
    {
        PolicyBulkDownloadOrdersTable::$downloadExecutions = 0;
        PolicyBulkDownloadOrdersTable::$downloadedOrderNumbers = [];
        RowAuthBulkDownloadOrdersTable::$downloadExecutions = 0;
        RowAuthBulkDownloadOrdersTable::$downloadedOrderNumbers = [];

        $open = Order::create(['order_number' => 'ORD-DL-OPEN', 'status' => 'pending', 'currency' => 'USD']);
        $locked = Order::create(['order_number' => 'ORD-DL-LOCKED', 'status' => 'locked', 'currency' => 'USD']);

        // 1. usePolicy() denies select_all_matching bulk DownloadAction when matched rows include an unauthorized row.
        Route::table('/dl-policy-orders', PolicyBulkDownloadOrdersTable::class)->name('dl.policy.orders');
        $policyRows = $this->getJson('/dl-policy-orders')->assertOk()->json('data');
        $lockedKey = (string) collect($policyRows)->firstWhere('cells.order_number', 'ORD-DL-LOCKED')['_key'];

        $this->postJson('/dl-policy-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_bundle',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertStatus(403);
        $this->assertSame(0, PolicyBulkDownloadOrdersTable::$downloadExecutions);

        // Excluding the unauthorized row allows download for only the authorized row.
        $allowedPolicyDl = $this->postJson('/dl-policy-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_bundle',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [$lockedKey],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertOk();
        $this->assertSame(1, PolicyBulkDownloadOrdersTable::$downloadExecutions);
        $this->assertSame(['ORD-DL-OPEN'], PolicyBulkDownloadOrdersTable::$downloadedOrderNumbers);
        $this->assertSame('ORD-DL-OPEN', $allowedPolicyDl->streamedContent());

        // 2. Row-scoped $action->authorize(fn (Request $req, Order $o) => ...) denies when unauthorized row matches.
        Route::table('/dl-row-auth-orders', RowAuthBulkDownloadOrdersTable::class)->name('dl.rowauth.orders');
        $rowAuthRows = $this->getJson('/dl-row-auth-orders')->assertOk()->json('data');
        $restrictedKey = (string) collect($rowAuthRows)->firstWhere('cells.order_number', 'ORD-DL-LOCKED')['_key'];

        $this->postJson('/dl-row-auth-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_selected',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertStatus(403);
        $this->assertSame(0, RowAuthBulkDownloadOrdersTable::$downloadExecutions);

        $allowedRowAuthDl = $this->postJson('/dl-row-auth-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_selected',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [$restrictedKey],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertOk();
        $this->assertSame(1, RowAuthBulkDownloadOrdersTable::$downloadExecutions);
        $this->assertSame(['ORD-DL-OPEN'], RowAuthBulkDownloadOrdersTable::$downloadedOrderNumbers);
        $this->assertSame('ORD-DL-OPEN', $allowedRowAuthDl->streamedContent());
        $this->assertSame('pending', $open->status);
        $this->assertSame('locked', $locked->status);
    }

    public function test_select_all_matching_bulk_download_enforces_authorize_many_after_paginate_and_includes_trashed(): void
    {
        // 1. $eligibleIds === null path: invokes afterPaginate(), authorizeMany(), and aborts before execute() on denial.
        HookedBulkDownloadOrdersTable::$afterPaginateCalls = 0;
        HookedBulkDownloadOrdersTable::$authorizeManyCalls = 0;
        HookedBulkDownloadOrdersTable::$denyAuthorizeMany = true;
        HookedBulkDownloadOrdersTable::$downloadExecutions = 0;

        Order::create(['order_number' => 'ORD-HOOK-1', 'status' => 'pending']);
        Order::create(['order_number' => 'ORD-HOOK-2', 'status' => 'pending']);

        Route::table('/dl-hooked-orders', HookedBulkDownloadOrdersTable::class)->name('dl.hooked.orders');

        $this->postJson('/dl-hooked-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_hooked',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertStatus(403);
        $this->assertSame(1, HookedBulkDownloadOrdersTable::$afterPaginateCalls);
        $this->assertSame(1, HookedBulkDownloadOrdersTable::$authorizeManyCalls);
        $this->assertSame(0, HookedBulkDownloadOrdersTable::$downloadExecutions);

        HookedBulkDownloadOrdersTable::$denyAuthorizeMany = false;
        $hookedOk = $this->postJson('/dl-hooked-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_hooked',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertOk();
        $this->assertSame(2, HookedBulkDownloadOrdersTable::$afterPaginateCalls);
        $this->assertSame(2, HookedBulkDownloadOrdersTable::$authorizeManyCalls);
        $this->assertSame(1, HookedBulkDownloadOrdersTable::$downloadExecutions);
        $this->assertSame('ORD-HOOK-1,ORD-HOOK-2', $hookedOk->streamedContent());

        // 2. $eligibleIds !== null path (selectableWhen + includesTrashed): enforces afterPaginate(), authorizeMany(), per-model authorize(), and withTrashed().
        FilteredTrashedBulkDownloadOrdersTable::$afterPaginateCalls = 0;
        FilteredTrashedBulkDownloadOrdersTable::$authorizeManyCalls = 0;
        FilteredTrashedBulkDownloadOrdersTable::$denyAuthorizeMany = true;
        FilteredTrashedBulkDownloadOrdersTable::$markBlockedInAfterPaginate = false;
        FilteredTrashedBulkDownloadOrdersTable::$downloadExecutions = 0;
        FilteredTrashedBulkDownloadOrdersTable::$downloadedOrderNumbers = [];

        $trashed = Order::create(['order_number' => 'ORD-HOOK-TRASHED', 'status' => 'pending']);
        $trashed->delete();
        Order::create(['order_number' => 'ORD-HOOK-CANCELLED', 'status' => 'cancelled']);

        Route::table('/dl-filtered-trashed-orders', FilteredTrashedBulkDownloadOrdersTable::class)->name('dl.filtered.trashed');

        // authorizeMany() throws 403 on $eligibleIds !== null path.
        $this->postJson('/dl-filtered-trashed-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_trashed',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 3,
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertStatus(403);
        $this->assertSame(1, FilteredTrashedBulkDownloadOrdersTable::$afterPaginateCalls);
        $this->assertSame(1, FilteredTrashedBulkDownloadOrdersTable::$authorizeManyCalls);
        $this->assertSame(0, FilteredTrashedBulkDownloadOrdersTable::$downloadExecutions);

        // Per-model PolicyResolver::authorizeAction() enforces row-level authorization after afterPaginate() on $eligibleIds !== null path.
        FilteredTrashedBulkDownloadOrdersTable::$denyAuthorizeMany = false;
        FilteredTrashedBulkDownloadOrdersTable::$markBlockedInAfterPaginate = true;
        $this->postJson('/dl-filtered-trashed-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_trashed',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 3,
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertStatus(403);
        $this->assertSame(0, FilteredTrashedBulkDownloadOrdersTable::$downloadExecutions);

        // When allowed, buildBulkTargetQuery() with includesTrashed(): true loads both active and soft-deleted eligible rows.
        FilteredTrashedBulkDownloadOrdersTable::$markBlockedInAfterPaginate = false;
        $filteredOk = $this->postJson('/dl-filtered-trashed-orders/action', [
            'scope' => 'bulk',
            'action' => 'download_trashed',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'expected_count' => 3,
            'query' => ['search' => '', 'filters' => []],
            'input' => [],
        ])->assertOk();
        $this->assertSame(1, FilteredTrashedBulkDownloadOrdersTable::$downloadExecutions);
        $this->assertSame(['ORD-HOOK-1', 'ORD-HOOK-2', 'ORD-HOOK-TRASHED'], FilteredTrashedBulkDownloadOrdersTable::$downloadedOrderNumbers);
        $this->assertSame('ORD-HOOK-1,ORD-HOOK-2,ORD-HOOK-TRASHED', $filteredOk->streamedContent());
    }
}

final class FullActionsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('notes'),
            BooleanColumn::make('is_priority'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed', 'cancelled' => 'Cancelled']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->selection(static function (SelectionConfig $selection): void {
            $selection
                ->selectableWhen(static fn (Order $o): bool => $o->status !== 'cancelled', 'Cancelled orders cannot be selected.')
                ->matchSelectedBy(['status', 'currency'], 'Same status & currency required.');
        });
    }

    public function headerActions(): array
    {
        return [
            CreateAction::make()->fields([
                ActionField::text('order_number')->required(),
                ActionField::number('amount_cents')->required(),
            ]),
            ModalAction::make('header_modal', 'Header Modal')
                ->modal('app:header-modal', DetailPresentation::Modal, [], lazyProps: static fn (): array => ['title' => 'Header modal']),
        ];
    }

    public function emptyState(): ?EmptyState
    {
        return EmptyState::make()
            ->action(
                ModalAction::make('empty_modal', 'Empty Modal')
                    ->modal('app:empty-modal', DetailPresentation::Modal, [], lazyProps: static fn (): array => ['title' => 'Empty']),
            );
    }

    public function rowActions(): array
    {
        return [
            EditAction::make()->fields([
                ActionField::text('notes')->required(),
            ]),
            ToggleAction::make('priority')->attribute('is_priority'),
            DuplicateAction::make(),
            DownloadAction::make('receipt', 'Receipt')->download(
                static fn (Order $o) => response()->streamDownload(static function () use ($o): void {
                    echo "Receipt {$o->order_number}";
                }, 'receipt.txt'),
            ),
            TableModalAction::make('related_modal', 'Related')->table(ChildModalOrdersTable::class),
            RowAction::make('archive', 'Archive')
                ->handle(static function (Order $order, array $input, Request $req, ActionContext $ctx): ActionResult {
                    $prev = $order->status;
                    $order->update(['status' => 'cancelled']);

                    return ActionResult::success('Archived.')
                        ->undoable('Undo', 30, 'restore_status', [
                            'row_key' => $ctx->encodeRowKey($order),
                            'status' => $prev,
                        ]);
                })
                ->undo('restore_status', static function (array $payload, Request $req, ActionContext $ctx): ActionResult {
                    $order = $ctx->resolveRowOrFail((string) $payload['row_key']);
                    $order->update(['status' => $payload['status']]);

                    return ActionResult::success('Order restored.');
                }),
            ActionGroup::make('danger_group', 'Danger', [
                DeleteAction::make()->undoable(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ]),
            RowAction::make('reactive_update', 'Reactive Update')
                ->fields([
                    ActionField::select('kind', 'Kind', ['note' => 'Note', 'refund' => 'Refund'])->required(),
                    ActionField::text('reason', 'Reason')
                        ->visibleWhen('kind', 'refund')
                        ->requiredWhen('kind', 'refund'),
                ])
                ->handle(static function (Order $order, array $input): ActionResult {
                    $keys = array_keys($input);
                    sort($keys);

                    return ActionResult::success('keys:'.implode(',', $keys));
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkEditAction::make()
                ->fields([
                    BulkEditField::select('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed']),
                    BulkEditField::boolean('is_priority', 'Priority'),
                    BulkEditField::text('notes', 'Notes'),
                ]),
            BulkAction::make('capped_bulk', 'Capped')
                ->maxRecords(1)
                ->handle(static fn () => ActionResult::success()),
        ];
    }
}

final class ChildModalOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class QueuedBulkOrdersTable extends AbstractTable
{
    public static int $afterPaginateChunks = 0;

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        self::$afterPaginateChunks++;

        return ['chunk_count' => $pageModels->count()];
    }

    public function configure(TableConfig $config): void
    {
        $config->selection(static function (SelectionConfig $selection): void {
            $selection->matchSelectedBy(['status', 'currency']);
        });
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('queued_complete', 'Complete Queued')
                ->mode(ExecutionMode::Auto)
                ->queueThreshold(2)
                ->chunkSize(2)
                ->handle(static function (Collection $orders): ActionResult {
                    Order::whereKey($orders->modelKeys())->update(['status' => 'completed']);

                    return ActionResult::success("Completed {$orders->count()} orders.");
                }),
        ];
    }
}

final class BulkDownloadOrderPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function update(?GenericUser $user, Order $order): bool
    {
        return $order->status !== 'locked';
    }
}

final class PolicyBulkDownloadOrdersTable extends AbstractTable
{
    public static int $downloadExecutions = 0;

    /** @var list<string> */
    public static array $downloadedOrderNumbers = [];

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number'), TextColumn::make('status')];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(BulkDownloadOrderPolicy::class);
    }

    public function bulkActions(): array
    {
        return [
            DownloadAction::make('download_bundle', 'Download Bundle')
                ->policyAbility('update')
                ->download(static function (Collection $orders) {
                    self::$downloadExecutions++;
                    self::$downloadedOrderNumbers = $orders->pluck('order_number')->values()->all();

                    return response()->streamDownload(static function () use ($orders): void {
                        echo $orders->pluck('order_number')->implode(',');
                    }, 'bundle.txt');
                }),
        ];
    }
}

final class RowAuthBulkDownloadOrdersTable extends AbstractTable
{
    public static int $downloadExecutions = 0;

    /** @var list<string> */
    public static array $downloadedOrderNumbers = [];

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number'), TextColumn::make('status')];
    }

    public function bulkActions(): array
    {
        return [
            DownloadAction::make('download_selected', 'Download Selected')
                ->authorize(static fn (Request $request, Order $order): bool => $order->status !== 'locked')
                ->download(static function (Collection $orders) {
                    self::$downloadExecutions++;
                    self::$downloadedOrderNumbers = $orders->pluck('order_number')->values()->all();

                    return response()->streamDownload(static function () use ($orders): void {
                        echo $orders->pluck('order_number')->implode(',');
                    }, 'selected.txt');
                }),
        ];
    }
}

final class HookedBulkDownloadOrdersTable extends AbstractTable
{
    public static int $afterPaginateCalls = 0;

    public static int $authorizeManyCalls = 0;

    public static bool $denyAuthorizeMany = false;

    public static int $downloadExecutions = 0;

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        self::$afterPaginateCalls++;

        return [];
    }

    public function authorizeMany(Collection $pageModels, Request $request): void
    {
        self::$authorizeManyCalls++;

        if (self::$denyAuthorizeMany) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }
    }

    public function bulkActions(): array
    {
        return [
            DownloadAction::make('download_hooked', 'Download Hooked')
                ->download(static function (Collection $orders) {
                    self::$downloadExecutions++;

                    return response()->streamDownload(static function () use ($orders): void {
                        echo $orders->pluck('order_number')->implode(',');
                    }, 'hooked.txt');
                }),
        ];
    }
}

final class TrashedBulkDownloadAction extends DownloadAction
{
    public function includesTrashed(): bool
    {
        return true;
    }
}

final class FilteredTrashedBulkDownloadOrdersTable extends AbstractTable
{
    public static int $afterPaginateCalls = 0;

    public static int $authorizeManyCalls = 0;

    public static bool $denyAuthorizeMany = false;

    public static bool $markBlockedInAfterPaginate = false;

    public static int $downloadExecutions = 0;

    /** @var list<string> */
    public static array $downloadedOrderNumbers = [];

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->selection(static function (SelectionConfig $selection): void {
            $selection->selectableWhen(static fn (Order $order): bool => $order->status !== 'cancelled');
        });
    }

    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        self::$afterPaginateCalls++;

        if (self::$markBlockedInAfterPaginate) {
            foreach ($pageModels as $model) {
                $model->setAttribute('blocked_after_paginate', true);
            }
        }

        return [];
    }

    public function authorizeMany(Collection $pageModels, Request $request): void
    {
        self::$authorizeManyCalls++;

        if (self::$denyAuthorizeMany) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }
    }

    public function bulkActions(): array
    {
        return [
            TrashedBulkDownloadAction::make('download_trashed', 'Download Trashed')
                ->authorize(static fn (Request $request, Order $order): bool => $order->getAttribute('blocked_after_paginate') !== true)
                ->download(static function (Collection $orders) {
                    self::$downloadExecutions++;
                    self::$downloadedOrderNumbers = $orders->pluck('order_number')->values()->all();

                    return response()->streamDownload(static function () use ($orders): void {
                        echo $orders->pluck('order_number')->implode(',');
                    }, 'trashed.txt');
                }),
        ];
    }
}
