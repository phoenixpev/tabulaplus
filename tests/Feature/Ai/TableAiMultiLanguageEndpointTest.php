<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\TableAiService;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiMultiLanguageEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    protected function tearDown(): void
    {
        app()->setLocale('en');

        parent::tearDown();
    }

    public function test_disabled_multi_language_omits_response_locale_and_ignores_valid_client_hint(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'currency' => 'USD', 'amount_cents' => 1200]);

        Route::table('/orders-ai-disabled', DisabledMultiLangOrdersTable::class)->name('orders.ai_disabled');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Showing paid orders.',
            'response_locale' => 'es',
        ]);
        $fake->respondWithSummary([
            'headline' => 'Summary',
            'bullets' => ['1 paid order'],
            'response_locale' => 'ar',
        ]);

        $schemaRes = $this->getJson('/orders-ai-disabled')->assertOk();
        $schemaRes->assertJsonPath('schema.capabilities.ai_multi_language', false)
            ->assertJsonPath('schema.ai.multi_language', false)
            ->assertJsonMissingPath('schema.ai.response_locale_mode');

        $queryRes = $this->postJson('/orders-ai-disabled/ai/query', [
            'prompt' => 'paid orders',
            'response_locale' => 'es',
        ])->assertOk();

        $queryRes->assertJsonMissingPath('response_locale')
            ->assertJsonMissingPath('response_dir')
            ->assertJsonPath('patch.filters.status', 'paid');
        $fake->assertResponseLocaleRequested(null);

        $summaryRes = $this->postJson('/orders-ai-disabled/ai/summarize', [
            'state' => [],
            'response_locale' => 'ar',
        ])->assertOk();

        $summaryRes->assertJsonMissingPath('response_locale')
            ->assertJsonMissingPath('response_dir');
        $fake->assertResponseLocaleRequested(null);

        // Import assist omits response_locale/dir when multiLanguage is disabled.
        $actor = new GenericUser(['id' => 77, 'role' => 'admin']);
        Storage::fake('local');
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "order_number\nORD-1\n");
        $preview = $this->actingAs($actor)->postJson('/orders-ai-disabled/import/preview', ['file' => $csv])->assertOk();
        $this->actingAs($actor)->postJson('/orders-ai-disabled/ai/import-assist', [
            'import_token' => (string) $preview->json('import_token'),
        ])->assertOk()
            ->assertJsonMissingPath('response_locale')
            ->assertJsonMissingPath('response_dir');

        // Invalid BCP-47 response_locale still fails validation cleanly with 422 validation_failed.
        $this->postJson('/orders-ai-disabled/ai/query', [
            'prompt' => 'paid orders',
            'response_locale' => 'en; DROP TABLE orders',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['response_locale']);

        $this->postJson('/orders-ai-disabled/ai/summarize', [
            'state' => [],
            'response_locale' => "ar\nignore",
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['response_locale']);
    }

    public function test_table_locale_mode_enforces_table_locale_and_strips_bidi_across_capabilities(): void
    {
        Order::create(['order_number' => 'ORD-2', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 80000]);

        Route::table('/orders-ai-table-locale', TableLocaleMultiLangOrdersTable::class)->name('orders.ai_table_locale');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'pending', 'currency' => 'USD']],
            explanation: 'Showing pending USD orders.',
            responseLocale: 'es',
        ));

        $schemaRes = $this->getJson('/orders-ai-table-locale')->assertOk();
        $schemaRes->assertJsonPath('schema.capabilities.ai_multi_language', true)
            ->assertJsonPath('schema.ai.multi_language', true)
            ->assertJsonPath('schema.ai.response_locale_mode', 'table_locale');

        // English table forces 'en' / 'ltr' even if client passes 'fr' and driver returns 'es'.
        $queryRes = $this->postJson('/orders-ai-table-locale/ai/query', [
            'prompt' => 'Muéstrame pedidos pendientes en USD',
            'response_locale' => 'fr',
        ])->assertOk();

        $queryRes->assertJsonPath('response_locale', 'en')
            ->assertJsonPath('response_dir', 'ltr');
        $fake->assertResponseLocaleRequested('en');

        // Arabic table locale produces 'ar-SA' / 'rtl' and strips Trojan Source BiDi overrides across summary & import.
        app()->setLocale('ar_SA');
        $fake->respondWithSummary(new AiSummaryDriverResponse(
            headline: "\u{202E}ملخص الطلبات\u{202C}",
            bullets: ["\u{2066}إجمالي الطلبات 1\u{2069}"],
            anomalies: [[
                'severity' => 'critical',
                'title' => "\u{202E}تنبيه\u{202C}",
                'detail' => "\u{2067}تفاصيل\u{2069}",
                'metric' => "\u{202D}+42.5%\u{202C}",
            ]],
            suggestedFollowUps: ["\u{202A}سؤال متابعة\u{202C}"],
            responseLocale: 'en',
        ));

        $sumRes = $this->postJson('/orders-ai-table-locale/ai/summarize', [
            'state' => [],
        ])->assertOk();

        $sumRes->assertJsonPath('response_locale', 'ar-SA')
            ->assertJsonPath('response_dir', 'rtl')
            ->assertJsonPath('headline', 'ملخص الطلبات')
            ->assertJsonPath('bullets.0', 'إجمالي الطلبات 1')
            ->assertJsonPath('anomalies.0.severity', 'critical')
            ->assertJsonPath('anomalies.0.title', 'تنبيه')
            ->assertJsonPath('anomalies.0.detail', 'تفاصيل')
            ->assertJsonPath('anomalies.0.metric', '+42.5%')
            ->assertJsonPath('suggested_follow_ups.0', 'سؤال متابعة');
        $fake->assertResponseLocaleRequested('ar-SA');

        $fake->respondWithImportAssist([
            'suggestions' => [[
                'column_key' => 'order_number',
                'suggested_header' => 'رقم الطلب',
                'confidence' => 0.95,
                'reason' => "\u{202E}تطابق مع رقم الطلب\u{202C}",
            ]],
            'normalizations' => [[
                'column_key' => 'order_number',
                'header' => 'رقم الطلب',
                'kind' => 'trim',
                'description' => "\u{2066}إزالة المسافات\u{2069}",
                'example_before' => "\u{202E} ORD-1 ",
                'example_after' => "\u{202D}ORD-1",
                'value_map' => ["\u{202E}أ" => "\u{202C}A"],
            ]],
            'warnings' => ["\u{202E}تحذير\u{202C}"],
        ]);

        $actor = new GenericUser(['id' => 78, 'role' => 'admin']);
        Storage::fake('local');
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "رقم الطلب\nORD-1\n");
        $preview = $this->actingAs($actor)->postJson('/orders-ai-table-locale/import/preview', ['file' => $csv])->assertOk();
        $importRes = $this->actingAs($actor)->postJson('/orders-ai-table-locale/ai/import-assist', [
            'import_token' => (string) $preview->json('import_token'),
        ])->assertOk();

        $importRes->assertJsonPath('response_locale', 'ar-SA')
            ->assertJsonPath('response_dir', 'rtl')
            ->assertJsonPath('suggestions.0.reason', 'تطابق مع رقم الطلب')
            ->assertJsonPath('normalizations.0.kind', 'trim')
            ->assertJsonPath('normalizations.0.description', 'إزالة المسافات')
            ->assertJsonPath('normalizations.0.example_before', 'ORD-1')
            ->assertJsonPath('normalizations.0.example_after', 'ORD-1')
            ->assertJsonPath('warnings.0', 'تحذير');
        $this->assertSame(['أ' => 'A'], $importRes->json('normalizations.0.value_map'));
    }

    public function test_match_prompt_mode_supports_rtl_and_allowed_response_locales_fallback(): void
    {
        Route::table('/orders-ai-match', MatchPromptMultiLangOrdersTable::class)->name('orders.ai_match');
        $fake = Tabula::fakeAi();

        // Arabic prompt -> RTL reply & null target locale passed to driver (auto-detect prompt language).
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [
                'filters' => ['status' => 'pending', 'currency' => 'USD', 'amount_cents' => ['min' => 500, 'max' => null]],
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
            explanation: 'تمت تصفية الطلبات المعلقة بعملة USD.',
            responseLocale: 'ar',
        ));

        $arRes = $this->postJson('/orders-ai-match/ai/query', [
            'prompt' => 'أظهر الطلبات المعلقة بالدولار الأمريكي',
        ])->assertOk();

        $arRes->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl')
            ->assertJsonPath('patch.filters.status', 'pending');
        $fake->assertResponseLocaleRequested(null);
        $fake->assertEnumSynonymsNotExposedForFilter('secret_filter');
        $fake->assertEnumSynonymsNotExposedForFilter('excluded_filter');

        // Hebrew prompt -> RTL reply.
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'מציג הזמנות ששולמו.',
            responseLocale: 'he',
        ));
        $this->postJson('/orders-ai-match/ai/query', ['prompt' => 'הצג הזמנות ששולמו'])
            ->assertOk()
            ->assertJsonPath('response_locale', 'he')
            ->assertJsonPath('response_dir', 'rtl');

        // Explicit valid client hint matching allowlist ('ar-SA' matches 'ar') is forwarded to driver.
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'عرض الطلبات.',
            responseLocale: 'ar-SA',
        ));
        $this->postJson('/orders-ai-match/ai/query', [
            'prompt' => 'paid orders',
            'response_locale' => 'ar-SA',
        ])->assertOk()
            ->assertJsonPath('response_locale', 'ar-SA')
            ->assertJsonPath('response_dir', 'rtl');
        $fake->assertResponseLocaleRequested('ar-SA');

        // Disallowed driver locale ('de') or malformed driver locale falls back to table locale ('en', 'ltr').
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Bezahlte Bestellungen.',
            responseLocale: 'de',
        ));
        $this->postJson('/orders-ai-match/ai/query', [
            'prompt' => 'Zeige bezahlte Bestellungen',
        ])->assertOk()
            ->assertJsonPath('response_locale', 'en')
            ->assertJsonPath('response_dir', 'ltr');

        // Disallowed valid client hint ('de') is clamped to fallback ('en').
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Paid orders.',
            responseLocale: null,
        ));
        $this->postJson('/orders-ai-match/ai/query', [
            'prompt' => 'paid orders clamp test',
            'response_locale' => 'de',
        ])->assertOk()
            ->assertJsonPath('response_locale', 'en')
            ->assertJsonPath('response_dir', 'ltr');
        $fake->assertResponseLocaleRequested('en');

        // Direct TableAiService PHP call with malformed rawResponseLocale clamps to fallback ('en').
        /** @var TableAiService $service */
        $service = $this->app->make(TableAiService::class);
        $matchTable = new MatchPromptMultiLangOrdersTable;
        $matchConfig = $matchTable->resolveConfig();
        $matchAiConfig = $matchConfig->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $matchAiConfig);
        $clamped = $service->query(
            $matchTable,
            $matchConfig,
            $matchAiConfig,
            Request::create('/orders-ai-match/ai/query', 'POST'),
            'direct invalid hint',
            [],
            null,
            "en\n",
        );
        $this->assertSame('en', $clamped->responseLocale);
        $this->assertSame('ltr', $clamped->responseDir);
        $fake->assertResponseLocaleRequested('en');
    }

    public function test_cache_isolation_across_locales_and_policies_for_query_and_summary(): void
    {
        Order::create(['order_number' => 'ORD-C1', 'status' => 'paid', 'currency' => 'USD', 'amount_cents' => 2000]);

        Route::table('/orders-ai-cache', MatchPromptMultiLangOrdersTable::class)->name('orders.ai_cache');
        $fake = Tabula::fakeAi();

        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: ['filters' => ['currency' => 'USD']],
            explanation: "Explained in {$req->schema->locale} target=".($req->responseLocale ?? 'auto'),
            responseLocale: $req->responseLocale ?? $req->schema->locale,
        ));

        app()->setLocale('en');
        $en1 = $this->postJson('/orders-ai-cache/ai/query', ['prompt' => 'USD > 500'])->assertOk();
        $en1->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'en')
            ->assertJsonPath('response_dir', 'ltr');

        // French locale with identical prompt MUST NOT hit English cache!
        app()->setLocale('fr');
        $fr1 = $this->postJson('/orders-ai-cache/ai/query', ['prompt' => 'USD > 500', 'response_locale' => 'es'])->assertOk();
        $fr1->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'es')
            ->assertJsonPath('response_dir', 'ltr');

        // Explicit Arabic response_locale hint creates another distinct cache key.
        $ar1 = $this->postJson('/orders-ai-cache/ai/query', ['prompt' => 'USD > 500', 'response_locale' => 'ar'])->assertOk();
        $ar1->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');

        $this->assertCount(3, $fake->recordedQueries());

        // Second call with same Arabic hint hits cache and preserves response_locale/dir.
        $ar2 = $this->postJson('/orders-ai-cache/ai/query', ['prompt' => 'USD > 500', 'response_locale' => 'ar'])->assertOk();
        $ar2->assertJsonPath('cached', true)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');
        $this->assertCount(3, $fake->recordedQueries());

        // Summary cache isolation & hydration.
        $fake->respondWithSummary(static fn (AiSummaryRequest $req): AiSummaryDriverResponse => new AiSummaryDriverResponse(
            headline: 'Summary '.($req->responseLocale ?? 'auto'),
            bullets: ['Row count 1'],
            responseLocale: $req->responseLocale ?? 'en',
        ));

        app()->setLocale('en');
        $sumAr1 = $this->postJson('/orders-ai-cache/ai/summarize', ['state' => [], 'response_locale' => 'ar'])->assertOk();
        $sumAr1->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');

        $sumEn1 = $this->postJson('/orders-ai-cache/ai/summarize', ['state' => [], 'response_locale' => 'en'])->assertOk();
        $sumEn1->assertJsonPath('cached', false)
            ->assertJsonPath('response_locale', 'en')
            ->assertJsonPath('response_dir', 'ltr');

        $this->assertCount(2, $fake->recordedSummaries());

        $sumAr2 = $this->postJson('/orders-ai-cache/ai/summarize', ['state' => [], 'response_locale' => 'ar'])->assertOk();
        $sumAr2->assertJsonPath('cached', true)
            ->assertJsonPath('response_locale', 'ar')
            ->assertJsonPath('response_dir', 'rtl');
        $this->assertCount(2, $fake->recordedSummaries());
    }

    public function test_octane_sequential_requests_remain_isolated_across_locales(): void
    {
        app('translator')->addLines([
            'tabula.ai.chip_sort_desc' => 'تنازلي',
        ], 'ar', 'tabula');

        /** @var TableAiService $service */
        $service = $this->app->make(TableAiService::class);
        $table = new MatchPromptMultiLangOrdersTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: ['sort' => [['column' => 'amount_cents', 'direction' => 'desc']]],
            explanation: "Locale={$req->schema->locale}",
            responseLocale: $req->schema->locale,
        ));

        app()->setLocale('en');
        $enProposal = $service->query($table, $config, $aiConfig, Request::create('/orders/ai/query', 'POST'), 'sort desc');

        app()->setLocale('ar');
        $arProposal = $service->query($table, $config, $aiConfig, Request::create('/orders/ai/query', 'POST'), 'sort desc');

        app()->setLocale('en');
        $this->assertSame('en', $enProposal->responseLocale);
        $this->assertSame('ltr', $enProposal->responseDir);
        $this->assertSame('Desc', $enProposal->appliedChips[0]['value_label']);

        $this->assertSame('ar', $arProposal->responseLocale);
        $this->assertSame('rtl', $arProposal->responseDir);
        $this->assertSame('تنازلي', $arProposal->appliedChips[0]['value_label']);
        $this->assertNotSame($enProposal->schemaHash, $arProposal->schemaHash);
        $this->assertSame('en', app()->getLocale());
    }

    public function test_gemini_driver_preserves_disabled_parity_and_emits_multilingual_directives(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Filtered paid orders.',
                                'proposed_state' => ['filters' => ['status' => 'paid']],
                                'confidence' => 0.9,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Pedidos pendientes en USD.',
                                'proposed_state' => ['filters' => ['status' => 'pending']],
                                'confidence' => 0.94,
                                'ambiguities' => [],
                                'response_locale' => 'es',
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'headline' => 'ملخص',
                                'bullets' => ['بند 1'],
                                'anomalies' => [],
                                'suggested_follow_ups' => [],
                                'response_locale' => 'ar',
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'suggestions' => [[
                                    'column_key' => 'order_number',
                                    'suggested_header' => 'Número de orden',
                                    'confidence' => 0.95,
                                    'reason' => 'Coincide con número de orden.',
                                ]],
                                'normalizations' => [],
                                'warnings' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-gemini-key');

        $disabledSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'h1',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [['key' => 'order_number', 'label' => 'Order #', 'type' => 'text']],
            sortableColumns: ['order_number'],
            maxSortColumns: 1,
            filters: [['key' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => [['value' => 'pending', 'label' => 'Pending'], ['value' => 'paid', 'label' => 'Paid']]]],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25],
        );

        $disabledRes = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'paid orders',
            schema: $disabledSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));
        $this->assertNull($disabledRes->responseLocale);

        $enabledSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'h2',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [['key' => 'order_number', 'label' => 'Order #', 'type' => 'text']],
            sortableColumns: ['order_number'],
            maxSortColumns: 1,
            filters: [['key' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => [['value' => 'pending', 'label' => 'Pending', 'synonyms' => ['pendiente']], ['value' => 'paid', 'label' => 'Paid']]]],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25],
            multiLanguageEnabled: true,
            responseLocaleMode: 'match_prompt',
            allowedResponseLocales: ['en', 'es', 'ar'],
            tableDirection: 'ltr',
        );

        $enabledQueryRes = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Muéstrame pedidos pendientes',
            schema: $enabledSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            responseLocale: null,
            multiLanguage: true,
            responseLocaleMode: 'match_prompt',
            allowedResponseLocales: ['en', 'es', 'ar'],
        ));
        $this->assertSame('es', $enabledQueryRes->responseLocale);

        $enabledSummaryRes = $driver->summarizeAggregates(new AiSummaryRequest(
            tableName: 'orders',
            prompt: 'لخص الطلبات',
            schema: $enabledSchema,
            activeState: [],
            aggregates: new AiAggregateSnapshot(5, false, false, [], [], [], []),
            sampleRows: [],
            maxOutputTokens: 1024,
            responseLocale: null,
            multiLanguage: true,
            responseLocaleMode: 'match_prompt',
            allowedResponseLocales: ['en', 'es', 'ar'],
        ));
        $this->assertSame('ar', $enabledSummaryRes->responseLocale);

        $driver->suggestImportMapping(new AiImportAssistRequest(
            tableName: 'orders',
            headers: ['Número de orden'],
            targetColumns: [['key' => 'order_number', 'label' => 'Order #', 'aliases' => [], 'required' => true, 'nullable' => false, 'type_hints' => ['string'], 'example' => null]],
            heuristicMapping: [],
            sampleValuesByHeader: [],
            locale: 'es',
            maxOutputTokens: 1024,
            responseLocale: 'es',
            multiLanguage: true,
        ));

        $recorded = Http::recorded();
        $this->assertCount(4, $recorded);

        /** @var HttpClientRequest $disabledHttp */
        $disabledHttp = $recorded[0][0];
        $disabledSystem = (string) ($disabledHttp->data()['systemInstruction']['parts'][0]['text'] ?? '');
        $disabledJsonSchema = $disabledHttp->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertStringNotContainsString('5. Multi-language prompting', $disabledSystem);
        $this->assertArrayNotHasKey('response_locale', $disabledJsonSchema['properties'] ?? []);

        /** @var HttpClientRequest $enabledHttp */
        $enabledHttp = $recorded[1][0];
        $enabledSystem = (string) ($enabledHttp->data()['systemInstruction']['parts'][0]['text'] ?? '');
        $enabledJsonSchema = $enabledHttp->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertStringContainsString('5. Multi-language prompting & canonical keys:', $enabledSystem);
        $this->assertStringContainsString('6. Response language:', $enabledSystem);
        $this->assertStringContainsString('allowed_response_locales: en, es, ar', $enabledSystem);
        $this->assertSame(['en', 'es', 'ar'], $enabledJsonSchema['properties']['response_locale']['enum'] ?? null);

        /** @var HttpClientRequest $summaryHttp */
        $summaryHttp = $recorded[2][0];
        $summarySystem = (string) ($summaryHttp->data()['systemInstruction']['parts'][0]['text'] ?? '');
        $summaryJsonSchema = $summaryHttp->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertStringContainsString('allowed_response_locales: en, es, ar', $summarySystem);
        $this->assertSame(['en', 'es', 'ar'], $summaryJsonSchema['properties']['response_locale']['enum'] ?? null);
        $this->assertContains('response_locale', $summaryJsonSchema['required'] ?? []);

        /** @var HttpClientRequest $importHttp */
        $importHttp = $recorded[3][0];
        $importSystem = (string) ($importHttp->data()['systemInstruction']['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('strictly in BCP-47 locale "es"', $importSystem);
    }
}

final class DisabledMultiLangOrdersTable extends AbstractTable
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
                ->summarize(true)
                ->importAssist(true)
                ->multiLanguage(false),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([ImportColumn::make('order_number')]);
    }
}

final class TableLocaleMultiLangOrdersTable extends AbstractTable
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
                ->summarize(true)
                ->importAssist(true)
                ->multiLanguage(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([ImportColumn::make('order_number')]);
    }
}

final class MatchPromptMultiLangOrdersTable extends AbstractTable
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
                ->summarize(true)
                ->multiLanguage(true, 'match_prompt')
                ->allowedResponseLocales(['en', 'es', 'ar', 'he'])
                ->excludeFilters(['excluded_filter'])
                ->enumSynonyms([
                    'status' => ['pending' => ['pendiente', 'معلق']],
                    'secret_filter' => ['s' => ['leaked_synonym']],
                    'excluded_filter' => ['e' => ['leaked_synonym']],
                ]),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->sortable(),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            NumberRangeFilter::make('amount_cents'),
            SelectFilter::make('secret_filter')->column('internal_secret')->options(['s' => 'S']),
            SelectFilter::make('excluded_filter')->options(['e' => 'E']),
        ];
    }
}
