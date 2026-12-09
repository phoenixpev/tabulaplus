<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\CompareRowsAction;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiCompareRowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        Cache::flush();
    }

    public function test_opt_in_and_auto_gating_matrix(): void
    {
        Order::create(['order_number' => 'ORD-M1', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-M2', 'status' => 'pending', 'amount_cents' => 2000]);

        Route::table('/cmp-query-only', QueryEnabledCompareActionDisabledTable::class)->name('cmp.query_only');
        Route::table('/cmp-ai-only-no-gate', CompareAiWithoutActionOrConfigTable::class)->name('cmp.ai_only_no_gate');
        Route::table('/cmp-action-group', GroupedCompareActionAiTable::class)->name('cmp.action_group');
        Route::table('/cmp-config-only', ConfigAllowComparisonOnlyTable::class)->name('cmp.config_only');
        Route::table('/cmp-only-mode', CompareOnlyModeOrdersTable::class)->name('cmp.only_mode');

        $fake = Tabula::fakeAi();

        // 1. ai(true) + CompareRowsAction without $ai->compareRows(true) -> disabled & stripped.
        $this->getJson('/cmp-query-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_compare_rows', false)
            ->assertJsonPath('schema.ai.compare_rows', false);

        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Pending orders.',
            proposedCompareRows: ['filter_state' => ['status' => 'pending'], 'limit' => 2],
        ));
        $qOnlyRes = $this->postJson('/cmp-query-only/ai/query', ['prompt' => 'Compare pending orders'])->assertOk();
        $this->assertNull($qOnlyRes->json('compare_rows'));
        $this->assertContains('compare_rows', $qOnlyRes->json('dropped_fields'));

        // 2. $ai->compareRows(true) WITHOUT CompareRowsAction AND WITHOUT allowRowComparison() -> fail closed 404.
        $this->getJson('/cmp-ai-only-no-gate')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compare_rows', false)
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('endpoints.ai_query', null);

        $this->postJson('/cmp-ai-only-no-gate/ai/query', ['prompt' => 'Compare rows'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // 3. CompareRowsAction inside ActionGroup + $ai->compareRows(true) auto-gates and inherits bounds/defaults.
        $this->getJson('/cmp-action-group')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compare_rows', true)
            ->assertJsonPath('schema.ai.compare_rows', true)
            ->assertJsonPath('schema.ai.compare_rows_min', 2)
            ->assertJsonPath('schema.ai.compare_rows_max', 3)
            ->assertJsonPath('endpoints.ai_query', '/cmp-action-group/ai/query');

        // 4. TableConfig::allowRowComparison(true) works without registering CompareRowsAction.
        $this->getJson('/cmp-config-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compare_rows', true)
            ->assertJsonPath('schema.ai.compare_rows_min', 2)
            ->assertJsonPath('schema.ai.compare_rows_max', 4);

        // 5. Compare-only ($ai->query(false)->compareRows(true)) exposes endpoint, drops proposed_state, resolves compare_rows.
        $this->getJson('/cmp-only-mode')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_compare_rows', true)
            ->assertJsonPath('schema.ai.query', false)
            ->assertJsonPath('schema.ai.compare_rows', true)
            ->assertJsonPath('endpoints.ai_query', '/cmp-only-mode/ai/query');

        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'compare_rows' => ['limit' => 2, 'highlight_differences_only' => true],
            'explanation' => 'Compare top 2 rows.',
        ]);

        $cmpOnlyRes = $this->postJson('/cmp-only-mode/ai/query', ['prompt' => 'Compare two orders'])->assertOk();
        $cmpOnlyRes->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips', [])
            ->assertJsonPath('compare_rows.status', 'ready')
            ->assertJsonCount(2, 'compare_rows.rows');
        $this->assertContains('proposed_state', $cmpOnlyRes->json('dropped_fields'));

        // 6. Global tabula.ai.max_compare_rows applies when maxRows() omitted, and explicit maxRows(99) hard-caps at 6.
        config()->set('tabula.ai.max_compare_rows', 5);
        $this->getJson('/cmp-only-mode')
            ->assertOk()
            ->assertJsonPath('schema.ai.compare_rows_max', 5);

        Route::table('/cmp-hard-cap', HardCappedCompareTable::class)->name('cmp.hard_cap');
        $this->getJson('/cmp-hard-cap')
            ->assertOk()
            ->assertJsonPath('schema.ai.compare_rows_max', 6);
    }

    public function test_ranked_named_compound_compare_tenancy_and_zero_pii_egress(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $cust = Customer::create(['name' => 'Acme', 'email' => 'ops@acme.test']);

        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-2026-0010', 'status' => 'pending', 'amount_cents' => 12000, 'internal_secret' => 'SEC-0010']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-2026-0042', 'status' => 'pending', 'amount_cents' => 42000, 'internal_secret' => 'SEC-0042']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-2026-0081', 'status' => 'pending', 'amount_cents' => 28000, 'internal_secret' => 'SEC-0081']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-2026-0099', 'status' => 'paid', 'amount_cents' => 99000, 'internal_secret' => 'SEC-0099']);
        // Tenant B row must never be returned or leaked as existing.
        Order::create(['team_id' => $teamB->id, 'customer_id' => $cust->id, 'order_number' => 'ORD-TENANT-B', 'status' => 'pending', 'amount_cents' => 88800, 'internal_secret' => 'SEC-BBBB']);

        Route::table('/cmp-tenant-orders', TenantCompareOrdersTable::class)->name('cmp.tenant_orders');
        $actorA = new GenericUser(['id' => 10, 'team_id' => $teamA->id]);
        $fake = Tabula::fakeAi();

        // A) Ranked compare ("Compare the 3 largest pending orders and highlight differences").
        $fake->respondWithQuery([
            'proposed_state' => [],
            'compare_rows' => [
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'limit' => 3,
                'highlight_differences_only' => true,
                'focus_columns' => ['order_number', 'amount_cents', 'internal_secret'],
            ],
            'explanation' => 'Found top 3 pending orders.',
        ]);

        $ranked = $this->actingAs($actorA)->postJson('/cmp-tenant-orders/ai/query', [
            'prompt' => 'Compare the 3 largest pending orders and highlight differences',
        ])->assertOk();

        $ranked->assertJsonPath('patch', [])
            ->assertJsonPath('compare_rows.status', 'ready')
            ->assertJsonPath('compare_rows.matched_count', 3)
            ->assertJsonPath('compare_rows.has_more_matches', false)
            ->assertJsonPath('compare_rows.rule.highlight_differences_only', true)
            ->assertJsonPath('compare_rows.rule.focus_columns', ['order_number', 'amount_cents'])
            ->assertJsonPath('compare_rows.rows.0.primary_label', 'ORD-2026-0042')
            ->assertJsonPath('compare_rows.rows.1.primary_label', 'ORD-2026-0081')
            ->assertJsonPath('compare_rows.rows.2.primary_label', 'ORD-2026-0010')
            ->assertJsonPath('compare_rows.rows.0.row.cells.internal_secret', '••••0042');

        $this->assertContains('compare_rows.focus_columns.internal_secret', $ranked->json('dropped_fields'));
        $fake->assertNoRowDataOrKeysSent()->assertColumnExcludedFromSchema('internal_secret');

        // B) Named-record compare across items preserving order and attaching matched_term.
        $fake->respondWithQuery([
            'proposed_state' => [],
            'compare_rows' => [
                'search_terms' => ['ORD-2026-0081', 'ORD-2026-0042'],
                'limit' => 2,
                'highlight_differences_only' => false,
            ],
            'explanation' => 'Comparing ORD-2026-0081 and ORD-2026-0042.',
        ]);

        $named = $this->actingAs($actorA)->postJson('/cmp-tenant-orders/ai/query', [
            'prompt' => 'Compare ORD-2026-0081 and ORD-2026-0042',
        ])->assertOk();

        $named->assertJsonPath('compare_rows.rows.0.primary_label', 'ORD-2026-0081')
            ->assertJsonPath('compare_rows.rows.0.matched_term', 'ORD-2026-0081')
            ->assertJsonPath('compare_rows.rows.1.primary_label', 'ORD-2026-0042')
            ->assertJsonPath('compare_rows.rows.1.matched_term', 'ORD-2026-0042');

        // C) Cross-tenant named prompt matching 1 row in Tenant A + 1 row in Tenant B -> 422 ai_compare_insufficient_rows.
        $fake->respondWithQuery([
            'proposed_state' => [],
            'compare_rows' => [
                'search_terms' => ['ORD-2026-0042', 'ORD-TENANT-B'],
                'limit' => 2,
            ],
            'explanation' => 'Compare two orders.',
        ]);

        $insufficientRes = $this->actingAs($actorA)->postJson('/cmp-tenant-orders/ai/query', [
            'prompt' => 'Compare ORD-2026-0042 and ORD-TENANT-B',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'ai_compare_insufficient_rows')
            ->assertJsonPath('reason', 'insufficient_rows')
            ->assertJsonPath('matched_count', 1)
            ->assertJsonPath('min_rows', 2);

        $this->assertStringContainsString("No authorized row matched 'ORD-TENANT-B'.", (string) ($insufficientRes->json('ambiguities.0') ?? ''));

        // D) Compound prompt (patch + compare_rows) where < minRows match -> 200 with intact patch and insufficient_rows status.
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'compare_rows' => [
                'filter_state' => ['status' => 'paid'],
                'limit' => 2,
            ],
            'explanation' => 'Filter to paid orders and compare.',
        ]);

        $compoundInsufficient = $this->actingAs($actorA)->postJson('/cmp-tenant-orders/ai/query', [
            'prompt' => 'Filter to paid orders and compare 2 of them',
        ])->assertOk();

        $compoundInsufficient->assertJsonPath('patch.filters.status', 'paid')
            ->assertJsonPath('validated_state.filters.status', 'paid')
            ->assertJsonPath('compare_rows.status', 'insufficient_rows')
            ->assertJsonPath('compare_rows.matched_count', 1)
            ->assertJsonPath('compare_rows.rows', []);
        $this->assertNotEmpty($compoundInsufficient->json('compare_rows.error'));

        // E) Compound ready (patch + compare_rows) -> 200 with both applied_chips AND ready rows.
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'compare_rows' => [
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'limit' => 2,
                'highlight_differences_only' => true,
            ],
            'explanation' => 'Filtered to pending orders and prepped top 2 comparison.',
        ]);

        $compoundReady = $this->actingAs($actorA)->postJson('/cmp-tenant-orders/ai/query', [
            'prompt' => 'Filter to pending and compare top 2',
        ])->assertOk();

        $compoundReady->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('applied_chips.0.key', 'status')
            ->assertJsonPath('compare_rows.status', 'ready')
            ->assertJsonCount(2, 'compare_rows.rows');
    }

    public function test_split_cache_invariant_live_re_resolution_events_policy_embed_scoped_and_octane(): void
    {
        Event::fake([TableAiQueryExecuted::class]);

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $o1 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-C1', 'status' => 'pending', 'amount_cents' => 10000]);
        $o2 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-C2', 'status' => 'pending', 'amount_cents' => 20000]);
        $o3 = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-C3', 'status' => 'pending', 'amount_cents' => 30000]);

        Route::table('/cmp-cached', CachedCompareOrdersTable::class)->name('cmp.cached');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [],
            'compare_rows' => [
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'limit' => 3,
            ],
            'explanation' => 'Compare top 3 pending orders.',
        ]);

        // Call 1 (cache miss): driver called once, returns [C3, C2, C1].
        $first = $this->postJson('/cmp-cached/ai/query', ['prompt' => 'Compare top 3 pending'])->assertOk();
        $first->assertJsonPath('cached', false)
            ->assertJsonPath('compare_rows.rows.0.primary_label', 'ORD-C3')
            ->assertJsonPath('compare_rows.rows.1.primary_label', 'ORD-C2')
            ->assertJsonPath('compare_rows.rows.2.primary_label', 'ORD-C1');
        $this->assertCount(1, $fake->recordedQueries());

        // Insert a new higher-value order before Call 2 (rule cache HIT must re-query live DB rows!).
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-C4-NEW', 'status' => 'pending', 'amount_cents' => 95000]);

        $second = $this->postJson('/cmp-cached/ai/query', ['prompt' => 'Compare top 3 pending'])->assertOk();
        $second->assertJsonPath('cached', true)
            ->assertJsonPath('compare_rows.has_more_matches', true)
            ->assertJsonPath('compare_rows.rows.0.primary_label', 'ORD-C4-NEW')
            ->assertJsonPath('compare_rows.rows.1.primary_label', 'ORD-C3')
            ->assertJsonPath('compare_rows.rows.2.primary_label', 'ORD-C2');
        $this->assertCount(1, $fake->recordedQueries());

        // Delete until only 1 row remains -> cached rule still evaluates live and returns 422 ai_compare_insufficient_rows!
        $o1->delete();
        $o2->delete();
        $o3->delete();

        $third = $this->postJson('/cmp-cached/ai/query', ['prompt' => 'Compare top 3 pending'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_compare_insufficient_rows')
            ->assertJsonPath('matched_count', 1)
            ->assertJsonPath('min_rows', 2);
        $this->assertCount(1, $fake->recordedQueries());

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'compare_rows' && ! $e->cacheHit && $e->status === 'ok');
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'compare_rows' && $e->cacheHit && $e->status === 'ok');
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'compare_rows' && $e->cacheHit && $e->status === 'empty');

        // Public embed MUST clear compare_rows capabilities and ai endpoints.
        $signedUrl = CachedCompareOrdersTable::signedEmbedUrl();
        $this->getJson($signedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_compare_rows', false)
            ->assertJsonPath('endpoints.ai_query', null);

        // Policy & authorization denial matrix.
        Route::table('/cmp-policy', PolicyCompareOrdersTable::class)->name('cmp.policy');
        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $analyst = new GenericUser(['id' => 2, 'role' => 'analyst']);

        $this->actingAs($viewer)->getJson('/cmp-policy')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compare_rows', false)
            ->assertJsonPath('endpoints.ai_query', null);

        $this->actingAs($viewer)->postJson('/cmp-policy/ai/query', ['prompt' => 'Compare 2'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-P1', 'status' => 'pending', 'amount_cents' => 100]);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-P2', 'status' => 'pending', 'amount_cents' => 200]);

        $fake->respondWithQuery(['compare_rows' => ['limit' => 2], 'explanation' => 'Policy allowed comparison.']);
        $this->actingAs($analyst)->postJson('/cmp-policy/ai/query', ['prompt' => 'Compare 2'])
            ->assertOk()
            ->assertJsonPath('compare_rows.status', 'ready');

        // Action-level and AiConfig::authorizeCompareRows(false) fail closed.
        Route::table('/cmp-action-denied', ActionDeniedCompareTable::class)->name('cmp.action_denied');
        Route::table('/cmp-dual-action-denied', DualActionDeniedCompareTable::class)->name('cmp.dual_action_denied');
        Route::table('/cmp-callback-denied', CallbackDeniedCompareTable::class)->name('cmp.callback_denied');

        $this->postJson('/cmp-action-denied/ai/query', ['prompt' => 'Compare 2'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'compare_rows' => ['limit' => 2],
            'explanation' => 'Filtered pending orders.',
        ]);
        $dualRes = $this->postJson('/cmp-dual-action-denied/ai/query', ['prompt' => 'Filter pending and compare 2'])
            ->assertOk();
        $this->assertNull($dualRes->json('compare_rows'));
        $this->assertContains('compare_rows', $dualRes->json('dropped_fields'));

        $this->postJson('/cmp-callback-denied/ai/query', ['prompt' => 'Compare 2'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Scoped sub-table endpoint: POST {uri}/scoped/{scope}/ai/query.
        $parentOrder = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-PARENT', 'status' => 'pending', 'amount_cents' => 500]);
        $parentOrder->items()->createMany([
            ['sku' => 'SKU-A', 'qty' => 2],
            ['sku' => 'SKU-B', 'qty' => 5],
        ]);
        $siblingOrder = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-SIBLING', 'status' => 'pending', 'amount_cents' => 600]);
        $siblingOrder->items()->create(['sku' => 'SKU-LEAK', 'qty' => 99]);

        Route::table('/cmp-parent', ParentCompareOrdersTable::class)->name('cmp.parent');
        $parentPayload = $this->getJson('/cmp-parent')->assertOk();
        $parentRows = $parentPayload->json('data');
        $targetRow = collect($parentRows)->firstWhere('cells.order_number', 'ORD-PARENT');
        $this->assertNotNull($targetRow);
        $detail = $this->getJson('/cmp-parent/row/'.$targetRow['_key'].'/details')->assertOk();
        $subQueryEndpoint = (string) $detail->json('sub_tables.items.endpoints.ai_query');
        $this->assertStringContainsString('/scoped/', $subQueryEndpoint);

        $fake->respondWithQuery(['compare_rows' => ['limit' => 4], 'explanation' => 'Compare child items.']);
        $subRes = $this->postJson($subQueryEndpoint, ['prompt' => 'Compare all items'])->assertOk();
        $subRes->assertJsonCount(2, 'compare_rows.rows');
        $this->assertNotContains('SKU-LEAK', array_column($subRes->json('compare_rows.rows'), 'primary_label'));

        // Octane multi-request tenant isolation in same application container lifecycle.
        Route::table('/cmp-octane-tenant-orders', TenantCompareOrdersTable::class)->name('cmp.octane_tenant_orders');
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TB-1', 'status' => 'pending', 'amount_cents' => 111]);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TB-2', 'status' => 'pending', 'amount_cents' => 222]);

        $actorA = new GenericUser(['id' => 10, 'team_id' => $teamA->id]);
        $actorB = new GenericUser(['id' => 20, 'team_id' => $teamB->id]);
        $fake->respondWithQuery(['compare_rows' => ['limit' => 2], 'explanation' => 'Compare tenant orders.']);

        $resA = $this->actingAs($actorA)->postJson('/cmp-octane-tenant-orders/ai/query', ['prompt' => 'Compare 2'])->assertOk();
        $resB = $this->actingAs($actorB)->postJson('/cmp-octane-tenant-orders/ai/query', ['prompt' => 'Compare 2'])->assertOk();

        $labelsA = array_column($resA->json('compare_rows.rows'), 'primary_label');
        $labelsB = array_column($resB->json('compare_rows.rows'), 'primary_label');
        $this->assertEmpty(array_intersect($labelsA, $labelsB));
        $this->assertContains('ORD-TB-1', $labelsB);
    }
}

final class QueryEnabledCompareActionDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()];
    }
}

final class CompareAiWithoutActionOrConfigTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->compareRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class GroupedCompareActionAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->compareRows(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            ActionGroup::ellipsis('more', [
                CompareRowsAction::make()->minRows(2)->maxRows(3)->highlightDifferencesOnly(true)->columns(['order_number', 'status']),
            ]),
        ];
    }
}

final class ConfigAllowComparisonOnlyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowComparison(true, minRows: 2, maxRows: 4)
            ->ai(AiConfig::make()->query(true)->compareRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class CompareOnlyModeOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->compareRows(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()];
    }
}

final class TenantCompareOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $teamId = (int) ($context->request->user()?->team_id ?? 0);
        $query->where('team_id', $teamId);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number']);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->compareRows(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->sortable()->inCents(),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()->minRows(2)->maxRows(4)];
    }
}

final class CachedCompareOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(AiConfig::make()->query(false)->compareRows(true)->cacheTtlSeconds(300));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->sortable()->inCents(),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()->minRows(2)->maxRows(4)];
    }
}

final class ComparePolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiCompareRows(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class PolicyCompareOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(ComparePolicy::class)
            ->ai(AiConfig::make()->query(false)->compareRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()];
    }
}

final class ScopedCompareItemsTable extends AbstractTable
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
        $config->ai(AiConfig::make()->query(false)->compareRows(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()->minRows(2)->maxRows(4)];
    }
}

final class ParentCompareOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', ScopedCompareItemsTable::class);
        });
    }
}

final class HardCappedCompareTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->compareRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()->maxRows(99)];
    }
}

final class ActionDeniedCompareTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->compareRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()->authorize(false)];
    }
}

final class DualActionDeniedCompareTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->compareRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()->authorize(false)];
    }
}

final class CallbackDeniedCompareTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->compareRows(true)->authorizeCompareRows(false));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [CompareRowsAction::make()];
    }
}
