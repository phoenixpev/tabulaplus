<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Actions\BulkAction;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiWhatIfSimulationEngine;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;
use Tabula\Ai\DTO\AiWhatIfSpec;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Ai\TableAiService;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\TableAiDriver;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiWhatIfSimulationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Schema::table('orders', static function (Blueprint $table): void {
            $table->integer('bonus_cents')->nullable();
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->string('region')->nullable();
            $table->string('nullable_currency')->nullable();
        });

        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_opt_in_default_bc_parity_custom_driver_503_and_public_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-BC-1', 'status' => 'paid', 'amount_cents' => 2500, 'currency' => 'USD']);

        Route::table('/whatif-zero-ai', WhatIfZeroAiOrdersTable::class)->name('whatif.zero_ai');
        Route::table('/whatif-opt-out-ai', WhatIfDisabledQueryOnlyOrdersTable::class)->name('whatif.opt_out');
        Route::table('/whatif-enabled', WhatIfOrdersTable::class)->name('whatif.enabled');
        Route::table('/whatif-legacy-driver', WhatIfLegacyDriverOrdersTable::class)->name('whatif.legacy_driver');

        // Zero-AI table: null schema.ai, false capability, null endpoint, 404, never boots AI services.
        $zeroRes = $this->getJson('/whatif-zero-ai')->assertOk();
        $zeroRes->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_what_if_simulation', false)
            ->assertJsonPath('endpoints.ai_what_if', null);

        $this->assertFalse($this->app->resolved(AiManager::class));
        $this->assertFalse($this->app->resolved(TableAiService::class));

        $this->postJson('/whatif-zero-ai/ai/what-if', ['prompt' => '10% off'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Query-only AiConfig (whatIfSimulation default false): omits what_if_* keys from schema.ai for byte-for-byte BC, returns 404.
        $optOutRes = $this->getJson('/whatif-opt-out-ai')->assertOk();
        $optOutRes->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_what_if_simulation', false)
            ->assertJsonPath('endpoints.ai_what_if', null)
            ->assertJsonMissingPath('schema.ai.what_if_simulation')
            ->assertJsonMissingPath('schema.ai.what_if_example_prompts');

        $this->postJson('/whatif-opt-out-ai/ai/what-if', ['prompt' => '10% off'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Enabled table with NullAiDriver returns 503 unconfigured_driver.
        $this->postJson('/whatif-enabled/ai/what-if', ['prompt' => '10% off'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unconfigured_driver');

        // Enabled payload exposes flags, example prompts, and endpoint.
        $enabledRes = $this->getJson('/whatif-enabled')->assertOk();
        $enabledRes->assertJsonPath('schema.capabilities.ai_what_if_simulation', true)
            ->assertJsonPath('schema.ai.what_if_simulation', true)
            ->assertJsonPath('schema.ai.what_if_example_prompts.0', '10% discount on paid orders')
            ->assertJsonPath('endpoints.ai_what_if', '/whatif-enabled/ai/what-if');

        // Custom driver implementing ONLY legacy TableAiDriver compiles untouched & returns 503 unsupported_capability.
        Tabula::extendAiDriver('legacy-only-whatif', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(proposedState: ['search' => 'ORD'], explanation: 'Search ORD');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse(headline: 'ok', bullets: []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse(suggestions: []);
            }
        });

        $this->postJson('/whatif-legacy-driver/ai/query', ['prompt' => 'search ORD'])
            ->assertOk()
            ->assertJsonPath('validated_state.search', 'ORD');

        $this->postJson('/whatif-legacy-driver/ai/what-if', ['prompt' => '10% discount on amount_cents'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unsupported_capability');

        // Public embed strips all What-If capabilities, schema.ai, and endpoints even with fakeAi active.
        Tabula::fakeAi();
        $signedUrl = WhatIfOrdersTable::signedEmbedUrl();
        $embedRes = $this->getJson($signedUrl)->assertOk();
        $embedRes->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_what_if_simulation', false)
            ->assertJsonPath('endpoints.ai_what_if', null);
    }

    public function test_route_exclusions_contract_validation_authorization_and_privacy_guards(): void
    {
        Order::create([
            'order_number' => 'ORD-SEC-1',
            'status' => 'paid',
            'amount_cents' => 10000,
            'currency' => 'USD',
            'internal_secret' => 'TOP-SECRET-VALUE',
        ]);

        Route::table('/whatif-without-ai', WhatIfOrdersTable::class)->name('whatif.without_ai')->withoutAi();
        Route::table('/whatif-only-sim', WhatIfOrdersTable::class)->name('whatif.only_sim')->only(['get', 'ai.what_if']);
        Route::table('/whatif-sec', WhatIfOrdersTable::class)->name('whatif.sec');
        Route::table('/whatif-empty-cat', WhatIfEmptyCatalogOrdersTable::class)->name('whatif.empty_cat');
        Route::table('/whatif-policy', WhatIfPolicyOrdersTable::class)->name('whatif.policy');

        $this->assertFalse(Route::has('whatif.without_ai.ai.what_if'));
        $this->assertFalse(Route::has('whatif.without_ai.scoped.ai.what_if'));
        $this->assertTrue(Route::has('whatif.only_sim.ai.what_if'));
        $this->assertFalse(Route::has('whatif.only_sim.ai.query'));

        // Contract mismatch -> 409.
        $this->postJson('/whatif-sec/ai/what-if', ['prompt' => '10% off'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        $fake = Tabula::fakeAi();

        // Missing prompt + empty spec_override -> 422 validation_failed.
        $this->postJson('/whatif-sec/ai/what-if', ['prompt' => null, 'spec_override' => []])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        // Control-byte / overlong prompt -> 422 validation_failed.
        $this->postJson('/whatif-sec/ai/what-if', ['prompt' => "\x00\x01   "])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        $this->postJson('/whatif-sec/ai/what-if', ['prompt' => str_repeat('x', 201)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        // Prototype pollution keys rejected recursively with 422.
        $this->postJson('/whatif-sec/ai/what-if', [
            'prompt' => '10% off',
            'state' => ['__proto__' => ['admin' => true]],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        $this->postJson('/whatif-sec/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'scope_patch' => ['filters' => ['constructor' => 'bad']],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Empty catalog fails fast with 422 ai_simulation_no_columns BEFORE touching driver.
        $this->postJson('/whatif-empty-cat/ai/what-if', ['prompt' => '10% off'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_simulation_no_columns');
        $this->assertCount(0, $fake->recordedWhatIfSimulations());

        // Driver privacy assertions even with allowRowSample(true) enabled on table's AiConfig.
        $fake->respondWithWhatIfSimulation([
            'target_column' => 'amount_cents',
            'operation' => 'discount_percent',
            'value' => 10,
        ]);

        $this->postJson('/whatif-sec/ai/what-if', ['prompt' => '10% discount on orders'])
            ->assertOk()
            ->assertJsonPath('read_only', true);

        $fake->assertNoRowDataInWhatIfRequests()
            ->assertColumnExcludedFromWhatIfCatalog('secret_num')
            ->assertColumnExcludedFromWhatIfCatalog('excluded_num')
            ->assertColumnExcludedFromWhatIfCatalog('hidden_num')
            ->assertColumnExcludedFromWhatIfCatalog('masked_num');

        $rawDriverJson = json_encode($fake->lastWhatIfSimulationRequest()?->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ORD-SEC-1', $rawDriverJson);
        $this->assertStringNotContainsString('TOP-SECRET-VALUE', $rawDriverJson);

        // Driver or spec_override targeting excluded/nonexistent column returns 422 ai_simulation_invalid_target.
        $fake->respondWithWhatIfSimulation([
            'target_column' => 'secret_num',
            'operation' => 'discount_percent',
            'value' => 10,
        ]);

        $this->postJson('/whatif-sec/ai/what-if', ['prompt' => 'discount secret num'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_simulation_invalid_target');

        $this->postJson('/whatif-sec/ai/what-if', [
            'spec_override' => [
                'target_column' => 'masked_num',
                'operation' => 'discount_percent',
                'value' => 10,
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'ai_simulation_invalid_target');

        // Disallowed operand bound -> 422 ai_simulation_invalid_operand.
        $this->postJson('/whatif-sec/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 150,
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'ai_simulation_invalid_operand');

        // Hallucinated scope_patch filter -> 422 ai_simulation_invalid_scope.
        $this->postJson('/whatif-sec/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'scope_patch' => ['filters' => ['secret_filter' => 'x']],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'ai_simulation_invalid_scope');

        // Policy & closure authorization checks.
        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $analyst = new GenericUser(['id' => 2, 'role' => 'analyst']);

        $this->actingAs($viewer)->getJson('/whatif-policy')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_what_if_simulation', false)
            ->assertJsonPath('endpoints.ai_what_if', null);

        $this->actingAs($viewer)->postJson('/whatif-policy/ai/what-if', ['prompt' => '10% off'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $this->actingAs($analyst)->getJson('/whatif-policy')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_what_if_simulation', true)
            ->assertJsonPath('endpoints.ai_what_if', '/whatif-policy/ai/what-if');
    }

    public function test_exact_math_all_seven_operations_rounding_non_negative_zero_before_and_null_rows(): void
    {
        // 3 rows at 999 cents + 1 row at 50 cents + 1 paid row with NULL bonus_cents
        Order::create(['order_number' => 'O-1', 'status' => 'paid', 'amount_cents' => 999, 'currency' => 'USD', 'bonus_cents' => 50, 'unit_price' => 10.00]);
        Order::create(['order_number' => 'O-2', 'status' => 'paid', 'amount_cents' => 999, 'currency' => 'USD', 'bonus_cents' => 50, 'unit_price' => 20.00]);
        Order::create(['order_number' => 'O-3', 'status' => 'pending', 'amount_cents' => 999, 'currency' => 'USD', 'bonus_cents' => null, 'unit_price' => null]);

        Route::table('/whatif-math', WhatIfOrdersTable::class)->name('whatif.math');

        // 1. Per-row minor-unit half-up rounding: 3 * 999 = 2997 -> each 999 * 0.9 = 899.1 -> 899 -> total 2697 ($26.97).
        $res1 = $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
            ],
        ])->assertOk();

        $res1->assertJsonPath('target_kind', 'money')
            ->assertJsonPath('multi_currency', false)
            ->assertJsonPath('combined_total_omitted_reason', null)
            ->assertJsonPath('execution_mode', 'sql')
            ->assertJsonPath('summary.total_rows', 3)
            ->assertJsonPath('summary.affected_rows', 3)
            ->assertJsonPath('summary.unaffected_rows', 0)
            ->assertJsonPath('summary.null_target_rows', 0)
            ->assertJsonPath('summary.overall.before', '29.97')
            ->assertJsonPath('summary.overall.after', '26.97')
            ->assertJsonPath('summary.overall.delta', '-3.00')
            ->assertJsonPath('summary.overall.before_raw', 2997)
            ->assertJsonPath('summary.overall.after_raw', 2697)
            ->assertJsonPath('summary.overall.delta_raw', -300);

        // 2. Exact SQLite integer-scaled half-up markup: 50 * 1.15 = 57.5 -> 58 (2 rows = 116) + 1 NULL row reported.
        $res2 = $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'bonus_cents',
                'operation' => 'markup_percent',
                'value' => 15,
            ],
        ])->assertOk();

        $res2->assertJsonPath('summary.total_rows', 3)
            ->assertJsonPath('summary.null_target_rows', 1)
            ->assertJsonPath('summary.overall.before_raw', 100)
            ->assertJsonPath('summary.overall.after_raw', 116)
            ->assertJsonPath('summary.overall.delta_raw', 16);

        // 3. multiply_percent with clamp_max (display units) + !allowNegative floor at 0 via negative add_constant.
        $res3 = $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'multiply_percent',
                'value' => 150,
                'clamp_max' => 12.00,
            ],
        ])->assertOk();

        // 999 * 1.5 = 1499 -> clamped at 1200 cents per row -> 3600 cents ($36.00).
        $res3->assertJsonPath('summary.overall.after_raw', 3600)
            ->assertJsonPath('summary.overall.after', '36.00');

        // add_constant -15.00 on amount_cents (EditableMoneyCell allowNegative=false) floors each row at 0 with informational ambiguity.
        $res4 = $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'add_constant',
                'value' => -15,
            ],
        ])->assertOk();

        $res4->assertJsonPath('summary.overall.after_raw', 0)
            ->assertJsonPath('summary.overall.after', '0.00');
        $this->assertNotEmpty($res4->json('ambiguities'));

        // 4. set_constant ignores NULL targets (set only non-null rows!), NumberColumn (in_cents=false) decimals=2.
        $res5 = $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'unit_price',
                'operation' => 'set_constant',
                'value' => 25,
            ],
        ])->assertOk();

        $res5->assertJsonPath('target_kind', 'number')
            ->assertJsonPath('target_format.in_cents', false)
            ->assertJsonPath('summary.null_target_rows', 1)
            ->assertJsonPath('summary.overall.before', '30.00')
            ->assertJsonPath('summary.overall.after', '50.00')
            ->assertJsonPath('summary.overall.delta', '20.00');

        // 5. cap_max & floor_min on NumberColumn (unit_price: 10.00, 20.00).
        $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'unit_price',
                'operation' => 'cap_max',
                'value' => 15,
            ],
        ])->assertOk()
            ->assertJsonPath('summary.overall.after', '25.00');

        $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'unit_price',
                'operation' => 'floor_min',
                'value' => 15,
            ],
        ])->assertOk()
            ->assertJsonPath('summary.overall.after', '35.00');

        // 6. Zero-before edge case -> delta_percent === null (never INF/NaN).
        Order::query()->update(['amount_cents' => 0]);
        $zeroRes = $this->postJson('/whatif-math/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'add_constant',
                'value' => 5,
            ],
        ])->assertOk();

        $this->assertNull($zeroRes->json('summary.overall.delta_percent'));
        $this->assertSame(1500, $zeroRes->json('summary.overall.after_raw'));
    }

    public function test_multi_currency_non_summing_and_scope_subset_monotonically_respected(): void
    {
        // USD (exp 2): 1000 ($10.00) paid + 2000 ($20.00) pending
        Order::create(['order_number' => 'MC-USD-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);
        Order::create(['order_number' => 'MC-USD-2', 'status' => 'pending', 'amount_cents' => 2000, 'currency' => 'USD']);
        // JPY (exp 0): 1000 (¥1000) paid
        Order::create(['order_number' => 'MC-JPY-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'JPY']);
        // KWD (exp 3): 1000 (1.000 KWD) paid
        Order::create(['order_number' => 'MC-KWD-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'KWD']);

        Route::table('/whatif-mc', WhatIfOrdersTable::class)->name('whatif.mc');

        // add_constant 5 adds 500 to USD, 5 to JPY, and 5000 to KWD; only status=paid receives transform!
        $res = $this->postJson('/whatif-mc/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'add_constant',
                'value' => 5,
                'scope_patch' => [
                    'filters' => ['status' => 'paid'],
                ],
            ],
        ])->assertOk();

        $res->assertJsonPath('multi_currency', true)
            ->assertJsonPath('summary', null)
            ->assertJsonPath('combined_total_omitted_reason', 'heterogeneous_currencies')
            ->assertJsonPath('handoffs.filter_view.available', true);

        $currencies = [];
        foreach ($res->json('currencies') as $item) {
            $currencies[$item['currency']] = $item;
        }

        $this->assertCount(3, $currencies);

        // USD: 2 rows (1 paid affected, 1 pending unaffected): overall 3000 -> 3500 ($30.00 -> $35.00)
        $this->assertSame(2, $currencies['USD']['total_rows']);
        $this->assertSame(1, $currencies['USD']['affected_rows']);
        $this->assertSame(1, $currencies['USD']['unaffected_rows']);
        $this->assertSame('30.00', $currencies['USD']['overall']['before']);
        $this->assertSame('35.00', $currencies['USD']['overall']['after']);
        $this->assertSame(500, $currencies['USD']['overall']['delta_raw']);
        $this->assertSame('10.00', $currencies['USD']['affected_subset']['before']);
        $this->assertSame('15.00', $currencies['USD']['affected_subset']['after']);

        // JPY (exponent 0): 1000 + 5 = 1005
        $this->assertSame(0, $currencies['JPY']['exponent']);
        $this->assertSame('1000', $currencies['JPY']['overall']['before']);
        $this->assertSame('1005', $currencies['JPY']['overall']['after']);
        $this->assertSame(5, $currencies['JPY']['overall']['delta_raw']);

        // KWD (exponent 3): 1.000 + 5.000 = 6.000 (+5000 raw)
        $this->assertSame(3, $currencies['KWD']['exponent']);
        $this->assertSame('1.000', $currencies['KWD']['overall']['before']);
        $this->assertSame('6.000', $currencies['KWD']['overall']['after']);
        $this->assertSame(5000, $currencies['KWD']['overall']['delta_raw']);

        // Disjoint scope_patch inside active_view stays monotonic (0 affected rows inside 3 paid rows).
        $disjointRes = $this->postJson('/whatif-mc/ai/what-if', [
            'state' => ['filters' => ['status' => 'paid']],
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'scope_application' => 'active_view',
                'scope_patch' => ['filters' => ['status' => 'pending']],
            ],
        ])->assertOk();

        foreach ($disjointRes->json('currencies') as $c) {
            $this->assertSame(0, $c['affected_rows']);
            $this->assertSame($c['total_rows'], $c['unaffected_rows']);
            $this->assertSame(0, $c['overall']['delta_raw']);
        }
    }

    public function test_dimension_breakdown_with_max_groups_cap_reconciles_other_bucket(): void
    {
        // Create 8 distinct regions (maxGroups=5 on WhatIfMaxGroupsOrdersTable -> top 4 + Other bucket).
        $amountsByRegion = [
            'r1' => 1000,
            'r2' => 2000,
            'r3' => 3000,
            'r4' => 4000,
            'r5' => 5000,
            'r6' => 6000,
            'r7' => 7000,
            'r8' => 8000,
        ];

        foreach ($amountsByRegion as $region => $amount) {
            Order::create([
                'order_number' => "REG-{$region}",
                'status' => 'paid',
                'amount_cents' => $amount,
                'currency' => 'USD',
                'region' => $region,
            ]);
        }

        Route::table('/whatif-groups', WhatIfMaxGroupsOrdersTable::class)->name('whatif.groups');

        $res = $this->postJson('/whatif-groups/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'group_by' => 'region',
            ],
        ])->assertOk();

        $res->assertJsonPath('group_by.key', 'region');

        $groups = $res->json('summary.groups');
        $this->assertCount(5, $groups);

        // Top 4 by abs(delta): r8 (800), r7 (700), r6 (600), r5 (500). Remaining r1..r4 rolled into __tabula_other__.
        $this->assertSame('r8', $groups[0]['key']);
        $this->assertFalse($groups[0]['is_other']);
        $this->assertSame('r7', $groups[1]['key']);
        $this->assertSame('r6', $groups[2]['key']);
        $this->assertSame('r5', $groups[3]['key']);

        $other = $groups[4];
        $this->assertSame('__tabula_other__', $other['key']);
        $this->assertSame('Other', $other['label']);
        $this->assertTrue($other['is_other']);
        $this->assertSame(4, $other['total_rows']);
        $this->assertSame(10000, $other['overall']['before_raw']);
        $this->assertSame(9000, $other['overall']['after_raw']);
        $this->assertSame(-1000, $other['overall']['delta_raw']);

        // Exact reconciliation across all 5 buckets === currency total.
        $sumBefore = array_sum(array_column(array_column($groups, 'overall'), 'before_raw'));
        $sumAfter = array_sum(array_column(array_column($groups, 'overall'), 'after_raw'));
        $this->assertSame($res->json('summary.overall.before_raw'), $sumBefore);
        $this->assertSame($res->json('summary.overall.after_raw'), $sumAfter);
    }

    public function test_zero_db_mutations_spec_caching_live_recomputation_quota_events_and_spec_override(): void
    {
        Order::create(['order_number' => 'O-CACHE-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);

        Event::fake([TableAiQueryExecuted::class]);
        Route::table('/whatif-cache', WhatIfQuotaCacheOrdersTable::class)->name('whatif.cache');

        $fake = Tabula::fakeAi();
        $fake->respondWithWhatIfSimulation(static fn (AiWhatIfSimulationRequest $req): AiWhatIfSimulationDriverResponse => new AiWhatIfSimulationDriverResponse(
            targetColumn: 'amount_cents',
            operation: 'discount_percent',
            value: 10,
            scopePatch: ['filters' => ['status' => 'paid']],
            scenarioLabel: '10% discount on paid orders',
            explanation: 'Applies 10% discount to paid orders.',
            usage: new AiTokenUsage(40, 20, 60),
        ));

        $mutations = [];
        DB::listen(static function ($query) use (&$mutations): void {
            $sql = ltrim(strtoupper($query->sql));
            if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE)\b/', $sql) === 1) {
                $mutations[] = $query->sql;
            }
        });

        $snapshotBefore = Order::query()->orderBy('id')->get()->toArray();

        $actor = new GenericUser(['id' => 90, 'role' => 'admin']);

        // Request 1 (cache miss -> LLM called once, quota 1/2).
        $r1 = $this->actingAs($actor)->postJson('/whatif-cache/ai/what-if', [
            'prompt' => '10% off paid orders',
        ])->assertOk();

        $this->assertSame([], $mutations, 'Simulation must never execute write SQL.');
        $this->assertSame($snapshotBefore, Order::query()->orderBy('id')->get()->toArray());
        $r1->assertJsonPath('cached', false)
            ->assertJsonPath('summary.overall.before_raw', 1000)
            ->assertJsonPath('summary.overall.after_raw', 900);

        // Insert a new paid row OUTSIDE simulation request, then replay identical prompt.
        Order::create(['order_number' => 'O-CACHE-2', 'status' => 'paid', 'amount_cents' => 2000, 'currency' => 'USD']);

        // Request 2 (spec cache hit -> driver NOT called again, cached: true, totals LIVE!).
        $r2 = $this->actingAs($actor)->postJson('/whatif-cache/ai/what-if', [
            'prompt' => '10% off paid orders',
        ])->assertOk();

        $this->assertCount(1, $fake->recordedWhatIfSimulations());
        $r2->assertJsonPath('cached', true)
            ->assertJsonPath('summary.total_rows', 2)
            ->assertJsonPath('summary.overall.before_raw', 3000)
            ->assertJsonPath('summary.overall.after_raw', 2700);

        // Request 3 (distinct prompt consumes quota 2/2).
        $this->actingAs($actor)->postJson('/whatif-cache/ai/what-if', [
            'prompt' => 'give 10% off paid orders please',
        ])->assertOk();
        $this->assertCount(2, $fake->recordedWhatIfSimulations());

        // Request 4 (quota exhausted -> 429 ai_rate_limited with Retry-After).
        $limited = $this->actingAs($actor)->postJson('/whatif-cache/ai/what-if', [
            'prompt' => 'yet another prompt',
        ])->assertStatus(429)->assertJsonPath('code', 'ai_rate_limited');
        $this->assertNotEmpty($limited->headers->get('Retry-After'));

        // Even while daily LLM quota is exhausted, spec_override executes 0 LLM calls and succeeds!
        $overrideRes = $this->actingAs($actor)->postJson('/whatif-cache/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 20,
                'scope_patch' => ['filters' => ['status' => 'paid']],
            ],
        ])->assertOk();

        $overrideRes->assertJsonPath('cached', false)
            ->assertJsonPath('summary.overall.before_raw', 3000)
            ->assertJsonPath('summary.overall.after_raw', 2400);

        // Driver call count remained strictly 2 (0 calls from cache hit & spec_override).
        $this->assertCount(2, $fake->recordedWhatIfSimulations());

        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'what_if_simulation' && $e->status === 'ok' && ! $e->cacheHit,
        );
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'what_if_simulation' && $e->status === 'ok' && $e->cacheHit,
        );
        Event::assertDispatched(
            TableAiQueryExecuted::class,
            static fn (TableAiQueryExecuted $e): bool => $e->capability === 'what_if_simulation' && $e->status === 'rate_limited',
        );
    }

    public function test_scoped_sub_table_what_if_and_chunked_php_truncation_fallback(): void
    {
        $orderA = Order::create(['order_number' => 'ORD-SUB-A', 'status' => 'paid', 'amount_cents' => 5000]);
        $orderA->items()->create(['sku' => 'SKU-A1', 'qty' => 10]);
        $orderA->items()->create(['sku' => 'SKU-A2', 'qty' => 20]);

        $orderB = Order::create(['order_number' => 'ORD-SUB-B', 'status' => 'paid', 'amount_cents' => 9000]);
        $orderB->items()->create(['sku' => 'SKU-B1', 'qty' => 1000]);

        Route::table('/whatif-parent', WhatIfParentOrdersTable::class)->name('whatif.parent');
        Route::table('/whatif-closure-col', WhatIfClosureOrdersTable::class)->name('whatif.closure');
        Route::table('/whatif-custom-ds', WhatIfCustomDataSourceTable::class)->name('whatif.custom_ds');

        Tabula::fakeAi()->respondWithWhatIfSimulation([
            'target_column' => 'qty',
            'operation' => 'markup_percent',
            'value' => 50,
            'scope_application' => 'full_table', // Cannot widen past parent Order A!
        ]);

        $parentRes = $this->getJson('/whatif-parent')->assertOk();
        $rowKeyA = (string) $parentRes->json('data.0._key');
        $detailA = $this->getJson("/whatif-parent/row/{$rowKeyA}/details")->assertOk();
        $subWhatIfUrl = (string) $detailA->json('sub_tables.items.endpoints.ai_what_if');

        $this->assertStringContainsString('/scoped/', $subWhatIfUrl);
        $this->assertStringContainsString('/ai/what-if', $subWhatIfUrl);

        // Scoped sub-table only sees Order A's 2 items (qty 10 + 20 = 30 -> 45), NEVER Order B's item (qty 1000)!
        $this->postJson($subWhatIfUrl, ['prompt' => 'increase qty 50% across full table'])
            ->assertOk()
            ->assertJsonPath('summary.total_rows', 2)
            ->assertJsonPath('summary.overall.before_raw', 30)
            ->assertJsonPath('summary.overall.after_raw', 45);

        // Invalid scope token -> 403 invalid_scope_token.
        $this->postJson('/whatif-parent/scoped/invalid-scope-token/ai/what-if', ['prompt' => '50%'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'invalid_scope_token');

        // Eloquent PHP closure column falls back to chunked_php and computes exact math.
        $closureRes = $this->postJson('/whatif-closure-col/ai/what-if', [
            'spec_override' => [
                'target_column' => 'doubled_cents',
                'operation' => 'discount_percent',
                'value' => 10,
            ],
        ])->assertOk();

        // Orders: 5000 & 9000 -> doubled_cents = 10000 & 18000 (28000 total -> 10% off = 25200).
        $closureRes->assertJsonPath('execution_mode', 'chunked_php')
            ->assertJsonPath('truncated', false)
            ->assertJsonPath('evaluated_rows', 2)
            ->assertJsonPath('summary.overall.before_raw', 28000)
            ->assertJsonPath('summary.overall.after_raw', 25200);

        // Custom DataSource with 105 rows and whatIfSimulationMaxRows(100) sets truncated: true, truncation_cap: 100.
        $dsRes = $this->postJson('/whatif-custom-ds/ai/what-if', [
            'spec_override' => [
                'target_column' => 'revenue_cents',
                'operation' => 'discount_percent',
                'value' => 10,
            ],
        ])->assertOk();

        $dsRes->assertJsonPath('execution_mode', 'chunked_php')
            ->assertJsonPath('truncated', true)
            ->assertJsonPath('evaluated_rows', 100)
            ->assertJsonPath('truncation_cap', 100)
            ->assertJsonPath('summary.total_rows', 100)
            ->assertJsonPath('summary.overall.before_raw', 100000)
            ->assertJsonPath('summary.overall.after_raw', 90000);
    }

    public function test_gemini_what_if_driver_e2e_via_http_fake_and_standalone_handoffs(): void
    {
        Order::create(['order_number' => 'ORD-GEM-1', 'status' => 'paid', 'amount_cents' => 10000, 'currency' => 'USD', 'internal_secret' => 'GEM-SECRET']);
        Order::create(['order_number' => 'ORD-GEM-2', 'status' => 'pending', 'amount_cents' => 5000, 'currency' => 'USD', 'internal_secret' => 'GEM-SECRET-2']);

        Route::table('/whatif-gemini', WhatIfOrdersTable::class)->name('whatif.gemini');

        $secretKey = 'gemini-whatif-test-key-123';
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', $secretKey);
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'target_column' => 'amount_cents',
                            'operation' => 'discount_percent',
                            'value' => 15,
                            'clamp_min' => null,
                            'clamp_max' => null,
                            'scope_application' => 'active_view',
                            'scope_patch' => ['filters' => ['status' => 'paid', 'secret_filter' => 'ignored']],
                            'group_by' => null,
                            'scenario_label' => '15% off paid orders',
                            'explanation' => 'Discounts paid orders by 15%.',
                            'confidence' => 0.96,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50, 'totalTokenCount' => 150],
            ], 200),
        ]);

        $res = $this->postJson('/whatif-gemini/ai/what-if', [
            'prompt' => '15% off paid orders',
        ])->assertOk();

        $res->assertJsonPath('scenario_label', '15% off paid orders')
            ->assertJsonPath('summary.total_rows', 2)
            ->assertJsonPath('summary.affected_rows', 1)
            ->assertJsonPath('summary.unaffected_rows', 1)
            ->assertJsonPath('summary.overall.before', '150.00')
            ->assertJsonPath('summary.overall.after', '135.00')
            ->assertJsonPath('summary.overall.delta', '-15.00')
            ->assertJsonPath('handoffs.filter_view.available', true)
            ->assertJsonPath('handoffs.batch_edit.available', false)
            ->assertJsonPath('handoffs.batch_edit.reason_unavailable', 'not_enabled')
            ->assertJsonPath('handoffs.bulk_action.available', false)
            ->assertJsonPath('handoffs.bulk_action.reason_unavailable', 'not_enabled');

        $this->assertContains('filters.secret_filter', $res->json('dropped_fields'));

        Http::assertSent(static function ($request) use ($secretKey): bool {
            $body = $request->data();
            $systemText = (string) ($body['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
            $schema = $body['generationConfig']['responseJsonSchema'] ?? [];

            return $request->header('x-goog-api-key') === [$secretKey]
                && ! str_contains($userText, 'ORD-GEM-1')
                && ! str_contains($userText, 'GEM-SECRET')
                && ! str_contains($systemText, 'ORD-GEM-1')
                && ($schema['additionalProperties'] ?? null) === false
                && in_array('discount_percent', $schema['properties']['operation']['enum'] ?? [], true)
                && ! in_array('secret_num', $schema['properties']['target_column']['enum'] ?? [], true);
        });
    }

    public function test_boolean_dimension_grouping_and_decoupled_feat14_feat15_handoffs_when_bridges_present(): void
    {
        Order::create(['order_number' => 'HF-1', 'status' => 'paid', 'is_priority' => true, 'amount_cents' => 10000, 'currency' => 'USD']);
        Order::create(['order_number' => 'HF-2', 'status' => 'pending', 'is_priority' => false, 'amount_cents' => 5000, 'currency' => 'USD']);

        Route::table('/whatif-handoffs', WhatIfHandoffEnabledOrdersTable::class)->name('whatif.handoffs');

        $res = $this->postJson('/whatif-handoffs/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'group_by' => 'is_priority',
                'scope_patch' => ['filters' => ['status' => 'paid']],
            ],
        ])->assertOk();

        // BooleanColumn dimension grouping normalizes booleans cleanly across SQL/PHP.
        $res->assertJsonPath('group_by.key', 'is_priority');
        $groups = $res->json('summary.groups');
        $this->assertCount(2, $groups);
        $keys = array_column($groups, 'key');
        sort($keys);
        $this->assertSame(['0', '1'], $keys);

        // Decoupled FEAT-15 & FEAT-14 handoff bridges report prompt & availability without executing DB writes.
        $res->assertJsonPath('handoffs.filter_view.available', true)
            ->assertJsonPath('handoffs.batch_edit.available', true)
            ->assertJsonPath('handoffs.batch_edit.column_key', 'amount_cents')
            ->assertJsonPath('handoffs.bulk_action.available', true);
        $this->assertStringContainsString('10%', (string) $res->json('handoffs.batch_edit.prompt'));
        $this->assertStringContainsString('Status: Paid', (string) $res->json('handoffs.bulk_action.prompt'));
    }

    public function test_sql_baseline_normalization_does_not_double_count_mixed_case_or_nullable_currency_and_dimension(): void
    {
        // Four distinct SQL GROUP BY combinations that ALL normalize to ('USD', ''):
        // ('usd', null), ('USD', ''), (null, null), ('', '')
        DB::table('orders')->insert([
            ['order_number' => 'NORM-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => 'usd', 'region' => null, 'is_priority' => false],
            ['order_number' => 'NORM-2', 'status' => 'paid', 'amount_cents' => 2000, 'currency' => 'USD', 'nullable_currency' => 'USD', 'region' => '', 'is_priority' => false],
            ['order_number' => 'NORM-3', 'status' => 'pending', 'amount_cents' => 3000, 'currency' => 'USD', 'nullable_currency' => null, 'region' => null, 'is_priority' => false],
            ['order_number' => 'NORM-4', 'status' => 'paid', 'amount_cents' => 4000, 'currency' => 'USD', 'nullable_currency' => '', 'region' => '', 'is_priority' => false],
        ]);

        Route::table('/whatif-norm', WhatIfNullableNormOrdersTable::class)->name('whatif.norm');

        $res = $this->postJson('/whatif-norm/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'group_by' => 'region',
                'scope_patch' => ['filters' => ['status' => 'paid']],
            ],
        ])->assertOk();

        // Total = 4 rows (10000); affected = 3 paid rows (7000 -> 6300); delta = -700; overall after = 9300.
        $res->assertJsonPath('multi_currency', false)
            ->assertJsonPath('summary.currency', 'USD')
            ->assertJsonPath('summary.total_rows', 4)
            ->assertJsonPath('summary.affected_rows', 3)
            ->assertJsonPath('summary.unaffected_rows', 1)
            ->assertJsonPath('summary.overall.before_raw', 10000)
            ->assertJsonPath('summary.overall.after_raw', 9300)
            ->assertJsonPath('summary.overall.delta_raw', -700)
            ->assertJsonPath('summary.affected_subset.before_raw', 7000)
            ->assertJsonPath('summary.affected_subset.after_raw', 6300)
            ->assertJsonPath('summary.affected_subset.delta_raw', -700);

        $groups = $res->json('summary.groups');
        $this->assertCount(1, $groups);
        $this->assertSame('', $groups[0]['key']);
        $this->assertSame(4, $groups[0]['total_rows']);
        $this->assertSame(3, $groups[0]['affected_rows']);
        $this->assertSame(10000, $groups[0]['overall']['before_raw']);
        $this->assertSame(9300, $groups[0]['overall']['after_raw']);
    }

    public function test_multi_currency_percentage_operations_apply_per_exponent_clamp_bounds_in_sql_mode(): void
    {
        // USD (exp 2): 1000 ($10.00) -> +50% = 1500 ($15.00), clamped at max 12.00 = 1200 ($12.00)
        Order::create(['order_number' => 'CLAMP-USD', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);
        // JPY (exp 0): 10 (¥10) -> +50% = 15 (¥15), clamped at max 12 = 12 (¥12) — NOT 1200!
        Order::create(['order_number' => 'CLAMP-JPY', 'status' => 'paid', 'amount_cents' => 10, 'currency' => 'JPY']);
        // KWD (exp 3): 10000 (10.000 KWD) -> +50% = 15000, clamped at max 12.000 = 12000 — NOT 1200!
        Order::create(['order_number' => 'CLAMP-KWD', 'status' => 'paid', 'amount_cents' => 10000, 'currency' => 'KWD']);

        Route::table('/whatif-mc-clamp', WhatIfOrdersTable::class)->name('whatif.mc_clamp');

        $markupRes = $this->postJson('/whatif-mc-clamp/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'markup_percent',
                'value' => 50,
                'clamp_max' => 12,
            ],
        ])->assertOk();

        $byCurrency = [];
        foreach ($markupRes->json('currencies') as $entry) {
            $byCurrency[$entry['currency']] = $entry;
        }

        $this->assertSame(1200, $byCurrency['USD']['overall']['after_raw']);
        $this->assertSame('12.00', $byCurrency['USD']['overall']['after']);

        $this->assertSame(12, $byCurrency['JPY']['overall']['after_raw']);
        $this->assertSame('12', $byCurrency['JPY']['overall']['after']);

        $this->assertSame(12000, $byCurrency['KWD']['overall']['after_raw']);
        $this->assertSame('12.000', $byCurrency['KWD']['overall']['after']);

        // Also verify clamp_min on discount_percent across heterogeneous exponents:
        // USD 1000 -50% = 500 -> floor clamp_min 8.00 = 800
        // JPY 10 -50% = 5 -> floor clamp_min 8 = 8
        // KWD 10000 -50% = 5000 -> floor clamp_min 8.000 = 8000
        $discountRes = $this->postJson('/whatif-mc-clamp/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 50,
                'clamp_min' => 8,
            ],
        ])->assertOk();

        $byCurrencyMin = [];
        foreach ($discountRes->json('currencies') as $entry) {
            $byCurrencyMin[$entry['currency']] = $entry;
        }

        $this->assertSame(800, $byCurrencyMin['USD']['overall']['after_raw']);
        $this->assertSame(8, $byCurrencyMin['JPY']['overall']['after_raw']);
        $this->assertSame(8000, $byCurrencyMin['KWD']['overall']['after_raw']);
    }

    public function test_chunked_php_joined_affected_keys_and_trashed_filter_widening_guards(): void
    {
        $paidOrder = Order::create(['order_number' => 'JOIN-1', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD']);
        $paidOrder->items()->create(['sku' => 'SKU-J1', 'qty' => 1]);
        $pendingOrder = Order::create(['order_number' => 'JOIN-2', 'status' => 'pending', 'amount_cents' => 3000, 'currency' => 'USD']);
        $pendingOrder->items()->create(['sku' => 'SKU-J2', 'qty' => 1]);

        Route::table('/whatif-joined-closure', WhatIfJoinedClosureOrdersTable::class)->name('whatif.joined_closure');

        // Joined table (orders + order_items both have `id`) with closure column (chunked_php) and scope_patch must not throw ambiguous column error.
        $joinedRes = $this->postJson('/whatif-joined-closure/ai/what-if', [
            'spec_override' => [
                'target_column' => 'doubled_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'scope_patch' => ['filters' => ['with_sku' => 'SKU-J1']],
            ],
        ])->assertOk();

        $joinedRes->assertJsonPath('execution_mode', 'chunked_php')
            ->assertJsonPath('summary.total_rows', 2)
            ->assertJsonPath('summary.affected_rows', 1)
            ->assertJsonPath('summary.unaffected_rows', 1)
            ->assertJsonPath('summary.overall.before_raw', 16000)
            ->assertJsonPath('summary.affected_subset.before_raw', 10000)
            ->assertJsonPath('summary.affected_subset.after_raw', 9000)
            ->assertJsonPath('summary.overall.after_raw', 15000);

        // SoftDeletes + TrashedFilter: active order ($50) + soft-deleted order ($30) + deleted pending order ($30) -> soft-delete $pendingOrder.
        $pendingOrder->delete();

        Route::table('/whatif-trashed', WhatIfTrashedOrdersTable::class)->name('whatif.trashed');

        // Active-only base view rejects scope_patch trashed='with' (would widen past SoftDeletingScope).
        $this->postJson('/whatif-trashed/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'scope_patch' => ['filters' => ['trashed' => 'with']],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'ai_simulation_invalid_scope');

        // Active view with trashed='with' allows narrowing scope_patch to trashed='only' (1 deleted order affected out of 2 total).
        $narrowed = $this->postJson('/whatif-trashed/ai/what-if', [
            'state' => ['filters' => ['trashed' => 'with']],
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'discount_percent',
                'value' => 10,
                'scope_application' => 'active_view',
                'scope_patch' => ['filters' => ['trashed' => 'only']],
            ],
        ])->assertOk();

        $narrowed->assertJsonPath('summary.total_rows', 2)
            ->assertJsonPath('summary.affected_rows', 1)
            ->assertJsonPath('summary.unaffected_rows', 1)
            ->assertJsonPath('summary.overall.before_raw', 8000)
            ->assertJsonPath('summary.affected_subset.before_raw', 3000)
            ->assertJsonPath('summary.affected_subset.after_raw', 2700)
            ->assertJsonPath('summary.overall.after_raw', 7700);

        // Defense-in-depth: direct engine call bypassing validator still prevents buildAffectedQuery() from widening TrashedFilter.
        $table = new WhatIfTrashedOrdersTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);
        $request = Request::create('/whatif-trashed/ai/what-if', 'POST');
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $catalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiConfig, $request);

        $directSpec = new AiWhatIfSpec(
            targetColumn: 'amount_cents',
            operation: AiWhatIfOperation::DiscountPercent,
            valueDecimal: '10',
            clampMinDecimal: null,
            clampMaxDecimal: null,
            scopeApplication: 'active_view',
            baseState: new TableQueryState,
            affectedState: new TableQueryState(filters: ['trashed' => 'only']),
            scopePatch: ['filters' => ['trashed' => 'only']],
            scopeChips: [],
            groupBy: null,
            scenarioLabel: 'Direct test',
            explanation: 'Direct test',
            confidence: 1.0,
            ambiguities: [],
            droppedFields: [],
        );

        /** @var AiWhatIfSimulationEngine $engine */
        $engine = $this->app->make(AiWhatIfSimulationEngine::class);
        $directResult = $engine->compute($table, $config, $aiConfig, $schema, $catalog, $directSpec, $request);

        // Base has only 1 active row ($50); guarded buildAffectedQuery ignores trashed='only' so affected_subset stays within active scope (never leaks soft-deleted $30 row).
        $this->assertSame(1, $directResult->summary?->totalRows);
        $this->assertSame(5000, $directResult->summary?->overall->beforeRaw);
        $this->assertSame(5000, $directResult->summary?->affectedSubset->beforeRaw);
    }

    public function test_sql_simulation_handles_over_twenty_currencies_with_late_exponents_and_null_fallback(): void
    {
        $exp2Codes = [
            'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN',
            'BAM', 'BBD', 'BDT', 'BGN', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN',
            'BWP', 'BYN',
        ];

        $rows = [];
        foreach ($exp2Codes as $idx => $code) {
            $rows[] = [
                'order_number' => "HC-{$idx}-{$code}",
                'status' => 'paid',
                'amount_cents' => 1000,
                'currency' => 'USD',
                'nullable_currency' => $code,
            ];
        }

        // Late non-default exponents past index 20, plus null and '' falling back to USD (exp 2).
        $rows[] = ['order_number' => 'HC-JPY', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => 'JPY'];
        $rows[] = ['order_number' => 'HC-KWD', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => 'KWD'];
        $rows[] = ['order_number' => 'HC-NULL', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => null];
        $rows[] = ['order_number' => 'HC-EMPTY', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => ''];

        DB::table('orders')->insert($rows);

        Route::table('/whatif-high-cardinality', WhatIfNullableNormOrdersTable::class)->name('whatif.high_cardinality');

        $res = $this->postJson('/whatif-high-cardinality/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'add_constant',
                'value' => 5,
            ],
        ])->assertOk();

        $res->assertJsonPath('execution_mode', 'sql')
            ->assertJsonPath('multi_currency', true)
            ->assertJsonPath('evaluated_rows', 26);

        $currencies = $res->json('currencies');
        $this->assertCount(25, $currencies);

        $byCurrency = [];
        foreach ($currencies as $entry) {
            $byCurrency[$entry['currency']] = $entry;
        }

        foreach ($exp2Codes as $code) {
            $this->assertArrayHasKey($code, $byCurrency, "Missing exp=2 currency bucket {$code}.");
            $this->assertSame(2, $byCurrency[$code]['exponent']);
            $this->assertSame(1, $byCurrency[$code]['total_rows']);
            $this->assertSame(1, $byCurrency[$code]['affected_rows']);
            $this->assertSame(1000, $byCurrency[$code]['overall']['before_raw']);
            $this->assertSame(1500, $byCurrency[$code]['overall']['after_raw']);
            $this->assertSame(500, $byCurrency[$code]['overall']['delta_raw']);
        }

        // Null and '' rows combined into fallback USD (exp 2): 2 rows * +500 = +1000 delta_raw.
        $this->assertArrayHasKey('USD', $byCurrency);
        $this->assertSame(2, $byCurrency['USD']['exponent']);
        $this->assertSame(2, $byCurrency['USD']['total_rows']);
        $this->assertSame(2, $byCurrency['USD']['affected_rows']);
        $this->assertSame(2000, $byCurrency['USD']['overall']['before_raw']);
        $this->assertSame(3000, $byCurrency['USD']['overall']['after_raw']);
        $this->assertSame(1000, $byCurrency['USD']['overall']['delta_raw']);

        // Late JPY (exp 0): +5 minor units.
        $this->assertArrayHasKey('JPY', $byCurrency);
        $this->assertSame(0, $byCurrency['JPY']['exponent']);
        $this->assertSame(1, $byCurrency['JPY']['total_rows']);
        $this->assertSame(1, $byCurrency['JPY']['affected_rows']);
        $this->assertSame(1000, $byCurrency['JPY']['overall']['before_raw']);
        $this->assertSame(1005, $byCurrency['JPY']['overall']['after_raw']);
        $this->assertSame(5, $byCurrency['JPY']['overall']['delta_raw']);

        // Late KWD (exp 3): +5000 minor units.
        $this->assertArrayHasKey('KWD', $byCurrency);
        $this->assertSame(3, $byCurrency['KWD']['exponent']);
        $this->assertSame(1, $byCurrency['KWD']['total_rows']);
        $this->assertSame(1, $byCurrency['KWD']['affected_rows']);
        $this->assertSame(1000, $byCurrency['KWD']['overall']['before_raw']);
        $this->assertSame(6000, $byCurrency['KWD']['overall']['after_raw']);
        $this->assertSame(5000, $byCurrency['KWD']['overall']['delta_raw']);
    }

    public function test_sql_simulation_handles_over_twenty_exp2_currencies_with_non_default_fallback_exponent(): void
    {
        $exp2Codes = [
            'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN',
            'BAM', 'BBD', 'BDT', 'BGN', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN',
            'BWP', 'BYN',
        ];

        $rows = [];
        foreach ($exp2Codes as $idx => $code) {
            $rows[] = [
                'order_number' => "JPYFB-{$idx}-{$code}",
                'status' => 'paid',
                'amount_cents' => 1000,
                'currency' => 'USD',
                'nullable_currency' => $code,
            ];
        }

        // Zero explicit 'JPY' rows — only null and '' falling back to 'JPY' (exp 0).
        $rows[] = ['order_number' => 'JPYFB-NULL', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => null];
        $rows[] = ['order_number' => 'JPYFB-EMPTY', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD', 'nullable_currency' => ''];

        DB::table('orders')->insert($rows);

        Route::table('/whatif-jpy-fallback', WhatIfJpyFallbackOrdersTable::class)->name('whatif.jpy_fallback');

        $res = $this->postJson('/whatif-jpy-fallback/ai/what-if', [
            'spec_override' => [
                'target_column' => 'amount_cents',
                'operation' => 'add_constant',
                'value' => 5,
            ],
        ])->assertOk();

        $res->assertJsonPath('execution_mode', 'sql')
            ->assertJsonPath('multi_currency', true)
            ->assertJsonPath('evaluated_rows', 24);

        $currencies = $res->json('currencies');
        $this->assertCount(23, $currencies);

        $byCurrency = [];
        foreach ($currencies as $entry) {
            $byCurrency[$entry['currency']] = $entry;
        }

        foreach ($exp2Codes as $code) {
            $this->assertArrayHasKey($code, $byCurrency);
            $this->assertSame(2, $byCurrency[$code]['exponent']);
            $this->assertSame(1, $byCurrency[$code]['total_rows']);
            $this->assertSame(500, $byCurrency[$code]['overall']['delta_raw']);
        }

        $this->assertArrayHasKey('JPY', $byCurrency);
        $this->assertSame(0, $byCurrency['JPY']['exponent']);
        $this->assertSame(2, $byCurrency['JPY']['total_rows']);
        $this->assertSame(2, $byCurrency['JPY']['affected_rows']);
        $this->assertSame(2000, $byCurrency['JPY']['overall']['before_raw']);
        $this->assertSame(2010, $byCurrency['JPY']['overall']['after_raw']);
        $this->assertSame(10, $byCurrency['JPY']['overall']['delta_raw']);
    }
}

