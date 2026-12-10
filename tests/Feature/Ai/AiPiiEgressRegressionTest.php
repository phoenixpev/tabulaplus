<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\TableAiService;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;

final class AiPiiEgressRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_all_ai_requests_sanitize_current_and_active_state_while_preserving_local_execution(): void
    {
        Order::create([
            'order_number' => 'ORD-MATCH-1',
            'status' => 'pending',
            'amount_cents' => 2500,
            'notes' => 'Safe ops note',
            'internal_secret' => 'SECRET-XYZ',
        ]);
        Order::create([
            'order_number' => 'ORD-OTHER-2',
            'status' => 'paid',
            'amount_cents' => 9000,
            'notes' => 'Other note',
            'internal_secret' => 'OTHER-SEC',
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number', 'internal_secret']);
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowMultiSort(true, 3)
                    ->allowBatchCellEditing(true)
                    ->allowConditionalFormatting(true)
                    ->allowSavedViews(true, allowShared: false)
                    ->ai(static function (AiConfig $ai): void {
                        $ai->query(true)
                            ->summarize(true)
                            ->actions(true)
                            ->bulkActions(true)
                            ->batchEdits(true)
                            ->conditionalFormatting(true)
                            ->savedViews(true)
                            ->viewNavigation(true)
                            ->outlierInvestigation(true)
                            ->diagnostics(true)
                            ->whatIfSimulation(true)
                            ->excludeColumns(['excluded_col', 'secret_text'])
                            ->excludeFilters(['excluded_filter']);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable()->searchable(),
                    TextColumn::make('status')->sortable(),
                    MoneyColumn::make('amount_cents')->sortable(),
                    TextColumn::make('notes')->component(EditableTextCell::make()),
                    TextColumn::make('secret_text')->attribute('internal_secret')->sensitive()->sortable(),
                    TextColumn::make('excluded_col')->attribute('notes')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    SelectFilter::make('excluded_filter')->column('notes')->options(['Safe ops note' => 'Safe']),
                    SelectFilter::make('secret_filter')->column('internal_secret')->options(['SECRET-XYZ' => 'Secret']),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
                        RuleField::text('secret_text')->column('internal_secret'),
                    ]),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('secret_tab', 'Secret')->matchesValue('internal_secret', 'SECRET-XYZ'),
                ];
            }

            public function filterPresets(): array
            {
                return [
                    FilterPreset::make('pending_only', 'Pending')->query(static fn (Builder $q): Builder => $q->where('status', 'pending')),
                    FilterPreset::make('admin_preset', 'Admin')->authorize(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'superadmin'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                    RowGroup::make('secret_group', 'Secret')->column('internal_secret'),
                ];
            }

            public function viewModes(): array
            {
                return [
                    TableView::make()->default(),
                    KanbanView::make()->groupBy('status')->allowDynamicGroupBy(['status']),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    BulkAction::make('mark_paid', 'Mark Paid')
                        ->aiCallable()
                        ->handle(static fn (Collection $rows): ActionResult => ActionResult::success('ok')),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $request = Request::create('/orders', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 10, 'role' => 'operator']));

        $fake = Tabula::fakeAi();
        /** @var TableAiService $service */
        $service = $this->app->make(TableAiService::class);

        $hostileState = [
            'cursor' => (new Cursor(['id' => 1]))->encode(),
            'view' => 'secret_saved_view',
            'search' => 'ORD-MATCH-1 alice@example.com sk-secret1234567890',
            'filters' => [
                'status' => 'pending',
                'excluded_filter' => 'Safe ops note',
                'secret_filter' => 'SECRET-XYZ',
                'qb' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'order_number', 'operator' => 'equals', 'value' => 'ORD-MATCH-1'],
                        ['field' => 'secret_text', 'operator' => 'equals', 'value' => 'SECRET-XYZ'],
                    ],
                ],
            ],
            'sort' => [
                ['column' => 'secret_text', 'direction' => 'desc'],
                ['column' => 'amount_cents', 'direction' => 'asc'],
            ],
            'tab' => 'secret_tab',
            'group_by' => 'secret_group',
            'filter_presets' => ['pending_only'],
            'mode' => 'kanban',
            'view_options' => [
                'group_by' => 'status',
            ],
        ];

        $assertSanitizedState = function (array $sentState, bool $expectRedactedSearch): void {
            $this->assertArrayNotHasKey('cursor', $sentState);
            $this->assertArrayNotHasKey('view', $sentState);
            $this->assertArrayNotHasKey('tab', $sentState);
            $this->assertArrayNotHasKey('group_by', $sentState);
            $this->assertSame(['pending_only'], $sentState['filter_presets']);
            $this->assertSame([['column' => 'amount_cents', 'direction' => 'asc']], $sentState['sort']);
            $this->assertSame(['group_by' => 'status'], $sentState['view_options']);
            $this->assertSame([
                'status' => 'pending',
                'qb' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'order_number', 'operator' => 'equals', 'value' => 'ORD-MATCH-1'],
                    ],
                ],
            ], $sentState['filters']);

            if ($expectRedactedSearch) {
                $this->assertArrayNotHasKey('search', $sentState);
                $this->assertTrue($sentState['has_active_search']);
            } else {
                $this->assertSame('ORD-MATCH-1 [REDACTED_EMAIL] [REDACTED_TOKEN]', $sentState['search']);
            }

            $encoded = json_encode($sentState, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('SECRET-XYZ', $encoded);
            $this->assertStringNotContainsString('alice@example.com', $encoded);
            $this->assertStringNotContainsString('sk-secret1234567890', $encoded);
            $this->assertStringNotContainsString('secret_saved_view', $encoded);
            $this->assertStringNotContainsString('excluded_filter', $encoded);
            $this->assertStringNotContainsString('secret_filter', $encoded);
            $this->assertStringNotContainsString('secret_tab', $encoded);
            $this->assertStringNotContainsString('secret_group', $encoded);
            $this->assertStringNotContainsString('admin_preset', $encoded);
            $this->assertStringNotContainsString('rogue_key', $encoded);
        };

        // 1. Query
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: 'Paid orders',
            confidence: 0.9,
        ));
        $service->query($table, $config, $aiConfig, $request, 'Show paid orders', $hostileState);
        $assertSanitizedState($fake->lastQueryRequest()->currentState, false);

        // 2. Saved View
        $fake->respondWithSavedView([
            'operation' => 'create',
            'name' => 'Pending View',
            'state_patch' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Saved view',
        ]);
        $service->proposeSavedView($table, $config, $aiConfig, $request, 'Save pending view', null, $hostileState);
        $assertSanitizedState($fake->lastSavedViewRequest()->currentState, false);

        // 3. Summarize (aggregate-only -> omits raw search, emits has_active_search, AND still runs local PHP query on full validated state)
        $fake->respondWithSummary(new AiSummaryDriverResponse(
            headline: 'Summary',
            bullets: ['1 row matched'],
        ));
        $summaryRes = $service->summarize($table, $config, $aiConfig, $request, [
            ...$hostileState,
            'search' => 'ORD-MATCH-1',
        ], 'Summarize active rows');
        $this->assertSame(1, $summaryRes['based_on_row_count']);
        $summaryState = $hostileState;
        $assertSanitizedState($fake->lastSummaryRequest()->activeState, true);

        // 4. Outlier Investigation (aggregate-only -> omits raw search, emits has_active_search)
        $fake->respondWithOutlierInvestigation([
            'status' => 'clean',
            'summary' => 'No anomalies.',
            'cards' => [],
        ]);
        $service->investigateOutliers($table, $config, $aiConfig, $request, [
            ...$hostileState,
            'search' => 'ORD-MATCH-1',
        ], 'Check anomalies');
        $assertSanitizedState($fake->lastOutlierInvestigationRequest()->activeState, true);

        // 5. Action Propose
        $fake->fakeActionResponse([
            'action_key' => 'mark_paid',
            'scope' => 'bulk',
            'target_mode' => 'query',
            'target_query' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Mark pending paid',
        ]);
        $service->proposeAction($table, $config, $aiConfig, $request, 'Mark pending paid', $hostileState);
        $actionRequests = $fake->actionRequests();
        $assertSanitizedState($actionRequests[0]->currentState, false);

        // 6. Batch Edits
        $fake->respondWithBatchEdits([
            'target_scope' => 'query',
            'edits' => [['column_key' => 'notes', 'interaction' => 'update', 'value' => 'Updated']],
            'explanation' => 'Update notes',
        ]);
        $service->stageBatchEdits($table, $config, $aiConfig, $request, 'Set notes to Updated', $hostileState);
        $assertSanitizedState($fake->lastBatchEditRequest()->currentState, false);

        // 7. Diagnostics
        $fake->respondWithDiagnostics([
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-MISSING']],
        ]);
        $service->diagnose($table, $config, $aiConfig, $request, [
            'prompt' => 'Why is ORD-MISSING not visible?',
            'state' => $hostileState,
        ]);
        $assertSanitizedState($fake->lastDiagnosticRequest()->activeState, false);

        // 8. What-If Simulation
        $fake->respondWithWhatIfSimulation([
            'target_column' => 'amount_cents',
            'operation' => 'discount_percent',
            'value' => 10,
            'explanation' => '10% off',
        ]);
        $service->simulateWhatIf($table, $config, $aiConfig, $request, '10% discount', $hostileState);
        $assertSanitizedState($fake->lastWhatIfSimulationRequest()->currentState, false);
    }

    public function test_propose_formatting_rules_filters_existing_rules_against_allowed_schema_fields(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 5000, 'notes' => 'secret']);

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
                        $ai->conditionalFormatting(true)
                            ->excludeColumns(['notes']);
                    });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status'),
                    MoneyColumn::make('amount_cents'),
                    TextColumn::make('notes'),
                    TextColumn::make('secret_text')->attribute('internal_secret')->sensitive(),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $request = Request::create('/orders', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $fake = Tabula::fakeAi();
        $fake->respondWithFormatting([
            'proposed_rules' => [
                [
                    'id' => 'ai_high_val',
                    'name' => 'High Value',
                    'enabled' => true,
                    'priority' => 0,
                    'scope' => 'row',
                    'target_column' => null,
                    'condition' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'amount_cents', 'operator' => 'gte', 'value_type' => 'literal', 'value' => 3000],
                        ],
                    ],
                    'style' => ['tone' => 'warning'],
                ],
            ],
            'explanation' => 'Highlights high-value orders.',
        ]);

        /** @var TableAiService $service */
        $service = $this->app->make(TableAiService::class);

        $existingRules = [
            [
                'id' => 'safe_rule',
                'name' => 'Pending Orders',
                'enabled' => true,
                'priority' => 0,
                'scope' => 'cell',
                'target_column' => 'status',
                'condition' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending'],
                    ],
                ],
                'style' => ['tone' => 'info'],
            ],
            [
                'id' => 'excluded_target_rule',
                'name' => 'Excluded Notes Target',
                'enabled' => true,
                'priority' => 1,
                'scope' => 'cell',
                'target_column' => 'notes',
                'condition' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending'],
                    ],
                ],
                'style' => ['tone' => 'danger'],
            ],
            [
                'id' => 'excluded_condition_field_rule',
                'name' => 'Excluded Notes Condition',
                'enabled' => true,
                'priority' => 2,
                'scope' => 'row',
                'target_column' => null,
                'condition' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'notes', 'operator' => 'contains', 'value_type' => 'literal', 'value' => 'VIP'],
                    ],
                ],
                'style' => ['tone' => 'danger'],
            ],
            [
                'id' => 'excluded_compare_col_rule',
                'name' => 'Compare Against Excluded Notes',
                'enabled' => true,
                'priority' => 3,
                'scope' => 'cell',
                'target_column' => 'order_number',
                'condition' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'order_number', 'operator' => 'equals', 'value_type' => 'column', 'compare_column' => 'notes'],
                    ],
                ],
                'style' => ['tone' => 'warning'],
            ],
        ];

        $service->proposeFormattingRules(
            $table,
            $config,
            $aiConfig,
            $request,
            'Highlight high value orders',
            $existingRules,
            'merge',
        );

        $formattingReq = $fake->lastFormattingRequest();
        $this->assertNotNull($formattingReq);
        $this->assertCount(1, $formattingReq->existingRules);
        $this->assertSame('Pending Orders', $formattingReq->existingRules[0]['name']);
        $this->assertSame('status', $formattingReq->existingRules[0]['target_column']);
    }

    public function test_static_formula_referencing_sensitive_column_and_pii_in_filters_or_charts_are_blocked_in_ai_service_requests(): void
    {
        Order::create([
            'order_number' => 'ORD-1',
            'status' => 'alice@example.com',
            'amount_cents' => 2000,
            'notes' => 'Bearer tok12345==',
            'team_id' => 42,
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->ai(static function (AiConfig $ai): void {
                    $ai->query(true)->summarize(true);
                });
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status')->sortable(),
                    MoneyColumn::make('amount_cents')->sortable(),
                    NumberColumn::make('secret_team', 'Secret Team')->attribute('team_id')->sensitive('internal'),
                    FormulaColumn::make('safe_double_amount', 'Safe Double Amount')
                        ->expression('amount_cents * 2')
                        ->formatNumber(decimals: 0),
                    FormulaColumn::make('secret_double_team', 'Secret Double Team')
                        ->expression('secret_team * 2')
                        ->formatNumber(decimals: 0),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['alice@example.com' => 'Alice']),
                    QueryBuilderFilter::make('qb')->fields([
                        RuleField::text('order_number'),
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
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $request = Request::create('/orders', 'POST');
        $fake = Tabula::fakeAi();
        /** @var TableAiService $service */
        $service = $this->app->make(TableAiService::class);

        $rawState = [
            'filters' => [
                'status' => 'alice@example.com',
                'qb' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'order_number', 'operator' => 'contains', 'value' => 'Bearer dG9rZW4xMjM=='],
                    ],
                ],
            ],
        ];

        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['sort' => [['column' => 'amount_cents', 'direction' => 'desc']]],
            explanation: 'Sorted by amount',
            confidence: 0.9,
        ));
        $service->query($table, $config, $aiConfig, $request, 'Clear filters', $rawState);

        $queryReq = $fake->lastQueryRequest();
        $this->assertNotNull($queryReq);
        $queryColKeys = array_column($queryReq->schema->columns, 'key');
        $this->assertContains('safe_double_amount', $queryColKeys);
        $this->assertNotContains('secret_team', $queryColKeys);
        $this->assertNotContains('secret_double_team', $queryColKeys);
        $this->assertSame('[REDACTED_EMAIL]', $queryReq->currentState['filters']['status']);
        $this->assertSame('[REDACTED_TOKEN]', $queryReq->currentState['filters']['qb']['rules'][0]['value']);

        $fake->respondWithSummary(new AiSummaryDriverResponse(
            headline: 'Summary',
            bullets: ['1 row'],
        ));
        $service->summarize($table, $config, $aiConfig, $request, $rawState, 'Summarize');

        $summaryReq = $fake->lastSummaryRequest();
        $this->assertNotNull($summaryReq);
        $summaryColKeys = array_column($summaryReq->schema->columns, 'key');
        $this->assertNotContains('secret_double_team', $summaryColKeys);
        $this->assertSame('[REDACTED_EMAIL]', $summaryReq->activeState['filters']['status']);
        $this->assertSame('[REDACTED_TOKEN]', $summaryReq->activeState['filters']['qb']['rules'][0]['value']);

        $encodedCharts = json_encode($summaryReq->aggregates->charts, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('alice@example.com', $encodedCharts);
        $this->assertStringNotContainsString('secret_double_team', json_encode($summaryReq->aggregates->summaries, JSON_THROW_ON_ERROR));
    }
}
