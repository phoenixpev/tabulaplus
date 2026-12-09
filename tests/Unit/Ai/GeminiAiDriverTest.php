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
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiColumnDistribution;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiOutlierInvestigationRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSavedViewContext;
use Tabula\Ai\DTO\AiSavedViewRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTableSchema;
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

        Http::assertSent(function (HttpClientRequest $sent) use ($request): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $expectedSchema = json_decode(json_encode($request->schema->toOutputJsonSchema(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

            return $sent->method() === 'POST'
                && $sent->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent'
                && ! str_contains($sent->url(), 'key=')
                && $sent->hasHeader('x-goog-api-key', 'secret-test-key-xyz')
                && $sent->hasHeader('X-Tabula-Gemini-Name', 'tabulaapp')
                && $sent->hasHeader('X-Tabula-Gemini-Project-Name', 'analytics')
                && $sent->hasHeader('X-Tabula-Gemini-Project-Number', '987654321')
                && ($data['contents'][0]['role'] ?? null) === 'user'
                && str_contains($systemText, 'orders')
                && ! str_contains($systemText, 'Show paid orders')
                && str_contains($userText, 'Show paid orders')
                && ($data['generationConfig']['temperature'] ?? null) === 0.2
                && ($data['generationConfig']['maxOutputTokens'] ?? null) === 1024
                && ($data['generationConfig']['responseMimeType'] ?? null) === 'application/json'
                && ($data['generationConfig']['responseJsonSchema'] ?? null) === $expectedSchema;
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
        $this->assertSame(2, $compareProps['limit']['minimum'] ?? null);
        $this->assertSame(5, $compareProps['limit']['maximum'] ?? null);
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

        Http::assertSent(function (HttpClientRequest $sent) use ($request): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $expectedSchema = json_decode(json_encode($request->schema->toSavedViewOutputJsonSchema($request->viewContext), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

            return $sent->hasHeader('x-goog-api-key', 'secret-saved-view-key')
                && str_contains($systemText, 'view_context')
                && ! str_contains($systemText, 'Save Q4 Paid Orders')
                && str_contains($userText, 'Save Q4 Paid Orders')
                && ($data['generationConfig']['responseJsonSchema'] ?? null) === $expectedSchema;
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
        $cardSchema = $schema['properties']['cards']['items'] ?? [];
        $this->assertSame(
            json_decode(json_encode($this->makeSchema()->toProposedStateJsonSchema(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
            $cardSchema['properties']['patch'] ?? null,
        );
        $this->assertSame(['order_number', 'amount_cents'], $cardSchema['properties']['column_keys']['items']['enum'] ?? null);
        $this->assertSame(3, $schema['properties']['cards']['maxItems'] ?? null);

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