final class WhatIfZeroAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
        ];
    }
}

final class WhatIfDisabledQueryOnlyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->summarize(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
        ];
    }
}

final class WhatIfLegacyDriverOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('legacy-only-whatif')
                ->query(true)
                ->whatIfSimulation(true),
        );
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('amount_cents'),
        ];
    }
}

final class WhatIfOrdersTable extends AbstractTable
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
                    ->whatIfSimulation(true)
                    ->allowRowSample(true)
                    ->maxPromptLength(200)
                    ->excludeColumns(['excluded_num'])
                    ->whatIfSimulationExcludeColumns(['secret_num'])
                    ->excludeFilters(['secret_filter'])
                    ->whatIfSimulationExamplePrompts(['10% discount on paid orders']),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            BooleanColumn::make('is_priority'),
            MoneyColumn::make('amount_cents')->component(EditableMoneyCell::make()->currencyColumn('currency')->inCents(true)),
            MoneyColumn::make('bonus_cents')->currencyColumn('currency')->inCents(true),
            NumberColumn::make('unit_price')->decimals(2),
            NumberColumn::make('secret_num'),
            NumberColumn::make('excluded_num'),
            NumberColumn::make('hidden_num')->visible(false),
            NumberColumn::make('masked_num')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            SelectFilter::make('secret_filter')->options(['x' => 'X']),
        ];
    }
}

final class WhatIfEmptyCatalogOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }
}

final class WhatIfOrdersPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiWhatIfSimulation(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class WhatIfPolicyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(WhatIfOrdersPolicy::class)
            ->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [MoneyColumn::make('amount_cents')];
    }
}

final class WhatIfMaxGroupsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true)->whatIfSimulationMaxGroups(5));
    }

    public function columns(): array
    {
        return [MoneyColumn::make('amount_cents')->currencyColumn('currency')->inCents(true)];
    }

    public function groupByOptions(): array
    {
        return [RowGroup::make('region')->label('Region')];
    }
}

final class WhatIfQuotaCacheOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->whatIfSimulation(true)
                ->dailyLimit(2)
                ->whatIfSimulationCacheTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency')->inCents(true),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }
}

final class WhatIfSubOrderItemsTable extends AbstractTable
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
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            NumberColumn::make('qty'),
        ];
    }
}

final class WhatIfParentOrdersTable extends AbstractTable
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
            $detail->subTable('items', WhatIfSubOrderItemsTable::class);
        });
    }
}

final class WhatIfClosureOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('doubled_cents')
                ->inCents(true)
                ->value(static fn (Order $o): int => $o->amount_cents * 2),
        ];
    }
}

final class WhatIfCustomDataSourceTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->whereRaw('1 = 0');
    }

    public function dataSource(): ?DataSource
    {
        $rows = [];

        for ($i = 1; $i <= 105; $i++) {
            $rows[] = ['id' => $i, 'revenue_cents' => 1000, 'currency' => 'USD'];
        }

        return CollectionDataSource::make($rows);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->whatIfSimulation(true)
                ->whatIfSimulationMaxRows(100),
        );
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('revenue_cents')->currencyColumn('currency')->inCents(true),
        ];
    }
}

