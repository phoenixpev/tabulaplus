<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiIntentRouteDriverResponse;
use Tabula\Ai\DTO\AiIntentRouteRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\TableAiIntentRouter;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\TableAiDriver;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiIntentRouterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        TableAiIntentRouter::flushRequestCache();
    }

    public function test_aiconfig_defaults_and_clamping(): void
    {
        $default = AiConfig::make();
        $this->assertFalse($default->allowsIntentRouting());
        $this->assertFalse($default->usesTwoStageSchemas());
        $this->assertSame(2, $default->getIntentRoutingMaxCapabilities());
        $this->assertFalse($default->isCapabilityEnabled('intent_routing'));

        $routingOnly = AiConfig::make()->intentRouting(true, maxCapabilities: 10);
        $this->assertTrue($routingOnly->allowsIntentRouting());
        $this->assertFalse($routingOnly->usesTwoStageSchemas());
        $this->assertSame(4, $routingOnly->getIntentRoutingMaxCapabilities());
        $this->assertTrue($routingOnly->isCapabilityEnabled('intent_routing'));

        $twoStageWithoutRouting = AiConfig::make()->twoStageSchemas(true);
        $this->assertFalse($twoStageWithoutRouting->usesTwoStageSchemas());

        $clampedMin = AiConfig::make()->intentRouting(true, maxCapabilities: 0)->twoStageSchemas(true);
        $this->assertSame(1, $clampedMin->getIntentRoutingMaxCapabilities());
        $this->assertTrue($clampedMin->usesTwoStageSchemas());
    }

    public function test_capabilities_returns_only_enabled_and_authorized_tokens(): void
    {
        $router = $this->app->make(TableAiIntentRouter::class);
        $request = Request::create('/orders');

        $allThree = AiConfig::make()
            ->query(true)
            ->conditionalFormatting(true)
            ->summarize(true);

        $table = $this->makeTable($allThree, allowConditionalFormatting: true);
        $caps = $router->capabilities($table, $table->resolveConfig(), $allThree, $request);

        $this->assertSame(['conditional_formatting', 'query', 'summarize'], array_keys($caps));

        $noSummarize = AiConfig::make()
            ->query(true)
            ->conditionalFormatting(true)
            ->summarize(false);
        $capsNoSum = $router->capabilities($table, $table->resolveConfig(), $noSummarize, Request::create('/orders'));
        $this->assertSame(['conditional_formatting', 'query'], array_keys($capsNoSum));

        $unauthorizedFmt = AiConfig::make()
            ->query(true)
            ->conditionalFormatting(true)
            ->authorizeConditionalFormatting(false)
            ->summarize(true);
        $capsNoFmt = $router->capabilities($table, $table->resolveConfig(), $unauthorizedFmt, Request::create('/orders'));
        $this->assertSame(['query', 'summarize'], array_keys($capsNoFmt));

        $onlySummarize = AiConfig::make()
            ->query(false)
            ->conditionalFormatting(false)
            ->summarize(true);
        $capsOnlySum = $router->capabilities($table, $table->resolveConfig(), $onlySummarize, Request::create('/orders'));
        $this->assertSame(['summarize'], array_keys($capsOnlySum));
    }

    public function test_diagnose_capability_follows_authorization_even_without_diagnostics_option(): void
    {
        $router = $this->app->make(TableAiIntentRouter::class);
        $aiConfig = AiConfig::make()->query(true)->diagnostics(true);
        $table = $this->makeTable($aiConfig);
        $request = Request::create('/orders');

        $withoutDiag = $router->capabilities($table, $table->resolveConfig(), $aiConfig, $request);
        $this->assertArrayHasKey('diagnose', $withoutDiag);
        $this->assertArrayHasKey('query', $withoutDiag);

        $withDiag = $router->capabilities($table, $table->resolveConfig(), $aiConfig, $request, [
            'diagnostics' => ['prompt' => 'Why is ORD-1 missing?'],
        ]);
        $this->assertArrayHasKey('diagnose', $withDiag);

        $unauthorizedDiag = AiConfig::make()
            ->query(true)
            ->diagnostics(true)
            ->authorizeDiagnostics(false);
        $unauthTable = $this->makeTable($unauthorizedDiag);
        $unauthCaps = $router->capabilities($unauthTable, $unauthTable->resolveConfig(), $unauthorizedDiag, Request::create('/orders'));
        $this->assertArrayNotHasKey('diagnose', $unauthCaps);
    }

    public function test_keyword_classifier_is_deterministic_and_handles_headline_prompt(): void
    {
        $router = $this->app->make(TableAiIntentRouter::class);
        $aiConfig = AiConfig::make()->query(true)->conditionalFormatting(true)->summarize(true);
        $table = $this->makeTable($aiConfig, allowConditionalFormatting: true);
        $caps = $router->capabilities($table, $table->resolveConfig(), $aiConfig, Request::create('/orders'));

        $prompt = 'Highlight pending orders over $3,000 with an amber badge';
        $expected = ['conditional_formatting', 'query'];

        for ($i = 0; $i < 100; $i++) {
            $this->assertSame($expected, $router->classifyByKeywords($prompt, $caps, maxCapabilities: 2));
        }

        $this->assertSame(['conditional_formatting'], $router->classifyByKeywords($prompt, $caps, maxCapabilities: 1));
        $this->assertSame(['query'], $router->classifyByKeywords('show me the data', $caps, maxCapabilities: 2));
        $this->assertSame([], $router->classifyByKeywords('xzqwy blorp', $caps, maxCapabilities: 2));
    }

    public function test_sanitization_drops_unknown_dedupes_clamps_confidence_strips_reason_and_rejects_prototype_pollution(): void
    {
        $fake = new ArrayFakeAiDriver;
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);
        $router = new TableAiIntentRouter($this->app->make(AiManager::class));

        $aiConfig = AiConfig::make()
            ->driver('fake')
            ->query(true)
            ->conditionalFormatting(true)
            ->intentRouting(true, maxCapabilities: 2);
        $table = $this->makeTable($aiConfig, allowConditionalFormatting: true);

        // Unknown dropped, duplicates deduped, confidence clamped, reason stripped & truncated to 200 chars.
        $longReason = "\x00\x07  ".str_repeat('a', 250)." \n";
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [
                ['capability' => 'nonexistent_token', 'confidence' => 0.99],
                ['capability' => 'conditional_formatting', 'confidence' => 9.0],
                ['capability' => 'conditional_formatting', 'confidence' => 0.1],
                ['capability' => 'query', 'confidence' => -1.0],
            ],
            reason: $longReason,
            alternatives: ['query', 'summarize', 'bad<script>'],
        ));

        $result = $router->route($table, $table->resolveConfig(), $aiConfig, Request::create('/orders'), 'highlight pending');
        $this->assertSame('driver', $result->routedBy);
        $this->assertNull($result->degraded);
        $this->assertSame(['conditional_formatting', 'query'], $result->capabilities);
        $this->assertSame('conditional_formatting', $result->primary);
        $this->assertSame(1.0, $result->confidence);
        $this->assertSame(200, mb_strlen($result->reason));
        $this->assertStringNotContainsString("\x00", $result->reason);
        $this->assertSame([], $result->alternatives);
        $this->assertSame([
            ['capability' => 'nonexistent_token', 'reason' => 'not_available'],
            ['capability' => 'summarize', 'reason' => 'not_available'],
        ], $result->excluded);

        // Confidence -1 clamps to 0.0, non-numeric 'x' defaults to 0.5.
        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(
            capabilities: [['capability' => 'query', 'confidence' => -1.0]],
        ));
        $negConf = $router->route($table, $table->resolveConfig(), $aiConfig, Request::create('/orders'), 'show orders');
        $this->assertSame(0.0, $negConf->confidence);

        $fake->respondWithIntentRoute([
            'capabilities' => [['capability' => 'query', 'confidence' => 'x']],
        ]);
        $strConf = $router->route($table, $table->resolveConfig(), $aiConfig, Request::create('/orders'), 'show orders');
        $this->assertSame(0.5, $strConf->confidence);

        // Prototype pollution anywhere in driver payload rejects the whole payload -> keyword fallback.
        $fake->respondWithIntentRoute([
            'capabilities' => [
                ['capability' => 'query', 'confidence' => 0.9, '__proto__' => ['polluted' => true]],
            ],
        ]);
        $polluted = $router->route($table, $table->resolveConfig(), $aiConfig, Request::create('/orders'), 'Highlight pending orders with amber badge');
        $this->assertSame('fallback', $polluted->routedBy);
        $this->assertSame('invalid_driver_output', $polluted->degraded);
        $this->assertSame(['conditional_formatting'], $polluted->capabilities);
    }

    public function test_non_router_driver_and_rate_limit_fall_back_to_keywords_while_runtime_error_rethrows(): void
    {
        $router = new TableAiIntentRouter($this->app->make(AiManager::class));
        $aiConfig = AiConfig::make()
            ->driver('null')
            ->query(true)
            ->conditionalFormatting(true)
            ->intentRouting(true, maxCapabilities: 2);
        $table = $this->makeTable($aiConfig, allowConditionalFormatting: true);

        // NullAiDriver does not implement TableAiRouterDriver -> degraded driver_unavailable.
        $nullResult = $router->route(
            $table,
            $table->resolveConfig(),
            $aiConfig,
            Request::create('/orders'),
            'Highlight pending orders over $3,000 with an amber badge',
        );
        $this->assertSame('fallback', $nullResult->routedBy);
        $this->assertSame('driver_unavailable', $nullResult->degraded);
        $this->assertSame(['conditional_formatting', 'query'], $nullResult->capabilities);

        // Custom TableAiDriver (non-router) also degrades cleanly.
        Tabula::extendAiDriver('legacy_only', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse([], '');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });
        $legacyConfig = AiConfig::make()->driver('legacy_only')->query(true)->intentRouting(true);
        $legacyTable = $this->makeTable($legacyConfig);
        $legacyResult = $router->route($legacyTable, $legacyTable->resolveConfig(), $legacyConfig, Request::create('/orders'), 'Show pending orders');
        $this->assertSame('fallback', $legacyResult->routedBy);
        $this->assertSame('driver_unavailable', $legacyResult->degraded);

        // Rate limit / token budget exceptions fall back to keywords with degraded='budget'.
        $fake = new ArrayFakeAiDriver;
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);
        $fakeConfig = AiConfig::make()->driver('fake')->query(true)->conditionalFormatting(true)->intentRouting(true);
        $fakeTable = $this->makeTable($fakeConfig, allowConditionalFormatting: true);

        $fake->failWith(AiRateLimitException::exceeded(retryAfter: 30, provider: 'fake'), 'intent_routing');
        $rateLimited = $router->route($fakeTable, $fakeTable->resolveConfig(), $fakeConfig, Request::create('/orders'), 'Highlight pending orders');
        $this->assertSame('fallback', $rateLimited->routedBy);
        $this->assertSame('budget', $rateLimited->degraded);
        $this->assertSame(['conditional_formatting'], $rateLimited->capabilities);

        $fake->failWith(
            AiTokenBudgetExceededException::forScope(
                AiTokenBudgetScope::UserDaily,
                CarbonImmutable::now('UTC')->addDay(),
                3600,
            ),
            'intent_routing',
        );
        $budgetExceeded = $router->route($fakeTable, $fakeTable->resolveConfig(), $fakeConfig, Request::create('/orders'), 'Highlight pending orders');
        $this->assertSame('fallback', $budgetExceeded->routedBy);
        $this->assertSame('budget', $budgetExceeded->degraded);

        // Unexpected RuntimeException is wrapped as AiProposalException and re-thrown.
        $fake->failWith(new RuntimeException('socket closed'), 'intent_routing');
        $this->expectException(AiProposalException::class);
        $router->route($fakeTable, $fakeTable->resolveConfig(), $fakeConfig, Request::create('/orders'), 'Show pending orders');
    }

    public function test_no_match_falls_back_to_query_when_routable_or_throws_422_when_unroutable(): void
    {
        $fake = new ArrayFakeAiDriver;
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);
        $router = new TableAiIntentRouter($this->app->make(AiManager::class));

        $fake->respondWithIntentRoute(new AiIntentRouteDriverResponse(capabilities: []));

        $withQuery = AiConfig::make()->driver('fake')->query(true)->intentRouting(true);
        $tableWithQuery = $this->makeTable($withQuery);
        $result = $router->route($tableWithQuery, $tableWithQuery->resolveConfig(), $withQuery, Request::create('/orders'), 'xzqwy blorp');
        $this->assertSame(['query'], $result->capabilities);
        $this->assertSame(0.0, $result->confidence);
        $this->assertSame('fallback', $result->routedBy);
        $this->assertSame('no_match', $result->degraded);

        $withoutQuery = AiConfig::make()->driver('fake')->query(false)->summarize(true)->intentRouting(true);
        $tableWithoutQuery = $this->makeTable($withoutQuery);

        try {
            $router->route($tableWithoutQuery, $tableWithoutQuery->resolveConfig(), $withoutQuery, Request::create('/orders'), 'xzqwy blorp');
            $this->fail('Expected AiProposalException when no capability matched and query is disabled.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_route_no_capability', $e->reason);
        }
    }

    public function test_route_request_schema_hash_output_schema_zero_leak_and_cache_flush(): void
    {
        $reqA = new AiIntentRouteRequest(
            tableName: 'orders',
            prompt: 'test',
            capabilities: [
                ['key' => 'query', 'hint' => 'filter'],
                ['key' => 'conditional_formatting', 'hint' => 'highlight'],
            ],
            maxCapabilities: 2,
        );
        $reqB = new AiIntentRouteRequest(
            tableName: 'orders',
            prompt: 'different prompt',
            capabilities: [
                ['key' => 'conditional_formatting', 'hint' => 'highlight'],
                ['key' => 'query', 'hint' => 'filter'],
            ],
            maxCapabilities: 2,
        );
        $reqC = new AiIntentRouteRequest(
            tableName: 'orders',
            prompt: 'test',
            capabilities: [
                ['key' => 'query', 'hint' => 'filter'],
            ],
            maxCapabilities: 2,
        );

        $this->assertSame($reqA->schemaHash(), $reqB->schemaHash());
        $this->assertNotSame($reqA->schemaHash(), $reqC->schemaHash());

        $outputSchema = $reqA->toOutputJsonSchema();
        $this->assertSame(['query', 'conditional_formatting'], $outputSchema['properties']['capabilities']['items']['properties']['capability']['enum']);
        $this->assertSame(['query', 'conditional_formatting'], $outputSchema['properties']['alternatives']['items']['enum']);
        $this->assertSame(2, $outputSchema['properties']['capabilities']['maxItems']);

        // Zero-leak assertion via router + fake driver + history truncation to last 3 user prompts.
        $fake = new ArrayFakeAiDriver;
        Tabula::extendAiDriver('fake', static fn (): TableAiDriver => $fake);
        $router = new TableAiIntentRouter($this->app->make(AiManager::class));
        $aiConfig = AiConfig::make()->driver('fake')->query(true)->intentRouting(true);
        $table = $this->makeTable($aiConfig);
        $request = Request::create('/orders');

        $router->route($table, $table->resolveConfig(), $aiConfig, $request, 'only pending', [
            'state' => ['filters' => ['status' => 'pending']],
            'ui_state' => ['density' => 'compact'],
            'history' => [
                ['prompt' => 'turn 1', 'applied_explanation' => 'secret model output 1', 'applied_patch' => ['filters' => ['a' => 1]]],
                ['prompt' => 'turn 2', 'applied_explanation' => 'secret model output 2'],
                ['prompt' => 'turn 3', 'applied_explanation' => 'secret model output 3'],
                ['prompt' => 'turn 4', 'applied_explanation' => 'secret model output 4'],
            ],
        ]);

        $recorded = $fake->lastIntentRouteRequest();
        $this->assertNotNull($recorded);
        $arr = $recorded->toArray();
        $this->assertArrayNotHasKey('columns', $arr);
        $this->assertArrayNotHasKey('state', $arr);
        $this->assertArrayNotHasKey('ui_state', $arr);
        $this->assertArrayNotHasKey('rows', $arr);
        $this->assertSame(['turn 2', 'turn 3', 'turn 4'], $recorded->history);

        // flushRequestCache() clears WeakMap so updated options / macros recompute cleanly.
        $caps1 = $router->capabilities($table, $table->resolveConfig(), $aiConfig, $request);
        $this->assertArrayHasKey('query', $caps1);
        TableAiIntentRouter::flushRequestCache($request);
        TableAiIntentRouter::flushRequestCache();
        $caps2 = $router->capabilities($table, $table->resolveConfig(), $aiConfig, $request);
        $this->assertSame($caps1, $caps2);
    }

    public function test_gemini_ai_driver_route_intent_sends_compact_schema_and_falls_back_on_schema_explosion(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'error' => [
                        'code' => 400,
                        'message' => 'Constraint produces too many states.',
                        'status' => 'INVALID_ARGUMENT',
                    ],
                ], 400)
                ->push([
                    'modelVersion' => 'gemini-3.5-flash-lite',
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'capabilities' => [
                                        ['capability' => 'conditional_formatting', 'confidence' => 0.94, 'reason' => 'Highlight requested'],
                                    ],
                                    'reason' => 'Visual highlight requested.',
                                    'alternatives' => ['query'],
                                    'ambiguities' => [],
                                ], JSON_THROW_ON_ERROR),
                            ]],
                        ],
                    ]],
                    'usageMetadata' => [
                        'promptTokenCount' => 110,
                        'candidatesTokenCount' => 28,
                        'totalTokenCount' => 138,
                    ],
                ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'test-key');
        $routeReq = new AiIntentRouteRequest(
            tableName: 'orders',
            prompt: 'Highlight pending orders',
            capabilities: [
                ['key' => 'conditional_formatting', 'hint' => 'highlight'],
                ['key' => 'query', 'hint' => 'filter'],
            ],
        );

        $response = $driver->routeIntent($routeReq);

        $this->assertSame('conditional_formatting', $response->capabilities[0]['capability']);
        $this->assertSame(0.94, $response->capabilities[0]['confidence']);
        $this->assertSame('Visual highlight requested.', $response->reason);
        $this->assertSame(['query'], $response->alternatives);
        $this->assertSame(138, $response->usage?->totalTokens);

        Http::assertSentCount(2);
        Http::assertSent(static function (HttpClientRequest $httpRequest): bool {
            $body = $httpRequest->data();

            return ($body['generationConfig']['maxOutputTokens'] ?? null) === 256
                && str_contains((string) ($body['systemInstruction']['parts'][0]['text'] ?? ''), 'intent router');
        });
    }

    private function makeTable(AiConfig $aiConfig, bool $allowConditionalFormatting = false): AbstractTable
    {
        return new class($aiConfig, $allowConditionalFormatting) extends AbstractTable
        {
            public function __construct(
                private readonly AiConfig $aiConfig,
                private readonly bool $allowConditionalFormatting,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                if ($this->allowConditionalFormatting) {
                    $config->allowConditionalFormatting(true);
                }

                $config->ai($this->aiConfig);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status')->sortable(),
                    MoneyColumn::make('amount_cents')->inCents(true)->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }
        };
    }
}
