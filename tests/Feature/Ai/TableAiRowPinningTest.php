<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiRowPinningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_opt_in_dual_gate_schema_capabilities_and_public_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 1000]);

        Route::table('/orders-default-ai', DefaultAiNoPinTable::class)->name('orders.default_no_pin');
        Route::table('/orders-missing-table-pin', AiPinWithoutTablePinTable::class)->name('orders.missing_table_pin');
        Route::table('/orders-dual-pin', DualOptInPinOrdersTable::class)->name('orders.dual_pin');

        // 1) Default AiConfig (pinRows = false) -> ai_pin_rows = false.
        $this->getJson('/orders-default-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', false)
            ->assertJsonPath('schema.ai.pin_rows', false)
            ->assertJsonPath('schema.ai.pin_rows_max', 0);

        // 2) AiConfig::pinRows(true) WITHOUT TableConfig::allowRowPinning() -> fail-closed!
        $this->getJson('/orders-missing-table-pin')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.row_pinning', false)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', false)
            ->assertJsonPath('schema.ai.pin_rows', false)
            ->assertJsonPath('schema.ai.pin_rows_max', 0);

        // 3) Both allowRowPinning() and ai->pinRows(true, maxRows: 8) enabled.
        $this->getJson('/orders-dual-pin')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.row_pinning', true)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', true)
            ->assertJsonPath('schema.ai.pin_rows', true)
            ->assertJsonPath('schema.ai.pin_rows_max', 8)
            ->assertJsonPath('endpoints.ai_query', '/orders-dual-pin/ai/query');

        // 4) Public embed MUST force capabilities.ai_pin_rows = false, schema.ai = null, endpoints.ai_query = null.
        Tabula::fakeAi();
        $signedUrl = DualOptInPinOrdersTable::signedEmbedUrl();

        $this->getJson($signedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', false)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('endpoints.ai_query', null);

        // 5) Missing allowRowPinning() with query(false)->pinRows(true) fails closed with 404.
        Route::table('/orders-fail-closed-pin', FailClosedPinOnlyTable::class)->name('orders.fail_closed_pin');
        $this->getJson('/orders-fail-closed-pin')
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', false)
            ->assertJsonPath('endpoints.ai_query', null);
        $this->postJson('/orders-fail-closed-pin/ai/query', ['prompt' => 'Pin paid'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_pin_only_table_exposes_endpoint_drops_proposed_state_and_resolves_row_pinning(): void
    {
        Event::fake([TableAiQueryExecuted::class]);
        Order::create(['order_number' => 'ORD-P1', 'status' => 'pending', 'amount_cents' => 8500, 'internal_secret' => 'SECRET-1']);
        Order::create(['order_number' => 'ORD-P2', 'status' => 'paid', 'amount_cents' => 1200, 'internal_secret' => 'SECRET-2']);

        Route::table('/orders-pin-only', PinOnlyOrdersTable::class)->name('orders.pin_only');
        $fake = Tabula::fakeAi();

        $this->getJson('/orders-pin-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', true)
            ->assertJsonPath('schema.ai.query', false)
            ->assertJsonPath('schema.ai.pin_rows', true)
            ->assertJsonPath('schema.ai.pin_rows_max', 5)
            ->assertJsonPath('endpoints.ai_query', '/orders-pin-only/ai/query');

        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'row_pinning' => [
                'unpin' => false,
                'position' => 'top',
                'limit' => 5,
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            'explanation' => 'Pin pending orders.',
        ]);

        $res = $this->postJson('/orders-pin-only/ai/query', [
            'prompt' => 'Pin pending orders to top',
        ])->assertOk();

        $res->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips', [])
            ->assertJsonPath('row_pinning.action', 'pin')
            ->assertJsonPath('row_pinning.position', 'top')
            ->assertJsonPath('row_pinning.matched_count', 1)
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-P1');

        $this->assertContains('filters', $res->json('dropped_fields'));
        $fake->assertNoRowKeysOrPiiSent();

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $event): bool => $event->capability === 'pin_rows' && $event->status === 'ok',
        );
    }

    public function test_end_to_end_compound_pinning_zero_pii_egress_and_pinned_rows_dos_cap(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-101', 'status' => 'pending', 'amount_cents' => 9000, 'internal_secret' => 'PII-SECRET-1']);
        Order::create(['order_number' => 'ORD-102', 'status' => 'pending', 'amount_cents' => 4000, 'internal_secret' => 'PII-SECRET-2']);
        Order::create(['order_number' => 'ORD-103', 'status' => 'paid', 'amount_cents' => 9500, 'internal_secret' => 'PII-SECRET-3']);

        Route::table('/orders-e2e-pin', DualOptInPinOrdersTable::class)->name('orders.e2e_pin');
        $fake = Tabula::fakeAi();

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $table = new DualOptInPinOrdersTable;
        $config = $table->resolveConfig();
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $tok1 = $encoder->encode($o1->id, $encoders->tableScope($table), $encoders->routeScope($table), null);

        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered to pending and pinned highest value to bottom.',
            proposedRowPinning: [
                'unpin' => false,
                'position' => 'bottom',
                'limit' => 2,
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
        ));

        $res = $this->postJson('/orders-e2e-pin/ai/query', [
            'prompt' => 'Filter pending and pin top 2 largest to bottom',
            'pinned_rows' => [
                'top' => [$tok1],
                'bottom' => [],
            ],
        ])->assertOk();

        $res->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('row_pinning.action', 'pin')
            ->assertJsonPath('row_pinning.position', 'bottom')
            ->assertJsonPath('row_pinning.matched_count', 2)
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-101')
            ->assertJsonPath('row_pinning.rows.0.current_pin', 'top')
            ->assertJsonPath('row_pinning.rows.1.primary_label', 'ORD-102')
            ->assertJsonPath('row_pinning.rows.1.current_pin', null);

        // Verify zero PII or tb1_ tokens reached the LLM driver (only integer count!).
        $fake->assertNoRowKeysOrPiiSent();
        $lastRequest = $fake->lastQueryRequest();
        $this->assertNotNull($lastRequest);
        $this->assertSame(1, $lastRequest->pinnedTopCount);
        $this->assertSame(0, $lastRequest->pinnedBottomCount);

        // Verify > 50 pinned_rows items rejected with 422 validation_failed.
        $tooMany = array_fill(0, 51, $tok1);
        $this->postJson('/orders-e2e-pin/ai/query', [
            'prompt' => 'Unpin',
            'pinned_rows' => ['top' => $tooMany, 'bottom' => []],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }

    public function test_cache_hit_caches_rule_only_and_re_resolves_live_database_rows(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-LIVE-1', 'status' => 'pending', 'amount_cents' => 3000]);
        $o2 = Order::create(['order_number' => 'ORD-LIVE-2', 'status' => 'pending', 'amount_cents' => 5000]);

        Route::table('/orders-cache-pin', DualOptInPinOrdersTable::class)->name('orders.cache_pin');
        $fake = Tabula::fakeAi();

        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_pinning' => [
                'position' => 'top',
                'limit' => 2,
                'filter_state' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            'explanation' => 'Pin top 2 pending orders.',
        ]);

        // Call 1 (cache miss)
        $first = $this->postJson('/orders-cache-pin/ai/query', [
            'prompt' => 'Pin top 2 pending orders',
        ])->assertOk();

        $first->assertJsonPath('cached', false)
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-LIVE-2')
            ->assertJsonPath('row_pinning.rows.1.primary_label', 'ORD-LIVE-1');

        $this->assertCount(1, $fake->recordedQueries());

        // Insert a brand-new higher-value pending order between calls.
        Order::create(['order_number' => 'ORD-LIVE-3', 'status' => 'pending', 'amount_cents' => 99000]);

        // Call 2 (cache hit on rule, LIVE resolution on DB, zero COUNT(*) queries)
        DB::enableQueryLog();
        DB::flushQueryLog();
        $second = $this->postJson('/orders-cache-pin/ai/query', [
            'prompt' => 'Pin top 2 pending orders',
        ])->assertOk();
        $hitQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($hitQueries as $entry) {
            $this->assertStringNotContainsString('count(', strtolower((string) ($entry['query'] ?? '')));
        }

        $second->assertJsonPath('cached', true)
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-LIVE-3')
            ->assertJsonPath('row_pinning.rows.1.primary_label', 'ORD-LIVE-2');

        // LLM driver was still called only ONCE!
        $this->assertCount(1, $fake->recordedQueries());
        $this->assertSame($o2->order_number, $first->json('row_pinning.rows.0.primary_label'));
        $this->assertSame($o1->order_number, $first->json('row_pinning.rows.1.primary_label'));
    }

    public function test_authorization_and_policy_ai_pin_rows_enforcement(): void
    {
        Order::create(['order_number' => 'ORD-AUTH', 'status' => 'paid', 'amount_cents' => 500]);

        Route::table('/orders-policy-pin-only', PolicyPinOnlyOrdersTable::class)->name('orders.policy_pin_only');
        Route::table('/orders-policy-query-and-pin', PolicyQueryAndPinOrdersTable::class)->name('orders.policy_query_and_pin');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'row_pinning' => [
                'position' => 'top',
                'limit' => 3,
                'filter_state' => ['status' => 'paid'],
            ],
            'explanation' => 'Paid orders.',
        ]);

        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $pinner = new GenericUser(['id' => 2, 'role' => 'pinner']);

        // Viewer denied aiPinRows by policy on pin-only table -> 403 unauthorized.
        $this->actingAs($viewer)
            ->getJson('/orders-policy-pin-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_pin_rows', false)
            ->assertJsonPath('endpoints.ai_query', null);

        $this->actingAs($viewer)
            ->postJson('/orders-policy-pin-only/ai/query', ['prompt' => 'Pin paid'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Pinner authorized by aiPinRows policy -> 200 OK.
        $this->actingAs($pinner)
            ->getJson('/orders-policy-pin-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_pin_rows', true)
            ->assertJsonPath('endpoints.ai_query', '/orders-policy-pin-only/ai/query');

        $this->actingAs($pinner)
            ->postJson('/orders-policy-pin-only/ai/query', ['prompt' => 'Pin paid'])
            ->assertOk()
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-AUTH');

        // On query + pinRows table where authorizePinRows is false, query succeeds while row_pinning is stripped.
        $stripped = $this->actingAs($viewer)
            ->postJson('/orders-policy-query-and-pin/ai/query', ['prompt' => 'Paid'])
            ->assertOk();

        $stripped->assertJsonPath('patch.filters.status', 'paid')
            ->assertJsonPath('row_pinning', null);
        $this->assertContains('row_pinning', $stripped->json('dropped_fields'));
    }

    public function test_octane_request_isolation_and_tenant_unpin_safety(): void
    {
        config()->set('tabula.security.bind_row_keys_to_user', true);

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $orderA = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-ALPHA', 'status' => 'paid', 'amount_cents' => 4200]);
        $orderB = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-BETA', 'status' => 'paid', 'amount_cents' => 7700]);

        Route::table('/orders-tenant-pin', TenantScopedPinOrdersTable::class)->name('orders.tenant_pin');
        $fake = Tabula::fakeAi();

        $userA = new GenericUser(['id' => 101, 'team_id' => $teamA->id]);
        $userB = new GenericUser(['id' => 202, 'team_id' => $teamB->id]);

        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_pinning' => [
                'position' => 'top',
                'limit' => 5,
                'filter_state' => ['status' => 'paid'],
            ],
            'explanation' => 'Pin paid tenant orders.',
        ]);

        $resA = $this->actingAs($userA)
            ->postJson('/orders-tenant-pin/ai/query', ['prompt' => 'Pin paid'])
            ->assertOk();
        $resB = $this->actingAs($userB)
            ->postJson('/orders-tenant-pin/ai/query', ['prompt' => 'Pin paid'])
            ->assertOk();

        $resA->assertJsonPath('row_pinning.matched_count', 1)
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-ALPHA');
        $resB->assertJsonPath('row_pinning.matched_count', 1)
            ->assertJsonPath('row_pinning.rows.0.primary_label', 'ORD-BETA');

        $tokenA = (string) $resA->json('row_pinning.rows.0.key');
        $tokenB = (string) $resB->json('row_pinning.rows.0.key');
        $this->assertNotSame($tokenA, $tokenB);

        // User A attempting to unpin with User B's token + forged token gets 0 matches, zero 500s, zero leakage!
        $fake->respondWithQuery([
            'proposed_state' => [],
            'row_pinning' => [
                'unpin' => true,
                'unpin_all' => true,
            ],
            'explanation' => 'Unpin all.',
        ]);

        $unpinLeakCheck = $this->actingAs($userA)
            ->postJson('/orders-tenant-pin/ai/query', [
                'prompt' => 'Unpin everything',
                'pinned_rows' => [
                    'top' => [$tokenB, 'tb1_forged_token_abc'],
                    'bottom' => [],
                ],
            ])
            ->assertOk();

        $unpinLeakCheck->assertJsonPath('row_pinning.matched_count', 0)
            ->assertJsonPath('row_pinning.rows', []);
        $this->assertStringNotContainsString((string) $orderB->order_number, (string) $unpinLeakCheck->getContent());
        $this->assertNotNull($orderA->id);
    }
}

final class DefaultAiNoPinTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->allowRowPinning()->ai(AiConfig::make()->query(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class AiPinWithoutTablePinTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        // Deliberately omits ->allowRowPinning()
        $config->ai(AiConfig::make()->query(true)->pinRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class FailClosedPinOnlyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(false)->pinRows(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class DualOptInPinOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowPinning()
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->pinRows(true, maxRows: 8)
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->sortable(),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class PinOnlyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowPinning()
            ->ai(
                AiConfig::make()
                    ->query(false)
                    ->pinRows(true, maxRows: 5),
            );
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
        ];
    }
}

final class OrdersPinPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiPinRows(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'pinner';
    }
}

final class PolicyPinOnlyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowPinning()
            ->usePolicy(OrdersPinPolicy::class)
            ->ai(AiConfig::make()->query(false)->pinRows(true));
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

final class PolicyQueryAndPinOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowPinning()
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->pinRows(true)
                    ->authorizePinRows(false),
            );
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

final class TenantScopedPinOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = request()->user()?->team_id;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowPinning()
            ->ai(AiConfig::make()->query(false)->pinRows(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending'])];
    }
}
