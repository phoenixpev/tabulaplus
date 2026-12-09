<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\PinPosition;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiColumnLayoutValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_validates_full_preset_proposal_and_emits_deterministic_chips(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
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
                proposedState: [],
                explanation: 'Moving Order #, Customer, and Amount first, pinning Order # on the left, switching to compact density, and wrapping Notes.',
                confidence: 0.97,
                uiPatch: [
                    'move_columns_first' => ['order_number', 'customer_name', 'amount_cents'],
                    'pin_left' => ['order_number'],
                    'density' => 'COMPACT',
                    'column_wrap' => ['notes' => 'WRAP'],
                ],
            ),
            currentState: ['per_page' => 25],
            mergeMode: 'merge',
            request: $request,
            currentUiState: [
                'column_order' => ['id', 'status', 'notes', 'order_number', 'customer_name', 'amount_cents'],
                'column_pinning' => ['left' => [], 'right' => []],
                'density' => 'comfortable',
                'wrap' => 'truncate',
            ],
        );

        $this->assertSame([], $proposal->patch);
        $this->assertSame(25, $proposal->validatedState->perPage);
        $this->assertSame([
            'move_columns_first' => ['order_number', 'customer_name', 'amount_cents'],
            'pin_left' => ['order_number'],
            'density' => 'compact',
            'column_wrap' => ['notes' => 'wrap'],
        ], $proposal->uiPatch);
        $this->assertSame([], $proposal->droppedFields);
        $this->assertSame([
            [
                'type' => 'move_columns_first',
                'key' => 'move_columns_first',
                'label' => 'Move first',
                'value_label' => 'Order #, Customer, Amount',
            ],
            [
                'type' => 'pin_left',
                'key' => 'order_number',
                'label' => 'Pin left',
                'value_label' => 'Order #',
            ],
            [
                'type' => 'density',
                'key' => 'compact',
                'label' => 'Density',
                'value_label' => 'Compact',
            ],
            [
                'type' => 'column_wrap',
                'key' => 'notes',
                'label' => 'Wrap',
                'value_label' => 'Notes',
            ],
        ], $proposal->appliedChips);
    }

    public function test_strips_non_pinnable_locked_masked_hidden_excluded_and_invalid_enum_values(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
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
                proposedState: [],
                explanation: 'Attempt layout changes including disallowed targets.',
                uiPatch: [
                    '__proto__' => ['polluted' => true],
                    'move_columns_first' => ['id', 'internal_secret', 'hidden_col', 'excluded_col', 'customer_name', 'amount_cents', 'customer_name'],
                    'pin_left' => ['notes', 'internal_secret', 'order_number'],
                    'density' => 'ultra',
                    'wrap' => 'ellipsis',
                    'column_wrap' => [
                        '__proto__' => 'wrap',
                        'internal_secret' => 'wrap',
                        'hidden_col' => 'wrap',
                        'excluded_col' => 'wrap',
                        'notes' => 'ellipsis',
                        'status' => 'nowrap',
                    ],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'move_columns_first' => ['customer_name', 'amount_cents'],
            'pin_left' => ['order_number'],
            'column_wrap' => ['status' => 'nowrap'],
        ], $proposal->uiPatch);

        foreach ([
            'ui_patch.__proto__',
            'ui_patch.move_columns_first.id',
            'ui_patch.move_columns_first.internal_secret',
            'ui_patch.move_columns_first.hidden_col',
            'ui_patch.move_columns_first.excluded_col',
            'ui_patch.pin_left.notes',
            'ui_patch.pin_left.internal_secret',
            'ui_patch.density',
            'ui_patch.wrap',
            'ui_patch.column_wrap.__proto__',
            'ui_patch.column_wrap.internal_secret',
            'ui_patch.column_wrap.hidden_col',
            'ui_patch.column_wrap.excluded_col',
            'ui_patch.column_wrap.notes',
        ] as $expectedDropped) {
            $this->assertContains($expectedDropped, $proposal->droppedFields);
        }
    }

    public function test_resolves_ordering_and_pinning_conflicts_and_formats_long_column_order_chips(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // 1. column_order beats move_columns_first/last; pin_left beats pin_right; pin_* beats unpin_columns.
        $resolved = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Reorder and pin columns.',
                uiPatch: [
                    'column_order' => ['amount_cents', 'customer_name', 'order_number', 'status', 'notes'],
                    'move_columns_first' => ['notes'],
                    'move_columns_last' => ['status'],
                    'pin_left' => ['order_number'],
                    'pin_right' => ['order_number', 'status'],
                    'unpin_columns' => ['order_number', 'status', 'amount_cents'],
                    'wrap' => 'wrap',
                    'reset_layout' => false,
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'column_order' => ['amount_cents', 'customer_name', 'order_number', 'status', 'notes'],
            'pin_left' => ['order_number'],
            'pin_right' => ['status'],
            'unpin_columns' => ['amount_cents'],
            'wrap' => 'wrap',
        ], $resolved->uiPatch);
        $this->assertContains('ui_patch.move_columns_first', $resolved->droppedFields);
        $this->assertContains('ui_patch.move_columns_last', $resolved->droppedFields);
        $this->assertContains('ui_patch.pin_right.order_number', $resolved->droppedFields);
        $this->assertContains('ui_patch.unpin_columns.order_number', $resolved->droppedFields);
        $this->assertContains('ui_patch.unpin_columns.status', $resolved->droppedFields);

        $this->assertSame([
            ['type' => 'column_order', 'key' => 'column_order', 'label' => 'Order', 'value_label' => 'Amount, Customer, Order #, Status +1'],
            ['type' => 'pin_left', 'key' => 'order_number', 'label' => 'Pin left', 'value_label' => 'Order #'],
            ['type' => 'pin_right', 'key' => 'status', 'label' => 'Pin right', 'value_label' => 'Status'],
            ['type' => 'unpin_column', 'key' => 'amount_cents', 'label' => 'Unpin', 'value_label' => 'Amount'],
            ['type' => 'wrap', 'key' => 'wrap', 'label' => 'Text wrap', 'value_label' => 'Wrap'],
        ], $resolved->appliedChips);

        // 2. move_columns_first beats move_columns_last on overlapping keys.
        $moveConflict = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Move columns.',
                uiPatch: [
                    'move_columns_first' => ['order_number', 'amount_cents'],
                    'move_columns_last' => ['amount_cents', 'notes'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'move_columns_first' => ['order_number', 'amount_cents'],
            'move_columns_last' => ['notes'],
        ], $moveConflict->uiPatch);
        $this->assertContains('ui_patch.move_columns_last.amount_cents', $moveConflict->droppedFields);
    }

    public function test_reset_layout_composes_and_individual_table_gates_strip_disabled_fields(): void
    {
        $table = $this->makeTable();
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');

        // Pinning & wrap disabled on TableConfig.
        $config = $table->resolveConfig()
            ->allowColumnPinning(false)
            ->allowWrapToggle(false);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Reset layout and switch to spacious density.',
                uiPatch: [
                    'reset_layout' => true,
                    'density' => 'spacious',
                    'pin_left' => ['order_number'],
                    'wrap' => 'wrap',
                    'column_wrap' => ['notes' => 'wrap'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'reset_layout' => true,
            'density' => 'spacious',
        ], $proposal->uiPatch);
        $this->assertContains('ui_patch.pin_left', $proposal->droppedFields);
        $this->assertContains('ui_patch.wrap', $proposal->droppedFields);
        $this->assertContains('ui_patch.column_wrap', $proposal->droppedFields);
        $this->assertSame('reset_layout', $proposal->appliedChips[0]['type']);
        $this->assertSame('Layout', $proposal->appliedChips[0]['label']);
        $this->assertSame('Reset to defaults', $proposal->appliedChips[0]['value_label']);

        // Disabled columnLayout strips layout ui_patch and throws emptyProposal when no query patch exists.
        $disabledAi = AiConfig::make()->columnLayout(false);
        $disabledSchema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $disabledAi, $request);

        try {
            $validator->validate(
                table: $table,
                config: $table->resolveConfig(),
                aiConfig: $disabledAi,
                schema: $disabledSchema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Compact density',
                    uiPatch: ['density' => 'compact'],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException::emptyProposal().');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('ui_patch.density', $e->droppedFields);
        }
    }

    public function test_combined_proposal_survives_when_all_query_fields_fail_validation(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->columnLayout(true)->excludeColumns(['excluded_col']);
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
                    'filters' => ['status' => 'INVALID_STATUS'],
                    'tab' => 'nonexistent_tab',
                ],
                explanation: 'Invalid query with valid layout preset.',
                uiPatch: [
                    'density' => 'compact',
                    'move_columns_first' => ['amount_cents'],
                ],
            ),
            currentState: ['per_page' => 25],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->patch);
        $this->assertSame(25, $proposal->validatedState->perPage);
        $this->assertSame([
            'move_columns_first' => ['amount_cents'],
            'density' => 'compact',
        ], $proposal->uiPatch);
        $this->assertContains('filters.status', $proposal->droppedFields);
        $this->assertContains('tab', $proposal->droppedFields);
    }

    public function test_invalid_column_order_falls_back_to_move_first_invalid_reset_dropped_and_labels_sanitized(): void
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
                    TextColumn::make('id', 'ID')->meta(['locked' => true]),
                    TextColumn::make('order_number', "Order\x00 # ".str_repeat('X', 220)),
                    MoneyColumn::make('amount_cents', 'Amount'),
                    TextColumn::make('notes', 'Notes'),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->columnLayout(true);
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
                proposedState: [],
                explanation: 'Fallback move first',
                uiPatch: [
                    'column_order' => ['nonexistent'],
                    'move_columns_first' => ['amount_cents'],
                    'move_columns_last' => ['notes'],
                    'pin_right' => ['order_number'],
                    'reset_layout' => 'yes',
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            currentUiState: [
                'column_order' => ['id', 'order_number', 'amount_cents', 'notes'],
                'column_pinning' => ['left' => ['order_number'], 'right' => []],
            ],
        );

        $this->assertSame([
            'move_columns_first' => ['amount_cents'],
            'move_columns_last' => ['notes'],
            'pin_right' => ['order_number'],
        ], $proposal->uiPatch);
        $this->assertContains('ui_patch.column_order.nonexistent', $proposal->droppedFields);
        $this->assertContains('ui_patch.reset_layout', $proposal->droppedFields);

        $pinRightChip = $proposal->appliedChips[2];
        $this->assertSame('pin_right', $pinRightChip['type']);
        $this->assertStringNotContainsString("\x00", $pinRightChip['value_label']);
        $this->assertSame(200, mb_strlen($pinRightChip['value_label']));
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
                    ->perPageOptions([10, 25, 50])
                    ->defaultDensity(TableDensity::Comfortable);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('id', 'ID')->meta(['locked' => true]),
                    TextColumn::make('order_number', 'Order #')->defaultPin(PinPosition::Left)->sortable(),
                    TextColumn::make('customer_name', 'Customer')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('status', 'Status')->sortable(),
                    TextColumn::make('notes', 'Notes')->pinnable(false)->wrap(WrapMode::Truncate),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('excluded_col', 'Excluded'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }
        };
    }
}
