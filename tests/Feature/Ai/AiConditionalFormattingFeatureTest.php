<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\AiFormattingFieldResolver;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\Contracts\TableAiDriver;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiConditionalFormattingFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        ConditionalFormattingBridge::resetForTesting();
        AiFormattingSchemaBuilder::flushRequestCache();
        AiSchemaSanitizer::flushRequestCache();
        TableConfig::flushMacros();
    }

    protected function tearDown(): void
    {
        TableConfig::flushMacros();
        ConditionalFormattingBridge::resetForTesting();
        AiFormattingSchemaBuilder::flushRequestCache();
        AiSchemaSanitizer::flushRequestCache();

        parent::tearDown();
    }

    public function test_dual_gating_defaults_zero_sql_overhead_and_route_exclusions(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 2500]);

        Route::table('/fmt-disabled-ai', FmtDisabledAiOrdersTable::class)->name('fmt.disabled_ai');
        Route::table('/fmt-enabled-ai', FmtEnabledOrdersTable::class)->name('fmt.enabled_ai');
        Route::table('/fmt-without-ai', FmtEnabledOrdersTable::class)->name('fmt.without_ai')->withoutAi();
        Route::table('/fmt-only', FmtEnabledOrdersTable::class)->name('fmt.only')->only(['get', 'ai.conditional_formatting']);

        $this->assertFalse(Route::has('fmt.without_ai.ai.conditional_formatting'));
        $this->assertFalse(Route::has('fmt.without_ai.scoped.ai.conditional_formatting'));
        $this->assertTrue(Route::has('fmt.only.ai.conditional_formatting'));
        $this->assertFalse(Route::has('fmt.only.ai.query'));

        // Case 1: FEAT-06 bridge absent -> disabled everywhere & 404.
        ConditionalFormattingBridge::fakeUnavailable(true);
        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => true);
        TableConfig::macro('canManageConditionalFormatting', static fn (Request $req): bool => true);

        $this->getJson('/fmt-enabled-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);

        $this->postJson('/fmt-enabled-ai/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // Case 2: Bind FEAT-06 bridge, but AiConfig::conditionalFormatting is false (default) -> 404 & 0 extra SQL queries.
        ConditionalFormattingBridge::fakeUnavailable(false);
        $this->bindStrictFormattingBridge();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $disabledList = $this->getJson('/fmt-disabled-ai')->assertOk();
        $disabledQueryCount = count(DB::getQueryLog());
        DB::flushQueryLog();
        $enabledList = $this->getJson('/fmt-enabled-ai')->assertOk();
        $enabledQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($disabledQueryCount, $enabledQueryCount);

        $disabledList->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);

        $this->postJson('/fmt-disabled-ai/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $enabledList->assertJsonPath('schema.capabilities.ai_conditional_formatting', true)
            ->assertJsonPath('schema.ai.conditional_formatting', true)
            ->assertJsonPath('schema.ai.formatting_merge_mode', 'merge')
            ->assertJsonPath('schema.ai.formatting_example_prompts.0', 'Highlight pending orders')
            ->assertJsonPath('endpoints.ai_conditional_formatting', '/fmt-enabled-ai/ai/conditional-formatting');

        // Case 3: Bridge present & AiConfig enabled, but TableConfig::allowsConditionalFormatting() is false -> 404.
        TableConfig::flushMacros();
        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => false);
        TableConfig::macro('canManageConditionalFormatting', static fn (Request $req): bool => true);

        $this->getJson('/fmt-enabled-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);

        $this->postJson('/fmt-enabled-ai/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_authorization_gates_and_policy_checks_fail_closed_with_403(): void
    {
        $this->bindStrictFormattingBridge();
        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => true);
        TableConfig::macro('canManageConditionalFormatting', static fn (Request $req): bool => ($req->user()?->can_manage ?? true) === true);

        Route::table('/fmt-policy-ai', FmtPolicyOrdersTable::class)->name('fmt.policy_ai');
        Route::table('/fmt-callback-denied', FmtCallbackDeniedOrdersTable::class)->name('fmt.callback_denied');

        Tabula::fakeAi();

        $noManageUser = new GenericUser(['id' => 1, 'role' => 'admin', 'can_manage' => false]);
        $viewerUser = new GenericUser(['id' => 2, 'role' => 'viewer', 'can_manage' => true]);
        $formatterUser = new GenericUser(['id' => 3, 'role' => 'formatter', 'can_manage' => true]);

        // Fails canManageConditionalFormatting -> 403 & capability false.
        $this->actingAs($noManageUser)->getJson('/fmt-policy-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);
        $this->actingAs($noManageUser)->postJson('/fmt-policy-ai/ai/conditional-formatting', ['prompt' => 'Highlight'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Fails Policy::aiConditionalFormatting -> 403 & capability false.
        $this->actingAs($viewerUser)->getJson('/fmt-policy-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);
        $this->actingAs($viewerUser)->postJson('/fmt-policy-ai/ai/conditional-formatting', ['prompt' => 'Highlight'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Fails AiConfig::authorizeConditionalFormatting(false) -> 403 & capability false.
        $this->actingAs($formatterUser)->getJson('/fmt-callback-denied')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);
        $this->actingAs($formatterUser)->postJson('/fmt-callback-denied/ai/conditional-formatting', ['prompt' => 'Highlight'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Authorized formatter passes.
        $this->actingAs($formatterUser)->getJson('/fmt-policy-ai')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', true)
            ->assertJsonPath('endpoints.ai_conditional_formatting', '/fmt-policy-ai/ai/conditional-formatting');

        Tabula::fakeAi()->respondWithFormatting([
            'proposed_rules' => [$this->validCellRule('Pending', 'status', 'pending')],
            'explanation' => 'Authorized rule.',
        ]);

        $this->actingAs($formatterUser)->postJson('/fmt-policy-ai/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertOk()
            ->assertJsonPath('proposed_rules.0.name', 'Pending');
    }

    public function test_custom_base_driver_bc_and_null_driver_return_503(): void
    {
        $this->bindStrictFormattingBridge();
        $this->enableDefaultFormattingMacros();

        Route::table('/fmt-driver-check', FmtEnabledOrdersTable::class)->name('fmt.driver_check');
        Route::table('/fmt-custom-bc', FmtCustomBcOrdersTable::class)->name('fmt.custom_bc');

        // 1. Default NullAiDriver -> 503 unconfigured_driver.
        $this->postJson('/fmt-driver-check/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unconfigured_driver');

        // 2. Custom driver implementing ONLY TableAiDriver works for query, returns 503 unsupported_capability for formatting.
        Tabula::extendAiDriver('legacy-only', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(['search' => 'ORD-1'], 'Search ORD-1');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('Summary', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });

        $this->postJson('/fmt-custom-bc/ai/query', ['prompt' => 'ORD-1'])
            ->assertOk()
            ->assertJsonPath('validated_state.search', 'ORD-1');

        $this->postJson('/fmt-custom-bc/ai/conditional-formatting', ['prompt' => 'Highlight pending'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'legacy-only')
            ->assertJsonPath('reason', 'unsupported_capability');
    }

    public function test_oracle_prevention_validation_capacity_caching_tenancy_quotas_embeds_and_scoped_routes(): void
    {
        $this->bindStrictFormattingBridge();
        $this->enableDefaultFormattingMacros(maxRules: 20);

        $order = Order::create([
            'order_number' => 'ORD-SEC-1',
            'status' => 'pending',
            'amount_cents' => 8500,
            'internal_secret' => 'SSN-4111-SECRET',
            'notes' => 'Confidential note',
        ]);
        $order->items()->create(['sku' => 'SKU-99', 'qty' => 5]);

        Route::table('/fmt-secure', FmtEnabledOrdersTable::class)->name('fmt.secure');
        Route::table('/fmt-empty-fields', FmtNoFormattableFieldsTable::class)->name('fmt.empty_fields');
        Route::table('/fmt-parent', FmtParentOrdersTable::class)->name('fmt.parent');

        // Contract mismatch -> 409.
        $this->postJson('/fmt-secure/ai/conditional-formatting', ['prompt' => 'Highlight'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        $fake = Tabula::fakeAi();

        // Validation checks: blank prompt, oversized prompt, invalid merge_mode, prototype-polluted existing_rules, >50 existing_rules, full capacity in merge mode.
        $this->postJson('/fmt-secure/ai/conditional-formatting', ['prompt' => " \x00 "])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->postJson('/fmt-secure/ai/conditional-formatting', ['prompt' => str_repeat('x', 501)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->postJson('/fmt-secure/ai/conditional-formatting', ['prompt' => 'Valid', 'merge_mode' => 'append'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Valid',
            'existing_rules' => [['__proto__' => ['polluted' => true]]],
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $tooMany = array_fill(0, 51, $this->validCellRule('R', 'status', 'pending'));
        $this->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Valid',
            'existing_rules' => $tooMany,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $existing20 = [];
        for ($i = 0; $i < 20; $i++) {
            $existing20[] = $this->validCellRule("Rule {$i}", 'status', 'pending', $i, "r_{$i}");
        }

        // Full capacity in merge mode fails fast BEFORE calling driver!
        $this->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Add one more',
            'merge_mode' => 'merge',
            'existing_rules' => $existing20,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');
        $this->assertCount(0, $fake->recordedFormattingRequests());

        // Zero eligible formattable fields -> 422 ai_proposal_empty without calling driver.
        $this->postJson('/fmt-empty-fields/ai/conditional-formatting', ['prompt' => 'Highlight'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty');
        $this->assertCount(0, $fake->recordedFormattingRequests());

        // Mixed valid + MaskedTextCell + CSS injection + sensitive alias -> drops unsafe rules, keeps valid rule, zero row data sent.
        Event::fake([TableAiQueryExecuted::class]);

        $fake->respondWithFormatting([
            'proposed_rules' => [
                $this->validCellRule('Probe SSN', 'internal_secret', '4111'),
                [
                    'name' => 'CSS Attempt',
                    'enabled' => true,
                    'scope' => 'cell',
                    'target_column' => 'status',
                    'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending']]],
                    'style' => ['tone' => 'danger; color:red', 'emphasis' => 'tinted', 'css' => 'background:red'],
                ],
                $this->validCellRule('Highlight pending', 'status', 'pending'),
            ],
            'explanation' => 'Highlighted pending orders.',
            'confidence' => 0.91,
            'usage' => new AiTokenUsage(100, 50, 150),
        ]);

        $admin = new GenericUser(['id' => 101, 'role' => 'admin']);
        $res = $this->actingAs($admin)->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Highlight pending orders',
            'merge_mode' => 'merge',
            'existing_rules' => [$this->validCellRule('Existing', 'status', 'paid', 0, 'existing_0')],
        ])->assertOk();

        $res->assertJsonCount(1, 'proposed_rules')
            ->assertJsonPath('proposed_rules.0.name', 'Highlight pending')
            ->assertJsonPath('proposed_rules.0.priority', 1)
            ->assertJsonPath('cached', false)
            ->assertJsonCount(2, 'dropped_rules')
            ->assertJsonPath('dropped_rules.0.reason', 'disallowed_field')
            ->assertJsonPath('dropped_rules.1.reason', 'disallowed_style');

        $fake->assertFormattingColumnExcluded('internal_secret');
        $fake->assertFormattingColumnExcluded('secret_alias');
        $fake->assertFormattingColumnExcluded('notes');

        $lastReq = $fake->lastFormattingRequest();
        $this->assertNotNull($lastReq);
        $serializedReq = json_encode($lastReq->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SSN-4111-SECRET', $serializedReq);
        $this->assertStringNotContainsString('ORD-SEC-1', $serializedReq);
        $this->assertStringNotContainsString('Confidential note', $serializedReq);

        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'conditional_formatting'
                && $event->cacheHit === false
                && $event->status === 'ok'
                && $event->promptHash === hash('sha256', 'Highlight pending orders')
                && $event->usage?->totalTokens === 150
                && count($event->droppedFields) === 2;
        });

        // Cache hit for same actor/prompt/schema returns cached: true with fresh ULID proposal_id and skips driver.
        $resCached = $this->actingAs($admin)->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Highlight pending orders',
            'merge_mode' => 'merge',
            'existing_rules' => [$this->validCellRule('Existing', 'status', 'paid', 0, 'existing_0')],
        ])->assertOk();

        $resCached->assertJsonPath('cached', true);
        $this->assertNotSame($res->json('proposal_id'), $resCached->json('proposal_id'));
        $this->assertCount(1, $fake->recordedFormattingRequests());

        // Viewer with different visible columns gets distinct schema_hash & cache miss (not leaking admin's schema/cache).
        $viewer = new GenericUser(['id' => 102, 'role' => 'viewer']);
        $viewerRes = $this->actingAs($viewer)->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Highlight pending orders',
            'merge_mode' => 'merge',
            'existing_rules' => [$this->validCellRule('Existing', 'status', 'paid', 0, 'existing_0')],
        ])->assertOk();

        $viewerRes->assertJsonPath('cached', false);
        $this->assertNotSame($res->json('schema_hash'), $viewerRes->json('schema_hash'));
        $this->assertCount(2, $fake->recordedFormattingRequests());

        // Cross-tenant isolation: Tenant A vs Tenant B sending identical prompt never share cached proposals.
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $req): ?string => $req->header('X-Tenant') ?: null);

        $tenantARes = $this->actingAs($admin)
            ->withHeaders(['X-Tenant' => 'tenant-a'])
            ->postJson('/fmt-secure/ai/conditional-formatting', [
                'prompt' => 'Highlight pending orders',
                'merge_mode' => 'merge',
                'existing_rules' => [$this->validCellRule('Existing', 'status', 'paid', 0, 'existing_0')],
            ])
            ->assertOk();
        $tenantARes->assertJsonPath('cached', false);

        $tenantBRes = $this->actingAs($admin)
            ->withHeaders(['X-Tenant' => 'tenant-b'])
            ->postJson('/fmt-secure/ai/conditional-formatting', [
                'prompt' => 'Highlight pending orders',
                'merge_mode' => 'merge',
                'existing_rules' => [$this->validCellRule('Existing', 'status', 'paid', 0, 'existing_0')],
            ])
            ->assertOk();
        $tenantBRes->assertJsonPath('cached', false);
        $this->assertCount(4, $fake->recordedFormattingRequests());

        $tenantACached = $this->actingAs($admin)
            ->withHeaders(['X-Tenant' => 'tenant-a'])
            ->postJson('/fmt-secure/ai/conditional-formatting', [
                'prompt' => 'Highlight pending orders',
                'merge_mode' => 'merge',
                'existing_rules' => [$this->validCellRule('Existing', 'status', 'paid', 0, 'existing_0')],
            ])
            ->assertOk();
        $tenantACached->assertJsonPath('cached', true);
        $this->assertCount(4, $fake->recordedFormattingRequests());

        config()->set('tabula.preferences.drivers.database.scope_resolver', null);

        // Daily quota (limit=3 on FmtEnabledOrdersTable): viewer hit 1 (viewerRes), hit 2, hit 3 succeed; 4th returns 429.
        $this->actingAs($viewer)->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Second unique prompt',
        ])->assertOk();

        $this->actingAs($viewer)->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Third unique prompt',
        ])->assertOk();

        $quotaRes = $this->actingAs($viewer)->postJson('/fmt-secure/ai/conditional-formatting', [
            'prompt' => 'Fourth unique prompt triggers daily quota',
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited');
        $this->assertNotNull($quotaRes->headers->get('Retry-After'));

        // Public embed strips ai_conditional_formatting capability, endpoint, and schema.ai.
        $embedUrl = FmtEnabledOrdersTable::signedEmbedUrl();
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_conditional_formatting', false)
            ->assertJsonPath('endpoints.ai_conditional_formatting', null);

        // Scoped sub-table endpoint works end-to-end.
        $parentList = $this->getJson('/fmt-parent')->assertOk();
        $rowKey = (string) $parentList->json('data.0._key');
        $detail = $this->getJson("/fmt-parent/row/{$rowKey}/details")->assertOk();
        $subEndpoint = (string) $detail->json('sub_tables.items.endpoints.ai_conditional_formatting');
        $this->assertStringContainsString('/scoped/', $subEndpoint);
        $this->assertStringContainsString('/ai/conditional-formatting', $subEndpoint);

        $fake->respondWithFormatting([
            'proposed_rules' => [$this->validCellRule('High qty', 'sku', 'SKU-99')],
            'explanation' => 'Sub-table formatting rule.',
        ]);

        $this->postJson($subEndpoint, ['prompt' => 'Highlight SKU-99'])
            ->assertOk()
            ->assertJsonPath('proposed_rules.0.name', 'High qty');
    }

    public function test_gemini_end_to_end_http_fake_and_ai_config_fluent_validation(): void
    {
        $this->bindStrictFormattingBridge();
        $this->enableDefaultFormattingMacros();

        Route::table('/fmt-gemini', FmtEnabledOrdersTable::class)->name('fmt.gemini');

        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'secret-e2e-formatting-key');
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Marked high value pending orders in danger red.',
                            'proposed_rules' => [[
                                'name' => 'Pending > $50',
                                'enabled' => true,
                                'scope' => 'row',
                                'target_column' => null,
                                'condition' => [
                                    'combinator' => 'and',
                                    'rules' => [
                                        ['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending'],
                                        ['field' => 'amount_cents', 'operator' => 'gt', 'value_type' => 'literal', 'value' => 5000],
                                    ],
                                ],
                                'style' => [
                                    'tone' => 'danger',
                                    'palette' => null,
                                    'emphasis' => 'tinted',
                                    'font_weight' => 'bold',
                                    'text_decoration' => null,
                                    'indicator' => ['type' => 'icon', 'icon' => 'alertCircle', 'label' => null],
                                    'tooltip' => 'High pending order',
                                ],
                            ]],
                            'confidence' => 0.96,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $this->postJson('/fmt-gemini/ai/conditional-formatting', [
            'prompt' => 'Highlight pending orders over $50 in red',
        ])
            ->assertOk()
            ->assertJsonPath('proposed_rules.0.scope', 'row')
            ->assertJsonPath('proposed_rules.0.style.tone', 'danger')
            ->assertJsonPath('confidence', 0.96);

        // AiConfig sanitization and validation.
        $ai = AiConfig::make()->formattingExamplePrompts([
            "  First\x00prompt  ",
            '',
            str_repeat('a', 140),
            '3',
            '4',
            '5',
            '6',
            '7_dropped',
        ]);
        $prompts = $ai->getFormattingExamplePrompts();
        $this->assertCount(6, $prompts);
        $this->assertSame('First prompt', $prompts[0]);
        $this->assertSame(120, mb_strlen($prompts[1]));

        $this->expectException(InvalidArgumentException::class);
        AiConfig::make()->formattingMergeMode('overwrite');
    }

    private function enableDefaultFormattingMacros(int $maxRules = 20): void
    {
        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => true);
        TableConfig::macro('canManageConditionalFormatting', static fn (Request $req): bool => true);
        TableConfig::macro('getFormattingMaxRules', static fn (): int => $maxRules);
    }

    private function bindStrictFormattingBridge(): void
    {
        $this->app->instance(AiFormattingFieldResolver::class, new class implements AiFormattingFieldResolver
        {
            public function resolve(array $visibleColumns, TableBuilder $builder, Request $request): array
            {
                $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
                $fields = [];

                foreach ($visibleColumns as $col) {
                    if ($col->getComponent() instanceof MaskedTextCell) {
                        continue;
                    }
                    if (TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $targets['attributes'])) {
                        continue;
                    }
                    $fields[] = [
                        'key' => $col->getKey(),
                        'label' => $col->getLabel(),
                        'type' => $col->getKey() === 'amount_cents' ? 'number' : 'text',
                        'operators' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'contains'],
                        'column_compare_operators' => ['equals', 'gt', 'lt'],
                    ];
                }

                return $fields;
            }
        });

        $this->app->instance(AiFormattingRuleSanitizer::class, new class implements AiFormattingRuleSanitizer
        {
            public function validateOrFail(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                $bridge = new ConditionalFormattingBridge;
                $maxRules = $bridge->getFormattingMaxRules($config);
                if (count($rawRules) > $maxRules) {
                    throw ValidationException::withMessages(['formatting_rules' => ['Too many rules.']]);
                }

                $allowedCols = [];
                $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
                foreach ($visibleColumns as $col) {
                    if ($col->getComponent() instanceof MaskedTextCell) {
                        continue;
                    }
                    if (! TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $targets['attributes'])) {
                        $allowedCols[$col->getKey()] = true;
                    }
                }

                foreach ($rawRules as $idx => $rule) {
                    if (! is_array($rule)) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}" => ['Invalid rule.']]);
                    }
                    if (($rule['scope'] ?? null) === 'cell' && (! is_string($rule['target_column'] ?? null) || ! isset($allowedCols[$rule['target_column']]))) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.target_column" => ['Disallowed column.']]);
                    }
                    $style = $rule['style'] ?? null;
                    if (! is_array($style) || isset($style['css']) || (($style['tone'] ?? null) !== null && ! in_array($style['tone'], AiFormattingSchema::DEFAULT_TONES, true))) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.style" => ['Disallowed style.']]);
                    }
                    foreach ($rule['condition']['rules'] ?? [] as $leaf) {
                        if (! is_string($leaf['field'] ?? null) || ! isset($allowedCols[$leaf['field']])) {
                            throw ValidationException::withMessages(["formatting_rules.{$idx}.condition.rules.0.field" => ['Disallowed field.']]);
                        }
                    }
                }

                return array_values($rawRules);
            }

            public function sanitizeForRead(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                $valid = [];
                foreach ($rawRules as $rule) {
                    try {
                        $valid[] = $this->validateOrFail([$rule], $config, $visibleColumns, $builder)[0];
                    } catch (ValidationException) {
                    }
                }

                return $valid;
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validCellRule(string $name, string $col, string $val, int $priority = 0, ?string $id = null): array
    {
        $rule = [
            'name' => $name,
            'enabled' => true,
            'priority' => $priority,
            'scope' => 'cell',
            'target_column' => $col,
            'condition' => [
                'combinator' => 'and',
                'rules' => [
                    ['field' => $col, 'operator' => 'equals', 'value_type' => 'literal', 'value' => $val],
                ],
            ],
            'style' => [
                'tone' => 'warning',
                'palette' => null,
                'emphasis' => 'subtle',
                'font_weight' => null,
                'text_decoration' => null,
                'indicator' => null,
                'tooltip' => null,
            ],
        ];

        if ($id !== null) {
            $rule['id'] = $id;
        }

        return $rule;
    }
}

