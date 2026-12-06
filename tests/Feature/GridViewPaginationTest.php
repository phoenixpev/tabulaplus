<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\PresetView;
use Tabula\Views\SavedViewData;

final class GridViewPaginationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_query_engine_and_serializer_attach_grid_pagination_meta_and_omit_for_non_grid(): void
    {
        for ($i = 1; $i <= 24; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-%03d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 100,
            ]);
        }

        $table = new GridExplicitOptionsOrdersTable;
        $config = $table->resolveConfig();
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $request = Request::create('/grid-orders', 'GET');

        // 1. Grid mode with 3 rows x 4 items_per_row = 12 items, no orphan cards.
        $gridState12 = new TableQueryState(page: 1, perPage: 12, mode: 'grid');
        $gridExec12 = $engine->execute($table, $config, $gridState12, $request);
        $gridPayload12 = $serializer->serialize($table, $config, $gridState12, $gridExec12, $request);

        $this->assertCount(12, $gridPayload12['data']);
        $this->assertSame(12, $gridPayload12['meta']['per_page']);
        $this->assertSame(1, $gridPayload12['meta']['from']);
        $this->assertSame(12, $gridPayload12['meta']['to']);
        $this->assertSame(24, $gridPayload12['meta']['total']);
        $this->assertSame([
            'items_per_row' => 4,
            'rows_per_page' => 3,
            'rows_per_page_options' => [2, 3, 5],
            'items_per_page' => 12,
        ], $gridPayload12['meta']['grid_pagination']);

        // 2. Grid mode page 2 with 2 rows x 4 items_per_row = 8 items -> items 9..16 with zero overlap.
        $gridStatePage1 = new TableQueryState(page: 1, perPage: 8, mode: 'grid');
        $gridPayloadPage1 = $serializer->serialize($table, $config, $gridStatePage1, $engine->execute($table, $config, $gridStatePage1, $request), $request);

        $gridStatePage2 = new TableQueryState(page: 2, perPage: 8, mode: 'grid');
        $gridPayloadPage2 = $serializer->serialize($table, $config, $gridStatePage2, $engine->execute($table, $config, $gridStatePage2, $request), $request);

        $this->assertCount(8, $gridPayloadPage1['data']);
        $this->assertCount(8, $gridPayloadPage2['data']);
        $this->assertSame(9, $gridPayloadPage2['meta']['from']);
        $this->assertSame(16, $gridPayloadPage2['meta']['to']);
        $this->assertSame(2, $gridPayloadPage2['meta']['grid_pagination']['rows_per_page']);
        $this->assertSame('ORD-009', $gridPayloadPage2['data'][0]['cells']['order_number']);

        $page1Orders = array_column(array_column($gridPayloadPage1['data'], 'cells'), 'order_number');
        $page2Orders = array_column(array_column($gridPayloadPage2['data'], 'cells'), 'order_number');
        $this->assertSame([], array_intersect($page1Orders, $page2Orders));

        // 3. Non-grid mode omits grid_pagination from meta.
        $tableState = new TableQueryState(page: 1, perPage: 10, mode: 'table');
        $tablePayload = $serializer->serialize($table, $config, $tableState, $engine->execute($table, $config, $tableState, $request), $request);
        $this->assertArrayNotHasKey('grid_pagination', $tablePayload['meta']);
    }

    public function test_simple_cursor_custom_datasource_and_prefilled_rows_include_grid_pagination_meta(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-%03d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 100,
            ]);
        }

        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $request = Request::create('/grid-modes', 'GET');
        $gridState = new TableQueryState(page: 1, perPage: 6, mode: 'grid');

        // 1. Simple pagination.
        $simpleTable = new GridSimplePaginationTable;
        $simpleConfig = $simpleTable->resolveConfig();
        $simplePayload = $serializer->serialize($simpleTable, $simpleConfig, $gridState, $engine->execute($simpleTable, $simpleConfig, $gridState, $request), $request);
        $this->assertSame([
            'items_per_row' => 3,
            'rows_per_page' => 2,
            'rows_per_page_options' => [2, 3, 4, 6],
            'items_per_page' => 6,
        ], $simplePayload['meta']['grid_pagination']);

        // 2. Cursor pagination.
        $cursorTable = new GridCursorPaginationTable;
        $cursorConfig = $cursorTable->resolveConfig();
        $cursorPayload = $serializer->serialize($cursorTable, $cursorConfig, $gridState, $engine->execute($cursorTable, $cursorConfig, $gridState, $request), $request);
        $this->assertSame([
            'items_per_row' => 3,
            'rows_per_page' => 2,
            'rows_per_page_options' => [2, 3, 4, 6],
            'items_per_page' => 6,
        ], $cursorPayload['meta']['grid_pagination']);

        // 3. Custom CollectionDataSource via TablePayloadSerializer fallback.
        $collectionTable = new GridCollectionDataSourceTable;
        $collectionConfig = $collectionTable->resolveConfig();
        $collectionPayload = $serializer->serialize($collectionTable, $collectionConfig, $gridState, $engine->execute($collectionTable, $collectionConfig, $gridState, $request), $request);
        $this->assertCount(6, $collectionPayload['data']);
        $this->assertSame([
            'items_per_row' => 3,
            'rows_per_page' => 2,
            'rows_per_page_options' => [2, 3, 4, 6],
            'items_per_page' => 6,
        ], $collectionPayload['meta']['grid_pagination']);

        // 4. Prefilled rows via withRows() also receive grid_pagination meta.
        $prefilledTable = (new GridExplicitOptionsOrdersTable)->withRows([
            ['id' => 1, 'order_number' => 'PRE-1', 'status' => 'pending'],
            ['id' => 2, 'order_number' => 'PRE-2', 'status' => 'pending'],
        ]);
        $prefillState = new TableQueryState(page: 1, perPage: 8, mode: 'grid');
        $prefillPayload = $serializer->serialize($prefilledTable, $prefilledTable->resolveConfig(), $prefillState, $engine->execute($prefilledTable, $prefilledTable->resolveConfig(), $prefillState, $request), $request);
        $this->assertSame([
            'items_per_row' => 4,
            'rows_per_page' => 2,
            'rows_per_page_options' => [2, 3, 5],
            'items_per_page' => 8,
        ], $prefillPayload['meta']['grid_pagination']);
    }

    public function test_http_endpoints_validate_and_paginate_grid_rows_per_page_and_tab_bindings(): void
    {
        for ($i = 1; $i <= 24; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-%03d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 100,
            ]);
        }

        Route::table('/grid-explicit', GridExplicitOptionsOrdersTable::class)->name('grid.explicit');
        Route::table('/grid-default', GridDefaultModeOrdersTable::class)->name('grid.default');
        Route::table('/grid-tab', GridTabBoundOrdersTable::class)->name('grid.tab');

        // 1. Explicit GridView options & schema props over HTTP.
        $tableRes = $this->getJson('/grid-explicit')->assertOk();
        $tableRes->assertJsonPath('state.mode', 'table')
            ->assertJsonPath('state.per_page', 10)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonMissingPath('meta.grid_pagination');

        $viewModes = array_column($tableRes->json('schema.view_modes'), null, 'key');
        $this->assertSame(4, $viewModes['grid']['props']['items_per_row']);
        $this->assertSame(['sm' => 1, 'md' => 2, 'lg' => 4], $viewModes['grid']['props']['columns']);
        $this->assertSame([2, 3, 5], $viewModes['grid']['props']['rows_per_page_options']);
        $this->assertSame(3, $viewModes['grid']['props']['default_rows_per_page']);

        // 2. Switching to ?mode=grid defaults to 3 * 4 = 12 items (zero orphan cards).
        $gridDefaultRes = $this->getJson('/grid-explicit?mode=grid')->assertOk();
        $gridDefaultRes->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 12)
            ->assertJsonPath('meta.per_page', 12)
            ->assertJsonCount(12, 'data')
            ->assertJsonPath('meta.grid_pagination', [
                'items_per_row' => 4,
                'rows_per_page' => 3,
                'rows_per_page_options' => [2, 3, 5],
                'items_per_page' => 12,
            ]);

        // 3. ?mode=grid&per_page=8 (2*4), ?mode=grid&per_page=20 (5*4), and page=2 -> 9..16.
        $page1 = $this->getJson('/grid-explicit?mode=grid&per_page=8')->assertOk();
        $page1->assertJsonCount(8, 'data')
            ->assertJsonPath('meta.per_page', 8)
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 2);

        $page2 = $this->getJson('/grid-explicit?mode=grid&per_page=8&page=2')->assertOk();
        $page2->assertJsonCount(8, 'data')
            ->assertJsonPath('meta.from', 9)
            ->assertJsonPath('meta.to', 16)
            ->assertJsonPath('data.0.cells.order_number', 'ORD-009');

        $this->getJson('/grid-explicit?mode=grid&per_page=20')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 5);

        // 4. Invalid explicit per_page in strict API mode returns 422.
        $this->getJson('/grid-explicit?mode=grid&per_page=10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // 5. Default GridView without explicit rowsPerPageOptions auto-derives valid options for itemsPerRow(3).
        $autoGrid = $this->getJson('/grid-default')->assertOk();
        $autoGrid->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 9)
            ->assertJsonPath('meta.per_page', 9)
            ->assertJsonCount(9, 'data')
            ->assertJsonPath('meta.grid_pagination', [
                'items_per_row' => 3,
                'rows_per_page' => 3,
                'rows_per_page_options' => [2, 3, 4, 6],
                'items_per_page' => 9,
            ]);

        $this->getJson('/grid-default?per_page=12')
            ->assertOk()
            ->assertJsonCount(12, 'data')
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 4);

        $this->getJson('/grid-default?per_page=10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // 6. Tab-bound GridView resolves grid default rows * items_per_row when ?tab=gallery is active.
        $this->getJson('/grid-tab?tab=gallery')
            ->assertOk()
            ->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 9)
            ->assertJsonCount(9, 'data')
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 3);

        // 7. PresetView with mode=grid & per_page=12 preserves per_page in dynamic.views and when activated via ?view=.
        $views = array_column($autoGrid->json('dynamic.views'), null, 'id');
        $this->assertSame(12, $views['preset:grid_12']['state']['per_page']);
        $this->getJson('/grid-default?view=grid_12')
            ->assertOk()
            ->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 12)
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 4);
    }

    public function test_inherited_table_per_page_switching_web_fallback_snapping_prefill_and_saved_view_sanitization(): void
    {
        $validator = $this->app->make(TableRequestValidator::class);
        $table = new GridDefaultModeOrdersTable;
        $config = $table->resolveConfig();

        // 1. Switching from TableView (inherited per_page=10 via TablePrefill) to GridView without URL per_page resets cleanly to 9.
        $prefilledTableMode = $table->withMode('table')->withPerPage(10);
        $switchedToGrid = $validator->validate($prefilledTableMode, $config, Request::create('/orders', 'GET', ['mode' => 'grid']));
        $this->assertSame('grid', $switchedToGrid->mode);
        $this->assertSame(9, $switchedToGrid->perPage);

        // 2. Inherited per_page=10 from PresetView (?view=table_preset) while overriding ?mode=grid resets cleanly to 9.
        $viewSwitched = $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'view' => 'table_preset',
            'mode' => 'grid',
        ]));
        $this->assertSame('grid', $viewSwitched->mode);
        $this->assertSame(9, $viewSwitched->perPage);

        // 3. TablePrefill with mode=grid & per_page=12 preserves valid grid size 12.
        $prefilledGrid = $table->withMode('grid')->withPerPage(12);
        $prefillState = $validator->validate($prefilledGrid, $config, Request::create('/orders', 'GET'));
        $this->assertSame('grid', $prefillState->mode);
        $this->assertSame(12, $prefillState->perPage);

        // 4. Web fallback snaps numeric invalid per_page to nearest allowed grid item count (preferring smaller on tie), default on non-numeric.
        config()->set('tabula.defaults.invalid_web_query_behavior', 'fallback');
        $snapped10 = $validator->validate($table, $config, Request::create('/orders', 'GET', ['mode' => 'grid', 'per_page' => '10']), isWebPageVisit: true);
        $this->assertSame(9, $snapped10->perPage);

        $snappedTie = $validator->validate($table, $config, Request::create('/orders', 'GET', ['mode' => 'grid', 'per_page' => '15']), isWebPageVisit: true);
        $this->assertSame(12, $snappedTie->perPage);

        $fallbackNonNumeric = $validator->validate($table, $config, Request::create('/orders', 'GET', ['mode' => 'grid', 'per_page' => 'bogus']), isWebPageVisit: true);
        $this->assertSame(9, $fallbackNonNumeric->perPage);

        // 5. Web redirect strips invalid per_page cleanly.
        config()->set('tabula.defaults.invalid_web_query_behavior', 'redirect');
        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', ['mode' => 'grid', 'per_page' => '10']), isWebPageVisit: true);
            $this->fail('Expected HttpResponseException redirect.');
        } catch (HttpResponseException $e) {
            $location = (string) $e->getResponse()->headers->get('Location');
            $this->assertStringContainsString('mode=grid', $location);
            $this->assertStringNotContainsString('per_page=', $location);
        }

        // 6. validateQueryStateArray() accepts valid grid per_page and rejects invalid per_page.
        $validArrayState = $validator->validateQueryStateArray($table, $config, ['mode' => 'grid', 'per_page' => 12], Request::create('/orders', 'POST'));
        $this->assertSame(12, $validArrayState->perPage);

        $defaultArrayState = $validator->validateQueryStateArray($table, $config, ['mode' => 'grid'], Request::create('/orders', 'POST'));
        $this->assertSame(9, $defaultArrayState->perPage);

        try {
            $validator->validateQueryStateArray($table, $config, ['mode' => 'grid', 'per_page' => 10], Request::create('/orders', 'POST'));
            $this->fail('Expected ValidationException for invalid grid per_page in validateQueryStateArray.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('per_page', $e->errors());
        }

        // 7. SavedViewData::migrateAndSanitize() & sanitizeState() preserve valid grid per_page (12) and strip invalid (10).
        $req = Request::create('/orders', 'GET');
        $savedGrid = new SavedViewData(
            id: 'v-grid',
            name: 'Grid 12',
            state: ['mode' => 'grid', 'per_page' => 12],
        );
        $migrated = $savedGrid->migrateAndSanitize($table, $config, $table->columns(), $table->filters(), $req);
        $this->assertSame(12, $migrated->state['per_page']);

        $sanitizedInvalid = SavedViewData::sanitizeState(['mode' => 'grid', 'per_page' => 10], $config, $table->columns(), $table->filters(), $table, $req);
        $this->assertArrayNotHasKey('per_page', $sanitizedInvalid);

        // 8. StateStore persistence with session driver preserves grid per_page=12 across clean visits.
        $sessionConfig = $table->resolveConfig()->stateDriver('session');
        $sessionReq = Request::create('/orders', 'GET');
        $sessionStore = $this->app['session']->driver();
        $sessionStore->start();
        $sessionReq->setLaravelSession($sessionStore);
        $sessionStore->put('tabula.state.grid_default_mode_orders', [
            'mode' => 'grid',
            'per_page' => 12,
        ]);

        $restoredState = $validator->validate($table, $sessionConfig, $sessionReq);
        $this->assertSame('grid', $restoredState->mode);
        $this->assertSame(12, $restoredState->perPage);

        // 9. Custom GridView subclass key ('gallery') uses grid row-based pagination and omits non-grid modes.
        $galleryTable = new GridSubclassGalleryTable;
        $galleryConfig = $galleryTable->resolveConfig();
        $galleryState = $validator->validate($galleryTable, $galleryConfig, Request::create('/gallery', 'GET', ['mode' => 'gallery']));
        $this->assertSame('gallery', $galleryState->mode);
        $this->assertSame(10, $galleryState->perPage);

        $galleryExec = $this->app->make(TableQueryEngine::class)->execute($galleryTable, $galleryConfig, $galleryState, Request::create('/gallery'));
        $galleryPayload = $this->app->make(TablePayloadSerializer::class)->serialize($galleryTable, $galleryConfig, $galleryState, $galleryExec, Request::create('/gallery'));
        $this->assertSame([
            'items_per_row' => 5,
            'rows_per_page' => 2,
            'rows_per_page_options' => [2, 3, 4],
            'items_per_page' => 10,
        ], $galleryPayload['meta']['grid_pagination']);
    }

    public function test_save_update_duplicate_view_and_create_snapshot_preserve_valid_grid_per_page(): void
    {
        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.snapshots.driver', 'database');

        for ($i = 1; $i <= 24; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-%03d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 100,
            ]);
        }

        Route::table('/grid-views', GridViewsAndSnapshotsOrdersTable::class)->name('grid.views');
        $user = new GenericUser(['id' => 1]);

        // 1. save_view with explicit mode=grid & valid grid per_page (8, 20), tab-bound gallery & 12, and invalid table 10.
        $saved8 = $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'save_view',
            'name' => 'Grid 8',
            'state' => [
                'mode' => 'grid',
                'per_page' => 8,
            ],
        ]);
        $saved8->assertStatus(201)
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonPath('view.state.per_page', 8);
        $saved8Id = (string) $saved8->json('view.id');

        $saved20 = $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'save_view',
            'name' => 'Grid 20',
            'state' => [
                'mode' => 'grid',
                'per_page' => 20,
            ],
        ]);
        $saved20->assertStatus(201)
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonPath('view.state.per_page', 20);
        $saved20Id = (string) $saved20->json('view.id');

        $savedGallery = $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'save_view',
            'name' => 'Gallery Tab 12',
            'state' => [
                'tab' => 'gallery',
                'per_page' => 12,
            ],
        ]);
        $savedGallery->assertStatus(201)
            ->assertJsonPath('view.state.tab', 'gallery')
            ->assertJsonPath('view.state.per_page', 12);
        $savedGalleryId = (string) $savedGallery->json('view.id');

        $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'save_view',
            'name' => 'Grid Invalid 10',
            'state' => [
                'mode' => 'grid',
                'per_page' => 10,
            ],
        ])
            ->assertStatus(201)
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonMissingPath('view.state.per_page');

        // 2. duplicate_view duplicates both PresetView (grid_12) and saved GridView (per_page: 8).
        $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'duplicate_view',
            'view_id' => 'preset:grid_12',
            'name' => 'Copied Preset 12',
        ])
            ->assertStatus(201)
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonPath('view.state.per_page', 12);

        $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'duplicate_view',
            'view_id' => $saved8Id,
            'name' => 'Copied Saved 8',
        ])
            ->assertStatus(201)
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonPath('view.state.per_page', 8);

        // 3. update_view preserves per_page when updating name only, updates to valid 20, and strips invalid 10.
        $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'update_view',
            'view_id' => $saved8Id,
            'name' => 'Grid 8 Renamed',
        ])
            ->assertOk()
            ->assertJsonPath('view.name', 'Grid 8 Renamed')
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonPath('view.state.per_page', 8);

        $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'update_view',
            'view_id' => $saved8Id,
            'state' => [
                'mode' => 'grid',
                'per_page' => 20,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonPath('view.state.per_page', 20);

        $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'update_view',
            'view_id' => $saved8Id,
            'state' => [
                'mode' => 'grid',
                'per_page' => 10,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('view.state.mode', 'grid')
            ->assertJsonMissingPath('view.state.per_page');

        // 4. create_snapshot preserves grid mode, per_page=8, and page=2 when visiting the snapshot URL.
        $snapRes = $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'create_snapshot',
            'state' => [
                'mode' => 'grid',
                'per_page' => 8,
                'page' => 2,
            ],
        ]);
        $snapRes->assertStatus(201)->assertJsonPath('ok', true);

        $snapUrl = (string) $snapRes->json('url');
        $this->getJson($snapUrl)
            ->assertOk()
            ->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 8)
            ->assertJsonPath('state.page', 2)
            ->assertJsonCount(8, 'data')
            ->assertJsonPath('meta.from', 9)
            ->assertJsonPath('meta.to', 16)
            ->assertJsonPath('data.0.cells.order_number', 'ORD-009')
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 2);

        // Snapshot with invalid grid per_page=10 strips 10 and falls back to grid default (12).
        $invalidSnapRes = $this->actingAs($user)->postJson('/grid-views/set', [
            'operation' => 'create_snapshot',
            'state' => [
                'mode' => 'grid',
                'per_page' => 10,
                'page' => 1,
            ],
        ])->assertStatus(201);

        $this->getJson((string) $invalidSnapRes->json('url'))
            ->assertOk()
            ->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 12)
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 3);

        // 5. GET payload dynamic.views preserves saved grid per_page values, and ?view= restores them cleanly.
        $indexRes = $this->actingAs($user)->getJson('/grid-views')->assertOk();
        $dynamicViews = array_column($indexRes->json('dynamic.views'), null, 'id');
        $this->assertSame(20, $dynamicViews[$saved20Id]['state']['per_page']);
        $this->assertSame(12, $dynamicViews[$savedGalleryId]['state']['per_page']);

        $this->actingAs($user)->getJson('/grid-views?view='.urlencode($saved20Id))
            ->assertOk()
            ->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 20)
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 5);

        $this->actingAs($user)->getJson('/grid-views?view='.urlencode($savedGalleryId))
            ->assertOk()
            ->assertJsonPath('state.tab', 'gallery')
            ->assertJsonPath('state.mode', 'grid')
            ->assertJsonPath('state.per_page', 12)
            ->assertJsonCount(12, 'data')
            ->assertJsonPath('meta.grid_pagination.rows_per_page', 3);
    }
}

