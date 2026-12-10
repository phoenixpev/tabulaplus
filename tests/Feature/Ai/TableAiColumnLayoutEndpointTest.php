<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiColumnLayoutEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_payload_capabilities_auto_gating_and_public_embed_stripping(): void
    {
        Route::table('/orders-layout-default', LayoutDisabledAiTable::class)->name('orders.layout_default');
        Route::table('/orders-layout-enabled', LayoutEnabledAiTable::class)->name('orders.layout_enabled');
        Route::table('/orders-layout-all-off', LayoutAllCapsOffAiTable::class)->name('orders.layout_all_off');

        // Default AiConfig omits columnLayout -> false while wrap_toggle remains true.
        $this->getJson('/orders-layout-default')->assertOk()
            ->assertJsonPath('schema.capabilities.wrap_toggle', true)
            ->assertJsonPath('schema.capabilities.ai_column_layout', false)
            ->assertJsonPath('schema.ai.column_layout', false);

        // Opt-in columnLayout(true) emits true when at least one TableConfig layout toggle is active.
        $this->getJson('/orders-layout-enabled')->assertOk()
            ->assertJsonPath('schema.capabilities.wrap_toggle', true)
            ->assertJsonPath('schema.capabilities.ai_column_layout', true)
            ->assertJsonPath('schema.ai.column_layout', true);

        // Disabling all four TableConfig layout toggles auto-disables ai_column_layout.
        $this->getJson('/orders-layout-all-off')->assertOk()
            ->assertJsonPath('schema.capabilities.wrap_toggle', false)
            ->assertJsonPath('schema.capabilities.ai_column_layout', false)
            ->assertJsonPath('schema.ai.column_layout', false);

        // Public embed forces ai_column_layout === false and schema.ai === null.
        Tabula::fakeAi();
        $signedUrl = LayoutEnabledAiTable::signedEmbedUrl();
        $this->getJson($signedUrl)->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_column_layout', false)
            ->assertJsonPath('endpoints.ai_query', null);
    }

    public function test_pure_layout_endpoint_validation_caching_and_multi_actor_isolation(): void
    {
        Route::table('/orders-layout-api', LayoutEnabledAiTable::class)->name('orders.layout_api');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: [],
            explanation: 'Pinning Order # left and switching to compact density.',
            confidence: 0.96,
            uiPatch: [
                'move_columns_first' => ['order_number', 'amount_cents'],
                'pin_left' => ['order_number', 'notes'],
                'density' => 'compact',
                'column_wrap' => ['notes' => 'wrap'],
            ],
        ));

        Event::fake([TableAiQueryExecuted::class]);

        // Invalid ui_state rejected cleanly with 422 before hitting AI driver.
        $this->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Compact density',
            'ui_state' => [
                'density' => 'ultra',
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        $this->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Wrap notes',
            'ui_state' => [
                'column_wrap' => ['notes' => 'ellipsis'],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        $this->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Reorder',
            'ui_state' => [
                'column_order' => [str_repeat('a', 129)],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        $this->assertCount(0, $fake->recordedQueries());

        // Valid pure layout query with prototype pollution inside ui_state returns 200, drops non-pinnable 'notes', and strips __proto__.
        $viewer = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $res1 = $this->actingAs($viewer)->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Pin order number left and compact density',
            'state' => ['per_page' => 25],
            'ui_state' => [
                '__proto__' => ['polluted' => true],
                'column_order' => ['status', 'order_number', 'amount_cents', 'notes', 'internal_secret'],
                'column_pinning' => ['left' => ['notes'], 'right' => []],
                'density' => 'comfortable',
                'wrap' => 'truncate',
                'column_wrap' => ['notes' => 'truncate', '__proto__' => 'wrap'],
            ],
        ])->assertOk();

        $res1->assertJsonPath('cached', false)
            ->assertJsonPath('patch', [])
            ->assertJsonPath('validated_state.per_page', 25)
            ->assertJsonPath('ui_patch.move_columns_first', ['order_number', 'amount_cents'])
            ->assertJsonPath('ui_patch.pin_left', ['order_number'])
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('ui_patch.column_wrap.notes', 'wrap')
            ->assertJsonPath('dropped_fields', ['ui_patch.pin_left.notes']);

        $fake->assertColumnNotExposedInSchema('internal_secret')
            ->assertColumnNotExposedInSchema('hidden_col')
            ->assertColumnNotExposedInSchema('excluded_col')
            ->assertColumnNotExposedInSchema('admin_col');

        $lastReq = $fake->lastQueryRequest();
        $this->assertNotNull($lastReq);
        $this->assertArrayNotHasKey('__proto__', $lastReq->currentUiState);
        $this->assertSame(['order_number', 'amount_cents', 'notes', 'status'], array_values(array_intersect(['order_number', 'amount_cents', 'notes', 'status'], $lastReq->currentUiState['column_order'])));
        $this->assertNotContains('internal_secret', $lastReq->currentUiState['column_order']);
        $this->assertArrayNotHasKey('column_pinning', $lastReq->currentUiState);
        $this->assertArrayNotHasKey('__proto__', $lastReq->currentUiState['column_wrap']);

        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'query'
                && $event->status === 'ok'
                && ! $event->cacheHit
                && $event->droppedFields === ['ui_patch.pin_left.notes'];
        });

        // Identical request hits cache and hydrates ui_patch + applied_chips with cached: true.
        $res2 = $this->actingAs($viewer)->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Pin order number left and compact density',
            'state' => ['per_page' => 25],
            'ui_state' => [
                'column_order' => ['status', 'order_number', 'amount_cents', 'notes'],
                'column_pinning' => ['left' => [], 'right' => []],
                'density' => 'comfortable',
                'wrap' => 'truncate',
                'column_wrap' => ['notes' => 'truncate'],
            ],
        ])->assertOk();

        $res2->assertJsonPath('cached', true)
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('ui_patch.pin_left', ['order_number']);
        $this->assertCount(1, $fake->recordedQueries());

        // Distinct ui_state misses cache and calls driver again.
        $this->actingAs($viewer)->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Pin order number left and compact density',
            'state' => ['per_page' => 25],
            'ui_state' => [
                'column_order' => ['amount_cents', 'order_number', 'status', 'notes'],
                'density' => 'spacious',
            ],
        ])->assertOk()->assertJsonPath('cached', false);
        $this->assertCount(2, $fake->recordedQueries());

        // Distinct actor with extra column permission ('admin_col') gets isolated schema_hash and misses cache.
        $admin = new GenericUser(['id' => 20, 'role' => 'admin']);
        $adminRes = $this->actingAs($admin)->postJson('/orders-layout-api/ai/query', [
            'prompt' => 'Pin order number left and compact density',
            'state' => ['per_page' => 25],
            'ui_state' => [
                'column_order' => ['status', 'order_number', 'amount_cents', 'notes'],
                'density' => 'comfortable',
                'wrap' => 'truncate',
                'column_wrap' => ['notes' => 'truncate'],
            ],
        ])->assertOk()->assertJsonPath('cached', false);

        $this->assertNotSame($res1->json('schema_hash'), $adminRes->json('schema_hash'));
        $this->assertCount(3, $fake->recordedQueries());

        // Octane WeakMap isolation across two separate Request instances with distinct users.
        $sanitizer = new AiSchemaSanitizer;
        $table = new LayoutEnabledAiTable;
        $tableConfig = $table->resolveConfig();
        $aiConfig = $tableConfig->getAiConfig();
        $this->assertNotNull($aiConfig);

        $guestReq = Request::create('/orders-layout-api');
        $adminReq = Request::create('/orders-layout-api');
        $adminReq->setUserResolver(static fn (): GenericUser => $admin);

        $guestAiSchema = $sanitizer->buildSchema($table, $tableConfig, $aiConfig, $guestReq);
        $adminAiSchema = $sanitizer->buildSchema($table, $tableConfig, $aiConfig, $adminReq);

        $this->assertNotContains('admin_col', $guestAiSchema->orderableColumns);
        $this->assertContains('admin_col', $adminAiSchema->orderableColumns);
        $this->assertNotSame($guestAiSchema->schemaHash, $adminAiSchema->schemaHash);
    }

    public function test_disabled_column_layout_drops_driver_ui_patch_and_array_fake_shorthand_works(): void
    {
        Route::table('/orders-layout-off-api', LayoutDisabledAiTable::class)->name('orders.layout_off_api');
        Route::table('/orders-layout-on-api', LayoutEnabledAiTable::class)->name('orders.layout_on_api');

        // Shorthand array with ui_patch defaults proposedState to [].
        Tabula::fakeAi()->respondWithQuery([
            'ui_patch' => ['density' => 'compact'],
            'explanation' => 'Compact density.',
        ]);

        // Disabled table rejects layout-only proposal with 422 and dropped_fields.
        $this->postJson('/orders-layout-off-api/ai/query', ['prompt' => 'compact density'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('dropped_fields', ['ui_patch.density']);

        // Enabled table succeeds with HTTP 200.
        $this->postJson('/orders-layout-on-api/ai/query', ['prompt' => 'compact density'])
            ->assertOk()
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('applied_chips.0.type', 'density');
    }

    public function test_gemini_driver_endpoint_sends_layout_rules_ui_state_schema_and_parses_ui_patch(): void
    {
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-layout-key');

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'explanation' => 'Moving Order # first, compact density, and wrapping Notes.',
                                        'proposed_state' => [],
                                        'ui_patch' => [
                                            'move_columns_first' => ['order_number'],
                                            'density' => 'compact',
                                            'column_wrap' => ['notes' => 'wrap'],
                                        ],
                                        'confidence' => 0.95,
                                        'ambiguities' => [],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 140,
                    'candidatesTokenCount' => 35,
                    'totalTokenCount' => 175,
                ],
            ], 200),
        ]);

        Route::table('/orders-gemini-layout', LayoutEnabledAiTable::class)->name('orders.gemini_layout');

        $res = $this->postJson('/orders-gemini-layout/ai/query', [
            'prompt' => 'Put Order # first, compact density, wrap notes',
            'ui_state' => [
                'column_order' => ['status', 'order_number', 'amount_cents', 'notes'],
                'density' => 'comfortable',
                'wrap' => 'truncate',
            ],
        ])->assertOk();

        $res->assertJsonPath('patch', [])
            ->assertJsonPath('ui_patch.move_columns_first', ['order_number'])
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('ui_patch.column_wrap.notes', 'wrap')
            ->assertJsonPath('applied_chips.0.type', 'move_columns_first')
            ->assertJsonPath('applied_chips.1.type', 'density')
            ->assertJsonPath('applied_chips.2.type', 'column_wrap');

        Http::assertSent(static function (HttpClientRequest $sent): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $responseSchema = $data['generationConfig']['responseJsonSchema'] ?? [];

            return str_contains($systemText, 'ui_patch')
                && str_contains($systemText, 'orderable_columns')
                && str_contains($userText, 'current_ui_state')
                && str_contains($userText, '"density":"comfortable"')
                && isset($responseSchema['properties']['ui_patch']['properties']['move_columns_first'])
                && isset($responseSchema['properties']['ui_patch']['properties']['reset_layout']);
        });
    }
}

final class LayoutDisabledAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->cacheTtlSeconds(0));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }
}

final class LayoutEnabledAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->perPageOptions([10, 25, 50])
            ->defaultDensity(TableDensity::Comfortable)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->columnLayout(true)
                    ->cacheTtlSeconds(300)
                    ->excludeColumns(['excluded_col']),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
            TextColumn::make('notes', 'Notes')->pinnable(false)->wrap(WrapMode::Truncate),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
            TextColumn::make('hidden_col', 'Hidden')->visible(false),
            TextColumn::make('excluded_col', 'Excluded'),
            TextColumn::make('admin_col', 'Admin')->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class LayoutAllCapsOffAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowColumnOrdering(false)
            ->allowColumnPinning(false)
            ->allowDensityToggle(false)
            ->allowWrapToggle(false)
            ->allowColumnResizing(false)
            ->ai(AiConfig::make()->query(true)->columnLayout(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}
