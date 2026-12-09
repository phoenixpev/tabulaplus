<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiBatchEditStager;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TableAiService;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\TableAiDriver;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiBatchEditsEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_double_opt_in_gating_lazy_service_loading_and_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-G1', 'status' => 'pending', 'amount_cents' => 1500]);

        Route::table('/orders-only-table-batch', BatchTableWithoutAiBatchTable::class)->name('orders.only_table_batch');
        Route::table('/orders-only-ai-batch', AiBatchWithoutTableBatchTable::class)->name('orders.only_ai_batch');
        Route::table('/orders-full-batch-ai', FullBatchAiOrdersTable::class)->name('orders.full_batch_ai');

        // 1. Both enabled: GET payload does NOT eagerly instantiate AI services, exposes schema & endpoint.
        $resC = $this->getJson('/orders-full-batch-ai')->assertOk();
        $resC->assertJsonPath('schema.capabilities.batch_cell_editing', true)
            ->assertJsonPath('schema.capabilities.ai_batch_edits', true)
            ->assertJsonPath('schema.ai.batch_edits', true)
            ->assertJsonPath('schema.ai.batch_edit_max_changes', 40)
            ->assertJsonPath('schema.ai.batch_edit_example_prompts', ['Mark pending orders as paid', 'Flag high-value orders as priority'])
            ->assertJsonPath('endpoints.ai_batch_edits', '/orders-full-batch-ai/ai/batch-edits');

        $this->assertFalse($this->app->resolved(AiManager::class));
        $this->assertFalse($this->app->resolved(TableAiService::class));
        $this->assertFalse($this->app->resolved(AiBatchEditStager::class));

        // 2. Table allows batch editing, but AiConfig::batchEdits() is false -> disabled & 404.
        $resA = $this->getJson('/orders-only-table-batch')->assertOk();
        $resA->assertJsonPath('schema.capabilities.batch_cell_editing', true)
            ->assertJsonPath('schema.capabilities.ai_batch_edits', false)
            ->assertJsonPath('schema.ai.batch_edits', false)
            ->assertJsonMissingPath('schema.ai.batch_edit_max_changes')
            ->assertJsonPath('endpoints.ai_batch_edits', null);

        $this->postJson('/orders-only-table-batch/ai/batch-edits', ['prompt' => 'Mark paid'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // 3. AiConfig::batchEdits(true) without allowBatchCellEditing(true) -> disabled & 404.
        $resB = $this->getJson('/orders-only-ai-batch')->assertOk();
        $resB->assertJsonPath('schema.capabilities.batch_cell_editing', false)
            ->assertJsonPath('schema.capabilities.ai_batch_edits', false)
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('endpoints.ai_batch_edits', null);

        $this->postJson('/orders-only-ai-batch/ai/batch-edits', ['prompt' => 'Mark paid'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // 4. Public embed MUST strip capabilities.ai_batch_edits, schema.ai, and endpoints.ai_batch_edits even with fakeAi active.
        Tabula::fakeAi();
        $embedUrl = FullBatchAiOrdersTable::signedEmbedUrl();
        $this->getJson($embedUrl)->assertOk()
            ->assertJsonPath('schema.capabilities.batch_cell_editing', false)
            ->assertJsonPath('schema.capabilities.ai_batch_edits', false)
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('endpoints.ai_batch_edits', null);
    }

    public function test_route_filters_contract_version_driver_capabilities_and_validation_rules(): void
    {
        Order::create(['order_number' => 'ORD-V1', 'status' => 'pending', 'amount_cents' => 2500]);

        Route::table('/batch-without-ai', FullBatchAiOrdersTable::class)->name('batch.without_ai')->withoutAi();
        Route::table('/batch-only-edits', FullBatchAiOrdersTable::class)->name('batch.only_edits')->only(['get', 'ai.batch_edits']);
        Route::table('/batch-except-edits', FullBatchAiOrdersTable::class)->name('batch.except_edits')->except(['ai.batch_edits']);
        Route::table('/batch-only-scoped-ai', ParentBatchSubAiOrdersTable::class)->name('batch.only_scoped_ai')->only(['get', 'row.details', 'scoped.ai.*']);
        Route::table('/batch-active', FullBatchAiOrdersTable::class)->name('batch.active');
        Route::table('/batch-no-editable', NoEditableColumnsBatchAiTable::class)->name('batch.no_editable');
        Route::table('/batch-require-target', RequireTargetBatchAiTable::class)->name('batch.require_target');

        $this->assertFalse(Route::has('batch.without_ai.ai.batch_edits'));
        $this->assertFalse(Route::has('batch.without_ai.scoped.ai.batch_edits'));
        $this->assertTrue(Route::has('batch.only_edits.ai.batch_edits'));
        $this->assertFalse(Route::has('batch.only_edits.ai.query'));
        $this->assertFalse(Route::has('batch.except_edits.ai.batch_edits'));
        $this->assertTrue(Route::has('batch.except_edits.ai.query'));
        $this->assertFalse(Route::has('batch.only_scoped_ai.ai.batch_edits'));
        $this->assertTrue(Route::has('batch.only_scoped_ai.scoped.ai.batch_edits'));

        // Contract mismatch -> 409 contract_mismatch.
        $this->postJson('/batch-active/ai/batch-edits', ['prompt' => 'Mark paid'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        // Default NullAiDriver -> 503 ai_driver_unavailable.
        $this->postJson('/batch-active/ai/batch-edits', ['prompt' => 'Mark paid'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unconfigured_driver');

        // Driver implementing ONLY TableAiDriver keeps query working (200), returns 503 on batch-edits.
        Tabula::extendAiDriver('legacy-only', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(proposedState: ['search' => 'ORD'], explanation: 'Legacy query');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse(headline: 'ok', bullets: []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });
        config()->set('tabula.ai.driver', 'legacy-only');

        $this->postJson('/batch-active/ai/query', ['prompt' => 'ORD'])
            ->assertOk()
            ->assertJsonPath('validated_state.search', 'ORD');

        $this->postJson('/batch-active/ai/batch-edits', ['prompt' => 'Mark paid'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unsupported_capability');

        // Switch to fake driver for validation tests.
        $fake = Tabula::fakeAi();
        config()->set('tabula.ai.driver', 'fake');

        $this->postJson('/batch-active/ai/batch-edits', ['prompt' => "\x00\x01  "])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        $this->postJson('/batch-active/ai/batch-edits', ['prompt' => str_repeat('x', 201)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        $this->postJson('/batch-active/ai/batch-edits', [
            'prompt' => 'Update selected',
            'selected_row_keys' => ['tb1_tampered_invalid'],
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        // Zero editable columns -> 422 ai_no_editable_columns without invoking driver.
        $this->postJson('/batch-no-editable/ai/batch-edits', ['prompt' => 'Mark all'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_no_editable_columns');
        $fake->assertBatchEditRequested(0);

        // requireTarget: true -> 422 ai_batch_edit_target_required when query & selection empty.
        $fake->respondWithBatchEdits([
            'target_scope' => 'query',
            'target_query' => [],
            'edits' => [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
            'explanation' => 'Unscoped update',
        ]);

        $this->postJson('/batch-require-target/ai/batch-edits', ['prompt' => 'Mark all paid'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_batch_edit_target_required');

        // All driver edits invalid -> 422 ai_proposal_empty.
        $fake->respondWithBatchEdits([
            'target_scope' => 'query',
            'target_query' => ['filters' => ['status' => 'pending']],
            'edits' => [['column_key' => 'internal_secret', 'interaction' => 'update', 'value' => 'leak']],
            'explanation' => 'Bad column',
            'ambiguities' => ['Secret column is protected'],
        ]);

        $this->postJson('/batch-active/ai/batch-edits', ['prompt' => 'Overwrite secret'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('ambiguities.0', 'Secret column is protected');
    }

    public function test_policy_per_capability_auth_quota_throttle_and_non_caching_with_audit_events(): void
    {
        Event::fake([TableAiQueryExecuted::class]);
        Order::create(['order_number' => 'ORD-A1', 'status' => 'pending', 'amount_cents' => 1500]);

        Route::table('/orders-policy-batch-ai', PolicyBatchAiOrdersTable::class)->name('orders.policy_batch_ai');
        Route::table('/orders-throttled-batch-ai', ThrottledBatchAiOrdersTable::class)->name('orders.throttled_batch_ai');

        $fake = Tabula::fakeAi();
        $fake->respondWithBatchEdits(static fn (): AiBatchEditDriverResponse => new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: ['filters' => ['status' => 'pending']],
            edits: [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
            explanation: 'Mark pending orders as paid.',
            usage: new AiTokenUsage(80, 30, 110),
        ));

        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $editor = new GenericUser(['id' => 2, 'role' => 'editor']);

        // Viewer denied via Policy::aiBatchEdits + authorizeBatchEdits.
        $this->actingAs($viewer)->getJson('/orders-policy-batch-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_batch_edits', false)
            ->assertJsonPath('endpoints.ai_batch_edits', null);

        $this->actingAs($viewer)->postJson('/orders-policy-batch-ai/ai/batch-edits', ['prompt' => 'Mark paid'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Editor allowed: identical prompt sent twice MUST NOT cache, invokes driver twice, consumes daily quota (2/2).
        $this->actingAs($editor)->getJson('/orders-policy-batch-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_batch_edits', true)
            ->assertJsonPath('endpoints.ai_batch_edits', '/orders-policy-batch-ai/ai/batch-edits');

        $this->actingAs($editor)->postJson('/orders-policy-batch-ai/ai/batch-edits', ['prompt' => 'Mark pending paid'])
            ->assertOk()
            ->assertJsonCount(1, 'drafts');

        $this->actingAs($editor)->postJson('/orders-policy-batch-ai/ai/batch-edits', ['prompt' => 'Mark pending paid'])
            ->assertOk()
            ->assertJsonCount(1, 'drafts');

        $fake->assertBatchEditRequested(2);

        // 3rd request hits daily limit -> 429 ai_rate_limited with Retry-After.
        $quotaLimited = $this->actingAs($editor)->postJson('/orders-policy-batch-ai/ai/batch-edits', ['prompt' => 'Mark pending paid'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited');
        $this->assertNotEmpty($quotaLimited->headers->get('Retry-After'));

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'batch_edits'
                && $e->status === 'ok'
                && ! $e->cacheHit,
        );
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'batch_edits'
                && $e->status === 'rate_limited',
        );
    }

    public function test_route_throttle_enforces_429(): void
    {
        Order::create(['order_number' => 'ORD-THR-1', 'status' => 'pending', 'amount_cents' => 1500]);

        Route::table('/orders-throttled-batch-ai', ThrottledBatchAiOrdersTable::class)->name('orders.throttled_batch_ai');

        $fake = Tabula::fakeAi();
        $fake->respondWithBatchEdits([
            'target_scope' => 'query',
            'target_query' => ['filters' => ['status' => 'pending']],
            'edits' => [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
            'explanation' => 'Mark pending orders paid.',
        ]);

        // Route throttle ('2,1') enforces 429 on 3rd POST.
        $this->postJson('/orders-throttled-batch-ai/ai/batch-edits', ['prompt' => 'Mark paid 1'])->assertOk();
        $this->postJson('/orders-throttled-batch-ai/ai/batch-edits', ['prompt' => 'Mark paid 2'])->assertOk();
        $throttled = $this->postJson('/orders-throttled-batch-ai/ai/batch-edits', ['prompt' => 'Mark paid 3'])->assertStatus(429);
        $this->assertNotEmpty($throttled->headers->get('Retry-After'));
    }

    public function test_end_to_end_staging_zero_writes_commit_via_set_and_version_conflict(): void
    {
        $o1 = Order::create([
            'order_number' => 'ORD-E2E-1',
            'status' => 'pending',
            'amount_cents' => 1000,
            'is_priority' => false,
            'due_at' => '2026-06-15 00:00:00',
            'notes' => 'Pending 1',
            'internal_secret' => 'SECRET-P1',
            'metadata' => ['qty' => 2, 'verified' => false],
        ]);
        $o2 = Order::create([
            'order_number' => 'ORD-E2E-2',
            'status' => 'pending',
            'amount_cents' => 2000,
            'is_priority' => false,
            'due_at' => '2026-06-20 00:00:00',
            'notes' => 'Pending 2',
            'internal_secret' => 'SECRET-P2',
            'metadata' => ['qty' => 3, 'verified' => false],
        ]);
        $o3 = Order::create([
            'order_number' => 'ORD-E2E-3',
            'status' => 'paid',
            'amount_cents' => 3000,
            'is_priority' => true,
            'due_at' => '2026-07-01 00:00:00',
            'notes' => 'Already paid',
            'internal_secret' => 'SECRET-P3',
            'metadata' => ['qty' => 4, 'verified' => true],
        ]);

        Route::table('/orders-e2e-batch-ai', FullBatchAiOrdersTable::class)->name('orders.e2e_batch_ai');

        $fake = Tabula::fakeAi();
        $fake->respondWithBatchEdits(new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: ['filters' => ['status' => 'pending']],
            edits: [
                ['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid'],
                ['column_key' => 'is_priority', 'interaction' => 'toggle', 'value' => true],
                ['column_key' => 'amount_cents', 'interaction' => 'update', 'value' => 4500],
            ],
            explanation: 'Mark pending orders as paid, priority, and $45.00.',
            confidence: 0.96,
        ));

        $writeQueries = [];
        DB::listen(static function ($query) use (&$writeQueries): void {
            $sql = ltrim(strtoupper($query->sql));

            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'DELETE')) {
                $writeQueries[] = $query->sql;
            }
        });

        // 1. Stage via POST /ai/batch-edits -> zero DB writes!
        $stageRes = $this->postJson('/orders-e2e-batch-ai/ai/batch-edits', [
            'prompt' => 'Mark pending orders as paid and priority at $45',
            'state' => [],
        ])->assertOk();

        $this->assertSame([], $writeQueries);
        $this->assertSame('pending', $o1->fresh()->status);
        $this->assertSame('pending', $o2->fresh()->status);
        $fake->assertNoRowDataSent();
        $fake->assertBatchEditSchemaExcludesColumn('internal_secret');

        $drafts = $stageRes->json('drafts');
        $this->assertCount(6, $drafts);
        $this->assertSame(2, $stageRes->json('affected_row_count'));

        // 2. Human clicks Save -> feed drafts directly into POST /set (batch_component_interaction).
        $changes = array_map(static fn (array $draft): array => [
            'row_key' => $draft['row_key'],
            'column' => $draft['column'],
            'interaction' => $draft['interaction'],
            'payload' => ['value' => $draft['proposed_value']],
            'version' => $draft['_version'],
        ], $drafts);

        $commitRes = $this->postJson('/orders-e2e-batch-ai/set', [
            'operation' => 'batch_component_interaction',
            'changes' => $changes,
        ])->assertOk();

        $commitRes->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'updated_rows');

        $this->assertSame('paid', $o1->fresh()->status);
        $this->assertTrue((bool) $o1->fresh()->is_priority);
        $this->assertSame(4500, $o1->fresh()->amount_cents);
        $this->assertSame('paid', $o2->fresh()->status);
        $this->assertSame(4500, $o2->fresh()->amount_cents);
        $this->assertSame('paid', $o3->fresh()->status);
        $this->assertSame(3000, $o3->fresh()->amount_cents);

        // 3. Concurrent DB modification after staging triggers 409 version_conflict with zero partial writes.
        $fake->respondWithBatchEdits(new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: ['filters' => ['status' => 'paid']],
            edits: [['column_key' => 'notes', 'interaction' => 'update', 'value' => 'Batch note v2']],
            explanation: 'Update notes on paid orders.',
        ));

        $stageTwo = $this->postJson('/orders-e2e-batch-ai/ai/batch-edits', [
            'prompt' => 'Add note to paid orders',
        ])->assertOk();

        $draftsTwo = $stageTwo->json('drafts');
        $this->assertCount(3, $draftsTwo);

        // Concurrent editor modifies ORD-E2E-2 in DB (advancing updated_at cleanly).
        $o2->forceFill([
            'notes' => 'Concurrent DB edit',
            'updated_at' => CarbonImmutable::now()->addMinutes(2),
        ])->save();

        $changesTwo = array_map(static fn (array $draft): array => [
            'row_key' => $draft['row_key'],
            'column' => $draft['column'],
            'interaction' => $draft['interaction'],
            'payload' => ['value' => $draft['proposed_value']],
            'version' => $draft['_version'],
        ], $draftsTwo);

        $this->postJson('/orders-e2e-batch-ai/set', [
            'operation' => 'batch_component_interaction',
            'changes' => $changesTwo,
        ])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        // Zero partial writes applied to o1 or o3 either.
        $this->assertSame('Pending 1', $o1->fresh()->notes);
        $this->assertSame('Concurrent DB edit', $o2->fresh()->notes);
        $this->assertSame('Already paid', $o3->fresh()->notes);
    }

    public function test_scoped_sub_table_enforces_parent_isolation_and_invalid_token_returns_403(): void
    {
        $orderA = Order::create(['order_number' => 'ORD-SUB-A', 'status' => 'paid', 'amount_cents' => 1000]);
        $itemA = $orderA->items()->create(['sku' => 'SKU-A1', 'qty' => 2]);

        $orderB = Order::create(['order_number' => 'ORD-SUB-B', 'status' => 'paid', 'amount_cents' => 2000]);
        $itemB = $orderB->items()->create(['sku' => 'SKU-B1', 'qty' => 9]);

        Route::table('/parent-batch-ai', ParentBatchSubAiOrdersTable::class)->name('parent.batch_ai');

        $parentRes = $this->getJson('/parent-batch-ai')->assertOk();
        $rowKeyA = (string) $parentRes->json('data.0._key');

        $detail = $this->getJson("/parent-batch-ai/row/{$rowKeyA}/details")->assertOk();
        $subAiBatchUrl = (string) $detail->json('sub_tables.items.endpoints.ai_batch_edits');

        $this->assertStringContainsString('/scoped/', $subAiBatchUrl);
        $this->assertStringContainsString('/ai/batch-edits', $subAiBatchUrl);
        $this->assertTrue((bool) $detail->json('sub_tables.items.schema.capabilities.ai_batch_edits'));
        $this->assertTrue((bool) $detail->json('sub_tables.items.schema.ai.batch_edits'));

        // Tampered scope token -> 403 invalid_scope_token.
        $this->postJson('/parent-batch-ai/scoped/tb_sc_tampered_invalid/ai/batch-edits', ['prompt' => 'Double qty'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'invalid_scope_token');

        $fake = Tabula::fakeAi();
        $fake->respondWithBatchEdits(new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: [],
            edits: [['column_key' => 'qty', 'interaction' => 'update', 'value' => 10]],
            explanation: 'Set item quantity to 10.',
        ));

        // Scoped staging ONLY returns Item A under Order A, never Item B from Order B.
        $res = $this->postJson($subAiBatchUrl, ['prompt' => 'Set quantity to 10'])->assertOk();
        $res->assertJsonCount(1, 'drafts')
            ->assertJsonPath('total_matching_rows', 1)
            ->assertJsonPath('drafts.0.row_label', 'SKU-A1')
            ->assertJsonPath('drafts.0.proposed_value', 10);

        $this->assertSame(2, $itemA->fresh()->qty);
        $this->assertSame(9, $itemB->fresh()->qty);

        // Even when submitting via selected_row_keys on wrong order's scope, parent isolation blocks foreign rows.
        $rowKeyB = (string) $parentRes->json('data.1._key');
        $detailB = $this->getJson("/parent-batch-ai/row/{$rowKeyB}/details")->assertOk();
        $subAiBatchUrlB = (string) $detailB->json('sub_tables.items.endpoints.ai_batch_edits');

        // Get itemB's row_key from Order B's sub-table.
        $fake->respondWithBatchEdits(new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: [],
            edits: [['column_key' => 'qty', 'interaction' => 'update', 'value' => 99]],
            explanation: 'Set B qty',
        ));
        $stageB = $this->postJson($subAiBatchUrlB, ['prompt' => 'Set quantity to 99'])->assertOk();
        $itemBKeyFromOrderB = (string) $stageB->json('drafts.0.row_key');

        // Submitting itemB's key (from Order B) against Order A's scoped endpoint isolates via parent query (0 rows staged).
        $fake->respondWithBatchEdits(new AiBatchEditDriverResponse(
            targetScope: 'selected',
            targetQuery: [],
            edits: [['column_key' => 'qty', 'interaction' => 'update', 'value' => 99]],
            explanation: 'Set selected qty',
        ));
        $isolated = $this->postJson($subAiBatchUrl, [
            'prompt' => 'Update selected',
            'selected_row_keys' => [$itemBKeyFromOrderB],
        ])->assertOk();

        $isolated->assertJsonCount(0, 'drafts')
            ->assertJsonPath('total_matching_rows', 0);
        $this->assertStringNotContainsString('SKU-B1', (string) $isolated->getContent());
        $this->assertSame(9, $itemB->fresh()->qty);

        // Submitting a root table row key (different table scope) against the scoped endpoint returns 403 unauthorized.
        $this->postJson($subAiBatchUrl, [
            'prompt' => 'Update selected',
            'selected_row_keys' => [$rowKeyB],
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');
    }

    public function test_date_min_date_closure_validation_caps_validation_skipped_at_20_and_supports_current_view(): void
    {
        for ($i = 1; $i <= 22; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-DATE-%02d', $i),
                'status' => 'pending',
                'amount_cents' => 1000,
                'due_at' => '2026-06-01 00:00:00',
            ]);
        }

        Route::table('/orders-date-closure-ai', DateClosureBatchAiTable::class)->name('orders.date_closure_ai');

        $fake = Tabula::fakeAi();
        $fake->respondWithBatchEdits(new AiBatchEditDriverResponse(
            targetScope: 'current_view',
            targetQuery: [],
            edits: [['column_key' => 'due_at', 'interaction' => 'update', 'value' => '2026-05-01']],
            explanation: 'Move due date to May 1.',
        ));

        $res = $this->postJson('/orders-date-closure-ai/ai/batch-edits', [
            'prompt' => 'Move due date to May 1',
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertOk();

        $res->assertJsonPath('target_scope', 'current_view')
            ->assertJsonPath('skipped_summary.validation_failed_count', 22)
            ->assertJsonCount(20, 'validation_skipped')
            ->assertJsonCount(0, 'drafts');
    }
}

final class BatchTableWithoutAiBatchTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(AiConfig::make()->query(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }
}

final class AiBatchWithoutTableBatchTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->batchEdits(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('notes')->component(EditableTextCell::make()),
        ];
    }
}

final class FullBatchAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->allowBatchCellEditing(true, maxChangesPerBatch: 150)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->batchEdits(true, maxChanges: 40)
                    ->maxPromptLength(200)
                    ->batchEditExamplePrompts([
                        'Mark pending orders as paid',
                        "\x00   ",
                        'Flag high-value orders as priority',
                    ]),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('status')->component(
                SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid', 'cancelled' => 'Cancelled']),
            ),
            MoneyColumn::make('amount_cents')->component(
                EditableMoneyCell::make()->currency('USD')->inCents(true),
            ),
            BooleanColumn::make('is_priority')->component(ToggleCell::make()),
            DateColumn::make('due_at')->component(EditableDateCell::make()->nullable()),
            TextColumn::make('notes')->component(EditableTextCell::make()->nullable()),
            NumberColumn::make('qty')->jsonPath('metadata.qty')->component(EditableNumberCell::make()),
            BooleanColumn::make('verified')->jsonPath('metadata.verified')->component(CheckboxCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class NoEditableColumnsBatchAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(AiConfig::make()->batchEdits(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }
}

final class RequireTargetBatchAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(AiConfig::make()->batchEdits(true, requireTarget: true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status')->component(
                SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid']),
            ),
        ];
    }
}

final class OrdersBatchPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiBatchEdits(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'editor';
    }

    public function update(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'editor';
    }
}

final class PolicyBatchAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(OrdersBatchPolicy::class)
            ->allowBatchCellEditing(true)
            ->ai(
                AiConfig::make()
                    ->batchEdits(true)
                    ->dailyLimit(2)
                    ->authorizeBatchEdits(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'editor'),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status')->component(
                SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid']),
            ),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class ThrottledBatchAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(AiConfig::make()->batchEdits(true)->throttle('2,1'));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status')->component(
                SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid']),
            ),
        ];
    }
}

final class SubOrderItemsBatchAiTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(AiConfig::make()->batchEdits(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            NumberColumn::make('qty')->component(EditableNumberCell::make()->min(1)->max(100)),
        ];
    }
}

final class ParentBatchSubAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', SubOrderItemsBatchAiTable::class);
        });
    }
}

final class DateClosureBatchAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(AiConfig::make()->batchEdits(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            DateColumn::make('due_at')->component(
                EditableDateCell::make()->minDate(static fn (): string => '2026-06-01'),
            ),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}
