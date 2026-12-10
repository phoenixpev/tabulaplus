<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\AiCompoundProposalComposer;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\PreferenceStore;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Routing\TableRouteRegistry;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;

final class AiCompoundProposalsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        ConditionalFormattingBridge::resetForTesting();
        AiFormattingSchemaBuilder::flushRequestCache();
        AiSchemaSanitizer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();
    }

    protected function tearDown(): void
    {
        ConditionalFormattingBridge::resetForTesting();
        AiFormattingSchemaBuilder::flushRequestCache();
        AiSchemaSanitizer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();

        parent::tearDown();
    }

    public function test_compound_is_off_by_default(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 2500]);

        Route::table('/cmp-default', CompoundDisabledTable::class)->name('cmp.default');

        $fake = Tabula::fakeAi();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $listRes = $this->getJson('/cmp-default')->assertOk();
        $this->assertSame(false, $listRes->json('schema.capabilities.ai_compound_proposals'));
        $this->assertSame(false, $listRes->json('schema.capabilities.ai_transient_highlights'));
        $this->assertSame(false, $listRes->json('schema.ai.compound_proposals'));
        $this->assertSame(false, $listRes->json('schema.ai.transient_highlights'));
        $this->assertNull($listRes->json('endpoints.ai_compound'));

        DB::flushQueryLog();
        $this->postJson('/cmp-default/ai/compound', ['prompt' => 'Show pending and highlight amber'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
        $postQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $postQueries);
        $this->assertCount(0, $fake->recordedQueries());
        $this->assertCount(0, $fake->recordedFormattingRequests());
        $this->assertCount(0, $fake->recordedSavedViews());
    }

    public function test_compound_enabled_registers_route_and_capabilities(): void
    {
        Route::table('/cmp-only', CompoundEnabledTable::class)->name('cmp.only')->only(['get', 'ai.compound']);
        Route::table('/cmp-without-ai', CompoundEnabledTable::class)->name('cmp.without_ai')->withoutAi();
        Route::table('/cmp-on', CompoundEnabledTable::class)->name('cmp.on');

        $this->assertTrue(Route::has('cmp.only.ai.compound'));
        $this->assertFalse(Route::has('cmp.only.ai.query'));
        $this->assertFalse(Route::has('cmp.without_ai.ai.compound'));
        $this->assertFalse(Route::has('cmp.without_ai.scoped.ai.compound'));
        $this->assertTrue(Route::has('cmp.on.ai.compound'));
        $this->assertTrue(Route::has('cmp.on.scoped.ai.compound'));

        $user = new GenericUser(['id' => 1, 'can_manage' => true]);

        $this->actingAs($user)
            ->getJson('/cmp-on')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compound_proposals', true)
            ->assertJsonPath('schema.capabilities.ai_transient_highlights', true)
            ->assertJsonPath('schema.ai.compound_proposals', true)
            ->assertJsonPath('schema.ai.transient_highlights', true)
            ->assertJsonPath('endpoints.ai_compound', '/cmp-on/ai/compound');

        // Embed strips compound capabilities and endpoint.
        $embedTable = (new CompoundEnabledTable)->forRoutePrefix('cmp.on');
        $embedUrl = $this->app->make(TableRouteRegistry::class)->embedSignedUrl(
            $embedTable,
            $embedTable->resolveConfig(),
        );
        $this->assertNotNull($embedUrl);
        $this->actingAs($user)
            ->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compound_proposals', false)
            ->assertJsonPath('schema.capabilities.ai_transient_highlights', false)
            ->assertJsonPath('endpoints.ai_compound', null);

        // X-Tabula-Contract mismatch returns 409; contract 1 passes.
        $this->actingAs($user)
            ->postJson('/cmp-on/ai/compound', ['prompt' => 'Show pending'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered pending.',
            confidence: 0.9,
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Pending Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Amber highlight.',
            confidence: 0.85,
        ));

        $this->actingAs($user)
            ->postJson('/cmp-on/ai/compound', ['prompt' => 'Show pending and highlight amber'], ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('compound_proposal.available_sections', ['query', 'formatting']);
    }

    public function test_compound_defaults_to_query_and_formatting_sections(): void
    {
        Route::table('/cmp-defaults', CompoundEnabledTable::class)->name('cmp.defaults');

        $user = new GenericUser(['id' => 2, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered to pending.',
            confidence: 0.92,
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Pending Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Highlighted pending in amber.',
            confidence: 0.88,
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-defaults/ai/compound', ['prompt' => 'Show pending and highlight amber'])
            ->assertOk();

        $res->assertJsonPath('compound_proposal.available_sections', ['query', 'formatting'])
            ->assertJsonPath('compound_proposal.skipped_sections', [])
            ->assertJsonPath('compound_proposal.sections.saved_view', null);

        $this->assertCount(1, $fake->recordedQueries());
        $this->assertCount(1, $fake->recordedFormattingRequests());
        $this->assertCount(0, $fake->recordedSavedViews());
    }

    public function test_compound_returns_query_and_formatting_payloads_including_transient_and_chart(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 8000]);

        Route::table('/cmp-payloads', CompoundEnabledTable::class)->name('cmp.payloads');

        $user = new GenericUser(['id' => 3, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered to pending orders.',
            confidence: 0.93,
            usage: new AiTokenUsage(50, 20, 70),
            chartProposal: [
                'chart_type' => 'bar',
                'title' => 'Orders by Status',
                'x_column' => 'status',
                'aggregate' => 'count',
                'metric_column' => null,
            ],
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Pending Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Amber highlight for pending rows.',
            confidence: 0.86,
            usage: new AiTokenUsage(40, 30, 70),
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-payloads/ai/compound', ['prompt' => 'Show pending orders, chart by status, highlight amber'])
            ->assertOk();

        $cmp = $res->json('compound_proposal');
        $this->assertStringStartsWith('tb_ai_cmp_', $cmp['proposal_id']);
        $this->assertSame(['query', 'formatting', 'chart'], $cmp['available_sections']);
        $this->assertSame('Filtered to pending orders.', $cmp['explanation']);
        $this->assertSame(0.86, $cmp['confidence']);
        $this->assertTrue($cmp['sections']['formatting']['transient']);
        $this->assertSame(5, $cmp['sections']['formatting']['max_transient_rules']);
        $this->assertSame('pending', $cmp['sections']['query']['patch']['filters']['status']);
        $this->assertNotNull($cmp['sections']['query']['chart_proposal']);
    }

    public function test_compound_degrades_when_formatting_is_empty(): void
    {
        Route::table('/cmp-fmt-empty', CompoundEnabledTable::class)->name('cmp.fmt_empty');

        $user = new GenericUser(['id' => 4, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Filtered paid orders.',
            confidence: 0.95,
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [],
            explanation: 'No rules.',
            confidence: 0.1,
            ambiguities: ['Unclear highlight style.'],
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-fmt-empty/ai/compound', ['prompt' => 'Show paid orders'])
            ->assertOk();

        $res->assertJsonPath('compound_proposal.available_sections', ['query'])
            ->assertJsonPath('compound_proposal.sections.formatting', null)
            ->assertJsonPath('compound_proposal.sections.query.patch.filters.status', 'paid')
            ->assertJsonPath('compound_proposal.skipped_sections.0.key', 'formatting')
            ->assertJsonPath('compound_proposal.skipped_sections.0.reason', 'empty');
        $this->assertSame([], $res->json('compound_proposal.warnings'));
    }

    public function test_compound_degrades_when_query_is_empty(): void
    {
        Route::table('/cmp-qry-empty', CompoundEnabledTable::class)->name('cmp.qry_empty');

        $user = new GenericUser(['id' => 5, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [],
            explanation: 'No filters.',
            confidence: 0.0,
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'High Value', 'amount_cents', 'gt', 50000, 'warning')],
            explanation: 'Highlight high value orders in amber.',
            confidence: 0.91,
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-qry-empty/ai/compound', ['prompt' => 'Highlight high value orders'])
            ->assertOk();

        $res->assertJsonPath('compound_proposal.available_sections', ['formatting'])
            ->assertJsonPath('compound_proposal.sections.query', null)
            ->assertJsonPath('compound_proposal.sections.formatting.proposed_rules.0.name', 'High Value')
            ->assertJsonPath('compound_proposal.skipped_sections.0.key', 'query')
            ->assertJsonPath('compound_proposal.skipped_sections.0.reason', 'empty');
    }

    public function test_compound_all_sections_empty_returns_422(): void
    {
        Route::table('/cmp-all-empty', CompoundEnabledTable::class)->name('cmp.all_empty');

        $user = new GenericUser(['id' => 6, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [],
            explanation: '',
            confidence: 0.0,
            ambiguities: ['Could not map prompt to any filter.'],
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [],
            explanation: '',
            confidence: 0.0,
            ambiguities: ['Could not map prompt to any highlight.'],
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-all-empty/ai/compound', ['prompt' => 'make it look better'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty');

        $this->assertArrayNotHasKey('compound_proposal', $res->json());
        $this->assertNotEmpty($res->json('ambiguities'));
    }

    public function test_compound_propagates_driver_unavailable_for_query(): void
    {
        Route::table('/cmp-drv-unavail', CompoundEnabledTable::class)->name('cmp.drv_unavail');

        $user = new GenericUser(['id' => 7, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->failWith(AiDriverUnavailableException::unconfigured('fake'), 'query');
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Should Not Run', 'status', 'equals', 'paid', 'success')],
            explanation: 'Should not run.',
        ));

        $this->actingAs($user)
            ->postJson('/cmp-drv-unavail/ai/compound', ['prompt' => 'Show paid and highlight green'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable');

        // Order guarantee: formatting driver must NOT be called after query driver_unavailable.
        $this->assertCount(1, $fake->recordedQueries());
        $this->assertCount(0, $fake->recordedFormattingRequests());
    }

    public function test_compound_formatting_driver_unavailable_degrades(): void
    {
        Route::table('/cmp-fmt-unavail', CompoundEnabledTable::class)->name('cmp.fmt_unavail');

        $user = new GenericUser(['id' => 8, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Filtered paid.',
            confidence: 0.95,
        ));
        $fake->failWith(AiDriverUnavailableException::unsupportedCapability('fake', 'conditional_formatting'), 'conditional_formatting');

        $res = $this->actingAs($user)
            ->postJson('/cmp-fmt-unavail/ai/compound', ['prompt' => 'Show paid and highlight green'])
            ->assertOk();

        $res->assertJsonPath('compound_proposal.available_sections', ['query'])
            ->assertJsonPath('compound_proposal.sections.formatting', null)
            ->assertJsonPath('compound_proposal.skipped_sections.0.key', 'formatting')
            ->assertJsonPath('compound_proposal.skipped_sections.0.reason', 'driver_unavailable');
    }

    public function test_compound_saved_view_section_requires_explicit_request_and_respects_quota(): void
    {
        config()->set('tabula.preferences.max_views_per_user_per_table', 1);
        Route::table('/cmp-sv', CompoundEnabledTable::class)->name('cmp.sv');

        $user = new GenericUser(['id' => 9, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered pending.',
            confidence: 0.9,
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Pending Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Amber highlight.',
            confidence: 0.9,
        ));
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Overdue Risk',
            statePatch: ['filters' => ['status' => 'pending']],
            formattingRules: [$this->rawAiRule('sv_r1', 'Pending Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Saved Overdue Risk.',
            confidence: 0.91,
        ));

        // 1. Without saved_view in sections -> proposeSavedView never called.
        $this->actingAs($user)
            ->postJson('/cmp-sv/ai/compound', ['prompt' => 'Show pending, highlight amber, save as Overdue Risk'])
            ->assertOk()
            ->assertJsonPath('compound_proposal.available_sections', ['query', 'formatting']);
        $this->assertCount(0, $fake->recordedSavedViews());

        // 2. With saved_view in sections -> section present.
        $res = $this->actingAs($user)
            ->postJson('/cmp-sv/ai/compound', [
                'prompt' => 'Show pending, highlight amber, save as Overdue Risk',
                'sections' => ['query', 'formatting', 'saved_view'],
            ])
            ->assertOk();

        $res->assertJsonPath('compound_proposal.available_sections', ['query', 'formatting', 'saved_view'])
            ->assertJsonPath('compound_proposal.sections.saved_view.name', 'Overdue Risk')
            ->assertJsonPath('compound_proposal.sections.saved_view.formatting_rules.0.name', 'Pending Amber');
        $this->assertCount(1, $fake->recordedSavedViews());

        // 3. Exhaust quota -> saved_view quota propagates as 422.
        $store = new DatabasePreferenceStore;
        $req = Request::create('/cmp-sv');
        $req->setUserResolver(static fn (): GenericUser => $user);
        $store->createView($req, 'cmp_orders', new SavedViewData(id: '', name: 'Existing View'));

        $this->actingAs($user)
            ->postJson('/cmp-sv/ai/compound', [
                'prompt' => 'Show pending and save as Another View',
                'sections' => ['query', 'formatting', 'saved_view'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_view_quota_exceeded');
    }

    public function test_compound_never_persists_rules_or_views(): void
    {
        Route::table('/cmp-nopersist', CompoundEnabledTable::class)->name('cmp.nopersist');

        $spy = new class implements PreferenceStore
        {
            public int $writes = 0;

            public function isServerBacked(): bool
            {
                return true;
            }

            public function getPreferences(Request $request, string $tableName): ?ColumnPreferences
            {
                return null;
            }

            public function savePreferences(Request $request, string $tableName, ColumnPreferences $preferences): void
            {
                $this->writes++;
            }

            public function resetPreferences(Request $request, string $tableName): void
            {
                $this->writes++;
            }

            public function listViews(Request $request, string $tableName): array
            {
                return [];
            }

            public function createView(Request $request, string $tableName, SavedViewData $view): SavedViewData
            {
                $this->writes++;

                return $view;
            }

            public function updateView(Request $request, string $tableName, string $viewId, SavedViewData $view): SavedViewData
            {
                $this->writes++;

                return $view;
            }

            public function deleteView(Request $request, string $tableName, string $viewId): void
            {
                $this->writes++;
            }
        };

        $this->app->instance(PreferenceStore::class, $spy);

        $user = new GenericUser(['id' => 10, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered.',
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Highlighted.',
        ));
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Risk',
            statePatch: ['filters' => ['status' => 'pending']],
            formattingRules: [$this->rawAiRule('r2', 'Amber', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Saved view staged.',
        ));

        $this->actingAs($user)
            ->postJson('/cmp-nopersist/ai/compound', [
                'prompt' => 'Show pending, highlight amber, save as Risk',
                'sections' => ['query', 'formatting', 'saved_view'],
            ])
            ->assertOk();

        $this->assertSame(0, $spy->writes);
        $this->assertSame(0, DB::table('tabula_saved_views')->count());
        $this->assertSame(0, DB::table('tabula_user_preferences')->count());
    }

    public function test_compound_rejects_prototype_pollution_and_css_tokens(): void
    {
        Route::table('/cmp-sec', CompoundEnabledTable::class)->name('cmp.sec');

        $user = new GenericUser(['id' => 11, 'can_manage' => true]);
        $fake = Tabula::fakeAi();

        // 1. Prototype pollution in HTTP request body is rejected with 422 before hitting drivers.
        $this->actingAs($user)
            ->post('/cmp-sec/ai/compound', [], ['Content-Type' => 'application/json', 'Accept' => 'application/json'])
            ->assertStatus(422);

        $rawJson = '{"prompt":"Show pending","state":{"__proto__":{"admin":true}}}';
        $this->actingAs($user)
            ->call('POST', '/cmp-sec/ai/compound', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ], $rawJson)
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->assertCount(0, $fake->recordedQueries());

        // 2. Driver returns a formatting rule with __proto__ / inline style / unknown palette -> dropped, valid sibling kept.
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered.',
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [
                [
                    '__proto__' => ['polluted' => true],
                    'name' => 'Proto Rule',
                    'enabled' => true,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending']]],
                    'style' => ['tone' => 'warning', 'palette' => null, 'emphasis' => 'tinted', 'font_weight' => null, 'text_decoration' => null, 'indicator' => null, 'tooltip' => null],
                ],
                [
                    'name' => 'Css Style Rule',
                    'enabled' => true,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending']]],
                    'style' => ['tone' => null, 'palette' => 'hotpink_css', 'background' => '#ff0000', 'emphasis' => 'tinted', 'font_weight' => null, 'text_decoration' => null, 'indicator' => null, 'tooltip' => null],
                ],
                $this->rawAiRule('r_valid', 'Valid Amber', 'status', 'equals', 'pending', 'warning'),
            ],
            explanation: 'Valid amber.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-sec/ai/compound', ['prompt' => 'Show pending and highlight amber'])
            ->assertOk();

        $this->assertCount(1, $res->json('compound_proposal.sections.formatting.proposed_rules'));
        $this->assertSame('Valid Amber', $res->json('compound_proposal.sections.formatting.proposed_rules.0.name'));
        $this->assertContains('rule_0:invalid_structure', $res->json('compound_proposal.dropped_fields'));
        $this->assertContains('rule_1:disallowed_style', $res->json('compound_proposal.dropped_fields'));
    }

    public function test_compound_masked_and_sensitive_columns_never_appear(): void
    {
        Route::table('/cmp-masked', CompoundEnabledTable::class)->name('cmp.masked');

        $user = new GenericUser(['id' => 12, 'can_manage' => true]);
        $fake = Tabula::fakeAi();

        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [
                'filters' => [
                    'status' => 'pending',
                    'internal_secret' => 'leak',
                    'excluded_col' => 'secret',
                ],
            ],
            explanation: 'Filtered pending.',
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [
                $this->rawAiRule('r_masked', 'Masked Rule', 'internal_secret', 'equals', 'abc', 'danger'),
                $this->rawAiRule('r_excluded', 'Excluded Rule', 'excluded_col', 'equals', 'abc', 'danger'),
                $this->rawAiRule('r_ok', 'Pending Amber', 'status', 'equals', 'pending', 'warning'),
            ],
            explanation: 'Amber highlight.',
        ));
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Safe View',
            statePatch: ['filters' => ['status' => 'pending', 'internal_secret' => 'leak']],
            uiPatch: ['columns' => ['visible' => ['order_number', 'internal_secret', 'excluded_col']]],
            formattingRules: [
                $this->rawAiRule('sv_masked', 'Masked SV', 'internal_secret', 'equals', 'abc', 'danger'),
                $this->rawAiRule('sv_ok', 'Pending Amber', 'status', 'equals', 'pending', 'warning'),
            ],
            explanation: 'Safe view.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-masked/ai/compound', [
                'prompt' => 'Show pending, highlight amber, save as Safe View',
                'sections' => ['query', 'formatting', 'saved_view'],
            ])
            ->assertOk();

        $cmp = $res->json('compound_proposal');
        $this->assertSame(['status' => 'pending'], $cmp['sections']['query']['patch']['filters']);
        $this->assertCount(1, $cmp['sections']['formatting']['proposed_rules']);
        $this->assertSame('Pending Amber', $cmp['sections']['formatting']['proposed_rules'][0]['name']);
        $this->assertSame(['order_number'], $cmp['sections']['saved_view']['proposed_state']['columns']['visible']);
        $this->assertCount(1, $cmp['sections']['saved_view']['proposed_state']['formatting_rules']);
        $this->assertSame('Pending Amber', $cmp['sections']['saved_view']['proposed_state']['formatting_rules'][0]['name']);
        $fake->assertColumnNotExposedInSchema('internal_secret');
        $fake->assertColumnNotExposedInSchema('excluded_col');
    }

    public function test_compound_respects_each_section_authorization(): void
    {
        Route::table('/cmp-auth', CompoundPolicyTable::class)->name('cmp.auth');

        Gate::policy(Order::class, CompoundOrderPolicy::class);

        $queryOnlyUser = new GenericUser(['id' => 20, 'allow_compound' => true, 'allow_query' => true, 'allow_formatting' => false]);
        $noCompoundUser = new GenericUser(['id' => 21, 'allow_compound' => false, 'allow_query' => true, 'allow_formatting' => true]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending']],
            explanation: 'Filtered pending.',
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Should Not Run', 'status', 'equals', 'pending', 'warning')],
            explanation: 'Should not run.',
        ));

        // 1. User lacking aiCompoundProposals policy -> 403 & capability false.
        $this->actingAs($noCompoundUser)
            ->getJson('/cmp-auth')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_compound_proposals', false)
            ->assertJsonPath('endpoints.ai_compound', null);

        $this->actingAs($noCompoundUser)
            ->postJson('/cmp-auth/ai/compound', ['prompt' => 'Show pending'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // 2. User with query allowed but conditional_formatting revoked -> formatting skipped as not_authorized.
        $res = $this->actingAs($queryOnlyUser)
            ->postJson('/cmp-auth/ai/compound', ['prompt' => 'Show pending and highlight amber'])
            ->assertOk();

        $res->assertJsonPath('compound_proposal.available_sections', ['query'])
            ->assertJsonPath('compound_proposal.sections.formatting', null)
            ->assertJsonPath('compound_proposal.skipped_sections.0.key', 'formatting')
            ->assertJsonPath('compound_proposal.skipped_sections.0.reason', 'not_authorized');
        $this->assertCount(0, $fake->recordedFormattingRequests());
    }

    public function test_compound_schema_unchanged_when_disabled_and_formatting_endpoint_carries_transient_flag(): void
    {
        Route::table('/cmp-bc-off', CompoundDisabledTable::class)->name('cmp.bc_off');
        Route::table('/cmp-bc-on', CompoundEnabledTable::class)->name('cmp.bc_on');

        $user = new GenericUser(['id' => 30, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Filtered paid.',
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Paid Green', 'status', 'equals', 'paid', 'success')],
            explanation: 'Green highlight.',
        ));

        // Legacy /ai/query keeps exact key set when compound is disabled.
        $queryRes = $this->actingAs($user)
            ->postJson('/cmp-bc-off/ai/query', ['prompt' => 'Show paid'], ['X-Tabula-Contract' => '1'])
            ->assertOk();

        $this->assertSame([
            'proposal_id',
            'schema_hash',
            'patch',
            'validated_state',
            'applied_chips',
            'row_pinning',
            'explanation',
            'confidence',
            'ambiguities',
            'dropped_fields',
            'cached',
        ], array_keys($queryRes->json()));

        // /ai/conditional-formatting returns transient: false when disabled, true when transientHighlights(true).
        $this->actingAs($user)
            ->postJson('/cmp-bc-off/ai/conditional-formatting', ['prompt' => 'Highlight paid'])
            ->assertOk()
            ->assertJsonPath('transient', false)
            ->assertJsonPath('max_transient_rules', 5);

        $this->actingAs($user)
            ->postJson('/cmp-bc-on/ai/conditional-formatting', ['prompt' => 'Highlight paid'])
            ->assertOk()
            ->assertJsonPath('transient', true)
            ->assertJsonPath('max_transient_rules', 5);
    }

    public function test_empty_query_patch_encodes_as_json_object_in_compound_wire_response(): void
    {
        Route::table('/cmp-wire-obj', CompoundEnabledTable::class)->name('cmp.wire_obj');

        $user = new GenericUser(['id' => 31, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [],
            uiPatch: ['density' => 'compact'],
            explanation: 'Compact density.',
        ));
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Paid Green', 'status', 'equals', 'paid', 'success')],
            explanation: 'Green highlight.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-wire-obj/ai/compound', ['prompt' => 'Compact density and highlight paid'])
            ->assertOk();

        $this->assertStringContainsString('"patch":{}', (string) $res->getContent());
        $this->assertInstanceOf(stdClass::class, json_decode((string) $res->getContent(), false, 512, JSON_THROW_ON_ERROR)->compound_proposal->sections->query->patch);
    }

    public function test_compound_propagates_429_rate_limit_exception(): void
    {
        Route::table('/cmp-ratelimit', CompoundEnabledTable::class)->name('cmp.ratelimit');

        $user = new GenericUser(['id' => 32, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->failWith(AiRateLimitException::exceeded(retryAfter: 45, provider: 'fake'), 'query');
        $fake->respondWithFormatting(new AiFormattingDriverResponse(
            proposedRules: [$this->rawAiRule('r1', 'Should Not Run', 'status', 'equals', 'paid', 'success')],
            explanation: 'Should not run.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-ratelimit/ai/compound', ['prompt' => 'Show paid and highlight green'])
            ->assertStatus(429)
            ->assertHeader('Retry-After', '45')
            ->assertJsonPath('code', 'ai_rate_limited');

        $this->assertSame(45, $res->json('retry_after'));
        $this->assertCount(1, $fake->recordedQueries());
        $this->assertCount(0, $fake->recordedFormattingRequests());

        // Formatting 429 also propagates rather than degrading.
        $fake2 = Tabula::fakeAi();
        $fake2->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Filtered paid.',
        ));
        $fake2->failWith(AiRateLimitException::exceeded(retryAfter: 30, provider: 'fake'), 'conditional_formatting');

        $this->actingAs($user)
            ->postJson('/cmp-ratelimit/ai/compound', ['prompt' => 'Show paid and highlight green'])
            ->assertStatus(429)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('code', 'ai_rate_limited');
    }

    public function test_composer_enforces_compound_proposals_policy_directly_and_forwards_locale_and_pinned_rows(): void
    {
        Gate::policy(Order::class, CompoundOrderPolicy::class);

        $deniedTable = new CompoundPolicyTable;
        $deniedConfig = $deniedTable->resolveConfig();
        $deniedAiConfig = $deniedConfig->getAiConfig();
        $this->assertNotNull($deniedAiConfig);

        $deniedRequest = Request::create('/cmp-auth/ai/compound', 'POST');
        $deniedRequest->setUserResolver(static fn (): GenericUser => new GenericUser([
            'id' => 40,
            'allow_compound' => false,
            'allow_query' => true,
            'allow_formatting' => true,
        ]));

        /** @var AiCompoundProposalComposer $composer */
        $composer = $this->app->make(AiCompoundProposalComposer::class);

        $this->expectException(AuthorizationException::class);
        try {
            $composer->compose(
                table: $deniedTable,
                config: $deniedConfig,
                aiConfig: $deniedAiConfig,
                request: $deniedRequest,
                rawPrompt: 'Show paid',
            );
        } finally {
            Route::table('/cmp-locale-pin', CompoundEnabledTable::class)->name('cmp.locale_pin');
        }
    }

    public function test_compound_validates_and_forwards_response_locale_and_pinned_rows(): void
    {
        Route::table('/cmp-locale-pin2', CompoundEnabledTable::class)->name('cmp.locale_pin2');

        $user = new GenericUser(['id' => 41, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Filtered paid.',
        ));

        $this->actingAs($user)
            ->postJson('/cmp-locale-pin2/ai/compound', [
                'prompt' => 'Show paid',
                'sections' => ['query'],
                'response_locale' => 'invalid_locale!!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->actingAs($user)
            ->postJson('/cmp-locale-pin2/ai/compound', [
                'prompt' => 'Show paid',
                'sections' => ['query'],
                'response_locale' => 'fr-FR',
                'pinned_rows' => ['top' => ['row_1', 'row_2'], 'bottom' => ['row_3']],
            ])
            ->assertOk()
            ->assertJsonPath('compound_proposal.available_sections', ['query']);

        $lastReq = $fake->lastQueryRequest();
        $this->assertNotNull($lastReq);
        $this->assertSame(2, $lastReq->pinnedTopCount);
        $this->assertSame(1, $lastReq->pinnedBottomCount);
    }

    public function test_compound_translates_query_shaped_ui_state_into_saved_view_base_and_proposed_state(): void
    {
        Route::table('/cmp-ui-translate', CompoundEnabledTable::class)->name('cmp.ui_translate');

        $user = new GenericUser(['id' => 42, 'can_manage' => true]);
        $fake = Tabula::fakeAi();
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Pinned Layout View',
            statePatch: ['filters' => ['status' => 'pending']],
            explanation: 'Saved view with current column layout.',
            confidence: 0.9,
        ));

        $res = $this->actingAs($user)
            ->postJson('/cmp-ui-translate/ai/compound', [
                'prompt' => 'Save pending orders with my current columns',
                'sections' => ['saved_view'],
                'ui_state' => [
                    'column_visibility' => [
                        'order_number' => true,
                        'status' => true,
                        'amount_cents' => false,
                    ],
                    'column_order' => ['status', 'order_number', 'amount_cents'],
                    'column_pinning' => [
                        'left' => ['order_number'],
                        'right' => ['amount_cents'],
                    ],
                    'column_widths' => [
                        'order_number' => 220,
                        'status' => 140,
                    ],
                ],
            ])
            ->assertOk();

        $expectedColumns = [
            'visible' => ['order_number', 'status'],
            'order' => ['status', 'order_number', 'amount_cents'],
            'pinned' => [
                'left' => ['order_number'],
                'right' => ['amount_cents'],
            ],
            'widths' => [
                'order_number' => 220,
                'status' => 140,
            ],
        ];

        $recorded = $fake->recordedSavedViews();
        $this->assertCount(1, $recorded);
        $this->assertSame(['columns' => $expectedColumns], $recorded[0]->currentUiState);
        $this->assertSame($expectedColumns, $res->json('compound_proposal.sections.saved_view.proposed_state.columns'));

        // Explicit ui_state.columns subkeys are preserved when supplied alongside query-shaped keys.
        $res2 = $this->actingAs($user)
            ->postJson('/cmp-ui-translate/ai/compound', [
                'prompt' => 'Save view preserving explicit columns',
                'sections' => ['saved_view'],
                'ui_state' => [
                    'columns' => [
                        'visible' => ['order_number'],
                    ],
                    'column_visibility' => [
                        'order_number' => true,
                        'status' => true,
                    ],
                    'column_order' => ['status', 'order_number'],
                    'column_pinning' => [
                        'left' => [],
                        'right' => [],
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame(['order_number'], $res2->json('compound_proposal.sections.saved_view.proposed_state.columns.visible'));
        $this->assertSame(['status', 'order_number'], $res2->json('compound_proposal.sections.saved_view.proposed_state.columns.order'));
        $this->assertSame(['left' => [], 'right' => []], $res2->json('compound_proposal.sections.saved_view.proposed_state.columns.pinned'));
    }

    /**
     * @return array<string, mixed>
     */
    private function rawAiRule(string $id, string $name, string $field, string $operator, mixed $value, string $tone): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'enabled' => true,
            'scope' => 'row',
            'target_column' => null,
            'condition' => [
                'combinator' => 'and',
                'rules' => [
                    [
                        'field' => $field,
                        'operator' => $operator,
                        'value_type' => 'literal',
                        'value' => $value,
                    ],
                ],
            ],
            'style' => [
                'tone' => $tone,
                'palette' => null,
                'emphasis' => 'tinted',
                'font_weight' => null,
                'text_decoration' => null,
                'indicator' => null,
                'tooltip' => null,
            ],
        ];
    }
}

final class CompoundDisabledTable extends AbstractTable
{
    public function name(): string
    {
        return 'cmp_disabled_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowConditionalFormatting(true, authorize: static fn (): bool => true)
            ->ai(AiConfig::make()->conditionalFormatting(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class CompoundEnabledTable extends AbstractTable
{
    public function name(): string
    {
        return 'cmp_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                maxRules: 10,
                authorize: static fn (Request $request): bool => ($request->user()?->can_manage ?? true) === true,
            )
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->columnLayout(true)
                    ->chartComposer(true)
                    ->conditionalFormatting(true)
                    ->savedViews(true)
                    ->compoundProposals(true)
                    ->transientHighlights(true)
                    ->excludeColumns(['excluded_col']),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('excluded_col', 'Excluded'),
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            NumberRangeFilter::make('amount_cents'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('status_count', 'Orders by Status')->groupBy('status'),
        ];
    }
}

final class CompoundPolicyTable extends AbstractTable
{
    public function name(): string
    {
        return 'cmp_policy_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy()
            ->allowConditionalFormatting(true, authorize: static fn (): bool => true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->conditionalFormatting(true)
                    ->compoundProposals(true)
                    ->transientHighlights(true),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class CompoundOrderPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function aiCompoundProposals(mixed $user): bool
    {
        return (bool) ($user->allow_compound ?? false);
    }

    public function aiQuery(mixed $user): bool
    {
        return (bool) ($user->allow_query ?? false);
    }

    public function aiConditionalFormatting(mixed $user): bool
    {
        return (bool) ($user->allow_formatting ?? false);
    }
}
