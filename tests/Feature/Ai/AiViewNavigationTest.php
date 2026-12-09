<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\TimelineOrientation;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\CustomViewMode;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\ListView;
use Tabula\Views\Modes\MapView;
use Tabula\Views\Modes\SplitInboxView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

enum AiNavOrderStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Processing => 'Processing',
            self::Paid => 'Paid',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Processing => 'info',
            self::Paid => 'success',
        };
    }
}

final class AiViewNavigationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_b1_opt_in_default_view_navigation_false_preserves_feat_09_bc_parity(): void
    {
        $table = new RichViewModesDefaultOffTable;
        $config = $table->resolveConfig();
        $aiOff = AiConfig::make()->query(true);
        $aiQueryFalseNavTrue = AiConfig::make()->query(false)->viewNavigation(true);
        $request = Request::create('/ai-nav-off', 'GET');

        $this->assertFalse($aiOff->allowsViewNavigation());

        $sanitizer = new AiSchemaSanitizer;
        $schemaOff = $sanitizer->buildSchema($table, $config, $aiOff, $request);
        $schemaQueryOff = $sanitizer->buildSchema($table, $config, $aiQueryFalseNavTrue, $request);

        $this->assertFalse($schemaOff->viewNavigationEnabled);
        $this->assertFalse($schemaQueryOff->viewNavigationEnabled);
        $this->assertSame([], $schemaOff->viewOptionSchemas);
        $this->assertSame([
            ['key' => 'table', 'label' => 'Table'],
            ['key' => 'kanban', 'label' => 'Kanban'],
            ['key' => 'calendar', 'label' => 'Calendar'],
        ], $schemaOff->viewModes);
        $this->assertArrayNotHasKey('view_navigation_enabled', $schemaOff->toArray());
        $this->assertArrayNotHasKey('view_option_schemas', $schemaOff->toArray());

        $jsonSchema = $schemaOff->toOutputJsonSchema();
        $this->assertArrayNotHasKey('date_window_expression', $jsonSchema['properties']['proposed_state']['properties']);
        $this->assertArrayNotHasKey('view_options', $jsonSchema['properties']['proposed_state']['properties']);
        $this->assertSame(['day', 'week', 'month', 'quarter', null], $jsonSchema['properties']['proposed_state']['properties']['date_period']['enum']);

        // TableQueryState omits view_options when empty.
        $state = $this->app->make(TableRequestValidator::class)->validate($table, $config, $request);
        $this->assertArrayNotHasKey('view_options', $state->toArray());

        // Gemini system prompt omits rule #5 when viewNavigation is false.
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'explanation' => 'Paid orders.',
                            'confidence' => 0.9,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-test-key');
        $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Paid orders',
            schema: $schemaOff,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        Http::assertSent(function ($sent): bool {
            $system = (string) ($sent->data()['systemInstruction']['parts'][0]['text'] ?? '');

            return ! str_contains($system, '5. View mode & date-window navigation');
        });

        // Endpoint strips date_window_expression and view_options when viewNavigation is disabled.
        Route::table('/orders-nav-off', RichViewModesDefaultOffTable::class)->name('orders.nav_off');
        $getRes = $this->getJson('/orders-nav-off')->assertOk();
        $getRes->assertJsonPath('schema.capabilities.ai_view_navigation', false)
            ->assertJsonPath('schema.ai.view_navigation', false);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'filters' => ['status' => 'paid'],
                'date_window_expression' => 'next month',
                'view_options' => ['group_by' => 'currency'],
            ],
            'explanation' => 'Paid orders',
        ]);

        $res = $this->postJson('/orders-nav-off/ai/query', ['prompt' => 'paid orders'])->assertOk();
        $res->assertJsonPath('patch.filters.status', 'paid');
        $this->assertContains('date_window_expression', $res->json('dropped_fields'));
        $this->assertContains('view_options', $res->json('dropped_fields'));
    }

    public function test_b2_rich_ai_table_schema_emits_all_view_mode_types_and_omits_dates_when_no_date_mode_exists(): void
    {
        $table = new FullRichViewNavigationTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $admin = new GenericUser(['id' => 1, 'role' => 'admin']);
        $request = Request::create('/orders-rich', 'GET');
        $request->setUserResolver(static fn (): GenericUser => $admin);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $this->assertTrue($schema->viewNavigationEnabled);
        $this->assertTrue($schema->toArray()['view_navigation_enabled']);
        $this->assertArrayHasKey('view_option_schemas', $schema->toArray());

        $modesByKey = array_column($schema->viewModes, null, 'key');
        $this->assertSame('table', $modesByKey['table']['type']);
        $this->assertSame('list', $modesByKey['list']['type']);
        $this->assertSame('split_inbox', $modesByKey['split']['type']);
        $this->assertSame('grid', $modesByKey['grid']['type']);
        $this->assertSame(4, $modesByKey['grid']['items_per_row']);
        $this->assertSame('map', $modesByKey['map']['type']);
        $this->assertTrue($modesByKey['map']['viewport_filtering']);
        $this->assertSame('kanban', $modesByKey['kanban']['type']);
        $this->assertSame('status', $modesByKey['kanban']['group_by_column']);
        $this->assertSame(['status', 'currency'], $modesByKey['kanban']['dynamic_group_by_columns']);
        $this->assertSame([
            ['key' => 'pending', 'label' => 'Pending'],
            ['key' => 'processing', 'label' => 'Processing'],
            ['key' => 'paid', 'label' => 'Paid'],
        ], $modesByKey['kanban']['lanes']);
        $this->assertSame('calendar', $modesByKey['calendar']['type']);
        $this->assertSame(['day', 'week', 'month'], $modesByKey['calendar']['supported_granularities']);
        $this->assertSame('timeline', $modesByKey['timeline']['type']);
        $this->assertSame(['day', 'week', 'month', 'quarter'], $modesByKey['timeline']['supported_granularities']);
        $this->assertSame('gantt', $modesByKey['gantt']['type']);
        $this->assertTrue($modesByKey['gantt']['date_paginated']);
        $this->assertSame('tree', $modesByKey['tree']['type']);
        $this->assertSame('custom', $modesByKey['heatmap']['type']);

        $jsonSchema = $schema->toOutputJsonSchema();
        $props = $jsonSchema['properties']['proposed_state']['properties'];
        $this->assertArrayHasKey('date_window_expression', $props);
        $this->assertArrayHasKey('view_options', $props);
        $this->assertSame(['day', 'week', 'month', 'quarter', null], $props['date_period']['enum']);

        // Table without any date-paginated modes omits date_window_expression and date_* fields.
        $nonDateTable = new NonDateRichNavigationTable;
        $nonDateSchema = (new AiSchemaSanitizer)->buildSchema(
            $nonDateTable,
            $nonDateTable->resolveConfig(),
            $nonDateTable->resolveConfig()->getAiConfig(),
            Request::create('/non-date', 'GET'),
        );
        $nonDateProps = $nonDateSchema->toOutputJsonSchema()['properties']['proposed_state']['properties'];
        $this->assertArrayNotHasKey('date_window_expression', $nonDateProps);
        $this->assertArrayNotHasKey('date_start', $nonDateProps);
        $this->assertArrayNotHasKey('date_end', $nonDateProps);
        $this->assertArrayNotHasKey('date_period', $nonDateProps);
    }

    public function test_b3_unauthorized_view_mode_is_isolated_from_schema_validation_and_cache(): void
    {
        Route::table('/orders-auth-nav', FullRichViewNavigationTable::class)->name('orders.auth_nav');

        $viewer = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $admin = new GenericUser(['id' => 20, 'role' => 'admin']);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'gantt',
                'date_window_expression' => 'next month',
                'filters' => ['status' => 'paid'],
            ],
            'explanation' => 'Next month on Gantt for paid orders.',
        ]);

        // Standard viewer cannot access Gantt -> mode + date_window dropped while filters.status survives.
        $viewerRes = $this->actingAs($viewer)
            ->postJson('/orders-auth-nav/ai/query', ['prompt' => 'Show me next month on Gantt for paid'])
            ->assertOk()
            ->assertJsonPath('patch.filters.status', 'paid')
            ->assertJsonPath('validated_state.mode', 'table')
            ->assertJsonPath('cached', false);

        $this->assertArrayNotHasKey('mode', $viewerRes->json('patch'));
        $this->assertArrayNotHasKey('date_start', $viewerRes->json('patch'));
        $this->assertContains('mode', $viewerRes->json('dropped_fields'));
        $this->assertContains('date_window', $viewerRes->json('dropped_fields'));

        $fake->assertLastQuerySchemaExcludesViewMode('gantt');
        $viewerJsonSchema = $fake->lastQueryRequest()->schema->toOutputJsonSchema();
        $this->assertNotContains('gantt', $viewerJsonSchema['properties']['proposed_state']['properties']['mode']['enum']);

        // Admin gets Gantt cleanly and does NOT share viewer's cache entry.
        $adminRes = $this->actingAs($admin)
            ->postJson('/orders-auth-nav/ai/query', ['prompt' => 'Show me next month on Gantt for paid'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'gantt')
            ->assertJsonPath('validated_state.mode', 'gantt')
            ->assertJsonPath('cached', false);

        $this->assertNotSame($viewerRes->json('schema_hash'), $adminRes->json('schema_hash'));
        $fake->assertLastQuerySchemaHasViewMode('gantt', 'gantt');
    }

    public function test_b4_sensitive_and_excluded_columns_are_scrubbed_from_view_metadata_and_capped(): void
    {
        $table = new SensitiveKanbanAndGanttTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $request = Request::create('/sensitive-nav', 'GET');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        $modesByKey = array_column($schema->viewModes, null, 'key');

        // MaskedTextCell group_by_column ('internal_secret') and swimlane_column ('margin_notes' excluded) must be omitted.
        $this->assertArrayNotHasKey('group_by_column', $modesByKey['kanban']);
        $this->assertArrayNotHasKey('lanes', $modesByKey['kanban']);
        $this->assertArrayNotHasKey('swimlane_column', $modesByKey['kanban']);
        $this->assertSame(['status'], $modesByKey['kanban']['dynamic_group_by_columns']);
        $this->assertSame(['status'], $schema->viewOptionSchemas['kanban']['group_by']['enum'] === ['status', null] ? ['status'] : []);

        // Gantt resource lanes capped at maxEnumOptions (5) and sensitive resource_column omitted.
        $this->assertArrayNotHasKey('resource_column', $modesByKey['gantt']);
        $this->assertCount(5, $modesByKey['gantt']['lanes']);
    }

    public function test_b5_kanban_fixed_and_dynamic_grouping_proposals_and_unauthorized_option_stripping(): void
    {
        Route::table('/orders-kanban-nav', FullRichViewNavigationTable::class)->name('orders.kanban_nav');
        Route::table('/orders-kanban-fixed', FixedKanbanTable::class)->name('orders.kanban_fixed');

        $fake = Tabula::fakeAi();

        // Fixed Kanban without SQL RowGroup: group_by: 'status' does not emit spurious dropped_fields.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'kanban',
                'group_by' => 'status',
            ],
            'explanation' => 'Switch to Kanban grouped by status.',
        ]);

        $fixedRes = $this->postJson('/orders-kanban-fixed/ai/query', ['prompt' => 'Switch to Kanban grouped by status'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'kanban')
            ->assertJsonPath('validated_state.mode', 'kanban')
            ->assertJsonPath('dropped_fields', []);

        $this->assertSame('mode:kanban', $fixedRes->json('applied_chips.0.type').':'.$fixedRes->json('applied_chips.0.key'));

        // Dynamic Kanban: view_options.group_by = 'currency' validates and emits View + Board grouping chips,
        // while unauthorized/excluded view_options.group_by = 'internal_secret' is stripped.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'kanban',
                'view_options' => ['group_by' => 'currency'],
            ],
            'explanation' => 'Switching to Kanban grouped by Currency.',
        ]);

        $dynRes = $this->postJson('/orders-kanban-nav/ai/query', ['prompt' => 'Switch to Kanban grouped by currency'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'kanban')
            ->assertJsonPath('patch.view_options.group_by', 'currency')
            ->assertJsonPath('validated_state.view_options.group_by', 'currency')
            ->assertJsonPath('dropped_fields', [])
            ->assertJsonPath('applied_chips.0.type', 'mode')
            ->assertJsonPath('applied_chips.0.meta.view_type', 'kanban')
            ->assertJsonPath('applied_chips.1.type', 'view_option')
            ->assertJsonPath('applied_chips.1.key', 'group_by')
            ->assertJsonPath('applied_chips.1.label', 'Board grouping')
            ->assertJsonPath('applied_chips.1.value_label', 'Currency')
            ->assertJsonPath('applied_chips.1.meta.mode', 'kanban');

        // Cached hit hydrates viewOptions cleanly.
        $this->postJson('/orders-kanban-nav/ai/query', ['prompt' => 'Switch to Kanban grouped by currency'])
            ->assertOk()
            ->assertJsonPath('cached', true)
            ->assertJsonPath('validated_state.view_options.group_by', 'currency');

        // Unauthorized dynamic group_by ('internal_secret') is stripped while mode: 'kanban' survives.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'kanban',
                'view_options' => ['group_by' => 'internal_secret'],
            ],
            'explanation' => 'Attempt secret grouping.',
        ]);

        $stripped = $this->postJson('/orders-kanban-nav/ai/query', ['prompt' => 'Kanban by secret'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'kanban');

        $this->assertContains('view_options.group_by', $stripped->json('dropped_fields'));
        $this->assertArrayNotHasKey('view_options', $stripped->json('patch'));
    }

    public function test_b6_and_b7_gantt_relative_date_resolution_mode_switch_cleanup_and_calendar_clamping(): void
    {
        Route::table('/orders-schedule-nav', FullRichViewNavigationTable::class)->name('orders.schedule_nav');
        $admin = new GenericUser(['id' => 30, 'role' => 'admin']);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'gantt',
                'date_window_expression' => 'next month',
                'date_start' => '2099-01-01', // Should be ignored in favor of PHP resolution
                'filters' => ['status' => 'paid'],
            ],
            'explanation' => 'Showing paid projects for November 2026 in Gantt view.',
        ]);

        $ganttRes = $this->actingAs($admin)->postJson('/orders-schedule-nav/ai/query', [
            'prompt' => 'Show me next month on the Gantt chart for paid orders',
            'state' => [
                'mode' => 'table',
                'now' => '2026-10-15T14:00:00Z',
            ],
        ])->assertOk()
            ->assertJsonPath('patch.mode', 'gantt')
            ->assertJsonPath('patch.filters.status', 'paid')
            ->assertJsonPath('patch.date_start', '2026-11-01')
            ->assertJsonPath('patch.date_end', '2026-11-30')
            ->assertJsonPath('patch.date_period', 'month')
            ->assertJsonPath('validated_state.date_start', '2026-11-01')
            ->assertJsonPath('validated_state.date_end', '2026-11-30')
            ->assertJsonPath('validated_state.date_period', 'month')
            ->assertJsonPath('dropped_fields', []);

        $this->assertArrayNotHasKey('date_window_expression', $ganttRes->json('patch'));
        $chipsByType = array_column($ganttRes->json('applied_chips'), null, 'type');
        $this->assertSame('November 2026 (Month · 2026-11-01 – 2026-11-30)', $chipsByType['date_window']['value_label']);
        $this->assertSame([
            'start' => '2026-11-01',
            'end' => '2026-11-30',
            'period' => 'month',
            'timezone' => 'Europe/Berlin',
            'mode' => 'gantt',
        ], $chipsByType['date_window']['meta']);

        // Switching from gantt (with active dates) back to table clears stale date_start/date_end/date_period.
        $fake->respondWithQuery([
            'proposed_state' => ['mode' => 'table'],
            'explanation' => 'Back to table view.',
        ]);

        $backToTable = $this->actingAs($admin)->postJson('/orders-schedule-nav/ai/query', [
            'prompt' => 'Switch back to table view',
            'state' => [
                'mode' => 'gantt',
                'date_start' => '2026-11-01',
                'date_end' => '2026-11-30',
                'date_period' => 'month',
            ],
        ])->assertOk()
            ->assertJsonPath('patch.mode', 'table')
            ->assertJsonPath('patch.date_start', null)
            ->assertJsonPath('patch.date_end', null)
            ->assertJsonPath('patch.date_period', null)
            ->assertJsonPath('validated_state.date_start', null)
            ->assertJsonPath('validated_state.date_end', null)
            ->assertJsonPath('validated_state.date_period', null);

        $this->assertCount(1, $backToTable->json('applied_chips'));
        $this->assertSame('mode', $backToTable->json('applied_chips.0.type'));

        // B7: Calendar + Q4 2026 clamps quarter -> month with helpful ambiguity.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'calendar',
                'date_window_expression' => 'Q4 2026',
            ],
            'explanation' => 'Opening Calendar view for Q4 2026.',
        ]);

        $calRes = $this->actingAs($admin)->postJson('/orders-schedule-nav/ai/query', [
            'prompt' => 'Open Calendar view for Q4 2026',
            'state' => ['mode' => 'table'],
        ])->assertOk()
            ->assertJsonPath('patch.mode', 'calendar')
            ->assertJsonPath('patch.date_start', '2026-10-01')
            ->assertJsonPath('patch.date_end', '2026-12-31')
            ->assertJsonPath('patch.date_period', 'month')
            ->assertJsonPath('dropped_fields', []);

        $calChips = array_column($calRes->json('applied_chips'), null, 'type');
        $this->assertSame('Q4 2026 (Month · 2026-10-01 – 2026-12-31)', $calChips['date_window']['value_label']);
        $this->assertNotEmpty($calRes->json('ambiguities'));
        $this->assertStringContainsString('Calendar view supports', $calRes->json('ambiguities.0'));

        // Strict API validation rejects unsupported date_period=quarter on CalendarView.
        $this->getJson('/orders-schedule-nav?mode=calendar&date_period=quarter')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_period']);
    }

    public function test_b9_dst_spring_forward_and_fall_back_utc_query_bounds_include_every_local_record(): void
    {
        // America/New_York spring forward on 2026-03-08 (UTC-5 -> UTC-4 at 02:00 local = 07:00Z).
        Order::create(['order_number' => 'NY-SPRING-BEFORE', 'ordered_at' => '2026-03-08 04:59:59']);
        Order::create(['order_number' => 'NY-SPRING-START', 'ordered_at' => '2026-03-08 05:00:00']);
        Order::create(['order_number' => 'NY-SPRING-END', 'ordered_at' => '2026-03-09 03:59:59']);
        Order::create(['order_number' => 'NY-SPRING-AFTER', 'ordered_at' => '2026-03-09 04:00:00']);

        // America/New_York fall back on 2026-11-01 (UTC-4 -> UTC-5 at 02:00 local = 06:00Z).
        Order::create(['order_number' => 'NY-FALL-BEFORE', 'ordered_at' => '2026-11-01 03:59:59']);
        Order::create(['order_number' => 'NY-FALL-START', 'ordered_at' => '2026-11-01 04:00:00']);
        Order::create(['order_number' => 'NY-FALL-END', 'ordered_at' => '2026-11-02 04:59:59']);
        Order::create(['order_number' => 'NY-FALL-AFTER', 'ordered_at' => '2026-11-02 05:00:00']);

        $table = new NewYorkCalendarTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        Route::table('/ny-dst', NewYorkCalendarTable::class)->name('ny.dst');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['mode' => 'calendar', 'date_window_expression' => 'today'],
            'explanation' => 'Today on calendar.',
        ]);

        $springRes = $this->postJson('/ny-dst/ai/query', [
            'prompt' => 'Today on calendar',
            'state' => ['now' => '2026-03-08T15:00:00Z'],
        ])->assertOk();

        $springState = $validator->validateQueryStateArray($table, $config, $springRes->json('validated_state'), Request::create('/ny-dst'));
        $springNumbers = $engine->execute($table, $config, $springState, Request::create('/ny-dst'))
            ->result->rows->pluck('order_number')->all();
        $this->assertSame(['NY-SPRING-START', 'NY-SPRING-END'], $springNumbers);

        $fallRes = $this->postJson('/ny-dst/ai/query', [
            'prompt' => 'Today on calendar',
            'state' => ['now' => '2026-11-01T15:00:00Z'],
        ])->assertOk();

        $fallState = $validator->validateQueryStateArray($table, $config, $fallRes->json('validated_state'), Request::create('/ny-dst'));
        $fallNumbers = $engine->execute($table, $config, $fallState, Request::create('/ny-dst'))
            ->result->rows->pluck('order_number')->all();
        $this->assertSame(['NY-FALL-START', 'NY-FALL-END'], $fallNumbers);
    }

    public function test_b10_local_midnight_divergence_and_cache_rollover_isolation(): void
    {
        Route::table('/auckland-nav', AucklandCalendarTable::class)->name('auckland.nav');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['mode' => 'calendar', 'date_window_expression' => 'this month'],
            'explanation' => 'This month in Auckland.',
        ]);

        // 2026-10-31T13:00:00Z is 2026-11-01 02:00:00 in Pacific/Auckland (UTC+13) -> November 2026!
        CarbonImmutable::setTestNow('2026-10-31 13:00:00');
        $novRes = $this->postJson('/auckland-nav/ai/query', ['prompt' => 'This month on calendar'])
            ->assertOk()
            ->assertJsonPath('patch.date_start', '2026-11-01')
            ->assertJsonPath('patch.date_end', '2026-11-30')
            ->assertJsonPath('cached', false);

        // 10 seconds later on the SAME local date -> cache HIT!
        CarbonImmutable::setTestNow('2026-10-31 13:00:10');
        $this->postJson('/auckland-nav/ai/query', ['prompt' => 'This month on calendar'])
            ->assertOk()
            ->assertJsonPath('cached', true);

        // Local midnight rollover in Pacific/Auckland:
        // 2026-11-15 23:59:00 NZDT (+13:00) = 2026-11-15 10:59:00Z -> local date 2026-11-15
        // 2026-11-16 00:01:00 NZDT (+13:00) = 2026-11-15 11:01:00Z -> local date 2026-11-16
        $fake->respondWithQuery([
            'proposed_state' => ['mode' => 'calendar', 'date_window_expression' => 'today'],
            'explanation' => 'Today on calendar.',
        ]);

        CarbonImmutable::setTestNow('2026-11-15 10:59:00');
        $beforeMidnight = $this->postJson('/auckland-nav/ai/query', ['prompt' => 'Show today on calendar'])
            ->assertOk()
            ->assertJsonPath('patch.date_start', '2026-11-15')
            ->assertJsonPath('cached', false);

        CarbonImmutable::setTestNow('2026-11-15 11:01:00');
        $afterMidnight = $this->postJson('/auckland-nav/ai/query', ['prompt' => 'Show today on calendar'])
            ->assertOk()
            ->assertJsonPath('patch.date_start', '2026-11-16')
            ->assertJsonPath('cached', false);

        $this->assertNotSame($beforeMidnight->json('patch.date_start'), $afterMidnight->json('patch.date_start'));
        $this->assertNotNull($novRes);
    }

    public function test_b11_rejects_dos_spans_inverted_bounds_and_date_windows_on_non_date_modes(): void
    {
        Route::table('/orders-dos-nav', FullRichViewNavigationTable::class)->name('orders.dos_nav');
        $fake = Tabula::fakeAi();

        // Excessive span (>366 days) with no sibling fields -> 422 ai_proposal_empty.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'calendar',
                'date_window_expression' => 'next 500 days',
            ],
            'explanation' => 'Next 500 days.',
        ]);
        $tooLong = $this->postJson('/orders-dos-nav/ai/query', ['prompt' => 'next 500 days on calendar'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'calendar');
        $this->assertContains('date_window_expression', $tooLong->json('dropped_fields'));
        $this->assertNotEmpty($tooLong->json('ambiguities'));

        // Out-of-bounds year raw date_start/date_end alone on already-active calendar -> 422 ai_proposal_empty.
        $fake->respondWithQuery([
            'proposed_state' => [
                'date_start' => '1900-01-01',
                'date_end' => '2099-12-31',
            ],
            'explanation' => 'Two centuries.',
        ]);
        $this->postJson('/orders-dos-nav/ai/query', [
            'prompt' => '1900 to 2099',
            'state' => ['mode' => 'calendar'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('dropped_fields.0', 'date_window');

        // Inverted bounds -> 422 ai_proposal_empty.
        $fake->respondWithQuery([
            'proposed_state' => [
                'date_start' => '2099-01-01',
                'date_end' => '2026-01-01',
            ],
            'explanation' => 'Inverted.',
        ]);
        $this->postJson('/orders-dos-nav/ai/query', [
            'prompt' => '2099 to 2026',
            'state' => ['mode' => 'calendar'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('dropped_fields.0', 'date_window');

        // Date window targeting TableView / KanbanView is rejected.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'kanban',
                'date_window_expression' => 'next month',
            ],
            'explanation' => 'Kanban next month.',
        ]);
        $kanbanDate = $this->postJson('/orders-dos-nav/ai/query', ['prompt' => 'Kanban next month'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'kanban');
        $this->assertContains('date_window', $kanbanDate->json('dropped_fields'));
        $this->assertArrayNotHasKey('date_start', $kanbanDate->json('patch'));
    }

    public function test_b12_prototype_pollution_rejection_view_options_validation_and_grid_per_page_reconciliation(): void
    {
        Route::table('/orders-proto-grid', FullRichViewNavigationTable::class)->name('orders.proto_grid');
        $fake = Tabula::fakeAi();

        // Prototype pollution key inside view_options is stripped while valid orientation survives.
        $fake->respondWithQuery([
            'proposed_state' => [
                'mode' => 'timeline',
                'view_options' => [
                    '__proto__' => 'polluted',
                    'orientation' => 'horizontal',
                ],
            ],
            'explanation' => 'Timeline in horizontal layout.',
        ]);

        $timelineRes = $this->postJson('/orders-proto-grid/ai/query', ['prompt' => 'Timeline horizontal'])
            ->assertOk()
            ->assertJsonPath('patch.mode', 'timeline')
            ->assertJsonPath('patch.view_options.orientation', 'horizontal')
            ->assertJsonPath('validated_state.view_options.orientation', 'horizontal');

        $this->assertContains('view_options.__proto__', $timelineRes->json('dropped_fields'));
        $this->assertSame('Timeline layout', $timelineRes->json('applied_chips.1.label'));
        $this->assertSame('Horizontal', $timelineRes->json('applied_chips.1.value_label'));

        // Direct TableRequestValidator rejects prototype pollution keys unconditionally, even in non-strict mode.
        $table = new FullRichViewNavigationTable;
        $validator = $this->app->make(TableRequestValidator::class);
        $nonStrictConfig = $table->resolveConfig()->strictApiValidation(false);

        $caughtPrototypeException = false;
        try {
            $validator->validateQueryStateArray($table, $nonStrictConfig, [
                'mode' => 'timeline',
                'view_options' => ['__proto__' => 'bad', 'orientation' => 'horizontal'],
            ], Request::create('/orders-proto-grid'));
        } catch (ValidationException $e) {
            $caughtPrototypeException = true;
            $this->assertArrayHasKey('view_options', $e->errors());
        }
        $this->assertTrue($caughtPrototypeException, 'Expected ValidationException for __proto__ in view_options.');

        // Non-strict web visit strips unknown non-pollution view_options while strict API rejects them with 422.
        $webState = $validator->validate(
            $table,
            $nonStrictConfig,
            Request::create('/orders-proto-grid', 'GET', [
                'mode' => 'timeline',
                'view_options' => ['orientation' => 'horizontal', 'unknown_key' => 'ignored'],
            ]),
            isWebPageVisit: true,
        );
        $this->assertSame(['orientation' => 'horizontal'], $webState->viewOptions);

        $this->getJson('/orders-proto-grid?mode=table&view_options[orientation]=horizontal')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['view_options']);

        $this->getJson('/orders-proto-grid?mode=timeline&view_options[unknown_key]=bad')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['view_options.unknown_key']);

        // Switching from table (per_page: 25) to 4-col GridView reconciles per_page cleanly to 12.
        $fake->respondWithQuery([
            'proposed_state' => ['mode' => 'grid'],
            'explanation' => 'Switch to Grid view.',
        ]);

        $gridRes = $this->postJson('/orders-proto-grid/ai/query', [
            'prompt' => 'Switch to grid view',
            'state' => ['mode' => 'table', 'per_page' => 25],
        ])->assertOk()
            ->assertJsonPath('patch.mode', 'grid')
            ->assertJsonPath('validated_state.mode', 'grid')
            ->assertJsonPath('validated_state.per_page', 12);

        $this->assertSame([], $gridRes->json('dropped_fields'));

        // Explicit invalid Grid per_page still fails strict HTTP validation (BC invariant).
        $this->getJson('/orders-proto-grid?mode=grid&per_page=10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // Gemini driver appends rule #5 and rich JSON schema when viewNavigation is enabled.
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'proposed_state' => ['mode' => 'timeline', 'date_window_expression' => 'next week'],
                            'explanation' => 'Timeline next week.',
                            'confidence' => 0.95,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $table->resolveConfig()->getAiConfig(), Request::create('/orders-proto-grid'));
        $gemini = new GeminiAiDriver(apiKey: 'secret-test-key');
        $gemini->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Timeline next week',
            schema: $schema,
            currentState: ['mode' => 'table'],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        Http::assertSent(function ($sent): bool {
            $data = $sent->data();
            $system = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $jsonProps = $data['generationConfig']['responseJsonSchema']['properties']['proposed_state']['properties'] ?? [];

            return str_contains($system, '5. View mode & date-window navigation')
                && array_key_exists('date_window_expression', $jsonProps)
                && array_key_exists('view_options', $jsonProps);
        });
    }

    public function test_b13_public_embed_strips_ai_view_navigation_capability_and_schema(): void
    {
        Order::create(['order_number' => 'ORD-EMB-1', 'status' => 'paid', 'amount_cents' => 1000]);

        $table = new FullRichViewNavigationTable;
        $config = $table->resolveConfig();
        $request = Request::create('/embed-nav', 'GET');

        $state = $this->app->make(TableRequestValidator::class)->validate($table, $config, $request);
        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $request);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $fullPayload = $serializer->serialize($table, $config, $state, $execution, $request);
        $this->assertTrue($fullPayload['schema']['capabilities']['ai_view_navigation']);
        $this->assertTrue($fullPayload['schema']['ai']['view_navigation']);

        $embedPayload = $serializer->stripPayloadForEmbed($fullPayload, $table, $config, $request);
        $this->assertFalse($embedPayload['schema']['capabilities']['ai_view_navigation']);
        $this->assertFalse($embedPayload['schema']['capabilities']['ai_query']);
        $this->assertNull($embedPayload['schema']['ai']);
        $this->assertNull($embedPayload['endpoints']['ai_query']);
    }
}

