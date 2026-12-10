<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiImpactPreviewResolver;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Enums\CountStrategy;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiImpactPreviewQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        Cache::flush();
    }

    public function test_opt_in_default_off_wire_parity_embed_strip_and_404_with_zero_queries(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1500]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'paid', 'amount_cents' => 2500]);

        Route::table('/ip-disabled', ImpactPreviewDisabledOrdersTable::class)->name('ip.disabled');
        Route::table('/ip-enabled', ImpactPreviewEnabledOrdersTable::class)->name('ip.enabled');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Filter pending orders',
        ]);

        // 1. Flag off -> wire schema/endpoints/query payload omit impact_preview completely.
        $disabledSchema = $this->getJson('/ip-disabled')->assertOk();
        $disabledSchema->assertJsonPath('schema.capabilities.ai_dry_run_preview', false)
            ->assertJsonPath('endpoints.ai_impact_preview', null);
        $this->assertArrayNotHasKey('dry_run_preview', (array) $disabledSchema->json('schema.ai'));

        $disabledQueryRes = $this->postJson('/ip-disabled/ai/query', [
            'prompt' => 'show pending orders',
        ])->assertOk();
        $this->assertArrayNotHasKey('impact_preview', $disabledQueryRes->json());

        // 2. Flag off -> POST /ai/impact-preview returns 404 not_found with 0 DB queries.
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->postJson('/ip-disabled/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [],
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->assertSame([], $queries);

        // 3. Flag on -> embed strips capabilities and schema.ai; endpoints.ai_impact_preview stays null unless conditional formatting is also enabled.
        $enabledSchema = $this->getJson('/ip-enabled')->assertOk();
        $enabledSchema->assertJsonPath('schema.capabilities.ai_dry_run_preview', true)
            ->assertJsonPath('schema.ai.dry_run_preview', true)
            ->assertJsonPath('schema.ai.dry_run_preview_max_scan_rows', 5000)
            ->assertJsonPath('endpoints.ai_impact_preview', null);

        $embedUrl = ImpactPreviewEnabledOrdersTable::signedEmbedUrl(routePrefix: 'ip.enabled');
        $this->assertNotNull($embedUrl);

        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_dry_run_preview', false)
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('endpoints.ai_impact_preview', null);
    }

    public function test_query_impact_preview_counts_delta_and_state_identity_shortcut(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Order::create(['order_number' => "ORD-P{$i}", 'status' => 'pending', 'amount_cents' => 1000 * $i]);
        }
        for ($i = 1; $i <= 9; $i++) {
            Order::create(['order_number' => "ORD-D{$i}", 'status' => 'paid', 'amount_cents' => 2000 * $i]);
        }

        Route::table('/ip-enabled', ImpactPreviewEnabledOrdersTable::class)->name('ip.enabled');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Filter pending orders',
        ]);

        $countStatements = [];
        DB::listen(static function ($query) use (&$countStatements): void {
            if (str_contains(strtolower($query->sql), 'count(*)')) {
                $countStatements[] = $query->sql;
            }
        });

        // Current state = unfiltered (14 rows), proposed = pending (5 rows) -> 2 COUNT queries, delta = -9.
        $res = $this->postJson('/ip-enabled/ai/query', [
            'prompt' => 'show pending orders',
            'state' => ['page' => 1, 'per_page' => 10, 'filters' => []],
        ])->assertOk();

        $res->assertJsonPath('impact_preview.kind', 'query')
            ->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 5)
            ->assertJsonPath('impact_preview.total_count', 14)
            ->assertJsonPath('impact_preview.delta_vs_current', -9)
            ->assertJsonPath('impact_preview.truncated', false)
            ->assertJsonPath('impact_preview.unavailable_reason', null)
            ->assertJsonPath('impact_preview.cached', false);

        $this->assertCount(2, $countStatements);

        // Identical state shortcut: proposed state == current state -> delta 0 and exactly 1 COUNT query!
        $countStatements = [];
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Already filtered to pending',
        ]);

        $sameRes = $this->postJson('/ip-enabled/ai/query', [
            'prompt' => 'show pending orders again',
            'state' => ['page' => 1, 'per_page' => 10, 'filters' => ['status' => 'pending']],
        ])->assertOk();

        $sameRes->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 5)
            ->assertJsonPath('impact_preview.total_count', 5)
            ->assertJsonPath('impact_preview.delta_vs_current', 0);

        $this->assertCount(1, $countStatements);
    }

    public function test_search_respects_hidden_columns_and_estimated_count_strategy_remains_untouched(): void
    {
        Order::create([
            'order_number' => 'ORD-VISIBLE',
            'status' => 'pending',
            'amount_cents' => 1000,
            'notes' => 'alpha-hidden-term',
        ]);
        Order::create([
            'order_number' => 'alpha-hidden-term',
            'status' => 'paid',
            'amount_cents' => 2000,
            'notes' => 'normal',
        ]);

        Route::table('/ip-hidden-search', ImpactPreviewHiddenSearchAndEstimatedTable::class)->name('ip.hidden');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['search' => 'alpha-hidden-term'],
            'explanation' => 'Search alpha-hidden-term',
        ]);

        // Only order_number is visible; notes is hidden -> only 1 row matches (not the hidden column row).
        $res = $this->postJson('/ip-hidden-search/ai/query', [
            'prompt' => 'find alpha-hidden-term',
        ])->assertOk();

        $res->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 1)
            ->assertJsonPath('impact_preview.total_count', 2)
            ->assertJsonPath('impact_preview.delta_vs_current', -1);

        // Config CountStrategy::Estimated remains unchanged.
        $table = new ImpactPreviewHiddenSearchAndEstimatedTable;
        $this->assertSame(CountStrategy::Estimated, $table->resolveConfig()->getCountStrategy());
    }

    public function test_scoped_subtable_ai_query_and_endpoints_include_scoped_impact_preview(): void
    {
        $orderA = Order::create(['order_number' => 'ORD-S1', 'status' => 'paid', 'amount_cents' => 1000]);
        $orderB = Order::create(['order_number' => 'ORD-S2', 'status' => 'paid', 'amount_cents' => 2000]);
        OrderItem::create(['order_id' => $orderA->id, 'sku' => 'SKU-MATCH', 'qty' => 2]);
        OrderItem::create(['order_id' => $orderA->id, 'sku' => 'SKU-OTHER', 'qty' => 5]);
        OrderItem::create(['order_id' => $orderB->id, 'sku' => 'SKU-MATCH', 'qty' => 99]);

        Route::table('/ip-parent', ImpactPreviewParentOrdersTable::class)->name('ip.parent');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['search' => 'SKU-MATCH'],
            'explanation' => 'Filter matching SKU',
        ]);

        $parentRes = $this->getJson('/ip-parent')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');

        $detail = $this->getJson("/ip-parent/row/{$rowKey}/details")->assertOk();
        $scopedQueryUrl = (string) $detail->json('sub_tables.items.endpoints.ai_query');
        $scopedPreviewUrl = (string) $detail->json('sub_tables.items.endpoints.ai_impact_preview');

        $this->assertStringContainsString('/scoped/', $scopedQueryUrl);
        $this->assertStringContainsString('/scoped/', $scopedPreviewUrl);
        $this->assertStringContainsString('/ai/impact-preview', $scopedPreviewUrl);

        // Scoped to orderA (2 items total, 1 matching SKU-MATCH; orderB's SKU-MATCH is ignored).
        $this->postJson($scopedQueryUrl, [
            'prompt' => 'find SKU-MATCH',
        ])
            ->assertOk()
            ->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 1)
            ->assertJsonPath('impact_preview.total_count', 2)
            ->assertJsonPath('impact_preview.delta_vs_current', -1);
    }

    public function test_preview_cache_behavior_isolation_and_query_replay_fresh_count(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'paid', 'amount_cents' => 2000]);

        $resolver = app(AiImpactPreviewResolver::class);
        $table = new ImpactPreviewCachedOrdersTable;
        $config = $table->resolveConfig();
        $aiConfigZeroCache = (new ImpactPreviewEnabledOrdersTable)->resolveConfig()->getAiConfig();
        $aiConfigCached = $config->getAiConfig();
        $this->assertNotNull($aiConfigZeroCache);
        $this->assertNotNull($aiConfigCached);

        $reqA = Request::create('/ip-cached', 'POST');
        $reqA->setUserResolver(static fn () => new GenericUser(['id' => 101]));
        $reqB = Request::create('/ip-cached', 'POST');
        $reqB->setUserResolver(static fn () => new GenericUser(['id' => 202]));

        $proposed = new TableQueryState(filters: ['status' => 'pending']);
        $current = new TableQueryState;

        // cacheTtl: 0 -> never caches.
        $countQueries = 0;
        DB::listen(static function ($q) use (&$countQueries): void {
            if (str_contains(strtolower($q->sql), 'count(*)')) {
                $countQueries++;
            }
        });

        $p0 = $resolver->forQuery($table, $config, $aiConfigZeroCache, $proposed, $current, 'schema_1', $reqA);
        $this->assertFalse($p0->cached);
        $this->assertSame(2, $countQueries);

        $p0b = $resolver->forQuery($table, $config, $aiConfigZeroCache, $proposed, $current, 'schema_1', $reqA);
        $this->assertFalse($p0b->cached);
        $this->assertSame(4, $countQueries);

        // cacheTtl: 60 -> 2nd identical call hits cache with 0 DB statements; different actor or filter misses.
        $countQueries = 0;
        $p1 = $resolver->forQuery($table, $config, $aiConfigCached, $proposed, $current, 'schema_1', $reqA);
        $this->assertFalse($p1->cached);
        $this->assertSame(1, $p1->matchedCount);
        $this->assertSame(2, $countQueries);

        $p2 = $resolver->forQuery($table, $config, $aiConfigCached, $proposed, $current, 'schema_1', $reqA);
        $this->assertTrue($p2->cached);
        $this->assertSame(1, $p2->matchedCount);
        $this->assertSame(2, $countQueries); // 0 new SQL statements!

        // Different actor -> cache miss.
        $pActorB = $resolver->forQuery($table, $config, $aiConfigCached, $proposed, $current, 'schema_1', $reqB);
        $this->assertFalse($pActorB->cached);
        $this->assertSame(4, $countQueries);

        // State hash changes -> cache miss.
        $pDiffState = $resolver->forQuery($table, $config, $aiConfigCached, new TableQueryState(filters: ['status' => 'paid']), $current, 'schema_1', $reqA);
        $this->assertFalse($pDiffState->cached);
        $this->assertSame(6, $countQueries);

        // Query proposal cache replay recomputes fresh impact_preview when preview cache TTL is 0.
        Route::table('/ip-enabled', ImpactPreviewEnabledOrdersTable::class)->name('ip.enabled');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending orders',
        ]);

        $first = $this->postJson('/ip-enabled/ai/query', ['prompt' => 'pending orders'])->assertOk();
        $first->assertJsonPath('cached', false)
            ->assertJsonPath('impact_preview.matched_count', 1)
            ->assertJsonPath('impact_preview.cached', false);

        Order::create(['order_number' => 'ORD-3', 'status' => 'pending', 'amount_cents' => 3000]);

        $replay = $this->postJson('/ip-enabled/ai/query', ['prompt' => 'pending orders'])->assertOk();
        $replay->assertJsonPath('cached', true)
            ->assertJsonPath('impact_preview.matched_count', 2)
            ->assertJsonPath('impact_preview.cached', false);
    }
}

final class ImpactPreviewDisabledOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->conditionalFormatting(true));
        $config->allowConditionalFormatting(true);
    }
}

final class ImpactPreviewEnabledOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true));
        $config->publicEmbed(true);
    }
}

final class ImpactPreviewCachedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true, cacheTtlSeconds: 60));
    }
}

final class ImpactPreviewHiddenSearchAndEstimatedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('notes')->searchable()->visible(false),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->countStrategy(CountStrategy::Estimated);
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true));
    }
}

final class ImpactPreviewParentOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', ImpactPreviewScopedOrderItemsTable::class);
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->dryRunPreview(true));
    }
}

final class ImpactPreviewScopedOrderItemsTable extends AbstractTable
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
        return SearchConfig::make();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            TextColumn::make('qty'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(AiConfig::make()->query(true)->conditionalFormatting(true)->dryRunPreview(true));
    }
}
