<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Tables\PrefillShowcaseTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoPrefillShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_default_and_unknown_presets_fall_back_to_all_and_hydrate_all_four_prefill_capabilities(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Prefill.vue'));

        $expectedSelectedIds = Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('currency', 'USD')
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->all();

        $expectedDraftIds = Order::query()
            ->where('status', OrderStatus::Pending)
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->all();

        $expectedSelectedKeys = $this->encodeKeys($expectedSelectedIds);
        $expectedDraftKeys = $this->encodeKeys($expectedDraftIds);

        foreach (['/demo/prefill', '/demo/prefill?preset=unknown-mode'] as $uri) {
            $response = $this->get($uri)->assertOk();

            $payload = null;
            $response->assertInertia(function (Assert $page) use ($shouldExist, $expectedSelectedKeys, &$payload): void {
                $page->component('Demo/Prefill', shouldExist: $shouldExist)
                    ->where('preset', 'all')
                    ->where('demoNav.7.key', 'prefill')
                    ->where('demoNav.7.active', true)
                    ->where('prefillTable.schema.inertia_prop', 'prefillTable')
                    ->where('prefillTable.schema.capabilities.batch_cell_editing', true)
                    ->where('prefillTable.schema.capabilities.multi_sort', true)
                    ->where('prefillTable.schema.capabilities.row_selection', true)
                    ->where('prefillTable.schema.capabilities.selection_summaries', true)
                    ->has('prefillTable.schema.quick_create.fields', 6)
                    ->where('prefillTable.state.tab', 'pending')
                    ->where('prefillTable.state.filters', [
                        'status' => 'pending',
                        'category' => null,
                        'is_priority' => null,
                    ])
                    ->where('prefillTable.state.sort', [
                        ['column' => 'amount_cents', 'direction' => 'desc'],
                    ])
                    ->where('prefillTable.dynamic.prefill.rows_prefilled', false)
                    ->where('prefillTable.dynamic.prefill.selected_keys', $expectedSelectedKeys)
                    ->where('prefillTable.dynamic.prefill.selection_cohort', ['status' => 'pending'])
                    ->where('prefillTable.dynamic.prefill.quick_create', [
                        'customer_name' => 'Prefilled Acme Corp',
                        'customer_email' => 'ops@acme.test',
                        'status' => 'pending',
                        'category' => 'software',
                        'amount_cents' => 25000,
                        'is_priority' => true,
                    ])
                    ->has('prefillTable.dynamic.prefill.draft_edits', 2);

                $payload = $page->toArray()['props']['prefillTable'];
            });

            $this->assertIsArray($payload);
            $draftEdits = $payload['dynamic']['prefill']['draft_edits'];
            $this->assertSame($expectedDraftKeys[0], $draftEdits[0]['row_key']);
            $this->assertSame('notes', $draftEdits[0]['column']);
            $this->assertSame('update', $draftEdits[0]['interaction']);
            $this->assertSame($expectedDraftKeys[1], $draftEdits[1]['row_key']);
            $this->assertSame('is_priority', $draftEdits[1]['column']);
            $this->assertSame('toggle', $draftEdits[1]['interaction']);

            $rowsByKey = collect($payload['data'])->keyBy('_key');
            $this->assertNotSame($rowsByKey[$draftEdits[0]['row_key']]['cells']['notes'], $draftEdits[0]['value']);
            $this->assertNotSame($rowsByKey[$draftEdits[1]['row_key']]['cells']['is_priority'], $draftEdits[1]['value']);
        }
    }

    public function test_query_preset_prefills_only_query_state_with_null_dynamic_prefill(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Prefill.vue'));

        $this->get('/demo/prefill?preset=query')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Prefill', shouldExist: $shouldExist)
                ->where('preset', 'query')
                ->where('prefillTable.state.tab', 'processing')
                ->where('prefillTable.state.filters', [
                    'status' => 'processing',
                    'category' => 'software',
                    'is_priority' => null,
                ])
                ->where('prefillTable.state.search', 'ORD-2026')
                ->where('prefillTable.state.sort', [
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                    ['column' => 'ordered_at', 'direction' => 'asc'],
                ])
                ->where('prefillTable.dynamic.prefill', null)
            );
    }

    public function test_rows_preset_executes_zero_sql_queries_and_marks_rows_prefilled(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Prefill.vue'));

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->get('/demo/prefill?preset=rows')->assertOk();
        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queryLog);

        $response->assertInertia(fn (Assert $page) => $page
            ->component('Demo/Prefill', shouldExist: $shouldExist)
            ->where('preset', 'rows')
            ->where('prefillTable.meta.total', 5)
            ->where('prefillTable.debug.query_count', 0)
            ->where('prefillTable.dynamic.prefill', [
                'selected_keys' => [],
                'selection_cohort' => null,
                'quick_create' => [],
                'draft_edits' => [],
                'rows_prefilled' => true,
            ])
            ->has('prefillTable.data', 5)
            ->where('prefillTable.data.0.cells.order_number', 'ORD-PRELOAD-01')
            ->where('prefillTable.data.4.cells.order_number', 'ORD-PRELOAD-05')
        );
    }

    public function test_selection_preset_preselects_two_page_one_pending_rows_with_cohort(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Prefill.vue'));
        $expectedIds = Order::query()
            ->where('status', OrderStatus::Pending)
            ->orderByDesc('ordered_at')
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->all();

        $expectedKeys = $this->encodeKeys($expectedIds);
        $payload = null;

        $this->get('/demo/prefill?preset=selection')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($shouldExist, $expectedKeys, &$payload): void {
                $page->component('Demo/Prefill', shouldExist: $shouldExist)
                    ->where('preset', 'selection')
                    ->where('prefillTable.dynamic.prefill.rows_prefilled', false)
                    ->where('prefillTable.dynamic.prefill.selected_keys', $expectedKeys)
                    ->where('prefillTable.dynamic.prefill.selection_cohort', ['status' => 'pending'])
                    ->where('prefillTable.dynamic.prefill.quick_create', [])
                    ->where('prefillTable.dynamic.prefill.draft_edits', []);

                $payload = $page->toArray()['props']['prefillTable'];
            });

        $pageRowKeys = collect($payload['data'])->pluck('_key')->all();
        $this->assertContains($expectedKeys[0], $pageRowKeys);
        $this->assertContains($expectedKeys[1], $pageRowKeys);
    }

    public function test_drafts_preset_prefills_quick_create_and_two_guaranteed_dirty_page_one_draft_edits(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Prefill.vue'));
        $expectedIds = Order::query()
            ->where('status', '!=', OrderStatus::Cancelled)
            ->orderByDesc('ordered_at')
            ->orderBy('id')
            ->limit(2)
            ->pluck('id')
            ->all();

        $expectedKeys = $this->encodeKeys($expectedIds);
        $payload = null;

        $this->get('/demo/prefill?preset=drafts')
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($shouldExist, &$payload): void {
                $page->component('Demo/Prefill', shouldExist: $shouldExist)
                    ->where('preset', 'drafts')
                    ->where('prefillTable.dynamic.prefill.rows_prefilled', false)
                    ->where('prefillTable.dynamic.prefill.selected_keys', [])
                    ->where('prefillTable.dynamic.prefill.selection_cohort', null)
                    ->where('prefillTable.dynamic.prefill.quick_create', [
                        'customer_name' => 'Prefilled Acme Corp',
                        'customer_email' => 'ops@acme.test',
                        'status' => 'pending',
                        'category' => 'software',
                        'amount_cents' => 25000,
                        'is_priority' => true,
                    ])
                    ->has('prefillTable.dynamic.prefill.draft_edits', 2);

                $payload = $page->toArray()['props']['prefillTable'];
            });

        $drafts = $payload['dynamic']['prefill']['draft_edits'];
        $rowsByKey = collect($payload['data'])->keyBy('_key');

        $this->assertSame($expectedKeys[0], $drafts[0]['row_key']);
        $this->assertSame('notes', $drafts[0]['column']);
        $this->assertSame('update', $drafts[0]['interaction']);
        $this->assertArrayHasKey($drafts[0]['row_key'], $rowsByKey->all());
        $this->assertNotSame($rowsByKey[$drafts[0]['row_key']]['cells']['notes'], $drafts[0]['value']);

        $this->assertSame($expectedKeys[1], $drafts[1]['row_key']);
        $this->assertSame('is_priority', $drafts[1]['column']);
        $this->assertSame('toggle', $drafts[1]['interaction']);
        $this->assertArrayHasKey($drafts[1]['row_key'], $rowsByKey->all());
        $this->assertNotSame($rowsByKey[$drafts[1]['row_key']]['cells']['is_priority'], $drafts[1]['value']);
    }

    public function test_explicit_url_params_override_prefill_and_data_endpoint_ignores_route_prefill(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Prefill.vue'));

        $this->get('/demo/prefill?preset=all&tab=completed&filters[status]=completed')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Prefill', shouldExist: $shouldExist)
                ->where('prefillTable.state.tab', 'completed')
                ->where('prefillTable.state.filters.status', 'completed')
                ->where('prefillTable.state.sort', [
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                ])
            );

        $this->get('/demo/prefill?preset=query&search=ORD-2026-0001&sort=ordered_at&direction=asc')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Prefill', shouldExist: $shouldExist)
                ->where('prefillTable.state.search', 'ORD-2026-0001')
                ->where('prefillTable.state.sort', [
                    ['column' => 'ordered_at', 'direction' => 'asc'],
                ])
            );

        // Mode B JSON /data endpoint executes live SQL and does not re-apply route ->prefill().
        $this->getJson('/demo/prefill/data?preset=rows')
            ->assertOk()
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('state.tab', 'all')
            ->assertJsonPath('state.filters', [
                'status' => null,
                'category' => null,
                'is_priority' => null,
            ])
            ->assertJsonPath('dynamic.prefill', null);

        $vipRows = $this->getJson('/demo/prefill/data?filters[is_priority]=1')
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($vipRows);
        foreach ($vipRows as $row) {
            $this->assertTrue($row['cells']['is_priority']);
        }
    }

    public function test_guest_mutations_work_for_quick_create_batch_edits_selection_summary_and_bulk_action(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        // 1. Quick-create creates a new VIP order
        $this->postJson('/demo/prefill/set', [
            'operation' => 'create_row',
            'values' => [
                'customer_name' => 'Prefilled Acme Corp',
                'customer_email' => 'ops@acme.test',
                'status' => 'pending',
                'category' => 'software',
                'amount_cents' => 25000,
                'is_priority' => true,
            ],
        ])->assertStatus(201);

        $created = Order::query()->where('customer_email', 'ops@acme.test')->firstOrFail();
        $this->assertSame('Prefilled Acme Corp', $created->customer_name);
        $this->assertSame('vip', $created->metadata['priority_tier'] ?? null);

        // 2. Batch component interaction commits notes + is_priority toggle
        $targets = Order::query()
            ->where('status', OrderStatus::Pending)
            ->orderByDesc('ordered_at')
            ->orderBy('id')
            ->limit(2)
            ->get();
        $targetKeys = $this->encodeKeys($targets->all());
        $flippedPriority = ! (($targets[1]->metadata['priority_tier'] ?? null) === 'vip');

        $this->postJson('/demo/prefill/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $targetKeys[0],
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Committed prefill note'],
                ],
                [
                    'row_key' => $targetKeys[1],
                    'column' => 'is_priority',
                    'interaction' => 'toggle',
                    'payload' => ['value' => $flippedPriority],
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('count', 2);

        $this->assertSame('Committed prefill note', $targets[0]->fresh()?->notes);
        $this->assertSame(
            $flippedPriority ? 'vip' : 'standard',
            $targets[1]->fresh()?->metadata['priority_tier'] ?? null,
        );

        // 3. Selection summary returns grouped currency totals for selected keys
        $this->postJson('/demo/prefill/set', [
            'operation' => 'selection_summary',
            'keys' => $targetKeys,
        ])
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonStructure(['summaries' => ['amount_cents']]);

        // 4. Bulk action mark_processing transitions selected pending orders and enforces cohort/eligibility
        $this->postJson('/demo/prefill/action', [
            'scope' => 'bulk',
            'action' => 'mark_processing',
            'keys' => $targetKeys,
        ])->assertOk();

        $this->assertSame(OrderStatus::Processing, $targets[0]->fresh()?->status);
        $this->assertSame(OrderStatus::Processing, $targets[1]->fresh()?->status);

        // Cancelled row cannot be selected/acted upon
        $cancelled = Order::query()->where('status', OrderStatus::Cancelled)->firstOrFail();
        $cancelledKey = $this->encodeKeys([$cancelled])[0];

        $this->postJson('/demo/prefill/action', [
            'scope' => 'bulk',
            'action' => 'mark_processing',
            'keys' => [$cancelledKey],
        ])->assertUnprocessable();
    }

    /**
     * @param  list<int|string|Order>  $rowsOrIds
     * @return list<string>
     */
    private function encodeKeys(array $rowsOrIds): array
    {
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $table = $this->app->make(PrefillShowcaseTable::class)->forRoutePrefix('demo.prefill');
        $config = $table->resolveConfig();
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $tableScope = $encoders->tableScope($table);
        $routeScope = $encoders->routeScope($table);
        $actorScope = $encoders->actorScope(Request::create('/demo/prefill'));

        return array_map(static function (mixed $item) use ($encoder, $tableScope, $routeScope, $actorScope): string {
            $id = $item instanceof Order ? $item->id : $item;

            return $encoder->encode($id, $tableScope, $routeScope, $actorScope);
        }, $rowsOrIds);
    }
}
