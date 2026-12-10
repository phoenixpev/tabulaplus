<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiProposalApplied;
use Tabula\Events\TableAiProposalRejected;
use Tabula\Events\TableAiProposalUndone;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiFeedbackEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Cache::store()->clear();
        CarbonImmutable::setTestNow();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_feedback_disabled_returns_404_and_omits_endpoint(): void
    {
        config()->set('tabula.ai.telemetry.enabled', false);
        config()->set('tabula.ai.telemetry.feedback', false);

        Route::table('/fb-off', FeedbackOrdersTable::class)->name('fb.off')->register();

        $schemaRes = $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson('/fb-off')
            ->assertOk();

        $schemaRes->assertJsonPath('schema.capabilities.ai_feedback', false);
        $this->assertNull($schemaRes->json('endpoints.ai_feedback'));

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-off/ai/feedback', [
                'proposal_id' => (string) Str::ulid(),
                'outcome' => 'applied',
            ])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_feedback_happy_path_replay_and_anti_oracle_404s(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([
            TableAiProposalApplied::class,
            TableAiProposalUndone::class,
            TableAiProposalRejected::class,
        ]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
        ]);

        Route::table('/fb-on', FeedbackOrdersTable::class)->name('fb.on')->register();

        $actor1 = new GenericUser(['id' => 101]);
        $actor2 = new GenericUser(['id' => 202]);

        $schemaRes = $this->actingAs($actor1)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson('/fb-on')
            ->assertOk();

        $schemaRes->assertJsonPath('schema.capabilities.ai_feedback', true);
        $this->assertNotNull($schemaRes->json('endpoints.ai_feedback'));

        $queryRes = $this->actingAs($actor1)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tenant-1'])
            ->postJson('/fb-on/ai/query', ['prompt' => 'Show pending'])
            ->assertOk();

        $proposalId = $queryRes->json('proposal_id');
        $this->assertIsString($proposalId);

        // Foreign actor gets 404 identical to unknown proposal_id
        $foreignRes = $this->actingAs($actor2)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tenant-1'])
            ->postJson('/fb-on/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertStatus(404);

        $unknownRes = $this->actingAs($actor1)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tenant-1'])
            ->postJson('/fb-on/ai/feedback', ['proposal_id' => (string) Str::ulid(), 'outcome' => 'applied'])
            ->assertStatus(404);

        $this->assertSame($unknownRes->json(), $foreignRes->json());

        // Cross-tenant same actor gets 404
        $this->actingAs($actor1)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tenant-2'])
            ->postJson('/fb-on/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertStatus(404);

        // Valid actor & tenant gets 204 and single event
        $this->actingAs($actor1)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tenant-1'])
            ->postJson('/fb-on/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertNoContent();

        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);

        // Replay returns 404 and zero duplicate events
        $this->actingAs($actor1)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tenant-1'])
            ->postJson('/fb-on/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertStatus(404);

        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);
    }

    public function test_feedback_returns_404_when_expired_and_on_embed_requests(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);
        config()->set('tabula.ai.telemetry.feedback_ttl_minutes', 5);

        $now = CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
        ]);

        Route::table('/fb-ttl', FeedbackOrdersTable::class)->name('fb.ttl')->register();

        $actor = new GenericUser(['id' => 5]);
        $proposalId = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 't1'])
            ->postJson('/fb-ttl/ai/query', ['prompt' => 'Show pending'])
            ->assertOk()
            ->json('proposal_id');

        CarbonImmutable::setTestNow($now->addMinutes(6));

        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 't1'])
            ->postJson('/fb-ttl/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'discarded'])
            ->assertStatus(404);

        // Embed strips ai_feedback capability and endpoint
        $table = new FeedbackOrdersTable;
        $embedUrl = $this->app->make(TableRouteRegistry::class)->embedSignedUrl($table, $table->resolveConfig());
        $this->assertNotNull($embedUrl);

        $embedPayload = $this->getJson($embedUrl)->assertOk()->json();
        $this->assertFalse($embedPayload['schema']['capabilities']['ai_feedback']);
        $this->assertNull($embedPayload['endpoints']['ai_feedback']);
    }

    public function test_feedback_validates_payload_and_enforces_throttle(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Route::table('/fb-val', FeedbackOrdersTable::class)->name('fb.val')->register();

        $actor = new GenericUser(['id' => 9]);

        // Missing / non-ULID / bogus outcome -> 422 validation_failed
        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-val/ai/feedback', [
                'proposal_id' => 'not-a-ulid',
                'outcome' => 'bogus',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        // 61 requests in a minute for a fresh actor -> 60 pass (404), 61st -> 429
        $throttleActor = new GenericUser(['id' => 99]);

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($throttleActor)
                ->withHeaders(['X-Tabula-Contract' => '1'])
                ->postJson('/fb-val/ai/feedback', [
                    'proposal_id' => (string) Str::ulid(),
                    'outcome' => 'applied',
                ])
                ->assertStatus(404);
        }

        $this->actingAs($throttleActor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-val/ai/feedback', [
                'proposal_id' => (string) Str::ulid(),
                'outcome' => 'applied',
            ])
            ->assertStatus(429);
    }

    public function test_octane_sequential_requests_do_not_leak_between_actors(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([TableAiProposalApplied::class, TableAiProposalRejected::class]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
        ]);

        Route::table('/fb-octane', FeedbackOrdersTable::class)->name('fb.octane')->register();

        $userA = new GenericUser(['id' => 11]);
        $userB = new GenericUser(['id' => 22]);

        $idA = $this->actingAs($userA)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tA'])
            ->postJson('/fb-octane/ai/query', ['prompt' => 'Pending'])
            ->assertOk()
            ->json('proposal_id');

        $idB = $this->actingAs($userB)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tB'])
            ->postJson('/fb-octane/ai/query', ['prompt' => 'Pending'])
            ->assertOk()
            ->json('proposal_id');

        $this->actingAs($userA)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tA'])
            ->postJson('/fb-octane/ai/feedback', ['proposal_id' => $idB, 'outcome' => 'applied'])
            ->assertStatus(404);

        $this->actingAs($userA)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tA'])
            ->postJson('/fb-octane/ai/feedback', ['proposal_id' => $idA, 'outcome' => 'applied'])
            ->assertNoContent();

        $this->actingAs($userB)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Tenant-Id' => 'tB'])
            ->postJson('/fb-octane/ai/feedback', ['proposal_id' => $idB, 'outcome' => 'discarded'])
            ->assertNoContent();

        Event::assertDispatched(TableAiProposalApplied::class, static fn (TableAiProposalApplied $e): bool => $e->actorId === 'user:11');
        Event::assertDispatched(TableAiProposalRejected::class, static fn (TableAiProposalRejected $e): bool => $e->actorId === 'user:22');
    }

    public function test_feedback_applied_to_undone_lifecycle_and_403_unauthorized(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([
            TableAiProposalApplied::class,
            TableAiProposalUndone::class,
            TableAiProposalRejected::class,
        ]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
        ]);

        Route::table('/fb-lifecycle', HeaderAuthFeedbackOrdersTable::class)->name('fb.lifecycle')->register();

        $actor = new GenericUser(['id' => 303]);

        $proposalId = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-lifecycle/ai/query', ['prompt' => 'Show pending'])
            ->assertOk()
            ->json('proposal_id');

        // 403 unauthorized when capability authorization denies feedback
        $this->actingAs($actor)
            ->postJson('/fb-lifecycle/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'], ['X-Tabula-Contract' => '1', 'X-Deny-Ai' => '1'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        Event::assertNotDispatched(TableAiProposalApplied::class);

        // applied -> 204
        $this->actingAs($actor)
            ->postJson('/fb-lifecycle/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'], ['X-Tabula-Contract' => '1'])
            ->assertNoContent();

        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);

        // applied replay -> 404
        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-lifecycle/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertStatus(404);

        // undone -> 204
        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-lifecycle/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'undone'])
            ->assertNoContent();

        Event::assertDispatchedTimes(TableAiProposalUndone::class, 1);

        // undone replay -> 404
        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-lifecycle/ai/feedback', ['proposal_id' => $proposalId, 'outcome' => 'undone'])
            ->assertStatus(404);

        Event::assertDispatchedTimes(TableAiProposalUndone::class, 1);
    }

    public function test_scoped_sub_table_feedback_matching_and_scope_mismatch_404(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([
            TableAiProposalApplied::class,
        ]);

        $orderA = Order::create(['order_number' => 'ORD-FB-A', 'status' => 'paid', 'amount_cents' => 1000]);
        $orderA->items()->create(['sku' => 'SKU-A', 'qty' => 1]);
        $orderB = Order::create(['order_number' => 'ORD-FB-B', 'status' => 'paid', 'amount_cents' => 2000]);
        $orderB->items()->create(['sku' => 'SKU-B', 'qty' => 2]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['search' => 'SKU-A'],
            'explanation' => 'SKU-A search.',
        ]);

        Route::table('/fb-parent', FeedbackParentOrdersTable::class)->name('fb.parent')->register();

        $actor = new GenericUser(['id' => 404]);
        $parentRows = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson('/fb-parent')
            ->assertOk()
            ->json('data');

        $keyA = (string) $parentRows[0]['_key'];
        $keyB = (string) $parentRows[1]['_key'];

        $detailA = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson("/fb-parent/row/{$keyA}/details")
            ->assertOk();
        $detailB = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson("/fb-parent/row/{$keyB}/details")
            ->assertOk();

        $queryA = (string) $detailA->json('sub_tables.items.endpoints.ai_query');
        $feedbackA = (string) $detailA->json('sub_tables.items.endpoints.ai_feedback');
        $feedbackB = (string) $detailB->json('sub_tables.items.endpoints.ai_feedback');

        $this->assertStringContainsString('/scoped/', $feedbackA);
        $this->assertStringEndsWith('/ai/feedback', $feedbackA);
        $this->assertNotSame($feedbackA, $feedbackB);

        $proposalId = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson($queryA, ['prompt' => 'Find SKU-A'])
            ->assertOk()
            ->json('proposal_id');

        // Mismatched sibling scope returns 404 without consuming
        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson($feedbackB, ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertStatus(404);

        // Matching scope succeeds with 204
        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson($feedbackA, ['proposal_id' => $proposalId, 'outcome' => 'applied'])
            ->assertNoContent();

        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);
    }

    public function test_prefill_only_actor_can_submit_feedback_without_403(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([TableAiProposalApplied::class]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'explanation' => 'Prepare CSV export.',
            'prefill' => ['kind' => 'export', 'format' => 'csv', 'scope' => 'filtered'],
        ]);

        Route::table('/fb-prefill-only', PrefillOnlyFeedbackOrdersTable::class)->name('fb.prefill_only')->register();

        $actor = new GenericUser(['id' => 505]);

        $schemaRes = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson('/fb-prefill-only')
            ->assertOk();

        $schemaRes->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_export_prefill', true)
            ->assertJsonPath('schema.capabilities.ai_feedback', true);
        $this->assertNotNull($schemaRes->json('endpoints.ai_feedback'));

        $proposalId = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-prefill-only/ai/query', [
                'prompt' => 'Export as CSV',
                'intent' => 'export',
            ])
            ->assertOk()
            ->json('proposal_id');

        $this->assertIsString($proposalId);

        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/fb-prefill-only/ai/feedback', [
                'proposal_id' => $proposalId,
                'outcome' => 'applied',
            ])
            ->assertNoContent();

        Event::assertDispatched(
            TableAiProposalApplied::class,
            static fn (TableAiProposalApplied $e): bool => $e->proposalId === $proposalId
                && $e->capability === 'export_prefill',
        );
    }

    public function test_ai_feedback_is_false_and_endpoint_null_when_zero_ai_capabilities_are_authorized(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Route::table('/fb-zero-caps', ZeroAuthorizedAiFeedbackTable::class)->name('fb.zero_caps')->register();

        $actor = new GenericUser(['id' => 606]);

        // When no AI capability is authorized for this actor, schema.ai is null, capabilities.ai_feedback is false, and endpoints.ai_feedback is null
        $deniedRes = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson('/fb-zero-caps')
            ->assertOk();

        $deniedRes->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_feedback', false);
        $this->assertNull($deniedRes->json('endpoints.ai_feedback'));

        // When an AI capability becomes authorized, capabilities.ai_feedback is true and endpoints.ai_feedback is populated
        $allowedRes = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1', 'X-Allow-Ai' => '1'])
            ->getJson('/fb-zero-caps')
            ->assertOk();

        $this->assertIsArray($allowedRes->json('schema.ai'));
        $allowedRes->assertJsonPath('schema.capabilities.ai_feedback', true);
        $this->assertNotNull($allowedRes->json('endpoints.ai_feedback'));
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class PrefillOnlyFeedbackOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(false)->exportPrefill(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class ZeroAuthorizedAiFeedbackTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai
                ->query(true)
                ->authorizeQuery(static fn (Request $req): bool => $req->header('X-Allow-Ai') === '1');
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class HeaderAuthFeedbackOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai
                ->query(true)
                ->authorizeQuery(static fn (Request $req): bool => $req->header('X-Deny-Ai') !== '1');
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'paid' => 'Paid',
            ]),
        ];
    }
}

/**
 * @extends AbstractTable<OrderItem>
 */
final class FeedbackSubOrderItemsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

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
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            TextColumn::make('qty'),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class FeedbackParentOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', FeedbackSubOrderItemsTable::class);
        });
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class FeedbackOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(static function (AiConfig $ai): void {
                $ai
                    ->query(true)
                    ->tenantResolver(static fn (Request $req): ?string => $req->header('X-Tenant-Id'));
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'paid' => 'Paid',
            ]),
        ];
    }
}