final class FmtDisabledAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->conditionalFormatting(false));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number'), TextColumn::make('status')];
    }
}

final class FmtEnabledOrdersTable extends AbstractTable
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
                    ->conditionalFormatting(true)
                    ->formattingMergeMode('merge')
                    ->formattingExamplePrompts(['Highlight pending orders'])
                    ->excludeColumns(['notes'])
                    ->allowRowSample(true, 5)
                    ->dailyLimit(3)
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('secret_alias')->attribute('internal_secret'),
            TextColumn::make('notes'),
            TextColumn::make('admin_only')->visible(static fn (Request $req): bool => ($req->user()?->role ?? null) === 'admin'),
        ];
    }
}

final class FmtNoFormattableFieldsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->conditionalFormatting(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }
}

final class FmtCustomBcOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('legacy-only')
                ->query(true)
                ->conditionalFormatting(true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number'), TextColumn::make('status')];
    }
}

final class FmtOrdersPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiConditionalFormatting(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'formatter';
    }
}

final class FmtPolicyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(FmtOrdersPolicy::class)
            ->ai(AiConfig::make()->conditionalFormatting(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number'), TextColumn::make('status')];
    }
}

final class FmtCallbackDeniedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->conditionalFormatting(true)
                ->authorizeConditionalFormatting(false),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number'), TextColumn::make('status')];
    }
}

final class FmtSubItemsTable extends AbstractTable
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
        $config->ai(AiConfig::make()->conditionalFormatting(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('sku'), TextColumn::make('qty')];
    }
}

final class FmtParentOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', FmtSubItemsTable::class);
        });
    }
}
