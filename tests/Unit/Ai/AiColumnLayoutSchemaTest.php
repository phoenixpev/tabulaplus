<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiCompareRowsProposal;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiRowPinProposal;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\PinPosition;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiColumnLayoutSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_opt_in_defaults_and_byte_for_byte_parity_when_column_layout_disabled(): void
    {
        $defaultAi = AiConfig::make();
        $defaultConfig = TableConfig::make();

        $this->assertFalse($defaultAi->allowsColumnLayout());
        $this->assertTrue($defaultConfig->allowsWrapToggle());
        $this->assertFalse($defaultAi->isCapabilityEnabled('column_layout'));
        $this->assertFalse($defaultAi->hasCapabilityAuthorize('column_layout'));
        $this->assertNull($defaultAi->isCapabilityAuthorized('column_layout', Request::create('/orders')));

        $table = $this->makeLayoutTable();
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        $sanitizer = new AiSchemaSanitizer;
        $disabledSchema = $sanitizer->buildSchema($table, $config, AiConfig::make(), $request);

        $this->assertFalse($disabledSchema->columnLayoutEnabled);
        $this->assertSame([
            'ordering' => false,
            'pinning' => false,
            'density' => false,
            'wrap' => false,
            'resize' => false,
        ], $disabledSchema->columnLayoutCapabilities);
        $this->assertSame([], $disabledSchema->orderableColumns);
        $this->assertSame([], $disabledSchema->pinnableColumns);
        $this->assertNull($disabledSchema->defaultDensity);
        $this->assertNull($disabledSchema->defaultWrapMode);

        // Byte-for-byte parity with pure FEAT-09 AiTableSchema (no layout keys in toArray() or toOutputJsonSchema()).
        $baselineSchema = new AiTableSchema(
            tableName: $disabledSchema->tableName,
            schemaHash: $disabledSchema->schemaHash,
            locale: $disabledSchema->locale,
            timezone: $disabledSchema->timezone,
            currentDate: $disabledSchema->currentDate,
            searchEnabled: $disabledSchema->searchEnabled,
            structuredSearch: $disabledSchema->structuredSearch,
            searchMaxLength: $disabledSchema->searchMaxLength,
            columns: $disabledSchema->columns,
            sortableColumns: $disabledSchema->sortableColumns,
            maxSortColumns: $disabledSchema->maxSortColumns,
            filters: $disabledSchema->filters,
            tabs: $disabledSchema->tabs,
            filterPresets: $disabledSchema->filterPresets,
            groupByOptions: $disabledSchema->groupByOptions,
            viewModes: $disabledSchema->viewModes,
            perPageOptions: $disabledSchema->perPageOptions,
            systemContext: $disabledSchema->systemContext,
        );

        $this->assertSame(
            json_encode($baselineSchema->toArray(), JSON_THROW_ON_ERROR),
            json_encode($disabledSchema->toArray(), JSON_THROW_ON_ERROR),
        );
        $this->assertSame(
            json_encode($baselineSchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
            json_encode($disabledSchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
        );

        foreach ($disabledSchema->columns as $col) {
            $this->assertArrayNotHasKey('pinnable', $col);
            $this->assertArrayNotHasKey('default_pin', $col);
            $this->assertArrayNotHasKey('wrap', $col);
            $this->assertArrayNotHasKey('locked', $col);
        }

        // Disabled query(false) prevents columnLayout even when columnLayout(true) is called.
        $noQueryBaseline = $sanitizer->buildSchema($table, $config, AiConfig::make()->query(false), Request::create('/orders'));
        $noQueryAi = AiConfig::make()->query(false)->columnLayout(true);
        $noQuerySchema = $sanitizer->buildSchema($table, $config, $noQueryAi, Request::create('/orders'));
        $this->assertFalse($noQuerySchema->queryEnabled);
        $this->assertFalse($noQuerySchema->columnLayoutEnabled);
        $this->assertSame($noQueryBaseline->schemaHash, $noQuerySchema->schemaHash);
    }

    public function test_individual_per_capability_gating_and_all_disabled_auto_disable(): void
    {
        $table = $this->makeLayoutTable();
        $aiConfig = AiConfig::make()->columnLayout(true);
        $sanitizer = new AiSchemaSanitizer;

        // 1. Ordering disabled -> pinning/density/wrap/reset active, ordering properties omitted.
        $noOrderConfig = $table->resolveConfig()->allowColumnOrdering(false);
        $noOrderSchema = $sanitizer->buildSchema($table, $noOrderConfig, $aiConfig, Request::create('/orders'));
        $this->assertTrue($noOrderSchema->columnLayoutEnabled);
        $this->assertSame([
            'ordering' => false,
            'pinning' => true,
            'density' => true,
            'wrap' => true,
            'resize' => true,
        ], $noOrderSchema->columnLayoutCapabilities);
        $this->assertSame([], $noOrderSchema->orderableColumns);
        $noOrderUiProps = $noOrderSchema->toOutputJsonSchema()['properties']['ui_patch']['properties'];
        $this->assertArrayNotHasKey('column_order', $noOrderUiProps);
        $this->assertArrayNotHasKey('move_columns_first', $noOrderUiProps);
        $this->assertArrayNotHasKey('move_columns_last', $noOrderUiProps);
        $this->assertArrayHasKey('pin_left', $noOrderUiProps);
        $this->assertArrayHasKey('density', $noOrderUiProps);
        $this->assertArrayHasKey('wrap', $noOrderUiProps);
        $this->assertArrayHasKey('column_wrap', $noOrderUiProps);
        $this->assertArrayHasKey('reset_layout', $noOrderUiProps);

        // 2. Pinning disabled -> pin_left/pin_right/unpin_columns and pinnable hints omitted.
        $noPinConfig = $table->resolveConfig()->allowColumnPinning(false);
        $noPinSchema = $sanitizer->buildSchema($table, $noPinConfig, $aiConfig, Request::create('/orders'));
        $this->assertSame([], $noPinSchema->pinnableColumns);
        $noPinUiProps = $noPinSchema->toOutputJsonSchema()['properties']['ui_patch']['properties'];
        $this->assertArrayNotHasKey('pin_left', $noPinUiProps);
        $this->assertArrayNotHasKey('pin_right', $noPinUiProps);
        $this->assertArrayNotHasKey('unpin_columns', $noPinUiProps);
        $this->assertArrayHasKey('column_order', $noPinUiProps);
        foreach ($noPinSchema->columns as $col) {
            $this->assertArrayNotHasKey('pinnable', $col);
            $this->assertArrayNotHasKey('default_pin', $col);
        }

        // 3. Density disabled -> density omitted.
        $noDensityConfig = $table->resolveConfig()->allowDensityToggle(false);
        $noDensitySchema = $sanitizer->buildSchema($table, $noDensityConfig, $aiConfig, Request::create('/orders'));
        $noDensityUiProps = $noDensitySchema->toOutputJsonSchema()['properties']['ui_patch']['properties'];
        $this->assertArrayNotHasKey('density', $noDensityUiProps);
        $this->assertArrayHasKey('wrap', $noDensityUiProps);

        // 4. Wrap disabled -> wrap/column_wrap and wrap hints omitted.
        $noWrapConfig = $table->resolveConfig()->allowWrapToggle(false);
        $noWrapSchema = $sanitizer->buildSchema($table, $noWrapConfig, $aiConfig, Request::create('/orders'));
        $noWrapUiProps = $noWrapSchema->toOutputJsonSchema()['properties']['ui_patch']['properties'];
        $this->assertArrayNotHasKey('wrap', $noWrapUiProps);
        $this->assertArrayNotHasKey('column_wrap', $noWrapUiProps);
        foreach ($noWrapSchema->columns as $col) {
            $this->assertArrayNotHasKey('wrap', $col);
        }

        // 5. All five disabled -> columnLayoutEnabled resolves false, ui_patch omitted completely.
        $allOffConfig = $table->resolveConfig()
            ->allowColumnOrdering(false)
            ->allowColumnPinning(false)
            ->allowDensityToggle(false)
            ->allowWrapToggle(false)
            ->allowColumnResizing(false);
        $allOffSchema = $sanitizer->buildSchema($table, $allOffConfig, $aiConfig, Request::create('/orders'));
        $this->assertFalse($allOffSchema->columnLayoutEnabled);
        $this->assertArrayNotHasKey('ui_patch', $allOffSchema->toOutputJsonSchema()['properties']);
        $this->assertArrayNotHasKey('column_layout_enabled', $allOffSchema->toArray());
    }

    public function test_sanitizer_enforces_privacy_boundaries_locked_pinnable_and_actor_hash_isolation(): void
    {
        $table = $this->makeLayoutTable();
        $config = $table->resolveConfig()->defaultDensity(TableDensity::Compact);
        $aiConfig = AiConfig::make()
            ->columnLayout(true)
            ->excludeColumns(['excluded_col']);

        $viewerRequest = Request::create('/orders');
        $viewerRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $adminRequest = Request::create('/orders');
        $adminRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'admin']));

        $sanitizer = new AiSchemaSanitizer;
        $disabledSchema = $sanitizer->buildSchema($table, $config, AiConfig::make(), $viewerRequest);
        $viewerSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $viewerRequest);
        $adminSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $adminRequest);

        // Exposed columns never include hidden, unauthorized, MaskedTextCell, or excluded columns.
        $viewerCols = array_column($viewerSchema->columns, 'key');
        $this->assertSame(['id', 'order_number', 'amount_cents', 'notes'], $viewerCols);
        $this->assertNotContains('internal_secret', $viewerCols);
        $this->assertNotContains('hidden_col', $viewerCols);
        $this->assertNotContains('excluded_col', $viewerCols);
        $this->assertNotContains('admin_col', $viewerCols);

        // Orderable columns exclude meta.locked === true ('id'), while keeping pinnable(false) ('notes').
        $this->assertSame(['order_number', 'amount_cents', 'notes'], $viewerSchema->orderableColumns);
        $this->assertNotContains('id', $viewerSchema->orderableColumns);

        // Pinnable columns exclude pinnable(false) ('notes'), while keeping unlocked/locked pinnable columns.
        $this->assertSame(['id', 'order_number', 'amount_cents'], $viewerSchema->pinnableColumns);
        $this->assertNotContains('notes', $viewerSchema->pinnableColumns);

        // Column hints attached accurately when enabled.
        $colsByKey = [];
        foreach ($viewerSchema->columns as $col) {
            $colsByKey[$col['key']] = $col;
        }
        $this->assertTrue($colsByKey['id']['locked']);
        $this->assertSame('left', $colsByKey['order_number']['default_pin']);
        $this->assertTrue($colsByKey['order_number']['pinnable']);
        $this->assertFalse($colsByKey['notes']['pinnable']);
        $this->assertSame('wrap', $colsByKey['notes']['wrap']);
        $this->assertSame('compact', $viewerSchema->defaultDensity);
        $this->assertSame('truncate', $viewerSchema->defaultWrapMode);

        // JSON Schema enums strictly reflect orderableColumns, pinnableColumns, and exposed column_wrap properties.
        $jsonSchema = $viewerSchema->toOutputJsonSchema();
        $uiProps = $jsonSchema['properties']['ui_patch']['properties'];
        $this->assertSame(['order_number', 'amount_cents', 'notes'], $uiProps['column_order']['items']['enum']);
        $this->assertSame(['order_number', 'amount_cents', 'notes'], $uiProps['move_columns_first']['items']['enum']);
        $this->assertSame(['order_number', 'amount_cents', 'notes'], $uiProps['move_columns_last']['items']['enum']);
        $this->assertSame(['id', 'order_number', 'amount_cents'], $uiProps['pin_left']['items']['enum']);
        $this->assertSame(['id', 'order_number', 'amount_cents'], $uiProps['pin_right']['items']['enum']);
        $this->assertSame(['id', 'order_number', 'amount_cents'], $uiProps['unpin_columns']['items']['enum']);
        $this->assertSame(['compact', 'comfortable', 'spacious', null], $uiProps['density']['enum']);
        $this->assertSame(['truncate', 'wrap', 'nowrap', null], $uiProps['wrap']['enum']);
        $this->assertSame(['id', 'order_number', 'amount_cents', 'notes'], array_keys($uiProps['column_wrap']['properties']));

        // Admin sees admin_col and gets distinct schemaHash; enabled vs disabled gets distinct schemaHash.
        $this->assertContains('admin_col', $adminSchema->orderableColumns);
        $this->assertContains('admin_col', $adminSchema->pinnableColumns);
        $this->assertNotSame($viewerSchema->schemaHash, $adminSchema->schemaHash);
        $this->assertNotSame($disabledSchema->schemaHash, $viewerSchema->schemaHash);

        // First exposed column's wrap determines defaultWrapMode.
        $wrapFirstTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('notes')->wrap(WrapMode::Nowrap),
                    TextColumn::make('order_number'),
                ];
            }
        };
        $wrapFirstSchema = $sanitizer->buildSchema($wrapFirstTable, $wrapFirstTable->resolveConfig(), AiConfig::make()->columnLayout(true), Request::create('/orders'));
        $this->assertSame('nowrap', $wrapFirstSchema->defaultWrapMode);
    }

    public function test_dtos_maintain_bc_serialization_and_preserve_ui_patch_across_cache_hydration(): void
    {
        $schema = (new AiSchemaSanitizer)->buildSchema($this->makeLayoutTable(), TableConfig::make(), AiConfig::make(), Request::create('/orders'));

        $reqNoUi = new AiQueryRequest('orders', 'paid', $schema, [], 'merge', 512);
        $this->assertArrayNotHasKey('current_ui_state', $reqNoUi->toArray());

        $reqWithUi = new AiQueryRequest('orders', 'compact', $schema, [], 'merge', 512, ['density' => 'comfortable']);
        $this->assertSame(['density' => 'comfortable'], $reqWithUi->toArray()['current_ui_state']);

        $driverEmptyUi = new AiQueryDriverResponse([], 'ok');
        $this->assertArrayNotHasKey('ui_patch', $driverEmptyUi->toArray());

        $driverWithUi = new AiQueryDriverResponse([], 'ok', uiPatch: ['density' => 'compact']);
        $this->assertSame(['density' => 'compact'], $driverWithUi->toArray()['ui_patch']);

        $state = new TableQueryState(now: '2026-12-09T00:00:00Z', timezone: 'UTC');
        $proposalNoUi = new AiQueryProposal('p1', $state, ['search' => 'a'], [], 'ok', 1.0, [], [], false, 'h1');
        $this->assertArrayNotHasKey('ui_patch', $proposalNoUi->toArray());

        $proposalWithUi = new AiQueryProposal('p2', $state, [], [], 'ok', 1.0, [], [], false, 'h1', null, ['density' => 'compact']);
        $this->assertSame(['density' => 'compact'], $proposalWithUi->toArray()['ui_patch']);
        $cachedProposal = $proposalWithUi->withCached(true);
        $this->assertTrue($cachedProposal->cached);
        $this->assertSame(['density' => 'compact'], $cachedProposal->uiPatch);

        $pinRule = new AiRowPinRule(false, false, 'top', 2, 2, false, ['filter_state' => ['status' => 'paid']], $state, []);
        $pinProposal = new AiRowPinProposal($pinRule, [], 0, false, 5);
        $compareRule = new AiCompareRowsRule(['status' => 'paid'], null, [], [], null, [], null, null, null, 2, 2, 2, 4, false, false, [], []);
        $compareProposal = new AiCompareRowsProposal('ready', $compareRule, [], 0, false);

        $compoundProposal = (new AiQueryProposal(
            'p3',
            $state,
            [],
            [],
            'ok',
            1.0,
            [],
            [],
            false,
            'h1',
            null,
            ['density' => 'compact'],
            $pinRule,
            null,
            $compareRule,
            null,
        ))
            ->withRowPinning($pinProposal)
            ->withCompareRows($compareProposal)
            ->withCached(true);

        $this->assertSame(['density' => 'compact'], $compoundProposal->uiPatch);
        $this->assertSame(['density' => 'compact'], $compoundProposal->toCacheArray()['ui_patch']);
        $this->assertArrayHasKey('row_pin_rule', $compoundProposal->toCacheArray());
        $this->assertArrayHasKey('compare_rows_rule', $compoundProposal->toCacheArray());
        $this->assertSame(['density' => 'compact'], $compoundProposal->toArray()['ui_patch']);
        $this->assertNotNull($compoundProposal->toArray()['row_pinning']);
        $this->assertArrayHasKey('compare_rows', $compoundProposal->toArray());
    }

    public function test_unifies_all_four_ai_channels_across_schema_driver_service_and_cache_hydration(): void
    {
        Order::query()->create(['order_number' => 'ORD-U1', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD']);
        Order::query()->create(['order_number' => 'ORD-U2', 'status' => 'paid', 'amount_cents' => 9000, 'currency' => 'USD']);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowColumnVisibility(true)
                    ->allowRowPinning(true)
                    ->allowRowComparison(true)
                    ->ai(static function (AiConfig $ai): void {
                        $ai->query(true)
                            ->columnVisibility(true)
                            ->columnLayout(true)
                            ->pinRows(true, maxRows: 5)
                            ->compareRows(true)
                            ->cacheTtlSeconds(300);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->toggleable(false)->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('notes', 'Notes'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                ];
            }

            public function columnSets(): array
            {
                return [
                    ColumnSet::make('compact', 'Compact', ['order_number', 'amount_cents']),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, Request::create('/orders-unified'));

        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertArrayHasKey('ui_patch', $jsonSchema['properties']);
        $this->assertArrayHasKey('row_pinning', $jsonSchema['properties']);
        $this->assertArrayHasKey('compare_rows', $jsonSchema['properties']);

        // GeminiAiDriver numbers all 4 optional rule blocks cleanly and extracts all 3 auxiliary channels.
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Compact density, pin top 2, compare 2 paid orders.',
                            'proposed_state' => new stdClass,
                            'ui_patch' => ['density' => 'compact'],
                            'row_pinning' => ['unpin' => false, 'position' => 'top', 'limit' => 2, 'filter_state' => ['status' => 'paid']],
                            'compare_rows' => ['filter_state' => ['status' => 'paid'], 'limit' => 2, 'highlight_differences_only' => false],
                            'confidence' => 0.95,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $gemini = new GeminiAiDriver(apiKey: 'secret-unified-key');
        $driverResponse = $gemini->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Compact, pin top 2, compare 2',
            schema: $schema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            currentUiState: ['density' => 'comfortable'],
            pinnedTopCount: 1,
            pinnedBottomCount: 0,
        ));
        $this->assertSame(['density' => 'compact'], $driverResponse->uiPatch);
        $this->assertSame('top', $driverResponse->proposedRowPinning['position'] ?? null);
        $this->assertSame(2, $driverResponse->proposedCompareRows['limit'] ?? null);

        $sentPayload = Http::recorded()[0][0]->data();
        $systemText = (string) ($sentPayload['systemInstruction']['parts'][0]['text'] ?? '');
        $userText = (string) ($sentPayload['contents'][0]['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('5. Column visibility', $systemText);
        $this->assertStringContainsString('6. Column layout', $systemText);
        $this->assertStringContainsString('7. Row pinning', $systemText);
        $this->assertStringContainsString('8. Row comparison', $systemText);
        $this->assertStringContainsString('"current_ui_state":{"density":"comfortable"}', $userText);
        $this->assertStringContainsString('"pinned_counts":{"top":1,"bottom":0}', $userText);

        // Endpoint caches compound ui_patch + row_pin_rule + compare_rows_rule and hydrates all channels;
        // ui_patch also prevents 422 ai_compare_insufficient_rows when compare matches < min_rows.
        Route::table('/orders-unified', $table::class)->name('orders.unified');
        Event::fake([TableAiQueryExecuted::class]);

        $fake = Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => [],
            'ui_patch' => ['hide_columns' => ['notes'], 'density' => 'compact'],
            'row_pinning' => ['unpin' => false, 'position' => 'top', 'limit' => 2, 'filter_state' => ['status' => 'paid']],
            'compare_rows' => ['filter_state' => ['status' => 'pending'], 'limit' => 2, 'highlight_differences_only' => false],
            'explanation' => 'Applied UI, pin, and compare.',
        ]);

        $first = $this->postJson('/orders-unified/ai/query', [
            'prompt' => 'Hide notes, compact, pin top 2 paid, compare pending',
            'ui_state' => ['density' => 'comfortable', 'column_visibility' => ['notes' => true]],
            'pinned_rows' => ['top' => [], 'bottom' => []],
        ])->assertOk();

        $first->assertJsonPath('ui_patch.hide_columns', ['notes'])
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('row_pinning.matched_count', 2)
            ->assertJsonPath('compare_rows.status', 'insufficient_rows')
            ->assertJsonPath('cached', false);

        $second = $this->postJson('/orders-unified/ai/query', [
            'prompt' => 'Hide notes, compact, pin top 2 paid, compare pending',
            'ui_state' => ['density' => 'comfortable', 'column_visibility' => ['notes' => true]],
            'pinned_rows' => ['top' => [], 'bottom' => []],
        ])->assertOk();

        $second->assertJsonPath('ui_patch.hide_columns', ['notes'])
            ->assertJsonPath('ui_patch.density', 'compact')
            ->assertJsonPath('row_pinning.matched_count', 2)
            ->assertJsonPath('compare_rows.status', 'insufficient_rows')
            ->assertJsonPath('cached', true);

        $this->assertCount(1, $fake->recordedQueries());
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'query');

        // Initial GET payload emits all unified AI schema & capability flags.
        $this->getJson('/orders-unified')->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_column_visibility', true)
            ->assertJsonPath('schema.capabilities.ai_column_layout', true)
            ->assertJsonPath('schema.capabilities.ai_pin_rows', true)
            ->assertJsonPath('schema.capabilities.ai_compare_rows', true)
            ->assertJsonPath('schema.ai.column_visibility', true)
            ->assertJsonPath('schema.ai.column_layout', true)
            ->assertJsonPath('schema.ai.pin_rows', true)
            ->assertJsonPath('schema.ai.compare_rows', true);

        // When query(false) is active alongside pinRows(true) + compareRows(true), ui_patch is stripped cleanly while pinning & comparison survive.
        $noQueryTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowColumnVisibility(true)
                    ->allowRowPinning(true)
                    ->allowRowComparison(true)
                    ->ai(static function (AiConfig $ai): void {
                        $ai->query(false)
                            ->columnVisibility(true)
                            ->columnLayout(true)
                            ->pinRows(true, maxRows: 5)
                            ->compareRows(true);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                    TextColumn::make('notes', 'Notes'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid']),
                ];
            }
        };

        Route::table('/orders-no-query-unified', $noQueryTable::class)->name('orders.no_query_unified');
        Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => [],
            'ui_patch' => ['density' => 'compact'],
            'row_pinning' => ['unpin' => false, 'position' => 'top', 'limit' => 2, 'filter_state' => ['status' => 'paid']],
            'explanation' => 'Pinned paid orders.',
        ]);

        $noQueryRes = $this->postJson('/orders-no-query-unified/ai/query', [
            'prompt' => 'Compact and pin paid orders',
        ])->assertOk();
        $noQueryRes->assertJsonMissingPath('ui_patch')
            ->assertJsonPath('row_pinning.matched_count', 2);
        $this->assertContains('ui_patch', $noQueryRes->json('dropped_fields'));
    }

    private function makeLayoutTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('id', 'ID')->meta(['locked' => true]),
                    TextColumn::make('order_number', 'Order #')->defaultPin(PinPosition::Left)->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('notes', 'Notes')->pinnable(false)->wrap(WrapMode::Wrap),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('excluded_col', 'Excluded'),
                    TextColumn::make('admin_col', 'Admin')->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }
        };
    }
}