final class RichViewModesDefaultOffTable extends AbstractTable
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
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()->groupBy('status', AiNavOrderStatus::class),
            CalendarView::make()->dateColumn('ordered_at'),
        ];
    }
}

final class FullRichViewNavigationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->timezone('Europe/Berlin')
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(25)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->viewNavigation(true)
                    ->excludeColumns(['internal_secret']),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status'),
            TextColumn::make('currency', 'Currency'),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            ListView::make()->titleColumn('order_number'),
            SplitInboxView::make()->titleColumn('order_number'),
            GridView::make()->itemsPerRow(4)->rowsPerPageOptions([2, 3, 5])->defaultRowsPerPage(3),
            MapView::make()->filterByViewport(),
            KanbanView::make()
                ->groupBy('status', AiNavOrderStatus::class)
                ->allowDynamicGroupBy(['status', 'currency', 'internal_secret']),
            CalendarView::make()->dateColumn('ordered_at'),
            TimelineView::make()
                ->startDateColumn('ordered_at')
                ->orientation(TimelineOrientation::Vertical)
                ->allowOrientationSwitch(),
            CustomViewMode::make('gantt', 'Gantt')
                ->aiType('gantt')
                ->datePaginated(true, ['day', 'week', 'month', 'quarter'], 'ordered_at', 'month')
                ->aiMetadata([
                    'start_date_column' => 'ordered_at',
                    'lanes' => [
                        ['key' => 'eu-eng', 'label' => 'Europe Engineering'],
                        ['key' => 'us-eng', 'label' => 'US Engineering'],
                    ],
                ])
                ->authorize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin'),
            CustomViewMode::make('tree', 'Tree')
                ->aiType('tree')
                ->aiMetadata(['hierarchy_column' => 'parent_id', 'default_expanded_depth' => 1]),
            CustomViewMode::make('heatmap', 'Heatmap'),
        ];
    }
}

