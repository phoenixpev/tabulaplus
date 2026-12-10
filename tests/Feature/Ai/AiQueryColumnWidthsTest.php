<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiQueryColumnWidthsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_schema_includes_width_bounds_when_resize_enabled_and_omits_when_disabled(): void
    {
        $table = $this->makeResizeTable();
        $sanitizer = new AiSchemaSanitizer;
        $request = Request::create('/orders-widths');

        // 1. columnLayout(true) + allowColumnResizing(true) -> resize capability enabled, bounds emitted.
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
        $enabledSchema = $sanitizer->buildSchema($table, $table->resolveConfig(), $aiConfig, $request);

        $this->assertTrue($enabledSchema->columnLayoutCapabilities['resize']);
        $jsonSchema = $enabledSchema->toOutputJsonSchema();
        $uiProps = $jsonSchema['properties']['ui_patch']['properties'];

        $this->assertArrayHasKey('column_widths', $uiProps);
        $widthProps = $uiProps['column_widths']['properties'];
        $this->assertSame(['type' => 'number', 'minimum' => 120, 'maximum' => 300], $widthProps['order_number'] ?? null);
        $this->assertSame(['type' => 'number', 'minimum' => 40, 'maximum' => 1200], $widthProps['amount_cents'] ?? null);
        // Inverted range (min 500, max 200) clamps maxPx = max(minPx, maxPx) = 500.
        $this->assertSame(['type' => 'number', 'minimum' => 500, 'maximum' => 500], $widthProps['inverted_col'] ?? null);
        // Non-resizable, masked, and excluded columns are omitted from column_widths.
        $this->assertArrayNotHasKey('fixed_col', $widthProps);
        $this->assertArrayNotHasKey('internal_secret', $widthProps);
        $this->assertArrayNotHasKey('excluded_col', $widthProps);

        // 2. allowColumnResizing(false) -> resize capability false, column_widths omitted from schema.
        $noResizeConfig = $table->resolveConfig()->allowColumnResizing(false);
        $disabledResizeSchema = $sanitizer->buildSchema($table, $noResizeConfig, $aiConfig, $request);

        $this->assertFalse($disabledResizeSchema->columnLayoutCapabilities['resize']);
        $noResizeUiProps = $disabledResizeSchema->toOutputJsonSchema()['properties']['ui_patch']['properties'];
        $this->assertArrayNotHasKey('column_widths', $noResizeUiProps);
    }

    public function test_validator_clamps_normalizes_and_drops_invalid_widths_and_emits_chip(): void
    {
        $table = $this->makeResizeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders-widths/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Adjusted column widths.',
                confidence: 0.95,
                uiPatch: [
                    'column_widths' => [
                        'order_number' => 50,         // clamped to min_width 120
                        'amount_cents' => 240.0,      // integral float normalized to int 240
                        'status' => 2000,             // clamped to max 1200
                        'notes' => 150.5,             // finite non-integral float preserved
                        'fixed_col' => 180,           // resizable(false) -> dropped
                        'internal_secret' => 200,     // MaskedTextCell -> dropped
                        'excluded_col' => 200,        // excluded -> dropped
                        'unknown_col' => 200,         // unknown -> dropped
                        'zero_col' => 0,              // <= 0 (unknown too, let's also test valid key with 0 below)
                        '__proto__' => 200,           // prototype key -> dropped
                    ],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'order_number' => 120,
            'amount_cents' => 240,
            'status' => 1200,
            'notes' => 150.5,
        ], $proposal->uiPatch['column_widths']);

        foreach ([
            'ui_patch.column_widths.fixed_col',
            'ui_patch.column_widths.internal_secret',
            'ui_patch.column_widths.excluded_col',
            'ui_patch.column_widths.unknown_col',
            'ui_patch.column_widths.__proto__',
        ] as $expectedDrop) {
            $this->assertContains($expectedDrop, $proposal->droppedFields);
        }

        $this->assertSame([
            [
                'type' => 'columns_widths',
                'key' => 'columns.widths',
                'label' => 'Column widths',
                'value_label' => '4 columns resized',
            ],
        ], $proposal->appliedChips);

        // Invalid numeric/non-numeric values on valid exposed columns are dropped per key.
        $invalidValuesProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Filter paid with invalid widths.',
                confidence: 0.9,
                uiPatch: [
                    'column_widths' => [
                        'order_number' => 0,
                        'amount_cents' => -40,
                        'status' => NAN,
                        'notes' => INF,
                        'inverted_col' => '250px',
                    ],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertArrayNotHasKey('column_widths', $invalidValuesProposal->uiPatch);
        foreach ([
            'ui_patch.column_widths.order_number',
            'ui_patch.column_widths.amount_cents',
            'ui_patch.column_widths.status',
            'ui_patch.column_widths.notes',
            'ui_patch.column_widths.inverted_col',
        ] as $expectedDrop) {
            $this->assertContains($expectedDrop, $invalidValuesProposal->droppedFields);
        }

        // Single resized column chip uses singular wording.
        $singleProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Resize order number.',
                confidence: 0.9,
                uiPatch: ['column_widths' => ['order_number' => 210]],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );
        $this->assertSame('1 column resized', $singleProposal->appliedChips[0]['value_label'] ?? null);
    }

    public function test_column_widths_dropped_entirely_when_resize_capability_disabled(): void
    {
        $table = $this->makeResizeTable();
        $noResizeConfig = $table->resolveConfig()->allowColumnResizing(false);
        $aiConfig = AiConfig::make()->columnLayout(true);
        $request = Request::create('/orders-widths/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $noResizeConfig, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $noResizeConfig,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Filter paid.',
                confidence: 0.9,
                uiPatch: [
                    'column_widths' => ['order_number' => 250],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->uiPatch);
        $this->assertContains('ui_patch.column_widths', $proposal->droppedFields);
    }

    public function test_http_capabilities_embed_stripping_and_endpoint_roundtrip(): void
    {
        Order::create(['order_number' => 'ORD-100', 'status' => 'paid', 'amount_cents' => 5000]);

        Route::table('/orders-widths-on', WidthsEnabledTable::class)->name('orders.widths_on');
        Route::table('/orders-widths-off', WidthsDisabledTable::class)->name('orders.widths_off');

        $this->getJson('/orders-widths-on')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_layout', true)
            ->assertJsonPath('schema.capabilities.ai_column_resize', true);

        $this->getJson('/orders-widths-off')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_layout', true)
            ->assertJsonPath('schema.capabilities.ai_column_resize', false);

        $embedUrl = WidthsEnabledTable::signedEmbedUrl();
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_resize', false);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [],
            explanation: 'Widened order number column to 240px.',
            confidence: 0.95,
            uiPatch: ['column_widths' => ['order_number' => 240]],
        ));

        $this->postJson('/orders-widths-on/ai/query', ['prompt' => 'Widen order number to 240px'])
            ->assertOk()
            ->assertJsonPath('ui_patch.column_widths.order_number', 240)
            ->assertJsonPath('applied_chips.0.type', 'columns_widths')
            ->assertJsonPath('applied_chips.0.key', 'columns.widths');

        // GeminiAiDriver simplifies column_widths without breaking query schema.
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Resized order number.',
                            'proposed_state' => [],
                            'ui_patch' => ['column_widths' => ['order_number' => 220]],
                            'confidence' => 0.92,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $schema = (new AiSchemaSanitizer)->buildSchema(
            new WidthsEnabledTable,
            (new WidthsEnabledTable)->resolveConfig(),
            AiConfig::make()->columnLayout(true),
            Request::create('/orders-widths-on'),
        );

        $driver = new GeminiAiDriver(apiKey: 'test-gemini-key');
        $res = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Set order number width to 220px',
            schema: $schema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 512,
        ));

        $this->assertSame(['column_widths' => ['order_number' => 220]], $res->uiPatch);
        $recorded = Http::recorded();
        $sentUiProps = $recorded[0][0]->data()['generationConfig']['responseJsonSchema']['properties']['ui_patch']['properties'] ?? [];
        $this->assertSame(
            ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'number']],
            $sentUiProps['column_widths'] ?? null,
        );
    }

    public function test_resize_only_table_enables_ai_column_resize_and_layout_capability(): void
    {
        Route::table('/orders-widths-only', ResizeOnlyWidthsTable::class)->name('orders.widths_only');

        $table = new ResizeOnlyWidthsTable;
        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            $table->resolveConfig()->getAiConfig(),
            Request::create('/orders-widths-only'),
        );

        $this->assertTrue($schema->columnLayoutEnabled);
        $this->assertSame([
            'ordering' => false,
            'pinning' => false,
            'density' => false,
            'wrap' => false,
            'resize' => true,
        ], $schema->columnLayoutCapabilities);

        $this->getJson('/orders-widths-only')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_column_layout', true)
            ->assertJsonPath('schema.capabilities.ai_column_resize', true)
            ->assertJsonPath('schema.ai.column_layout', true);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [],
            explanation: 'Resized order number column.',
            uiPatch: ['column_widths' => ['order_number' => 260]],
        ));

        $this->postJson('/orders-widths-only/ai/query', [
            'prompt' => 'Set order number width to 260px',
            'ui_state' => ['column_widths' => ['order_number' => 150]],
        ])
            ->assertOk()
            ->assertJsonPath('ui_patch.column_widths.order_number', 260);
    }

    private function makeResizeTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->width('160px', minWidth: '120px', maxWidth: '300px'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                    TextColumn::make('status', 'Status'),
                    TextColumn::make('notes', 'Notes'),
                    TextColumn::make('inverted_col', 'Inverted')->width('200px', minWidth: '500px', maxWidth: '200px'),
                    TextColumn::make('fixed_col', 'Fixed')->resizable(false),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('excluded_col', 'Excluded'),
                ];
            }
        };
    }
}

final class WidthsEnabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->allowColumnResizing(true)
            ->ai(AiConfig::make()->columnLayout(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->width('150px', minWidth: '100px', maxWidth: '400px'),
            TextColumn::make('status', 'Status'),
        ];
    }
}

final class WidthsDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowColumnResizing(false)
            ->ai(AiConfig::make()->columnLayout(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }
}

final class ResizeOnlyWidthsTable extends AbstractTable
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
            ->allowColumnResizing(true)
            ->ai(AiConfig::make()->query(true)->columnLayout(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->width('150px', minWidth: '100px', maxWidth: '400px'),
            TextColumn::make('status', 'Status'),
        ];
    }
}
