<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RelationAction;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\CustomCell;
use Tabula\Support\FriendlyValidationMessages;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\KanbanView;

enum ValidationOrderStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}

final class CellValidationMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_default_validation_catalog_is_free_of_developer_jargon(): void
    {
        $defaults = FriendlyValidationMessages::defaults();
        $this->assertNotEmpty($defaults);

        $flatMessages = [];
        array_walk_recursive($defaults, static function (mixed $line) use (&$flatMessages): void {
            if (is_string($line)) {
                $flatMessages[] = $line;
            }
        });

        $flatMessages[] = FriendlyValidationMessages::line('required_value');
        $flatMessages[] = FriendlyValidationMessages::line('bulk_fields_required');

        foreach ($flatMessages as $message) {
            $this->assertFriendlyText($message);
        }
    }

    public function test_friendly_defaults_for_rules_across_editable_cells_and_custom_interaction(): void
    {
        $request = Request::create('/');
        $order = new Order(['order_number' => 'ORD-100', 'amount_cents' => 1000]);

        // Unlabelled ComponentInteraction uses 'Please enter a value.' for required.
        $interaction = ComponentInteraction::make('rate')
            ->rules(['required', 'integer', 'between:1,5']);

        $this->assertValidationMessage(
            fn () => $interaction->validatePayload(['value' => null], $order, $request),
            'value',
            'Please enter a value.',
        );
        $this->assertValidationMessage(
            fn () => $interaction->validatePayload(['value' => 2.5], $order, $request),
            'value',
            'Please enter a whole number.',
        );
        $this->assertValidationMessage(
            fn () => $interaction->validatePayload(['value' => 10], $order, $request),
            'value',
            'Must be between 1 and 5.',
        );

        // EditableTextCell attached to a labelled Column uses column label for :Attribute.
        $textCol = TextColumn::make('notes', 'Customer Note')->component(
            EditableTextCell::make()->rules(['required', 'string', 'min:3', 'max:10', 'email']),
        );
        $textInteraction = $textCol->getComponent()->interactions()[0];

        $this->assertValidationMessage(
            fn () => $textInteraction->validatePayload(['value' => ''], $order, $request),
            'value',
            'Customer Note is required.',
        );
        $this->assertValidationMessage(
            fn () => $textInteraction->validatePayload(['value' => ['nested']], $order, $request),
            'value',
            'Please enter valid text.',
        );
        $this->assertValidationMessage(
            fn () => $textInteraction->validatePayload(['value' => 'ab'], $order, $request),
            'value',
            'Must be at least 3 characters.',
        );
        $this->assertValidationMessage(
            fn () => $textInteraction->validatePayload(['value' => 'abcdefghijk'], $order, $request),
            'value',
            'Must be 10 characters or fewer.',
        );
        $this->assertValidationMessage(
            fn () => $textInteraction->validatePayload(['value' => 'not-email'], $order, $request),
            'value',
            'Please enter a valid email address.',
        );

        // EditableNumberCell: numeric, min, max.
        $numberCol = Column::make('qty', 'Quantity')->component(
            EditableNumberCell::make()->min(1)->max(50),
        );
        $numberInteraction = $numberCol->getComponent()->interactions()[0];

        $this->assertValidationMessage(
            fn () => $numberInteraction->validatePayload(['value' => 'abc'], $order, $request),
            'value',
            'Please enter a valid number.',
        );
        $this->assertValidationMessage(
            fn () => $numberInteraction->validatePayload(['value' => 0], $order, $request),
            'value',
            'Must be at least 1.',
        );
        $this->assertValidationMessage(
            fn () => $numberInteraction->validatePayload(['value' => 99], $order, $request),
            'value',
            'Must be no more than 50.',
        );

        // EditableMoneyCell: integer in cents & non-negative.
        $moneyCol = Column::make('amount_cents', 'Amount')->component(
            EditableMoneyCell::make()->inCents(true)->min(0),
        );
        $moneyInteraction = $moneyCol->getComponent()->interactions()[0];

        $this->assertValidationMessage(
            fn () => $moneyInteraction->validatePayload(['value' => 12.5], $order, $request),
            'value',
            'Please enter a whole number.',
        );
        $this->assertValidationMessage(
            fn () => $moneyInteraction->validatePayload(['value' => -10], $order, $request),
            'value',
            'Must be at least 0.',
        );

        // EditableDateCell: date & after_or_equal.
        $dateCol = Column::make('due_at', 'Due Date')->component(
            EditableDateCell::make()->minDate('2026-01-10'),
        );
        $dateInteraction = $dateCol->getComponent()->interactions()[0];

        $this->assertValidationMessage(
            fn () => $dateInteraction->validatePayload(['value' => 'not-a-date'], $order, $request),
            'value',
            'Please enter a valid date.',
        );
        $this->assertValidationMessage(
            fn () => $dateInteraction->validatePayload(['value' => '2026-01-01'], $order, $request),
            'value',
            'Please choose a date on or after 2026-01-10.',
        );

        // SelectCell (in) and Enum rule.
        $selectCol = Column::make('status', 'Order Status')->component(
            SelectCell::make()->options(['pending' => 'Pending', 'completed' => 'Completed']),
        );
        $selectInteraction = $selectCol->getComponent()->interactions()[0];

        $this->assertValidationMessage(
            fn () => $selectInteraction->validatePayload(['value' => 'bogus'], $order, $request),
            'value',
            'Please choose one of the available options.',
        );

        $enumInteraction = ComponentInteraction::make('set_enum')
            ->rules(['required', Rule::enum(ValidationOrderStatus::class)]);
        $this->assertValidationMessage(
            fn () => $enumInteraction->validatePayload(['value' => 'bogus'], $order, $request),
            'value',
            'Please choose one of the available options.',
        );

        // ToggleCell & CheckboxCell: boolean.
        $toggleCol = Column::make('is_priority', 'Priority')->component(ToggleCell::make());
        $checkboxCol = Column::make('is_approved', 'Approved')->component(CheckboxCell::make());

        $this->assertValidationMessage(
            fn () => $toggleCol->getComponent()->interactions()[0]->validatePayload(['value' => 'maybe'], $order, $request),
            'value',
            'Please choose yes or no.',
        );
        $this->assertValidationMessage(
            fn () => $checkboxCol->getComponent()->interactions()[0]->validatePayload(['value' => 'maybe'], $order, $request),
            'value',
            'Please choose yes or no.',
        );
    }

    public function test_custom_messages_support_shorthand_size_type_dotted_keys_closures_and_attribute_overrides(): void
    {
        $request = Request::create('/');
        $order = new Order(['order_number' => 'ORD-200']);

        // Shorthand + size.type + explicit dot-key precedence regardless of array order.
        $interaction = ComponentInteraction::make('update_multi')
            ->rules([
                'value' => ['required', 'string', 'max:5'],
                'rating' => ['required', 'integer', 'between:1,5'],
            ])
            ->messages([
                'value.required' => 'Explicit dot-key wins.',
                'required' => 'Shorthand required should lose to explicit dot-key.',
                'max' => 'Shorthand max.',
                'max.string' => 'Keep text at :max characters or less.',
                'rating.between.numeric' => 'Rating must stay within :min to :max.',
            ]);

        $this->assertValidationMessage(
            fn () => $interaction->validatePayload(['value' => '', 'rating' => 3], $order, $request),
            'value',
            'Explicit dot-key wins.',
        );
        $this->assertValidationMessage(
            fn () => $interaction->validatePayload(['value' => 'toolong', 'rating' => 3], $order, $request),
            'value',
            'Keep text at 5 characters or less.',
        );
        $this->assertValidationMessage(
            fn () => $interaction->validatePayload(['value' => 'ok', 'rating' => 9], $order, $request),
            'rating',
            'Rating must stay within 1 to 5.',
        );

        // Closure signatures: ($row, Request $request) and (Request $request, $row) plus attributes().
        $rowFirst = ComponentInteraction::make('row_first')
            ->rules(static fn (Order $row, Request $req): array => ['required', 'string', 'max:4'])
            ->messages(static fn (Order $row, Request $req): array => [
                'required' => "Please fill in {$row->order_number}.",
                'max.string' => 'Too long for order.',
            ])
            ->attributes(static fn (Order $row, Request $req): array => [
                'value' => 'Reference',
            ]);

        $this->assertValidationMessage(
            fn () => $rowFirst->validatePayload(['value' => ''], $order, $request),
            'value',
            'Please fill in ORD-200.',
        );
        $this->assertValidationMessage(
            fn () => $rowFirst->validatePayload(['value' => '12345'], $order, $request),
            'value',
            'Too long for order.',
        );

        $requestFirst = ComponentInteraction::make('request_first')
            ->rules(static fn (Request $req, Order $row): array => ['required', 'string'])
            ->validationMessages(static fn (Request $req, Order $row): array => [
                'required' => "Dynamic for {$row->order_number}.",
            ]);

        $this->assertValidationMessage(
            fn () => $requestFirst->validatePayload(['value' => ''], $order, $request),
            'value',
            'Dynamic for ORD-200.',
        );

        // CustomCell propagates Column label to interactions lacking explicit attributeLabel, while keeping explicit ones.
        $customCol = Column::make('company', 'Customer Company')->component(
            CustomCell::for('app:company-input')
                ->interaction('save_default', static function (ComponentInteraction $i): void {
                    $i->rules(['required', 'string']);
                })
                ->interaction('save_explicit', static function (ComponentInteraction $i): void {
                    $i->attributeLabel('Legal Entity')->rules(['required', 'string']);
                }),
        );

        $customInteractions = $customCol->getComponent()->interactions();

        $this->assertValidationMessage(
            fn () => $customInteractions[0]->validatePayload(['value' => ''], $order, $request),
            'value',
            'Customer Company is required.',
        );
        $this->assertValidationMessage(
            fn () => $customInteractions[1]->validatePayload(['value' => ''], $order, $request),
            'value',
            'Legal Entity is required.',
        );

        // validationAttributes on EditableTextCell overrides Column label.
        $cellAttrCol = TextColumn::make('notes', 'Notes')->component(
            EditableTextCell::make()
                ->rules(['required', 'string'])
                ->validationAttributes(['value' => 'Internal Memo']),
        );

        $this->assertValidationMessage(
            fn () => $cellAttrCol->getComponent()->interactions()[0]->validatePayload(['value' => ''], $order, $request),
            'value',
            'Internal Memo is required.',
        );
    }

    public function test_http_single_batch_and_precognition_cell_edits_return_custom_and_friendly_messages(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-HTTP-1',
            'status' => 'pending',
            'amount_cents' => 1500,
            'currency' => 'USD',
            'is_priority' => false,
            'notes' => 'Initial note',
        ]);

        Route::table('/validation-orders', ValidationOrdersTable::class)->name('validation.orders');

        $list = $this->getJson('/validation-orders')->assertOk()->json();
        $rowKey = $list['data'][0]['_key'];
        $version = $list['data'][0]['_version'];

        // 1. Custom shorthand message on EditableTextCell (required).
        $resRequired = $this->postJson('/validation-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => ''],
        ])->assertStatus(422);

        $this->assertSame(['Please enter a customer note.'], $resRequired->json('errors.value'));

        // 2. Custom Closure message on EditableTextCell (max).
        $resMax = $this->postJson('/validation-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => str_repeat('a', 15)],
        ])->assertStatus(422);

        $this->assertSame(['Keep notes for ORD-HTTP-1 under 10 characters.'], $resMax->json('errors.value'));

        // 3. Precognition returns custom message in 422 JSON without persisting.
        $precogRes = $this->postJson('/validation-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'amount_cents',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => 12.5],
        ], [
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'payload.value',
        ])->assertStatus(422);

        $this->assertSame(['Please enter a whole number.'], $precogRes->json('errors.value'));
        $this->assertFriendlyText((string) $precogRes->json('errors.value.0'));

        // 4. Batch component interaction returns custom & friendly messages in both errors and cell_errors.
        $batchRes = $this->postJson('/validation-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $rowKey,
                    'column' => 'notes',
                    'interaction' => 'update',
                    'version' => $version,
                    'payload' => ['value' => ''],
                ],
                [
                    'row_key' => $rowKey,
                    'column' => 'status',
                    'interaction' => 'update',
                    'version' => $version,
                    'payload' => ['value' => 'not_valid'],
                ],
            ],
        ])->assertStatus(422);

        $this->assertSame(['Please enter a customer note.'], $batchRes->json('errors')['changes.0.payload.value'] ?? null);
        $this->assertSame(['Please choose one of the available options.'], $batchRes->json('errors')['changes.1.payload.value'] ?? null);
        $this->assertSame(['Please enter a customer note.'], $batchRes->json('cell_errors')["{$rowKey}:notes"] ?? null);
        $this->assertSame(['Please choose one of the available options.'], $batchRes->json('cell_errors')["{$rowKey}:status"] ?? null);

        // 5. Controller envelope validation errors contain no developer jargon.
        $missingOp = $this->postJson('/validation-orders/set', [])->assertStatus(422);
        $this->assertSame(['Please specify an operation.'], $missingOp->json('errors.operation'));

        $badCol = $this->postJson('/validation-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => ['invalid'],
            'interaction' => 'update',
            'payload' => ['value' => 'ok'],
        ])->assertStatus(422);
        $this->assertSame(['Column must be valid text.'], $badCol->json('errors.column'));
    }

    public function test_view_modes_quick_create_actions_bulk_edit_and_relations_use_friendly_and_custom_messages(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-ACT-VAL',
            'status' => 'pending',
            'amount_cents' => 2000,
            'currency' => 'USD',
        ]);

        Route::table('/validation-orders', ValidationOrdersTable::class)->name('validation.orders');
        $rowKey = $this->getJson('/validation-orders')->assertOk()->json('data.0._key');

        // 1. Kanban move invalid option -> friendly choice message.
        $kanbanRes = $this->postJson('/validation-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'kanban',
            'action' => 'move',
            'row_key' => $rowKey,
            'payload' => ['to' => 'invalid_lane'],
        ])->assertStatus(422);

        $this->assertSame(['Please choose one of the available options.'], $kanbanRes->json('errors.value'));

        // 2. Calendar reschedule end_date < date -> friendly attribute replacement.
        $calRes = $this->postJson('/validation-orders/set', [
            'operation' => 'view_mode_action',
            'mode' => 'calendar',
            'action' => 'reschedule',
            'row_key' => $rowKey,
            'payload' => [
                'date' => '2026-11-20',
                'end_date' => '2026-11-10',
            ],
        ])->assertStatus(422);

        $this->assertSame(['Please choose a date on or after start date.'], $calRes->json('errors.end_date'));

        // 3. QuickCreate returns friendly default messages with field labels + custom field messages.
        $qcRes = $this->postJson('/validation-orders/set', [
            'operation' => 'create_row',
            'values' => [
                'order_number' => '',
                'amount_cents' => 'abc',
            ],
        ])->assertStatus(422);

        $this->assertSame(['Order code is required.'], $qcRes->json('errors.order_number'));
        $this->assertSame(['Please enter a valid number.'], $qcRes->json('errors.amount_cents'));
        $this->assertFriendlyText((string) $qcRes->json('errors.amount_cents.0'));

        // 4. Action modal form fields emit friendly defaults with labels and custom messages.
        $actionRes = $this->postJson('/validation-orders/action', [
            'scope' => 'table',
            'action' => 'contact',
            'input' => [
                'customer_email' => 'bad-email',
                'priority_rank' => 2.5,
            ],
        ], ['Precognition' => 'true'])->assertStatus(422);

        $this->assertSame(['Please enter a valid email address.'], $actionRes->json('errors')['input.customer_email'] ?? null);
        $this->assertSame(['Please enter a whole number.'], $actionRes->json('errors')['input.priority_rank'] ?? null);

        // 5. BulkEditAction empty fields returns plain-English prompt, and invalid field uses friendly/custom messages.
        $bulkEmpty = $this->postJson('/validation-orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => false,
            'keys' => [$rowKey],
            'input' => ['fields' => []],
        ])->assertStatus(422);

        $this->assertSame(['Please choose at least one field to update.'], $bulkEmpty->json('errors')['input.fields'] ?? null);

        $bulkBadField = $this->postJson('/validation-orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_edit',
            'select_all_matching' => false,
            'keys' => [$rowKey],
            'input' => ['fields' => ['status' => 'bogus']],
        ])->assertStatus(422);

        $this->assertSame(['Please choose one of the available options.'], $bulkBadField->json('errors')['input.fields.status'] ?? null);

        // 6. RelationAction returns plain-English error for invalid options / empty selection.
        $relEmpty = $this->postJson('/validation-orders/action', [
            'scope' => 'row',
            'action' => 'attach_tags',
            'row_key' => $rowKey,
            'input' => ['ids' => []],
        ])->assertStatus(422);

        $this->assertFriendlyText((string) ($relEmpty->json('errors')['input.ids'][0] ?? ''));

        // 7. ActionField custom ->messages() & ->validationMessages() and Precognition-Validate-Only.
        $customActionRes = $this->postJson('/validation-orders/action', [
            'scope' => 'table',
            'action' => 'contact',
            'input' => [
                'customer_email' => '',
                'priority_rank' => 2.5,
            ],
        ], [
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'input.customer_email',
        ])->assertStatus(422);

        $this->assertSame(['Please enter a valid contact email.'], $customActionRes->json('errors')['input.customer_email'] ?? null);
        $this->assertArrayNotHasKey('input.priority_rank', $customActionRes->json('errors') ?? []);

        // 8. Non-transactional partial batch editing returns friendly & custom errors in errors & cell_errors.
        Route::table('/partial-validation-orders', PartialValidationOrdersTable::class)->name('partial.validation.orders');
        $partialRowKey = $this->getJson('/partial-validation-orders')->assertOk()->json('data.0._key');

        $partialRes = $this->postJson('/partial-validation-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $partialRowKey,
                    'column' => 'notes',
                    'interaction' => 'update',
                    'payload' => ['value' => ''],
                ],
                [
                    'row_key' => $partialRowKey,
                    'column' => 'amount_cents',
                    'interaction' => 'update',
                    'payload' => ['value' => 999],
                ],
            ],
        ])->assertOk();

        $this->assertTrue($partialRes->json('partial'));
        $this->assertSame(['Tell us why this order matters.'], $partialRes->json('errors')['changes.0.payload.value'] ?? null);
        $this->assertSame(['Tell us why this order matters.'], $partialRes->json('cell_errors')["{$partialRowKey}:notes"] ?? null);
        $this->assertSame(999, $order->fresh()->amount_cents);

        // 9. Saved views & reorder use friendly defaults with human attribute labels.
        config()->set('tabula.preferences.driver', 'database');
        $this->actingAs(new GenericUser(['id' => 1]));
        $saveViewRes = $this->postJson('/validation-orders/set', [
            'operation' => 'save_view',
            'name' => '',
            'state' => ['page' => 1],
        ])->assertStatus(422);
        $this->assertSame(['View name is required.'], $saveViewRes->json('errors.name'));

        $reorderRes = $this->postJson('/validation-orders/set', [
            'operation' => 'reorder',
            'ordered_keys' => [],
        ])->assertStatus(422);
        $this->assertSame(['Rows is required.'], $reorderRes->json('errors.ordered_keys'));
    }

    private function assertValidationMessage(callable $callback, string $key, string $expected): void
    {
        try {
            $callback();
            $this->fail("Expected ValidationException for key [{$key}].");
        } catch (ValidationException $e) {
            $messages = $e->errors()[$key] ?? [];
            $this->assertNotEmpty($messages, "Missing validation error for key [{$key}].");
            $this->assertSame($expected, $messages[0]);
            $this->assertFriendlyText($messages[0]);
        }
    }

    private function assertFriendlyText(string $message): void
    {
        $lower = strtolower($message);

        $this->assertStringNotContainsString('value field', $lower);
        $this->assertStringNotContainsString('must be a string', $lower);
        $this->assertStringNotContainsString('must be an integer', $lower);
        $this->assertStringNotContainsString('must be a number', $lower);
        $this->assertStringNotContainsString('selected value is invalid', $lower);

        foreach (['string', 'integer', 'int', 'numeric', 'boolean', 'array', 'regex'] as $jargon) {
            $this->assertDoesNotMatchRegularExpression('/\b'.preg_quote($jargon, '/').'\b/i', $message);
        }
    }
}

