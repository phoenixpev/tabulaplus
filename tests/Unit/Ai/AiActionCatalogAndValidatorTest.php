<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DownloadAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\FrontendAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\RouteAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\TransitionAction;
use Tabula\Ai\AiActionCatalogBuilder;
use Tabula\Ai\AiActionProposalValidator;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Ai\DTO\AiActionDriverResponse;
use Tabula\Ai\DTO\AiActionRequest;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\TableAiService;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\TableAiDriver;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\ActionVariant;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiActionCatalogAndValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_double_opt_in_defaults_and_non_function_action_types_rejected(): void
    {
        $aiConfig = AiConfig::make();
        $this->assertFalse($aiConfig->allowsActions());
        $this->assertFalse($aiConfig->allowsBulkActions());
        $this->assertTrue($aiConfig->requiresTypedConfirmForDanger());

        $req = Request::create('/');

        // Action defaults to not AI-callable.
        $rowDefault = RowAction::make('approve')->handle(static fn () => null);
        $this->assertFalse($rowDefault->isAiCallable());
        $this->assertArrayNotHasKey('ai_callable', $rowDefault->toSchema($req));

        // Setting danger confirmation, description, or examples must NOT implicitly enable aiCallable.
        $dangerOnly = ForceDeleteAction::make();
        $this->assertFalse($dangerOnly->isAiCallable());
        $this->assertTrue($dangerOnly->requiresAiDangerConfirm($aiConfig));
        $this->assertSame('DELETE', $dangerOnly->getAiDangerConfirmPhrase());
        $this->assertArrayNotHasKey('ai_callable', $dangerOnly->toSchema($req));

        $descOnly = RowAction::make('note')
            ->handle(static fn () => null)
            ->aiDescription("Hello\x00World")
            ->aiExamples(['one', 'two', 'three', 'four'])
            ->aiRequireDangerConfirm(true, 'CONFIRM');
        $this->assertFalse($descOnly->isAiCallable());
        $this->assertSame('Hello World', $descOnly->getAiDescription());
        $this->assertCount(3, $descOnly->getAiExamples());
        $this->assertSame('CONFIRM', $descOnly->getAiDangerConfirmPhrase());

        // Function action with explicit opt-in works and emits ai_callable: true in schema.
        $optedIn = RowAction::make('refund')
            ->variant(ActionVariant::Danger)
            ->handle(static fn () => null)
            ->aiCallable();
        $this->assertTrue($optedIn->isAiCallable());
        $this->assertTrue($optedIn->toSchema($req)['ai_callable'] ?? false);
        $this->assertTrue($optedIn->requiresAiDangerConfirm($aiConfig));
        $this->assertFalse($optedIn->requiresAiDangerConfirm(AiConfig::make()->requireTypedConfirmForDanger(false)));

        // Non-Function types MUST never report isAiCallable(), even when aiCallable(true) is invoked.
        $nonFunctions = [
            RouteAction::make('visit')->url('/home')->aiCallable(),
            FrontendAction::make('emit')->frontend('custom:event')->aiCallable(),
            ModalAction::make('modal')->modal('EditModal')->aiCallable(),
            TableModalAction::make('sub')->tableModal(CatalogUnitTable::class)->aiCallable(),
            DownloadAction::make('csv')->download(static fn () => null)->aiCallable(),
            RowAction::make('mutated')->handle(static fn () => null)->url('/custom')->aiCallable(),
        ];

        foreach ($nonFunctions as $action) {
            $this->assertFalse($action->isAiCallable(), $action::class.' must never be AI-callable.');
            $this->assertArrayNotHasKey('ai_callable', $action->toSchema($req));
        }
    }

    public function test_ai_config_clamping_and_policy_resolver_ai_abilities(): void
    {
        config()->set('tabula.ai.actions.hard_max_affected_rows', 5000);
        $cfg = AiConfig::make()
            ->maxActionAffectedRows(99999)
            ->actionTokenTtlSeconds(99999)
            ->actionPreviewColumns(['order_number', 'status', 'status', '']);

        $this->assertSame(5000, $cfg->getMaxActionAffectedRows());
        $this->assertSame(1800, $cfg->getActionTokenTtlSeconds());
        $this->assertSame(['order_number', 'status'], $cfg->getActionPreviewColumns());

        $cfgMin = AiConfig::make()->maxActionAffectedRows(0)->actionTokenTtlSeconds(5);
        $this->assertSame(1, $cfgMin->getMaxActionAffectedRows());
        $this->assertSame(30, $cfgMin->getActionTokenTtlSeconds());

        $table = new PolicyAiActionTable;
        $tableConfig = $table->resolveConfig();
        $aiConfig = $tableConfig->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);

        $analyst = new GenericUser(['id' => 1, 'role' => 'analyst']);
        $operator = new GenericUser(['id' => 2, 'role' => 'operator']);

        $reqAnalyst = Request::create('/');
        $reqAnalyst->setUserResolver(static fn () => $analyst);

        $reqOperator = Request::create('/');
        $reqOperator->setUserResolver(static fn () => $operator);

        $this->assertFalse(PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $tableConfig, $reqAnalyst));
        $this->assertFalse(PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $tableConfig, $reqAnalyst));
        $this->assertTrue(PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $tableConfig, $reqOperator));
        $this->assertTrue(PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $tableConfig, $reqOperator));
    }

    public function test_catalog_builder_classifies_scope_strictly_by_builder_list_membership(): void
    {
        $table = new CatalogUnitTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);

        $req = Request::create('/');
        $builder = new AiActionCatalogBuilder;
        $catalog = $builder->build($table, $config, $aiConfig, $req);

        // DeleteAction extends BulkAction, yet lives in rowActions() -> must be cataloged with scope === 'row'!
        $this->assertNotNull($catalog->find('row_soft_delete', 'row'));
        $this->assertNull($catalog->find('row_soft_delete', 'bulk'));

        // TransitionAction extends Action, yet lives in bulkActions() -> must be cataloged with scope === 'bulk'!
        $this->assertNotNull($catalog->find('bulk_transition', 'bulk'));
        $this->assertNull($catalog->find('bulk_transition', 'row'));

        // Authorized group action included; unauthorized group/action excluded; non-aiCallable excluded.
        $this->assertNotNull($catalog->find('bulk_edit', 'bulk'));
        $this->assertNull($catalog->find('secret_bulk', 'bulk'));
        $this->assertNull($catalog->find('non_ai_row', 'row'));

        // DataSource tables fail closed with empty catalog & hasAnyCallableAction === false.
        $dsTable = new DataSourceAiTable;
        $dsConfig = $dsTable->resolveConfig();
        $this->assertTrue($builder->build($dsTable, $dsConfig, $aiConfig, $req)->isEmpty());
        $this->assertFalse($builder->hasAnyCallableAction($dsTable, $dsConfig, $aiConfig, $req, 'row'));
        $this->assertFalse($builder->hasAnyCallableAction($dsTable, $dsConfig, $aiConfig, $req, 'bulk'));
    }

    public function test_proposal_validator_strips_unsafe_fields_validates_types_and_fails_closed_on_unconstrained_query(): void
    {
        $table = new CatalogUnitTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);
        $req = Request::create('/');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $req);
        $catalogBuilder = new AiActionCatalogBuilder;
        $catalog = $catalogBuilder->build($table, $config, $aiConfig, $req);

        /** @var AiActionProposalValidator $validator */
        $validator = $this->app->make(AiActionProposalValidator::class);

        // 1. Disallowed / hallucinated action fails 422 ai_action_not_allowed.
        try {
            $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
                actionKey: 'secret_bulk',
                scope: 'bulk',
                targetMode: 'query',
                targetQuery: ['filters' => ['status' => 'pending']],
            ), [], false, null, $req);
            $this->fail('Expected ai_action_not_allowed.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_action_not_allowed', $e->errorCode);
        }

        // 2. Dropping invalid/excluded constraints leaves unconstrained query -> fail closed 422 ai_proposal_empty.
        try {
            $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
                actionKey: 'mark_paid',
                scope: 'bulk',
                targetMode: 'query',
                targetQuery: [
                    'filters' => [
                        'excluded_filter' => 'secret',
                        'nonexistent' => '1',
                    ],
                ],
            ), [], false, null, $req);
            $this->fail('Expected ai_proposal_empty when dropping unsafe filters leaves unconstrained query.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
        }

        // 3. current_selection without active selection -> fail closed 422 ai_proposal_empty.
        try {
            $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
                actionKey: 'mark_paid',
                scope: 'bulk',
                targetMode: 'current_selection',
                targetQuery: null,
            ), [], hasSelection: false, contextRowId: null, request: $req);
            $this->fail('Expected ai_proposal_empty when no selection.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
        }

        // 4. Valid target_query + field type sanitization (select out-of-range, invalid date, toggle, prototype pollution, control bytes).
        $validated = $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
            actionKey: 'mark_paid',
            scope: 'bulk',
            targetMode: 'query',
            targetQuery: [
                'filters' => ['status' => 'pending', 'excluded_filter' => 'x'],
            ],
            inputValues: [
                'priority' => 'invalid_choice',
                'due_date' => '2026-02-31',
                'notify' => 'true',
                'note' => "Valid\x00 note",
                'unknown_field' => 'hack',
                '__proto__' => ['x' => 1],
            ],
            explanation: "Mark pending orders paid\x07",
            confidence: 2.5,
            ambiguities: ["Check amount\x01", ''],
        ), [], hasSelection: false, contextRowId: null, request: $req);

        $this->assertSame(1.0, $validated['confidence']);
        $this->assertSame('Mark pending orders paid', $validated['explanation']);
        $this->assertSame(['Check amount'], $validated['ambiguities']);
        $this->assertContains('input.priority', $validated['dropped_fields']);
        $this->assertContains('input.due_date', $validated['dropped_fields']);
        $this->assertContains('input.unknown_field', $validated['dropped_fields']);
        $this->assertContains('input.__proto__', $validated['dropped_fields']);
        $this->assertTrue($validated['input_values']['notify']);
        $this->assertSame('Valid note', $validated['input_values']['note']);
        $this->assertSame('default_reason', $validated['input_values']['reason']);

        // 5. BulkEditAction pre-fills checked_fields and unwraps fields cleanly.
        $bulkEditValidated = $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
            actionKey: 'bulk_edit',
            scope: 'bulk',
            targetMode: 'query',
            targetQuery: ['filters' => ['status' => 'pending']],
            inputValues: ['status' => 'paid', 'notes' => 'Batch settled'],
            explanation: 'Bulk edit pending orders to paid.',
        ), [], false, null, $req);

        $this->assertTrue($bulkEditValidated['is_bulk_edit']);
        $this->assertSame(['status', 'notes'], $bulkEditValidated['checked_fields']);
        $this->assertSame([], $bulkEditValidated['input_errors']);
    }

    public function test_gemini_null_and_unsupported_driver_propose_action(): void
    {
        // NullAiDriver throws 503 ai_driver_unavailable.
        try {
            (new NullAiDriver)->proposeAction(new AiActionRequest(
                tableName: 'orders',
                prompt: 'mark paid',
                schema: (new AiSchemaSanitizer)->buildSchema(new CatalogUnitTable, (new CatalogUnitTable)->resolveConfig(), AiConfig::make(), Request::create('/')),
                catalog: new AiActionCatalog([], 'h'),
                currentState: [],
                hasActiveSelection: false,
                activeSelectionCount: 0,
                hasContextRow: false,
            ));
            $this->fail('Expected NullAiDriver to throw.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('unconfigured_driver', $e->reason);
        }

        // Custom TableAiDriver that does NOT implement TableAiActionDriver throws unsupportedCapability (503).
        Tabula::extendAiDriver('query_only', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse([], '', 1.0);
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('', [], [], []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([], [], []);
            }
        });
        config()->set('tabula.ai.driver', 'query_only');

        try {
            /** @var TableAiService $service */
            $service = $this->app->make(TableAiService::class);
            $table = new CatalogUnitTable;
            $config = $table->resolveConfig();
            $service->proposeAction($table, $config, $config->getAiConfig(), Request::create('/'), 'mark paid');
            $this->fail('Expected unsupportedCapability exception.');
        } catch (AiDriverUnavailableException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('unsupported_capability', $e->reason);
        }

        // GeminiAiDriver::proposeAction() sends Draft 2020-12 schema and contains ZERO masked columns or row values.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.5-flash-lite-001',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'action_key' => 'mark_paid',
                                'scope' => 'bulk',
                                'target_mode' => 'query',
                                'target_query' => ['filters' => ['status' => 'pending']],
                                'input_values' => ['note' => 'Settled by Gemini'],
                                'explanation' => 'Mark pending orders as paid.',
                                'confidence' => 0.92,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 250,
                    'candidatesTokenCount' => 60,
                    'totalTokenCount' => 310,
                ],
            ], 200),
        ]);

        $table = new CatalogUnitTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $req = Request::create('/');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $req);
        $catalog = (new AiActionCatalogBuilder)->build($table, $config, $aiConfig, $req);

        $gemini = new GeminiAiDriver(apiKey: 'secret-test-key', model: 'gemini-3.5-flash-lite');
        $response = $gemini->proposeAction(new AiActionRequest(
            tableName: 'orders',
            prompt: 'mark pending orders paid',
            schema: $schema,
            catalog: $catalog,
            currentState: ['tab' => 'all'],
            hasActiveSelection: false,
            activeSelectionCount: 0,
            hasContextRow: false,
        ));

        $this->assertSame('mark_paid', $response->actionKey);
        $this->assertSame('bulk', $response->scope);
        $this->assertSame('query', $response->targetMode);
        $this->assertSame(['note' => 'Settled by Gemini'], $response->inputValues);
        $this->assertSame('gemini-3.5-flash-lite-001', $response->model);
        $this->assertSame(310, $response->usage?->totalTokens);

        Http::assertSent(function ($httpRequest): bool {
            $rawBody = $httpRequest->body();
            $data = $httpRequest->data();

            return ! str_contains($rawBody, 'internal_secret')
                && ! str_contains($rawBody, 'excluded_filter')
                && isset($data['generationConfig']['responseJsonSchema']['properties']['action_key']);
        });
    }

    public function test_target_query_schema_and_validator_reject_date_window_only_constraints(): void
    {
        $table = new CatalogUnitTable;
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);
        $req = Request::create('/');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $req);
        $catalog = (new AiActionCatalogBuilder)->build($table, $config, $aiConfig, $req);

        $outputSchema = $catalog->toOutputJsonSchema($schema);
        $targetQueryProps = $outputSchema['properties']['target_query']['properties'] ?? [];
        $this->assertArrayNotHasKey('date_start', $targetQueryProps);
        $this->assertArrayNotHasKey('date_end', $targetQueryProps);
        $this->assertArrayNotHasKey('date_period', $targetQueryProps);
        $this->assertArrayHasKey('filters', $targetQueryProps);
        $this->assertArrayHasKey('search', $targetQueryProps);

        /** @var AiActionProposalValidator $validator */
        $validator = $this->app->make(AiActionProposalValidator::class);

        // Date-only or non-constraining target_query must fail closed with 422 ai_proposal_empty.
        foreach ([
            ['date_start' => '2026-01-01', 'date_end' => '2026-01-31'],
            ['date_period' => 'month'],
            ['date_period' => 'month', 'per_page' => 25],
        ] as $unconstrainedQuery) {
            try {
                $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
                    actionKey: 'mark_paid',
                    scope: 'bulk',
                    targetMode: 'query',
                    targetQuery: $unconstrainedQuery,
                ), [], false, null, $req);
                $this->fail('Expected ai_proposal_empty for unconstrained date-window target_query.');
            } catch (AiProposalException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertSame('ai_proposal_empty', $e->errorCode);
            }
        }

        // Accompanied by a real filter constraint, date_* fields are stripped into dropped_fields cleanly.
        $validated = $validator->validate($table, $config, $aiConfig, $schema, $catalog, new AiActionDriverResponse(
            actionKey: 'mark_paid',
            scope: 'bulk',
            targetMode: 'query',
            targetQuery: [
                'filters' => ['status' => 'pending'],
                'date_start' => '2026-01-01',
                'date_period' => 'month',
            ],
        ), [], false, null, $req);

        $this->assertContains('date_start', $validated['dropped_fields']);
        $this->assertContains('date_period', $validated['dropped_fields']);
        $this->assertNull($validated['target_state']->dateStart);
        $this->assertNull($validated['target_state']->datePeriod);
        $this->assertSame('pending', $validated['target_state']->filters['status'] ?? null);
        $this->assertNull($validated['target_state']->filters['excluded_filter'] ?? null);
    }
}

