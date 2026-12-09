<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\ScoutDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiChartComposerEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_chart_composer_is_opt_in_and_gated_by_datasource_and_declared_option(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 2500, 'currency' => 'USD']);

        Route::table('/cc-query-only', ChartComposerQueryOnlyTable::class)->name('cc.query_only');
        Route::table('/cc-scout', ChartComposerScoutTable::class)->name('cc.scout');
        Route::table('/cc-require-missing', ChartComposerRequireDeclaredMissingTable::class)->name('cc.req_missing');
        Route::table('/cc-require-present', ChartComposerRequireDeclaredPresentTable::class)->name('cc.req_present');

        Tabula::fakeAi();

        // 1. Query enabled, chartComposer disabled by default -> 404 not_found, null endpoint, false capabilities.
        $this->getJson('/cc-query-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_chart_composer', false)
            ->assertJsonPath('schema.ai.chart_composer', false)
            ->assertJsonPath('schema.ai.chart_types', [])
            ->assertJsonPath('endpoints.ai_chart_resolve', null);

        $this->postJson('/cc-query-only/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        // 2. ScoutDataSource ($caps->charts === false) auto-disables chart composer even when opted in.
        $this->getJson('/cc-scout')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_chart_composer', false)
            ->assertJsonPath('schema.ai.chart_composer', false)
            ->assertJsonPath('endpoints.ai_chart_resolve', null);

        $this->postJson('/cc-scout/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        // 3. requireDeclaredChartsOrGroups(true) disables when table declares neither charts nor groups.
        $this->getJson('/cc-require-missing')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_chart_composer', false)
            ->assertJsonPath('endpoints.ai_chart_resolve', null);

        $this->postJson('/cc-require-missing/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        // 4. requireDeclaredChartsOrGroups(true) enables when RowGroup is declared.
        $this->getJson('/cc-require-present')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_chart_composer', true)
            ->assertJsonPath('schema.ai.chart_composer', true)
            ->assertJsonPath('schema.ai.chart_types', ['bar', 'line', 'area', 'donut'])
            ->assertJsonPath('endpoints.ai_chart_resolve', '/cc-require-present/ai/chart-resolve');

        $this->postJson('/cc-require-present/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])
            ->assertOk()
            ->assertJsonPath('chart_proposal.chart_type', 'bar')
            ->assertJsonPath('chart_preview.series.points.0.key', 'paid')
            ->assertJsonPath('chart_preview.series.points.0.value', 1);
    }

    public function test_policy_and_route_options_enforce_403_exclusions_embed_stripping_and_contract_check(): void
    {
        Order::create(['order_number' => 'ORD-P1', 'status' => 'paid', 'amount_cents' => 3000, 'currency' => 'USD']);

        Route::table('/cc-policy', ChartComposerPolicyTable::class)->name('cc.policy');
        Route::table('/cc-without-ai', ChartComposerEnabledOrdersTable::class)->name('cc.without_ai')->withoutAi();
        Route::table('/cc-except-resolve', ChartComposerEnabledOrdersTable::class)->name('cc.except_resolve')->except(['ai.chart_resolve']);
        Route::table('/cc-only-resolve', ChartComposerEnabledOrdersTable::class)->name('cc.only_resolve')->only(['get', 'ai.query', 'ai.chart_resolve']);
        Route::table('/cc-embed', ChartComposerEnabledOrdersTable::class)->name('cc.embed');

        // Route option checks
        $this->assertFalse(Route::has('cc.without_ai.ai.chart_resolve'));
        $this->assertFalse(Route::has('cc.without_ai.scoped.ai.chart_resolve'));
        $this->assertTrue(Route::has('cc.except_resolve.ai.query'));
        $this->assertFalse(Route::has('cc.except_resolve.ai.chart_resolve'));
        $this->assertTrue(Route::has('cc.only_resolve.ai.chart_resolve'));

        $this->getJson('/cc-except-resolve')
            ->assertOk()
            ->assertJsonPath('endpoints.ai_query', '/cc-except-resolve/ai/query')
            ->assertJsonPath('endpoints.ai_chart_resolve', null);

        // Contract mismatch -> 409
        $this->postJson('/cc-embed/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        // Policy / authorizeChartComposer gating -> 403 unauthorized for viewer, 200 OK for analyst.
        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $analyst = new GenericUser(['id' => 2, 'role' => 'analyst']);

        $this->actingAs($viewer)->getJson('/cc-policy')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_chart_composer', false)
            ->assertJsonPath('schema.ai.chart_composer', false)
            ->assertJsonPath('schema.ai.chart_types', [])
            ->assertJsonPath('endpoints.ai_chart_resolve', null);

        $this->actingAs($viewer)->postJson('/cc-policy/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        $this->actingAs($analyst)->getJson('/cc-policy')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_chart_composer', true)
            ->assertJsonPath('schema.ai.chart_composer', true)
            ->assertJsonPath('endpoints.ai_chart_resolve', '/cc-policy/ai/chart-resolve');

        $this->actingAs($analyst)->postJson('/cc-policy/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertOk();

        // Public embed MUST strip schema.ai, capabilities.ai_chart_composer, and endpoints.ai_chart_resolve.
        Tabula::fakeAi();
        $signedUrl = ChartComposerEnabledOrdersTable::signedEmbedUrl(routePrefix: 'cc.embed');

        $this->getJson($signedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_chart_composer', false)
            ->assertJsonPath('endpoints.ai_chart_resolve', null);
    }

    public function test_ai_query_returns_chart_proposal_and_recomputes_fresh_preview_on_cache_hit(): void
    {
        Order::create([
            'order_number' => 'ORD-C1',
            'status' => 'paid',
            'amount_cents' => 10000,
            'currency' => 'USD',
            'internal_secret' => 'TOP-SECRET',
        ]);
        Order::create([
            'order_number' => 'ORD-C2',
            'status' => 'pending',
            'amount_cents' => 2500,
            'currency' => 'USD',
            'internal_secret' => 'TOP-SECRET-2',
        ]);

        Route::table('/cc-cache', ChartComposerEnabledOrdersTable::class)->name('cc.cache');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [],
            'explanation' => 'Revenue by status bar chart.',
            'chart_proposal' => [
                'chart_type' => 'bar',
                'title' => 'Revenue by Status',
                'x_column' => 'status',
                'date_bucket' => null,
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
                'series_column' => null,
                'limit' => 10,
                'include_other' => true,
                'sort_direction' => 'desc',
            ],
        ]);

        // 1st call: cache miss -> LLM invoked once, live SQL computes paid=10000, pending=2500.
        $first = $this->postJson('/cc-cache/ai/query', [
            'prompt' => 'Chart revenue by status',
        ])->assertOk();

        $first->assertJsonPath('cached', false)
            ->assertJsonPath('patch', [])
            ->assertJsonPath('applied_chips.0.type', 'chart')
            ->assertJsonPath('chart_proposal.chart_type', 'bar')
            ->assertJsonPath('chart_preview.currency_status', 'single')
            ->assertJsonPath('chart_preview.series.points.0.key', 'paid')
            ->assertJsonPath('chart_preview.series.points.0.value', 10000)
            ->assertJsonPath('chart_preview.series.points.1.key', 'pending')
            ->assertJsonPath('chart_preview.series.points.1.value', 2500)
            ->assertJsonPath('chart_preview.series.meta.composed_by_ai', true);

        $fake->assertChartColumnExcludedFromSchema('internal_secret');
        $this->assertCount(1, $fake->recordedQueries());

        // Mutate database after prompt proposal is cached.
        Order::create([
            'order_number' => 'ORD-C3',
            'status' => 'paid',
            'amount_cents' => 5000,
            'currency' => 'USD',
        ]);

        // 2nd identical call: LLM cache hit (still only 1 recorded query!), MUST recompute live paid=15000!
        $second = $this->postJson('/cc-cache/ai/query', [
            'prompt' => 'Chart revenue by status',
        ])->assertOk();

        $second->assertJsonPath('cached', true)
            ->assertJsonPath('chart_proposal.key', $first->json('chart_proposal.key'))
            ->assertJsonPath('chart_preview.series.points.0.key', 'paid')
            ->assertJsonPath('chart_preview.series.points.0.value', 15000)
            ->assertJsonPath('chart_preview.based_on_row_count', 3);

        $this->assertCount(1, $fake->recordedQueries());
    }

    public function test_ai_query_combines_filters_group_by_and_pie_chart_on_merged_state(): void
    {
        Order::create(['order_number' => 'ORD-M1', 'status' => 'paid', 'amount_cents' => 8000, 'currency' => 'USD']);
        Order::create(['order_number' => 'ORD-M2', 'status' => 'pending', 'amount_cents' => 4000, 'currency' => 'USD']);

        Route::table('/cc-merged', ChartComposerEnabledOrdersTable::class)->name('cc.merged');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'filters' => ['status' => 'paid'],
                'group_by' => 'status',
            ],
            'explanation' => 'Grouped by status with paid pie chart.',
            'chart_proposal' => [
                'chart_type' => 'pie',
                'title' => 'Paid Share',
                'x_column' => 'status',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ],
        ]);

        $res = $this->postJson('/cc-merged/ai/query', [
            'prompt' => 'Group paid orders by status and show a pie chart',
        ])->assertOk();

        $res->assertJsonPath('patch.filters.status', 'paid')
            ->assertJsonPath('patch.group_by', 'status')
            ->assertJsonPath('chart_proposal.chart_type', 'donut')
            ->assertJsonPath('chart_proposal.pie_style', true)
            ->assertJsonPath('chart_proposal.matched_row_group_key', 'status')
            ->assertJsonPath('chart_preview.based_on_row_count', 1)
            ->assertJsonPath('chart_preview.series.meta.pie_style', true)
            ->assertJsonPath('chart_preview.series.points.0.key', 'paid')
            ->assertJsonPath('chart_preview.series.points.0.value', 8000);

        $chipTypes = array_column((array) $res->json('applied_chips'), 'type');
        $this->assertContains('filter', $chipTypes);
        $this->assertContains('group_by', $chipTypes);
        $this->assertContains('chart', $chipTypes);
    }

    public function test_chart_resolve_consumes_zero_llm_quota_validates_inputs_and_enforces_multicurrency_safety(): void
    {
        Order::create(['order_number' => 'ORD-MC1', 'status' => 'paid', 'amount_cents' => 6000, 'currency' => 'USD']);
        Order::create(['order_number' => 'ORD-MC2', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'EUR']);

        Route::table('/cc-quota', ChartComposerDailyLimitTable::class)->name('cc.quota');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(['filters' => ['status' => 'paid']]);
        $actor = new GenericUser(['id' => 42, 'role' => 'admin']);

        // Exhaust the dailyLimit(1) LLM quota on /ai/query for the authenticated actor.
        $this->actingAs($actor)->postJson('/cc-quota/ai/query', ['prompt' => 'Show paid orders'])->assertOk();
        $this->actingAs($actor)->postJson('/cc-quota/ai/query', ['prompt' => 'Show pending orders'])->assertStatus(429);
        $this->assertCount(1, $fake->recordedQueries());

        // Laravel request validation error -> 422 validation_failed.
        $this->actingAs($actor)->postJson('/cc-quota/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'aggregate' => 'count'],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Sensitive / excluded column -> 422 ai_proposal_empty.
        $this->actingAs($actor)->postJson('/cc-quota/ai/chart-resolve', [
            'spec' => [
                'chart_type' => 'bar',
                'x_column' => 'internal_secret',
                'aggregate' => 'count',
            ],
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('dropped_fields.0', 'chart_proposal.x_column');

        // Mixed currencies on bar -> splits into separate USD & EUR series with currency_filter_key.
        $splitRes = $this->actingAs($actor)->postJson('/cc-quota/ai/chart-resolve', [
            'spec' => [
                'chart_type' => 'bar',
                'title' => 'Revenue by Status',
                'x_column' => 'status',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ],
            'state' => [],
        ])->assertOk();

        $splitRes->assertJsonPath('chart_preview.currency_status', 'split')
            ->assertJsonPath('chart_preview.currency_warning.code', 'mixed_currencies_split')
            ->assertJsonPath('chart_preview.currency_warning.currency_filter_key', 'currency')
            ->assertJsonPath('chart_preview.currency_warning.detected_currencies', ['EUR', 'USD'])
            ->assertJsonCount(2, 'chart_preview.multi_series');

        // Mixed currencies on pie -> blocked with actionable warning.
        $blockedRes = $this->actingAs($actor)->postJson('/cc-quota/ai/chart-resolve', [
            'spec' => [
                'chart_type' => 'pie',
                'title' => 'Revenue Share',
                'x_column' => 'status',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ],
            'state' => [],
        ])->assertOk();

        $blockedRes->assertJsonPath('chart_proposal.chart_type', 'donut')
            ->assertJsonPath('chart_proposal.pie_style', true)
            ->assertJsonPath('chart_preview.currency_status', 'blocked')
            ->assertJsonPath('chart_preview.series', null)
            ->assertJsonPath('chart_preview.currency_warning.code', 'mixed_currencies_blocked');

        // Quick-filter currency to USD resolves single-currency pie safely!
        $filteredRes = $this->actingAs($actor)->postJson('/cc-quota/ai/chart-resolve', [
            'spec' => [
                'chart_type' => 'pie',
                'title' => 'Revenue Share',
                'x_column' => 'status',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk();

        $filteredRes->assertJsonPath('chart_preview.currency_status', 'single')
            ->assertJsonPath('chart_preview.currency_warning', null)
            ->assertJsonPath('chart_preview.based_on_row_count', 1)
            ->assertJsonPath('chart_preview.series.meta.currency', 'USD')
            ->assertJsonPath('chart_preview.series.meta.pie_style', true)
            ->assertJsonPath('chart_preview.series.points.0.value', 6000);

        // Confirm zero additional LLM driver invocations occurred during all /ai/chart-resolve calls!
        $this->assertCount(1, $fake->recordedQueries());
    }

    public function test_scoped_subtable_chart_resolve(): void
    {
        $orderA = Order::create(['order_number' => 'ORD-S1', 'status' => 'paid', 'amount_cents' => 1000]);
        $orderB = Order::create(['order_number' => 'ORD-S2', 'status' => 'paid', 'amount_cents' => 2000]);
        OrderItem::create(['order_id' => $orderA->id, 'sku' => 'SKU-A', 'qty' => 4]);
        OrderItem::create(['order_id' => $orderB->id, 'sku' => 'SKU-B', 'qty' => 99]);

        Route::table('/cc-parent', ChartComposerParentOrdersTable::class)->name('cc.parent');

        Tabula::fakeAi();

        $parentRes = $this->getJson('/cc-parent')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');

        $detail = $this->getJson("/cc-parent/row/{$rowKey}/details")->assertOk();
        $scopedChartUrl = (string) $detail->json('sub_tables.items.endpoints.ai_chart_resolve');

        $this->assertTrue((bool) $detail->json('sub_tables.items.schema.capabilities.ai_chart_composer'));
        $this->assertStringContainsString('/scoped/', $scopedChartUrl);
        $this->assertStringContainsString('/ai/chart-resolve', $scopedChartUrl);

        // Scoped subtable aggregates strictly Order A's items (qty=4, ignoring Order B's 99).
        $this->postJson($scopedChartUrl, [
            'spec' => [
                'chart_type' => 'bar',
                'title' => 'Qty by SKU',
                'x_column' => 'sku',
                'aggregate' => 'sum',
                'metric_column' => 'qty',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('chart_preview.based_on_row_count', 1)
            ->assertJsonPath('chart_preview.series.points.0.key', 'SKU-A')
            ->assertJsonPath('chart_preview.series.points.0.value', 4);
    }

    public function test_chart_resolve_uses_get_throttle_precedence(): void
    {
        Route::table('/cc-throttled', ChartComposerThrottledTable::class)->name('cc.throttled');
        Tabula::fakeAi();

        // Throttled table uses $getThrottle ?? $aiThrottle precedence ('2,1' overrides aiThrottle '100,1').
        $this->postJson('/cc-throttled/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertOk();
        $this->postJson('/cc-throttled/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertOk();
        $this->postJson('/cc-throttled/ai/chart-resolve', [
            'spec' => ['chart_type' => 'bar', 'x_column' => 'status', 'aggregate' => 'count'],
        ])->assertStatus(429);
    }

    public function test_gemini_driver_sends_chart_schema_and_rule_5_and_parses_chart_proposal(): void
    {
        Order::create([
            'order_number' => 'ORD-G1',
            'status' => 'paid',
            'amount_cents' => 4500,
            'currency' => 'USD',
            'ordered_at' => '2026-10-15 09:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-G2',
            'status' => 'paid',
            'amount_cents' => 3000,
            'currency' => 'USD',
            'ordered_at' => '2026-11-20 12:00:00',
        ]);

        Route::table('/cc-gemini', ChartComposerEnabledOrdersTable::class)->name('cc.gemini');

        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-cc-key');
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

        $capturedPayload = null;

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => static function (HttpClientRequest $req) use (&$capturedPayload) {
                $capturedPayload = $req->data();

                return Http::response([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Monthly revenue line chart.',
                                'proposed_state' => [],
                                'chart_proposal' => [
                                    'chart_type' => 'line',
                                    'title' => 'Monthly Revenue',
                                    'x_column' => 'ordered_at',
                                    'date_bucket' => 'month',
                                    'aggregate' => 'sum',
                                    'metric_column' => 'amount_cents',
                                    'series_column' => null,
                                    'limit' => 12,
                                    'include_other' => false,
                                    'sort_direction' => 'asc',
                                ],
                                'confidence' => 0.96,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                    'usageMetadata' => [
                        'promptTokenCount' => 150,
                        'candidatesTokenCount' => 60,
                        'totalTokenCount' => 210,
                    ],
                ], 200);
            },
        ]);

        $res = $this->postJson('/cc-gemini/ai/query', [
            'prompt' => 'Plot monthly revenue over time as a line chart',
        ])->assertOk();

        $res->assertJsonPath('chart_proposal.chart_type', 'line')
            ->assertJsonPath('chart_proposal.date_bucket', 'month')
            ->assertJsonPath('chart_proposal.sort_direction', 'asc')
            ->assertJsonPath('chart_preview.currency_status', 'single')
            ->assertJsonPath('chart_preview.series.points.0.key', '2026-10')
            ->assertJsonPath('chart_preview.series.points.0.value', 4500)
            ->assertJsonPath('chart_preview.series.points.1.key', '2026-11')
            ->assertJsonPath('chart_preview.series.points.1.value', 3000);

        $this->assertIsArray($capturedPayload);
        $systemText = (string) ($capturedPayload['systemInstruction']['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('5. When the user asks to chart', $systemText);
        $this->assertStringContainsString('chart_dimensions', $systemText);
        $this->assertArrayHasKey(
            'chart_proposal',
            $capturedPayload['generationConfig']['responseJsonSchema']['properties'] ?? [],
        );
    }
}

final class ChartComposerQueryOnlyTable extends AbstractTable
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
        return [
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }
}

final class ChartComposerScoutTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return ScoutDataSource::make(static fn (): object => new class
        {
            /** @return list<int> */
            public function keys(): array
            {
                return [];
            }

            public function take(int $limit): self
            {
                return $this;
            }

            /** @return LengthAwarePaginator<int, mixed> */
            public function paginate(int $perPage = 15, string $pageName = 'page', int $page = 1): LengthAwarePaginator
            {
                return new LengthAwarePaginator([], 0, $perPage, $page);
            }
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->chartComposer(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }
}

final class ChartComposerRequireDeclaredMissingTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->chartComposer(true)
                ->requireDeclaredChartsOrGroups(true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }
}

final class ChartComposerRequireDeclaredPresentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->chartComposer(true)
                ->requireDeclaredChartsOrGroups(true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }
}

final class ChartComposerPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiQuery(?GenericUser $user): bool
    {
        return true;
    }

    public function aiChartComposer(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class ChartComposerPolicyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(ChartComposerPolicy::class)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->chartComposer(true)
                    ->authorizeChartComposer(static fn (?GenericUser $user, Request $req): bool => ($user?->role ?? null) === 'analyst'),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }
}

final class ChartComposerEnabledOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->chartComposer(true)
                    ->chartTypes([ChartType::Bar, ChartType::Line, ChartType::Area, ChartType::Donut])
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            DateColumn::make('ordered_at'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('status', 'Status')];
    }

    public function charts(): array
    {
        return [ChartSeries::make('existing_status', 'Orders by Status')->groupBy('status')->aggregate(Aggregate::Count)];
    }
}

final class ChartComposerDailyLimitTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->chartComposer(true)
                ->dailyLimit(1),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }
}

final class ChartComposerSubOrderItemsTable extends AbstractTable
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
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->chartComposer(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            NumberColumn::make('qty'),
        ];
    }
}

final class ChartComposerParentOrdersTable extends AbstractTable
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
            $detail->subTable('items', ChartComposerSubOrderItemsTable::class);
        });
    }
}

final class ChartComposerThrottledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->guardrails(static fn (TableGuardrails $guardrails) => $guardrails->throttle('2,1'))
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->chartComposer(true)
                    ->throttle('100,1'),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('status')];
    }
}
