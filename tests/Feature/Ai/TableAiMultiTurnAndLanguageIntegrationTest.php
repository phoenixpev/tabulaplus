<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiConversationTurn;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiMultiTurnAndLanguageIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
    }

    protected function tearDown(): void
    {
        app()->setLocale('en');

        parent::tearDown();
    }

    public function test_combined_capabilities_embed_stripping_and_merged_translations(): void
    {
        Order::create(['order_number' => 'ORD-MTML-1', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 1500]);

        Route::table('/orders-mt-ml-schema', MultiTurnAndLanguageOrdersTable::class)->name('orders.mt_ml_schema');

        $payload = $this->getJson('/orders-mt-ml-schema')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_multi_turn', true)
            ->assertJsonPath('schema.capabilities.ai_multi_language', true)
            ->assertJsonPath('schema.ai.multi_turn', true)
            ->assertJsonPath('schema.ai.max_turns', 3)
            ->assertJsonPath('schema.ai.multi_language', true)
            ->assertJsonPath('schema.ai.response_locale_mode', 'match_prompt');

        $embedUrl = MultiTurnAndLanguageOrdersTable::signedEmbedUrl();
        $this->getJson($embedUrl)->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_multi_turn', false)
            ->assertJsonPath('schema.capabilities.ai_multi_language', false)
            ->assertJsonPath('endpoints.ai_query', null);

        // Merged lang/en/tabula.php contains both FEAT-23 and FEAT-33 AI keys.
        $this->assertSame('Refine results (e.g., exclude a category or change sorting)...', trans('tabula::tabula.ai.refine_placeholder'));
        $this->assertSame('Reset conversation', trans('tabula::tabula.ai.reset_conversation'));
        $this->assertSame('Response language: :locale', trans('tabula::tabula.ai.response_locale_badge'));
        $this->assertSame('Desc', trans('tabula::tabula.ai.chip_sort_desc'));
    }

    public function test_gemini_end_to_end_arabic_rtl_multi_turn_refinement_and_bidi_stripping(): void
    {
        Route::table('/orders-mt-ml-gemini', MultiTurnAndLanguageOrdersTable::class)->name('orders.mt_ml_gemini');
        Event::fake([TableAiQueryExecuted::class]);

        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-key-mt-ml');

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'proposed_state' => [
                                        'filters' => [
                                            'status' => 'pending',
                                            'currency' => 'USD',
                                        ],
                                    ],
                                    'explanation' => 'تمت تصفية الطلبات المعلقة بعملة USD.',
                                    'confidence' => 0.96,
                                    'ambiguities' => [],
                                    'response_locale' => 'ar',
                                ], JSON_THROW_ON_ERROR),
                            ]],
                        ],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'proposed_state' => [
                                        'sort' => [
                                            ['column' => 'amount_cents', 'direction' => 'desc'],
                                        ],
                                    ],
                                    'explanation' => "\u{202E}تم ترتيب النتائج حسب المبلغ تنازلياً.\u{202C}",
                                    'confidence' => 0.94,
                                    'ambiguities' => [],
                                    'response_locale' => 'ar',
                                ], JSON_THROW_ON_ERROR),
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        // Turn 1: Initial Arabic RTL query (no history -> rules 5 and 6).
        $turn1 = $this->postJson('/orders-mt-ml-gemini/ai/query', [
            'prompt' => 'أظهر الطلبات المعلقة بالدولار الأمريكي',
            'state' => [],
        ])->assertOk();

        $turn1->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl')
            ->assertJsonPath('patch.filters.status', 'pending')
            ->assertJsonPath('patch.filters.currency', 'USD')
            ->assertJsonPath('cached', false);

        // Turn 2: Arabic RTL follow-up with BiDi overrides + smuggled patch field in history -> rules 5, 6, 7 + alternating contents.
        $turn2 = $this->postJson('/orders-mt-ml-gemini/ai/query', [
            'prompt' => "\u{202E}رتب حسب المبلغ تنازلياً\u{202C}",
            'state' => [
                'filters' => ['status' => 'pending', 'currency' => 'USD'],
            ],
            'history' => [
                [
                    'prompt' => "\u{202E}أظهر الطلبات المعلقة\r\nبالدولار الأمريكي\u{202C}\x07",
                    'applied_explanation' => "\u{2066}تمت تصفية الطلبات\nالمعلقة بعملة USD.\u{2069}\x00",
                    'applied_patch' => [
                        'filters' => [
                            'status' => 'pending',
                            'currency' => 'USD',
                            'secret_filter' => 'leaked',
                        ],
                        'raw_sql' => 'SELECT * FROM orders',
                    ],
                ],
            ],
        ])->assertOk();

        $turn2->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl')
            ->assertJsonPath('explanation', 'تم ترتيب النتائج حسب المبلغ تنازلياً.')
            ->assertJsonPath('patch.sort.0.column', 'amount_cents')
            ->assertJsonPath('patch.sort.0.direction', 'desc')
            ->assertJsonPath('cached', false);

        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'query'
                && $event->historyTurnCount === 1
                && $event->status === 'ok';
        });

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        /** @var HttpClientRequest $firstHttp */
        $firstHttp = $recorded[0][0];
        $firstData = $firstHttp->data();
        $firstSystem = (string) ($firstData['systemInstruction']['parts'][0]['text'] ?? '');
        $firstContents = $firstData['contents'] ?? [];

        $this->assertCount(1, $firstContents);
        $this->assertStringNotContainsString('Multi-turn refinement:', $firstSystem);
        $this->assertStringContainsString('5. Multi-language prompting & canonical keys:', $firstSystem);
        $this->assertStringContainsString('6. Response language:', $firstSystem);
        $this->assertStringContainsString('معلق', $firstSystem);
        $this->assertStringNotContainsString('leaked_secret_synonym', $firstSystem);
        $this->assertSame(['en', 'ar', 'es'], $firstData['generationConfig']['responseJsonSchema']['properties']['response_locale']['enum'] ?? null);

        /** @var HttpClientRequest $secondHttp */
        $secondHttp = $recorded[1][0];
        $secondData = $secondHttp->data();
        $secondSystem = (string) ($secondData['systemInstruction']['parts'][0]['text'] ?? '');
        $secondContents = $secondData['contents'] ?? [];

        $this->assertSame(['user', 'model', 'user'], array_column($secondContents, 'role'));
        $this->assertStringContainsString('5. Multi-turn refinement:', $secondSystem);
        $this->assertStringContainsString('6. Multi-language prompting & canonical keys:', $secondSystem);
        $this->assertStringContainsString('7. Response language:', $secondSystem);

        $priorUser = json_decode((string) ($secondContents[0]['parts'][0]['text'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $priorModel = json_decode((string) ($secondContents[1]['parts'][0]['text'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $currentUser = json_decode((string) ($secondContents[2]['parts'][0]['text'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([
            'turn' => 1,
            'prompt' => 'أظهر الطلبات المعلقة بالدولار الأمريكي',
        ], $priorUser);

        $this->assertSame([
            'applied_explanation' => 'تمت تصفية الطلبات المعلقة بعملة USD.',
            'applied_patch' => [
                'filters' => [
                    'status' => 'pending',
                    'currency' => 'USD',
                ],
            ],
        ], $priorModel);

        $this->assertSame('رتب حسب المبلغ تنازلياً', $currentUser['prompt'] ?? null);

        $serializedSecondPayload = json_encode($secondData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString("\u{202E}", $serializedSecondPayload);
        $this->assertStringNotContainsString("\u{202C}", $serializedSecondPayload);
        $this->assertStringNotContainsString("\u{2066}", $serializedSecondPayload);
        $this->assertStringNotContainsString("\u{2069}", $serializedSecondPayload);
        $this->assertStringNotContainsString('raw_sql', $serializedSecondPayload);
    }

    public function test_cache_isolation_across_history_hash_and_response_locale_plus_dto_and_bidi_validation(): void
    {
        Route::table('/orders-mt-ml-cache', MultiTurnAndLanguageOrdersTable::class)->name('orders.mt_ml_cache');

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: ['sort' => [['column' => 'amount_cents', 'direction' => 'desc']]],
            explanation: 'Applied sort for '.($req->responseLocale ?? 'auto').' with '.count($req->history).' turns.',
            responseLocale: $req->responseLocale ?? 'en',
        ));

        // History turn whose prompt consists exclusively of BiDi overrides + whitespace fails fast (422) with 0 driver calls.
        $this->postJson('/orders-mt-ml-cache/ai/query', [
            'prompt' => 'Sort by highest amount',
            'state' => [],
            'history' => [
                [
                    'prompt' => "\u{202E}\u{2066}\x00   ",
                    'applied_explanation' => 'Ok',
                    'applied_patch' => ['filters' => ['status' => 'pending']],
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');
        $this->assertCount(0, $fake->recordedQueries());

        $historyTurn = [
            'prompt' => 'Show pending USD orders',
            'applied_explanation' => 'Filtered pending USD orders.',
            'applied_patch' => [
                'filters' => [
                    'status' => 'pending',
                    'currency' => 'USD',
                ],
            ],
        ];

        // 1. Standalone prompt + Arabic response_locale -> miss (0 history turns, locale=ar).
        $standaloneAr = $this->postJson('/orders-mt-ml-cache/ai/query', [
            'prompt' => 'Sort by highest amount',
            'state' => [],
            'response_locale' => 'ar',
        ])->assertOk();
        $standaloneAr->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');
        $fake->assertHistoryTurnCount(0)
            ->assertResponseLocaleRequested('ar')
            ->assertEnumSynonymsNotExposedForFilter('secret_filter')
            ->assertEnumSynonymsNotExposedForFilter('excluded_filter');

        // 2. Same prompt + Turn 1 history + Arabic response_locale -> miss (distinct history_hash).
        $historyAr = $this->postJson('/orders-mt-ml-cache/ai/query', [
            'prompt' => 'Sort by highest amount',
            'state' => [],
            'response_locale' => 'ar',
            'history' => [$historyTurn],
        ])->assertOk();
        $historyAr->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');
        $fake->assertHistoryTurnCount(1)
            ->assertResponseLocaleRequested('ar');

        // 3. Same prompt + Turn 1 history + Spanish response_locale -> miss (distinct response_locale).
        $historyEs = $this->postJson('/orders-mt-ml-cache/ai/query', [
            'prompt' => 'Sort by highest amount',
            'state' => [],
            'response_locale' => 'es',
            'history' => [$historyTurn],
        ])->assertOk();
        $historyEs->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'es')
            ->assertJsonPath('response_dir', 'ltr');
        $fake->assertHistoryTurnCount(1)
            ->assertResponseLocaleRequested('es');

        $this->assertCount(3, $fake->recordedQueries());

        // 4. Repeat (history + ar) with reversed patch key order & BiDi override -> cache HIT!
        $historyArHit = $this->postJson('/orders-mt-ml-cache/ai/query', [
            'prompt' => 'Sort by highest amount',
            'state' => [],
            'response_locale' => 'ar',
            'history' => [
                [
                    'prompt' => "\u{202E}Show pending USD orders\u{202C}",
                    'applied_explanation' => 'Filtered pending USD orders.',
                    'applied_patch' => [
                        'filters' => [
                            'currency' => 'USD',
                            'status' => 'pending',
                        ],
                    ],
                ],
            ],
        ])->assertOk();
        $historyArHit->assertJsonPath('cached', true)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');

        // 5. Repeat (history + es) -> cache HIT!
        $historyEsHit = $this->postJson('/orders-mt-ml-cache/ai/query', [
            'prompt' => 'Sort by highest amount',
            'state' => [],
            'response_locale' => 'es',
            'history' => [$historyTurn],
        ])->assertOk();
        $historyEsHit->assertJsonPath('cached', true)
            ->assertJsonPath('response_locale', 'es')
            ->assertJsonPath('response_dir', 'ltr');

        $this->assertCount(3, $fake->recordedQueries());

        // Verify AiQueryRequest::toArray() emits BOTH history and multi-language properties cleanly.
        $table = new MultiTurnAndLanguageOrdersTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, Request::create('/orders-mt-ml-cache'));

        $combinedDto = new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Sort by amount',
            schema: $schema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            responseLocale: 'ar',
            multiLanguage: true,
            responseLocaleMode: 'match_prompt',
            allowedResponseLocales: ['en', 'ar', 'es'],
            history: [
                new AiConversationTurn('Show pending', 'Filtered pending.', ['filters' => ['status' => 'pending']]),
            ],
        );

        $serializedDto = $combinedDto->toArray();
        $this->assertCount(1, $serializedDto['history']);
        $this->assertSame('ar', $serializedDto['response_locale']);
        $this->assertTrue($serializedDto['multi_language']);
        $this->assertSame('match_prompt', $serializedDto['response_locale_mode']);
        $this->assertSame(['en', 'ar', 'es'], $serializedDto['allowed_response_locales']);
    }
}

final class MultiTurnAndLanguageOrdersTable extends AbstractTable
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
                    ->multiTurn(true, maxTurns: 3)
                    ->multiLanguage(true, 'match_prompt')
                    ->allowedResponseLocales(['en', 'ar', 'es'])
                    ->excludeFilters(['excluded_filter'])
                    ->enumSynonyms([
                        'status' => [
                            'pending' => ['معلق', 'pendiente'],
                        ],
                        'secret_filter' => [
                            's' => ['leaked_secret_synonym'],
                        ],
                        'excluded_filter' => [
                            'e' => ['leaked_secret_synonym'],
                        ],
                    ])
                    ->cacheTtlSeconds(300),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            SelectFilter::make('secret_filter')->column('internal_secret')->options(['s' => 'S']),
            SelectFilter::make('excluded_filter')->options(['e' => 'E']),
        ];
    }
}