final class GridExplicitOptionsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id')->sortable()->defaultSort('asc'),
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            GridView::make()
                ->itemsPerRow(4)
                ->rowsPerPageOptions([2, 3, 5])
                ->defaultRowsPerPage(3)
                ->titleColumn('order_number')
                ->badgeColumn('status'),
        ];
    }
}

final class GridSimplePaginationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function viewModes(): array
    {
        return [
            GridView::make()->default()->itemsPerRow(3),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->paginationMode(PaginationMode::Simple);
    }
}

final class GridCursorPaginationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function viewModes(): array
    {
        return [
            GridView::make()->default()->itemsPerRow(3),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->paginationMode(PaginationMode::Cursor);
    }
}

final class GridCollectionDataSourceTable extends AbstractTable
{
    public function dataSource(): DataSource
    {
        $rows = [];

        for ($i = 1; $i <= 9; $i++) {
            $rows[] = ['id' => $i, 'order_number' => sprintf('COL-%02d', $i)];
        }

        return CollectionDataSource::make($rows);
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function viewModes(): array
    {
        return [
            GridView::make()->default()->itemsPerRow(3),
        ];
    }
}

final class GridDefaultModeOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id')->sortable()->defaultSort('asc'),
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make(),
            GridView::make()->default()->itemsPerRow(3),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('table_preset', 'Table Preset')
                ->mode('table')
                ->perPage(10),
            PresetView::make('grid_12', 'Grid 12')
                ->mode('grid')
                ->perPage(12),
        ];
    }
}

final class GridTabBoundOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id')->sortable()->defaultSort('asc'),
            TextColumn::make('order_number'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
            TableTab::make('gallery', 'Gallery')->viewMode('grid'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            GridView::make()->itemsPerRow(3),
        ];
    }
}

final class GridSubclassGalleryTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function viewModes(): array
    {
        $gallery = new class extends GridView
        {
            public function key(): string
            {
                return 'gallery';
            }
        };

        return [
            TableView::make()->default(),
            $gallery->itemsPerRow(5)->rowsPerPageOptions([2, 3, 4])->defaultRowsPerPage(2),
        ];
    }
}

final class GridViewsAndSnapshotsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id')->sortable()->defaultSort('asc'),
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
            TableTab::make('gallery', 'Gallery')->viewMode('grid'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            GridView::make()
                ->itemsPerRow(4)
                ->rowsPerPageOptions([2, 3, 5])
                ->defaultRowsPerPage(3)
                ->titleColumn('order_number')
                ->badgeColumn('status'),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('grid_12', 'Grid 12')
                ->mode('grid')
                ->perPage(12),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->shareableSnapshots(true);
    }
}
