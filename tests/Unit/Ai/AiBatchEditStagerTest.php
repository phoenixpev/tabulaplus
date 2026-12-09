<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tabula\AbstractTable;
use Tabula\Ai\AiBatchEditStager;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiBatchEditRequest;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\SelectFilter;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiBatchEditStagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_stages_all_seven_cell_types_enforces_zero_db_writes_and_skips_noops_and_hallucinations(): void
    {
        $o1 = Order::create([
            'order_number' => 'ORD-101',
            'status' => 'pending',
            'amount_cents' => 5000,
            'is_priority' => false,
            'due_at' => '2026-05-01 00:00:00',
            'notes' => 'Old note',
            'internal_secret' => 'SECRET-101',
            'metadata' => ['qty' => 2, 'verified' => false, 'tags' => ['a', 'b']],
        ]);

        // Row 2 already matches all proposed values -> unchanged_count!
        Order::create([
            'order_number' => 'ORD-102',
            'status' => 'paid',
            'amount_cents' => 7500,
            'is_priority' => true,
            'due_at' => '2026-06-01 00:00:00',
            'notes' => 'Updated note',
            'internal_secret' => 'SECRET-102',
            'metadata' => ['qty' => 5, 'verified' => true, 'tags' => ['b', 'a']],
        ]);

        $table = $this->makeFullEditableTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->batchEdits(true);
        $request = Request::create('/orders/ai/batch-edits', 'POST');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $editableColumns = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $request);

        /** @var AiBatchEditStager $stager */
        $stager = $this->app->make(AiBatchEditStager::class);

        $driverResponse = new AiBatchEditDriverResponse(
            targetScope: 'query',
            targetQuery: [
                'filters' => ['currency' => 'USD', 'hallucinated_filter' => 'x'],
                'mode' => 'kanban', // forbidden presentation field in target_query
                'per_page' => 50,
                'group_by' => 'status',
            ],
            edits: [
                ['column_key' => 'internal_secret', 'interaction' => 'update', 'value' => 'HACKED'],
                ['column_key' => 'is_priority', 'interaction' => 'update', 'value' => true], // wrong interaction for toggle
                ['column_key' => 'notes', 'interaction' => 'update', 'value' => 'First draft'], // overridden by duplicate
                ['column_key' => 'notes', 'interaction' => 'update', 'value' => 'Updated note'],
                ['column_key' => 'qty', 'interaction' => 'update', 'value' => 5.0],
                ['column_key' => 'amount_cents', 'interaction' => 'update', 'value' => 7500],
                ['column_key' => 'due_at', 'interaction' => 'update', 'value' => '2026-06-01'],
                ['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid'],
                ['column_key' => 'tags', 'interaction' => 'update', 'value' => ['a', 'b']],
                ['column_key' => 'is_priority', 'interaction' => 'toggle', 'value' => true],
                ['column_key' => 'verified', 'interaction' => 'toggle', 'value' => true],
            ],
            explanation: 'Update USD orders across all editable fields.',
            confidence: 0.95,
        );

        $writeQueries = [];
        DB::listen(static function ($query) use (&$writeQueries): void {
            $sql = ltrim(strtoupper($query->sql));

            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'DELETE')) {
                $writeQueries[] = $query->sql;
            }
        });

        $result = $stager->stage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            editableColumns: $editableColumns,
            driverResponse: $driverResponse,
            rawCurrentState: [],
            selectedRowKeys: [],
            decodedSelectedIds: [],
            request: $request,
        );

        $this->assertSame([], $writeQueries);
        $this->assertSame('pending', $o1->fresh()->status);
        $this->assertSame(5000, $o1->fresh()->amount_cents);

        $arr = $result->toArray();
        $this->assertSame('query', $arr['target_scope']);
        $this->assertSame(['filters' => ['currency' => 'USD']], $arr['target_query_patch']);
        $this->assertCount(1, $arr['target_chips']);
        $this->assertContains('filters.hallucinated_filter', $arr['dropped_fields']);
        $this->assertContains('mode', $arr['dropped_fields']);
        $this->assertContains('per_page', $arr['dropped_fields']);
        $this->assertContains('group_by', $arr['dropped_fields']);
        $this->assertContains('edits.internal_secret', $arr['dropped_fields']);

        $this->assertSame([
            ['column_key' => 'internal_secret', 'reason' => 'column_not_editable'],
            ['column_key' => 'is_priority', 'reason' => 'invalid_interaction'],
            ['column_key' => 'notes', 'reason' => 'duplicate'],
        ], $arr['dropped_edits']);

        // ORD-101 had 8 editable columns: tags (['a', 'b'] == ['a', 'b']) is 1 no-op -> 7 drafts.
        // ORD-102 already matched all 8 columns (including qty 5 == 5.0, due_at 2026-06-01, tags ['b','a'] == ['a','b']) -> 8 no-ops.
        $this->assertSame(2, $arr['total_matching_rows']);
        $this->assertSame(1, $arr['affected_row_count']);
        $this->assertFalse($arr['truncated']);
        $this->assertCount(7, $arr['drafts']);
        $this->assertSame([
            'unauthorized_count' => 0,
            'locked_count' => 0,
            'validation_failed_count' => 0,
            'unchanged_count' => 9,
        ], $arr['skipped_summary']);

        $draftsByCol = [];
        foreach ($arr['drafts'] as $draft) {
            $draftsByCol[$draft['column']] = $draft;
            $this->assertSame('ORD-101', $draft['row_label']);
            $this->assertNotSame('SECRET-101', $draft['row_label']);
            $this->assertStringStartsWith('tb1_', $draft['row_key']);
            $this->assertNotNull($draft['_version']);
        }

        $this->assertSame('Updated note', $draftsByCol['notes']['proposed_value']);
        $this->assertTrue($draftsByCol['notes']['requires_confirm']);
        $this->assertSame(5.0, $draftsByCol['qty']['proposed_value']);
        $this->assertSame('$50.00', $draftsByCol['amount_cents']['current_display']);
        $this->assertSame('$75.00', $draftsByCol['amount_cents']['proposed_display']);
        $this->assertSame('2026-05-01', $draftsByCol['due_at']['current_display']);
        $this->assertSame('2026-06-01', $draftsByCol['due_at']['proposed_display']);
        $this->assertSame('Pending', $draftsByCol['status']['current_display']);
        $this->assertSame('Paid', $draftsByCol['status']['proposed_display']);
        $this->assertSame('Off', $draftsByCol['is_priority']['current_display']);
        $this->assertSame('On', $draftsByCol['is_priority']['proposed_display']);
        $this->assertSame('No', $draftsByCol['verified']['current_display']);
        $this->assertSame('Yes', $draftsByCol['verified']['proposed_display']);
    }

    public function test_skips_unauthorized_locked_validation_failed_rows_and_caps_at_max_changes(): void
    {
        $lockedOrder = Order::create(['order_number' => 'ORD-LOCKED', 'status' => 'pending', 'amount_cents' => 1000]);
        $unauthOrder = Order::create(['order_number' => 'ORD-UNAUTH', 'status' => 'draft', 'amount_cents' => 1000]);
        $invalidOrder = Order::create(['order_number' => 'ORD-INVALID', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-OK-1', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-OK-2', 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-OK-3', 'status' => 'pending', 'amount_cents' => 1000]);

        $userA = new GenericUser(['id' => 10, 'name' => 'Alice']);
        $userB = new GenericUser(['id' => 20, 'name' => 'Bob']);

        $reqA = Request::create('/orders');
        $reqA->setUserResolver(static fn (): GenericUser => $userA);

        $reqB = Request::create('/orders');
        $reqB->setUserResolver(static fn (): GenericUser => $userB);

        /** @var RowLockManager $locks */
        $locks = $this->app->make(RowLockManager::class);
        $locks->acquire('orders_stager_test', $lockedOrder->id, $reqB, ttlSeconds: 60, blockOtherEditors: true);

        $table = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'orders_stager_test';
            }

            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowBatchCellEditing(true, maxChangesPerBatch: 50)
                    ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status')->component(
                        SelectCell::make()
                            ->options(['draft' => 'Draft', 'pending' => 'Pending', 'paid' => 'Paid'])
                            ->optionsForRow(static fn (Order $row): array => $row->order_number === 'ORD-INVALID'
                                ? ['pending' => 'Pending'] // 'paid' invalid for this row!
                                : ['draft' => 'Draft', 'pending' => 'Pending', 'paid' => 'Paid'])
                            ->authorize(static fn (Request $req, Order $row): bool => $row->order_number !== 'ORD-UNAUTH'),
                    ),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->batchEdits(true, maxChanges: 2);
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $reqA);
        $editable = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $reqA);

        /** @var AiBatchEditStager $stager */
        $stager = $this->app->make(AiBatchEditStager::class);

        $result = $stager->stage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            editableColumns: $editable,
            driverResponse: new AiBatchEditDriverResponse(
                targetScope: 'query',
                targetQuery: [],
                edits: [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
                explanation: 'Mark as paid.',
            ),
            rawCurrentState: [],
            selectedRowKeys: [],
            decodedSelectedIds: [],
            request: $reqA,
        );

        $arr = $result->toArray();

        $this->assertTrue($arr['truncated']);
        $this->assertSame(2, $arr['capped_at']);
        $this->assertSame(6, $arr['total_matching_rows']);
        $this->assertSame(2, $arr['affected_row_count']);
        $this->assertCount(2, $arr['drafts']);
        $this->assertSame(['ORD-OK-1', 'ORD-OK-2'], array_column($arr['drafts'], 'row_label'));

        $this->assertSame([
            'unauthorized_count' => 1,
            'locked_count' => 1,
            'validation_failed_count' => 1,
            'unchanged_count' => 0,
        ], $arr['skipped_summary']);

        $this->assertCount(1, $arr['validation_skipped']);
        $this->assertSame('ORD-INVALID', $arr['validation_skipped'][0]['row_label']);
        $this->assertSame('status', $arr['validation_skipped'][0]['column']);

        $unauthEncodedKey = $this->app->make(RowKeyEncoderManager::class)->encoder($config->getRowKeyEncoder())->encode(
            $unauthOrder->id,
            $this->app->make(RowKeyEncoderManager::class)->tableScope($table),
            $this->app->make(RowKeyEncoderManager::class)->routeScope($table),
            $this->app->make(RowKeyEncoderManager::class)->actorScope($reqA),
        );

        // Ensure unauthorized row key/label never leaked anywhere in serialized output.
        $json = json_encode($arr, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ORD-UNAUTH', $json);
        $this->assertStringNotContainsString($unauthEncodedKey, $json);
    }

    public function test_selected_scope_rejects_tampered_keys_and_require_target_enforces_filter(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-SEL-1', 'status' => 'pending', 'amount_cents' => 1000]);
        $o2 = Order::create(['order_number' => 'ORD-SEL-2', 'status' => 'pending', 'amount_cents' => 2000]);

        $table = $this->makeFullEditableTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->batchEdits(true, requireTarget: true);
        $request = Request::create('/orders');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $editable = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $request);

        /** @var AiBatchEditStager $stager */
        $stager = $this->app->make(AiBatchEditStager::class);

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $validKey = $encoders->encoder($config->getRowKeyEncoder())->encode(
            $o2->id,
            $encoders->tableScope($table),
            $encoders->routeScope($table),
            $encoders->actorScope($request),
        );

        // Selected scope succeeds with requireTarget: true when selected_row_keys is present.
        $res = $stager->stage(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            editableColumns: $editable,
            driverResponse: new AiBatchEditDriverResponse(
                targetScope: 'selected',
                targetQuery: [],
                edits: [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
                explanation: 'Mark selected order paid.',
            ),
            rawCurrentState: [],
            selectedRowKeys: [$validKey],
            decodedSelectedIds: [],
            request: $request,
        );

        $this->assertCount(1, $res->drafts);
        $this->assertSame('ORD-SEL-2', $res->drafts[0]->rowLabel);
        $this->assertSame('selected', $res->targetScope);

        // Tampered selected key throws AuthorizationException.
        try {
            $stager->stage(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                editableColumns: $editable,
                driverResponse: new AiBatchEditDriverResponse(
                    targetScope: 'selected',
                    targetQuery: [],
                    edits: [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
                    explanation: 'Mark selected order paid.',
                ),
                rawCurrentState: [],
                selectedRowKeys: ['tb1_tampered_invalid_token'],
                decodedSelectedIds: [],
                request: $request,
            );
            $this->fail('Expected AuthorizationException on invalid row key.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Empty query scope with requireTarget: true throws 422 ai_batch_edit_target_required.
        try {
            $stager->stage(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                editableColumns: $editable,
                driverResponse: new AiBatchEditDriverResponse(
                    targetScope: 'query',
                    targetQuery: [],
                    edits: [['column_key' => 'status', 'interaction' => 'update', 'value' => 'paid']],
                    explanation: 'Mark all paid.',
                ),
                rawCurrentState: [],
                selectedRowKeys: [],
                decodedSelectedIds: [],
                request: $request,
            );
            $this->fail('Expected AiProposalException for missing batch edit target.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_batch_edit_target_required', $e->errorCode);
        }

        // All edits invalid -> throws 422 ai_proposal_empty.
        try {
            $stager->stage(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                editableColumns: $editable,
                driverResponse: new AiBatchEditDriverResponse(
                    targetScope: 'query',
                    targetQuery: ['filters' => ['currency' => 'USD']],
                    edits: [['column_key' => 'internal_secret', 'interaction' => 'update', 'value' => 'x']],
                    explanation: 'Bad edit.',
                ),
                rawCurrentState: [],
                selectedRowKeys: [],
                decodedSelectedIds: [],
                request: $request,
            );
            $this->fail('Expected AiProposalException for empty valid edits.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
        }

        unset($o1);
    }

    public function test_supports_collection_datasource_and_gemini_driver_structured_output(): void
    {
        $dsTable = new class extends AbstractTable
        {
            public function dataSource(): ?DataSource
            {
                return CollectionDataSource::make([
                    ['id' => 1, 'title' => 'Alpha', 'status' => 'draft'],
                    ['id' => 2, 'title' => 'Beta', 'status' => 'published'],
                ]);
            }

            public function configure(TableConfig $config): void
            {
                $config->allowBatchCellEditing(true)->versionColumn(null);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('title'),
                    TextColumn::make('status')->component(
                        SelectCell::make()->options(['draft' => 'Draft', 'published' => 'Published']),
                    ),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['draft' => 'Draft', 'published' => 'Published']),
                ];
            }
        };

        $config = $dsTable->resolveConfig();
        $aiConfig = AiConfig::make()->batchEdits(true);
        $request = Request::create('/items');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($dsTable, $config, $aiConfig, $request);
        $editable = $sanitizer->buildEditableColumns($dsTable, $config, $aiConfig, $request);

        /** @var AiBatchEditStager $stager */
        $stager = $this->app->make(AiBatchEditStager::class);

        $res = $stager->stage(
            table: $dsTable,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            editableColumns: $editable,
            driverResponse: new AiBatchEditDriverResponse(
                targetScope: 'query',
                targetQuery: ['filters' => ['status' => 'draft']],
                edits: [['column_key' => 'status', 'interaction' => 'update', 'value' => 'published']],
                explanation: 'Publish draft items.',
            ),
            rawCurrentState: [],
            selectedRowKeys: [],
            decodedSelectedIds: [],
            request: $request,
        );

        $this->assertCount(1, $res->drafts);
        $this->assertSame('Alpha', $res->drafts[0]->rowLabel);
        $this->assertSame('published', $res->drafts[0]->proposedValue);
        $this->assertNull($res->drafts[0]->version);

        // Verify GeminiAiDriver::proposeBatchEdits() sends schema-only structured output and parses cleanly.
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.5-flash-lite',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Publish all draft items.',
                                'target_scope' => 'query',
                                'target_query' => ['filters' => ['status' => 'draft']],
                                'edits' => [
                                    ['column_key' => 'status', 'interaction' => 'update', 'value' => 'published'],
                                ],
                                'confidence' => 0.91,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 110,
                    'candidatesTokenCount' => 42,
                    'totalTokenCount' => 152,
                ],
            ], 200),
        ]);

        $gemini = new GeminiAiDriver(apiKey: 'secret-test-key');
        $batchReq = new AiBatchEditRequest(
            tableName: 'items',
            prompt: 'Publish draft items',
            schema: $schema,
            editableColumns: $editable,
            currentState: [],
            selectedRowCount: 0,
            maxChanges: 50,
            maxOutputTokens: 1024,
        );

        $geminiRes = $gemini->proposeBatchEdits($batchReq);

        $this->assertSame('query', $geminiRes->targetScope);
        $this->assertSame(['filters' => ['status' => 'draft']], $geminiRes->targetQuery);
        $this->assertSame([['column_key' => 'status', 'interaction' => 'update', 'value' => 'published']], $geminiRes->edits);
        $this->assertSame(152, $geminiRes->usage?->totalTokens);

        Http::assertSent(static function (HttpClientRequest $httpReq): bool {
            $body = $httpReq->data();
            $schemaProp = $body['generationConfig']['responseJsonSchema'] ?? [];

            return isset($schemaProp['properties']['edits']['items']['properties']['column_key']['enum'])
                && $schemaProp['properties']['edits']['items']['properties']['column_key']['enum'] === ['status'];
        });

        // ArrayFakeAiDriver privacy assertion works for batch-edit requests alone.
        $fake = new ArrayFakeAiDriver;
        $fake->respondWithBatchEdits(['edits' => [['column_key' => 'status', 'interaction' => 'update', 'value' => 'published']]]);
        $fake->proposeBatchEdits($batchReq);
        $fake->assertBatchEditRequested(1)->assertNoRowDataSent()->assertBatchEditSchemaExcludesColumn('internal_secret');
    }

    private function makeFullEditableTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function configure(TableConfig $config): void
            {
                $config->allowBatchCellEditing(true, maxChangesPerBatch: 50);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('notes', 'Notes')
                        ->component(EditableTextCell::make()->nullable()->confirm('Confirm', 'Edit note?')),
                    NumberColumn::make('qty', 'Qty')
                        ->jsonPath('metadata.qty')
                        ->component(EditableNumberCell::make()->min(1)->max(10)),
                    MoneyColumn::make('amount_cents', 'Amount')
                        ->component(EditableMoneyCell::make()->currency('USD')->inCents(true)),
                    DateColumn::make('due_at', 'Due Date')
                        ->component(EditableDateCell::make()->nullable()),
                    TextColumn::make('status', 'Status')
                        ->component(SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid'])),
                    TextColumn::make('tags', 'Tags')
                        ->jsonPath('metadata.tags')
                        ->component(SelectCell::make()->multiple()->options(['a' => 'Alpha', 'b' => 'Beta'])),
                    BooleanColumn::make('is_priority', 'Priority')
                        ->component(ToggleCell::make()),
                    BooleanColumn::make('verified', 'Verified')
                        ->jsonPath('metadata.verified')
                        ->component(CheckboxCell::make()),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }
        };
    }
}
