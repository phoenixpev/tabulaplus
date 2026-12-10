<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\Ai\AiManager;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Ai\DTO\AiActionDescriptor;
use Tabula\Ai\DTO\AiActionRequest;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiApprovalTriageRequest;
use Tabula\Ai\DTO\AiApprovalTriageSnapshot;
use Tabula\Ai\DTO\AiBatchEditRequest;
use Tabula\Ai\DTO\AiColumnDistribution;
use Tabula\Ai\DTO\AiDiagnosticIntentRequest;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Ai\DTO\AiEditableColumnDescriptor;
use Tabula\Ai\DTO\AiFormattingRequest;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Ai\DTO\AiFormulaRequest;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiQuickCreateRequest;
use Tabula\Ai\DTO\AiQuickCreateSchema;
use Tabula\Ai\DTO\AiSavedViewContext;
use Tabula\Ai\DTO\AiSavedViewRequest;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiSimulationDimension;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiWhatIfCatalog;
use Tabula\Ai\DTO\AiWhatIfSimulationRequest;
use Tabula\Contracts\TableAiDriver;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class GeminiAiDriverTest extends TestCase
{
    public function test_config_remains_opt_in_and_defines_gemini_defaults(): void
    {
        $this->assertSame('null', config('tabula.ai.driver'));
        $this->assertFalse(config('tabula.ai.expose_error_details'));

        $gemini = config('tabula.ai.drivers.gemini');
        $this->assertIsArray($gemini);
        $this->assertArrayHasKey('api_key', $gemini);
        $this->assertSame('gemini-3.5-flash-lite', $gemini['model']);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta', $gemini['base_url']);
        $this->assertArrayHasKey('name', $gemini);
        $this->assertArrayHasKey('project_name', $gemini);
        $this->assertArrayHasKey('project_number', $gemini);
        $this->assertSame(20, $gemini['timeout_seconds']);
        $this->assertSame(5, $gemini['connect_timeout_seconds']);
        $this->assertSame(0.1, $gemini['temperature']);
        $this->assertSame(2048, $gemini['max_output_tokens']);
    }

    public function test_ai_manager_resolves_gemini_driver_and_respects_custom_precedence(): void
    {
        config()->set('tabula.ai.drivers.gemini.api_key', '');

        /** @var AiManager $manager */
        $manager = $this->app->make(AiManager::class);
        $driver = $manager->driver('gemini');

        $this->assertInstanceOf(GeminiAiDriver::class, $driver);

        $customClassDriver = new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse([], 'custom');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('custom', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        };

        $this->app->instance($customClassDriver::class, $customClassDriver);
        config()->set('tabula.ai.drivers.gemini.driver', $customClassDriver::class);
        $this->assertSame($customClassDriver, $manager->driver('gemini'));

        $extendedDriver = clone $customClassDriver;
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $extendedDriver);
        $this->assertSame($extendedDriver, $manager->driver('gemini'));

        // Empty model/base_url strings fall back to defaults and invalid driver class is rejected.
        config()->set('tabula.ai.drivers.gemini.model', '');
        config()->set('tabula.ai.drivers.gemini.base_url', '');
        config()->set('tabula.ai.drivers.gemini.driver', null);
        $fallbackDriver = $manager->createGeminiDriver();
        $this->assertInstanceOf(GeminiAiDriver::class, $fallbackDriver);

        try {
            $fallbackDriver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiDriverUnavailableException when api_key is blank.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
        }
    }

    public function test_ai_manager_rejects_non_contract_gemini_class_override(): void
    {
        /** @var AiManager $manager */
        $manager = $this->app->make(AiManager::class);
        config()->set('tabula.ai.drivers.gemini.driver', \stdClass::class);

        $this->expectException(InvalidArgumentException::class);
        $manager->driver('gemini');
    }

    public function test_preflight_validation_rejects_blank_key_unsafe_urls_and_path_traversal_models(): void
    {
        Http::fake();

        $queryRequest = $this->makeQueryRequest();
        $summaryRequest = $this->makeSummaryRequest();
        $importRequest = $this->makeImportRequest();

        foreach ([
            fn () => (new GeminiAiDriver(apiKey: '   '))->translateQuery($queryRequest),
            fn () => (new GeminiAiDriver(apiKey: ''))->summarizeAggregates($summaryRequest),
            fn () => (new GeminiAiDriver(apiKey: "\t\n"))->suggestImportMapping($importRequest),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected AiDriverUnavailableException for blank API key.');
            } catch (AiDriverUnavailableException $e) {
                $this->assertSame('gemini', $e->driver);
                $this->assertSame('gemini', $e->provider);
                $this->assertSame('gemini-3.5-flash-lite', $e->model);
                $this->assertSame('missing_api_key', $e->reason);
                $this->assertSame('Gemini (gemini-3.5-flash-lite) is unavailable: GEMINI_API_KEY is not configured.', $e->getMessage());
            }
        }

        foreach ([
            'http://generativelanguage.googleapis.com/v1beta',
            'ftp://generativelanguage.googleapis.com/v1beta',
            'not-a-url',
            'https://user:pass@generativelanguage.googleapis.com/v1beta',
            'https://generativelanguage.googleapis.com/v1beta?key=leak',
            'https://generativelanguage.googleapis.com/v1beta#frag',
            '',
        ] as $badBaseUrl) {
            try {
                (new GeminiAiDriver(apiKey: 'test-secret-key', baseUrl: $badBaseUrl))->translateQuery($queryRequest);
                $this->fail("Expected InvalidArgumentException for baseUrl [{$badBaseUrl}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            '../evil',
            'gemini..flash',
            'models/gemini-3.5-flash-lite',
            'gemini-3.5-flash-lite?key=123',
            '.hidden-model',
            '',
        ] as $badModel) {
            try {
                (new GeminiAiDriver(apiKey: 'test-secret-key', model: $badModel))->translateQuery($queryRequest);
                $this->fail("Expected InvalidArgumentException for model [{$badModel}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNothingSent();
    }

    public function test_translate_query_sends_header_auth_structured_schema_and_parses_usage(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Thinking about filters...'],
                                [
                                    'text' => json_encode([
                                        'proposed_state' => [
                                            'filters' => ['status' => 'paid'],
                                            'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                                        ],
                                        'explanation' => 'Filtered paid orders sorted by amount.',
                                        'confidence' => 0.92,
                                        'ambiguities' => [],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 110,
                    'candidatesTokenCount' => 42,
                    'totalTokenCount' => 152,
                ],
                'modelVersion' => 'gemini-3.5-flash-lite-001',
            ], 200),
        ]);

        $driver = new GeminiAiDriver(
            apiKey: 'secret-test-key-xyz',
            model: 'gemini-3.5-flash-lite',
            baseUrl: 'https://generativelanguage.googleapis.com/v1beta/',
            name: "tabula\napp",
            projectName: 'analytics',
            projectNumber: '987654321',
            temperature: 0.2,
            maxOutputTokens: 2048,
        );

        $request = $this->makeQueryRequest();
        $response = $driver->translateQuery($request);

        $this->assertSame(['filters' => ['status' => 'paid'], 'sort' => [['column' => 'amount_cents', 'direction' => 'desc']]], $response->proposedState);
        $this->assertSame('Filtered paid orders sorted by amount.', $response->explanation);
        $this->assertSame(0.92, $response->confidence);
        $this->assertSame([], $response->ambiguities);
        $this->assertNotNull($response->usage);
        $this->assertSame(110, $response->usage->inputTokens);
        $this->assertSame(42, $response->usage->outputTokens);
        $this->assertSame(152, $response->usage->totalTokens);
        $this->assertSame('gemini-3.5-flash-lite-001', $response->model);

        Http::assertSent(function (HttpClientRequest $sent): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $schema = $data['generationConfig']['responseJsonSchema'] ?? null;

            $this->assertTrue($sent->method() === 'POST');
            $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', $sent->url());
            $this->assertStringNotContainsString('key=', $sent->url());
            $this->assertTrue($sent->hasHeader('x-goog-api-key', 'secret-test-key-xyz'));
            $this->assertTrue($sent->hasHeader('X-Tabula-Gemini-Name', 'tabulaapp'));
            $this->assertTrue($sent->hasHeader('X-Tabula-Gemini-Project-Name', 'analytics'));
            $this->assertTrue($sent->hasHeader('X-Tabula-Gemini-Project-Number', '987654321'));
            $this->assertSame('user', $data['contents'][0]['role'] ?? null);
            $this->assertStringContainsString('orders', $systemText);
            $this->assertStringNotContainsString('Show paid orders', $systemText);
            $this->assertStringContainsString('Show paid orders', $userText);
            $this->assertSame(0.2, $data['generationConfig']['temperature'] ?? null);
            $this->assertSame(1024, $data['generationConfig']['maxOutputTokens'] ?? null);
            $this->assertSame('application/json', $data['generationConfig']['responseMimeType'] ?? null);
            $this->assertIsArray($schema);
            $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $schema['required'] ?? null);
            $this->assertSame(
                ['pending', 'paid', null],
                $schema['properties']['proposed_state']['properties']['filters']['properties']['status']['enum'] ?? null,
            );
            $this->assertSame(
                ['amount_cents'],
                $schema['properties']['proposed_state']['properties']['sort']['items']['properties']['column']['enum'] ?? null,
            );
            $this->assertSchemaHasNoPrunedKeywords($schema);

            return true;
        });
    }

    public function test_summarize_aggregates_sends_strict_schema_and_omits_optional_headers_when_unset(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'headline' => '12 orders totaling $540.00',
                                        'bullets' => ['Paid orders represent 75% of revenue.'],
                                        'anomalies' => [
                                            [
                                                'severity' => 'warning',
                                                'title' => 'Refund spike',
                                                'detail' => '3 orders refunded in the last 24h.',
                                                'metric' => '25%',
                                            ],
                                        ],
                                        'suggested_follow_ups' => ['Show refunded orders'],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 200,
                    'candidatesTokenCount' => 80,
                ],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(
            apiKey: 'secret-summary-key',
            maxOutputTokens: 512,
        );

        $request = $this->makeSummaryRequest(maxOutputTokens: 1024);
        $response = $driver->summarizeAggregates($request);

        $this->assertSame('12 orders totaling $540.00', $response->headline);
        $this->assertSame(['Paid orders represent 75% of revenue.'], $response->bullets);
        $this->assertCount(1, $response->anomalies);
        $this->assertSame('warning', $response->anomalies[0]['severity']);
        $this->assertSame('25%', $response->anomalies[0]['metric']);
        $this->assertSame(['Show refunded orders'], $response->suggestedFollowUps);
        $this->assertNotNull($response->usage);
        $this->assertSame(200, $response->usage->inputTokens);
        $this->assertSame(80, $response->usage->outputTokens);
        $this->assertSame(280, $response->usage->totalTokens);
        $this->assertSame('gemini-3.5-flash-lite', $response->model);

        Http::assertSent(function (HttpClientRequest $sent): bool {
            $data = $sent->data();
            $schema = $data['generationConfig']['responseJsonSchema'] ?? [];
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');

            return ! $sent->hasHeader('X-Tabula-Gemini-Name')
                && ! $sent->hasHeader('X-Tabula-Gemini-Project-Name')
                && ! $sent->hasHeader('X-Tabula-Gemini-Project-Number')
                && ($data['generationConfig']['maxOutputTokens'] ?? null) === 512
                && ($schema['$schema'] ?? null) === 'https://json-schema.org/draft/2020-12/schema'
                && ($schema['additionalProperties'] ?? null) === false
                && ($schema['required'] ?? null) === ['headline', 'bullets', 'anomalies', 'suggested_follow_ups']
                && ($schema['properties']['anomalies']['items']['properties']['severity']['enum'] ?? null) === ['info', 'warning', 'critical']
                && ($schema['properties']['anomalies']['items']['properties']['metric']['type'] ?? null) === ['string', 'null']
                && str_contains($systemText, '54000')
                && ! str_contains($systemText, 'Focus on refunds')
                && str_contains($userText, 'Focus on refunds')
                && ! str_contains($userText, 'sample_rows');
        });
    }

    public function test_suggest_import_mapping_constrains_schema_enums_and_separates_untrusted_csv_headers(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'suggestions' => [
                                            [
                                                'column_key' => 'order_number',
                                                'suggested_header' => 'Ord #',
                                                'confidence' => 0.96,
                                                'reason' => 'Matches order_number alias',
                                            ],
                                            [
                                                'column_key' => 'amount_cents',
                                                'suggested_header' => 'Total USD',
                                                'confidence' => 0.89,
                                                'reason' => 'Monetary column',
                                            ],
                                        ],
                                        'normalizations' => [
                                            [
                                                'column_key' => 'amount_cents',
                                                'header' => 'Total USD',
                                                'kind' => 'currency_strip',
                                                'description' => 'Strip currency symbols and convert dollars to cents.',
                                                'example_before' => '$12.50',
                                                'example_after' => '1250',
                                            ],
                                        ],
                                        'warnings' => ['Check decimal scaling for Total USD.'],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'modelVersion' => 'gemini-3.5-flash-lite-002',
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-import-key');
        $response = $driver->suggestImportMapping($this->makeImportRequest(withSamples: true));

        $this->assertCount(2, $response->suggestions);
        $this->assertSame('order_number', $response->suggestions[0]['column_key']);
        $this->assertSame('Ord #', $response->suggestions[0]['suggested_header']);
        $this->assertCount(1, $response->normalizations);
        $this->assertSame('currency_strip', $response->normalizations[0]['kind']);
        $this->assertSame(['Check decimal scaling for Total USD.'], $response->warnings);
        $this->assertNull($response->usage);
        $this->assertSame('gemini-3.5-flash-lite-002', $response->model);

        Http::assertSent(function (HttpClientRequest $sent): bool {
            $data = $sent->data();
            $schema = $data['generationConfig']['responseJsonSchema'] ?? [];
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');

            return ($schema['additionalProperties'] ?? null) === false
                && ($schema['required'] ?? null) === ['suggestions', 'normalizations', 'warnings']
                && ($schema['properties']['suggestions']['items']['properties']['column_key']['enum'] ?? null) === ['order_number', 'amount_cents']
                && ($schema['properties']['suggestions']['items']['properties']['suggested_header']['enum'] ?? null) === ['Ord #', 'Total USD', null]
                && ($schema['properties']['normalizations']['items']['properties']['header']['enum'] ?? null) === ['Ord #', 'Total USD']
                && ($schema['properties']['normalizations']['items']['properties']['kind']['enum'] ?? null) === [
                    'trim',
                    'lowercase',
                    'uppercase',
                    'date_format',
                    'currency_strip',
                    'boolean_map',
                    'enum_map',
                    'custom',
                ]
                && str_contains($systemText, 'order_number')
                && ! str_contains($systemText, 'Total USD')
                && str_contains($userText, 'Total USD')
                && str_contains($userText, '$12.50');
        });
    }

    public function test_http_429_throws_rate_limit_exception_with_retry_after_header(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['message' => 'Quota exceeded']], 429, ['Retry-After' => '45'])
            ->push(['error' => ['message' => 'Quota exceeded']], 429, ['Retry-After' => '0'])
            ->push(['error' => ['message' => 'Quota exceeded']], 429);

        $driver = new GeminiAiDriver(apiKey: 'secret-rate-key');
        $request = $this->makeQueryRequest();

        try {
            $driver->translateQuery($request);
            $this->fail('Expected AiRateLimitException for 429 with numeric Retry-After.');
        } catch (AiRateLimitException $e) {
            $this->assertSame(45, $e->retryAfter);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('rate_limited', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) rate limit exceeded. Please retry in 45s.', $e->getMessage());
        }

        try {
            $driver->translateQuery($request);
            $this->fail('Expected AiRateLimitException for 429 with Retry-After 0.');
        } catch (AiRateLimitException $e) {
            $this->assertSame(1, $e->retryAfter);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('rate_limited', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) rate limit exceeded. Please retry in 1s.', $e->getMessage());
        }

        try {
            $driver->translateQuery($request);
            $this->fail('Expected AiRateLimitException for 429 without Retry-After.');
        } catch (AiRateLimitException $e) {
            $this->assertSame(60, $e->retryAfter);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('rate_limited', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) rate limit exceeded. Please retry shortly.', $e->getMessage());
        }
    }

    public function test_transport_errors_scrub_all_secret_forms_and_drop_previous_exception(): void
    {
        $rawKey = 'my+secret/key=12345';
        $encodedKey = urlencode($rawKey);
        $rawEncodedKey = rawurlencode($rawKey);

        Http::fake([
            '*' => function () use ($rawKey, $encodedKey): never {
                throw new ConnectionException(
                    "Request failed for ?key={$encodedKey} with raw={$rawKey}, Bearer tok_abc.123, AIzaFakeGoogleKey9999, and sk-live-abcdef12345"
                );
            },
        ]);

        $driver = new GeminiAiDriver(apiKey: $rawKey);

        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException on transport failure.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('ai_driver_error', $e->errorCode);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('connection_failed', $e->reason);
            $this->assertSame('Could not connect to Gemini (gemini-3.5-flash-lite).', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertNotNull($e->detail);
            $this->assertStringNotContainsString($rawKey, $e->getMessage().$e->detail);
            $this->assertStringNotContainsString($encodedKey, $e->getMessage().$e->detail);
            $this->assertStringNotContainsString($rawEncodedKey, $e->getMessage().$e->detail);
            $this->assertStringNotContainsString('tok_abc.123', $e->getMessage().$e->detail);
            $this->assertStringNotContainsString('AIzaFakeGoogleKey9999', $e->getMessage().$e->detail);
            $this->assertStringNotContainsString('sk-live-abcdef12345', $e->getMessage().$e->detail);
            $this->assertStringContainsString('[REDACTED]', $e->detail);
        }
    }

    public function test_transport_timeout_is_classified_as_timeout_and_scrubs_secrets(): void
    {
        $rawKey = 'my+secret/timeout=key';

        Http::fake([
            '*' => function () use ($rawKey): never {
                throw new ConnectionException("cURL error 28: Operation timed out after 15000 ms for {$rawKey}");
            },
        ]);

        $timeoutDriver = new GeminiAiDriver(apiKey: $rawKey, timeoutSeconds: 15);

        try {
            $timeoutDriver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException on timeout.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('timeout', $e->reason);
            $this->assertSame('Could not reach Gemini (gemini-3.5-flash-lite): request timed out after 15s.', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertNotNull($e->detail);
            $this->assertStringNotContainsString($rawKey, $e->detail);
            $this->assertStringContainsString('[REDACTED]', $e->detail);
        }
    }

    public function test_non_2xx_http_errors_scrub_secrets_from_json_and_non_json_bodies(): void
    {
        $rawKey = 'my+secret/key=12345';

        Http::fakeSequence()
            ->push([
                'error' => [
                    'message' => "API key {$rawKey} invalid (AIzaAnotherFakeSecret12345, key=inlineSecretVal)",
                ],
            ], 401)
            ->push("Internal server error leaking {$rawKey}", 500);

        $driver = new GeminiAiDriver(apiKey: $rawKey);

        try {
            $driver->summarizeAggregates($this->makeSummaryRequest());
            $this->fail('Expected AiProposalException on HTTP 401.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('auth_failed', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) authentication failed: verify GEMINI_API_KEY and API permissions.', $e->getMessage());
            $this->assertNotNull($e->detail);
            $this->assertStringNotContainsString($rawKey, $e->getMessage().$e->detail);
            $this->assertStringNotContainsString('AIzaAnotherFakeSecret12345', $e->getMessage().$e->detail);
            $this->assertStringNotContainsString('inlineSecretVal', $e->getMessage().$e->detail);
            $this->assertStringContainsString('[REDACTED]', $e->detail);
        }

        try {
            $driver->suggestImportMapping($this->makeImportRequest());
            $this->fail('Expected AiProposalException on HTTP 500 non-JSON body.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('upstream_error', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) returned HTTP 500.', $e->getMessage());
            $this->assertNotNull($e->detail);
            $this->assertStringNotContainsString($rawKey, $e->getMessage().$e->detail);
            $this->assertStringContainsString('[REDACTED]', $e->detail);
        }
    }

    public function test_gemini_http_errors_classify_billing_auth_and_model_not_found(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['message' => 'Payment required']], 402)
            ->push(['error' => ['status' => 'FAILED_PRECONDITION', 'message' => 'Prepayment credits exhausted on project.']], 400)
            ->push([
                'error' => [
                    'status' => 'PERMISSION_DENIED',
                    'message' => 'Your project does not have billing enabled.',
                    'details' => [['reason' => 'BILLING_DISABLED']],
                ],
            ], 403)
            ->push([
                'error' => [
                    'status' => 'RESOURCE_EXHAUSTED',
                    'message' => 'Free tier limit exceeded.',
                ],
            ], 403)
            ->push([
                'error' => [
                    'status' => 'PERMISSION_DENIED',
                    'message' => 'Caller does not have permission for this resource.',
                ],
            ], 403)
            ->push([
                'error' => [
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'API key not valid. Please pass a valid API key.',
                    'details' => [['reason' => 'API_KEY_INVALID']],
                ],
            ], 400)
            ->push([
                'error' => [
                    'status' => 'NOT_FOUND',
                    'message' => 'models/gemini-custom-missing is not found for API version v1beta.',
                ],
            ], 404);

        $driver = new GeminiAiDriver(apiKey: 'secret-classify-key');

        for ($i = 0; $i < 4; $i++) {
            try {
                $driver->translateQuery($this->makeQueryRequest());
                $this->fail("Expected billing_depleted AiProposalException at index {$i}.");
            } catch (AiProposalException $e) {
                $this->assertSame(502, $e->httpStatus);
                $this->assertSame('gemini', $e->provider);
                $this->assertSame('gemini-3.5-flash-lite', $e->model);
                $this->assertSame('billing_depleted', $e->reason);
                $this->assertSame(
                    'Gemini (gemini-3.5-flash-lite) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.',
                    $e->getMessage(),
                );
            }
        }

        for ($i = 0; $i < 2; $i++) {
            try {
                $driver->translateQuery($this->makeQueryRequest());
                $this->fail("Expected auth_failed AiProposalException at index {$i}.");
            } catch (AiProposalException $e) {
                $this->assertSame(502, $e->httpStatus);
                $this->assertSame('gemini', $e->provider);
                $this->assertSame('gemini-3.5-flash-lite', $e->model);
                $this->assertSame('auth_failed', $e->reason);
                $this->assertSame(
                    'Gemini (gemini-3.5-flash-lite) authentication failed: verify GEMINI_API_KEY and API permissions.',
                    $e->getMessage(),
                );
            }
        }

        $missingModelDriver = new GeminiAiDriver(apiKey: 'secret-classify-key', model: 'gemini-custom-missing');

        try {
            $missingModelDriver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected model_not_found AiProposalException.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-custom-missing', $e->model);
            $this->assertSame('model_not_found', $e->reason);
            $this->assertSame(
                "Gemini model 'gemini-custom-missing' was not found or is not available for this API key.",
                $e->getMessage(),
            );
        }
    }

    public function test_null_driver_manager_and_exception_render_gate_details_and_scrub_tokens(): void
    {
        config()->set('app.debug', false);
        config()->set('tabula.ai.expose_error_details', false);

        try {
            (new NullAiDriver)->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiDriverUnavailableException from NullAiDriver.');
        } catch (AiDriverUnavailableException $e) {
            $payload = $e->render(HttpRequest::create('/orders/ai/query', 'POST'))->getData(true);
            $this->assertSame('null', $payload['provider']);
            $this->assertNull($payload['model']);
            $this->assertSame('unconfigured_driver', $payload['reason']);
            $this->assertSame("AI assistant is disabled: no AI driver is configured (active driver: 'null').", $payload['message']);
            $this->assertSame($payload['message'], $payload['error']);
            $this->assertArrayNotHasKey('detail', $payload);
        }

        /** @var AiManager $manager */
        $manager = $this->app->make(AiManager::class);

        try {
            $manager->driver('nonexistent');
            $this->fail('Expected AiDriverUnavailableException from AiManager.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame('nonexistent', $e->provider);
            $this->assertSame('unconfigured_driver', $e->reason);
            $this->assertSame("AI assistant is disabled: no AI driver is configured (active driver: 'nonexistent').", $e->getMessage());
        }

        $err = AiProposalException::driverError(
            message: 'Gemini (gemini-3.5-flash-lite) returned HTTP 502.',
            provider: 'gemini',
            model: 'gemini-3.5-flash-lite',
            reason: 'upstream_error',
            detail: 'Token ghp_abcdefghijkl123456 and xoxb-12345678-abc in /var/www/app.php:42 Stack trace: #0 /secret/file.php',
        );

        $hidden = $err->render(HttpRequest::create('/orders/ai/query', 'POST'))->getData(true);
        $this->assertArrayNotHasKey('detail', $hidden);

        config()->set('tabula.ai.expose_error_details', true);
        $exposed = $err->render(HttpRequest::create('/orders/ai/query', 'POST'))->getData(true);
        $this->assertArrayHasKey('detail', $exposed);
        $this->assertStringNotContainsString('ghp_abcdefghijkl123456', $exposed['detail']);
        $this->assertStringNotContainsString('xoxb-12345678-abc', $exposed['detail']);
        $this->assertStringNotContainsString('/var/www/app.php', $exposed['detail']);
        $this->assertStringNotContainsString('Stack trace', $exposed['detail']);
        $this->assertStringContainsString('[REDACTED]', $exposed['detail']);
        $this->assertStringContainsString('[path]', $exposed['detail']);
    }

    #[DataProvider('blockedFinishReasonsProvider')]
    public function test_blocked_finish_reasons_and_prompt_feedback_throw_driver_error(string $reason): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => $reason,
                        'content' => ['parts' => [['text' => '{"proposed_state":{},"explanation":"x","confidence":1,"ambiguities":[]}']]],
                    ],
                ],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-safety-key');

        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException for blocked finishReason.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('safety_blocked', $e->reason);
            $this->assertSame("Gemini (gemini-3.5-flash-lite) blocked the response ({$reason}).", $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockedFinishReasonsProvider(): array
    {
        return [
            'SAFETY' => ['SAFETY'],
            'RECITATION' => ['RECITATION'],
            'BLOCKLIST' => ['BLOCKLIST'],
            'PROHIBITED_CONTENT' => ['PROHIBITED_CONTENT'],
            'SPII' => ['SPII'],
            'IMAGE_SAFETY' => ['IMAGE_SAFETY'],
            'MALFORMED_FUNCTION_CALL' => ['MALFORMED_FUNCTION_CALL'],
        ];
    }

    #[DataProvider('malformedResponsesProvider')]
    public function test_malformed_empty_and_blocked_prompt_responses_throw_driver_error(array|string $body): void
    {
        Http::fake([
            '*' => Http::response($body, 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-malformed-key');

        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException for malformed Gemini response.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('ai_driver_error', $e->errorCode);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);

            if (is_array($body) && isset($body['promptFeedback']['blockReason'])) {
                $this->assertSame('safety_blocked', $e->reason);
                $this->assertSame('Gemini (gemini-3.5-flash-lite) blocked the prompt (SAFETY).', $e->getMessage());
            } else {
                $this->assertSame('invalid_response', $e->reason);
                $this->assertSame('Gemini (gemini-3.5-flash-lite) returned an invalid structured response.', $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>|string}>
     */
    public static function malformedResponsesProvider(): array
    {
        return [
            'prompt_feedback_block' => [[
                'promptFeedback' => ['blockReason' => 'SAFETY'],
                'candidates' => [],
            ]],
            'empty_candidates' => [[
                'candidates' => [],
            ]],
            'thought_only_parts' => [[
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['thought' => true, 'text' => '{"proposed_state":{}}']]],
                ]],
            ]],
            'invalid_json_text' => [[
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{not valid json']]],
                ]],
            ]],
            'json_list_instead_of_object' => [[
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '["a", "b"]']]],
                ]],
            ]],
            'missing_required_root_keys' => [[
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"proposed_state":{}}']]],
                ]],
            ]],
            'non_json_http_body' => ['plain text response'],
        ];
    }

    public function test_summarize_and_import_reject_missing_required_root_keys(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"headline":"Only headline"}']]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"suggestions":[]}']]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-root-key');

        try {
            $driver->summarizeAggregates($this->makeSummaryRequest());
            $this->fail('Expected AiProposalException for summary missing required root keys.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('invalid_response', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) returned an invalid structured response.', $e->getMessage());
        }

        try {
            $driver->suggestImportMapping($this->makeImportRequest());
            $this->fail('Expected AiProposalException for import assist missing required root keys.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('gemini-3.5-flash-lite', $e->model);
            $this->assertSame('invalid_response', $e->reason);
            $this->assertSame('Gemini (gemini-3.5-flash-lite) returned an invalid structured response.', $e->getMessage());
        }
    }

    public function test_sample_rows_and_empty_import_schemas_and_zero_max_tokens_fallback(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => json_encode([
                        'headline' => 'Summary with samples',
                        'bullets' => ['Bullet 1'],
                        'anomalies' => [],
                        'suggested_follow_ups' => [],
                    ], JSON_THROW_ON_ERROR)]]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => json_encode([
                        'suggestions' => [],
                        'normalizations' => [],
                        'warnings' => ['No headers supplied.'],
                    ], JSON_THROW_ON_ERROR)]]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-edge-key', maxOutputTokens: 1500);

        $summaryWithSamples = new AiSummaryRequest(
            tableName: 'orders',
            prompt: null,
            schema: $this->makeSchema(),
            activeState: [],
            aggregates: new AiAggregateSnapshot(1, false, false, [], [], [], []),
            sampleRows: [['order_number' => '[REDACTED]']],
            maxOutputTokens: 0,
        );

        $driver->summarizeAggregates($summaryWithSamples);

        $emptyImport = new AiImportAssistRequest(
            tableName: 'orders',
            headers: [],
            targetColumns: [],
            heuristicMapping: [],
            sampleValuesByHeader: [],
            locale: 'en',
            maxOutputTokens: 0,
        );

        $driver->suggestImportMapping($emptyImport);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $summaryData = $recorded[0][0]->data();
        $this->assertSame(1500, $summaryData['generationConfig']['maxOutputTokens'] ?? null);
        $this->assertStringNotContainsString('[REDACTED]', (string) ($summaryData['systemInstruction']['parts'][0]['text'] ?? ''));
        $this->assertStringContainsString('sample_rows', (string) ($summaryData['contents'][0]['parts'][0]['text'] ?? ''));

        $importSchema = $recorded[1][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertArrayNotHasKey('enum', $importSchema['properties']['suggestions']['items']['properties']['column_key'] ?? []);
        $this->assertArrayNotHasKey('enum', $importSchema['properties']['suggestions']['items']['properties']['suggested_header'] ?? []);
        $this->assertArrayNotHasKey('enum', $importSchema['properties']['normalizations']['items']['properties']['header'] ?? []);
    }

    public function test_translate_query_normalizes_empty_current_state_filters_and_sends_accuracy_rules(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filtered paid orders.',
                            'proposed_state' => [
                                'filters' => ['status' => 'paid'],
                            ],
                            'confidence' => 0.95,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-normalization-key');

        $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Show paid orders',
            schema: $this->makeSchema(),
            currentState: [
                'filters' => [],
                'sort' => [],
                'filter_presets' => [],
                'mode' => 'table',
                'per_page' => 25,
            ],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Show pending orders',
            schema: $this->makeSchema(),
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $firstData = $recorded[0][0]->data();
        $firstSystem = (string) ($firstData['systemInstruction']['parts'][0]['text'] ?? '');
        $firstUser = (string) ($firstData['contents'][0]['parts'][0]['text'] ?? '');
        $schema = $firstData['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $schema['required'] ?? null);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], array_keys($schema['properties'] ?? []));

        $this->assertStringContainsString('"filters":{}', $firstUser);
        $this->assertStringNotContainsString('"filters":[]', $firstUser);
        $this->assertStringContainsString('"sort":[]', $firstUser);
        $this->assertStringContainsString('"filter_presets":[]', $firstUser);

        $this->assertStringContainsString('proposed_state.filters', $firstSystem);
        $this->assertStringContainsString('proposed_state.sort', $firstSystem);
        $this->assertStringContainsString('proposed_state.tab', $firstSystem);
        $this->assertStringContainsString('proposed_state.group_by', $firstSystem);
        $this->assertStringContainsString('proposed_state.search', $firstSystem);
        $this->assertStringNotContainsString('5. Row comparison', $firstSystem);
        $this->assertStringContainsString('do NOT copy unchanged mode or per_page from current_state', $firstSystem);
        $this->assertStringContainsString('"USD"', $firstSystem);
        $this->assertStringContainsString('{"min": 500, "max": null}', $firstSystem);
        $this->assertStringContainsString('{"preset": "last_30_days"}', $firstSystem);
        $this->assertStringContainsString('{"from": "YYYY-MM-DD", "to": "YYYY-MM-DD"}', $firstSystem);
        $this->assertStringContainsString('[{"column": "<sortable_column>", "direction": "asc"|"desc"}]', $firstSystem);

        $secondUser = (string) ($recorded[1][0]->data()['contents'][0]['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('"current_state":{}', $secondUser);
        $this->assertStringNotContainsString('"current_state":[]', $secondUser);
    }

    public function test_translate_query_supports_row_pinning_instructions_and_maps_proposed_row_pinning(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Pinning top 3 paid orders.',
                            'proposed_state' => new \stdClass,
                            'row_pinning' => [
                                'unpin' => false,
                                'position' => 'top',
                                'limit' => 3,
                                'filter_state' => ['status' => 'paid'],
                                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                            ],
                            'confidence' => 0.96,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-pin-key');
        $pinSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash_pin',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-08',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
            ],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 2,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
            ],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25, 50],
            systemContext: null,
            pinRowsEnabled: true,
            maxPinRows: 5,
            queryEnabled: false,
        );

        $response = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Pin top 3 paid orders to top',
            schema: $pinSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            pinnedTopCount: 2,
            pinnedBottomCount: 1,
        ));

        $this->assertSame([], $response->proposedState);
        $this->assertIsArray($response->proposedRowPinning);
        $this->assertSame('top', $response->proposedRowPinning['position']);
        $this->assertSame(3, $response->proposedRowPinning['limit']);

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);
        $sentData = $recorded[0][0]->data();
        $systemText = (string) ($sentData['systemInstruction']['parts'][0]['text'] ?? '');
        $userText = (string) ($sentData['contents'][0]['parts'][0]['text'] ?? '');
        $sentSchema = $sentData['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertStringContainsString('Row pinning (row_pinning)', $systemText);
        $this->assertStringContainsString('"pinned_counts":{"top":2,"bottom":1}', $userText);
        $this->assertStringNotContainsString('tb1_', $userText);
        $this->assertArrayHasKey('row_pinning', $sentSchema['properties'] ?? []);
        $this->assertSame(['explanation', 'proposed_state', 'row_pinning', 'confidence', 'ambiguities'], $sentSchema['required'] ?? null);
    }

    public function test_translate_query_emits_compare_rows_rule_guidance_only_when_enabled(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Compare the top 3 orders.',
                            'proposed_state' => [],
                            'compare_rows' => [
                                'filter_state' => ['status' => 'paid'],
                                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                                'limit' => 3,
                                'highlight_differences_only' => true,
                                'focus_columns' => ['order_number', 'amount_cents'],
                            ],
                            'confidence' => 0.92,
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
                            'explanation' => 'Filtered paid orders normally.',
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'compare_rows' => null,
                            'confidence' => 0.9,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-compare-key');
        $compareSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash_compare',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-08',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
                ['key' => 'notes', 'label' => 'Notes', 'type' => 'text'],
            ],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 2,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
            ],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25, 50],
            systemContext: null,
            queryEnabled: true,
            compareRowsEnabled: true,
            compareRowsMin: 2,
            compareRowsMax: 5,
            compareColumns: ['order_number', 'amount_cents'],
            compareDefaultHighlightDifferencesOnly: false,
        );

        $response = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Compare the 3 largest paid orders and highlight differences',
            schema: $compareSchema,
            currentState: ['per_page' => 25],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        $nullCompareResponse = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Show paid orders',
            schema: $compareSchema,
            currentState: ['per_page' => 25],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        $this->assertSame([], $response->proposedState);
        $this->assertIsArray($response->proposedCompareRows);
        $this->assertSame(3, $response->proposedCompareRows['limit']);
        $this->assertTrue($response->proposedCompareRows['highlight_differences_only']);
        $this->assertSame(['order_number', 'amount_cents'], $response->proposedCompareRows['focus_columns']);
        $this->assertNull($nullCompareResponse->proposedCompareRows);
        $this->assertSame(['status' => 'paid'], $nullCompareResponse->proposedState['filters'] ?? null);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $payload = $recorded[0][0]->data();
        $systemText = (string) ($payload['systemInstruction']['parts'][0]['text'] ?? '');
        $responseSchema = $payload['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertStringContainsString('5. Row comparison (`compare_rows`): Populate `compare_rows` ONLY when', $systemText);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities', 'compare_rows'], $responseSchema['required'] ?? null);
        $compareProps = $responseSchema['properties']['compare_rows']['properties'] ?? [];
        $this->assertSame('integer', $compareProps['limit']['type'] ?? null);
        $this->assertArrayNotHasKey('minimum', $compareProps['limit'] ?? []);
        $this->assertArrayNotHasKey('maximum', $compareProps['limit'] ?? []);
        $this->assertSame(['type' => 'object'], $compareProps['filter_state'] ?? null);
        $this->assertSame(['type' => 'array'], $compareProps['sort'] ?? null);
        $this->assertSame(['order_number', 'amount_cents'], $compareProps['focus_columns']['items']['enum'] ?? null);
        $this->assertArrayHasKey('search_terms', $compareProps);
    }

    public function test_translate_query_supports_simultaneous_pin_and_compare_and_excludes_row_pinning_in_compare_only_mode(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filter paid, pin top 2, and compare top 3.',
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'row_pinning' => [
                                'unpin' => false,
                                'position' => 'top',
                                'limit' => 2,
                                'filter_state' => ['status' => 'paid'],
                            ],
                            'compare_rows' => [
                                'filter_state' => ['status' => 'paid'],
                                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                                'limit' => 3,
                                'highlight_differences_only' => false,
                            ],
                            'confidence' => 0.94,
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
                            'explanation' => 'Compare 2 paid orders.',
                            'proposed_state' => new \stdClass,
                            'compare_rows' => [
                                'filter_state' => ['status' => 'paid'],
                                'limit' => 2,
                                'highlight_differences_only' => true,
                            ],
                            'confidence' => 0.91,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-both-key');

        $bothSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash_both',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-08',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
            ],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 2,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
            ],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25, 50],
            systemContext: null,
            pinRowsEnabled: true,
            maxPinRows: 5,
            queryEnabled: true,
            compareRowsEnabled: true,
            compareRowsMin: 2,
            compareRowsMax: 4,
            compareColumns: ['order_number', 'amount_cents'],
            compareDefaultHighlightDifferencesOnly: false,
        );

        $bothResponse = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Filter paid, pin top 2, and compare 3',
            schema: $bothSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            pinnedTopCount: 1,
            pinnedBottomCount: 0,
        ));

        $this->assertSame(['filters' => ['status' => 'paid']], $bothResponse->proposedState);
        $this->assertIsArray($bothResponse->proposedRowPinning);
        $this->assertSame('top', $bothResponse->proposedRowPinning['position']);
        $this->assertIsArray($bothResponse->proposedCompareRows);
        $this->assertSame(3, $bothResponse->proposedCompareRows['limit']);

        $compareOnlySchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash_compare_only',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-08',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
            ],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 2,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25, 50],
            systemContext: null,
            pinRowsEnabled: false,
            maxPinRows: 0,
            queryEnabled: false,
            compareRowsEnabled: true,
            compareRowsMin: 2,
            compareRowsMax: 4,
            compareColumns: ['order_number', 'amount_cents'],
            compareDefaultHighlightDifferencesOnly: false,
        );

        $compareOnlyResponse = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Compare 2 orders',
            schema: $compareOnlySchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
            pinnedTopCount: 2,
            pinnedBottomCount: 1,
        ));

        $this->assertSame([], $compareOnlyResponse->proposedState);
        $this->assertNull($compareOnlyResponse->proposedRowPinning);
        $this->assertIsArray($compareOnlyResponse->proposedCompareRows);
        $this->assertSame(2, $compareOnlyResponse->proposedCompareRows['limit']);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $bothPayload = $recorded[0][0]->data();
        $bothSystem = (string) ($bothPayload['systemInstruction']['parts'][0]['text'] ?? '');
        $bothUser = (string) ($bothPayload['contents'][0]['parts'][0]['text'] ?? '');
        $bothJsonSchema = $bothPayload['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertStringContainsString('5. Row pinning (row_pinning):', $bothSystem);
        $this->assertStringContainsString('6. Row comparison (`compare_rows`):', $bothSystem);
        $this->assertStringContainsString('"pinned_counts":{"top":1,"bottom":0}', $bothUser);
        $this->assertArrayHasKey('row_pinning', $bothJsonSchema['properties'] ?? []);
        $this->assertArrayHasKey('compare_rows', $bothJsonSchema['properties'] ?? []);

        $compareOnlyPayload = $recorded[1][0]->data();
        $compareOnlySystem = (string) ($compareOnlyPayload['systemInstruction']['parts'][0]['text'] ?? '');
        $compareOnlyUser = (string) ($compareOnlyPayload['contents'][0]['parts'][0]['text'] ?? '');
        $compareOnlyJsonSchema = $compareOnlyPayload['generationConfig']['responseJsonSchema'] ?? [];

        $this->assertStringContainsString('5. Row comparison (`compare_rows`):', $compareOnlySystem);
        $this->assertStringNotContainsString('Row pinning', $compareOnlySystem);
        $this->assertStringNotContainsString('row_pinning', $compareOnlySystem);
        $this->assertStringNotContainsString('pinned_counts', $compareOnlyUser);
        $this->assertArrayNotHasKey('row_pinning', $compareOnlyJsonSchema['properties'] ?? []);
        $this->assertArrayHasKey('compare_rows', $compareOnlyJsonSchema['properties'] ?? []);
    }

    public function test_propose_saved_view_sends_structured_schema_and_parses_response(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'operation' => 'create',
                                        'target_view_id' => null,
                                        'name' => 'Q4 Paid Orders',
                                        'group' => 'Finance',
                                        'is_shared' => true,
                                        'is_default' => false,
                                        'is_pinned' => true,
                                        'state_patch' => [
                                            'filters' => ['status' => 'paid'],
                                            'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                                            'per_page' => 25,
                                        ],
                                        'ui_patch' => [
                                            'columns' => [
                                                'visible' => ['order_number', 'amount_cents'],
                                                'pinned' => ['left' => ['order_number'], 'right' => []],
                                            ],
                                            'columns_mode' => 'only',
                                        ],
                                        'explanation' => 'Creates Q4 Paid Orders view in Finance.',
                                        'confidence' => 0.96,
                                        'ambiguities' => [],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 150,
                    'candidatesTokenCount' => 65,
                    'totalTokenCount' => 215,
                ],
                'modelVersion' => 'gemini-3.5-flash-lite-002',
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-saved-view-key');
        $request = $this->makeSavedViewRequest();
        $response = $driver->proposeSavedView($request);

        $this->assertSame('create', $response->operation);
        $this->assertNull($response->targetViewId);
        $this->assertSame('Q4 Paid Orders', $response->name);
        $this->assertSame('Finance', $response->group);
        $this->assertTrue($response->isShared);
        $this->assertFalse($response->isDefault);
        $this->assertTrue($response->isPinned);
        $this->assertNull($response->isLocked);
        $this->assertSame(['filters' => ['status' => 'paid'], 'sort' => [['column' => 'amount_cents', 'direction' => 'desc']], 'per_page' => 25], $response->statePatch);
        $this->assertSame(['columns' => ['visible' => ['order_number', 'amount_cents'], 'pinned' => ['left' => ['order_number'], 'right' => []]], 'columns_mode' => 'only'], $response->uiPatch);
        $this->assertSame(0.96, $response->confidence);
        $this->assertSame(215, $response->usage?->totalTokens);
        $this->assertSame('gemini-3.5-flash-lite-002', $response->model);

        Http::assertSent(function (HttpClientRequest $sent): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $schema = $data['generationConfig']['responseJsonSchema'] ?? null;

            $this->assertTrue($sent->hasHeader('x-goog-api-key', 'secret-saved-view-key'));
            $this->assertStringContainsString('view_context', $systemText);
            $this->assertStringNotContainsString('Save Q4 Paid Orders', $systemText);
            $this->assertStringContainsString('Save Q4 Paid Orders', $userText);
            $this->assertIsArray($schema);
            $this->assertSame(['create', 'update'], $schema['properties']['operation']['enum'] ?? null);
            $this->assertSame(['string', 'null'], $schema['properties']['target_view_id']['type'] ?? null);
            $this->assertArrayHasKey('state_patch', $schema['properties'] ?? []);

            $columnProps = $schema['properties']['ui_patch']['properties']['columns']['properties'] ?? [];
            $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $columnProps['visible'] ?? null);
            $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $columnProps['order'] ?? null);
            $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $columnProps['pinned']['properties']['left'] ?? null);
            $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $columnProps['pinned']['properties']['right'] ?? null);
            $this->assertSame(
                ['type' => 'object', 'additionalProperties' => ['type' => ['number', 'null']]],
                $columnProps['widths'] ?? null,
            );
            $this->assertSchemaHasNoPrunedKeywords($schema);

            return true;
        });
    }

    public function test_propose_saved_view_rejects_blank_key_and_malformed_structured_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"operation":"delete","state_patch":{}}']]],
                ]],
            ], 200),
        ]);

        try {
            (new GeminiAiDriver(apiKey: '  '))->proposeSavedView($this->makeSavedViewRequest());
            $this->fail('Expected AiDriverUnavailableException for blank API key.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame('missing_api_key', $e->reason);
        }

        try {
            (new GeminiAiDriver(apiKey: 'secret-sv-key'))->proposeSavedView($this->makeSavedViewRequest());
            $this->fail('Expected AiProposalException for invalid saved view structured response.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('invalid_response', $e->reason);
        }
    }

    public function test_investigate_outliers_reuses_proposed_state_schema_separates_untrusted_prompt_and_handles_errors(): void
    {
        Http::fakeSequence()
            ->push([
                'modelVersion' => 'gemini-3.5-flash-lite-001',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'status' => 'findings',
                            'summary' => 'Detected extreme high-value orders.',
                            'cards' => [
                                [
                                    'category' => 'numeric_outlier',
                                    'severity' => 'warning',
                                    'title' => 'High amount outliers',
                                    'explanation' => '3 orders exceed the upper Tukey fence.',
                                    'column_keys' => ['amount_cents'],
                                    'metric_badge' => '> $500 · 3 rows',
                                    'estimated_row_count' => 3,
                                    'confidence' => 0.92,
                                    'patch' => [
                                        'filters' => ['status' => 'paid'],
                                        'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                                    ],
                                ],
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 310,
                    'candidatesTokenCount' => 110,
                    'totalTokenCount' => 420,
                ],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['status' => 'findings', 'summary' => 'Missing cards array'], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200);

        // Blank API key rejects preflight before any HTTP calls
        try {
            (new GeminiAiDriver(apiKey: '  '))->investigateOutliers($this->makeOutlierRequest());
            $this->fail('Expected AiDriverUnavailableException on blank key.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame('missing_api_key', $e->reason);
        }
        Http::assertNothingSent();

        $driver = new GeminiAiDriver(apiKey: 'test-outlier-key');
        $response = $driver->investigateOutliers($this->makeOutlierRequest());

        $this->assertSame('findings', $response->status);
        $this->assertSame('Detected extreme high-value orders.', $response->summary);
        $this->assertCount(1, $response->cards);
        $this->assertSame('gemini-3.5-flash-lite-001', $response->model);
        $this->assertSame(420, $response->usage?->totalTokens);

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);
        $sent = $recorded[0][0]->data();

        $systemText = (string) ($sent['systemInstruction']['parts'][0]['text'] ?? '');
        $userText = (string) ($sent['contents'][0]['parts'][0]['text'] ?? '');

        $this->assertStringContainsString('distribution_profile', $systemText);
        $this->assertStringContainsString('filter_meta.filter_multiplier', $systemText);
        $this->assertStringNotContainsString('Find suspicious spikes', $systemText);
        $this->assertStringContainsString('Find suspicious spikes', $userText);

        $schema = $sent['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSame(['status', 'summary', 'cards'], $schema['required'] ?? null);
        $this->assertArrayNotHasKey('maxItems', $schema['properties']['cards'] ?? []);
        $cardSchema = $schema['properties']['cards']['items'] ?? [];
        $this->assertSame('object', $cardSchema['properties']['patch']['type'] ?? null);
        $this->assertArrayNotHasKey('properties', $cardSchema['properties']['patch'] ?? []);
        $this->assertSame(['order_number', 'amount_cents'], $cardSchema['properties']['column_keys']['items']['enum'] ?? null);
        $this->assertSchemaHasNoPrunedKeywords($schema);

        // Invalid structured response throws 502 AiProposalException
        $this->expectException(AiProposalException::class);
        $driver->investigateOutliers($this->makeOutlierRequest());
    }

    public function test_extract_usage_parses_thought_and_cached_tokens_and_includes_thoughts_in_total_fallback(): void
    {
        Http::fakeSequence()
            ->push([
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
                'usageMetadata' => [
                    'promptTokenCount' => 150,
                    'candidatesTokenCount' => 40,
                    'thoughtsTokenCount' => 60,
                    'cachedContentTokenCount' => 80,
                    'totalTokenCount' => 250,
                ],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'proposed_state' => ['filters' => ['status' => 'pending']],
                            'explanation' => 'Pending orders.',
                            'confidence' => 0.85,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 100,
                    'candidatesTokenCount' => 30,
                    'thoughtsTokenCount' => 20,
                    'cachedContentTokenCount' => 50,
                ],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-usage-key');

        $first = $driver->translateQuery($this->makeQueryRequest());
        $this->assertNotNull($first->usage);
        $this->assertSame(150, $first->usage->inputTokens);
        $this->assertSame(40, $first->usage->outputTokens);
        $this->assertSame(60, $first->usage->thoughtTokens);
        $this->assertSame(80, $first->usage->cachedTokens);
        $this->assertSame(250, $first->usage->totalTokens);

        $second = $driver->translateQuery($this->makeQueryRequest());
        $this->assertNotNull($second->usage);
        $this->assertSame(100, $second->usage->inputTokens);
        $this->assertSame(30, $second->usage->outputTokens);
        $this->assertSame(20, $second->usage->thoughtTokens);
        $this->assertSame(50, $second->usage->cachedTokens);
        $this->assertSame(150, $second->usage->totalTokens);
    }

    public function test_full_showcase_query_schema_eliminates_fsm_bloat_duplication_and_preserves_empty_objects(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filtered pending orders.',
                            'proposed_state' => ['filters' => ['status' => 'pending']],
                            'response_locale' => 'en',
                            'confidence' => 0.95,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $showcaseSchema = new AiTableSchema(
            tableName: 'ai_assistant_showcase',
            schemaHash: 'showcase_full_hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 200,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text', 'toggleable' => false],
                ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text', 'toggleable' => true],
                ['key' => 'category', 'label' => 'Category', 'type' => 'enum', 'toggleable' => true],
                ['key' => 'status', 'label' => 'Status', 'type' => 'enum', 'toggleable' => true],
                ['key' => 'currency', 'label' => 'Currency', 'type' => 'text', 'toggleable' => true],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money', 'toggleable' => true],
                ['key' => 'items_count', 'label' => 'Items', 'type' => 'number', 'toggleable' => true],
                ['key' => 'notes', 'label' => 'Notes', 'type' => 'text', 'toggleable' => true],
                ['key' => 'ordered_at', 'label' => 'Ordered', 'type' => 'date', 'toggleable' => true],
                ['key' => 'shipped_at', 'label' => 'Shipped', 'type' => 'date', 'toggleable' => true],
            ],
            sortableColumns: ['order_number', 'category', 'status', 'currency', 'amount_cents', 'items_count', 'ordered_at'],
            maxSortColumns: 3,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'processing', 'label' => 'Processing'],
                        ['value' => 'completed', 'label' => 'Completed'],
                        ['value' => 'cancelled', 'label' => 'Cancelled'],
                    ],
                ],
                [
                    'key' => 'category',
                    'label' => 'Category',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'electronics', 'label' => 'Electronics'],
                        ['value' => 'software', 'label' => 'Software'],
                        ['value' => 'furniture', 'label' => 'Furniture'],
                        ['value' => 'services', 'label' => 'Services'],
                    ],
                ],
                [
                    'key' => 'currency',
                    'label' => 'Currency',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'USD', 'label' => 'USD'],
                        ['value' => 'EUR', 'label' => 'EUR'],
                        ['value' => 'JPY', 'label' => 'JPY'],
                        ['value' => 'KWD', 'label' => 'KWD'],
                    ],
                ],
                [
                    'key' => 'amount_cents',
                    'label' => 'Amount ($)',
                    'type' => 'number_range',
                ],
                [
                    'key' => 'ordered_at',
                    'label' => 'Order Date',
                    'type' => 'date_range',
                    'presets' => ['last_7_days', 'last_30_days', 'this_month', 'last_month', 'year_to_date'],
                ],
            ],
            tabs: [
                ['key' => 'all', 'label' => 'All Orders'],
                ['key' => 'pending', 'label' => 'Pending'],
                ['key' => 'processing', 'label' => 'Processing'],
                ['key' => 'completed', 'label' => 'Completed'],
                ['key' => 'cancelled', 'label' => 'Cancelled'],
            ],
            filterPresets: [
                ['key' => 'high_value', 'label' => 'High Value'],
                ['key' => 'overdue', 'label' => 'Overdue'],
            ],
            groupByOptions: [
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'category', 'label' => 'Category'],
                ['key' => 'currency', 'label' => 'Currency'],
                ['key' => 'ordered_month', 'label' => 'Order Month'],
            ],
            viewModes: [
                ['key' => 'table', 'label' => 'Table', 'type' => 'table', 'date_paginated' => false, 'supported_granularities' => []],
                ['key' => 'grid', 'label' => 'Grid', 'type' => 'grid', 'date_paginated' => false, 'supported_granularities' => []],
                ['key' => 'kanban', 'label' => 'Kanban', 'type' => 'kanban', 'date_paginated' => false, 'supported_granularities' => []],
                ['key' => 'calendar', 'label' => 'Calendar', 'type' => 'calendar', 'date_paginated' => true, 'supported_granularities' => ['week', 'month']],
                ['key' => 'gantt', 'label' => 'Gantt', 'type' => 'gantt', 'date_paginated' => true, 'supported_granularities' => ['day', 'week', 'month']],
            ],
            perPageOptions: [10, 25, 50, 100],
            systemContext: 'Order amounts in amount_cents use multiplier 100.',
            columnVisibilityEnabled: true,
            toggleableColumns: [
                ['key' => 'customer_name', 'label' => 'Customer'],
                ['key' => 'category', 'label' => 'Category'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'currency', 'label' => 'Currency'],
                ['key' => 'amount_cents', 'label' => 'Amount'],
                ['key' => 'items_count', 'label' => 'Items'],
                ['key' => 'notes', 'label' => 'Notes'],
                ['key' => 'ordered_at', 'label' => 'Ordered'],
                ['key' => 'shipped_at', 'label' => 'Shipped'],
            ],
            columnSets: [
                ['key' => 'default', 'label' => 'Default'],
                ['key' => 'finance', 'label' => 'Finance'],
            ],
            pinRowsEnabled: true,
            maxPinRows: 10,
            queryEnabled: true,
            multiLanguageEnabled: true,
            allowedResponseLocales: ['en', 'es', 'fr', 'de', 'ar', 'pt-BR'],
            exportPrefillSchema: [
                'formats' => [['key' => 'csv'], ['key' => 'xlsx']],
                'allow_scope_selection' => true,
                'allow_column_selection' => true,
                'columns' => [['key' => 'order_number'], ['key' => 'amount_cents']],
                'xlsx_layouts' => [['key' => 'single_sheet'], ['key' => 'child_sheet']],
            ],
            schedulePrefillSchema: [
                'formats' => [['key' => 'csv'], ['key' => 'xlsx']],
                'channels' => [['key' => 'mail'], ['key' => 'notification']],
                'presets' => ['daily', 'weekly', 'monthly'],
                'allow_custom_time' => true,
                'allow_column_selection' => true,
                'columns' => [['key' => 'order_number'], ['key' => 'amount_cents']],
                'allow_team_recipients' => true,
            ],
            alertPrefillSchema: [
                'metrics' => [['key' => 'row_count'], ['key' => 'amount_cents_sum']],
                'operators' => ['gt', 'gte', 'lt', 'lte'],
                'channels' => [['key' => 'mail'], ['key' => 'notification']],
                'presets' => ['hourly', 'daily', 'weekly'],
                'min_cooldown_minutes' => 15,
                'allow_recovery_notification' => true,
                'allow_team_recipients' => true,
            ],
            compareRowsEnabled: true,
            compareRowsMin: 2,
            compareRowsMax: 4,
            compareColumns: ['order_number', 'customer_name', 'category', 'status', 'amount_cents', 'items_count'],
            viewNavigationEnabled: true,
            viewOptionSchemas: [
                'kanban' => [
                    'group_by' => ['type' => 'string', 'enum' => ['status', 'category']],
                ],
                'calendar' => [
                    'week_starts_on' => ['type' => 'string', 'enum' => ['sunday', 'monday']],
                ],
            ],
            columnLayoutEnabled: true,
            columnLayoutCapabilities: [
                'ordering' => true,
                'pinning' => true,
                'density' => true,
                'wrap' => true,
            ],
            orderableColumns: ['order_number', 'customer_name', 'category', 'status', 'currency', 'amount_cents', 'items_count', 'notes', 'ordered_at', 'shipped_at'],
            pinnableColumns: ['order_number', 'customer_name', 'status', 'amount_cents'],
            rowDrillDownEnabled: true,
            canOpenDetail: true,
            canFocusLinkBus: true,
            detailTabs: [
                ['key' => 'overview', 'label' => 'Overview'],
                ['key' => 'items', 'label' => 'Line Items'],
                ['key' => 'approval', 'label' => 'Approval'],
            ],
            subTables: [
                ['key' => 'items', 'label' => 'Order Line Items'],
            ],
            linkedTables: [
                ['key' => 'invoices', 'label' => 'Invoices'],
            ],
            chartComposerEnabled: true,
            chartDimensions: [
                ['key' => 'status', 'label' => 'Status', 'kind' => 'enum', 'supports_date_bucket' => false, 'supports_series' => true],
                ['key' => 'ordered_at', 'label' => 'Order Date', 'kind' => 'date', 'supports_date_bucket' => true, 'supports_series' => false],
            ],
            chartMetrics: [
                ['key' => 'amount_cents', 'label' => 'Amount', 'kind' => 'money'],
            ],
            allowedChartTypes: ['bar', 'line', 'donut'],
            allowSeriesBreakdown: true,
            maxChartBuckets: 15,
        );

        // Verify DTO toOutputJsonSchema() itself remains untouched (still emits oneOf and constraints).
        $rawDtoSchema = $showcaseSchema->toOutputJsonSchema();
        $this->assertArrayHasKey('oneOf', $rawDtoSchema['properties']['prefill']);
        $this->assertArrayHasKey('minItems', $rawDtoSchema['properties']['ui_patch']['properties']['visible_columns']);

        $driver = new GeminiAiDriver(apiKey: 'secret-showcase-key');
        $driver->translateQuery(new AiQueryRequest(
            tableName: 'ai_assistant_showcase',
            prompt: 'Show pending orders',
            schema: $showcaseSchema,
            currentState: ['per_page' => 10],
            mergeMode: 'merge',
            maxOutputTokens: 2048,
            multiLanguage: true,
            allowedResponseLocales: ['en', 'es', 'fr', 'de', 'ar', 'pt-BR'],
        ));

        // Second request with queryEnabled=false and empty filters ensures stdClass empty objects serialize as {} not [].
        $emptyFiltersSchema = new AiTableSchema(
            tableName: 'empty_filters_table',
            schemaHash: 'empty_hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: false,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [['key' => 'order_number', 'label' => 'Order #', 'type' => 'text']],
            sortableColumns: [],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10],
            queryEnabled: false,
            pinRowsEnabled: true,
            maxPinRows: 5,
        );

        $driver->translateQuery(new AiQueryRequest(
            tableName: 'empty_filters_table',
            prompt: 'Pin first row',
            schema: $emptyFiltersSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 512,
        ));

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $sentSchema = $recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $props = $sentSchema['properties'] ?? [];

        foreach ([
            'explanation',
            'proposed_state',
            'ui_patch',
            'row_pinning',
            'compare_rows',
            'row_drill_down',
            'prefill',
            'chart_proposal',
            'response_locale',
            'confidence',
            'ambiguities',
        ] as $topKey) {
            $this->assertArrayHasKey($topKey, $props);
        }

        $this->assertSchemaHasNoPrunedKeywords($sentSchema);

        // Duplicated filter_state/sort/filter_presets collapsed across all 3 secondary query wrappers.
        foreach (['row_pinning', 'compare_rows', 'row_drill_down'] as $featureKey) {
            $featureProps = $props[$featureKey]['properties'] ?? [];
            $this->assertSame(['type' => 'object'], $featureProps['filter_state'] ?? null);
            $this->assertSame(['type' => 'array'], $featureProps['sort'] ?? null);
            $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $featureProps['filter_presets'] ?? null);
        }
        $this->assertSame(
            ['order_number', 'customer_name', 'category', 'status', 'amount_cents', 'items_count'],
            $props['compare_rows']['properties']['focus_columns']['items']['enum'] ?? null,
        );

        // ui_patch column arrays & column_wrap simplified while keeping scalar enums.
        $uiProps = $props['ui_patch']['properties'] ?? [];
        foreach ([
            'show_columns',
            'hide_columns',
            'visible_columns',
            'column_order',
            'move_columns_first',
            'move_columns_last',
            'pin_left',
            'pin_right',
            'unpin_columns',
        ] as $colListKey) {
            $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $uiProps[$colListKey] ?? null);
        }
        $this->assertSame(
            ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'string']],
            $uiProps['column_wrap'] ?? null,
        );
        $this->assertSame(['default', 'finance', null], $uiProps['column_set']['enum'] ?? null);
        $this->assertSame(['compact', 'comfortable', 'spacious', null], $uiProps['density']['enum'] ?? null);
        $this->assertSame(['truncate', 'wrap', 'nowrap', null], $uiProps['wrap']['enum'] ?? null);
        $this->assertSame('boolean', $uiProps['reset_layout']['type'] ?? null);

        // prefill flattened from 4-way oneOf to flat nullable object documenting export/schedule/alert.
        $this->assertSame(['object', 'null'], $props['prefill']['type'] ?? null);
        $this->assertArrayNotHasKey('oneOf', $props['prefill'] ?? []);
        $this->assertStringContainsString('export:', (string) ($props['prefill']['description'] ?? ''));
        $this->assertStringContainsString('schedule:', (string) ($props['prefill']['description'] ?? ''));
        $this->assertStringContainsString('alert:', (string) ($props['prefill']['description'] ?? ''));

        // response_locale enum & proposed_state concise properties preserved.
        $this->assertSame(['en', 'es', 'fr', 'de', 'ar', 'pt-BR'], $props['response_locale']['enum'] ?? null);
        $this->assertArrayHasKey('filters', $props['proposed_state']['properties'] ?? []);
        $this->assertArrayHasKey('date_window_expression', $props['proposed_state']['properties'] ?? []);
        $this->assertArrayHasKey('view_options', $props['proposed_state']['properties'] ?? []);

        // Raw JSON body preserves stdClass empty objects as {} instead of [].
        $emptyBodyJson = $recorded[1][0]->body();
        $this->assertStringContainsString('"properties":{}', $emptyBodyJson);
        $this->assertStringNotContainsString('"properties":[]', $emptyBodyJson);
    }

    public function test_secondary_endpoints_simplify_schemas_and_strip_fsm_constraints(): void
    {
        Http::fake([
            '*' => Http::sequence()
                // 1. /approval-triage
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'headline' => '1 overdue approval',
                                'bullets' => ['Review SLA breach'],
                                'priority_callouts' => [],
                                'filter_chips' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                // 2. /what-if
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'target_column' => 'amount_cents',
                                'operation' => 'discount_percent',
                                'value' => 10,
                                'scope_application' => 'active_view',
                                'scope_patch' => ['filters' => ['status' => 'paid']],
                                'group_by' => 'status',
                                'scenario_label' => '10% Discount',
                                'explanation' => 'Applies 10% discount.',
                                'confidence' => 0.9,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                // 3. /quick-create
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'extracted' => [
                                    'order_number' => ['value' => 'ORD-99', 'confidence' => 0.9],
                                    'amount_cents' => ['major_amount' => 125.0, 'currency' => 'USD', 'confidence' => 0.9],
                                ],
                                'explanation' => 'Extracted order fields.',
                                'confidence' => 0.9,
                                'warnings' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                // 4. /formatting (with allowCellScope=false and allowColumnComparison=false)
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Row formatting rule.',
                                'proposed_rules' => [],
                                'confidence' => 0.9,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200)
                // 5. /formulas
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'label' => 'Net Amount',
                                'expression' => 'amount_cents * 0.9',
                                'format' => 'money',
                                'decimals' => 2,
                                'currency_code' => 'USD',
                                'prefix' => null,
                                'suffix' => null,
                                'sql_sortable' => true,
                                'explanation' => 'Net amount after 10% discount.',
                                'confidence' => 0.95,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-secondary-key');
        $richSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash_sec',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'enum'],
            ],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 2,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
            ],
            tabs: [['key' => 'all', 'label' => 'All'], ['key' => 'pending_my_approval', 'label' => 'Pending']],
            filterPresets: [['key' => 'high_value', 'label' => 'High Value']],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25],
            formulaSchema: [
                'referenceable_columns' => [['key' => 'amount_cents', 'type' => 'money', 'sql_compilable' => true]],
                'functions' => ['ROUND', 'IF'],
                'max_expression_length' => 500,
                'allow_sql_sort' => true,
            ],
        );

        // 1. /approval-triage
        $driver->triageApprovals(new AiApprovalTriageRequest(
            tableName: 'orders',
            chainKey: 'orders_chain',
            prompt: 'What needs urgent approval?',
            schema: $richSchema,
            stageDescriptors: [['key' => 'finance', 'label' => 'Finance', 'order' => 1, 'min_approvals' => 1, 'sla_hours' => 24]],
            approvalFilterKey: null,
            pendingMyApprovalTabKey: 'pending_my_approval',
            activeStateSummary: [],
            snapshot: new AiApprovalTriageSnapshot(
                pendingMyApproval: 1,
                overdueSlaCount: 1,
                dueSoonSlaCount: 0,
                dueSoonWindowHours: 24,
                maxOverdueHours: 6.0,
                oldestPendingHours: 30.0,
                blockedByMakerCheckerCount: 0,
                breakGlassEligibleCount: 0,
                alreadyVotedByActorCount: 0,
                delegatedActionableCount: 0,
                quorumInProgressCount: 0,
                otherStagePendingCount: 0,
                totalPendingVisible: 1,
                evaluatedPendingRows: 1,
                isTruncated: false,
            ),
            maxOutputTokens: 1024,
        ));

        // 2. /what-if
        $catalog = new AiWhatIfCatalog(
            catalogHash: 'cat_1',
            columns: [new AiSimulatableColumn(
                key: 'amount_cents',
                label: 'Amount',
                kind: 'money',
                inCents: true,
                currency: 'USD',
                currencyColumn: 'currency',
                decimals: 2,
                prefix: '$',
                suffix: null,
                unit: null,
                allowNegative: false,
                editable: true,
                executionStrategy: 'sql',
            )],
            dimensions: [new AiSimulationDimension(
                key: 'status',
                label: 'Status',
                source: 'column',
                attribute: 'status',
                optionLabels: ['pending' => 'Pending', 'paid' => 'Paid'],
            )],
        );
        $driver->proposeWhatIfSimulation(new AiWhatIfSimulationRequest(
            tableName: 'orders',
            prompt: 'Apply 10% discount to paid orders',
            schema: $richSchema,
            catalog: $catalog,
            currentState: [],
            maxOutputTokens: 1024,
        ));

        // 3. /quick-create
        $qcSchema = new AiQuickCreateSchema(
            tableName: 'orders',
            fields: [
                ['name' => 'order_number', 'label' => 'Order #', 'kind' => 'text', 'max' => 32],
                ['name' => 'status', 'label' => 'Status', 'kind' => 'select', 'options' => [['value' => 'pending', 'label' => 'Pending'], ['value' => 'paid', 'label' => 'Paid']]],
                ['name' => 'ordered_at', 'label' => 'Ordered At', 'kind' => 'date'],
                ['name' => 'amount_cents', 'label' => 'Amount', 'kind' => 'money'],
            ],
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            systemContext: null,
            schemaHash: 'qc_1',
        );
        $driver->extractQuickCreateFields(new AiQuickCreateRequest(
            tableName: 'orders',
            snippet: 'Order ORD-99 for $125 USD',
            schema: $qcSchema,
            existingValues: [],
            mergeMode: 'fill_empty',
            maxOutputTokens: 1024,
        ));

        // 4. /formatting (row-only, literal-only)
        $fmtSchema = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            fields: [['key' => 'status', 'label' => 'Status', 'type' => 'enum', 'operators' => ['equals']]],
            allowRowScope: true,
            allowCellScope: false,
            allowColumnComparison: false,
            maxConditionDepth: 3,
            maxPredicatesPerRule: 10,
            schemaHash: 'fmt_row_only',
        );
        $driver->proposeFormattingRules(new AiFormattingRequest(
            tableName: 'orders',
            prompt: 'Highlight pending rows',
            schema: $fmtSchema,
            existingRules: [],
            mergeMode: 'merge',
            maxProposedRules: 5,
            maxOutputTokens: 1024,
        ));

        // 5. /formulas
        $driver->authorFormula(new AiFormulaRequest(
            tableName: 'orders',
            prompt: '10% discounted amount',
            schema: $richSchema,
            existingFormula: null,
            maxOutputTokens: 1024,
        ));

        $recorded = Http::recorded();
        $this->assertCount(5, $recorded);

        // Check /approval-triage
        $triageSchema = $recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($triageSchema);
        $this->assertSame('object', $triageSchema['properties']['filter_chips']['items']['properties']['patch']['type'] ?? null);
        $this->assertArrayNotHasKey('properties', $triageSchema['properties']['filter_chips']['items']['properties']['patch'] ?? []);
        $this->assertSame(['danger', 'warning', 'info', 'neutral'], $triageSchema['properties']['filter_chips']['items']['properties']['tone']['enum'] ?? null);

        // Check /what-if
        $whatIfSchema = $recorded[1][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($whatIfSchema);
        $this->assertSame(['type' => 'object'], $whatIfSchema['properties']['scope_patch']['properties']['filters'] ?? null);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $whatIfSchema['properties']['scope_patch']['properties']['filter_presets'] ?? null);
        $this->assertSame(['amount_cents'], $whatIfSchema['properties']['target_column']['enum'] ?? null);
        $this->assertSame(['active_view', 'full_table'], $whatIfSchema['properties']['scope_application']['enum'] ?? null);
        $this->assertSame(['status', null], $whatIfSchema['properties']['group_by']['enum'] ?? null);

        // Check /quick-create
        $quickCreateSchema = $recorded[2][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($quickCreateSchema);
        $extractedProps = $quickCreateSchema['properties']['extracted']['properties'] ?? [];
        $this->assertArrayHasKey('major_amount', $extractedProps['amount_cents']['properties'] ?? []);
        $this->assertArrayHasKey('value', $extractedProps['order_number']['properties'] ?? []);
        $this->assertSame(['pending', 'paid', null], $extractedProps['status']['properties']['value']['enum'] ?? null);

        // Check /formatting (non-cell, non-compare branch)
        $formattingSchema = $recorded[3][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($formattingSchema);
        $fmtRuleProps = $formattingSchema['properties']['proposed_rules']['items']['properties'] ?? [];
        $this->assertSame(['type' => 'null'], $fmtRuleProps['target_column'] ?? null);
        $fmtCondItemProps = $fmtRuleProps['condition']['properties']['rules']['items']['properties'] ?? [];
        $this->assertSame(['literal'], $fmtCondItemProps['value_type']['enum'] ?? null);
        $this->assertSame(['type' => 'null'], $fmtCondItemProps['compare_column'] ?? null);

        // Check /formulas keeps the 'format' property inside properties while stripping format/pattern/min/max keywords
        $formulaSchema = $recorded[4][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($formulaSchema);
        $this->assertSame(
            ['type' => 'string', 'enum' => ['number', 'money', 'text', 'boolean', 'date']],
            $formulaSchema['properties']['format'] ?? null,
        );
    }

    public function test_http_400_schema_state_explosion_retries_once_without_response_json_schema_and_sums_usage(): void
    {
        Http::fakeSequence()
            ->push([
                'error' => [
                    'code' => 400,
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'The specified schema produces a constraint that has too many states for serving.',
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 50,
                    'candidatesTokenCount' => 0,
                    'totalTokenCount' => 50,
                ],
            ], 400)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filtered paid orders.',
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'confidence' => 0.91,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 400,
                    'candidatesTokenCount' => 80,
                    'thoughtsTokenCount' => 20,
                    'cachedContentTokenCount' => 100,
                    'totalTokenCount' => 500,
                ],
                'modelVersion' => 'gemini-3.5-flash-lite-001',
            ], 200)
            ->push([
                'error' => [
                    'code' => 400,
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'Schema complexity exceeds serving state limit.',
                ],
            ], 400)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filtered pending orders.',
                            'proposed_state' => ['filters' => ['status' => 'pending']],
                            'confidence' => 0.88,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 300,
                    'candidatesTokenCount' => 60,
                    'totalTokenCount' => 360,
                ],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-fallback-key');

        $first = $driver->translateQuery($this->makeQueryRequest());
        $this->assertSame(['filters' => ['status' => 'paid']], $first->proposedState);
        $this->assertSame('gemini-3.5-flash-lite-001', $first->model);
        $this->assertNotNull($first->usage);
        $this->assertSame(450, $first->usage->inputTokens);
        $this->assertSame(80, $first->usage->outputTokens);
        $this->assertSame(20, $first->usage->thoughtTokens);
        $this->assertSame(100, $first->usage->cachedTokens);
        $this->assertSame(550, $first->usage->totalTokens);

        $second = $driver->translateQuery($this->makeQueryRequest());
        $this->assertSame(['filters' => ['status' => 'pending']], $second->proposedState);
        $this->assertSame(300, $second->usage?->inputTokens);
        $this->assertSame(60, $second->usage?->outputTokens);
        $this->assertSame(360, $second->usage?->totalTokens);

        $recorded = Http::recorded();
        $this->assertCount(4, $recorded);

        [$attempt1, $attempt2] = [$recorded[0][0], $recorded[1][0]];
        $payload1 = $attempt1->data();
        $payload2 = $attempt2->data();

        $this->assertSame($attempt1->url(), $attempt2->url());
        $this->assertTrue($attempt2->hasHeader('x-goog-api-key', 'secret-fallback-key'));
        $this->assertSame($payload1['systemInstruction'], $payload2['systemInstruction']);
        $this->assertSame($payload1['contents'], $payload2['contents']);
        $this->assertSame($payload1['generationConfig']['temperature'], $payload2['generationConfig']['temperature']);
        $this->assertSame($payload1['generationConfig']['maxOutputTokens'], $payload2['generationConfig']['maxOutputTokens']);
        $this->assertSame('application/json', $payload1['generationConfig']['responseMimeType'] ?? null);
        $this->assertArrayHasKey('responseJsonSchema', $payload1['generationConfig'] ?? []);
        $this->assertSame('application/json', $payload2['generationConfig']['responseMimeType'] ?? null);
        $this->assertArrayNotHasKey('responseJsonSchema', $payload2['generationConfig'] ?? []);
    }

    public function test_non_schema_400_errors_do_not_retry_and_double_schema_400_stops_after_two_attempts(): void
    {
        Http::fakeSequence()
            ->push([
                'error' => [
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'API key not valid. Please pass a valid API key.',
                    'details' => [['reason' => 'API_KEY_INVALID']],
                ],
            ], 400)
            ->push([
                'error' => [
                    'status' => 'FAILED_PRECONDITION',
                    'message' => 'Prepayment credits exhausted on project.',
                ],
            ], 400)
            ->push([
                'error' => [
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'Invalid value at contents[0]: missing parts.',
                ],
            ], 400)
            ->push([
                'error' => [
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'The specified schema produces a constraint that has too many states for serving.',
                ],
            ], 400)
            ->push([
                'error' => [
                    'status' => 'INVALID_ARGUMENT',
                    'message' => 'The specified schema produces a constraint that has too many states for serving.',
                ],
            ], 400);

        $driver = new GeminiAiDriver(apiKey: 'secret-no-retry-key');

        foreach (['auth_failed', 'billing_depleted', 'upstream_error'] as $expectedReason) {
            try {
                $driver->translateQuery($this->makeQueryRequest());
                $this->fail("Expected AiProposalException ({$expectedReason}).");
            } catch (AiProposalException $e) {
                $this->assertSame($expectedReason, $e->reason);
            }
        }

        // Only 3 HTTP requests should have been sent (0 retries for non-schema 400s).
        Http::assertSentCount(3);

        // Double schema 400 error retries at most once (2 requests, total recorded = 5) and throws.
        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException when retry also fails with 400.');
        } catch (AiProposalException $e) {
            $this->assertSame('upstream_error', $e->reason);
        }

        Http::assertSentCount(5);
    }

    public function test_saved_view_simplification_handles_disabled_column_permissions_and_empty_columns_without_stdclass_crash(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'operation' => 'create',
                            'target_view_id' => null,
                            'name' => 'Paid Only',
                            'group' => null,
                            'state_patch' => ['filters' => ['status' => 'paid']],
                            'ui_patch' => [],
                            'explanation' => 'Saved paid filter view.',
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
                            'operation' => 'create',
                            'target_view_id' => null,
                            'name' => 'Empty Columns View',
                            'group' => null,
                            'state_patch' => [],
                            'ui_patch' => [],
                            'explanation' => 'Saved empty columns view.',
                            'confidence' => 0.85,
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
                            'operation' => 'update',
                            'target_view_id' => 'view_1',
                            'name' => 'Wide Columns',
                            'group' => 'Finance',
                            'is_locked' => true,
                            'state_patch' => [],
                            'ui_patch' => ['columns' => ['widths' => ['order_number' => 240]]],
                            'explanation' => 'Updated width.',
                            'confidence' => 0.93,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-sv-edge-key');

        // 1. All column UI capabilities disabled -> ui_patch.properties is stdClass in DTO schema.
        $noColumnUiContext = new AiSavedViewContext(
            activeViewId: null,
            activeViewState: null,
            existingViews: [],
            existingGroups: [],
            canShare: false,
            canLock: false,
            allowColumnVisibility: false,
            allowColumnOrdering: false,
            allowColumnPinning: false,
            allowColumnResizing: false,
            ownedViewsCount: 0,
            maxViewsPerUser: 10,
            pinnableColumns: [],
        );

        $disabledUiRes = $driver->proposeSavedView(new AiSavedViewRequest(
            tableName: 'orders',
            prompt: 'Save paid view',
            schema: $this->makeSchema(),
            currentState: [],
            currentUiState: [],
            viewContext: $noColumnUiContext,
            maxOutputTokens: 1024,
        ));
        $this->assertSame('Paid Only', $disabledUiRes->name);

        // 2. Columns empty even with flags true -> ui_patch.properties is also stdClass.
        $emptyColsSchema = new AiTableSchema(
            tableName: 'empty_cols',
            schemaHash: 'empty_cols_hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: false,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [],
            sortableColumns: [],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10],
        );

        $enabledUiContext = new AiSavedViewContext(
            activeViewId: null,
            activeViewState: null,
            existingViews: [],
            existingGroups: [],
            canShare: true,
            canLock: false,
            allowColumnVisibility: true,
            allowColumnOrdering: true,
            allowColumnPinning: true,
            allowColumnResizing: true,
            ownedViewsCount: 0,
            maxViewsPerUser: 10,
        );

        $emptyColsRes = $driver->proposeSavedView(new AiSavedViewRequest(
            tableName: 'empty_cols',
            prompt: 'Save view',
            schema: $emptyColsSchema,
            currentState: [],
            currentUiState: [],
            viewContext: $enabledUiContext,
            maxOutputTokens: 1024,
        ));
        $this->assertSame('Empty Columns View', $emptyColsRes->name);

        // 3. Resize-only permission with existingViews + canLock=true simplifies widths without adding visible/order/pinned.
        $resizeOnlyContext = new AiSavedViewContext(
            activeViewId: 'view_1',
            activeViewState: ['filters' => []],
            existingViews: [[
                'id' => 'view_1',
                'name' => 'Default',
                'group' => 'Finance',
                'is_preset' => false,
                'is_shared' => false,
                'is_locked' => false,
                'can_edit' => true,
            ]],
            existingGroups: ['Finance'],
            canShare: false,
            canLock: true,
            allowColumnVisibility: false,
            allowColumnOrdering: false,
            allowColumnPinning: false,
            allowColumnResizing: true,
            ownedViewsCount: 1,
            maxViewsPerUser: 10,
            pinnableColumns: [],
        );

        $resizeRes = $driver->proposeSavedView(new AiSavedViewRequest(
            tableName: 'orders',
            prompt: 'Widen order number column',
            schema: $this->makeSchema(),
            currentState: [],
            currentUiState: [],
            viewContext: $resizeOnlyContext,
            maxOutputTokens: 1024,
        ));
        $this->assertTrue($resizeRes->isLocked);

        $recorded = Http::recorded();
        $this->assertCount(3, $recorded);

        $this->assertStringContainsString('"ui_patch":{"type":"object"', $recorded[0][0]->body());
        $this->assertStringContainsString('"properties":{}', $recorded[0][0]->body());
        $this->assertSchemaHasNoPrunedKeywords($recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? []);
        $this->assertSchemaHasNoPrunedKeywords($recorded[1][0]->data()['generationConfig']['responseJsonSchema'] ?? []);

        $resizeSchema = $recorded[2][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($resizeSchema);
        $resizeColProps = $resizeSchema['properties']['ui_patch']['properties']['columns']['properties'] ?? [];
        $this->assertSame(['widths'], array_keys($resizeColProps));
        $this->assertSame(
            ['type' => 'object', 'additionalProperties' => ['type' => ['number', 'null']]],
            $resizeColProps['widths'],
        );
        $this->assertSame(['view_1', null], $resizeSchema['properties']['target_view_id']['enum'] ?? null);
        $this->assertArrayHasKey('is_locked', $resizeSchema['properties'] ?? []);
    }

    public function test_query_schema_simplification_edge_cases_for_complex_filters_view_options_partial_prefill_and_wide_tables(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Matched complex filters.',
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'confidence' => 0.92,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        // 1. Wide table with 60 columns, complex filters, view_option_schemas unions/bounds, and export-only prefill.
        $columns = [];
        $toggleable = [];
        $orderable = [];
        for ($i = 1; $i <= 60; $i++) {
            $key = "col_{$i}";
            $columns[] = ['key' => $key, 'label' => "Column {$i}", 'type' => 'text', 'toggleable' => true];
            $toggleable[] = ['key' => $key, 'label' => "Column {$i}"];
            $orderable[] = $key;
        }

        $wideSchema = new AiTableSchema(
            tableName: 'wide_orders',
            schemaHash: 'wide_hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 200,
            columns: $columns,
            sortableColumns: ['col_1', 'col_2', 'col_3'],
            maxSortColumns: 3,
            filters: [
                ['key' => 'status', 'label' => 'Status', 'type' => 'multi_select', 'options' => [['value' => 'pending', 'label' => 'Pending'], ['value' => 'paid', 'label' => 'Paid']]],
                ['key' => 'amount', 'label' => 'Amount', 'type' => 'number_range'],
                ['key' => 'ordered_at', 'label' => 'Ordered', 'type' => 'date_range', 'presets' => ['last_7_days', 'this_month']],
                ['key' => 'tags', 'label' => 'Tags', 'type' => 'async_select', 'multiple' => true],
                ['key' => 'items', 'label' => 'Items', 'type' => 'has_relation', 'allow_count' => false],
                ['key' => 'qb', 'label' => 'Advanced', 'type' => 'query_builder', 'fields' => [['key' => 'col_1'], ['key' => 'col_2']]],
            ],
            tabs: [['key' => 'all', 'label' => 'All'], ['key' => 'paid', 'label' => 'Paid']],
            filterPresets: [['key' => 'vip', 'label' => 'VIP']],
            groupByOptions: [['key' => 'col_1', 'label' => 'Col 1']],
            viewModes: [
                ['key' => 'table', 'label' => 'Table', 'type' => 'table', 'date_paginated' => false, 'supported_granularities' => []],
                ['key' => 'calendar', 'label' => 'Calendar', 'type' => 'calendar', 'date_paginated' => true, 'supported_granularities' => ['week', 'month']],
            ],
            perPageOptions: [10, 25, 50],
            columnVisibilityEnabled: true,
            toggleableColumns: $toggleable,
            columnSets: [['key' => 'compact', 'label' => 'Compact']],
            pinRowsEnabled: true,
            maxPinRows: 10,
            queryEnabled: true,
            exportPrefillSchema: [
                'formats' => [['key' => 'csv'], ['key' => 'xlsx']],
                'allow_scope_selection' => true,
                'allow_column_selection' => true,
                'columns' => [['key' => 'col_1'], ['key' => 'col_2']],
                'xlsx_layouts' => [['key' => 'single_sheet']],
            ],
            compareRowsEnabled: true,
            compareRowsMin: 2,
            compareRowsMax: 4,
            compareColumns: ['col_1', 'col_2'],
            viewNavigationEnabled: true,
            viewOptionSchemas: [
                'calendar' => [
                    'grid_hours' => [
                        'anyOf' => [
                            ['type' => 'integer', 'minimum' => 1, 'maximum' => 24],
                            ['type' => 'null'],
                        ],
                    ],
                    // Property literally named "format" must survive inside view_options.properties while pattern keyword is stripped.
                    'format' => [
                        'type' => 'string',
                        'pattern' => '^(24h|12h)$',
                        'minLength' => 3,
                        'maxLength' => 3,
                    ],
                ],
            ],
            columnLayoutEnabled: false,
            orderableColumns: $orderable,
            pinnableColumns: ['col_1', 'col_2'],
            rowDrillDownEnabled: true,
            canOpenDetail: true,
            canFocusLinkBus: true,
            detailTabs: [['key' => 'overview', 'label' => 'Overview']],
            subTables: [['key' => 'items', 'label' => 'Items']],
            linkedTables: [['key' => 'invoices', 'label' => 'Invoices']],
        );

        $rawBytes = strlen(json_encode($wideSchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR));

        $driver = new GeminiAiDriver(apiKey: 'secret-wide-key');
        $driver->translateQuery(new AiQueryRequest(
            tableName: 'wide_orders',
            prompt: 'Export CSV of paid VIP orders',
            schema: $wideSchema,
            currentState: ['filters' => []],
            mergeMode: 'merge',
            maxOutputTokens: 2048,
        ));

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);
        $sentSchema = $recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $simplifiedBytes = strlen(json_encode($sentSchema, JSON_THROW_ON_ERROR));

        $this->assertLessThan($rawBytes, $simplifiedBytes);
        $this->assertSchemaHasNoPrunedKeywords($sentSchema);

        $props = $sentSchema['properties'] ?? [];

        // Export-only prefill documents only export (not schedule or alert).
        $this->assertSame(['object', 'null'], $props['prefill']['type'] ?? null);
        $this->assertStringContainsString('export:', (string) ($props['prefill']['description'] ?? ''));
        $this->assertStringNotContainsString('schedule:', (string) ($props['prefill']['description'] ?? ''));
        $this->assertStringNotContainsString('alert:', (string) ($props['prefill']['description'] ?? ''));

        // Partial ui_patch (visibility only, layout disabled) must not fabricate layout keys.
        $uiProps = $props['ui_patch']['properties'] ?? [];
        $this->assertSame(['show_columns', 'hide_columns', 'visible_columns', 'column_set'], array_keys($uiProps));
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $uiProps['visible_columns']);

        // view_options union flattened and literal "format" property key preserved without pattern/minLength/maxLength.
        $viewOptionProps = $props['proposed_state']['properties']['view_options']['properties'] ?? [];
        $this->assertSame(['integer', 'null'], $viewOptionProps['grid_hours']['type'] ?? null);
        $this->assertSame(['type' => 'string'], $viewOptionProps['format'] ?? null);

        // Complex filters inside proposed_state keep domain enums while stripping format/maxLength.
        $filterProps = $props['proposed_state']['properties']['filters']['properties'] ?? [];
        $this->assertSame(['last_7_days', 'this_month', null], $filterProps['ordered_at']['properties']['preset']['enum'] ?? null);
        $this->assertSame(['type' => ['string', 'null']], $filterProps['ordered_at']['properties']['from'] ?? null);
        $this->assertSame(['col_1', 'col_2'], $filterProps['qb']['properties']['rules']['items']['properties']['field']['enum'] ?? null);
    }

    public function test_actions_batch_edits_diagnostics_and_multilang_summary_strip_constraints_and_preserve_empty_objects(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'action_key' => 'archive',
                            'scope' => 'bulk',
                            'target_mode' => 'current_selection',
                            'target_query' => null,
                            'input_values' => new \stdClass,
                            'explanation' => 'Archive selected orders.',
                            'confidence' => 0.91,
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
                            'explanation' => 'Set status to paid.',
                            'target_scope' => 'selected',
                            'target_query' => new \stdClass,
                            'edits' => [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
                            'confidence' => 0.94,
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
                            'mode' => 'unknown',
                            'lookup' => [],
                            'action_key' => null,
                            'action_scope' => null,
                            'confidence' => 0.4,
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'headline' => 'Resumen de pedidos',
                            'bullets' => ['12 pedidos'],
                            'anomalies' => [],
                            'suggested_follow_ups' => [],
                            'response_locale' => 'es',
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: 'secret-other-endpoints-key');
        $schema = $this->makeSchema();

        // 1. /actions with zero input fields (input_values.properties is stdClass).
        $catalog = new AiActionCatalog(
            actions: [new AiActionDescriptor(key: 'archive', scope: 'bulk', label: 'Archive')],
            catalogHash: 'act_hash',
        );
        $driver->proposeAction(new AiActionRequest(
            tableName: 'orders',
            prompt: 'Archive selected orders',
            schema: $schema,
            catalog: $catalog,
            currentState: [],
            hasActiveSelection: true,
            activeSelectionCount: 2,
            hasContextRow: false,
            maxOutputTokens: 1024,
        ));

        // 2. /batch-edits
        $driver->proposeBatchEdits(new AiBatchEditRequest(
            tableName: 'orders',
            prompt: 'Mark status paid',
            schema: $schema,
            editableColumns: [
                new AiEditableColumnDescriptor(
                    key: 'status',
                    label: 'Status',
                    cellComponent: 'tabula:select',
                    interaction: 'update',
                    valueType: 'select',
                    nullable: false,
                    constraints: ['options' => [['value' => 'pending', 'label' => 'Pending'], ['value' => 'paid', 'label' => 'Paid']]],
                ),
            ],
            currentState: [],
            selectedRowCount: 2,
            maxChanges: 50,
            maxOutputTokens: 1024,
        ));

        // 3. /diagnostics with empty lookupColumns and empty authorizedActions.
        $driver->extractDiagnosticIntent(new AiDiagnosticIntentRequest(
            tableName: 'orders',
            prompt: 'Why is this missing?',
            requestedMode: null,
            schema: $schema,
            lookupColumns: [],
            authorizedActions: [],
            hasSelectedRows: false,
            activeState: [],
            maxOutputTokens: 512,
        ));

        // 4. /summarize with multiLanguage=true and allowedResponseLocales.
        $summaryReq = new AiSummaryRequest(
            tableName: 'orders',
            prompt: 'Resume los pedidos',
            schema: $schema,
            activeState: [],
            aggregates: new AiAggregateSnapshot(12, false, false, [], [], [], []),
            sampleRows: [],
            maxOutputTokens: 1024,
            multiLanguage: true,
            allowedResponseLocales: ['en', 'es'],
        );
        $summaryRes = $driver->summarizeAggregates($summaryReq);
        $this->assertSame('es', $summaryRes->responseLocale);

        $recorded = Http::recorded();
        $this->assertCount(4, $recorded);

        // /actions checks
        $actionSchema = $recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($actionSchema);
        $this->assertSame(['archive'], $actionSchema['properties']['action_key']['enum'] ?? null);
        $this->assertSame(['bulk'], $actionSchema['properties']['scope']['enum'] ?? null);
        $this->assertStringContainsString('"input_values":{"type":"object","description":"Only field values belonging to the selected action_key.","additionalProperties":false,"properties":{}}', $recorded[0][0]->body());

        // /batch-edits checks
        $batchSchema = $recorded[1][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($batchSchema);
        $this->assertSame(['status'], $batchSchema['properties']['edits']['items']['properties']['column_key']['enum'] ?? null);
        $this->assertSame(['update'], $batchSchema['properties']['edits']['items']['properties']['interaction']['enum'] ?? null);

        // /diagnostics checks
        $diagSchema = $recorded[2][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($diagSchema);
        $this->assertSame(['type' => 'null'], $diagSchema['properties']['action_key'] ?? null);
        $this->assertSame(['missing_record', 'action_eligibility', 'unknown'], $diagSchema['properties']['mode']['enum'] ?? null);

        // /summarize multiLanguage checks
        $summarySchema = $recorded[3][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($summarySchema);
        $this->assertSame(['en', 'es'], $summarySchema['properties']['response_locale']['enum'] ?? null);
        $this->assertSame(['info', 'warning', 'critical'], $summarySchema['properties']['anomalies']['items']['properties']['severity']['enum'] ?? null);
    }

    public function test_http_400_schema_state_explosion_fallback_edge_cases_and_guardrails(): void
    {
        $secretKey = 'secret-edge-fallback-key-999';

        Http::fakeSequence()
            // 1a-1b: Plain-text non-JSON 400 schema explosion retries and succeeds.
            ->push('The specified schema produces a constraint that has too many states for serving.', 400)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Plain text 400 fallback worked.',
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'confidence' => 0.9,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200)
            // 2a-2b: "schema produces a constraint" + usage ONLY on attempt 1 preserves attempt 1 usage.
            ->push([
                'error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'Schema produces a constraint exceeding cap.'],
                'usageMetadata' => ['promptTokenCount' => 45, 'candidatesTokenCount' => 0, 'totalTokenCount' => 45],
            ], 400)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Kept prior usage.',
                            'proposed_state' => [],
                            'confidence' => 0.8,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200)
            // 3a-3b: Attempt 1 schema explosion -> Attempt 2 HTTP 429 throws AiRateLimitException (no 3rd request).
            ->push(['error' => ['message' => 'Schema produces a constraint with too many states.']], 400)
            ->push(['error' => ['message' => 'Rate limited']], 429, ['Retry-After' => '17'])
            // 4a-4b: Attempt 1 schema explosion -> Attempt 2 HTTP 500 scrubs secret API key.
            ->push(['error' => ['message' => 'Schema complexity limit exceeded.']], 400)
            ->push(['error' => ['message' => "Internal upstream error for {$secretKey}"]], 500)
            // 5a-5b: Attempt 1 schema explosion -> Attempt 2 malformed JSON throws invalid_response.
            ->push(['error' => ['message' => 'Schema complexity limit exceeded.']], 400)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{broken']]],
                ]],
            ], 200)
            // 6: HTTP 500 mentioning "too many states" must NOT retry (non-400 status).
            ->push(['error' => ['message' => 'Proxy says too many states in upstream cache.']], 500)
            // 7: HTTP 400 mentioning BOTH billing/auth AND "too many states" must NOT retry.
            ->push(['error' => ['message' => 'API key not valid; schema produces too many states.']], 400)
            ->push(['error' => ['message' => 'Billing credits depleted; schema produces too many states.']], 400)
            // 8a-8b: Secondary endpoint (/what-if) retries on schema explosion 400 and succeeds.
            ->push(['error' => ['message' => 'The specified schema produces a constraint that has too many states for serving.']], 400)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'target_column' => 'amount_cents',
                            'operation' => 'discount_percent',
                            'value' => 10,
                            'scope_application' => 'active_view',
                            'scope_patch' => new \stdClass,
                            'scenario_label' => '10% off',
                            'explanation' => 'Simulated 10% discount.',
                            'confidence' => 0.9,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200);

        $driver = new GeminiAiDriver(apiKey: $secretKey);

        // 1. Plain-text 400 fallback succeeds.
        $res1 = $driver->translateQuery($this->makeQueryRequest());
        $this->assertSame(['filters' => ['status' => 'paid']], $res1->proposedState);

        // 2. Attempt 1 usage preserved when attempt 2 omits usageMetadata.
        $res2 = $driver->translateQuery($this->makeQueryRequest());
        $this->assertNotNull($res2->usage);
        $this->assertSame(45, $res2->usage->inputTokens);
        $this->assertSame(45, $res2->usage->totalTokens);

        // 3. Fallback receiving 429 throws AiRateLimitException.
        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiRateLimitException when fallback returns 429.');
        } catch (AiRateLimitException $e) {
            $this->assertSame(17, $e->retryAfter);
        }

        // 4. Fallback receiving 500 scrubs secret.
        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException when fallback returns 500.');
        } catch (AiProposalException $e) {
            $this->assertSame('upstream_error', $e->reason);
            $this->assertStringNotContainsString($secretKey, (string) $e->detail);
        }

        // 5. Fallback receiving invalid JSON throws invalid_response.
        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException when fallback returns malformed JSON.');
        } catch (AiProposalException $e) {
            $this->assertSame('invalid_response', $e->reason);
        }

        // 6. Non-400 status with "too many states" does not retry.
        try {
            $driver->translateQuery($this->makeQueryRequest());
            $this->fail('Expected AiProposalException for HTTP 500.');
        } catch (AiProposalException $e) {
            $this->assertSame('upstream_error', $e->reason);
        }

        // 7. Auth/billing 400 overrides schema state explosion pattern and does not retry.
        foreach (['auth_failed', 'billing_depleted'] as $expectedReason) {
            try {
                $driver->translateQuery($this->makeQueryRequest());
                $this->fail("Expected {$expectedReason} without retry.");
            } catch (AiProposalException $e) {
                $this->assertSame($expectedReason, $e->reason);
            }
        }

        // 8. Secondary endpoint (/what-if) uses the same fallback cleanly.
        $catalog = new AiWhatIfCatalog(
            catalogHash: 'cat_fallback',
            columns: [new AiSimulatableColumn(
                key: 'amount_cents',
                label: 'Amount',
                kind: 'money',
                inCents: true,
                currency: 'USD',
                currencyColumn: null,
                decimals: 2,
                prefix: '$',
                suffix: null,
                unit: null,
                allowNegative: false,
                editable: true,
                executionStrategy: 'sql',
            )],
            dimensions: [],
        );
        $whatIfRes = $driver->proposeWhatIfSimulation(new AiWhatIfSimulationRequest(
            tableName: 'orders',
            prompt: 'Apply 10% discount',
            schema: $this->makeSchema(),
            catalog: $catalog,
            currentState: [],
            maxOutputTokens: 1024,
        ));
        $this->assertSame('amount_cents', $whatIfRes->targetColumn);

        $recorded = Http::recorded();
        $this->assertCount(15, $recorded);
        $this->assertArrayHasKey('responseJsonSchema', $recorded[13][0]->data()['generationConfig'] ?? []);
        $this->assertArrayNotHasKey('responseJsonSchema', $recorded[14][0]->data()['generationConfig'] ?? []);
    }

    public function test_query_schema_simplification_collapses_clarifications_state_patch_filter_trees(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'Filtered paid orders.',
                            'proposed_state' => ['filters' => ['status' => 'paid']],
                            'confidence' => 0.9,
                            'ambiguities' => [],
                            'clarifications' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $wideClarificationSchema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'clar_wide_hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
            ],
            sortableColumns: ['order_number', 'amount_cents'],
            maxSortColumns: 2,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
                [
                    'key' => 'amount_cents',
                    'label' => 'Amount',
                    'type' => 'number_range',
                ],
                [
                    'key' => 'qb',
                    'label' => 'Advanced',
                    'type' => 'query_builder',
                    'fields' => [['key' => 'order_number'], ['key' => 'amount_cents']],
                ],
            ],
            tabs: [['key' => 'all', 'label' => 'All']],
            filterPresets: [['key' => 'vip', 'label' => 'VIP']],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25],
            queryEnabled: true,
            clarificationChipsEnabled: true,
        );

        $emptyClarificationSchema = new AiTableSchema(
            tableName: 'empty_clar',
            schemaHash: 'clar_empty_hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-10',
            searchEnabled: false,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [],
            sortableColumns: [],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10],
            queryEnabled: false,
            clarificationChipsEnabled: true,
        );

        $driver = new GeminiAiDriver(apiKey: 'secret-clar-fsm-key');
        $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'orders over 500',
            schema: $wideClarificationSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));
        $driver->translateQuery(new AiQueryRequest(
            tableName: 'empty_clar',
            prompt: 'orders',
            schema: $emptyClarificationSchema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 512,
        ));

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $sentSchema = $recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
        $this->assertSchemaHasNoPrunedKeywords($sentSchema);

        $statePatchProps = $sentSchema['properties']['clarifications']['items']['properties']['options']['items']['properties']['state_patch']['properties'] ?? [];
        $this->assertSame(['type' => 'object'], $statePatchProps['filters'] ?? null);
        $this->assertSame(['type' => 'array'], $statePatchProps['sort'] ?? null);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $statePatchProps['filter_presets'] ?? null);
        $this->assertArrayHasKey('search', $statePatchProps);
        $this->assertArrayHasKey('tab', $statePatchProps);

        $emptyBodyJson = $recorded[1][0]->body();
        $this->assertStringContainsString('"properties":{}', $emptyBodyJson);
        $this->assertStringNotContainsString('"properties":[]', $emptyBodyJson);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertSchemaHasNoPrunedKeywords(array $schema): void
    {
        $forbidden = [
            'minItems',
            'maxItems',
            'minLength',
            'maxLength',
            'format',
            'pattern',
            'minimum',
            'maximum',
            'exclusiveMinimum',
            'exclusiveMaximum',
            'multipleOf',
            'uniqueItems',
            'oneOf',
            'anyOf',
        ];

        $stack = [$schema];

        while ($stack !== []) {
            $node = array_pop($stack);

            if (! is_array($node)) {
                continue;
            }

            if (array_is_list($node)) {
                foreach ($node as $item) {
                    $stack[] = $item;
                }

                continue;
            }

            foreach ($forbidden as $keyword) {
                $this->assertArrayNotHasKey($keyword, $node, "Unexpected pruned schema keyword [{$keyword}] remained.");
            }

            foreach ($node as $key => $value) {
                if (in_array($key, ['properties', 'patternProperties', '$defs', 'definitions'], true) && is_array($value)) {
                    foreach ($value as $propSchema) {
                        $stack[] = $propSchema;
                    }
                } else {
                    $stack[] = $value;
                }
            }
        }
    }

    private function makeSchema(): AiTableSchema
    {
        return new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash123',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-08',
            searchEnabled: true,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [
                ['key' => 'order_number', 'label' => 'Order #', 'type' => 'text'],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'money'],
            ],
            sortableColumns: ['amount_cents'],
            maxSortColumns: 2,
            filters: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
            ],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [10, 25, 50],
            systemContext: 'Amounts are stored in cents.',
        );
    }

    private function makeQueryRequest(): AiQueryRequest
    {
        return new AiQueryRequest(
            tableName: 'orders',
            prompt: 'Show paid orders',
            schema: $this->makeSchema(),
            currentState: ['per_page' => 25],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        );
    }

    private function makeSummaryRequest(int $maxOutputTokens = 1024): AiSummaryRequest
    {
        return new AiSummaryRequest(
            tableName: 'orders',
            prompt: 'Focus on refunds',
            schema: $this->makeSchema(),
            activeState: ['filters' => ['status' => 'paid']],
            aggregates: new AiAggregateSnapshot(
                totalRows: 12,
                totalIsEstimate: false,
                totalCapped: false,
                summaries: ['amount_cents' => ['sum' => 54000, 'count' => 12]],
                groups: [],
                charts: [],
                tabCounts: [],
            ),
            sampleRows: [],
            maxOutputTokens: $maxOutputTokens,
        );
    }

    private function makeOutlierRequest(): AiOutlierInvestigationRequest
    {
        return new AiOutlierInvestigationRequest(
            tableName: 'orders',
            prompt: 'Find suspicious spikes',
            schema: $this->makeSchema(),
            activeState: [],
            profile: new AiDistributionProfile(
                totalRows: 25,
                profiledRows: 25,
                truncated: false,
                profileSource: 'sql',
                columns: [
                    new AiColumnDistribution(
                        key: 'amount_cents',
                        label: 'Amount',
                        kind: 'money',
                        nonNullCount: 25,
                        nullCount: 0,
                        nullRate: 0.0,
                        min: 1000,
                        max: 90000,
                        avg: 6500.0,
                        stddev: 12000.0,
                    ),
                ],
                crossColumnNullAnomalies: [],
            ),
            maxCards: 3,
            maxOutputTokens: 1024,
        );
    }

    private function makeImportRequest(bool $withSamples = false): AiImportAssistRequest
    {
        return new AiImportAssistRequest(
            tableName: 'orders',
            headers: ['Ord #', 'Total USD'],
            targetColumns: [
                ['key' => 'order_number', 'label' => 'Order Number', 'aliases' => ['Ord #'], 'required' => true, 'nullable' => false, 'type_hints' => ['string'], 'example' => 'ORD-1'],
                ['key' => 'amount_cents', 'label' => 'Amount (Cents)', 'aliases' => [], 'required' => false, 'nullable' => false, 'type_hints' => ['integer'], 'example' => '1500'],
            ],
            heuristicMapping: ['order_number' => 'Ord #'],
            sampleValuesByHeader: $withSamples ? ['Total USD' => ['$12.50', '$25.00']] : [],
            locale: 'en',
            maxOutputTokens: 1024,
        );
    }

    private function makeSavedViewRequest(): AiSavedViewRequest
    {
        return new AiSavedViewRequest(
            tableName: 'orders',
            prompt: 'Save Q4 Paid Orders in Finance',
            schema: $this->makeSchema(),
            currentState: ['filters' => [], 'per_page' => 10],
            currentUiState: ['columns' => ['visible' => ['order_number', 'amount_cents']]],
            viewContext: new AiSavedViewContext(
                activeViewId: null,
                activeViewState: null,
                existingViews: [],
                existingGroups: ['Finance'],
                canShare: true,
                canLock: false,
                allowColumnVisibility: true,
                allowColumnOrdering: true,
                allowColumnPinning: true,
                allowColumnResizing: true,
                ownedViewsCount: 0,
                maxViewsPerUser: 25,
                pinnableColumns: ['order_number', 'amount_cents'],
            ),
            maxOutputTokens: 1024,
        );
    }
}
