<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DownloadAction;
use Tabula\Actions\DuplicateAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\EmptyState;
use Tabula\Actions\ExportSelectedAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\FrontendAction;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\HeaderAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RouteAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\ToggleAction;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Enums\ActionType;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\QuickCreatePosition;
use Tabula\Events\TableActionExecuted;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\TabulaManager;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class SelectionAndActionsUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_selection_config_actions_empty_state_quick_create_and_authorize_many_serialize_properly(): void
    {
        Order::create([
            'order_number' => 'ORD-OK',
            'status' => 'pending',
            'amount_cents' => 1000,
            'currency' => 'USD',
        ]);
        Order::create([
            'order_number' => 'ORD-CANCELLED',
            'status' => 'cancelled',
            'amount_cents' => 2000,
            'currency' => 'EUR',
        ]);

        $authManyCalls = 0;

        $table = new class($authManyCalls) extends AbstractTable
        {
            public function __construct(public int &$authManyCalls) {}

            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->selection(static function (SelectionConfig $selection): void {
                        $selection
                            ->selectableWhen(
                                static fn (Order $o): bool => $o->status !== 'cancelled',
                                static fn (Order $o): string => "Cancelled {$o->order_number}",
                            )
                            ->matchSelectedBy(['status', 'currency'], 'Same status and currency required.')
                            ->allowSelectAllMatching(true);
                    })
                    ->selectionSummaries([
                        'amount_cents' => Sum::make()->label('Selected Total'),
                    ]);
            }

            public function headerActions(): array
            {
                return [
                    CreateAction::make(),
                    HeaderAction::make('export_link', 'Export Link')
                        ->url('/export-custom'),
                ];
            }

            public function rowActions(): array
            {
                $approve = RowAction::make('approve', 'Approve')
                    ->authorizeMany(function (Request $req, Collection $rows): array {
                        $this->authManyCalls++;
                        $map = [];

                        foreach ($rows as $row) {
                            $map[$row->id] = $row->status === 'pending';
                        }

                        return $map;
                    })
                    ->handle(static fn () => ActionResult::success());

                return [
                    $approve,
                    ToggleAction::make('priority', 'Toggle Priority')
                        ->attribute('is_priority')
                        ->trueLabel('Unmark Priority')
                        ->falseLabel('Mark Priority'),
                    ActionGroup::make('hidden_group', 'Admin', [
                        RowAction::make('secret', 'Secret')->authorize(false),
                    ]),
                    ActionGroup::make('more', 'More', [
                        OpenDetailAction::make()->presentation(DetailPresentation::SlideOver),
                        DuplicateAction::make(),
                    ]),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    BulkEditAction::make()
                        ->eligibleWhen(static fn (Order $o): bool => $o->status !== 'cancelled')
                        ->fields([
                            BulkEditField::select('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed']),
                        ]),
                    ExportSelectedAction::make()->format('xlsx'),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()
                    ->position(QuickCreatePosition::Top)
                    ->triggerLabel('Add order')
                    ->fields([
                        QuickCreateField::text('order_number')->required(),
                        QuickCreateField::money('amount_cents')->required(),
                    ]);
            }

            public function emptyState(): ?EmptyState
            {
                return EmptyState::make()
                    ->heading('Nothing here')
                    ->description('Create an order to start.')
                    ->action(HeaderAction::make('first', 'Create first')->url('/orders/create'))
                    ->filteredHeading('No matches')
                    ->filteredDescription('Reset filters.');
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $request = Request::create('/orders');

        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $request);
        $payload = $this->app->make(TablePayloadSerializer::class)->serialize($table, $config, $state, $execution, $request);

        $schema = $payload['schema'];
        $this->assertTrue($schema['capabilities']['row_selection']);
        $this->assertTrue($schema['capabilities']['selection_summaries']);
        $this->assertSame([
            'enabled' => true,
            'select_all_matching' => true,
            'pin_selected_rows' => true,
            'summaries' => ['amount_cents'],
            'match_columns' => ['status', 'currency'],
            'match_reason' => 'Same status and currency required.',
        ], $schema['selection']);

        $this->assertSame('top', $schema['quick_create']['position']);
        $this->assertSame('Add order', $schema['quick_create']['trigger_label']);
        $this->assertCount(2, $schema['quick_create']['fields']);

        $this->assertSame('Nothing here', $schema['empty_state']['heading']);
        $this->assertSame('first', $schema['empty_state']['action']['key']);

        $this->assertCount(2, $schema['header_actions']);
        // hidden_group omitted because all children unauthorized; more group preserved.
        $this->assertCount(3, $schema['row_actions']);
        $this->assertSame('group', $schema['row_actions'][2]['type']);
        $this->assertCount(2, $schema['bulk_actions']);

        // Batch authorization ran exactly once for the page!
        $this->assertSame(1, $authManyCalls);

        $row0 = $payload['data'][0];
        $row1 = $payload['data'][1];

        $this->assertTrue($row0['_selectable']);
        $this->assertNull($row0['_unselectable_reason']);
        $this->assertSame(['status' => 'pending', 'currency' => 'USD'], $row0['_selection_cohort']);
        $this->assertSame(['bulk_edit', 'export_selected'], $row0['_bulk_actions']);
        $this->assertSame(['approve', 'priority', 'open_detail', 'duplicate'], $row0['_actions']);
        $this->assertSame(['label' => 'Mark Priority'], $row0['_action_meta']['priority']);

        $this->assertFalse($row1['_selectable']);
        $this->assertSame('Cancelled ORD-CANCELLED', $row1['_unselectable_reason']);
        $this->assertSame(['export_selected'], $row1['_bulk_actions']);
        $this->assertSame(['priority', 'open_detail', 'duplicate'], $row1['_actions']);
    }

    public function test_five_action_primitives_presets_and_reactive_action_field_validation(): void
    {
        $request = Request::create('/orders');

        $fnAction = FunctionAction::make('fn', 'Run')->variant(ActionVariant::Primary)->handle(static fn () => ActionResult::success());
        $routeAction = RouteAction::make('rt', 'Go')->url('/go');
        $feAction = FrontendAction::make('fe', 'Emit')->frontend('open-x', ['a' => 1]);
        $modalAction = ModalAction::make('md', 'Open')->modal('app:drawer', DetailPresentation::SlideOver, ['x' => 2], drawerWidth: 'xl');
        $dlAction = DownloadAction::make('dl', 'Download')->download(static fn () => response('ok'));
        $tableModal = TableModalAction::make('tm', 'Items')->table(DummyChildTable::class);

        $this->assertSame(ActionType::Function, $fnAction->getType());
        $this->assertSame(ActionType::Route, $routeAction->getType());
        $this->assertSame(ActionType::Frontend, $feAction->getType());
        $this->assertSame(ActionType::Modal, $modalAction->getType());
        $this->assertSame(ActionType::Download, $dlAction->getType());
        $this->assertSame(ActionType::Modal, $tableModal->getType());
        $this->assertSame('tabula:table-modal', $tableModal->toSchema($request)['modal']['component']);

        // Presets instantiate cleanly.
        $this->assertInstanceOf(Action::class, DeleteAction::make()->undoable());
        $this->assertInstanceOf(Action::class, RestoreAction::make());
        $this->assertInstanceOf(Action::class, ForceDeleteAction::make());
        $this->assertInstanceOf(Action::class, EditAction::make());
        $this->assertInstanceOf(BulkAction::class, BulkEditAction::make());

        // Reactive ActionField strips hidden fields before validation and enforces requiredWhen + optionsMap.
        $fields = [
            ActionField::select('reason', 'Reason', ['fraud' => 'Fraud', 'other' => 'Other'])->required(),
            ActionField::select('sub_reason', 'Sub Reason')
                ->visibleWhen('reason', 'fraud')
                ->requiredWhen('reason', 'fraud')
                ->optionsMap('reason', ['fraud' => ['chargeback' => 'Chargeback', 'stolen' => 'Stolen']]),
            ActionField::textarea('notes', 'Notes')
                ->visibleWhen('reason', 'in', ['other'])
                ->requiredWhen('reason', 'other'),
        ];

        // When reason=fraud: notes is hidden (stripped even if submitted!) and sub_reason is required & allowlisted.
        $validated = ActionField::validateFields($fields, [
            'reason' => 'fraud',
            'sub_reason' => 'chargeback',
            'notes' => 'should be stripped',
        ], $request, 'input');

        $this->assertSame(['reason' => 'fraud', 'sub_reason' => 'chargeback'], $validated);
        $this->assertArrayNotHasKey('notes', $validated);

        // Missing conditionally required field throws ValidationException with input.* prefix.
        try {
            ActionField::validateFields($fields, [
                'reason' => 'other',
                'notes' => '',
            ], $request, 'input');
            $this->fail('Expected ValidationException for missing conditionally required notes.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('input.notes', $e->errors());
        }
    }

    public function test_table_execution_context_roundtrip_and_auto_inertia_history_encryption_for_masked_cells(): void
    {
        $team = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $order = Order::create(['team_id' => $team->id, 'order_number' => 'ORD-CTX', 'internal_secret' => 'TOP-SECRET-9999']);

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
                    Column::make('internal_secret')->component(MaskedTextCell::make()),
                ];
            }
        };

        $boundTable = $table
            ->withContext(TableContext::empty()->withRouteParams(['team' => $team])->withParent('order', $order))
            ->withUrlPrefix('orders')
            ->forRoutePrefix('admin.orders');

        $config = $boundTable->resolveConfig();
        $state = new TableQueryState(search: 'CTX', now: '2026-12-05T00:00:00Z', timezone: 'America/New_York');
        $request = Request::create('/orders', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 77]));

        $captured = TableExecutionContext::capture($boundTable, $config, $state, $request, 'user:77');
        $unserialized = unserialize(serialize($captured));
        $this->assertInstanceOf(TableExecutionContext::class, $unserialized);

        $rehydrated = $unserialized->rehydrate();

        $this->assertSame($team->id, $rehydrated['table']->context()->route('team')->id);
        $this->assertSame($order->id, $rehydrated['table']->context()->parent('order')->id);
        $this->assertSame('CTX', $rehydrated['state']->search);
        $this->assertSame('America/New_York', $rehydrated['state']->timezone);
        $this->assertSame(77, $rehydrated['request']->user()->getAuthIdentifier());
        $this->assertNull(Auth::user());

        // Auto Inertia history encryption & zero-leak serialization when MaskedTextCell is visible.
        $prop = $table->toInertiaProp(Request::create('/orders'));
        $masked = (string) $prop['data'][0]['cells']['internal_secret'];
        $this->assertStringEndsWith('9999', $masked);
        $this->assertStringNotContainsString('TOP-SECRET', $masked);
    }

    public function test_execute_explicit_keys_bulk_performs_zero_row_key_encodes_on_50_valid_sync_and_queued_rows(): void
    {
        $orders = new Collection;

        for ($i = 1; $i <= 50; $i++) {
            $orders->push(Order::create([
                'order_number' => sprintf('ORD-BLK-%03d', $i),
                'status' => 'pending',
                'amount_cents' => 100 * $i,
            ]));
        }

        $counts = new class
        {
            public int $encodeCalls = 0;

            public int $decodeCalls = 0;
        };

        $innerEncoder = new DeterministicEncryptedRowKeyEncoder;
        $this->app->make(TabulaManager::class)->extendRowKeyEncoder(
            'counting_unit',
            static fn (): RowKeyEncoder => new class($innerEncoder, $counts) implements RowKeyEncoder
            {
                public function __construct(
                    private readonly RowKeyEncoder $inner,
                    private readonly object $counts,
                ) {}

                public function encode(string|int $rawKey, string $tableName, string $routeScope = '', ?string $actorScope = null): string
                {
                    $this->counts->encodeCalls++;

                    return $this->inner->encode($rawKey, $tableName, $routeScope, $actorScope);
                }

                public function decode(string $token, string $tableName, string $routeScope = '', ?string $actorScope = null): string|int
                {
                    $this->counts->decodeCalls++;

                    return $this->inner->decode($token, $tableName, $routeScope, $actorScope);
                }
            },
        );

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function bulkActions(): array
            {
                return [
                    BulkAction::make('sync_bulk', 'Sync Bulk')
                        ->eligibleWhen(static fn (Order $o): bool => $o->status !== 'cancelled')
                        ->maxRecords(100)
                        ->mode(ExecutionMode::Sync)
                        ->handle(static fn () => ActionResult::success()),
                    BulkAction::make('queued_bulk', 'Queued Bulk')
                        ->maxRecords(100)
                        ->mode(ExecutionMode::Queued)
                        ->handle(static fn () => ActionResult::success()),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->rowKeyEncoder('counting_unit');
            }
        };

        $config = $table->resolveConfig();
        $tokens = $orders->map(static fn (Order $o): string => $innerEncoder->encode($o->id, $table->name()))->all();

        Event::fake([TableActionExecuted::class]);
        $executor = $this->app->make(ActionExecutor::class);

        $counts->encodeCalls = 0;
        $counts->decodeCalls = 0;

        $syncRes = $executor->executeRequest($table, $config, Request::create('/orders/action', 'POST', [
            'scope' => 'bulk',
            'action' => 'sync_bulk',
            'keys' => $tokens,
        ]));
        $this->assertSame(200, $syncRes->getStatusCode());
        $this->assertSame(50, $counts->decodeCalls);
        $this->assertSame(0, $counts->encodeCalls);

        Event::assertDispatched(TableActionExecuted::class, static function (TableActionExecuted $event) use ($tokens): bool {
            return $event->affectedCount === 50 && $event->affectedKeys === $tokens;
        });

        Queue::fake();
        $counts->encodeCalls = 0;
        $counts->decodeCalls = 0;

        $queuedRes = $executor->executeRequest($table, $config, Request::create('/orders/action', 'POST', [
            'scope' => 'bulk',
            'action' => 'queued_bulk',
            'keys' => $tokens,
        ]));
        $this->assertSame(202, $queuedRes->getStatusCode());
        $this->assertSame(50, $counts->decodeCalls);
        $this->assertSame(0, $counts->encodeCalls);
        Queue::assertPushed(RunBulkActionJob::class);
    }
}

final class DummyChildTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}
