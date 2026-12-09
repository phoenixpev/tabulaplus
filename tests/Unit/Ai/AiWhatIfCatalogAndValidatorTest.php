<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiWhatIfSimulationValidator;
use Tabula\Ai\AiWhatIfSqlCompiler;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Enums\OrderStatus;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiWhatIfCatalogAndValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_ai_config_what_if_defaults_clamping_and_sanitization(): void
    {
        $default = AiConfig::make();
        $this->assertFalse($default->allowsWhatIfSimulation());
        $this->assertFalse($default->isCapabilityEnabled('what_if_simulation'));
        $this->assertSame(120, $default->getWhatIfSimulationCacheTtlSeconds());
        $this->assertSame(25_000, $default->getWhatIfSimulationMaxRows());
        $this->assertSame(25, $default->getWhatIfSimulationMaxGroups());
        $this->assertSame([], $default->getWhatIfSimulationExcludedColumns());
        $this->assertSame([], $default->getWhatIfSimulationExamplePrompts());

        // Fallback to global cacheTtlSeconds when explicitWhatIfSimulationCacheTtlSeconds is false.
        $inheritedTtl = AiConfig::make()->cacheTtlSeconds(45);
        $this->assertSame(45, $inheritedTtl->getWhatIfSimulationCacheTtlSeconds());

        $configured = AiConfig::make()
            ->whatIfSimulation(true)
            ->cacheTtlSeconds(300)
            ->whatIfSimulationCacheTtlSeconds(60)
            ->whatIfSimulationMaxRows(5) // clamped min 100
            ->whatIfSimulationMaxGroups(500) // clamped max 100
            ->whatIfSimulationExcludeColumns(['cost_cents', 'cost_cents', ''])
            ->whatIfSimulationExamplePrompts([
                "  10% discount \x00 on Enterprise  ",
                '',
                str_repeat('a', 150),
                'P3',
                'P4',
                'P5',
                'P6',
                'P7_truncated_over_6',
            ]);

        $this->assertTrue($configured->allowsWhatIfSimulation());
        $this->assertSame(60, $configured->getWhatIfSimulationCacheTtlSeconds());
        $this->assertSame(100, $configured->getWhatIfSimulationMaxRows());
        $this->assertSame(100, $configured->getWhatIfSimulationMaxGroups());
        $this->assertSame(['cost_cents'], $configured->getWhatIfSimulationExcludedColumns());

        $prompts = $configured->getWhatIfSimulationExamplePrompts();
        $this->assertCount(6, $prompts);
        $this->assertSame('10% discount   on Enterprise', $prompts[0]);
        $this->assertSame(120, mb_strlen($prompts[1]));
    }

    public function test_catalog_enforces_strict_column_and_dimension_allowlist_and_builds_draft_2020_12_schema(): void
    {
        $table = $this->makeRichTable();
        $config = $table->resolveConfig();

        $aiDisabled = AiConfig::make()->excludeColumns(['global_excluded_num']);
        $aiEnabled = AiConfig::make()
            ->whatIfSimulation(true)
            ->excludeColumns(['global_excluded_num'])
            ->whatIfSimulationExcludeColumns(['sim_excluded_num', 'secret_currency_holder']);

        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $adminReq = Request::create('/orders');
        $adminReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'admin']));

        $sanitizer = new AiSchemaSanitizer;

        // Byte-for-byte FEAT-09 parity regardless of whatIfSimulation flag.
        $schemaOff = $sanitizer->buildSchema($table, $config, $aiDisabled, $viewerReq);
        $schemaOn = $sanitizer->buildSchema($table, $config, $aiEnabled, $viewerReq);
        $this->assertSame($schemaOff->toArray(), $schemaOn->toArray());
        $this->assertSame($schemaOff->schemaHash, $schemaOn->schemaHash);
        $this->assertSame($schemaOff->toOutputJsonSchema(), $schemaOn->toOutputJsonSchema());

        $viewerCatalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiEnabled, $viewerReq);
        $viewerColKeys = array_map(static fn ($c): string => $c->key, $viewerCatalog->columns);

        // Eligible columns for viewer:
        $this->assertSame([
            'amount_cents',
            'editable_price_cents',
            'editable_neg_cents',
            'editable_qty',
            'computed_sql',
            'computed_php',
            'closure_num',
            'relation_num',
        ], $viewerColKeys);

        // Excluded columns must never appear:
        foreach ([
            'secret_money',
            'hidden_num',
            'admin_only_num',
            'global_excluded_num',
            'sim_excluded_num',
            'money_with_masked_currency',
            'money_with_excluded_currency',
            'items_count',
            'payments_sum',
            'has_invoice',
            'is_priority',
            'ordered_at',
            'status',
            'order_number',
            'progress_pct',
        ] as $forbidden) {
            $this->assertNotContains($forbidden, $viewerColKeys, "Column [{$forbidden}] should be excluded.");
        }

        // Check allowNegative, editable, and executionStrategy flags:
        $amountCol = $viewerCatalog->findColumn('amount_cents');
        $this->assertNotNull($amountCol);
        $this->assertTrue($amountCol->allowNegative);
        $this->assertFalse($amountCol->editable);
        $this->assertSame('sql', $amountCol->executionStrategy);
        $this->assertSame(2, $amountCol->decimals);

        $editableMoney = $viewerCatalog->findColumn('editable_price_cents');
        $this->assertNotNull($editableMoney);
        $this->assertFalse($editableMoney->allowNegative);
        $this->assertTrue($editableMoney->editable);

        $editableNeg = $viewerCatalog->findColumn('editable_neg_cents');
        $this->assertNotNull($editableNeg);
        $this->assertTrue($editableNeg->allowNegative);

        $editableQty = $viewerCatalog->findColumn('editable_qty');
        $this->assertNotNull($editableQty);
        $this->assertFalse($editableQty->allowNegative); // min(0)
        $this->assertTrue($editableQty->editable);

        $this->assertSame('sql', $viewerCatalog->findColumn('computed_sql')?->executionStrategy);
        $this->assertSame('chunked_php', $viewerCatalog->findColumn('computed_php')?->executionStrategy);
        $this->assertSame('chunked_php', $viewerCatalog->findColumn('closure_num')?->executionStrategy);
        $this->assertSame('chunked_php', $viewerCatalog->findColumn('relation_num')?->executionStrategy);

        // Admin sees admin_only_num too (actor isolation in WeakMap cache).
        $adminCatalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiEnabled, $adminReq);
        $adminColKeys = array_map(static fn ($c): string => $c->key, $adminCatalog->columns);
        $this->assertContains('admin_only_num', $adminColKeys);

        // Dimensions: authorized RowGroup + visible EnumColumn/BooleanColumn (deduped by key, sensitive excluded).
        $dimKeys = array_map(static fn ($d): string => $d->key, $viewerCatalog->dimensions);
        $this->assertSame(['status', 'is_priority', 'relation_flag'], $dimKeys);
        $this->assertTrue($viewerCatalog->findDimension('status')?->isSqlGroupable());
        $this->assertTrue($viewerCatalog->findDimension('is_priority')?->isSqlGroupable());
        $this->assertFalse($viewerCatalog->findDimension('relation_flag')?->isSqlGroupable());

        // Draft 2020-12 JSON Schema verification.
        $jsonSchema = $viewerCatalog->toOutputJsonSchema($schemaOn);
        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $jsonSchema['$schema']);
        $this->assertFalse($jsonSchema['additionalProperties']);
        $this->assertSame($viewerColKeys, $jsonSchema['properties']['target_column']['enum']);
        $this->assertSame(AiWhatIfOperation::values(), $jsonSchema['properties']['operation']['enum']);
        $this->assertSame(['status', 'is_priority', 'relation_flag', null], $jsonSchema['properties']['group_by']['enum']);
        $this->assertFalse($jsonSchema['properties']['scope_patch']['additionalProperties']);
        $this->assertFalse($jsonSchema['properties']['scope_patch']['properties']['filters']['additionalProperties']);
    }

    public function test_validator_enforces_bounds_prototype_pollution_and_scope_validation(): void
    {
        $table = $this->makeRichTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->whatIfSimulation(true);
        $request = Request::create('/orders/ai/what-if', 'POST');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $catalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiConfig, $request);

        /** @var AiWhatIfSimulationValidator $validator */
        $validator = $this->app->make(AiWhatIfSimulationValidator::class);

        // 1. Valid spec + dropped invalid group_by & disallowed scope keys + non-negative auto-clamp.
        $spec = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            catalog: $catalog,
            response: new AiWhatIfSimulationDriverResponse(
                targetColumn: 'editable_price_cents',
                operation: 'add_constant',
                value: -5,
                clampMin: 10,
                clampMax: 2, // clamp_min > clamp_max -> both dropped + ambiguity
                scopeApplication: 'active_view',
                scopePatch: [
                    'filters' => ['status' => 'paid', 'unknown_filter' => 'x'],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                    'per_page' => 50,
                ],
                groupBy: 'nonexistent_dim',
                scenarioLabel: "  -\$5 on paid\x00  ",
                explanation: 'Discount paid rows by $5.',
                confidence: 1.4,
            ),
            rawCurrentState: ['filters' => ['is_priority' => true]],
            request: $request,
        );

        $this->assertSame('editable_price_cents', $spec->targetColumn);
        $this->assertSame(AiWhatIfOperation::AddConstant, $spec->operation);
        $this->assertSame('-5', $spec->valueDecimal);
        $this->assertSame('0', $spec->clampMinDecimal); // auto-clamped at 0 because !allowNegative
        $this->assertNull($spec->clampMaxDecimal);
        $this->assertNull($spec->groupBy);
        $this->assertSame(['filters' => ['status' => 'paid']], $spec->scopePatch);
        $this->assertSame(1.0, $spec->confidence);
        $this->assertContains('clamp_min', $spec->droppedFields);
        $this->assertContains('clamp_max', $spec->droppedFields);
        $this->assertContains('filters.unknown_filter', $spec->droppedFields);
        $this->assertContains('sort', $spec->droppedFields);
        $this->assertContains('per_page', $spec->droppedFields);
        $this->assertContains('group_by', $spec->droppedFields);
        $this->assertNotEmpty($spec->ambiguities);

        // 2. Reject invalid target column (422 ai_simulation_invalid_target).
        try {
            $validator->validate(
                $table,
                $config,
                $aiConfig,
                $schema,
                $catalog,
                new AiWhatIfSimulationDriverResponse('secret_money', 'discount_percent', 10),
                [],
                $request,
            );
            $this->fail('Expected AiProposalException for invalid target.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_simulation_invalid_target', $e->errorCode);
        }

        // 3. Reject invalid operation (422 ai_simulation_invalid_operation).
        try {
            $validator->validate(
                $table,
                $config,
                $aiConfig,
                $schema,
                $catalog,
                new AiWhatIfSimulationDriverResponse('amount_cents', 'eval_sql', 10),
                [],
                $request,
            );
            $this->fail('Expected AiProposalException for invalid operation.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_simulation_invalid_operation', $e->errorCode);
        }

        // 4. Reject out-of-bounds operands and negative set_constant when !allowNegative.
        $badOperands = [
            ['amount_cents', 'discount_percent', 0],
            ['amount_cents', 'discount_percent', 101],
            ['amount_cents', 'markup_percent', 0],
            ['amount_cents', 'markup_percent', 1001],
            ['amount_cents', 'multiply_percent', -1],
            ['amount_cents', 'add_constant', 0],
            ['amount_cents', 'add_constant', 1_000_000_001],
            ['editable_price_cents', 'set_constant', -1],
        ];

        foreach ($badOperands as [$col, $op, $val]) {
            try {
                $validator->validate(
                    $table,
                    $config,
                    $aiConfig,
                    $schema,
                    $catalog,
                    new AiWhatIfSimulationDriverResponse($col, $op, $val),
                    [],
                    $request,
                );
                $this->fail("Expected invalid operand exception for {$op} ({$val}).");
            } catch (AiProposalException $e) {
                $this->assertSame('ai_simulation_invalid_operand', $e->errorCode);
            }
        }

        // 5. Reject scope when ALL explicit subset constraints were invalid/dropped.
        try {
            $validator->validate(
                $table,
                $config,
                $aiConfig,
                $schema,
                $catalog,
                new AiWhatIfSimulationDriverResponse(
                    targetColumn: 'amount_cents',
                    operation: 'discount_percent',
                    value: 10,
                    scopePatch: ['filters' => ['nonexistent' => 'x']],
                ),
                [],
                $request,
            );
            $this->fail('Expected ai_simulation_invalid_scope when all scope constraints are invalid.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_simulation_invalid_scope', $e->errorCode);
        }

        // 6. Reject prototype pollution in rawCurrentState.
        $this->expectException(ValidationException::class);
        $validator->validate(
            $table,
            $config,
            $aiConfig,
            $schema,
            $catalog,
            new AiWhatIfSimulationDriverResponse('amount_cents', 'discount_percent', 10),
            ['__proto__' => ['admin' => true]],
            $request,
        );
    }

    public function test_sql_compiler_emits_parameterized_dialect_safe_sql_with_matching_bindings(): void
    {
        $compiler = new AiWhatIfSqlCompiler;

        foreach (['sqlite', 'mysql', 'mariadb', 'pgsql'] as $driver) {
            foreach (AiWhatIfOperation::cases() as $op) {
                foreach ([true, false] as $inCents) {
                    $compiled = $compiler->compileTransformedSumSql(
                        driver: $driver,
                        targetSql: 'orders.amount_cents',
                        operation: $op,
                        valueDecimal: $op === AiWhatIfOperation::DiscountPercent ? '12.5' : '5',
                        clampMinDecimal: '0',
                        clampMaxDecimal: '1000',
                        inCents: $inCents,
                        exponent: 2,
                    );

                    $placeholderCount = substr_count($compiled['sql'], '?');
                    $this->assertSame(
                        $placeholderCount,
                        count($compiled['bindings']),
                        "Binding count mismatch for {$driver} / {$op->value} (inCents=".(int) $inCents.').',
                    );
                    $this->assertStringStartsWith('SUM(CASE WHEN (orders.amount_cents) IS NULL THEN 0 ELSE', $compiled['sql']);

                    if ($driver === 'pgsql' && $placeholderCount > 0) {
                        $this->assertStringContainsString('CAST(? AS NUMERIC)', $compiled['sql']);
                    }
                }
            }
        }
    }

    public function test_sql_compiler_exclude_and_empty_filter_currency_partitioning(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->string('nullable_currency')->nullable();
        });

        DB::table('orders')->insert([
            ['order_number' => 'CUR-NULL', 'status' => 'paid', 'amount_cents' => 100, 'currency' => 'USD', 'nullable_currency' => null],
            ['order_number' => 'CUR-EMPTY', 'status' => 'paid', 'amount_cents' => 200, 'currency' => 'USD', 'nullable_currency' => ''],
            ['order_number' => 'CUR-SPACE', 'status' => 'paid', 'amount_cents' => 300, 'currency' => 'USD', 'nullable_currency' => '  '],
            ['order_number' => 'CUR-JPY', 'status' => 'paid', 'amount_cents' => 400, 'currency' => 'USD', 'nullable_currency' => 'jpy'],
            ['order_number' => 'CUR-USD', 'status' => 'paid', 'amount_cents' => 500, 'currency' => 'USD', 'nullable_currency' => 'USD'],
            ['order_number' => 'CUR-EUR', 'status' => 'paid', 'amount_cents' => 600, 'currency' => 'USD', 'nullable_currency' => 'EUR'],
        ]);

        $compiler = new AiWhatIfSqlCompiler;
        $query = Order::query();
        $targetSql = $compiler->resolveTargetSql($query, MoneyColumn::make('amount_cents'));
        $currencySql = $compiler->resolveCurrencySql($query, 'nullable_currency');
        $meta = new AiSimulatableColumn(
            key: 'amount_cents',
            label: 'Amount',
            kind: 'money',
            inCents: true,
            currency: 'USD',
            currencyColumn: 'nullable_currency',
            decimals: 2,
            prefix: '$',
            suffix: null,
            unit: null,
            allowNegative: false,
            editable: false,
            executionStrategy: 'sql',
        );

        $run = static function (?array $filterCodes, bool $includeEmpty, ?array $excludeCodes) use ($compiler, $meta, $targetSql, $currencySql): array {
            $rows = $compiler->executeTransformedBuckets(
                query: Order::query(),
                targetMeta: $meta,
                targetSql: $targetSql,
                currencySql: $currencySql,
                dimensionSql: null,
                operation: AiWhatIfOperation::AddConstant,
                valueDecimal: '5',
                clampMinDecimal: null,
                clampMaxDecimal: null,
                exponent: 2,
                filterCurrencyCodes: $filterCodes,
                includeNullOrEmptyCurrency: $includeEmpty,
                excludeCurrencyCodes: $excludeCodes,
            );

            $byBucket = [];
            $totalRows = 0;

            foreach ($rows as $row) {
                $key = $row->tabula_currency === null ? '__NULL__' : (string) $row->tabula_currency;
                $byBucket[$key] = (int) $row->tabula_after_sum;
                $totalRows += (int) $row->tabula_total_rows;
            }

            ksort($byBucket);

            return [
                'total_rows' => $totalRows,
                'buckets' => $byBucket,
            ];
        };

        // 1. excludeCurrencyCodes with includeNullOrEmptyCurrency: true keeps null, '', '  ', 'EUR', 'USD' and excludes 'jpy'.
        $withEmpty = $run(null, true, [' jpy ', 'jpy']);
        $this->assertSame(5, $withEmpty['total_rows']);
        $this->assertSame([
            '' => 700,
            '  ' => 800,
            'EUR' => 1100,
            'USD' => 1000,
            '__NULL__' => 600,
        ], $withEmpty['buckets']);

        // 2. excludeCurrencyCodes with includeNullOrEmptyCurrency: false excludes null, '', '  ', and 'jpy'.
        $withoutEmpty = $run(null, false, ['jpy']);
        $this->assertSame(2, $withoutEmpty['total_rows']);
        $this->assertSame([
            'EUR' => 1100,
            'USD' => 1000,
        ], $withoutEmpty['buckets']);

        // 3. Empty excludeCurrencyCodes: [] with includeNullOrEmptyCurrency: false excludes null, '', '  ' without emitting NOT IN ().
        $emptyExcludeWithoutNulls = $run(null, false, []);
        $this->assertSame(3, $emptyExcludeWithoutNulls['total_rows']);
        $this->assertSame([
            'EUR' => 1100,
            'USD' => 1000,
            'jpy' => 900,
        ], $emptyExcludeWithoutNulls['buckets']);

        // 4. Empty excludeCurrencyCodes: [] with includeNullOrEmptyCurrency: true matches all 6 rows.
        $emptyExcludeWithNulls = $run(null, true, []);
        $this->assertSame(6, $emptyExcludeWithNulls['total_rows']);

        // 5. Empty filterCurrencyCodes: [] with includeNullOrEmptyCurrency: false matches zero rows (1 = 0).
        $emptyFilterWithoutNulls = $run([], false, null);
        $this->assertSame(0, $emptyFilterWithoutNulls['total_rows']);
        $this->assertSame([], $emptyFilterWithoutNulls['buckets']);

        // 6. Empty filterCurrencyCodes: [] with includeNullOrEmptyCurrency: true matches only null, '', '  '.
        $emptyFilterWithNulls = $run([], true, null);
        $this->assertSame(3, $emptyFilterWithNulls['total_rows']);
        $this->assertSame([
            '' => 700,
            '  ' => 800,
            '__NULL__' => 600,
        ], $emptyFilterWithNulls['buckets']);
    }

    public function test_validator_formats_query_builder_scope_chips_and_blocks_widening_trashed_filter(): void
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
                    TextColumn::make('order_number'),
                    MoneyColumn::make('amount_cents'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                    TrashedFilter::make('trashed', 'Trashed'),
                    QueryBuilderFilter::make('qb', 'Advanced')->fields([
                        RuleField::text('order_number'),
                    ]),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->whatIfSimulation(true);
        $request = Request::create('/orders/ai/what-if', 'POST');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $catalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiConfig, $request);

        /** @var AiWhatIfSimulationValidator $validator */
        $validator = $this->app->make(AiWhatIfSimulationValidator::class);

        // QueryBuilder filter chip renders '2 rules' (shared with AiStatePatchHelper) & trashed='with' is dropped from active-only view.
        $spec = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            catalog: $catalog,
            response: new AiWhatIfSimulationDriverResponse(
                targetColumn: 'amount_cents',
                operation: 'discount_percent',
                value: 10,
                scopeApplication: 'active_view',
                scopePatch: [
                    'filters' => [
                        'trashed' => 'with',
                        'qb' => [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'order_number', 'operator' => 'contains', 'value' => 'ORD'],
                                [
                                    'combinator' => 'or',
                                    'rules' => [
                                        ['field' => 'order_number', 'operator' => 'equals', 'value' => 'ORD-1'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ),
            rawCurrentState: [],
            request: $request,
        );

        $this->assertContains('filters.trashed', $spec->droppedFields);
        $this->assertArrayNotHasKey('trashed', $spec->scopePatch['filters'] ?? []);
        $this->assertSame('2 rules', $spec->scopeChips[0]['value_label']);

        // When baseState includes trashed='with' in active_view, narrowing to trashed='only' is permitted.
        $narrowed = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            catalog: $catalog,
            response: new AiWhatIfSimulationDriverResponse(
                targetColumn: 'amount_cents',
                operation: 'discount_percent',
                value: 10,
                scopeApplication: 'active_view',
                scopePatch: ['filters' => ['trashed' => 'only']],
            ),
            rawCurrentState: ['filters' => ['trashed' => 'with']],
            request: $request,
        );

        $this->assertSame('only', $narrowed->scopePatch['filters']['trashed'] ?? null);

        // When scope_application='full_table', baseState is active-only, so trashed='only' widens and is rejected.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                catalog: $catalog,
                response: new AiWhatIfSimulationDriverResponse(
                    targetColumn: 'amount_cents',
                    operation: 'discount_percent',
                    value: 10,
                    scopeApplication: 'full_table',
                    scopePatch: ['filters' => ['trashed' => 'only']],
                ),
                rawCurrentState: ['filters' => ['trashed' => 'with']],
                request: $request,
            );
            $this->fail('Expected ai_simulation_invalid_scope when trashed=only is used under full_table.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_simulation_invalid_scope', $e->errorCode);
            $this->assertContains('filters.trashed', $e->droppedFields);
        }
    }

    private function makeRichTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    MoneyColumn::make('amount_cents', 'Total'),
                    MoneyColumn::make('editable_price_cents', 'Price')->component(EditableMoneyCell::make()),
                    MoneyColumn::make('editable_neg_cents', 'Adj')->component(EditableMoneyCell::make()->allowNegative(true)),
                    NumberColumn::make('editable_qty', 'Qty')->component(EditableNumberCell::make()->min(0)),
                    ComputedColumn::make('computed_sql', 'SQL Calc')->selectRaw('(amount_cents * 2) as computed_sql')->component(NumberCell::make()),
                    ComputedColumn::make('computed_php', 'PHP Calc')->component(NumberCell::make()),
                    NumberColumn::make('closure_num', 'Closure')->value(static fn (Order $o): int => $o->amount_cents),
                    NumberColumn::make('relation_num', 'Rel')->attribute('customer.id'),
                    MoneyColumn::make('secret_money', 'Secret Money')->component(MaskedTextCell::make()),
                    TextColumn::make('secret_currency_holder')->component(MaskedTextCell::make()),
                    MoneyColumn::make('money_with_masked_currency')->component(MoneyCell::make()->currencyColumn('secret_currency_holder')),
                    MoneyColumn::make('money_with_excluded_currency')->component(MoneyCell::make()->currencyColumn('sim_excluded_num')),
                    NumberColumn::make('hidden_num')->visible(false),
                    NumberColumn::make('admin_only_num')->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                    NumberColumn::make('global_excluded_num'),
                    NumberColumn::make('sim_excluded_num'),
                    CountColumn::make('items_count')->relation('items'),
                    SumColumn::make('payments_sum')->relation('payments', 'amount_cents')->money(),
                    ExistsColumn::make('has_invoice')->relation('invoice'),
                    NumberColumn::make('progress_pct')->component(ProgressCell::make()),
                    BooleanColumn::make('is_priority'),
                    DateColumn::make('ordered_at'),
                    EnumColumn::make('status')->enum(OrderStatus::class),
                    BooleanColumn::make('relation_flag')->attribute('customer.active'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                    RowGroup::make('secret_group', 'Secret')->column('secret_money'),
                    RowGroup::make('admin_group', 'Admin')->authorize(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }
        };
    }
}
