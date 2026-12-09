<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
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

final class AiMultiLanguageValidatorTest extends TestCase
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

    public function test_dtos_preserve_feat09_serialization_when_disabled_and_emit_fields_when_enabled(): void
    {
        $schema = (new AiSchemaSanitizer)->buildSchema(
            $this->makeTable(),
            $this->makeTable()->resolveConfig(),
            AiConfig::make(),
            Request::create('/orders'),
        );

        $disabledQueryReq = new AiQueryRequest('orders', 'paid', $schema, [], 'merge', 1024);
        $this->assertArrayNotHasKey('response_locale', $disabledQueryReq->toArray());
        $this->assertArrayNotHasKey('multi_language', $disabledQueryReq->toArray());

        $enabledQueryReq = new AiQueryRequest('orders', 'paid', $schema, [], 'merge', 1024, 'ar', true, 'match_prompt', ['en', 'ar']);
        $this->assertSame('ar', $enabledQueryReq->toArray()['response_locale']);
        $this->assertTrue($enabledQueryReq->toArray()['multi_language']);
        $this->assertSame('match_prompt', $enabledQueryReq->toArray()['response_locale_mode']);
        $this->assertSame(['en', 'ar'], $enabledQueryReq->toArray()['allowed_response_locales']);

        $snapshot = new AiAggregateSnapshot(10, false, false, [], [], [], []);
        $disabledSummaryReq = new AiSummaryRequest('orders', null, $schema, [], $snapshot, [], 1024);
        $this->assertArrayNotHasKey('response_locale', $disabledSummaryReq->toArray());
        $this->assertArrayNotHasKey('multi_language', $disabledSummaryReq->toArray());

        $enabledSummaryReq = new AiSummaryRequest('orders', 'focus', $schema, [], $snapshot, [], 1024, 'he', true, 'table_locale', ['he']);
        $this->assertSame('he', $enabledSummaryReq->toArray()['response_locale']);
        $this->assertTrue($enabledSummaryReq->toArray()['multi_language']);

        $plainDriverQuery = new AiQueryDriverResponse([], 'ok');
        $this->assertArrayNotHasKey('response_locale', $plainDriverQuery->toArray());
        $langDriverQuery = new AiQueryDriverResponse([], 'ok', 0.9, [], null, null, 'es');
        $this->assertSame('es', $langDriverQuery->toArray()['response_locale']);

        $plainDriverSummary = new AiSummaryDriverResponse('h', []);
        $this->assertArrayNotHasKey('response_locale', $plainDriverSummary->toArray());
        $langDriverSummary = new AiSummaryDriverResponse('h', [], [], [], null, null, 'ar');
        $this->assertSame('ar', $langDriverSummary->toArray()['response_locale']);

        $plainProposal = new AiQueryProposal('01', new TableQueryState, [], [], 'ok', 1.0, [], [], false, 'h');
        $this->assertArrayNotHasKey('response_locale', $plainProposal->toArray());
        $this->assertArrayNotHasKey('response_dir', $plainProposal->toArray());

        $langProposal = new AiQueryProposal('01', new TableQueryState, [], [], 'ok', 1.0, [], [], false, 'h', null, 'ar', 'rtl');
        $this->assertSame('ar', $langProposal->toArray()['response_locale']);
        $this->assertSame('rtl', $langProposal->toArray()['response_dir']);
        $cachedProposal = $langProposal->withCached(true);
        $this->assertTrue($cachedProposal->cached);
        $this->assertSame('ar', $cachedProposal->responseLocale);
        $this->assertSame('rtl', $cachedProposal->responseDir);
    }

    public function test_validates_canonical_patch_from_multilingual_prompt_and_strips_bidi_overrides(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->multiLanguage(true, 'match_prompt');
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [
                    'filters' => [
                        'status' => 'pending',
                        'currency' => 'USD',
                        'amount_cents' => ['min' => 500, 'max' => null],
                    ],
                    'sort' => [
                        ['column' => 'amount_cents', 'direction' => 'desc'],
                    ],
                ],
                explanation: "\u{202E}تمت تصفية الطلبات المعلقة\u{202C}\x00",
                confidence: 0.95,
                ambiguities: ["\u{2066}توضيح\u{2069}\x07"],
                responseLocale: 'ar',
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            cached: false,
            effectiveResponseLocale: 'ar',
            effectiveResponseDir: 'rtl',
        );

        $this->assertSame('pending', $proposal->validatedState->filters['status']);
        $this->assertSame('USD', $proposal->validatedState->filters['currency']);
        $this->assertSame('desc', $proposal->validatedState->sort[0]->direction);
        $this->assertSame('تمت تصفية الطلبات المعلقة', $proposal->explanation);
        $this->assertSame(['توضيح'], $proposal->ambiguities);
        $this->assertSame('ar', $proposal->responseLocale);
        $this->assertSame('rtl', $proposal->responseDir);
        $this->assertSame('ar', $proposal->toArray()['response_locale']);
        $this->assertSame('rtl', $proposal->toArray()['response_dir']);

        // When multiLanguage is disabled, response_locale/dir are never emitted on proposal.
        $disabledProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: AiConfig::make(),
            schema: (new AiSchemaSanitizer)->buildSchema($table, $config, AiConfig::make(), $request),
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Paid',
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            cached: false,
            effectiveResponseLocale: 'ar',
            effectiveResponseDir: 'rtl',
        );

        $this->assertNull($disabledProposal->responseLocale);
        $this->assertArrayNotHasKey('response_locale', $disabledProposal->toArray());
        $this->assertArrayNotHasKey('response_dir', $disabledProposal->toArray());
    }

    public function test_deterministically_drops_translated_keys_directions_and_enum_labels(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->multiLanguage(true, 'match_prompt');
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [
                    'filtros' => ['status' => 'paid'],
                    'filters' => [
                        'estado' => 'pending',
                        'status' => 'Pendiente', // Translated label instead of canonical 'pending'
                        'currency' => 'USD', // Valid canonical value survives
                    ],
                    'sort' => [
                        ['column' => 'الإجمالي', 'direction' => 'desc'],
                        ['column' => 'amount_cents', 'direction' => 'descendente'],
                    ],
                    'tab' => 'Pagado',
                    'group_by' => 'Estado',
                    'mode' => 'Tabla',
                ],
                explanation: 'Partial translated hallucinations.',
                responseLocale: 'es',
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            cached: false,
            effectiveResponseLocale: 'es',
            effectiveResponseDir: 'ltr',
        );

        $this->assertSame(['filters' => ['currency' => 'USD']], $proposal->patch);
        $this->assertSame('USD', $proposal->validatedState->filters['currency']);
        $this->assertNull($proposal->validatedState->filters['status']);

        foreach (['filtros', 'filters.estado', 'filters.status', 'sort.الإجمالي', 'sort.amount_cents', 'tab', 'group_by', 'mode'] as $dropped) {
            $this->assertContains($dropped, $proposal->droppedFields);
        }

        // All-translated proposal with zero valid fields throws AiProposalException (422 ai_proposal_empty).
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [
                        'filters' => ['estado' => 'pending', 'status' => 'معلق'],
                        'sort' => [['column' => 'amount_cents', 'direction' => 'تنازلي']],
                    ],
                    explanation: 'Invalid translated output',
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException::emptyProposal().');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('filters.estado', $e->droppedFields);
            $this->assertContains('filters.status', $e->droppedFields);
            $this->assertContains('sort.amount_cents', $e->droppedFields);
        }
    }

    public function test_localizes_applied_chips_using_explicit_schema_locale_without_mutating_global_locale(): void
    {
        app('translator')->addLines([
            'tabula.ai.chip_search' => 'Buscar',
            'tabula.ai.chip_cleared' => 'Limpiado',
            'tabula.ai.chip_sort_asc' => 'Ascendente',
            'tabula.ai.chip_sort_desc' => 'Descendente',
            'tabula.ai.chip_tab' => 'Pestaña',
            'tabula.ai.chip_preset' => 'Preajuste',
            'tabula.ai.chip_group_by' => 'Agrupar por',
            'tabula.ai.chip_view' => 'Vista',
            'tabula.ai.chip_date_window' => 'Ventana de fechas',
            'tabula.ai.chip_date_range_to' => ':from hasta :to',
            'tabula.ai.chip_rule_singular' => '1 regla',
            'tabula.ai.chip_rule_plural' => ':count reglas',
            'tabula.filters.yes' => 'Sí',
            'tabula.filters.no' => 'No',
            'tabula.filters.presets.last_30_days' => 'Últimos 30 días',
        ], 'es', 'tabula');

        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->multiLanguage(true, 'match_prompt');
        $request = Request::create('/orders/ai/query', 'POST');

        // Build schema under Spanish locale, then reset global locale to English before validating!
        app()->setLocale('es');
        $esSchema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        app()->setLocale('en');

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $esSchema,
            response: new AiQueryDriverResponse(
                proposedState: [
                    'search' => null,
                    'filters' => [
                        'is_priority' => true,
                        'ordered_at' => ['preset' => 'last_30_days'],
                        'qb' => [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'order_number', 'operator' => 'contains', 'value' => 'ORD'],
                            ],
                        ],
                    ],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                    'tab' => 'paid',
                    'filter_presets' => ['recent'],
                    'group_by' => 'status',
                    'mode' => 'table',
                    'date_start' => '2026-01-01',
                    'date_end' => '2026-01-31',
                ],
                explanation: 'Aplicados filtros.',
                responseLocale: 'es',
            ),
            currentState: ['search' => 'old'],
            mergeMode: 'merge',
            request: $request,
            cached: false,
            effectiveResponseLocale: 'es',
            effectiveResponseDir: 'ltr',
        );

        // Global app locale MUST remain untouched ('en') — Octane safety!
        $this->assertSame('en', app()->getLocale());

        $chipsByKey = [];
        foreach ($proposal->appliedChips as $chip) {
            $chipsByKey["{$chip['type']}:{$chip['key']}"] = $chip;
        }

        $this->assertSame('Buscar', $chipsByKey['search:search']['label']);
        $this->assertSame('Limpiado', $chipsByKey['search:search']['value_label']);
        $this->assertSame('Sí', $chipsByKey['filter:is_priority']['value_label']);
        $this->assertSame('Últimos 30 días', $chipsByKey['filter:ordered_at']['value_label']);
        $this->assertSame('1 regla', $chipsByKey['filter:qb']['value_label']);
        $this->assertSame('Descendente', $chipsByKey['sort:amount_cents']['value_label']);
        $this->assertSame('Pestaña', $chipsByKey['tab:paid']['label']);
        $this->assertSame('Preajuste', $chipsByKey['preset:recent']['label']);
        $this->assertSame('Agrupar por', $chipsByKey['group_by:status']['label']);
        $this->assertSame('Vista', $chipsByKey['mode:table']['label']);
        $this->assertSame('Ventana de fechas', $chipsByKey['date_window:date_window']['label']);
        $this->assertSame('2026-01-01 hasta 2026-01-31', $chipsByKey['date_window:date_window']['value_label']);

        // Missing locale file falls back cleanly to English.
        app()->setLocale('xx');
        $fallbackSchema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        app()->setLocale('en');

        $fallbackProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $fallbackSchema,
            response: new AiQueryDriverResponse(
                proposedState: [
                    'search' => 'ORD',
                    'filters' => ['is_priority' => false],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'asc']],
                ],
                explanation: 'Fallback',
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame('Search', $fallbackProposal->appliedChips[0]['label']);
        $this->assertSame('No', $fallbackProposal->appliedChips[1]['value_label']);
        $this->assertSame('Asc', $fallbackProposal->appliedChips[2]['value_label']);
    }

    private function makeTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowMultiSort(true, maxColumns: 2)
                    ->perPageOptions([10, 25, 50]);
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                    BooleanFilter::make('is_priority'),
                    NumberRangeFilter::make('amount_cents'),
                    DateRangeFilter::make('ordered_at'),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
                    ]),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid'),
                ];
            }

            public function filterPresets(): array
            {
                return [
                    FilterPreset::make('recent', 'Recent'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                ];
            }
        };
    }
}
