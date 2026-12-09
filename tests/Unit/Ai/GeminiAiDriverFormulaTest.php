<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiFormulaRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\Formulas\SafeFormulaEngine;
use Tabula\Contracts\TableAiFormulaDriver;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Tests\TestCase;

final class GeminiAiDriverFormulaTest extends TestCase
{
    public function test_author_formula_sends_header_auth_formula_schema_in_system_instruction_and_draft_2020_12_schema(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'modelVersion' => 'gemini-3.5-flash-lite-001',
                'candidates' => [
                    [
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Planning formula...'],
                                [
                                    'text' => json_encode([
                                        'label' => 'Average Price per Item',
                                        'expression' => 'ROUND(IF(quantity > 0, total_price / quantity, NULL), 2)',
                                        'format' => 'money',
                                        'decimals' => 2,
                                        'currency_code' => 'USD',
                                        'prefix' => null,
                                        'suffix' => null,
                                        'sql_sortable' => true,
                                        'explanation' => 'Divides total_price by quantity when positive.',
                                        'confidence' => 0.96,
                                        'ambiguities' => [],
                                    ], JSON_THROW_ON_ERROR),
                                ],
                            ],
                        ],
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 210,
                    'candidatesTokenCount' => 65,
                    'totalTokenCount' => 275,
                ],
            ]),
        ]);

        $driver = new GeminiAiDriver(apiKey: 'secret-gemini-key');
        $this->assertInstanceOf(TableAiFormulaDriver::class, $driver);

        $schema = $this->makeFormulaSchema();
        $request = new AiFormulaRequest(
            tableName: 'orders',
            prompt: 'Average price per item formatted as USD currency',
            schema: $schema,
            existingFormula: [
                'label' => 'Avg Price',
                'expression' => 'total_price / quantity',
                'format' => 'number',
                'decimals' => 2,
                'sql_sortable' => true,
            ],
        );

        $response = $driver->authorFormula($request);

        $this->assertInstanceOf(AiFormulaDriverResponse::class, $response);
        $this->assertSame('Average Price per Item', $response->label);
        $this->assertSame('ROUND(IF(quantity > 0, total_price / quantity, NULL), 2)', $response->expression);
        $this->assertSame('money', $response->format);
        $this->assertSame(2, $response->decimals);
        $this->assertSame('USD', $response->currencyCode);
        $this->assertNull($response->prefix);
        $this->assertNull($response->suffix);
        $this->assertTrue($response->sqlSortable);
        $this->assertSame('Divides total_price by quantity when positive.', $response->explanation);
        $this->assertSame(0.96, $response->confidence);
        $this->assertSame([], $response->ambiguities);
        $this->assertSame(275, $response->usage?->totalTokens);
        $this->assertSame('gemini-3.5-flash-lite-001', $response->model);

        Http::assertSent(function (HttpClientRequest $httpRequest): bool {
            $this->assertTrue($httpRequest->hasHeader('x-goog-api-key', 'secret-gemini-key'));
            $this->assertStringNotContainsString('secret-gemini-key', $httpRequest->url());

            $body = $httpRequest->data();
            $systemText = (string) ($body['systemInstruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');
            $jsonSchema = $body['generationConfig']['responseJsonSchema'] ?? [];

            $this->assertStringContainsString('formula_schema', $systemText);
            $this->assertStringContainsString('DAYS_BETWEEN', $systemText);
            $this->assertStringContainsString('total_price', $systemText);
            $this->assertStringNotContainsString('sample_rows', $systemText);
            $this->assertStringNotContainsString('sample_rows', $userText);

            $userDecoded = json_decode($userText, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('Average price per item formatted as USD currency', $userDecoded['prompt']);
            $this->assertSame('Avg Price', $userDecoded['existing_formula']['label']);

            $this->assertSame('https://json-schema.org/draft/2020-12/schema', $jsonSchema['$schema'] ?? null);
            $this->assertFalse($jsonSchema['additionalProperties'] ?? true);
            $this->assertContains('expression', $jsonSchema['required'] ?? []);

            return true;
        });
    }

    public function test_author_formula_handles_missing_key_blocked_finish_reason_and_malformed_json(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [
                        [
                            'finishReason' => 'SAFETY',
                            'content' => ['parts' => []],
                        ],
                    ],
                ])
                ->push([
                    'candidates' => [
                        [
                            'finishReason' => 'STOP',
                            'content' => ['parts' => [['text' => '{"label": "Only label"}']]],
                        ],
                    ],
                ])
                ->push([
                    'candidates' => [
                        [
                            'finishReason' => 'STOP',
                            'content' => ['parts' => [['text' => '{broken json']]],
                        ],
                    ],
                ]),
        ]);

        $request = new AiFormulaRequest(
            tableName: 'orders',
            prompt: 'Compute margin',
            schema: $this->makeFormulaSchema(),
        );

        try {
            (new GeminiAiDriver(apiKey: ''))->authorFormula($request);
            $this->fail('Expected AiDriverUnavailableException when API key is blank.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('missing_api_key', $e->reason);
        }

        $driver = new GeminiAiDriver(apiKey: 'secret-key');

        foreach (['safety_blocked', 'invalid_response', 'invalid_response'] as $expectedReason) {
            try {
                $driver->authorFormula($request);
                $this->fail("Expected AiProposalException ({$expectedReason}).");
            } catch (AiProposalException $e) {
                $this->assertSame(502, $e->httpStatus);
                $this->assertSame('ai_driver_error', $e->errorCode);
                $this->assertSame($expectedReason, $e->reason);
            }
        }
    }

    public function test_ai_table_schema_preserves_exact_to_array_parity_when_formula_schema_is_null(): void
    {
        $schema = new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'abc',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            searchEnabled: true,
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
            systemContext: null,
        );

        $array = $schema->toArray();
        $this->assertArrayNotHasKey('formula_schema', $array);
    }

    private function makeFormulaSchema(): AiTableSchema
    {
        return new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'formula-hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            searchEnabled: false,
            structuredSearch: false,
            searchMaxLength: 0,
            columns: [],
            sortableColumns: [],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [],
            systemContext: null,
            formulaSchema: [
                'referenceable_columns' => [
                    ['key' => 'total_price', 'label' => 'Total Price', 'value_type' => 'money', 'sql_compilable' => true],
                    ['key' => 'quantity', 'label' => 'Quantity', 'value_type' => 'number', 'sql_compilable' => true],
                ],
                'functions' => SafeFormulaEngine::functionCatalog(),
                'allow_sql_sort' => true,
                'max_expression_length' => 1024,
                'max_ast_depth' => 12,
                'max_ast_nodes' => 64,
                'default_currency' => 'USD',
            ],
        );
    }
}
