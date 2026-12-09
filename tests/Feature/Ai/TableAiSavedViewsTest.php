<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\TableAiDriver;
use Tabula\Details\RowDetail;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;
use Tabula\Views\SavedViewData;

final class TableAiSavedViewsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        AiSchemaSanitizer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();
    }

    public function test_five_layer_opt_in_gating_and_public_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 1500]);

        Route::table('/sv-query-only', QueryOnlyNoSavedViewsTable::class)->name('sv.query_only');
        Route::table('/sv-disabled-views', AiSavedViewsWithDisabledViewsTable::class)->name('sv.disabled_views');
        Route::table('/sv-null-pref', AiSavedViewsWithNullPrefDriverTable::class)->name('sv.null_pref');
        Route::table('/sv-db', DatabaseAiSavedViewsTable::class)->name('sv.db');
        Route::table('/sv-session', SessionAiSavedViewsTable::class)->name('sv.session');
        Route::table('/sv-client', ClientAiSavedViewsTable::class)->name('sv.client');

        $fake = Tabula::fakeAi();
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Paid View',
            statePatch: ['filters' => ['status' => 'paid']],
            explanation: 'Created Paid View.',
        ));

        // Layer 2: ai(true) without savedViews(true) -> false/null on GET and 404 on POST.
        $this->getJson('/sv-query-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_saved_views', false)
            ->assertJsonPath('schema.ai.saved_views', false)
            ->assertJsonPath('endpoints.ai_saved_views', null);

        $this->postJson('/sv-query-only/ai/saved-views', ['prompt' => 'save paid'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Layer 3a: allowSavedViews(false) -> 404.
        $this->getJson('/sv-disabled-views')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_saved_views', false)
            ->assertJsonPath('endpoints.ai_saved_views', null);

        $this->postJson('/sv-disabled-views/ai/saved-views', ['prompt' => 'save paid'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Layer 3b: preferenceDriver('null') -> 404.
        $this->getJson('/sv-null-pref')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_saved_views', false)
            ->assertJsonPath('endpoints.ai_saved_views', null);

        $this->postJson('/sv-null-pref/ai/saved-views', ['prompt' => 'save paid'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Layer 4: preferenceDriver('database') blocks guests (false/null on GET, 403 on POST) and allows auth users.
        $this->getJson('/sv-db')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_saved_views', false)
            ->assertJsonPath('endpoints.ai_saved_views', null);

        $this->postJson('/sv-db/ai/saved-views', ['prompt' => 'save paid'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $user = new GenericUser(['id' => 10, 'role' => 'analyst']);

        $this->actingAs($user)
            ->getJson('/sv-db')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_saved_views', true)
            ->assertJsonPath('schema.ai.saved_views', true)
            ->assertJsonPath('endpoints.ai_saved_views', '/sv-db/ai/saved-views');

        $this->actingAs($user)
            ->postJson('/sv-db/ai/saved-views', ['prompt' => 'save paid'])
            ->assertOk()
            ->assertJsonPath('operation', 'create')
            ->assertJsonPath('name', 'Paid View');

        // Session and client preference drivers allow guests when configured.
        $this->postJson('/sv-session/ai/saved-views', ['prompt' => 'save paid'])
            ->assertOk()
            ->assertJsonPath('name', 'Paid View');

        $this->postJson('/sv-client/ai/saved-views', [
            'prompt' => 'save paid',
            'client_views' => [
                ['id' => 'client_1', 'name' => 'Existing Client View', 'group' => 'Ops'],
            ],
        ])->assertOk()->assertJsonPath('name', 'Paid View');

        // Public embed strips schema.ai, capabilities.ai_saved_views, and endpoints.ai_saved_views.
        $embed = $this->actingAs($user)->getJson(DatabaseAiSavedViewsTable::signedEmbedUrl())->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_saved_views', false)
            ->assertJsonPath('endpoints.ai_saved_views', null);
    }

    public function test_backwards_compatibility_with_custom_driver_and_route_options(): void
    {
        Route::table('/sv-without-ai', DatabaseAiSavedViewsTable::class)->name('sv.without_ai')->withoutAi();
        Route::table('/sv-only-sv', DatabaseAiSavedViewsTable::class)->name('sv.only_sv')->only(['get', 'ai.saved_views']);
        Route::table('/sv-routes', DatabaseAiSavedViewsTable::class)->name('sv.routes');

        $this->assertFalse(Route::has('sv.without_ai.ai.saved_views'));
        $this->assertFalse(Route::has('sv.without_ai.scoped.ai.saved_views'));
        $this->assertTrue(Route::has('sv.only_sv.ai.saved_views'));
        $this->assertFalse(Route::has('sv.only_sv.ai.query'));

        $user = new GenericUser(['id' => 11, 'role' => 'analyst']);

        // Contract mismatch -> 409.
        $this->actingAs($user)
            ->postJson('/sv-routes/ai/saved-views', ['prompt' => 'save paid'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        // Default NullAiDriver -> 503.
        $this->actingAs($user)
            ->postJson('/sv-routes/ai/saved-views', ['prompt' => 'save paid'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'null');

        // Custom TableAiDriver NOT implementing SupportsAiSavedViews -> /ai/query works (200), /ai/saved-views returns 503.
        $legacyDriver = new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(['filters' => ['status' => 'paid']], 'Legacy query ok');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('Legacy summary', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        };

        Tabula::extendAiDriver('legacy', static fn (): TableAiDriver => $legacyDriver);
        config()->set('tabula.ai.driver', 'legacy');

        $this->actingAs($user)
            ->postJson('/sv-routes/ai/query', ['prompt' => 'paid'])
            ->assertOk()
            ->assertJsonPath('patch.filters.status', 'paid');

        $this->actingAs($user)
            ->postJson('/sv-routes/ai/saved-views', ['prompt' => 'save paid'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'legacy')
            ->assertJsonPath('reason', 'unsupported_capability');
    }

    public function test_zero_direct_persistence_and_proposal_to_set_round_trip(): void
    {
        Route::table('/sv-roundtrip', DatabaseAiSavedViewsTable::class)->name('sv.roundtrip');
        $fake = Tabula::fakeAi();
        $user = new GenericUser(['id' => 42, 'role' => 'analyst']);

        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Q4 Paid USD',
            group: 'Finance',
            statePatch: [
                'filters' => ['status' => 'paid', 'currency' => 'USD'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                'per_page' => 25,
            ],
            uiPatch: [],
            explanation: 'Creates Q4 Paid USD view.',
            confidence: 0.95,
            usage: new AiTokenUsage(100, 40, 140),
        ));

        $proposalRes = $this->actingAs($user)->postJson('/sv-roundtrip/ai/saved-views', [
            'prompt' => 'Save Q4 Paid USD in Finance',
            'state' => ['filters' => [], 'search' => '', 'per_page' => 10, 'mode' => 'table'],
            'ui_state' => [
                'columns' => [
                    'visible' => ['order_number', 'amount_cents', 'internal_secret'],
                    'order' => ['order_number', 'amount_cents', 'internal_secret'],
                    'pinned' => ['left' => [], 'right' => []],
                ],
            ],
        ])->assertOk();

        // Empty ui_patch serializes strictly as JSON object {}.
        $this->assertStringContainsString('"ui_patch":{}', (string) $proposalRes->getContent());

        // Zero direct persistence in tabula_saved_views!
        $this->assertSame(0, DB::table('tabula_saved_views')->count());
        $fake->assertNoSensitiveColumnInSavedViewContext('internal_secret');

        // Human confirms via canonical POST /set (operation: save_view).
        $saved = $this->actingAs($user)->postJson('/sv-roundtrip/set', [
            'operation' => 'save_view',
            'name' => $proposalRes->json('name'),
            'group' => $proposalRes->json('group'),
            'is_default' => $proposalRes->json('is_default'),
            'is_pinned' => $proposalRes->json('is_pinned'),
            'state' => $proposalRes->json('proposed_state'),
        ], ['Idempotency-Key' => 'sv-ai-create-1'])->assertStatus(201);

        $viewId = (string) $saved->json('view.id');
        $this->assertSame(1, DB::table('tabula_saved_views')->count());
        $this->assertSame('Q4 Paid USD', $saved->json('view.name'));
        $this->assertSame('paid', $saved->json('view.state.filters.status'));

        // Propose update to existing view -> still zero DB mutations until confirmed via POST /set (update_view).
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $viewId,
            statePatch: ['filters' => ['currency' => 'EUR']],
            uiPatch: ['columns' => ['pinned' => ['left' => ['order_number'], 'right' => []]]],
            explanation: 'Updates Q4 Paid USD to EUR.',
        ));

        $updateProposal = $this->actingAs($user)->postJson('/sv-roundtrip/ai/saved-views', [
            'prompt' => 'Switch my current view to EUR and pin order number',
            'active_view_id' => $viewId,
        ])->assertOk();

        $updateProposal->assertJsonPath('operation', 'update')
            ->assertJsonPath('target_view_id', $viewId)
            ->assertJsonPath('proposed_state.filters.status', 'paid')
            ->assertJsonPath('proposed_state.filters.currency', 'EUR')
            ->assertJsonPath('proposed_state.columns.pinned.left.0', 'order_number');

        // Still unchanged in DB prior to confirmation.
        $dbRow = DB::table('tabula_saved_views')->where('id', $viewId)->first();
        $this->assertStringContainsString('"USD"', (string) $dbRow->state);

        // Confirm update via canonical POST /set (update_view).
        $this->actingAs($user)->postJson('/sv-roundtrip/set', [
            'operation' => 'update_view',
            'view_id' => $viewId,
            'name' => $updateProposal->json('name'),
            'group' => $updateProposal->json('group'),
            'state' => $updateProposal->json('proposed_state'),
        ], ['Idempotency-Key' => 'sv-ai-update-1'])
            ->assertOk()
            ->assertJsonPath('view.state.filters.currency', 'EUR');
    }

    public function test_quota_fail_fast_before_driver_call_and_locked_view_copy_over_http(): void
    {
        config()->set('tabula.preferences.max_views_per_user_per_table', 2);

        Route::table('/sv-quota', DatabaseAiSavedViewsTable::class)->name('sv.quota');
        $fake = Tabula::fakeAi();
        $user = new GenericUser(['id' => 50, 'role' => 'analyst']);
        $admin = new GenericUser(['id' => 1, 'role' => 'admin']);

        $store = new DatabasePreferenceStore;
        $userReq = Request::create('/sv-quota');
        $userReq->setUserResolver(static fn (): GenericUser => $user);
        $adminReq = Request::create('/sv-quota');
        $adminReq->setUserResolver(static fn (): GenericUser => $admin);

        $tableName = (new DatabaseAiSavedViewsTable)->name();

        // User owns 2 locked views while lacking manageLockedViews -> 0 editable views -> fail-fast BEFORE driver invocation!
        $store->createView($userReq, $tableName, new SavedViewData(id: '', name: 'Locked 1', isShared: true, isLocked: true));
        $store->createView($userReq, $tableName, new SavedViewData(id: '', name: 'Locked 2', isShared: true, isLocked: true));

        $this->actingAs($user)->postJson('/sv-quota/ai/saved-views', [
            'prompt' => 'Create new view',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_view_quota_exceeded')
            ->assertJsonPath('quota.used', 2)
            ->assertJsonPath('quota.max', 2);

        $fake->assertSavedViewProposed(0);

        // Now give user 1 editable view (total owned = 2) -> update succeeds, create returns 422 after driver response.
        DB::table('tabula_saved_views')->where('name', 'Locked 2')->delete();
        $editable = $store->createView($userReq, $tableName, new SavedViewData(id: '', name: 'My Editable', state: ['filters' => ['status' => 'pending']]));

        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $editable->id,
            statePatch: ['filters' => ['currency' => 'EUR']],
        ));

        $this->actingAs($user)->postJson('/sv-quota/ai/saved-views', [
            'prompt' => 'Update my editable view',
            'active_view_id' => $editable->id,
        ])
            ->assertOk()
            ->assertJsonPath('operation', 'update')
            ->assertJsonPath('target_view_id', $editable->id);

        $fake->assertSavedViewProposed(1);

        // Locked view owned by admin under quota limit -> converted to duplicate-to-personal.
        config()->set('tabula.preferences.max_views_per_user_per_table', 10);
        $adminLocked = $store->createView($adminReq, $tableName, new SavedViewData(
            id: '',
            name: 'Finance Baseline',
            group: 'Finance',
            isShared: true,
            isLocked: true,
            state: ['filters' => ['status' => 'pending']],
        ));

        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $adminLocked->id,
            statePatch: ['filters' => ['currency' => 'EUR']],
            explanation: 'Duplicates locked Finance Baseline with EUR.',
        ));

        $this->actingAs($user)->postJson('/sv-quota/ai/saved-views', [
            'prompt' => 'Update Finance Baseline to filter by EUR',
            'active_view_id' => $adminLocked->id,
        ])
            ->assertOk()
            ->assertJsonPath('operation', 'create')
            ->assertJsonPath('converted_from_update', true)
            ->assertJsonPath('blocked_target.view_id', $adminLocked->id)
            ->assertJsonPath('blocked_target.reason', 'locked')
            ->assertJsonPath('duplicate_source_view_id', $adminLocked->id)
            ->assertJsonPath('is_shared', false)
            ->assertJsonPath('is_locked', false);
    }

    public function test_prototype_pollution_tenant_isolation_rate_limiting_caching_scoped_route_and_events(): void
    {
        Event::fake([TableAiQueryExecuted::class]);

        Route::table('/sv-sec', CachedLimitedSavedViewsTable::class)->name('sv.sec');
        Route::table('/sv-parent', ParentSavedViewsSubTable::class)->name('sv.parent');

        $fake = Tabula::fakeAi();
        $userA = new GenericUser(['id' => 101, 'role' => 'analyst']);
        $userB = new GenericUser(['id' => 202, 'role' => 'analyst']);

        // Prototype pollution key -> 422 validation_failed.
        $this->actingAs($userA)->postJson('/sv-sec/ai/saved-views', [
            'prompt' => 'Save view',
            'state' => ['__proto__' => ['x' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        // Control-bytes-only & too-long prompt -> 422 validation_failed.
        $this->actingAs($userA)->postJson('/sv-sec/ai/saved-views', [
            'prompt' => "\x00\x01  ",
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        // User A creates a private view; User B cannot see it or target it.
        $store = new DatabasePreferenceStore;
        $reqA = Request::create('/sv-sec');
        $reqA->setUserResolver(static fn (): GenericUser => $userA);
        $privateA = $store->createView($reqA, (new CachedLimitedSavedViewsTable)->name(), new SavedViewData(id: '', name: 'User A Secret View', state: ['filters' => ['status' => 'paid']]));

        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $privateA->id,
            name: 'Fallback Copy',
            statePatch: ['filters' => ['status' => 'pending']],
        ));

        $bRes = $this->actingAs($userB)->postJson('/sv-sec/ai/saved-views', [
            'prompt' => 'Update secret view',
            'active_view_id' => $privateA->id,
        ])->assertOk();

        $bRes->assertJsonPath('operation', 'create');
        $this->assertContains('target_view_id', $bRes->json('dropped_fields'));
        $lastReqB = $fake->lastSavedViewRequest();
        $this->assertNotNull($lastReqB);
        $this->assertNull($lastReqB->viewContext->activeViewId);
        $this->assertSame([], $lastReqB->viewContext->existingViews);

        // Caching: identical second call by User B returns cached: true with only 1 driver invocation for that prompt.
        $fake->assertSavedViewProposed(1);
        $bCached = $this->actingAs($userB)->postJson('/sv-sec/ai/saved-views', [
            'prompt' => 'Update secret view',
            'active_view_id' => $privateA->id,
        ])->assertOk();
        $bCached->assertJsonPath('cached', true);
        $fake->assertSavedViewProposed(1);

        // Daily limit (2) enforces 429 with Retry-After on User B's next uncached requests.
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(operation: 'create', name: 'Second', statePatch: ['filters' => ['status' => 'paid']]));
        $this->actingAs($userB)->postJson('/sv-sec/ai/saved-views', ['prompt' => 'Second prompt'])->assertOk();
        $this->actingAs($userB)->postJson('/sv-sec/ai/saved-views', ['prompt' => 'Third prompt'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertHeader('Retry-After');

        // Scoped sub-table route works end-to-end.
        $order = Order::create(['order_number' => 'ORD-SC1', 'status' => 'paid', 'amount_cents' => 3000]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-1', 'qty' => 2]);

        $parentRes = $this->actingAs($userA)->getJson('/sv-parent')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');
        $detailRes = $this->actingAs($userA)->getJson("/sv-parent/row/{$rowKey}/details")->assertOk();
        $subEndpoint = $detailRes->json('sub_tables.items.endpoints.ai_saved_views');
        $this->assertIsString($subEndpoint);
        $this->assertStringContainsString('/scoped/', $subEndpoint);

        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'High Qty Items',
            statePatch: ['search' => 'SKU-1'],
        ));
        $this->actingAs($userA)->postJson($subEndpoint, ['prompt' => 'Save SKU-1 items view'])
            ->assertOk()
            ->assertJsonPath('name', 'High Qty Items');

        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'saved_views' && $event->status === 'ok';
        });
    }
}

final class QueryOnlyNoSavedViewsTable extends AbstractTable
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
}

final class AiSavedViewsWithDisabledViewsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(false)
            ->ai(AiConfig::make()->savedViews(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class AiSavedViewsWithNullPrefDriverTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('null')
            ->allowSavedViews(true)
            ->ai(AiConfig::make()->savedViews(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class DatabaseAiSavedViewsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->preferenceDriver('database')
            ->allowSavedViews(true, allowShared: true)
            ->manageLockedViews(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')
            ->perPageOptions([10, 25, 50])
            ->ai(AiConfig::make()->query(true)->savedViews(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            MoneyColumn::make('amount_cents')->sortable(),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('paid_orders', 'Paid Orders')->filters(['status' => 'paid']),
        ];
    }
}

final class SessionAiSavedViewsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('session')
            ->allowSavedViews(true)
            ->ai(AiConfig::make()->savedViews(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class ClientAiSavedViewsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('client')
            ->allowSavedViews(true)
            ->ai(AiConfig::make()->savedViews(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class CachedLimitedSavedViewsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->ai(
                AiConfig::make()
                    ->savedViews(true)
                    ->savedViewCacheTtlSeconds(60)
                    ->dailyLimit(2)
                    ->maxPromptLength(200),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])];
    }
}

final class SubOrderItemsSavedViewTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['sku']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->ai(AiConfig::make()->savedViews(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            TextColumn::make('qty'),
        ];
    }
}

final class ParentSavedViewsSubTable extends AbstractTable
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
            $detail->subTable('items', SubOrderItemsSavedViewTable::class);
        });
    }
}