final class NonDateRichNavigationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->viewNavigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()->groupBy('status', AiNavOrderStatus::class),
        ];
    }
}

final class SensitiveKanbanAndGanttTable extends AbstractTable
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
                ->viewNavigation(true)
                ->maxEnumOptions(5)
                ->excludeColumns(['margin_notes']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('margin_notes'),
            TextColumn::make('hidden_col')->visible(false),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()
                ->groupBy('internal_secret', ['a' => 'Alpha', 'b' => 'Beta'])
                ->swimlaneBy('margin_notes')
                ->allowDynamicGroupBy(['status', 'internal_secret', 'margin_notes', 'hidden_col']),
            CustomViewMode::make('gantt', 'Gantt')
                ->aiType('gantt')
                ->datePaginated(true)
                ->aiMetadata([
                    'resource_column' => 'internal_secret',
                    'lanes' => [
                        ['key' => 'l1', 'label' => 'Lane 1'],
                        ['key' => 'l2', 'label' => 'Lane 2'],
                        ['key' => 'l3', 'label' => 'Lane 3'],
                        ['key' => 'l4', 'label' => 'Lane 4'],
                        ['key' => 'l5', 'label' => 'Lane 5'],
                        ['key' => 'l6', 'label' => 'Lane 6'],
                        ['key' => 'l7', 'label' => 'Lane 7'],
                    ],
                ]),
        ];
    }
}

final class FixedKanbanTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->viewNavigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            KanbanView::make()->groupBy('status', AiNavOrderStatus::class),
        ];
    }
}

final class NewYorkCalendarTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->timezone('America/New_York')
            ->ai(AiConfig::make()->query(true)->viewNavigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function viewModes(): array
    {
        return [
            CalendarView::make()->default()->dateColumn('ordered_at'),
        ];
    }
}

final class AucklandCalendarTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->timezone('Pacific/Auckland')
            ->ai(AiConfig::make()->query(true)->viewNavigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function viewModes(): array
    {
        return [
            CalendarView::make()->default()->dateColumn('ordered_at'),
        ];
    }
}
