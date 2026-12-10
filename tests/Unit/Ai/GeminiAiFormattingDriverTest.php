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

        Http::assertSent(function (HttpClientRequest $sent): bool {
            $data = $sent->data();
            $systemText = (string) ($data['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($data['contents'][0]['parts'][0]['text'] ?? '');
            $schema = $data['generationConfig']['responseJsonSchema'] ?? null;

            $this->assertTrue($sent->hasHeader('x-goog-api-key', 'secret-gemini-fmt-key'));
            $this->assertStringNotContainsString('key=', $sent->url());
            $this->assertStringContainsString('conditional formatting rule author', $systemText);
            $this->assertStringNotContainsString('Highlight pending orders', $systemText);
            $this->assertStringContainsString('Highlight pending orders', $userText);
            $this->assertIsArray($schema);
            $this->assertSame(['explanation', 'proposed_rules', 'confidence', 'ambiguities'], $schema['required'] ?? null);

            $ruleProps = $schema['properties']['proposed_rules']['items']['properties'] ?? [];
            $this->assertSame(['type' => ['string', 'null']], $ruleProps['target_column'] ?? null);
            $this->assertSame(['cell', 'row'], $ruleProps['scope']['enum'] ?? null);

            $condition = $ruleProps['condition'] ?? [];
            $this->assertSame(['combinator', 'rules'], $condition['required'] ?? null);
            $this->assertSame(['and', 'or'], $condition['properties']['combinator']['enum'] ?? null);

            $condItemProps = $condition['properties']['rules']['items']['properties'] ?? [];
            $this->assertSame(
                ['field', 'operator', 'value_type', 'value', 'compare_column', 'combinator', 'rules'],
                array_keys($condItemProps),
            );
            $this->assertSame(['type' => 'string'], $condItemProps['field'] ?? null);
            $this->assertSame(['type' => 'string'], $condItemProps['operator'] ?? null);
            $this->assertSame(['literal', 'column'], $condItemProps['value_type']['enum'] ?? null);
            $this->assertSame(['type' => ['string', 'null']], $condItemProps['compare_column'] ?? null);

            $styleProps = $ruleProps['style']['properties'] ?? [];
            $this->assertSame(['success', 'info', 'warning', 'danger', 'neutral', 'muted', null], $styleProps['tone']['enum'] ?? null);
            $this->assertSame(['emerald', 'sky', 'amber', 'rose', 'indigo', 'violet', 'teal', 'slate', null], $styleProps['palette']['enum'] ?? null);
            $this->assertSame(['subtle', 'tinted', 'border_start'], $styleProps['emphasis']['enum'] ?? null);
            $this->assertSame(['normal', 'medium', 'semibold', 'bold', null], $styleProps['font_weight']['enum'] ?? null);
            $this->assertSame(['none', 'line_through', 'underline', null], $styleProps['text_decoration']['enum'] ?? null);
            $this->assertSame(['dot', 'icon', 'badge'], $styleProps['indicator']['properties']['type']['enum'] ?? null);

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
                foreach (['minItems', 'maxItems', 'minLength', 'maxLength', 'minimum', 'maximum', 'anyOf', 'oneOf'] as $prunedKey) {
                    $this->assertArrayNotHasKey($prunedKey, $node);
                }
                foreach ($node as $key => $value) {
                    if ($key === 'properties' && is_array($value)) {
                        foreach ($value as $propSchema) {
                            $stack[] = $propSchema;
                        }
                    } else {
                        $stack[] = $value;
                    }
                }
            }

            return true;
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

    public function test_formatting_schema_simplifies_depth_1_depth_3_and_empty_fields_safely(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'explanation' => 'No rules.',
                            'proposed_rules' => [],
                            'confidence' => 0.9,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ], 200),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-fmt-depth-key');

        // 1. Depth 1 (no anyOf in DTO schema) with cell scope & column comparison enabled.
        $depth1Schema = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            fields: [
                ['key' => 'status', 'label' => 'Status', 'type' => 'enum', 'operators' => ['equals'], 'column_compare_operators' => ['equals']],
            ],
            allowRowScope: true,
            allowCellScope: true,
            allowColumnComparison: true,
            maxConditionDepth: 1,
            maxPredicatesPerRule: 5,
            schemaHash: 'fmt_d1',
        );

        // 2. Depth 3 (nested 3-level anyOf in DTO schema).
        $depth3Schema = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            fields: [
                ['key' => 'status', 'label' => 'Status', 'type' => 'enum', 'operators' => ['equals'], 'column_compare_operators' => ['equals']],
                ['key' => 'amount_cents', 'label' => 'Amount', 'type' => 'number', 'operators' => ['gt'], 'column_compare_operators' => ['gt']],
            ],
            allowRowScope: true,
            allowCellScope: true,
            allowColumnComparison: true,
            maxConditionDepth: 3,
            maxPredicatesPerRule: 20,
            schemaHash: 'fmt_d3',
        );

        // 3. Empty fields even with cell scope & column comparison enabled -> target_column/compare_column stay null.
        $emptyFieldsSchema = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            fields: [],
            allowRowScope: true,
            allowCellScope: true,
            allowColumnComparison: true,
            maxConditionDepth: 2,
            maxPredicatesPerRule: 5,
            schemaHash: 'fmt_empty',
        );

        foreach ([$depth1Schema, $depth3Schema, $emptyFieldsSchema] as $schema) {
            $driver->proposeFormattingRules(new AiFormattingRequest(
                tableName: 'orders',
                prompt: 'Highlight high orders',
                schema: $schema,
                existingRules: [],
                mergeMode: 'merge',
                maxProposedRules: 5,
                maxOutputTokens: 1024,
            ));
        }

        $recorded = Http::recorded();
        $this->assertCount(3, $recorded);

        foreach ([0, 1] as $idx) {
            $sentSchema = $recorded[$idx][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
            $ruleProps = $sentSchema['properties']['proposed_rules']['items']['properties'] ?? [];
            $this->assertSame(['type' => ['string', 'null']], $ruleProps['target_column'] ?? null);
            $condItemProps = $ruleProps['condition']['properties']['rules']['items']['properties'] ?? [];
            $this->assertSame(['literal', 'column'], $condItemProps['value_type']['enum'] ?? null);
            $this->assertSame(['type' => ['string', 'null']], $condItemProps['compare_column'] ?? null);
            $this->assertArrayNotHasKey('anyOf', $ruleProps['condition']['properties']['rules']['items'] ?? []);
            $this->assertArrayNotHasKey('maxItems', $sentSchema['properties']['proposed_rules'] ?? []);
            $this->assertArrayNotHasKey('minItems', $ruleProps['condition']['properties']['rules'] ?? []);
        }

        $emptyRuleProps = $recorded[2][0]->data()['generationConfig']['responseJsonSchema']['properties']['proposed_rules']['items']['properties'] ?? [];
        $this->assertSame(['type' => 'null'], $emptyRuleProps['target_column'] ?? null);
        $this->assertSame(['type' => 'null'], $emptyRuleProps['condition']['properties']['rules']['items']['properties']['compare_column'] ?? null);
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
