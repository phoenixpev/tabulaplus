<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Security;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Details\RowDetail;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BreakGlassEmbedAndSubTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        config()->set('tabula.security.break_glass.audit_store', 'array');
        config()->set('tabula.security.break_glass.rate_limit.driver', 'array');
    }

    public function test_public_embed_and_strip_payload_completely_remove_break_glass_capability_endpoints_and_column_props(): void
    {
        Order::create([
            'order_number' => 'ORD-EMB-1',
            'internal_secret' => 'EMBED-SECRET-1234',
        ]);

        Route::table('/embed-bg', EmbedBreakGlassTable::class)->name('embed.bg');

        $user = new GenericUser(['id' => 1]);
        $fullReq = Request::create('/embed-bg');
        $fullReq->setUserResolver(static fn (): GenericUser => $user);

        $table = $this->app->make(EmbedBreakGlassTable::class);
        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-09T12:00:00Z', timezone: 'UTC');
        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $fullReq);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $fullPayload = $serializer->serialize($table, $config, $state, $execution, $fullReq);

        $this->assertTrue($fullPayload['schema']['capabilities']['break_glass_reveal']);
        $this->assertSame('/embed-bg/reveal', $fullPayload['endpoints']['reveal']);
        $this->assertSame('/embed-bg/reveal/copy', $fullPayload['endpoints']['reveal_copy']);

        // Even when embedStripSensitiveColumns(false) is set, break_glass metadata and endpoints MUST be stripped!
        $stripped = $serializer->stripPayloadForEmbed($fullPayload, $table, $config, Request::create('/embed-bg/embed'));

        $this->assertFalse($stripped['schema']['capabilities']['break_glass_reveal']);
        $this->assertNull($stripped['endpoints']['reveal']);
        $this->assertNull($stripped['endpoints']['reveal_copy']);
        $this->assertSame([], $stripped['data'][0]['_interactions']);
        $this->assertSame('••••••••1234', $stripped['data'][0]['cells']['ssn']);
        $this->assertArrayNotHasKey('break_glass', $stripped['schema']['columns'][1]['component']['props']);

        // Also test live HTTP GET /embed signed URL.
        $signedUrl = $this->app->make(TableRouteRegistry::class)->embedSignedUrl($table, $config);
        $this->assertNotNull($signedUrl);

        $embedHttp = $this->getJson($signedUrl);
        $embedHttp->assertOk()
            ->assertJsonPath('schema.capabilities.break_glass_reveal', false)
            ->assertJsonPath('endpoints.reveal', null)
            ->assertJsonPath('endpoints.reveal_copy', null);
        $this->assertStringNotContainsString('EMBED-SECRET-1234', $embedHttp->getContent() ?: '');
    }

    public function test_scoped_sub_table_reveal_and_copy_endpoints_work_and_without_reveal_disables_routes(): void
    {
        $order = Order::create(['order_number' => 'ORD-SUB-1']);
        OrderItem::create([
            'order_id' => $order->id,
            'sku' => 'SUB-SKU-SECRET-4321',
            'qty' => 2,
        ]);

        Route::table('/parent-orders', ParentOrdersWithSecretSubTable::class)->name('parent.orders');
        $user = new GenericUser(['id' => 9]);

        $parentRes = $this->actingAs($user)->getJson('/parent-orders');
        $parentRes->assertOk();
        $rowKey = $parentRes->json('data.0._key');

        $detailRes = $this->actingAs($user)->getJson("/parent-orders/row/{$rowKey}/details");
        $detailRes->assertOk();

        $subPayload = $detailRes->json('sub_tables.items');
        $this->assertTrue($subPayload['schema']['capabilities']['break_glass_reveal']);
        $this->assertStringContainsString('/scoped/', (string) $subPayload['endpoints']['reveal']);
        $this->assertStringContainsString('/reveal/copy', (string) $subPayload['endpoints']['reveal_copy']);
        $this->assertSame('••••••••4321', $subPayload['data'][0]['cells']['sku']);
        $this->assertContains('break_glass_reveal', $subPayload['data'][0]['_interactions']['sku']);

        $subRowKey = $subPayload['data'][0]['_key'];
        $subRevealUrl = $subPayload['endpoints']['reveal'];
        $subCopyUrl = $subPayload['endpoints']['reveal_copy'];

        $revealRes = $this->actingAs($user)->postJson($subRevealUrl, [
            'row_key' => $subRowKey,
            'column' => 'sku',
            'reason_code' => 'billing_dispute',
            'reason_note' => 'Verifying SKU token for scoped item.',
        ]);
        $revealRes->assertOk()
            ->assertJsonPath('value', 'SUB-SKU-SECRET-4321')
            ->assertJsonPath('allow_copy', true);
        $this->assertStringContainsString('no-store', strtolower((string) $revealRes->headers->get('Cache-Control', '')));

        $copyRes = $this->actingAs($user)->postJson($subCopyUrl, [
            'row_key' => $subRowKey,
            'column' => 'sku',
            'audit_id' => $revealRes->json('audit_id'),
        ]);
        $copyRes->assertStatus(204);
        $this->assertStringContainsString('no-store', strtolower((string) $copyRes->headers->get('Cache-Control', '')));

        // Contract mismatch on scoped reveal returns 409 + no-store headers!
        $mismatch = $this->actingAs($user)->postJson($subRevealUrl, [
            'row_key' => $subRowKey,
            'column' => 'sku',
        ], ['X-Tabula-Contract' => '99']);
        $mismatch->assertStatus(409)->assertJsonPath('code', 'contract_mismatch');
        $this->assertStringContainsString('no-store', strtolower((string) $mismatch->headers->get('Cache-Control', '')));

        // Unauthorized table access on scoped reveal returns 403 unauthorized with no-store headers!
        $this->app['auth']->forgetGuards();
        $guestScopedReveal = $this->postJson($subRevealUrl, [
            'row_key' => $subRowKey,
            'column' => 'sku',
            'reason_code' => 'billing_dispute',
            'reason_note' => 'Guest access must fail with 403 and no-store headers.',
        ]);
        $guestScopedReveal->assertStatus(403)->assertJsonPath('code', 'unauthorized');
        $this->assertStringContainsString('no-store', strtolower((string) $guestScopedReveal->headers->get('Cache-Control', '')));

        // PendingTableRoute::withoutReveal() disables reveal and reveal.copy routes cleanly.
        Route::table('/no-reveal-orders', EmbedBreakGlassTable::class)
            ->name('no_reveal.orders')
            ->withoutReveal();

        $this->assertFalse(Route::has('no_reveal.orders.reveal'));
        $this->assertFalse(Route::has('no_reveal.orders.reveal.copy'));
        $this->assertFalse(Route::has('no_reveal.orders.scoped.reveal'));
        $this->assertFalse(Route::has('no_reveal.orders.scoped.reveal.copy'));

        $noRevealRes = $this->actingAs($user)->getJson('/no-reveal-orders');
        $noRevealRes->assertOk()
            ->assertJsonPath('endpoints.reveal', null)
            ->assertJsonPath('endpoints.reveal_copy', null);
    }

    public function test_custom_datasource_find_row_works_with_break_glass_reveal(): void
    {
        Route::table('/ds-bg', DataSourceBreakGlassTable::class)->name('ds.bg');
        $user = new GenericUser(['id' => 15]);

        $res = $this->actingAs($user)->getJson('/ds-bg');
        $res->assertOk()
            ->assertJsonPath('data.0.cells.token', '••••••••7777');
        $rowKey = $res->json('data.0._key');

        $reveal = $this->actingAs($user)->postJson('/ds-bg/reveal', [
            'row_key' => $rowKey,
            'column' => 'token',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Checking custom dataSource findRow support.',
        ]);
        $reveal->assertOk()->assertJsonPath('value', 'DS-TOKEN-7777');
    }
}

