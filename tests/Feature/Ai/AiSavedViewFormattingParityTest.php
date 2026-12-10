<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\DTO\AiSavedViewRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\SavedViewData;

final class AiSavedViewFormattingParityTest extends TestCase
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

    public function test_merge_appends_rules_reindexes_priorities_and_enforces_capacity(): void
    {
        Route::table('/sv-fmt-merge', SavedViewFormattingTable::class)->name('sv.fmt.merge');

        $user = new GenericUser(['id' => 1, 'role' => 'editor', 'can_manage' => true]);
        $store = new DatabasePreferenceStore;
        $req = Request::create('/sv-fmt-merge');
        $req->setUserResolver(static fn (): GenericUser => $user);

        $existingRule1 = $this->validRule('existing_1', 'Existing Pending', 'status', 'equals', 'pending', 'warning', priority: 0);
        $existingRule2 = $this->validRule('existing_2', 'Existing Paid', 'status', 'equals', 'paid', 'success', priority: 1);

        $saved = $store->createView($req, 'sv_fmt_orders', new SavedViewData(
            id: '',
            name: 'Base View',
            state: [
                'filters' => ['status' => 'pending'],
                'formatting_rules' => [$existingRule1, $existingRule2],
            ],
        ));

        $fake = Tabula::fakeAi();
        // Max rules on SavedViewFormattingTable is 3 -> 2 existing + 2 proposed -> 1 accepted, 1 capacity_exceeded!
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $saved->id,
            statePatch: ['filters' => ['status' => 'paid']],
            formattingRules: [
                $this->rawAiRule('ai_fake_id_1', 'High Amount', 'amount_cents', 'gt', 50000, 'danger'),
                $this->rawAiRule('ai_fake_id_2', 'Overflow Rule', 'amount_cents', 'gt', 90000, 'info'),
            ],
            explanation: 'Updated filter and added formatting rule.',
            confidence: 0.94,
        ));

        $res = $this->actingAs($user)
            ->postJson('/sv-fmt-merge/ai/saved-views', [
                'prompt' => 'Show paid orders and highlight high amounts in red',
                'active_view_id' => $saved->id,
            ])
            ->assertOk();

        // state_patch never contains formatting_rules.
        $this->assertArrayNotHasKey('formatting_rules', $res->json('state_patch'));
        $this->assertSame('paid', $res->json('state_patch.filters.status'));

        // formatting_merge_mode absent -> defaults to AiConfig::getFormattingMergeMode() ('merge').
        $res->assertJsonPath('formatting_merge_mode', 'merge');

        // 2 existing + 1 new accepted = 3 rules, reindexed 0..2, server ID minted as tb_ai_fmt_*.
        $rules = $res->json('proposed_state.formatting_rules');
        $this->assertCount(3, $rules);
        $this->assertSame([0, 1, 2], array_column($rules, 'priority'));
        $this->assertSame('existing_1', $rules[0]['id']);
        $this->assertSame('existing_2', $rules[1]['id']);
        $this->assertStringStartsWith('tb_ai_fmt_', $rules[2]['id']);
        $this->assertNotSame('ai_fake_id_1', $rules[2]['id']);

        // ui_patch carries formatting_rules and top-level formatting_rules matches.
        $this->assertSame($rules, $res->json('ui_patch.formatting_rules'));
        $this->assertSame($rules, $res->json('formatting_rules'));

        // Overflow rule dropped with FEAT-16 capacity_exceeded reason.
        $dropped = $res->json('formatting_dropped_rules');
        $this->assertCount(1, $dropped);
        $this->assertSame('Overflow Rule', $dropped[0]['name']);
        $this->assertSame('capacity_exceeded', $dropped[0]['reason']);

        // formatting_chips contains summary chip + per-rule chips (count <= 5).
        $chips = $res->json('formatting_chips');
        $this->assertSame('formatting_rules', $chips[0]['type']);
        $this->assertSame('formatting_rules', $chips[0]['key']);
        $this->assertSame('3 rules', $chips[0]['value_label']);
        $this->assertCount(4, $chips);
    }

    public function test_replace_mode_replaces_existing_rules_and_pure_formatting_does_not_throw_empty(): void
    {
        Route::table('/sv-fmt-replace', SavedViewFormattingTable::class)->name('sv.fmt.replace');

        $user = new GenericUser(['id' => 2, 'role' => 'editor', 'can_manage' => true]);
        $store = new DatabasePreferenceStore;
        $req = Request::create('/sv-fmt-replace');
        $req->setUserResolver(static fn (): GenericUser => $user);

        $existingRule = $this->validRule('existing_1', 'Old Rule', 'status', 'equals', 'pending', 'warning', priority: 0);

        $saved = $store->createView($req, 'sv_fmt_orders', new SavedViewData(
            id: '',
            name: 'Existing View',
            state: ['formatting_rules' => [$existingRule]],
        ));

        $fake = Tabula::fakeAi();
        // Pure formatting update (state_patch: [], ui_patch: [] for columns) with replace mode.
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $saved->id,
            statePatch: [],
            uiPatch: [],
            formattingRules: [
                $this->rawAiRule('ai_1', 'New Replacement', 'status', 'equals', 'paid', 'success'),
            ],
            formattingMergeMode: 'replace',
            explanation: 'Replaced existing highlights.',
            confidence: 0.92,
        ));

        $res = $this->actingAs($user)
            ->postJson('/sv-fmt-replace/ai/saved-views', [
                'prompt' => 'Replace highlights to show paid in green',
                'active_view_id' => $saved->id,
            ])
            ->assertOk();

        $res->assertJsonPath('formatting_merge_mode', 'replace');
        $rules = $res->json('proposed_state.formatting_rules');
        $this->assertCount(1, $rules);
        $this->assertSame('New Replacement', $rules[0]['name']);
        $this->assertSame(0, $rules[0]['priority']);
        $this->assertStringStartsWith('tb_ai_fmt_', $rules[0]['id']);
    }

    public function test_drops_masked_excluded_invalid_operator_unknown_palette_and_prototype_rules(): void
    {
        Route::table('/sv-fmt-sec', SavedViewFormattingTable::class)->name('sv.fmt.sec');

        $user = new GenericUser(['id' => 3, 'role' => 'editor', 'can_manage' => true]);
        $fake = Tabula::fakeAi();

        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Secure View',
            statePatch: ['filters' => ['status' => 'paid']],
            formattingRules: [
                // 0: masked field -> disallowed_field
                $this->rawAiRule('r0', 'Masked Leak', 'internal_secret', 'equals', 'x', 'danger'),
                // 1: AI excluded column -> disallowed_field
                $this->rawAiRule('r1', 'Excluded Col', 'excluded_col', 'equals', 'x', 'danger'),
                // 2: invalid operator -> invalid_operator
                $this->rawAiRule('r2', 'Bad Op', 'status', 'regex_match', 'paid', 'warning'),
                // 3: unknown palette -> disallowed_style
                [
                    'name' => 'Bad Palette',
                    'enabled' => true,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'paid']],
                    ],
                    'style' => ['tone' => null, 'palette' => 'neon_pink', 'emphasis' => 'tinted', 'font_weight' => null, 'text_decoration' => null, 'indicator' => null, 'tooltip' => null],
                ],
                // 4: prototype pollution key -> invalid_structure
                [
                    '__proto__' => ['polluted' => true],
                    'name' => 'Proto Rule',
                    'enabled' => true,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'paid']],
                    ],
                    'style' => ['tone' => 'warning', 'palette' => null, 'emphasis' => 'tinted', 'font_weight' => null, 'text_decoration' => null, 'indicator' => null, 'tooltip' => null],
                ],
                // 5: valid sibling survives
                $this->rawAiRule('r5', 'Valid Paid', 'status', 'equals', 'paid', 'success'),
            ],
            explanation: 'Created view with valid highlight.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/sv-fmt-sec/ai/saved-views', ['prompt' => 'Save paid highlighted in green'])
            ->assertOk();

        $rules = $res->json('proposed_state.formatting_rules');
        $this->assertCount(1, $rules);
        $this->assertSame('Valid Paid', $rules[0]['name']);

        $reasonsByName = [];
        foreach ($res->json('formatting_dropped_rules') as $dropped) {
            $reasonsByName[$dropped['name']] = $dropped['reason'];
        }

        $this->assertSame([
            'Masked Leak' => 'disallowed_field',
            'Excluded Col' => 'disallowed_field',
            'Bad Op' => 'invalid_operator',
            'Bad Palette' => 'disallowed_style',
            'Proto Rule' => 'invalid_structure',
        ], $reasonsByName);
    }

    public function test_when_all_new_rules_fail_validation_base_rules_preserved_with_warning(): void
    {
        Route::table('/sv-fmt-fail', SavedViewFormattingTable::class)->name('sv.fmt.fail');

        $user = new GenericUser(['id' => 4, 'role' => 'editor', 'can_manage' => true]);
        $store = new DatabasePreferenceStore;
        $req = Request::create('/sv-fmt-fail');
        $req->setUserResolver(static fn (): GenericUser => $user);

        $baseRule = $this->validRule('base_1', 'Base Rule', 'status', 'equals', 'pending', 'warning', priority: 0);
        $saved = $store->createView($req, 'sv_fmt_orders', new SavedViewData(
            id: '',
            name: 'View With Base',
            state: ['formatting_rules' => [$baseRule]],
        ));

        $fake = Tabula::fakeAi();
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $saved->id,
            statePatch: ['filters' => ['status' => 'paid']],
            formattingRules: [
                $this->rawAiRule('bad', 'Bad Masked Rule', 'internal_secret', 'equals', 'x', 'danger'),
            ],
            explanation: 'Updated filter.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/sv-fmt-fail/ai/saved-views', [
                'prompt' => 'Show paid and highlight secret',
                'active_view_id' => $saved->id,
            ])
            ->assertOk();

        $this->assertCount(1, $res->json('proposed_state.formatting_rules'));
        $this->assertSame('base_1', $res->json('proposed_state.formatting_rules.0.id'));
        $this->assertNotEmpty($res->json('warnings'));
        $this->assertSame('disallowed_field', $res->json('formatting_dropped_rules.0.reason'));
    }

    public function test_pure_invalid_formatting_update_against_existing_view_with_base_rules_throws_422_empty(): void
    {
        Route::table('/sv-fmt-pure-invalid', SavedViewFormattingTable::class)->name('sv.fmt.pure_invalid');

        $user = new GenericUser(['id' => 44, 'role' => 'editor', 'can_manage' => true]);
        $store = new DatabasePreferenceStore;
        $req = Request::create('/sv-fmt-pure-invalid');
        $req->setUserResolver(static fn (): GenericUser => $user);

        $baseRule = $this->validRule('base_1', 'Base Rule', 'status', 'equals', 'pending', 'warning', priority: 0);
        $saved = $store->createView($req, 'sv_fmt_orders', new SavedViewData(
            id: '',
            name: 'View With Base',
            state: ['formatting_rules' => [$baseRule]],
        ));

        $fake = Tabula::fakeAi();
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'update',
            targetViewId: $saved->id,
            statePatch: [],
            uiPatch: [],
            formattingRules: [
                $this->rawAiRule('bad', 'Bad Masked Rule', 'internal_secret', 'equals', 'x', 'danger'),
            ],
            explanation: 'Tried invalid formatting only.',
        ));

        $this->actingAs($user)
            ->postJson('/sv-fmt-pure-invalid/ai/saved-views', [
                'prompt' => 'Highlight secret',
                'active_view_id' => $saved->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty');
    }

    public function test_disabled_formatting_omits_formatting_keys_byte_identically(): void
    {
        Route::table('/sv-fmt-disabled', SavedViewNoFormattingTable::class)->name('sv.fmt.disabled');

        $user = new GenericUser(['id' => 5, 'role' => 'editor']);
        $fake = Tabula::fakeAi();
        $fake->respondWithSavedView(new AiSavedViewDriverResponse(
            operation: 'create',
            name: 'Paid View',
            statePatch: ['filters' => ['status' => 'paid']],
            formattingRules: [
                $this->rawAiRule('r1', 'Ignored Rule', 'status', 'equals', 'paid', 'success'),
            ],
            explanation: 'Created Paid View.',
        ));

        $res = $this->actingAs($user)
            ->postJson('/sv-fmt-disabled/ai/saved-views', ['prompt' => 'Save paid view'])
            ->assertOk();

        $json = $res->json();
        $this->assertArrayNotHasKey('formatting_rules', $json);
        $this->assertArrayNotHasKey('formatting_merge_mode', $json);
        $this->assertArrayNotHasKey('formatting_chips', $json);
        $this->assertArrayNotHasKey('formatting_dropped_rules', $json);
        $this->assertArrayNotHasKey('formatting_rules', $json['proposed_state']);
        $this->assertArrayNotHasKey('formatting_rules', $json['ui_patch']);
    }

    public function test_schema_and_gemini_driver_saved_view_formatting_parity(): void
    {
        $table = new SavedViewFormattingTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $req = Request::create('/sv-fmt-gemini');
        $req->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 6, 'role' => 'editor', 'can_manage' => true]));

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $req);
        $viewContext = $sanitizer->buildSavedViewContext($table, $config, $aiConfig, $req);
        $formattingSchema = (new AiFormattingSchemaBuilder)->build($table, $config, $aiConfig, $req);

        $this->assertTrue($viewContext->allowFormattingRules);
        $this->assertSame(3, $viewContext->formattingMaxRules);
        $this->assertSame('merge', $viewContext->formattingMergeMode);

        $svJsonSchema = $schema->toSavedViewOutputJsonSchema($viewContext, $formattingSchema);
        $this->assertArrayHasKey('formatting_rules', $svJsonSchema['properties']);
        $this->assertArrayHasKey('formatting_merge_mode', $svJsonSchema['properties']);
        $this->assertNotContains('formatting_rules', $svJsonSchema['required']);

        // When formattingSchema is null, formatting keys are omitted even if context flag is true.
        $noFmtSchema = $schema->toSavedViewOutputJsonSchema($viewContext, null);
        $this->assertArrayNotHasKey('formatting_rules', $noFmtSchema['properties']);

        // GeminiAiDriver sends rule 6, formatting_schema context, and parses formatting_rules / formatting_merge_mode.
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'operation' => 'create',
                            'target_view_id' => null,
                            'name' => 'Overdue Risk',
                            'group' => null,
                            'state_patch' => ['filters' => ['status' => 'pending']],
                            'ui_patch' => [],
                            'formatting_rules' => [
                                $this->rawAiRule('g1', 'Overdue Amber', 'status', 'equals', 'pending', 'warning'),
                            ],
                            'formatting_merge_mode' => 'replace',
                            'explanation' => 'Created Overdue Risk with amber highlight.',
                            'confidence' => 0.93,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'test-gemini-key');
        $driverResponse = $driver->proposeSavedView(new AiSavedViewRequest(
            tableName: 'sv_fmt_orders',
            prompt: 'Save pending orders and highlight them amber',
            schema: $schema,
            currentState: [],
            currentUiState: [],
            viewContext: $viewContext,
            maxOutputTokens: 1024,
            formattingSchema: $formattingSchema,
        ));

        $this->assertCount(1, $driverResponse->formattingRules);
        $this->assertSame('replace', $driverResponse->formattingMergeMode);

        $recorded = Http::recorded();
        $systemText = (string) ($recorded[0][0]->data()['systemInstruction']['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('Populate formatting_rules ONLY when the user asks for visual highlighting', $systemText);
        $this->assertStringContainsString('formatting_schema', $systemText);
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

    /**
     * @return array<string, mixed>
     */
    private function validRule(string $id, string $name, string $field, string $operator, mixed $value, string $tone, int $priority = 0): array
    {
        $rule = $this->rawAiRule($id, $name, $field, $operator, $value, $tone);
        $rule['priority'] = $priority;

        return $rule;
    }
}

final class SavedViewFormattingTable extends AbstractTable
{
    public function name(): string
    {
        return 'sv_fmt_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                maxRules: 3,
                authorize: static fn (Request $request): bool => ($request->user()?->can_manage ?? true) === true,
            )
            ->ai(
                AiConfig::make()
                    ->savedViews(true)
                    ->conditionalFormatting(true)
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
        ];
    }
}

final class SavedViewNoFormattingTable extends AbstractTable
{
    public function name(): string
    {
        return 'sv_no_fmt_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->allowConditionalFormatting(false)
            ->ai(AiConfig::make()->savedViews(true)->conditionalFormatting(false));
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
