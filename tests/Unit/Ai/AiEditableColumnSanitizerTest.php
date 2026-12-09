<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiEditableColumnSanitizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_includes_all_seven_allowlisted_editable_cells_and_excludes_sensitive_readonly_computed_and_disallowed_columns(): void
    {
        $manyOptions = [];
        for ($i = 1; $i <= 10; $i++) {
            $manyOptions["opt_{$i}"] = "Option {$i}";
        }

        $table = new class($manyOptions) extends AbstractTable
        {
            /**
             * @param  array<string, string>  $manyOptions
             */
            public function __construct(
                private readonly array $manyOptions,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('notes', 'Notes')
                        ->component(EditableTextCell::make()->multiline()->nullable()->confirm('Confirm', 'Are you sure?'))
                        ->description('Internal memo'),
                    NumberColumn::make('quantity', 'Quantity')
                        ->component(EditableNumberCell::make()->min(1)->max(100)->step(1)->nullable())
                        ->unit('pcs'),
                    MoneyColumn::make('amount_cents', 'Amount')
                        ->component(EditableMoneyCell::make()->currency('EUR')->inCents(true)->allowNegative(false)->min(100)->max(500000)),
                    DateColumn::make('due_at', 'Due At')
                        ->component(
                            EditableDateCell::make()
                                ->withTime()
                                ->timezone('America/New_York')
                                ->minDate('2026-01-01T00:00')
                                ->maxDate(static function (): string {
                                    throw new \RuntimeException('Row date bound closure must never run during schema generation.');
                                })
                                ->nullable(),
                        ),
                    TextColumn::make('status', 'Status')
                        ->component(
                            SelectCell::make()
                                ->options($this->manyOptions)
                                ->optionsForRow(static function (): array {
                                    throw new \RuntimeException('Row options closure must never run during schema generation.');
                                }),
                        ),
                    TextColumn::make('tags', 'Tags')
                        ->component(SelectCell::make()->multiple()->options(['vip' => 'VIP', 'rush' => 'Rush'])),
                    BooleanColumn::make('is_priority', 'Priority')
                        ->component(ToggleCell::make()->onLabel('Urgent')->offLabel('Normal')),
                    BooleanColumn::make('is_verified', 'Verified')
                        ->component(CheckboxCell::make()->trueLabel('Verified')->falseLabel('Unverified')),
                    TextColumn::make('internal_secret', 'Secret')
                        ->component(MaskedTextCell::make()),
                    TextColumn::make('readonly_text', 'Readonly Text'),
                    TextColumn::make('readonly_badge', 'Readonly Badge')
                        ->component(BadgeCell::make()),
                    ComputedColumn::make('computed_total', 'Computed')
                        ->selectRaw('amount_cents * 2')
                        ->component(EditableNumberCell::make()->saveUsing(static fn () => null)),
                    CountColumn::make('items_count', 'Items')
                        ->relation('items')
                        ->component(EditableNumberCell::make()->saveUsing(static fn () => null)),
                    TextColumn::make('hidden_editable', 'Hidden')
                        ->visible(false)
                        ->component(EditableTextCell::make()),
                    TextColumn::make('excluded_global', 'Excluded Global')
                        ->component(EditableTextCell::make()),
                    TextColumn::make('excluded_edit_only', 'Excluded Edit Only')
                        ->component(EditableTextCell::make()),
                    TextColumn::make('customer.name', 'Customer Name')
                        ->component(EditableTextCell::make()->saveUsing(static fn () => null)),
                    TextColumn::make('customer_email', 'Customer Email')
                        ->attribute('customer.email')
                        ->component(EditableTextCell::make()->saveRelation('customer', 'email')),
                    TextColumn::make('computed_value_no_rel', 'Value Closure')
                        ->value(static fn (Order $o): string => $o->order_number)
                        ->component(EditableTextCell::make()->saveUsing(static fn () => null)),
                    TextColumn::make('computed_value_with_rel', 'Value Closure With SaveRelation')
                        ->value(static fn (Order $o): string => (string) $o->customer?->country)
                        ->component(EditableTextCell::make()->saveRelation('customer', 'country')),
                    TextColumn::make('static_denied', 'Static Denied')
                        ->component(EditableTextCell::make()->authorize(false)),
                    TextColumn::make('admin_only_editable', 'Admin Only Editable')
                        ->component(EditableTextCell::make()->authorize(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')),
                    TextColumn::make('row_scoped_untyped', 'Row Scoped Untyped')
                        ->component(EditableTextCell::make()->authorize(static fn ($row): bool => $row->status === 'draft')),
                    TextColumn::make('row_scoped_typed', 'Row Scoped Typed')
                        ->component(EditableTextCell::make()->authorize(static fn (Order $row): bool => $row->status === 'draft')),
                    TextColumn::make('batch_auth_many', 'Auth Many')
                        ->component(EditableTextCell::make()->authorizeMany(static function (): array {
                            throw new \RuntimeException('authorizeMany must never run during schema inspection.');
                        })),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->batchEdits(true)
            ->maxEnumOptions(5)
            ->excludeColumns(['excluded_global'])
            ->excludeEditableColumns(['excluded_edit_only']);

        $viewerUser = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn (): GenericUser => $viewerUser);

        $adminUser = new GenericUser(['id' => 2, 'role' => 'admin']);
        $adminReq = Request::create('/orders');
        $adminReq->setUserResolver(static fn (): GenericUser => $adminUser);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $sanitizer = new AiSchemaSanitizer;
        $viewerCols = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $viewerReq);
        $adminCols = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $adminReq);

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        // Memoized on same request.
        $this->assertSame($viewerCols, $sanitizer->buildEditableColumns($table, $config, $aiConfig, $viewerReq));

        $byKey = [];
        foreach ($viewerCols as $desc) {
            $byKey[$desc->key] = $desc;
        }

        $expectedKeys = [
            'notes',
            'quantity',
            'amount_cents',
            'due_at',
            'status',
            'tags',
            'is_priority',
            'is_verified',
            'customer_email',
            'computed_value_with_rel',
            'row_scoped_untyped',
            'row_scoped_typed',
            'batch_auth_many',
        ];
        $this->assertSame($expectedKeys, array_keys($byKey));

        $adminKeys = array_map(static fn ($d): string => $d->key, $adminCols);
        $this->assertContains('admin_only_editable', $adminKeys);

        // Verify metadata & constraints on all 7 cell types.
        $this->assertSame('tabula:editable-text', $byKey['notes']->cellComponent);
        $this->assertSame('update', $byKey['notes']->interaction);
        $this->assertSame('string', $byKey['notes']->valueType);
        $this->assertTrue($byKey['notes']->nullable);
        $this->assertTrue($byKey['notes']->requiresConfirm);
        $this->assertSame(['multiline' => true], $byKey['notes']->constraints);
        $this->assertSame('Internal memo', $byKey['notes']->description);

        $this->assertSame('tabula:editable-number', $byKey['quantity']->cellComponent);
        $this->assertSame('number', $byKey['quantity']->valueType);
        $this->assertSame('pcs', $byKey['quantity']->unit);
        $this->assertSame(['min' => 1, 'max' => 100, 'step' => 1], $byKey['quantity']->constraints);

        $this->assertSame('tabula:editable-money', $byKey['amount_cents']->cellComponent);
        $this->assertSame('integer', $byKey['amount_cents']->valueType);
        $this->assertSame([
            'in_cents' => true,
            'currency' => 'EUR',
            'currency_exponent' => 2,
            'allow_negative' => false,
            'min' => 100,
            'max' => 500000,
        ], $byKey['amount_cents']->constraints);

        $this->assertSame('tabula:editable-date', $byKey['due_at']->cellComponent);
        $this->assertSame('datetime', $byKey['due_at']->valueType);
        $this->assertTrue($byKey['due_at']->constraints['with_time']);
        $this->assertSame('America/New_York', $byKey['due_at']->constraints['timezone']);
        $this->assertSame('2026-01-01T00:00', $byKey['due_at']->constraints['min_date']);
        $this->assertNull($byKey['due_at']->constraints['max_date']);

        $this->assertSame('tabula:select', $byKey['status']->cellComponent);
        $this->assertSame('select', $byKey['status']->valueType);
        $this->assertCount(5, $byKey['status']->constraints['options']);
        $this->assertTrue($byKey['status']->constraints['dynamic_options']);

        $this->assertSame('multi_select', $byKey['tags']->valueType);
        $this->assertFalse($byKey['tags']->constraints['dynamic_options']);

        $this->assertSame('tabula:toggle', $byKey['is_priority']->cellComponent);
        $this->assertSame('toggle', $byKey['is_priority']->interaction);
        $this->assertSame('boolean', $byKey['is_priority']->valueType);
        $this->assertSame(['on_label' => 'Urgent', 'off_label' => 'Normal'], $byKey['is_priority']->constraints);

        $this->assertSame('tabula:checkbox', $byKey['is_verified']->cellComponent);
        $this->assertSame('toggle', $byKey['is_verified']->interaction);
        $this->assertSame('boolean', $byKey['is_verified']->valueType);
        $this->assertSame(['on_label' => 'Verified', 'off_label' => 'Unverified'], $byKey['is_verified']->constraints);

        // Verify Draft 2020-12 batch-edit JSON Schema.
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $viewerReq);
        $batchJsonSchema = $schema->toBatchEditOutputJsonSchema($viewerCols);

        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $batchJsonSchema['$schema']);
        $this->assertSame(
            ['explanation', 'target_scope', 'target_query', 'edits', 'confidence', 'ambiguities'],
            $batchJsonSchema['required'],
        );
        $this->assertSame(['query', 'current_view', 'selected'], $batchJsonSchema['properties']['target_scope']['enum']);

        $targetQueryProps = $batchJsonSchema['properties']['target_query']['properties'];
        $this->assertArrayHasKey('filters', $targetQueryProps);
        $this->assertArrayNotHasKey('mode', $targetQueryProps);
        $this->assertArrayNotHasKey('per_page', $targetQueryProps);
        $this->assertArrayNotHasKey('group_by', $targetQueryProps);

        $editItemProps = $batchJsonSchema['properties']['edits']['items']['properties'];
        $this->assertSame($expectedKeys, $editItemProps['column_key']['enum']);
        $this->assertSame(['update', 'toggle'], $editItemProps['interaction']['enum']);
        $this->assertNotContains('internal_secret', $editItemProps['column_key']['enum']);
        $this->assertNotContains('excluded_edit_only', $editItemProps['column_key']['enum']);
    }

    public function test_policy_schema_level_denies_non_updatable_columns_without_explicit_authorize(): void
    {
        $policy = new class
        {
            public function update(?GenericUser $user): bool
            {
                return ($user?->role ?? null) === 'editor';
            }
        };

        $table = new class($policy::class) extends AbstractTable
        {
            public function __construct(
                private readonly string $policyClass,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy($this->policyClass);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('notes')->component(EditableTextCell::make()),
                    TextColumn::make('explicit_col')->component(EditableTextCell::make()->authorize(true)),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->batchEdits(true);
        $sanitizer = new AiSchemaSanitizer;

        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $editorReq = Request::create('/orders');
        $editorReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'editor']));

        $viewerKeys = array_map(static fn ($d): string => $d->key, $sanitizer->buildEditableColumns($table, $config, $aiConfig, $viewerReq));
        $editorKeys = array_map(static fn ($d): string => $d->key, $sanitizer->buildEditableColumns($table, $config, $aiConfig, $editorReq));

        $this->assertSame(['explicit_col'], $viewerKeys);
        $this->assertSame(['notes', 'explicit_col'], $editorKeys);
    }

    public function test_excludes_masked_attribute_aliases_maps_major_unit_money_as_number_and_flushes_request_cache(): void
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
                    TextColumn::make('masked_primary')->attribute('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('masked_alias')->attribute('internal_secret')->component(EditableTextCell::make()),
                    MoneyColumn::make('major_amount', 'Major Amount')
                        ->attribute('amount_cents')
                        ->component(EditableMoneyCell::make()->currency('USD')->inCents(false)),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->batchEdits(true);
        $sanitizer = new AiSchemaSanitizer;
        $request = Request::create('/orders');

        $first = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $request);
        $this->assertCount(1, $first);
        $this->assertSame('major_amount', $first[0]->key);
        $this->assertSame('number', $first[0]->valueType);
        $this->assertFalse($first[0]->constraints['in_cents']);

        $this->assertSame($first, $sanitizer->buildEditableColumns($table, $config, $aiConfig, $request));

        AiSchemaSanitizer::flushRequestCache($request);
        $second = $sanitizer->buildEditableColumns($table, $config, $aiConfig, $request);
        $this->assertNotSame($first, $second);
        $this->assertCount(1, $second);
    }
}
