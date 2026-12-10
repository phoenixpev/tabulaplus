<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiOutlierProfiler;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\TableAiService;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\DateColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Formulas\FormulaReferenceResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TableExecutionResult;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;

final class AiPiiEgressHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        AiFormattingSchemaBuilder::flushRequestCache();
    }

    public function test_column_is_sensitive_without_masked_text_cell_blocks_all_ai_and_formatting_resolvers(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowBatchCellEditing(true)
                    ->allowConditionalFormatting(true)
                    ->formulaColumns(static function (FormulaColumnsConfig $formulas): void {
                        $formulas->authorizeManage(static fn (): bool => true);
                    })
                    ->ai(static function (AiConfig $ai): void {
                        $ai->query(true)
                            ->batchEdits(true)
                            ->conditionalFormatting(true)
                            ->formulaColumns(true)
                            ->quickCreate(true)
                            ->whatIfSimulation(true)
                            ->allowRowSample(true);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('secret_text', 'Secret Text')
                        ->attribute('internal_secret')
                        ->sensitive('pii')
                        ->sortable()
                        ->component(EditableTextCell::make()),
                    NumberColumn::make('secret_num', 'Secret Num')
                        ->attribute('team_id')
                        ->sensitive('financial')
                        ->sortable()
                        ->component(EditableNumberCell::make()),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('secret_text_filter')->column('internal_secret')->options(['a' => 'A']),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
                        RuleField::text('secret_text')->column('internal_secret'),
                    ]),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()->fields([
                    QuickCreateField::text('order_number', 'Order #'),
                    QuickCreateField::text('secret_text', 'Secret Text'),
                    QuickCreateField::number('secret_num', 'Secret Num'),
                ]);
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $request = Request::create('/orders');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $builder = TableBuilder::resolve($table, $config, $request);

        // 1. TableQueryEngine::resolveSensitiveColumnTargets includes ->sensitive() columns without MaskedTextCell.
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $this->assertArrayHasKey('secret_text', $targets['keys']);
        $this->assertArrayHasKey('secret_num', $targets['keys']);
        $this->assertArrayHasKey('internal_secret', $targets['attributes']);

        // 2. ConditionalFormattingFieldResolver blocks ->sensitive() columns both with and without $builder.
        $visibleCols = $builder->columns();
        $cfWithBuilder = array_column(ConditionalFormattingFieldResolver::resolve($visibleCols, $builder, $request), 'key');
        $cfWithoutBuilder = array_column(ConditionalFormattingFieldResolver::resolve($visibleCols, null, $request), 'key');
        $this->assertSame(['order_number', 'amount_cents'], $cfWithBuilder);
        $this->assertSame(['order_number', 'amount_cents'], $cfWithoutBuilder);

        // 3. AiFormattingSchemaBuilder excludes ->sensitive() columns.
        $cfSchema = (new AiFormattingSchemaBuilder)->build($table, $config, $aiConfig, $request);
        $this->assertSame(['order_number', 'amount_cents'], array_column($cfSchema->fields, 'key'));

        // 4. FormulaReferenceResolver & AiFormulaBridge exclude ->sensitive() columns.
        $formulaCtx = FormulaReferenceResolver::resolve($builder, $request, $builder->formulaColumnsConfig());
        $this->assertSame(['order_number', 'amount_cents'], array_keys($formulaCtx->allowedColumns));

        $bridge = new AiFormulaBridge;
        $bridgeConfig = $bridge->resolveConfig($table, $config, $request);
        $this->assertNotNull($bridgeConfig);
        $bridgeCtx = $bridge->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request);
        $this->assertSame(['order_number', 'amount_cents'], array_keys($bridgeCtx->allowedColumns));

        // 5. AiSchemaSanitizer excludes ->sensitive() across schema, editable columns, quick create, what-if, snapshots & samples.
        $sanitizer = new AiSchemaSanitizer;
        $aiSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $this->assertSame(['order_number', 'amount_cents'], array_column($aiSchema->columns, 'key'));
        $this->assertSame(['order_number', 'amount_cents'], $aiSchema->sortableColumns);
        $this->assertSame(['qb'], array_column($aiSchema->filters, 'key'));
        $this->assertSame(['order_number'], array_column($aiSchema->filters[0]['fields'], 'key'));

        $this->assertSame([], $sanitizer->buildEditableColumns($table, $config, $aiConfig, $request));

        $quickCreateSchema = $sanitizer->buildQuickCreateSchema($table, $config, $table->quickCreate(), $aiConfig, $request);
        $this->assertSame(['order_number'], array_column($quickCreateSchema->fields, 'name'));

        $whatIfCatalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiConfig, $request);
        $this->assertSame(['amount_cents'], array_map(static fn ($c): string => $c->key, $whatIfCatalog->columns));

        $rows = new Collection([
            ['id' => 1, 'order_number' => 'ORD-1', 'amount_cents' => 500, 'internal_secret' => 'RAW-SEC', 'secret_num' => 999],
        ]);
        $execution = new TableExecutionResult(
            result: new DataSourceResult(rows: $rows, mode: PaginationMode::Offset, total: 1),
            context: new TableQueryContext($table, $config, new TableQueryState, $request, $visibleCols, [], endpoint: 'ai_summarize'),
            summaries: [
                'amount_cents' => [['key' => 'sum', 'label' => 'Sum', 'value' => 500, 'scope' => 'filtered']],
                'secret_text' => [['key' => 'count', 'label' => 'Count', 'value' => 1, 'scope' => 'filtered']],
                'secret_num' => [['key' => 'sum', 'label' => 'Sum', 'value' => 999, 'scope' => 'filtered']],
            ],
            groups: [],
            charts: [],
            tabCounts: [],
        );

        $snapshot = $sanitizer->buildAggregateSnapshot($table, $config, $aiConfig, $execution, $request);
        $this->assertArrayHasKey('amount_cents', $snapshot->summaries);
        $this->assertArrayNotHasKey('secret_text', $snapshot->summaries);
        $this->assertArrayNotHasKey('secret_num', $snapshot->summaries);

        $samples = $sanitizer->extractRedactedSampleRows($table, $config, $aiConfig, $execution, $request);
        $this->assertCount(1, $samples);
        $this->assertSame(['order_number' => 'ORD-1', 'amount_cents' => 500], $samples[0]);
    }

    public function test_sanitize_state_for_ai_strips_cursor_view_disallowed_filters_qb_rules_sorts_tabs_groups_presets_view_options_and_search(): void
    {
        $table = new class extends AbstractTable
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
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status')->sortable(),
                    MoneyColumn::make('amount_cents')->sortable(),
                    TextColumn::make('secret_col')->sensitive()->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    SelectFilter::make('excluded_col')->options(['a' => 'A']),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
                        RuleField::text('secret_col'),
                        RuleField::number('amount_cents'),
                    ]),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('secret_tab', 'Secret')->matchesValue('secret_col', 'x'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                    RowGroup::make('secret_col', 'Secret'),
                ];
            }

            public function viewModes(): array
            {
                return [
                    TableView::make()->default(),
                    KanbanView::make()
                        ->groupBy('status')
                        ->allowDynamicGroupBy(['status'])
                        ->allowDynamicSwimlaneBy(['order_number']),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->query(true)
            ->viewNavigation(true)
            ->excludeColumns(['excluded_col']);

        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);

        $rawState = [
            'page' => 2,
            'cursor' => 'eyJpZCI6MTB9',
            'view' => 'private_saved_view_123',
            'now' => '2026-12-10T00:00:00Z',
            'search' => 'contact alice@example.com or Bearer sk-secret1234567890',
            'filters' => [
                'status' => 'pending',
                'excluded_col' => 'secret_val',
                'unknown_filter' => 'bad',
                'qb' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'order_number', 'operator' => 'equals', 'value' => 'ORD-1'],
                        ['field' => 'secret_col', 'operator' => 'equals', 'value' => 'LEAK'],
                        [
                            'combinator' => 'or',
                            'rules' => [
                                ['field' => 'secret_col', 'operator' => 'contains', 'value' => 'TOPSECRET'],
                                ['field' => 'amount_cents', 'operator' => 'gt', 'value' => 100],
                            ],
                        ],
                        [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'secret_col', 'operator' => 'equals', 'value' => 'ONLY-DISALLOWED'],
                            ],
                        ],
                    ],
                ],
            ],
            'sort' => [
                ['column' => 'secret_col', 'direction' => 'desc'],
                ['column' => 'amount_cents', 'direction' => 'desc'],
            ],
            'tab' => 'secret_tab',
            'group_by' => 'secret_col',
            'filter_presets' => ['disallowed_preset'],
            'mode' => 'kanban',
            'view_options' => [
                'group_by' => 'status',
                'swimlane_by' => 'secret_col',
                'rogue_option' => 'alice@example.com',
            ],
        ];

        $forQuery = $sanitizer->sanitizeStateForAi($rawState, $schema, redactSearch: false);

        $this->assertArrayNotHasKey('cursor', $forQuery);
        $this->assertArrayNotHasKey('view', $forQuery);
        $this->assertArrayNotHasKey('now', $forQuery);
        $this->assertArrayNotHasKey('tab', $forQuery);
        $this->assertArrayNotHasKey('group_by', $forQuery);
        $this->assertSame([], $forQuery['filter_presets']);
        $this->assertSame([['column' => 'amount_cents', 'direction' => 'desc']], $forQuery['sort']);
        $this->assertSame(['group_by' => 'status'], $forQuery['view_options']);
        $this->assertSame('contact [REDACTED_EMAIL] or [REDACTED_TOKEN]', $forQuery['search']);
        $this->assertSame([
            'status' => 'pending',
            'qb' => [
                'combinator' => 'and',
                'rules' => [
                    ['field' => 'order_number', 'operator' => 'equals', 'value' => 'ORD-1'],
                    [
                        'combinator' => 'or',
                        'rules' => [
                            ['field' => 'amount_cents', 'operator' => 'gt', 'value' => 100],
                        ],
                    ],
                ],
            ],
        ], $forQuery['filters']);

        // Aggregate-only redaction omits raw search and emits has_active_search.
        $forAggregate = $sanitizer->sanitizeStateForAi($rawState, $schema, redactSearch: true);
        $this->assertArrayNotHasKey('search', $forAggregate);
        $this->assertTrue($forAggregate['has_active_search']);

        // When search is disabled in schema, search is dropped for non-aggregate capabilities too.
        $noSearchTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return null;
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };
        $noSearchSchema = $sanitizer->buildSchema($noSearchTable, $noSearchTable->resolveConfig(), AiConfig::make()->query(true), $request);
        $sanitizedNoSearch = $sanitizer->sanitizeStateForAi(['search' => 'secret needle'], $noSearchSchema, redactSearch: false);
        $this->assertArrayNotHasKey('search', $sanitizedNoSearch);
    }

    public function test_extract_redacted_sample_rows_and_aggregate_snapshot_scrub_pii_and_block_string_min_max(): void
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
                    TextColumn::make('notes'),
                    MoneyColumn::make('amount_cents'),
                    DateColumn::make('ordered_at'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $state = new TableQueryState(groupBy: 'customer_email', timezone: 'UTC');

        $rows = new Collection([
            [
                'id' => 1,
                'order_number' => 'ORD-2026-9901',
                'notes' => 'Reach alice@example.com or +1 (415) 555-0199 from 192.168.1.44 token sk-abcdefgh123456',
                'amount_cents' => 1500,
                'ordered_at' => '2026-12-08',
            ],
        ]);

        $execution = new TableExecutionResult(
            result: new DataSourceResult(rows: $rows, mode: PaginationMode::Offset, total: 1),
            context: new TableQueryContext($table, $config, $state, $request, $table->columns(), [], endpoint: 'ai_summarize'),
            summaries: [
                'notes' => [
                    ['key' => 'min', 'label' => 'Min', 'value' => 'aaa-secret@example.com', 'scope' => 'filtered'],
                    ['key' => 'max', 'label' => 'Max', 'value' => 'zzz-secret@example.com', 'scope' => 'filtered'],
                    ['key' => 'count', 'label' => 'Count', 'value' => 1, 'scope' => 'filtered'],
                ],
                'amount_cents' => [
                    ['key' => 'min', 'label' => 'Min', 'value' => 1500, 'scope' => 'filtered'],
                    ['key' => 'max', 'label' => 'Max', 'value' => 1500, 'scope' => 'filtered'],
                ],
                'ordered_at' => [
                    ['key' => 'min', 'label' => 'Min', 'value' => '2026-12-08', 'scope' => 'filtered'],
                ],
            ],
            groups: [
                [
                    'key' => 'alice@example.com',
                    'label' => 'Customer alice@example.com (10.0.0.5)',
                    'count' => 1,
                    'summaries' => [
                        'notes' => [
                            ['key' => 'min', 'label' => 'Min', 'value' => 'leak@example.com', 'scope' => 'group'],
                            ['key' => 'custom', 'label' => 'Custom', 'value' => 'Call 555-123-4567', 'scope' => 'group'],
                        ],
                    ],
                    'subtotals' => [
                        'notes' => 'bob@example.com',
                    ],
                ],
            ],
            charts: [],
            tabCounts: [],
        );

        $aiConfig = AiConfig::make()
            ->summarize()
            ->allowRowSample(true, maxRows: 2)
            ->redactSampleRow(static function (array $row): array {
                $row['hook_injected'] = 'Hook email bob@example.com ip 10.20.30.40 ssn 123-45-6789';

                return $row;
            });

        $sanitizer = new AiSchemaSanitizer;
        $snapshot = $sanitizer->buildAggregateSnapshot($table, $config, $aiConfig, $execution, $request);

        // String column Min/Max omitted; Count kept; numeric/date Min/Max preserved.
        $this->assertCount(1, $snapshot->summaries['notes']);
        $this->assertSame('count', $snapshot->summaries['notes'][0]['key']);
        $this->assertCount(2, $snapshot->summaries['amount_cents']);
        $this->assertSame('2026-12-08', $snapshot->summaries['ordered_at'][0]['value']);

        // Group key, label, summary, and subtotal PII scrubbed; string group Min omitted.
        $this->assertSame('[REDACTED_EMAIL]', $snapshot->groups[0]['key']);
        $this->assertSame('Customer [REDACTED_EMAIL] ([REDACTED_IP])', $snapshot->groups[0]['label']);
        $this->assertCount(1, $snapshot->groups[0]['summaries']['notes']);
        $this->assertSame('Call [REDACTED_PHONE]', $snapshot->groups[0]['summaries']['notes'][0]['value']);
        $this->assertSame('[REDACTED_EMAIL]', $snapshot->groups[0]['subtotals']['notes']);

        // Sample rows scrub both extracted strings and redactHook outputs.
        $samples = $sanitizer->extractRedactedSampleRows($table, $config, $aiConfig, $execution, $request);
        $this->assertCount(1, $samples);
        $this->assertSame('ORD-2026-9901', $samples[0]['order_number']);
        $this->assertStringNotContainsString('alice@example.com', $samples[0]['notes']);
        $this->assertStringNotContainsString('415', $samples[0]['notes']);
        $this->assertStringNotContainsString('192.168.1.44', $samples[0]['notes']);
        $this->assertStringNotContainsString('sk-abcdefgh123456', $samples[0]['notes']);
        $this->assertStringContainsString('[REDACTED_EMAIL]', $samples[0]['notes']);
        $this->assertStringContainsString('[REDACTED_PHONE]', $samples[0]['notes']);
        $this->assertStringContainsString('[REDACTED_IP]', $samples[0]['notes']);
        $this->assertStringContainsString('[REDACTED_TOKEN]', $samples[0]['notes']);

        $this->assertSame(
            'Hook email [REDACTED_EMAIL] ip [REDACTED_IP] ssn [REDACTED_SSN]',
            $samples[0]['hook_injected'],
        );
    }

    public function test_sanitize_filter_excludes_all_filter_types_matching_exclude_columns(): void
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
                    TextColumn::make('customer_email')->attribute('notes'),
                    MoneyColumn::make('secret_amount')->attribute('amount_cents'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending']),
                    SelectFilter::make('f_by_key')->column('status')->options(['a' => 'A']),
                    SelectFilter::make('f_by_col')->column('customer_email')->options(['a' => 'A']),
                    BooleanFilter::make('is_priority')->column('secret_bool'),
                    NumberRangeFilter::make('secret_amount_filter')->column('secret_amount'),
                    DateRangeFilter::make('secret_date')->column('ordered_at'),
                    CallbackFilter::make('secret_cb')->query(static fn (Builder $q): Builder => $q),
                ];
            }
        };

        $aiConfig = AiConfig::make()->excludeColumns([
            'f_by_key',
            'customer_email',
            'secret_bool',
            'secret_amount',
            'secret_date',
            'secret_cb',
        ]);

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $aiConfig, Request::create('/orders'));
        $filterKeys = array_column($schema->filters, 'key');

        $this->assertSame(['status'], $filterKeys);
    }

    public function test_import_assist_scrubs_uploaded_headers_and_scrub_pii_preserves_dates_and_order_numbers(): void
    {
        $importConfig = ImportConfig::make()->columns([
            ImportColumn::make('order_number'),
            ImportColumn::make('email'),
        ]);

        $metadata = [
            'headers' => ['ORD-2026-9901', 'alice@example.com', '192.168.0.10', '+1 (415) 555-0199', '2026-12-08'],
            'detected_mapping' => [
                'order_number' => 'ORD-2026-9901',
                'email' => 'alice@example.com',
            ],
            'raw_rows' => [
                [
                    'ORD-2026-9901' => 'ORD-2026-9902',
                    'alice@example.com' => 'bob@example.com',
                    '192.168.0.10' => '10.0.0.1',
                    '+1 (415) 555-0199' => '555-123-4567',
                    '2026-12-08' => '1250.50',
                ],
            ],
        ];

        $aiConfig = AiConfig::make()->importAssist()->allowImportSampleValues(true, maxValuesPerHeader: 3);
        $sanitizer = new AiSchemaSanitizer;
        $req = $sanitizer->buildImportAssistRequest('orders', $importConfig, $aiConfig, $metadata, Request::create('/import'));

        $this->assertSame([
            'ORD-2026-9901',
            '[REDACTED_EMAIL]',
            '[REDACTED_IP]',
            '[REDACTED_PHONE]',
            '2026-12-08',
        ], $req->headers);

        $this->assertSame([
            'order_number' => 'ORD-2026-9901',
            'email' => '[REDACTED_EMAIL]',
        ], $req->heuristicMapping);

        $this->assertSame(['ORD-2026-9902'], $req->sampleValuesByHeader['ORD-2026-9901']);
        $this->assertSame(['[REDACTED_EMAIL]'], $req->sampleValuesByHeader['[REDACTED_EMAIL]']);
        $this->assertSame(['[REDACTED_IP]'], $req->sampleValuesByHeader['[REDACTED_IP]']);
        $this->assertSame(['[REDACTED_PHONE]'], $req->sampleValuesByHeader['[REDACTED_PHONE]']);
        $this->assertSame(['1250.50'], $req->sampleValuesByHeader['2026-12-08']);
        $this->assertSame('v1.2.3 on 2026-12-08 for $1,250.00', $sanitizer->scrubPii('v1.2.3 on 2026-12-08 for $1,250.00'));
    }

    public function test_sanitize_quick_create_snippet_scrubs_credentials_ssn_and_cards_while_preserving_emails_and_names(): void
    {
        /** @var TableAiService $service */
        $service = $this->app->make(TableAiService::class);
        $aiConfig = AiConfig::make()->quickCreate(true);

        $raw = 'Order ORD-2026-9901 for Acme Labs (ops@acme.test), token Bearer abc123SECRETtoken==, key sk-testsecret12345, ssn 123-45-6789, card 4111-1111-1111-1111, $1,250';
        $clean = $service->sanitizeQuickCreateSnippet($raw, $aiConfig);

        $this->assertStringContainsString('Acme Labs', $clean);
        $this->assertStringContainsString('ops@acme.test', $clean);
        $this->assertStringContainsString('ORD-2026-9901', $clean);
        $this->assertStringContainsString('$1,250', $clean);
        $this->assertStringNotContainsString('abc123SECRETtoken', $clean);
        $this->assertStringNotContainsString('==', $clean);
        $this->assertStringNotContainsString('sk-testsecret12345', $clean);
        $this->assertStringNotContainsString('123-45-6789', $clean);
        $this->assertStringNotContainsString('4111-1111-1111-1111', $clean);
        $this->assertStringContainsString('token [REDACTED_TOKEN],', $clean);
        $this->assertStringContainsString('[REDACTED_SSN]', $clean);
        $this->assertStringContainsString('[REDACTED_CARD]', $clean);
    }

    public function test_static_formula_column_referencing_sensitive_column_is_blocked_across_ai_and_formatting(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowConditionalFormatting(true)
                    ->ai(static function (AiConfig $ai): void {
                        $ai->query(true)
                            ->summarize(true)
                            ->conditionalFormatting(true)
                            ->outlierInvestigation(true)
                            ->whatIfSimulation(true)
                            ->allowRowSample(true);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    NumberColumn::make('secret_num', 'Secret Num')
                        ->attribute('team_id')
                        ->sensitive('financial')
                        ->sortable(),
                    FormulaColumn::make('safe_double', 'Safe Double')
                        ->expression('amount_cents * 2')
                        ->formatNumber(decimals: 0),
                    // Declare transitive formula before its dependency to exercise fixed-point propagation.
                    FormulaColumn::make('nested_secret_formula', 'Nested Secret Formula')
                        ->expression('secret_double + 1')
                        ->formatNumber(decimals: 0),
                    FormulaColumn::make('secret_double', 'Secret Double')
                        ->expression('secret_num * 2')
                        ->selectRaw('team_id * 2')
                        ->formatNumber(decimals: 0),
                    FormulaColumn::make('broken_formula', 'Broken Formula')
                        ->expression('amount_cents + (')
                        ->formatNumber(decimals: 0),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $request = Request::create('/orders');
        $builder = TableBuilder::resolve($table, $config, $request);

        // 1. Default resolveSensitiveColumnTargets($builder) blocks static formulas referencing ->sensitive(), transitive formulas, and unparsable formulas.
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $this->assertArrayHasKey('secret_num', $targets['keys']);
        $this->assertArrayHasKey('secret_double', $targets['keys']);
        $this->assertArrayHasKey('nested_secret_formula', $targets['keys']);
        $this->assertArrayHasKey('broken_formula', $targets['keys']);
        $this->assertArrayNotHasKey('safe_double', $targets['keys']);

        // 2. includeFlaggedSensitive: false leaves ExportRunner's per-actor governance path intact.
        $exportTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder, includeFlaggedSensitive: false);
        $this->assertArrayNotHasKey('secret_num', $exportTargets['keys']);
        $this->assertArrayNotHasKey('secret_double', $exportTargets['keys']);
        $this->assertArrayNotHasKey('nested_secret_formula', $exportTargets['keys']);

        // 3. ConditionalFormattingFieldResolver & AiFormattingSchemaBuilder block static sensitive formulas.
        $cfKeys = array_column(ConditionalFormattingFieldResolver::resolve($builder->columns(), $builder, $request), 'key');
        $this->assertSame(['order_number', 'amount_cents', 'safe_double'], $cfKeys);

        $cfSchema = (new AiFormattingSchemaBuilder)->build($table, $config, $aiConfig, $request);
        $this->assertSame(['order_number', 'amount_cents', 'safe_double'], array_column($cfSchema->fields, 'key'));

        // 4. AiSchemaSanitizer blocks them across schema, what-if, aggregate snapshots, and row samples.
        $sanitizer = new AiSchemaSanitizer;
        $aiSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $this->assertSame(['order_number', 'amount_cents', 'safe_double'], array_column($aiSchema->columns, 'key'));

        $whatIfCatalog = $sanitizer->buildWhatIfCatalog($table, $config, $aiConfig, $request);
        $this->assertSame(['amount_cents', 'safe_double'], array_map(static fn ($c): string => $c->key, $whatIfCatalog->columns));

        $rows = new Collection([
            [
                'id' => 1,
                'order_number' => 'ORD-1',
                'amount_cents' => 500,
                'team_id' => 77,
                'safe_double' => 1000,
                'secret_double' => 154,
                'nested_secret_formula' => 155,
            ],
        ]);
        $execution = new TableExecutionResult(
            result: new DataSourceResult(rows: $rows, mode: PaginationMode::Offset, total: 1),
            context: new TableQueryContext($table, $config, new TableQueryState, $request, $builder->columns(), [], endpoint: 'ai_summarize'),
            summaries: [
                'safe_double' => [['key' => 'sum', 'label' => 'Sum', 'value' => 1000, 'scope' => 'filtered']],
                'secret_double' => [['key' => 'sum', 'label' => 'Sum', 'value' => 154, 'scope' => 'filtered']],
                'nested_secret_formula' => [['key' => 'sum', 'label' => 'Sum', 'value' => 155, 'scope' => 'filtered']],
            ],
            groups: [],
            charts: [
                'secret_double' => ['labels' => ['A'], 'datasets' => [['data' => [154]]], 'meta' => ['aggregate_column' => 'secret_double']],
            ],
            tabCounts: [],
        );

        $snapshot = $sanitizer->buildAggregateSnapshot($table, $config, $aiConfig, $execution, $request);
        $this->assertArrayHasKey('safe_double', $snapshot->summaries);
        $this->assertArrayNotHasKey('secret_double', $snapshot->summaries);
        $this->assertArrayNotHasKey('nested_secret_formula', $snapshot->summaries);
        $this->assertArrayNotHasKey('secret_double', $snapshot->charts);

        $samples = $sanitizer->extractRedactedSampleRows($table, $config, $aiConfig, $execution, $request);
        $this->assertSame([[
            'order_number' => 'ORD-1',
            'amount_cents' => 500,
            'safe_double' => 1000,
        ]], $samples);

        // 5. AiOutlierProfiler excludes static sensitive formulas (even when selectRaw is configured).
        $profiler = new AiOutlierProfiler(new TableQueryEngine, $sanitizer);
        [$profileSpecs] = $profiler->selectProfileableColumns($builder, $aiConfig, $request);
        $profileKeys = array_map(static fn ($spec): string => $spec->key, $profileSpecs);
        $this->assertContains('amount_cents', $profileKeys);
        $this->assertNotContains('secret_num', $profileKeys);
        $this->assertNotContains('secret_double', $profileKeys);
        $this->assertNotContains('nested_secret_formula', $profileKeys);
    }

    public function test_sanitize_state_for_ai_chart_buckets_and_bearer_base64_padding_are_scrubbed(): void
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
                    TextColumn::make('status'),
                    MoneyColumn::make('amount_cents'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending']),
                    NumberRangeFilter::make('amount_cents'),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
                        RuleField::number('amount_cents'),
                    ]),
                ];
            }

            public function charts(): array
            {
                return [
                    ChartSeries::make('by_status', 'By Status')->groupBy('status'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->summarize(true);
        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);

        // 1. Allowed filter values and QueryBuilder rule values (scalar + nested array) are PII-scrubbed.
        $sanitized = $sanitizer->sanitizeStateForAi([
            'filters' => [
                'status' => 'alice@example.com Bearer dG9rZW4xMjM==',
                'amount_cents' => ['min' => '123-45-6789', 'max' => 500],
                'qb' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'order_number', 'operator' => 'contains', 'value' => 'Bearer abc+123/456== and bob@example.com'],
                        [
                            'combinator' => 'or',
                            'rules' => [
                                ['field' => 'order_number', 'operator' => 'in', 'value' => ['4111-1111-1111-1111', 'ORD-1']],
                                ['field' => 'amount_cents', 'operator' => 'is_not_null'],
                            ],
                        ],
                    ],
                ],
            ],
        ], $schema, redactSearch: false);

        $this->assertSame('[REDACTED_EMAIL] [REDACTED_TOKEN]', $sanitized['filters']['status']);
        $this->assertSame(['min' => '[REDACTED_SSN]', 'max' => 500], $sanitized['filters']['amount_cents']);
        $this->assertSame(
            '[REDACTED_TOKEN] and [REDACTED_EMAIL]',
            $sanitized['filters']['qb']['rules'][0]['value'],
        );
        $this->assertSame(
            ['[REDACTED_CARD]', 'ORD-1'],
            $sanitized['filters']['qb']['rules'][1]['rules'][0]['value'],
        );
        $this->assertArrayNotHasKey('value', $sanitized['filters']['qb']['rules'][1]['rules'][1]);

        // 2. Chart bucket labels in buildAggregateSnapshot are PII-scrubbed.
        $execution = new TableExecutionResult(
            result: new DataSourceResult(rows: new Collection, mode: PaginationMode::Offset, total: 0),
            context: new TableQueryContext($table, $config, new TableQueryState, $request, $table->columns(), [], endpoint: 'ai_summarize'),
            summaries: [],
            groups: [],
            charts: [
                'by_status' => [
                    'labels' => ['alice@example.com', 'Bearer dG9rZW4xMjM==', 'pending'],
                    'datasets' => [
                        ['label' => 'Owner 192.168.1.10', 'data' => [2, 1, 5]],
                    ],
                    'buckets' => [
                        ['key' => 'bob@example.com', 'label' => 'Call +1 (415) 555-0199', 'value' => 3],
                    ],
                    'meta' => ['group_by' => 'status'],
                ],
            ],
            tabCounts: [],
        );

        $snapshot = $sanitizer->buildAggregateSnapshot($table, $config, $aiConfig, $execution, $request);
        $this->assertSame(['[REDACTED_EMAIL]', '[REDACTED_TOKEN]', 'pending'], $snapshot->charts['by_status']['labels']);
        $this->assertSame('Owner [REDACTED_IP]', $snapshot->charts['by_status']['datasets'][0]['label']);
        $this->assertSame('[REDACTED_EMAIL]', $snapshot->charts['by_status']['buckets'][0]['key']);
        $this->assertSame('Call [REDACTED_PHONE]', $snapshot->charts['by_status']['buckets'][0]['label']);

        // 3. Direct scrubPii() removes trailing '=' and '==' padding on Bearer tokens while preserving adjacent punctuation.
        $this->assertSame('[REDACTED_TOKEN]', $sanitizer->scrubPii('Bearer dG9rZW4xMjM=='));
        $this->assertSame('Header [REDACTED_TOKEN] sent', $sanitizer->scrubPii('Header Bearer abc+123/456= sent'));
        $this->assertSame('[REDACTED_TOKEN]!', $sanitizer->scrubPii('Bearer abc123==!'));
    }
}