final class EmbedBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(true)
                            ->allowCopy(true, true),
                    ),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true, stripSensitiveColumns: false);
    }
}

final class ParentOrdersWithSecretSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static fn (RowDetail $detail, Order $order): RowDetail => $detail
            ->subTable('items', ScopedSecretItemsTable::class, static function (ScopedSecretItemsTable $sub, Order $parent): void {
                $sub->forOrder($parent->id);
            }));
    }
}

final class ScopedSecretItemsTable extends AbstractTable
{
    private ?int $orderId = null;

    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function forOrder(int $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function query(): Builder
    {
        /** @var Order|null $parent */
        $parent = $this->context()->parent('order');
        $orderId = $parent?->id ?? $this->orderId;

        return OrderItem::query()->where('order_id', $orderId ?? 0);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(static fn (Request $req): bool => $req->user() !== null)
                            ->allowCopy(true, true),
                    ),
                ),
        ];
    }
}

final class DataSourceBreakGlassTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return new class implements DataSource
        {
            public function capabilities(): DataSourceCapabilities
            {
                return DataSourceCapabilities::all();
            }

            public function execute(object $context): DataSourceResult
            {
                return new DataSourceResult(
                    rows: collect([
                        ['id' => 101, 'token' => 'DS-TOKEN-7777'],
                    ]),
                    mode: PaginationMode::Offset,
                    currentPage: 1,
                    perPage: 10,
                    total: 1,
                    lastPage: 1,
                    from: 1,
                    to: 1,
                );
            }

            public function findRow(string $rowKey, object $context): mixed
            {
                return $rowKey === '101'
                    ? ['id' => 101, 'token' => 'DS-TOKEN-7777']
                    : null;
            }

            public function cursor(object $context): iterable
            {
                return [];
            }

            public function summarize(object $context, array $summaries): array
            {
                return [];
            }

            public function groupCounts(object $context, object $group, array $summaries): array
            {
                return [];
            }

            public function tabCounts(object $context, array $tabs): array
            {
                return [];
            }

            public function chartSeries(object $context, array $charts): array
            {
                return [];
            }

            public function distinctOptions(object $context, string $column, string $search, int $limit): array
            {
                return [];
            }
        };
    }

    public function columns(): array
    {
        return [
            TextColumn::make('token')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $c): BreakGlassRevealConfig => $c->authorize(true),
                    ),
                ),
        ];
    }
}
