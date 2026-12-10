<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tabula\AbstractTable;
use Tabula\Ai\AiClarificationResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiClarificationOption;
use Tabula\Ai\DTO\AiClarificationPrompt;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ClarificationChipTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_driver_clarifications_assign_server_ids_truncate_and_sanitize(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->clarificationChips(true, confidenceThreshold: 0.6),
        );

        $proposal = $this->makeProposal($schema->schemaHash, confidence: 0.4, ambiguities: ['Which status?']);
        $longQuestion = str_repeat('Q', 200)."\x00\u{202E}";
        $longLabel = str_repeat('L', 80)."\x01";
        $longPatch = str_repeat('P', 150)."\u{202E}";

        $raw = [
            [
                'question' => $longQuestion,
                'options' => [
                    ['label' => $longLabel, 'prompt_patch' => $longPatch, 'state_patch' => ['filters' => ['status' => 'paid']]],
                    ['label' => 'Pending only', 'state_patch' => ['filters' => ['status' => 'pending']]],
                    ['label' => 'Search ACME', 'state_patch' => ['search' => 'ACME']],
                    ['label' => 'Sort newest', 'state_patch' => ['sort' => [['column' => 'order_number', 'direction' => 'DESC']]]],
                    ['label' => 'Fifth option dropped', 'prompt_patch' => 'extra'],
                ],
            ],
            [
                'question' => 'Which preset?',
                'options' => [
                    ['label' => 'Paid preset', 'state_patch' => ['filter_presets' => ['paid_only']]],
                    ['label' => 'Open tab', 'state_patch' => ['tab' => 'open']],
                ],
            ],
        ];

        $dropped = [];
        $prompts = (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $proposal,
            $raw,
            Request::create('/orders'),
            $dropped,
        );

        $this->assertCount(2, $prompts);
        $this->assertSame('clar-1', $prompts[0]->id);
        $this->assertSame(160, mb_strlen($prompts[0]->question));
        $this->assertCount(4, $prompts[0]->options);
        $this->assertSame('clar-1-a', $prompts[0]->options[0]->id);
        $this->assertSame('clar-1-b', $prompts[0]->options[1]->id);
        $this->assertSame('clar-1-c', $prompts[0]->options[2]->id);
        $this->assertSame('clar-1-d', $prompts[0]->options[3]->id);
        $this->assertSame(60, mb_strlen($prompts[0]->options[0]->label));
        $this->assertSame(120, mb_strlen((string) $prompts[0]->options[0]->promptPatch));
        $this->assertSame(['filters' => ['status' => 'paid']], $prompts[0]->options[0]->stateOverride);
        $this->assertSame(['sort' => [['column' => 'order_number', 'direction' => 'desc']]], $prompts[0]->options[3]->stateOverride);

        $this->assertSame('clar-2', $prompts[1]->id);
        $this->assertSame('clar-2-a', $prompts[1]->options[0]->id);
        $this->assertSame('clar-2-b', $prompts[1]->options[1]->id);
    }

    public function test_slices_to_max_questions_dedups_and_drops_single_option_questions(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->clarificationChips(true),
        );

        $proposal = $this->makeProposal($schema->schemaHash, confidence: 0.3);

        $twoValid = [
            ['label' => 'A', 'prompt_patch' => 'option A'],
            ['label' => 'B', 'prompt_patch' => 'option B'],
        ];

        $raw = [
            ['question' => 'Only one option', 'options' => [['label' => 'Lonely', 'prompt_patch' => 'x']]],
            ['question' => 'Q1', 'options' => $twoValid],
            ['question' => 'Q1', 'options' => $twoValid], // duplicate question
            ['question' => 'Q2', 'options' => $twoValid],
            ['question' => 'Q3', 'options' => $twoValid],
            ['question' => 'Q4', 'options' => $twoValid],
            ['question' => 'Q5', 'options' => $twoValid],
        ];

        $dropped = [];
        $prompts = (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $proposal,
            $raw,
            Request::create('/orders'),
            $dropped,
        );

        $this->assertCount(3, $prompts);
        $this->assertSame(['Q1', 'Q2', 'Q3'], array_map(static fn (AiClarificationPrompt $p): string => $p->question, $prompts));
        $this->assertSame(['clar-1', 'clar-2', 'clar-3'], array_map(static fn (AiClarificationPrompt $p): string => $p->id, $prompts));
    }

    public function test_state_patch_strips_unknown_fields_prototype_keys_and_disallowed_sorts(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->clarificationChips(true),
        );

        $proposal = $this->makeProposal($schema->schemaHash, confidence: 0.4);

        $raw = [
            [
                'question' => 'Clarify filter and sort?',
                'options' => [
                    [
                        'label' => 'Mixed valid and invalid',
                        'state_patch' => [
                            '__proto__' => ['polluted' => true],
                            'constructor' => 'bad',
                            'unknown_root' => 123,
                            'filters' => [
                                '__proto__' => 'bad',
                                'secret_col' => 'x',
                                'status' => 'paid',
                            ],
                            'sort' => [
                                ['column' => 'secret', 'direction' => 'asc'],
                                ['column' => 'order_number', 'direction' => 'asc'],
                            ],
                            'date_start' => '1969-01-01', // out of 1970..2100
                            'date_end' => '2026-05-10',
                            'date_period' => 'invalid_period',
                            'per_page' => 999,
                        ],
                    ],
                    [
                        'label' => 'Only invalid -> becomes no-op and is dropped',
                        'state_patch' => [
                            'filters' => ['nonexistent' => 'x'],
                            'sort' => [['column' => 'secret', 'direction' => 'desc']],
                        ],
                    ],
                    [
                        'label' => 'Valid fallback option',
                        'prompt_patch' => 'use pending status',
                    ],
                ],
            ],
        ];

        $dropped = [];
        $prompts = (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $proposal,
            $raw,
            Request::create('/orders'),
            $dropped,
        );

        $this->assertCount(1, $prompts);
        $this->assertCount(2, $prompts[0]->options);

        $override = $prompts[0]->options[0]->stateOverride;
        $this->assertSame([
            'filters' => ['status' => 'paid'],
            'sort' => [['column' => 'order_number', 'direction' => 'asc']],
            'date_end' => '2026-05-10',
        ], $override);

        $this->assertContains('clarifications.state_patch.__proto__', $dropped);
        $this->assertContains('clarifications.state_patch.constructor', $dropped);
        $this->assertContains('clarifications.state_patch.unknown_root', $dropped);
        $this->assertContains('clarifications.state_patch.filters.secret_col', $dropped);
        $this->assertContains('clarifications.state_patch.sort.secret', $dropped);
        $this->assertContains('clarifications.state_patch.date_start', $dropped);
        $this->assertContains('clarifications.state_patch.date_period', $dropped);
        $this->assertContains('clarifications.state_patch.per_page', $dropped);
    }

    public function test_state_patch_strips_bidi_on_dates_and_validates_filter_shapes_and_query_builder_fields(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                    NumberRangeFilter::make('amount_cents', 'Amount'),
                    QueryBuilderFilter::make('qb', 'Advanced')->fields([
                        RuleField::text('status', 'Status'),
                    ]),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->clarificationChips(true);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, Request::create('/orders'));
        $proposal = $this->makeProposal($schema->schemaHash, confidence: 0.4);

        $raw = [
            [
                'question' => 'Check validation?',
                'options' => [
                    [
                        'label' => 'Mixed filters and bidi date',
                        'state_patch' => [
                            'date_start' => "2026-05-01\u{202E}\x00",
                            'date_end' => "\u{202A}2026-05-10",
                            'filters' => [
                                'status' => 'paid',
                            ],
                        ],
                    ],
                    [
                        'label' => 'Invalid shapes and disallowed qb field',
                        'state_patch' => [
                            'filters' => [
                                'status' => ['unexpected' => 'array'],
                                'amount_cents' => ['min' => 500, 'max' => 100],
                                'qb' => [
                                    'combinator' => 'and',
                                    'rules' => [
                                        ['field' => 'secret_ssn', 'operator' => 'equals', 'value' => '123'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'label' => 'Valid qb rule',
                        'state_patch' => [
                            'filters' => [
                                'qb' => [
                                    'combinator' => 'and',
                                    'rules' => [
                                        ['field' => 'status', 'operator' => 'equals', 'value' => 'paid'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $dropped = [];
        $prompts = (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $proposal,
            $raw,
            Request::create('/orders'),
            $dropped,
        );

        $this->assertCount(1, $prompts);
        $this->assertCount(2, $prompts[0]->options);
        $this->assertSame('2026-05-01', $prompts[0]->options[0]->stateOverride['date_start']);
        $this->assertSame('2026-05-10', $prompts[0]->options[0]->stateOverride['date_end']);
        $this->assertSame(['filters' => ['status' => 'paid']], ['filters' => $prompts[0]->options[0]->stateOverride['filters']]);
        $this->assertArrayHasKey('qb', $prompts[0]->options[1]->stateOverride['filters']);

        $this->assertContains('clarifications.state_patch.filters.status', $dropped);
        $this->assertContains('clarifications.state_patch.filters.amount_cents', $dropped);
        $this->assertContains('clarifications.state_patch.filters.qb', $dropped);
    }

    public function test_deterministic_scale_skips_when_current_state_matches_and_appends_ambiguity_and_handles_array_prompt(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->unitGrounding(true)->clarificationChips(true),
        );

        // 1. Deterministic scale appends scale ambiguity when proposal->ambiguities is empty and handles non-string prompt safely
        $proposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 0.95,
            ambiguities: [],
            patch: ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
        );

        $dropped = [];
        $ambiguities = [];
        $prompts = (new AiClarificationResolver)->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            proposal: $proposal,
            rawClarifications: null,
            request: Request::create('/orders', 'POST', ['prompt' => ['nested' => 'array']]),
            droppedFields: $dropped,
            currentState: [],
            prompt: 'orders over 3000',
            ambiguities: $ambiguities,
        );

        $this->assertCount(1, $prompts);
        $this->assertNotEmpty($ambiguities);

        // 2. Option A re-submitted: currentState already has scaled value 300000 and AI echoes 300000 -> skipped (no 100x compounding!)
        $echoProposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 1.0,
            ambiguities: [],
            patch: ['filters' => ['amount_cents' => ['min' => 300000, 'max' => null]]],
        );
        $ambiguitiesAfterEcho = [];
        $echoPrompts = (new AiClarificationResolver)->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            proposal: $echoProposal,
            rawClarifications: null,
            request: Request::create('/orders'),
            droppedFields: $dropped,
            currentState: ['filters' => ['amount_cents' => ['min' => 300000, 'max' => null]]],
            prompt: 'orders over $3,000',
            ambiguities: $ambiguitiesAfterEcho,
        );

        $this->assertSame([], $echoPrompts);
        $this->assertSame([], $ambiguitiesAfterEcho);

        // 3. Option A already active (300000) and AI returns unscaled 3000 (whose scaled bound equals 300000) -> skipped!
        $unscaledProposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 0.95,
            ambiguities: [],
            patch: ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
        );
        $ambiguitiesAfterUnscaled = [];
        $unscaledPrompts = (new AiClarificationResolver)->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            proposal: $unscaledProposal,
            rawClarifications: null,
            request: Request::create('/orders'),
            droppedFields: $dropped,
            currentState: ['filters' => ['amount_cents' => ['min' => 300000, 'max' => null]]],
            prompt: 'orders over $3,000',
            ambiguities: $ambiguitiesAfterUnscaled,
        );

        $this->assertSame([], $unscaledPrompts);
        $this->assertSame([], $ambiguitiesAfterUnscaled);
    }

    public function test_deterministic_scale_clarification_emitted_and_skips_zero_unit_scale_or_overflow(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->unitGrounding(true)->clarificationChips(true),
        );

        // 1. filters.amount_cents = {min: 3000, max: null} on minor_unit_scale: 100
        $proposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 0.95,
            patch: ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
        );

        $dropped = [];
        $prompts = (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $proposal,
            null,
            Request::create('/orders'),
            $dropped,
        );

        $this->assertCount(1, $prompts);
        $this->assertSame('clar-1', $prompts[0]->id);
        $this->assertSame('Compare Amount against stored minor units or display units?', $prompts[0]->question);
        $this->assertCount(2, $prompts[0]->options);
        $this->assertSame('Use stored minor units: 3000 → 300000', $prompts[0]->options[0]->label);
        $this->assertSame(['filters' => ['amount_cents' => ['min' => 300000, 'max' => null]]], $prompts[0]->options[0]->stateOverride);
        $this->assertSame('Keep 3000 as the stored value', $prompts[0]->options[1]->label);
        $this->assertNull($prompts[0]->options[1]->stateOverride);
        $this->assertStringContainsString('already in major units', (string) $prompts[0]->options[1]->promptPatch);

        // 2. Bound 0 -> skipped
        $zeroProposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 0.95,
            patch: ['filters' => ['amount_cents' => ['min' => 0, 'max' => null]]],
        );
        $this->assertSame([], (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $zeroProposal,
            null,
            Request::create('/orders'),
            $dropped,
        ));

        // 3. Overflow -> skipped
        $overflowProposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 0.95,
            patch: ['filters' => ['amount_cents' => ['min' => PHP_INT_MAX, 'max' => null]]],
        );
        $this->assertSame([], (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $overflowProposal,
            null,
            Request::create('/orders'),
            $dropped,
        ));

        // 4. minor_unit_scale: 1 (e.g. JPY) -> skipped
        [$jpyTable, $jpyConfig, $jpyAiConfig, $jpySchema] = $this->buildFixture(
            AiConfig::make()->unitGrounding(true)->clarificationChips(true),
            jpy: true,
        );
        $jpyProposal = $this->makeProposal(
            $jpySchema->schemaHash,
            confidence: 0.95,
            patch: ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
        );
        $this->assertSame([], (new AiClarificationResolver)->resolve(
            $jpyTable,
            $jpyConfig,
            $jpyAiConfig,
            $jpySchema,
            $jpyProposal,
            null,
            Request::create('/orders'),
            $dropped,
        ));
    }

    public function test_number_range_filter_multiplier_avoids_double_scaling_clarification_and_exposes_multiplier_in_schema(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->unitGrounding(true)->clarificationChips(true),
            multiplier: 100,
        );

        $filtersByKey = array_column($schema->filters, null, 'key');
        $this->assertSame(100, $filtersByKey['amount_cents']['multiplier'] ?? null);

        [,,, $defaultSchema] = $this->buildFixture(
            AiConfig::make()->unitGrounding(true)->clarificationChips(true),
        );
        $defaultFiltersByKey = array_column($defaultSchema->filters, null, 'key');
        $this->assertArrayNotHasKey('multiplier', $defaultFiltersByKey['amount_cents'] ?? []);

        $proposal = $this->makeProposal(
            $schema->schemaHash,
            confidence: 0.95,
            ambiguities: [],
            patch: ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
        );

        $dropped = [];
        $ambiguities = [];
        $prompts = (new AiClarificationResolver)->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            proposal: $proposal,
            rawClarifications: null,
            request: Request::create('/orders'),
            droppedFields: $dropped,
            ambiguities: $ambiguities,
        );

        $this->assertSame([], $prompts);
        $this->assertSame([], $ambiguities);
    }

    public function test_gating_on_confidence_ambiguities_and_disabled_flag(): void
    {
        [$table, $config, $aiConfig, $schema] = $this->buildFixture(
            AiConfig::make()->clarificationChips(true, confidenceThreshold: 0.6),
        );

        $raw = [
            [
                'question' => 'Which one?',
                'options' => [
                    ['label' => 'Paid', 'state_patch' => ['filters' => ['status' => 'paid']]],
                    ['label' => 'Pending', 'state_patch' => ['filters' => ['status' => 'pending']]],
                ],
            ],
        ];

        $dropped = [];

        // Confidence 0.9 + no ambiguities + no scale filter -> []
        $highConf = $this->makeProposal($schema->schemaHash, confidence: 0.9, ambiguities: []);
        $this->assertSame([], (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $highConf,
            $raw,
            Request::create('/orders'),
            $dropped,
        ));

        // Confidence 0.5 < 0.6 -> emitted
        $lowConf = $this->makeProposal($schema->schemaHash, confidence: 0.5, ambiguities: []);
        $this->assertCount(1, (new AiClarificationResolver)->resolve(
            $table,
            $config,
            $aiConfig,
            $schema,
            $lowConf,
            $raw,
            Request::create('/orders'),
            $dropped,
        ));

        // Disabled flag -> driver-emitted clarifications recorded in dropped_fields and empty returned
        [$tableOff, $configOff, $aiConfigOff, $schemaOff] = $this->buildFixture(
            AiConfig::make()->clarificationChips(false),
        );
        $droppedOff = [];
        $offResult = (new AiClarificationResolver)->resolve(
            $tableOff,
            $configOff,
            $aiConfigOff,
            $schemaOff,
            $this->makeProposal($schemaOff->schemaHash, confidence: 0.3, ambiguities: ['unclear']),
            $raw,
            Request::create('/orders'),
            $droppedOff,
        );
        $this->assertSame([], $offResult);
        $this->assertContains('clarifications', $droppedOff);
    }

    public function test_cache_round_trip_and_malformed_entry_skipping(): void
    {
        $prompt = new AiClarificationPrompt(
            id: 'clar-1',
            question: 'Compare Amount against stored minor units or display units?',
            options: [
                new AiClarificationOption('clar-1-a', 'Use cents', null, ['filters' => ['amount_cents' => ['min' => 300000, 'max' => null]]]),
                new AiClarificationOption('clar-1-b', 'Keep stored', 'already in major units', null),
            ],
        );

        $proposal = (new AiQueryProposal(
            proposalId: 'p1',
            validatedState: new TableQueryState,
            patch: ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
            appliedChips: [],
            explanation: 'Filtered',
            confidence: 0.9,
            ambiguities: [],
            droppedFields: [],
            cached: false,
            schemaHash: 'hash-1',
        ))->withClarifications([$prompt]);

        $cacheArray = $proposal->toCacheArray();
        $this->assertArrayHasKey('clarifications', $cacheArray);
        $hydrated = AiClarificationPrompt::fromArray($cacheArray['clarifications'][0]);
        $this->assertNotNull($hydrated);
        $this->assertSame($prompt->toArray(), $hydrated->toArray());

        // Malformed entries skipped
        $this->assertNull(AiClarificationPrompt::fromArray(['id' => '', 'question' => 'q', 'options' => []]));
        $this->assertNull(AiClarificationPrompt::fromArray([
            'id' => 'clar-1',
            'question' => 'Valid question',
            'options' => [
                ['id' => 'clar-1-a', 'label' => 'Only one', 'prompt_patch' => 'p'],
                ['id' => 'clar-1-b', 'label' => 'No-op'], // dropped -> < 2 options
            ],
        ]));
        $this->assertNull(AiClarificationOption::fromArray([
            'id' => 'clar-1-a',
            'label' => 'Polluted',
            'state_override' => ['__proto__' => ['x' => 1]],
        ]));
    }

    public function test_gemini_driver_includes_clarifications_schema_and_parses_untrusted_response(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Unclear total column.',
                                'proposed_state' => ['filters' => ['status' => 'paid']],
                                'confidence' => 0.45,
                                'ambiguities' => ['Multiple total columns'],
                                'clarifications' => [
                                    [
                                        'question' => 'Which status?',
                                        'options' => [
                                            ['label' => 'Paid', 'state_patch' => ['filters' => ['status' => 'paid']]],
                                            ['label' => 'Pending', 'state_patch' => ['filters' => ['status' => 'pending']]],
                                        ],
                                    ],
                                ],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        [,,, $schema] = $this->buildFixture(
            AiConfig::make()->unitGrounding(true)->clarificationChips(true),
        );

        $driver = new GeminiAiDriver(apiKey: 'test-gemini-key');
        $response = $driver->translateQuery(new AiQueryRequest(
            tableName: 'orders',
            prompt: 'paid orders over 500',
            schema: $schema,
            currentState: [],
            mergeMode: 'merge',
            maxOutputTokens: 1024,
        ));

        $this->assertIsArray($response->proposedClarifications);
        $this->assertCount(1, $response->proposedClarifications);

        Http::assertSent(function ($httpRequest): bool {
            $body = json_decode($httpRequest->body(), true);
            $systemText = (string) ($body['systemInstruction']['parts'][0]['text'] ?? '');
            $responseSchema = $body['generationConfig']['responseJsonSchema'] ?? [];

            return str_contains($systemText, 'minor_unit_scale > 1')
                && str_contains($systemText, 'Clarification chips (clarifications)')
                && array_key_exists('clarifications', $responseSchema['properties'] ?? []);
        });
    }

    /**
     * @return array{0: AbstractTable<mixed>, 1: TableConfig, 2: AiConfig, 3: AiTableSchema}
     */
    private function buildFixture(AiConfig $aiConfig, bool $jpy = false, int|float $multiplier = 1): array
    {
        $table = new class($jpy, $multiplier) extends AbstractTable
        {
            public function __construct(
                private readonly bool $jpy,
                private readonly int|float $multiplier = 1,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number'])->maxLength(80);
            }

            public function columns(): array
            {
                $money = MoneyColumn::make('amount_cents', 'Amount');
                if ($this->jpy) {
                    $money->currency('JPY')->inCents(false);
                } else {
                    $money->inCents()->currency('USD');
                }

                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status')->sortable(),
                    $money->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                    NumberRangeFilter::make('amount_cents', 'Amount')->multiplier($this->multiplier),
                ];
            }

            public function tabs(): array
            {
                return [TableTab::make('open', 'Open')];
            }

            public function filterPresets(): array
            {
                return [FilterPreset::make('paid_only', 'Paid Only')];
            }

            public function groupByOptions(): array
            {
                return [RowGroup::make('status', 'Status')];
            }
        };

        $config = $table->resolveConfig();
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, Request::create('/orders'));

        return [$table, $config, $aiConfig, $schema];
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  list<string>  $ambiguities
     */
    private function makeProposal(
        string $schemaHash,
        float $confidence = 1.0,
        array $ambiguities = [],
        array $patch = ['filters' => ['status' => 'paid']],
    ): AiQueryProposal {
        return new AiQueryProposal(
            proposalId: 'prop-1',
            validatedState: new TableQueryState,
            patch: $patch,
            appliedChips: [],
            explanation: 'Explanation',
            confidence: $confidence,
            ambiguities: $ambiguities,
            droppedFields: [],
            cached: false,
            schemaHash: $schemaHash,
        );
    }
}