final class ValidationOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            Column::make('notes', 'Customer Note')->component(
                EditableTextCell::make()
                    ->rules(['required', 'string', 'max:10'])
                    ->messages(static fn (Order $order): array => [
                        'required' => 'Please enter a customer note.',
                        'max' => "Keep notes for {$order->order_number} under :max characters.",
                    ]),
            ),
            Column::make('amount_cents', 'Amount')->component(
                EditableMoneyCell::make()->inCents(true)->min(0),
            ),
            Column::make('status', 'Status')->component(
                SelectCell::make()->options(['pending' => 'Pending', 'completed' => 'Completed']),
            ),
            Column::make('is_priority', 'Priority')->component(
                ToggleCell::make(),
            ),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([
            QuickCreateField::text('order_number', 'Order Number')
                ->required()
                ->messages(['required' => 'Order code is required.']),
            QuickCreateField::number('amount_cents', 'Amount')->required()->min(0),
        ]);
    }

    public function headerActions(): array
    {
        return [
            FunctionAction::make('contact', 'Contact')
                ->fields([
                    ActionField::text('customer_email', 'Customer Email')
                        ->required()
                        ->rules(['email'])
                        ->messages(['required' => 'Please enter a valid contact email.']),
                    ActionField::number('priority_rank', 'Priority Rank')->required()->rules(['integer']),
                ])
                ->handle(static fn (): ActionResult => ActionResult::success('Saved.')),
        ];
    }

    public function rowActions(): array
    {
        return [
            RelationAction::make('attach_tags', 'Attach Tags')
                ->relation('items')
                ->attach()
                ->options(['1' => 'Urgent', '2' => 'VIP']),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkEditAction::make('bulk_edit', 'Bulk Edit')
                ->fields([
                    BulkEditField::select('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed']),
                ]),
        ];
    }

    public function viewModes(): array
    {
        return [
            KanbanView::make()
                ->groupBy('status', ['pending' => 'Pending', 'completed' => 'Completed'])
                ->onMove(static fn (Order $order, string $to): ComponentInteractionResult => ComponentInteractionResult::updated($order)),
            CalendarView::make()
                ->dateColumn('ordered_at')
                ->onReschedule(static fn (Order $order, string $start, ?string $end): ComponentInteractionResult => ComponentInteractionResult::updated($order)),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(transactional: true)
            ->allowSavedViews()
            ->reorderable('amount_cents');
    }
}

final class PartialValidationOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            Column::make('notes', 'Customer Note')->component(
                EditableTextCell::make()
                    ->rules(['required', 'string'])
                    ->validationMessages(static fn (Request $req, Order $order): array => [
                        'required' => 'Tell us why this order matters.',
                    ]),
            ),
            Column::make('amount_cents', 'Amount')->component(
                EditableMoneyCell::make()->inCents(true)->min(0),
            ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(transactional: false);
    }
}