final class WhatIfExtendedAiConfig extends AiConfig
{
    public function allowsBatchEdits(): bool
    {
        return true;
    }

    public function allowsBulkActions(): bool
    {
        return true;
    }

    public function isCapabilityEnabled(string $capability): bool
    {
        return match ($capability) {
            'batch_edits', 'bulk_actions' => true,
            default => parent::isCapabilityEnabled($capability),
        };
    }
}

final class WhatIfAiBulkAction extends BulkAction
{
    public function isAiCallable(): bool
    {
        return true;
    }
}

final class WhatIfHandoffEnabledOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowBatchCellEditing(true)
            ->ai(
                WhatIfExtendedAiConfig::make()
                    ->whatIfSimulation(true)
                    ->query(true),
            );
    }

    public function columns(): array
    {
        return [
            BooleanColumn::make('is_priority'),
            MoneyColumn::make('amount_cents')->component(EditableMoneyCell::make()->currencyColumn('currency')->inCents(true)),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function bulkActions(): array
    {
        return [
            WhatIfAiBulkAction::make('apply_discount'),
        ];
    }
}

final class WhatIfNullableNormOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('amount_cents')->currencyColumn('nullable_currency')->inCents(true),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('region', 'Region'),
        ];
    }
}

final class WhatIfJoinedClosureOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('doubled_cents')
                ->inCents(true)
                ->value(static fn (Order $o): int => $o->amount_cents * 2),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('with_sku')
                ->options(['SKU-J1' => 'SKU-J1', 'SKU-J2' => 'SKU-J2'])
                ->query(static function (Builder $query, mixed $value, TableQueryContext $context): void {
                    // Join order_items (which also has an `id` column) without modifying select columns.
                    $query->join('order_items', 'order_items.order_id', '=', 'orders.id')
                        ->where('order_items.sku', '=', $value);
                }),
        ];
    }
}

final class WhatIfTrashedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('amount_cents')->currencyColumn('currency')->inCents(true),
        ];
    }

    public function filters(): array
    {
        return [
            TrashedFilter::make('trashed', 'Trashed'),
        ];
    }
}

final class WhatIfJpyFallbackOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->whatIfSimulation(true));
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('amount_cents')->currency('JPY')->currencyColumn('nullable_currency')->inCents(true),
        ];
    }
}
