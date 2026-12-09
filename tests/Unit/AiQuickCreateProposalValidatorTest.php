<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQuickCreateProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQuickCreateDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exceptions\AiProposalException;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum QuickCreateOrderCategory: string
{
    case Software = 'software';
    case Hardware = 'hardware';
    case Services = 'services';

    public function label(): string
    {
        return match ($this) {
            self::Software => 'Software License',
            self::Hardware => 'Hardware Gear',
            self::Services => 'Professional Services',
        };
    }
}

final class AiQuickCreateProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    #[DataProvider('isoMoneyProvider')]
    public function test_deterministic_string_decimal_iso_4217_scaling_without_float_drift(
        string $decimalStr,
        int $exponent,
        bool $inMinorUnits,
        int|float|null $expected,
    ): void {
        $this->assertSame(
            $expected,
            AiQuickCreateProposalValidator::scaleDecimalMoney($decimalStr, $exponent, $inMinorUnits),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: bool, 3: int|float|null}>
     */
    public static function isoMoneyProvider(): iterable
    {
        yield 'usd_19_99_no_ieee754_drift' => ['19.99', 2, true, 1999];
        yield 'usd_2500_minor' => ['2500', 2, true, 250000];
        yield 'usd_half_up_round_up' => ['19.995', 2, true, 2000];
        yield 'usd_half_up_round_down' => ['19.994', 2, true, 1999];
        yield 'jpy_zero_decimal' => ['50000', 0, true, 50000];
        yield 'jpy_fractional_rounds' => ['50000.6', 0, true, 50001];
        yield 'kwd_three_decimal' => ['12.500', 3, true, 12500];
        yield 'kwd_four_frac_rounds' => ['12.5005', 3, true, 12501];
        yield 'clf_four_decimal' => ['1.2345', 4, true, 12345];
        yield 'negative_usd_half_up' => ['-19.995', 2, true, -2000];
        yield 'negative_zero_normalizes' => ['-0.001', 2, true, 0];
        yield 'scientific_positive_exp' => ['1.23e3', 2, true, 123000];
        yield 'scientific_negative_exp' => ['5e-3', 2, true, 1];
        yield 'leading_dot' => ['.5', 2, true, 50];
        yield 'major_units_fractional' => ['2500.50', 2, false, 2500.5];
        yield 'major_units_whole_number' => ['2500.00', 2, false, 2500];
        yield 'major_units_rounds_cleanly' => ['19.999', 2, false, 20];
        yield 'overflow_rejected' => ['99999999999999999999', 2, true, null];
        yield 'invalid_string_rejected' => ['not-a-number', 2, true, null];
    }

    public function test_coerces_all_field_types_handles_money_currencies_and_runs_dry_run_validation(): void
    {
        Order::create(['order_number' => 'PO-TAKEN', 'status' => 'pending', 'amount_cents' => 100]);

        $createCalled = false;
        $table = $this->makeRichTable($createCalled);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $quickCreate = $table->quickCreate();
        $this->assertNotNull($quickCreate);

        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request);

        // Verify QuickCreateField::money() keeps type === 'number' and emits optional 'money' metadata.
        $qcSchema = $quickCreate->toSchema($request);
        $fieldsByName = [];
        foreach ($qcSchema['fields'] as $f) {
            $fieldsByName[$f['name']] = $f;
        }
        $this->assertSame('number', $fieldsByName['amount_cents']['type']);
        $this->assertSame([
            'currency' => null,
            'currency_field' => 'currency',
            'in_minor_units' => true,
        ], $fieldsByName['amount_cents']['money']);
        $this->assertArrayNotHasKey('money', $fieldsByName['order_number']);

        // Verify AiSchemaSanitizer strips unique:/exists:/Closure rules and MaskedTextCell / excluded fields.
        $sanitizedFieldNames = array_column($schema->fields, 'name');
        $this->assertNotContains('internal_secret', $sanitizedFieldNames);
        $this->assertNotContains('secret_token', $sanitizedFieldNames);
        $this->assertNotContains('hidden_column', $sanitizedFieldNames);

        $sanitizedByName = [];
        foreach ($schema->fields as $f) {
            $sanitizedByName[$f['name']] = $f;
        }
        $this->assertSame(['max:40'], $sanitizedByName['order_number']['rule_hints']);
        $this->assertNotContains('unique:orders,order_number', $sanitizedByName['order_number']['rule_hints']);
        $this->assertSame(['email', 'max:180'], $sanitizedByName['customer_email']['rule_hints']);

        $validator = new AiQuickCreateProposalValidator;
        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            quickCreate: $quickCreate,
            schema: $schema,
            response: new AiQuickCreateDriverResponse(
                extractedValues: [
                    'order_number' => 'PO-TAKEN',
                    'customer_name' => "  Acme\x00 Corp  ",
                    'customer_email' => 'not-an-email',
                    'currency' => 'JPY',
                    'amount_cents' => ['major_amount' => 50000, 'currency' => 'JPY', 'raw_text' => '¥50,000'],
                    'fixed_usd_cents' => ['major_amount' => 19.99, 'currency' => 'EUR', 'raw_text' => '€19.99'],
                    'major_amount' => ['major_amount' => 2500.50, 'currency' => 'USD', 'raw_text' => '$2,500.50'],
                    'category' => 'Software License', // Label match -> 'software'
                    'subcategory' => 'SaaS',          // Dependent on category='software'
                    'quantity' => '1,250',
                    'due_date' => '2026-12-18',
                    'bad_date' => '2026-02-31',       // Invalid calendar date -> dropped
                    'is_priority' => 'true',
                    'notes' => "Line 1\x00\nLine 2\tIndented",
                    'hidden_when_standard' => 'should be dropped by visibleWhen',
                    'internal_secret' => 'hallucinated-secret',
                    '__proto__' => ['polluted' => true],
                ],
                fieldMeta: [
                    'amount_cents' => ['confidence' => 0.96, 'source_excerpt' => '¥50,000'],
                    'fixed_usd_cents' => ['confidence' => 0.91, 'source_excerpt' => '€19.99'],
                    'due_date' => ['confidence' => 0.89, 'source_excerpt' => 'due next Friday'],
                ],
                explanation: "Extracted\x00 order draft.",
                confidence: 0.95,
                warnings: ['Check amount'],
            ),
            existingValues: [
                'order_type' => 'standard',
                '__proto__' => ['evil' => 1],
            ],
            mergeMode: 'fill_empty',
            request: $request,
        );

        $this->assertFalse($createCalled);
        $this->assertSame(0, Order::where('order_number', '!=', 'PO-TAKEN')->count());

        // Money conversions:
        $this->assertSame('JPY', $proposal->values['currency']);
        $this->assertSame(50000, $proposal->values['amount_cents']);
        $this->assertSame(1999, $proposal->values['fixed_usd_cents']); // No IEEE-754 1998 drift!
        $this->assertSame(2500.5, $proposal->values['major_amount']);

        // Fixed-currency mismatch flagged as needs_review with capped confidence <= 0.55.
        $this->assertSame('needs_review', $proposal->fields['fixed_usd_cents']->status);
        $this->assertLessThanOrEqual(0.55, $proposal->fields['fixed_usd_cents']->confidence);
        $this->assertNotEmpty($proposal->fields['fixed_usd_cents']->warnings);

        // Coercions & notes:
        $this->assertSame('Acme Corp', $proposal->values['customer_name']);
        $this->assertSame('software', $proposal->values['category']);
        $this->assertSame('saas', $proposal->values['subcategory']);
        $this->assertSame(1250, $proposal->values['quantity']);
        $this->assertSame('2026-12-18', $proposal->values['due_date']);
        $this->assertTrue($proposal->values['is_priority']);
        $this->assertSame("Line 1\nLine 2\tIndented", $proposal->values['notes']);
        $this->assertNotNull($proposal->fields['category']->normalizedNote);
        $this->assertNotNull($proposal->fields['due_date']->normalizedNote);

        // Dry-run Laravel validation errors retain values in `values` and mark needs_review:
        $this->assertSame('PO-TAKEN', $proposal->values['order_number']);
        $this->assertSame('not-an-email', $proposal->values['customer_email']);
        $this->assertArrayHasKey('order_number', $proposal->validationErrors);
        $this->assertArrayHasKey('customer_email', $proposal->validationErrors);
        $this->assertSame('needs_review', $proposal->fields['order_number']->status);
        $this->assertSame('needs_review', $proposal->fields['customer_email']->status);

        // Dropped fields include excluded, prototype pollution, invalid calendar date, and hidden visibleWhen field:
        $this->assertContains('internal_secret', $proposal->droppedFields);
        $this->assertContains('__proto__', $proposal->droppedFields);
        $this->assertContains('bad_date', $proposal->droppedFields);
        $this->assertContains('hidden_when_standard', $proposal->droppedFields);
        $this->assertArrayNotHasKey('internal_secret', $proposal->values);
        $this->assertArrayNotHasKey('hidden_when_standard', $proposal->values);
        $this->assertFalse($proposal->readyToCreate);
    }

    public function test_merge_modes_fill_empty_vs_overwrite_and_missing_required_fields(): void
    {
        $createCalled = false;
        $table = $this->makeRichTable($createCalled);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $quickCreate = $table->quickCreate();
        $request = Request::create('/orders');

        $schema = (new AiSchemaSanitizer)->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request);
        $validator = new AiQuickCreateProposalValidator;

        $driverResponse = new AiQuickCreateDriverResponse(
            extractedValues: [
                'customer_name' => 'AI Extracted Name',
                'customer_email' => 'ai@acme.test',
                'amount_cents' => ['major_amount' => 2500, 'currency' => 'USD'],
                'category' => 'software',
                'is_priority' => true,
            ],
            explanation: 'Drafted order',
        );

        // fill_empty preserves manual customer_name and omits missing required order_number without polluting validation_errors.
        $fillEmpty = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            quickCreate: $quickCreate,
            schema: $schema,
            response: $driverResponse,
            existingValues: [
                'customer_name' => 'Manual Name',
                'currency' => 'USD',
                'is_priority' => false, // Unchecked default checkbox must still allow AI fill!
            ],
            mergeMode: 'fill_empty',
            request: $request,
        );

        $this->assertSame('Manual Name', $fillEmpty->values['customer_name']);
        $this->assertSame('unchanged', $fillEmpty->fields['customer_name']->status);
        $this->assertSame('unchanged', $fillEmpty->fields['currency']->status);
        $this->assertSame('filled', $fillEmpty->fields['customer_email']->status);
        $this->assertTrue($fillEmpty->values['is_priority']);
        $this->assertSame('filled', $fillEmpty->fields['is_priority']->status);
        $this->assertSame(250000, $fillEmpty->values['amount_cents']);
        $this->assertCount(1, $fillEmpty->missingRequiredFields);
        $this->assertSame('order_number', $fillEmpty->missingRequiredFields[0]['field']);
        $this->assertSame('missing_required', $fillEmpty->fields['order_number']->status);
        $this->assertArrayNotHasKey('order_number', $fillEmpty->validationErrors);
        $this->assertFalse($fillEmpty->readyToCreate);

        // overwrite replaces existing customer_name with AI extracted value.
        $overwrite = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            quickCreate: $quickCreate,
            schema: $schema,
            response: $driverResponse,
            existingValues: [
                'customer_name' => 'Manual Name',
                'currency' => 'USD',
            ],
            mergeMode: 'overwrite',
            request: $request,
        );

        $this->assertSame('AI Extracted Name', $overwrite->values['customer_name']);
        $this->assertSame('filled', $overwrite->fields['customer_name']->status);
    }

    public function test_money_auto_fills_currency_field_and_inherits_money_cell_metadata(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->ai(AiConfig::make()->quickCreate(true));
            }

            public function columns(): array
            {
                return [
                    MoneyColumn::make('amount_cents')->currency('EUR')->currencyColumn('currency')->inCents(true),
                    TextColumn::make('currency'),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()->fields([
                    QuickCreateField::select('currency', 'Currency', ['USD' => 'USD', 'EUR' => 'EUR', 'JPY' => 'JPY'])->default('EUR'),
                    QuickCreateField::money('amount_cents', 'Amount'), // Inherits MoneyCell metadata!
                ]);
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $quickCreate = $table->quickCreate();
        $request = Request::create('/orders');

        $schema = (new AiSchemaSanitizer)->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request);
        $byName = [];
        foreach ($schema->fields as $f) {
            $byName[$f['name']] = $f;
        }
        $this->assertSame([
            'currency' => 'EUR',
            'currency_field' => 'currency',
            'in_minor_units' => true,
        ], $byName['amount_cents']['money']);

        $proposal = (new AiQuickCreateProposalValidator)->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            quickCreate: $quickCreate,
            schema: $schema,
            response: new AiQuickCreateDriverResponse(
                extractedValues: [
                    'amount_cents' => ['major_amount' => 50000, 'currency' => 'JPY', 'raw_text' => '¥50,000'],
                ],
                explanation: 'Auto-filled JPY currency and amount.',
            ),
            existingValues: [],
            mergeMode: 'fill_empty',
            request: $request,
        );

        $this->assertSame('JPY', $proposal->values['currency']);
        $this->assertSame(50000, $proposal->values['amount_cents']);
        $this->assertTrue($proposal->readyToCreate);
    }

    public function test_drops_invalid_dependent_options_map_and_throws_empty_proposal_when_nothing_survives(): void
    {
        $createCalled = false;
        $table = $this->makeRichTable($createCalled);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $quickCreate = $table->quickCreate();
        $request = Request::create('/orders');
        $schema = (new AiSchemaSanitizer)->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request);
        $validator = new AiQuickCreateProposalValidator;

        // Invalid dependent subcategory for 'hardware' gets dropped while valid parent survives.
        $partial = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            quickCreate: $quickCreate,
            schema: $schema,
            response: new AiQuickCreateDriverResponse(
                extractedValues: [
                    'category' => 'hardware',
                    'subcategory' => 'saas', // Only valid for 'software', not 'hardware'!
                    'is_priority' => 'urgent', // Ambiguous prose for checkbox -> rejected
                ],
            ),
            existingValues: [],
            mergeMode: 'fill_empty',
            request: $request,
        );

        $this->assertSame('hardware', $partial->values['category']);
        $this->assertArrayNotHasKey('subcategory', $partial->values);
        $this->assertContains('subcategory', $partial->droppedFields);
        $this->assertContains('is_priority', $partial->droppedFields);
        $this->assertSame('rejected', $partial->fields['subcategory']->status);
        $this->assertSame('rejected', $partial->fields['is_priority']->status);

        // When zero valid fields survive, throws AiProposalException(422, ai_proposal_empty).
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                quickCreate: $quickCreate,
                schema: $schema,
                response: new AiQuickCreateDriverResponse(
                    extractedValues: [
                        'internal_secret' => 'x',
                        'bad_date' => '2026-02-31',
                        'is_priority' => 'maybe',
                    ],
                    warnings: ['Could not parse fields'],
                ),
                existingValues: [],
                mergeMode: 'fill_empty',
                request: $request,
            );
            $this->fail('Expected AiProposalException when zero fields survive.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('internal_secret', $e->droppedFields);
            $this->assertContains('bad_date', $e->droppedFields);
        }
    }

    public function test_existing_query_schema_hash_and_output_json_schema_are_untouched_and_quick_create_weakmap_flushes(): void
    {
        $tableWithoutQcAi = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->ai(AiConfig::make()->query(true)->quickCreate(false));
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('admin_note')->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()->fields([
                    QuickCreateField::text('order_number')->required(),
                ]);
            }
        };

        $tableWithQcAi = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->ai(AiConfig::make()->query(true)->quickCreate(true));
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('admin_note')->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()->fields([
                    QuickCreateField::text('order_number')->required(),
                ]);
            }
        };

        $sanitizer = new AiSchemaSanitizer;
        $reqGuest = Request::create('/orders');
        $reqAdmin = Request::create('/orders');
        $reqAdmin->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $baseQuerySchema = $sanitizer->buildSchema($tableWithoutQcAi, $tableWithoutQcAi->resolveConfig(), $tableWithoutQcAi->resolveConfig()->getAiConfig(), $reqGuest);
        $qcEnabledQuerySchema = $sanitizer->buildSchema($tableWithQcAi, $tableWithQcAi->resolveConfig(), $tableWithQcAi->resolveConfig()->getAiConfig(), $reqGuest);

        $this->assertSame($baseQuerySchema->schemaHash, $qcEnabledQuerySchema->schemaHash);
        $this->assertSame(
            json_encode($baseQuerySchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
            json_encode($qcEnabledQuerySchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
        );

        // Quick-create WeakMap isolates requests and flushes cleanly.
        $qcSchema1 = $sanitizer->buildQuickCreateSchema(
            $tableWithQcAi,
            $tableWithQcAi->resolveConfig(),
            $tableWithQcAi->quickCreate(),
            $tableWithQcAi->resolveConfig()->getAiConfig(),
            $reqGuest,
        );
        $qcSchema2 = $sanitizer->buildQuickCreateSchema(
            $tableWithQcAi,
            $tableWithQcAi->resolveConfig(),
            $tableWithQcAi->quickCreate(),
            $tableWithQcAi->resolveConfig()->getAiConfig(),
            $reqAdmin,
        );

        $this->assertSame($qcSchema1->schemaHash, $qcSchema2->schemaHash);
        AiSchemaSanitizer::flushRequestCache($reqGuest);
        AiSchemaSanitizer::flushRequestCache();
        $this->addToAssertionCount(1);
    }

    public function test_validator_class_contains_zero_database_write_references(): void
    {
        $file = dirname(__DIR__, 2).'/src/Ai/AiQuickCreateProposalValidator.php';
        $source = (string) file_get_contents($file);

        $codeOnly = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $codeOnly .= $token[1];
            } else {
                $codeOnly .= $token;
            }
        }

        $this->assertStringNotContainsString('createUsing', $codeOnly);
        $this->assertStringNotContainsString('save', $codeOnly);
        $this->assertStringNotContainsString('DB::', $codeOnly);
        $this->assertStringNotContainsString('TableSetController', $codeOnly);
    }

    private function makeRichTable(bool &$createCalled): AbstractTable
    {
        return new class($createCalled) extends AbstractTable
        {
            public function __construct(private bool &$createCalled) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->ai(
                    AiConfig::make()
                        ->quickCreate(true)
                        ->excludeColumns(['hidden_column'])
                        ->excludeQuickCreateFields(['secret_token']),
                );
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    MoneyColumn::make('amount_cents')->currencyColumn('currency'),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_column'),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()
                    ->fields([
                        QuickCreateField::text('order_number', 'Order Number')
                            ->required()
                            ->rules(['string', 'max:40', 'unique:orders,order_number']),
                        QuickCreateField::text('customer_name', 'Customer Name')
                            ->required()
                            ->rules(['string', 'max:120']),
                        QuickCreateField::text('customer_email', 'Customer Email')
                            ->required()
                            ->rules(['email', 'max:180']),
                        QuickCreateField::select('currency', 'Currency', [
                            'USD' => 'US Dollar (USD)',
                            'EUR' => 'Euro (EUR)',
                            'JPY' => 'Japanese Yen (JPY)',
                            'KWD' => 'Kuwaiti Dinar (KWD)',
                        ])->default('USD')->required(),
                        QuickCreateField::money('amount_cents', 'Amount')
                            ->currencyField('currency')
                            ->inMinorUnits(true)
                            ->required()
                            ->rules(['integer', 'min:1']),
                        QuickCreateField::money('fixed_usd_cents', 'Fixed USD', 'USD', true)
                            ->nullable(),
                        QuickCreateField::money('major_amount', 'Major Amount', 'USD')
                            ->inMajorUnits()
                            ->nullable(),
                        QuickCreateField::select('category', 'Category', QuickCreateOrderCategory::class)
                            ->nullable(),
                        QuickCreateField::select('subcategory', 'Subcategory')
                            ->optionsMap('category', [
                                'software' => ['saas' => 'SaaS', 'license' => 'On-Prem'],
                                'hardware' => ['laptop' => 'Laptop', 'server' => 'Server'],
                            ])
                            ->nullable(),
                        QuickCreateField::number('quantity', 'Quantity')
                            ->rules(['integer', 'min:1'])
                            ->nullable(),
                        QuickCreateField::date('due_date', 'Due Date')->nullable(),
                        QuickCreateField::date('bad_date', 'Bad Date')->nullable(),
                        QuickCreateField::checkbox('is_priority', 'Priority Order')->default(false),
                        QuickCreateField::textarea('notes', 'Notes')->nullable(),
                        QuickCreateField::select('order_type', 'Order Type', ['standard' => 'Standard', 'custom' => 'Custom'])
                            ->default('standard'),
                        QuickCreateField::text('hidden_when_standard', 'Custom Detail')
                            ->visibleWhen('order_type', '=', 'custom')
                            ->requiredWhen('order_type', '=', 'custom'),
                        QuickCreateField::text('internal_secret', 'Internal Secret')->nullable(),
                        QuickCreateField::text('secret_token', 'Secret Token')->nullable(),
                        QuickCreateField::text('hidden_column', 'Hidden Column')->nullable(),
                    ])
                    ->createUsing(function (array $validated): Order {
                        $this->createCalled = true;

                        return Order::create([
                            'order_number' => $validated['order_number'],
                            'amount_cents' => $validated['amount_cents'],
                            'currency' => $validated['currency'] ?? 'USD',
                        ]);
                    });
            }
        };
    }
}
