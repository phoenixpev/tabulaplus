<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiFormattingRequest;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Contracts\ConditionalFormattingAiDriver;
use Tabula\Contracts\TableAiDriver;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Tests\TestCase;

final class GeminiAiFormattingDriverTest extends TestCase
{
    public function test_implements_conditional_formatting_interface_and_validates_preflight(): void
    {
        Http::fake();

        $driver = new GeminiAiDriver(apiKey: '   ');
        $this->assertInstanceOf(TableAiDriver::class, $driver);
        $this->assertInstanceOf(ConditionalFormattingAiDriver::class, $driver);

        $request = $this->makeRequest();

        try {
            $driver->proposeFormattingRules($request);
            $this->fail('Expected AiDriverUnavailableException when API key is blank.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame('gemini', $e->provider);
            $this->assertSame('missing_api_key', $e->reason);
        }

        try {
            (new GeminiAiDriver(apiKey: 'test-key', baseUrl: 'http://insecure.example.com'))->proposeFormattingRules($request);
            $this->fail('Expected InvalidArgumentException for non-HTTPS baseUrl.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            (new GeminiAiDriver(apiKey: 'test-key', model: '../bad-model'))->proposeFormattingRules($request);
            $this->fail('Expected InvalidArgumentException for invalid model.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        Http::assertNothingSent();
    }

    public function test_propose_formatting_rules_sends_structured_schema_and_parses_response(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Internal reasoning'],
                                [
                                    'text' => json_encode([
                                        'explanation' => 'Highlighted pending orders over $50.',
                                        'proposed_rules' => [
                                            [
                                                'name' => 'High pending orders',
                                                'enabled' => true,
                                                'scope' => 'row',
                                                'target_column' => null,
                                                'condition' => [
                                                    'combinator' => 'and',
                                                    'rules' => [
                                                        [
                                                            'field' => 'status',
                                                            'operator' => 'equals',
                                                            'value_type' => 'literal',
                                                            'value' => 'pending',
                                                        ],
                                                        [
                                                            'field' => 'amount_cents',
                                                            'operator' => 'gt',
                                                            'value_type' => 'literal',
                                                            'value' => 5000,
                                                        ],
                                                    ],
                                                ],
                                                'style' => [
                                                    'tone' => 'danger',
                                                    'palette' => null,
                                                    'emphasis' => 'tinted',
                                                    'font_weight' => 'semibold',
                                                    'text_decoration' => null,
                                                    'indicator' => [
                                                        'type' => 'icon',
                                                        'icon' => 'alertCircle',
                                                        'label' => null,
                                                    ],
                                                    'tooltip' => 'Pending high value order',
                                                ],
                                            ],
                                        ],
                                        'confidence' => 0.94,
                                        'ambiguities' => [],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 140,
                    'candidatesTokenCount' => 65,
                    'totalTokenCount' => 205,
                ],
                'modelVersion' => 'gemini-3.5-flash-lite-001',
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-gemini-fmt-key');
        $request = $this->makeRequest();
        $response = $driver->proposeFormattingRules($request);

        $this->assertCount(1, $response->proposedRules);
        $this->assertSame('High pending orders', $response->proposedRules[0]['name']);
        $this->assertSame('Highlighted pending orders over $50.', $response->explanation);
        $this->assertSame(0.94, $response->confidence);
        $this->assertSame([], $response->ambiguities);
        $this->assertSame(140, $response->usage?->inputTokens);
        $this->assertSame(65, $response->usage?->outputTokens);
        $this->assertSame(205, $response->usage?->totalTokens);
        $this->assertSame('gemini-3.5-flash-lite-001', $response->model);

        Http::assertSent(static function (HttpClientRequest $sent) use ($request): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $expectedSchema = json_decode(
                json_encode($request->schema->toOutputJsonSchema($request->maxProposedRules), JSON_THROW_ON_ERROR),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            return $sent->hasHeader('x-goog-api-key', 'secret-gemini-fmt-key')
                && ! str_contains($sent->url(), 'key=')
                && str_contains($systemText, 'conditional formatting rule author')
                && ! str_contains($systemText, 'Highlight pending orders')
                && str_contains($userText, 'Highlight pending orders')
                && ($data['generationConfig']['responseJsonSchema'] ?? null) === $expectedSchema;
        });
    }

    public function test_handles_safety_block_invalid_payload_rate_limit_and_scrubs_api_key_on_failure(): void
    {
        $secretKey = 'secret-formatting-key-987';
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'SAFETY',
                    'content' => ['parts' => [['text' => '{}']]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => json_encode(['explanation' => 'Missing rules'], JSON_THROW_ON_ERROR)]]],
                ]],
            ], 200)
            ->push(['error' => ['message' => 'Quota exceeded']], 429, ['Retry-After' => '12'])
            ->push(['error' => ['message' => "Server error {$secretKey}"]], 500);

        $driver = new GeminiAiDriver(apiKey: $secretKey);
        $request = $this->makeRequest();

        try {
            $driver->proposeFormattingRules($request);
            $this->fail('Expected AiProposalException on SAFETY finish reason.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('safety_blocked', $e->reason);
        }

        try {
            $driver->proposeFormattingRules($request);
            $this->fail('Expected AiProposalException on missing proposed_rules.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertSame('invalid_response', $e->reason);
        }

        try {
            $driver->proposeFormattingRules($request);
            $this->fail('Expected AiRateLimitException on 429.');
        } catch (AiRateLimitException $e) {
            $this->assertSame(12, $e->retryAfter);
        }

        try {
            $driver->proposeFormattingRules($request);
            $this->fail('Expected AiProposalException on 500.');
        } catch (AiProposalException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertStringNotContainsString($secretKey, (string) $e->detail);
        }
    }

    private function makeRequest(): AiFormattingRequest
    {
        $schema = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            fields: [
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'enum',
                    'operators' => ['equals', 'not_equals', 'in'],
                    'column_compare_operators' => ['equals'],
                ],
                [
                    'key' => 'amount_cents',
                    'label' => 'Amount',
                    'type' => 'number',
                    'operators' => ['gt', 'gte', 'lt', 'lte'],
                    'column_compare_operators' => ['gt', 'lt'],
                    'multiplier' => 100,
                ],
            ],
            maxRules: 20,
            maxConditionDepth: 2,
            maxPredicatesPerRule: 10,
            schemaHash: 'schema-hash-fmt-1',
        );

        return new AiFormattingRequest(
            tableName: 'orders',
            prompt: 'Highlight pending orders over $50 in red',
            schema: $schema,
            existingRules: [],
            mergeMode: 'merge',
            maxProposedRules: 10,
            maxOutputTokens: 1024,
        );
    }
}
