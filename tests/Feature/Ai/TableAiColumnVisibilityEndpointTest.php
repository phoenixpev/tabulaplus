<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiColumnVisibilityEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        Cache::flush();
    }

    public function test_opt_in_gating_table_config_override_and_public_embed_stripping(): void
    {
        Order::create(['order_number' => 'ORD-10', 'status' => 'paid', 'amount_cents' => 1200]);

        Route::table('/vis-default-off', DefaultOffColumnVisTable::class)->name('vis.default_off');
        Route::table('/vis-table-off', TableDisabledColumnVisTable::class)->name('vis.table_off');
        Route::table('/vis-enabled', EnabledColumnVisTable::class)->name('vis.enabled');

        Tabula::fakeAi();

        // 1. Default AiConfig (columnVisibility = false): schema flags are false.
        $this->getJson('/vis-default-off')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_visibility', false)
            ->assertJsonPath('schema.ai.column_visibility', false);

        // Driver-emitted ui_patch is stripped into dropped_fields when disabled.
        Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'ui_patch' => ['hide_columns' => ['notes']],
        ]);
        $this->postJson('/vis-default-off/ai/query', ['prompt' => 'paid and hide notes'])
            ->assertOk()
            ->assertJsonMissingPath('ui_patch')
            ->assertJsonPath('dropped_fields', ['ui_patch']);

        // 2. TableConfig::allowColumnVisibility(false) overrides AiConfig::columnVisibility(true).
        $this->getJson('/vis-table-off')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_visibility', false)
            ->assertJsonPath('schema.ai.column_visibility', false);

        $this->postJson('/vis-table-off/ai/query', ['prompt' => 'paid and hide notes'])
            ->assertOk()
            ->assertJsonMissingPath('ui_patch')
            ->assertJsonPath('dropped_fields', ['ui_patch']);

        // 3. Enabled table exposes true flags, and public embed strips them.
        $this->getJson('/vis-enabled')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_visibility', true)
            ->assertJsonPath('schema.ai.column_visibility', true);

        $embed = $this->getJson(EnabledColumnVisTable::signedEmbedUrl())->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_column_visibility', false)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('endpoints.ai_query', null);
    }

    public function test_pure_ui_proposal_endpoint_validates_ui_state_normalizes_fake_driver_and_prevents_leakage(): void
    {
        Order::create(['order_number' => 'ORD-20', 'status' => 'paid', 'amount_cents' => 5000]);
        Route::table('/vis-endpoint', EnabledColumnVisTable::class)->name('vis.endpoint');

        // Non-boolean ui_state.column_visibility.* -> 422 validation_failed.
        Tabula::fakeAi();
        $this->postJson('/vis-endpoint/ai/query', [
            'prompt' => 'hide notes',
            'ui_state' => ['column_visibility' => ['notes' => 'not-a-boolean']],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['ui_state.column_visibility.notes']);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'ui_patch' => [
                'show_columns' => ['currency'],
                'hide_columns' => ['notes', 'order_number', 'internal_secret', 'hidden_col', 'excluded_col'],
            ],
            'explanation' => 'Showing Currency and hiding Notes.',
            'confidence' => 0.96,
        ]);

        $response = $this->postJson('/vis-endpoint/ai/query', [
            'prompt' => 'Hide Notes and show Currency',
            'state' => ['filters' => ['status' => 'paid'], 'per_page' => 25],
            'merge_mode' => 'merge',
            'ui_state' => [
                'column_visibility' => [
                    'order_number' => true,
                    'status' => true,
                    'notes' => true,
                    'currency' => false,
                    'internal_secret' => true,
                    '__proto__' => true,
                    'unknown_col' => false,
                ],
            ],
        ])->assertOk();

        // Pure UI response must serialize patch as a JSON object ({}) and omit wrapper keys from dropped_fields.
        $decodedObj = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(stdClass::class, $decodedObj->patch);
        $this->assertSame([], (array) $decodedObj->patch);

        $response->assertJsonPath('ui_patch.show_columns', ['currency'])
            ->assertJsonPath('ui_patch.hide_columns', ['notes'])
            ->assertJsonPath('validated_state.filters.status', 'paid')
            ->assertJsonPath('applied_chips', [
                ['type' => 'show_column', 'key' => 'currency', 'label' => 'Show', 'value_label' => 'Currency'],
                ['type' => 'hide_column', 'key' => 'notes', 'label' => 'Hide', 'value_label' => 'Notes'],
            ]);

        $dropped = $response->json('dropped_fields');
        $this->assertNotContains('ui_patch', $dropped);
        $this->assertNotContains('explanation', $dropped);
        $this->assertContains('ui_patch.hide_columns.order_number', $dropped);
        $this->assertContains('ui_patch.hide_columns.internal_secret', $dropped);
        $this->assertContains('ui_patch.hide_columns.hidden_col', $dropped);
        $this->assertContains('ui_patch.hide_columns.excluded_col', $dropped);

        // Verify normalized ui_state reached the driver without sensitive/unknown/prototype keys.
        $recorded = $fake->lastQueryRequest();
        $this->assertNotNull($recorded);
        $this->assertSame([
            'column_visibility' => [
                'currency' => false,
                'notes' => true,
                'order_number' => true,
                'status' => true,
            ],
        ], $recorded->currentUiState);

        // Assert helper checks columns, toggleableColumns, and columnSets[*]['columns'].
        $fake->assertColumnNotExposedInSchema('internal_secret')
            ->assertColumnNotExposedInSchema('hidden_col')
            ->assertColumnNotExposedInSchema('excluded_col');

        $failedAsExpected = false;
        try {
            $fake->assertColumnNotExposedInSchema('notes');
        } catch (AssertionFailedError) {
            $failedAsExpected = true;
        }
        $this->assertTrue($failedAsExpected, 'assertColumnNotExposedInSchema must fail when given an exposed column.');
    }

    public function test_cache_hydration_ui_state_cache_isolation_multi_actor_and_octane_safety(): void
    {
        Route::table('/vis-cache', EnabledColumnVisTable::class)->name('vis.cache');

        $calls = 0;
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static function (AiQueryRequest $req) use (&$calls): AiQueryDriverResponse {
            $calls++;
            $isAdmin = count($req->schema->columnSets) > 2;

            return new AiQueryDriverResponse(
                proposedState: [],
                explanation: $isAdmin ? 'Admin layout' : 'Viewer layout',
                uiPatch: ['column_set' => $isAdmin ? 'admin_finance' : 'finance'],
            );
        });

        $viewer = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $admin = new GenericUser(['id' => 20, 'role' => 'admin']);

        // 1. Viewer first call -> cache miss.
        $res1 = $this->actingAs($viewer)->postJson('/vis-cache/ai/query', [
            'prompt' => 'switch to finance columns',
            'ui_state' => ['column_visibility' => ['notes' => true, 'currency' => false]],
        ])->assertOk();
        $res1->assertJsonPath('cached', false)
            ->assertJsonPath('ui_patch.column_set', 'finance')
            ->assertJsonPath('applied_chips.0.type', 'column_set');
        $this->assertSame(1, $calls);

        // 2. Viewer second call with identical ui_state (different key order) -> cache hit preserving ui_patch & chips.
        $res2 = $this->actingAs($viewer)->postJson('/vis-cache/ai/query', [
            'prompt' => 'switch to finance columns',
            'ui_state' => ['column_visibility' => ['currency' => false, 'notes' => true]],
        ])->assertOk();
        $res2->assertJsonPath('cached', true)
            ->assertJsonPath('ui_patch.column_set', 'finance')
            ->assertJsonPath('applied_chips.0.value_label', 'Finance');
        $this->assertSame(1, $calls);

        // 3. Viewer call with different ui_state -> distinct cache key, hits driver again.
        $res3 = $this->actingAs($viewer)->postJson('/vis-cache/ai/query', [
            'prompt' => 'switch to finance columns',
            'ui_state' => ['column_visibility' => ['currency' => true, 'notes' => false]],
        ])->assertOk();
        $res3->assertJsonPath('cached', false);
        $this->assertSame(2, $calls);

        // 4. Admin call with identical prompt & ui_state -> distinct actor schema_hash, never shares viewer cache.
        $res4 = $this->actingAs($admin)->postJson('/vis-cache/ai/query', [
            'prompt' => 'switch to finance columns',
            'ui_state' => ['column_visibility' => ['currency' => false, 'notes' => true]],
        ])->assertOk();
        $res4->assertJsonPath('cached', false)
            ->assertJsonPath('ui_patch.column_set', 'admin_finance');
        $this->assertNotSame($res1->json('schema_hash'), $res4->json('schema_hash'));
        $this->assertSame(3, $calls);

        // 5. Octane WeakMap isolation across two separate Request objects.
        $table = new EnabledColumnVisTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $reqViewer = Request::create('/vis-cache');
        $reqViewer->setUserResolver(static fn (): GenericUser => $viewer);
        $reqAdmin = Request::create('/vis-cache');
        $reqAdmin->setUserResolver(static fn (): GenericUser => $admin);

        $sanitizer = new AiSchemaSanitizer;
        $viewerSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $reqViewer);
        $adminSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $reqAdmin);

        $this->assertCount(2, $viewerSchema->columnSets);
        $this->assertCount(3, $adminSchema->columnSets);
        $this->assertNotSame($viewerSchema->schemaHash, $adminSchema->schemaHash);
    }

    public function test_gemini_driver_forwards_ui_schema_rule_current_ui_state_and_parses_ui_patch(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'finishReason' => 'STOP',
                            'content' => [
                                'parts' => [
                                    [
                                        'text' => json_encode([
                                            'proposed_state' => new stdClass,
                                            'ui_patch' => [
                                                'show_columns' => ['currency'],
                                                'hide_columns' => ['notes'],
                                            ],
                                            'explanation' => 'Showing Currency and hiding Notes.',
                                            'confidence' => 0.95,
                                            'ambiguities' => [],
                                        ], JSON_THROW_ON_ERROR),
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'usageMetadata' => [
                        'promptTokenCount' => 90,
                        'candidatesTokenCount' => 30,
                        'totalTokenCount' => 120,
                    ],
                ], 200)
                ->push([
                    'candidates' => [
                        [
                            'finishReason' => 'STOP',
                            'content' => [
                                'parts' => [
                                    [
                                        'text' => json_encode([
                                            'proposed_state' => ['filters' => ['status' => 'paid']],
                                            'ui_patch' => null,
                                            'explanation' => 'Paid orders.',
                                            'confidence' => 0.9,
                                            'ambiguities' => [],
                                        ], JSON_THROW_ON_ERROR),
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $table = new EnabledColumnVisTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, Request::create('/vis'));

        $driver = new GeminiAiDriver(apiKey: 'test-key-secret');
        $response = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Show currency and hide notes',
            schema: $schema,
            currentState: ['per_page' => 25],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            currentUiState: ['column_visibility' => ['currency' => false, 'notes' => true]],
        ));

        $this->assertSame([], $response->proposedState);
        $this->assertSame([
            'show_columns' => ['currency'],
            'hide_columns' => ['notes'],
        ], $response->uiPatch);

        // Verify disabled schema omits Rule 5, current_ui_state, and ui_patch schema, and parses null ui_patch cleanly.
        $disabledAi = AiConfig::make()->query(true); // columnVisibility = false
        $disabledSchema = (new AiSchemaSanitizer)->buildSchema($table, $config, $disabledAi, Request::create('/vis-off'));
        $disabledResponse = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Paid orders',
            schema: $disabledSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            currentUiState: ['column_visibility' => ['notes' => true]],
        ));

        $this->assertSame([], $disabledResponse->uiPatch);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        [$firstSent] = $recorded[0];
        $firstData = $firstSent->data();
        $firstSystem = (string) ($firstData['systemInstruction']['parts'][0]['text'] ?? '');
        $firstUser = json_decode((string) ($firstData['contents'][0]['parts'][0]['text'] ?? '{}'), true);
        $firstSchema = $firstData['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertStringContainsString('ui_patch', $firstSystem);
        $this->assertStringContainsString('5. Column visibility', $firstSystem);
        $this->assertSame(['currency' => false, 'notes' => true], $firstUser['current_ui_state']['column_visibility'] ?? null);
        $this->assertArrayHasKey('ui_patch', $firstSchema['properties']);

        [$secondSent] = $recorded[1];
        $secondData = $secondSent->data();
        $secondSystem = (string) ($secondData['systemInstruction']['parts'][0]['text'] ?? '');
        $secondUser = json_decode((string) ($secondData['contents'][0]['parts'][0]['text'] ?? '{}'), true);
        $secondSchema = $secondData['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertStringNotContainsString('5. Column visibility', $secondSystem);
        $this->assertArrayNotHasKey('current_ui_state', $secondUser);
        $this->assertArrayNotHasKey('ui_patch', $secondSchema['properties']);
    }
}

final class DefaultOffColumnVisTable extends AbstractTable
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
            TextColumn::make('order_number', 'Order #')->toggleable(false),
            TextColumn::make('status', 'Status'),
            TextColumn::make('notes', 'Notes'),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class TableDisabledColumnVisTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowColumnVisibility(false)
            ->ai(AiConfig::make()->query(true)->columnVisibility(true)->cacheTtlSeconds(0));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('notes', 'Notes'),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class EnabledColumnVisTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowColumnVisibility(true)
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->columnVisibility(true)
                    ->excludeColumns(['excluded_col'])
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->toggleable(false),
            TextColumn::make('status', 'Status'),
            TextColumn::make('currency', 'Currency')->hiddenByDefault(true),
            TextColumn::make('notes', 'Notes'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
            TextColumn::make('hidden_col', 'Hidden')->visible(false),
            TextColumn::make('excluded_col', 'Excluded'),
            TextColumn::make('admin_only', 'Admin Note')
                ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
        ];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending'])];
    }

    public function columnSets(): array
    {
        return [
            ColumnSet::make('finance', 'Finance', ['order_number', 'currency', 'amount_cents']),
            ColumnSet::make('compact', 'Compact', ['order_number', 'status', 'amount_cents']),
            ColumnSet::make('admin_finance', 'Admin Finance', ['order_number', 'admin_only', 'amount_cents'])
                ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
        ];
    }
}