final class CatalogUnitTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static fn (AiConfig $ai) => $ai
            ->actions(true)
            ->bulkActions(true)
            ->excludeFilters(['excluded_filter'])
            ->excludeColumns(['notes_secret']));
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number', 'internal_secret']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->searchable(),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            SelectFilter::make('excluded_filter')->options(['x' => 'X']),
        ];
    }

    public function rowActions(): array
    {
        return [
            DeleteAction::make('row_soft_delete')->aiCallable(),
            RowAction::make('non_ai_row')->handle(static fn () => null),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('mark_paid')
                ->fields([
                    ActionField::select('priority', 'Priority', ['low' => 'Low', 'high' => 'High']),
                    ActionField::date('due_date', 'Due Date'),
                    ActionField::checkbox('notify', 'Notify'),
                    ActionField::text('note', 'Note'),
                    ActionField::text('reason', 'Reason')->default('default_reason')->required(),
                ])
                ->handle(static fn () => null)
                ->aiCallable(),
            BulkEditAction::make('bulk_edit')
                ->fields([
                    BulkEditField::select('status')->options(['pending' => 'Pending', 'paid' => 'Paid'])->required(),
                    BulkEditField::text('notes'),
                ])
                ->aiCallable(),
            TransitionAction::make('bulk_transition', 'Advance')
                ->column('status')
                ->from('pending')
                ->to('paid')
                ->aiCallable(),
            ActionGroup::make('restricted', 'Restricted Group', [
                BulkAction::make('secret_bulk')->handle(static fn () => null)->aiCallable(),
            ])->authorize(false),
        ];
    }
}

final class PolicyAiActionPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function aiActions(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'operator';
    }

    public function aiBulkActions(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'operator';
    }
}

final class PolicyAiActionTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(PolicyAiActionPolicy::class)
            ->ai(static fn (AiConfig $ai) => $ai->actions(true)->bulkActions(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class DataSourceAiTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return new CollectionDataSource([
            ['id' => 1, 'order_number' => 'ORD-1'],
        ]);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static fn (AiConfig $ai) => $ai->actions(true)->bulkActions(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowActions(): array
    {
        return [RowAction::make('ping')->handle(static fn () => null)->aiCallable()];
    }

    public function bulkActions(): array
    {
        return [BulkAction::make('bulk_ping')->handle(static fn () => null)->aiCallable()];
    }
}
