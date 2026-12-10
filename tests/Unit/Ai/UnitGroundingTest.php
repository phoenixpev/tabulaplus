<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class UnitGroundingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        AiFormattingSchemaBuilder::flushRequestCache();
    }

    public function test_ai_config_defaults_and_clamping(): void
    {
        $default = AiConfig::make();

        $this->assertFalse($default->allowsUnitGrounding());
        $this->assertFalse($default->allowsValueHints());
        $this->assertFalse($default->allowsClarificationChips());
        $this->assertSame(12, $default->getMaxValueHints());
        $this->assertSame(900, $default->getValueHintCacheTtlSeconds());
        $this->assertSame(2, $default->getValueHintMinOccurrences());
        $this->assertSame(0.6, $default->getClarificationConfidenceThreshold());

        $clamped = AiConfig::make()
            ->unitGrounding()
            ->valueHints(true, maxValues: 999, ttlSeconds: -5, minOccurrences: 0)
            ->clarificationChips(true, confidenceThreshold: 2.5);

        $this->assertTrue($clamped->allowsUnitGrounding());
        $this->assertTrue($clamped->allowsValueHints());
        $this->assertTrue($clamped->allowsClarificationChips());
        $this->assertSame(20, $clamped->getMaxValueHints());
        $this->assertSame(0, $clamped->getValueHintCacheTtlSeconds());
        $this->assertSame(1, $clamped->getValueHintMinOccurrences());
        $this->assertSame(1.0, $clamped->getClarificationConfidenceThreshold());

        $low = AiConfig::make()
            ->valueHints(true, maxValues: 0, ttlSeconds: 999999, minOccurrences: 99)
            ->clarificationChips(true, confidenceThreshold: -0.4);

        $this->assertSame(1, $low->getMaxValueHints());
        $this->assertSame(86400, $low->getValueHintCacheTtlSeconds());
        $this->assertSame(5, $low->getValueHintMinOccurrences());
        $this->assertSame(0.0, $low->getClarificationConfidenceThreshold());
    }

    public function test_byte_for_byte_parity_when_all_three_flags_are_disabled(): void
    {
        $table = $this->makeOrdersTable();
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        $aiOff = AiConfig::make();
        $sanitizer = new AiSchemaSanitizer;
        $schemaOff = $sanitizer->buildSchema($table, $config, $aiOff, $request);
        $arrayOff = $schemaOff->toArray();
        $jsonSchemaOff = $schemaOff->toOutputJsonSchema();

        $this->assertArrayNotHasKey('unit_grounding_enabled', $arrayOff);
        $this->assertArrayNotHasKey('value_hints_enabled', $arrayOff);
        $this->assertArrayNotHasKey('clarification_chips_enabled', $arrayOff);
        $this->assertArrayNotHasKey('max_clarifications', $arrayOff);
        $this->assertArrayNotHasKey('clarifications', $jsonSchemaOff['properties']);

        foreach ($arrayOff['columns'] as $col) {
            $this->assertArrayNotHasKey('minor_unit_scale', $col);
            $this->assertArrayNotHasKey('currency_code', $col);
            $this->assertArrayNotHasKey('currency_column', $col);
            $this->assertArrayNotHasKey('scale_note', $col);
            $this->assertArrayNotHasKey('value_hints', $col);
        }

        // Baseline schema constructed directly without trailing params matches hash and toArray()
        $directBaseline = new AiTableSchema(
            tableName: $schemaOff->tableName,
            schemaHash: $schemaOff->schemaHash,
            locale: $schemaOff->locale,
            timezone: $schemaOff->timezone,
            currentDate: $schemaOff->currentDate,
            searchEnabled: $schemaOff->searchEnabled,
            structuredSearch: $schemaOff->structuredSearch,
            searchMaxLength: $schemaOff->searchMaxLength,
            columns: $schemaOff->columns,
            sortableColumns: $schemaOff->sortableColumns,
            maxSortColumns: $schemaOff->maxSortColumns,
            filters: $schemaOff->filters,
            tabs: $schemaOff->tabs,
            filterPresets: $schemaOff->filterPresets,
            groupByOptions: $schemaOff->groupByOptions,
            viewModes: $schemaOff->viewModes,
            perPageOptions: $schemaOff->perPageOptions,
            systemContext: $schemaOff->systemContext,
        );
        $this->assertSame($directBaseline->toArray(), $arrayOff);
        $this->assertSame(
            json_encode($directBaseline->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
            json_encode($jsonSchemaOff, JSON_THROW_ON_ERROR),
        );

        // Proposal omits clarifications when empty
        $proposal = new AiQueryProposal(
            proposalId: 'p1',
            validatedState: new TableQueryState,
            patch: ['search' => 'foo'],
            appliedChips: [],
            explanation: 'ok',
            confidence: 1.0,
            ambiguities: [],
            droppedFields: [],
            cached: false,
            schemaHash: $schemaOff->schemaHash,
        );
        $this->assertArrayNotHasKey('clarifications', $proposal->toArray());
        $this->assertArrayNotHasKey('clarifications', $proposal->toCacheArray());
    }

    public function test_money_column_auto_detection_for_usd_jpy_and_per_row_currency_column(): void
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
                    MoneyColumn::make('amount_usd', 'Amount USD')->inCents()->currency('USD'),
                    MoneyColumn::make('amount_jpy', 'Amount JPY')->currency('JPY')->inCents(false),
                    MoneyColumn::make('amount_jpy_default', 'Amount JPY Default')->currency('JPY'),
                    MoneyColumn::make('amount_dynamic', 'Amount Dynamic')->inCents()->currencyColumn('currency'),
                    TextColumn::make('order_number'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->unitGrounding(true);
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, Request::create('/orders'));

        $byKey = [];
        foreach ($schema->columns as $col) {
            $byKey[$col['key']] = $col;
        }

        $this->assertSame(100, $byKey['amount_usd']['minor_unit_scale']);
        $this->assertSame('USD', $byKey['amount_usd']['currency_code']);
        $this->assertSame('Stored in minor units (scale 100); divide by 100 for display values.', $byKey['amount_usd']['scale_note']);
        $this->assertArrayNotHasKey('unit', $byKey['amount_usd']);
        $this->assertArrayNotHasKey('currency_column', $byKey['amount_usd']);

        $this->assertSame(1, $byKey['amount_jpy']['minor_unit_scale']);
        $this->assertSame('JPY', $byKey['amount_jpy']['currency_code']);
        $this->assertArrayNotHasKey('scale_note', $byKey['amount_jpy']);

        $this->assertSame(1, $byKey['amount_jpy_default']['minor_unit_scale']);
        $this->assertSame('JPY', $byKey['amount_jpy_default']['currency_code']);
        $this->assertArrayNotHasKey('scale_note', $byKey['amount_jpy_default']);

        $this->assertSame(100, $byKey['amount_dynamic']['minor_unit_scale']);
        $this->assertSame('currency', $byKey['amount_dynamic']['currency_column']);
        $this->assertArrayNotHasKey('currency_code', $byKey['amount_dynamic']);

        $this->assertArrayNotHasKey('minor_unit_scale', $byKey['order_number']);
        $this->assertArrayNotHasKey('scale_note', $byKey['order_number']);
    }

    public function test_explicit_ai_scale_and_ai_unit_override_and_wire_schema_stays_unchanged(): void
    {
        $kwd = MoneyColumn::make('amount_kwd')->aiScale(1000, 'kwd', 'Stored in fils');
        $weight = NumberColumn::make('weight')->unit('lb')->aiUnit('kg', 'weights are gross');
        $invalidCurrency = NumberColumn::make('other')->aiScale(10, 'INVALID');

        $this->assertSame(1000, $kwd->getAiMinorUnitScale());
        $this->assertSame('KWD', $kwd->getAiCurrencyCode());
        $this->assertSame('Stored in fils', $kwd->getAiScaleNote());
        $this->assertNull($invalidCurrency->getAiCurrencyCode());

        // Wire toSchema() must stay untouched
        $wireWeight = $weight->toSchema(Request::create('/orders'));
        $this->assertSame('lb', $wireWeight['unit']);
        $this->assertArrayNotHasKey('minor_unit_scale', $wireWeight);
        $this->assertArrayNotHasKey('scale_note', $wireWeight);

        $table = new class($kwd, $weight) extends AbstractTable
        {
            public function __construct(
                private readonly MoneyColumn $kwd,
                private readonly NumberColumn $weight,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [$this->kwd, $this->weight];
            }
        };

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), AiConfig::make()->unitGrounding(true), Request::create('/orders'));
        $byKey = array_column($schema->columns, null, 'key');

        $this->assertSame(1000, $byKey['amount_kwd']['minor_unit_scale']);
        $this->assertSame('KWD', $byKey['amount_kwd']['currency_code']);
        $this->assertSame('Stored in fils', $byKey['amount_kwd']['scale_note']);

        $this->assertSame('kg', $byKey['weight']['unit']);
        $this->assertSame('weights are gross', $byKey['weight']['scale_note']);
    }

    public function test_ai_scale_throws_on_out_of_range_scale(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NumberColumn::make('amount')->aiScale(0);
    }

    public function test_schema_hash_participates_in_grounding_and_reverts_when_disabled(): void
    {
        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;

        $baseTable = $this->makeOrdersTable();
        $baseConfig = $baseTable->resolveConfig();

        $hashOff = $sanitizer->buildSchema($baseTable, $baseConfig, AiConfig::make()->unitGrounding(false), $request)->schemaHash;
        $hashOn = $sanitizer->buildSchema($baseTable, $baseConfig, AiConfig::make()->unitGrounding(true), $request)->schemaHash;

        $this->assertNotSame($hashOff, $hashOn);

        $scaledTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD')->aiScale(1000, 'KWD', 'Custom fils'),
                    TextColumn::make('order_number'),
                ];
            }
        };

        $hashScaledOn = $sanitizer->buildSchema($scaledTable, $scaledTable->resolveConfig(), AiConfig::make()->unitGrounding(true), $request)->schemaHash;
        $hashScaledOff = $sanitizer->buildSchema($scaledTable, $scaledTable->resolveConfig(), AiConfig::make()->unitGrounding(false), $request)->schemaHash;

        $this->assertNotSame($hashOn, $hashScaledOn);
        $this->assertSame($hashOff, $hashScaledOff);
    }

    public function test_formatting_schema_builder_attaches_grounding_when_enabled_and_preserves_parity_when_disabled(): void
    {
        $table = $this->makeOrdersTable();
        $config = TableConfig::make()->allowConditionalFormatting(true);
        $request = Request::create('/orders');
        $builder = new AiFormattingSchemaBuilder;

        $schemaOff = $builder->build($table, $config, AiConfig::make()->unitGrounding(false), $request);
        $fieldsOff = array_column($schemaOff->fields, null, 'key');
        $this->assertArrayNotHasKey('minor_unit_scale', $fieldsOff['amount_cents']);
        $this->assertArrayNotHasKey('currency_code', $fieldsOff['amount_cents']);
        $this->assertArrayNotHasKey('scale_note', $fieldsOff['amount_cents']);

        $schemaOn = $builder->build($table, $config, AiConfig::make()->unitGrounding(true), $request);
        $fieldsOn = array_column($schemaOn->fields, null, 'key');
        $this->assertSame(100, $fieldsOn['amount_cents']['minor_unit_scale']);
        $this->assertSame('USD', $fieldsOn['amount_cents']['currency_code']);
        $this->assertSame('Stored in minor units (scale 100); divide by 100 for display values.', $fieldsOn['amount_cents']['scale_note']);
        $this->assertNotSame($schemaOff->schemaHash, $schemaOn->schemaHash);

        // Disabling again reverts to exact same hash and fields
        AiFormattingSchemaBuilder::flushRequestCache();
        $schemaOffAgain = $builder->build($table, $config, AiConfig::make()->unitGrounding(false), $request);
        $this->assertSame($schemaOff->schemaHash, $schemaOffAgain->schemaHash);
        $this->assertSame($schemaOff->fields, $schemaOffAgain->fields);
    }

    public function test_with_query_enabled_forwards_all_five_new_parameters_and_auth_callback_gates_grounding(): void
    {
        $table = $this->makeOrdersTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->unitGrounding(true)
            ->authorizeUnitGrounding(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'finance')
            ->clarificationChips(true, 0.55);

        $guestRequest = Request::create('/orders');
        $guestRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $financeRequest = Request::create('/orders');
        $financeRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'finance']));

        $sanitizer = new AiSchemaSanitizer;
        $guestSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $guestRequest);
        $financeSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $financeRequest);

        $this->assertFalse($guestSchema->unitGroundingEnabled);
        $this->assertTrue($financeSchema->unitGroundingEnabled);
        $this->assertTrue($financeSchema->clarificationChipsEnabled);
        $this->assertSame(0.55, $financeSchema->clarificationConfidenceThreshold);

        $cloned = $financeSchema->withQueryEnabled(false);
        $this->assertFalse($cloned->queryEnabled);
        $this->assertTrue($cloned->unitGroundingEnabled);
        $this->assertTrue($cloned->clarificationChipsEnabled);
        $this->assertSame(3, $cloned->maxClarifications);
        $this->assertSame(0.55, $cloned->clarificationConfidenceThreshold);
    }

    public function test_currency_column_is_unset_when_excluded_or_sensitive_in_both_schema_and_formatting_builders(): void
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
                    MoneyColumn::make('amount_excluded', 'Amount Excl')->inCents()->currencyColumn('secret_curr_excl'),
                    MoneyColumn::make('amount_sensitive_key', 'Amount Sens Key')->inCents()->currencyColumn('sens_curr'),
                    TextColumn::make('sens_curr')->component(MaskedTextCell::make()),
                    TextColumn::make('secret_curr_attr')->attribute('secret_currency_col')->component(MaskedTextCell::make()),
                    MoneyColumn::make('amount_sensitive_attr', 'Amount Sens Attr')->inCents()->currencyColumn('secret_currency_col'),
                ];
            }
        };

        $config = TableConfig::make()->allowConditionalFormatting(true);
        $aiConfig = AiConfig::make()->unitGrounding(true)->excludeColumns(['secret_curr_excl']);
        $request = Request::create('/orders');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        $byKey = array_column($schema->columns, null, 'key');

        $this->assertSame(100, $byKey['amount_excluded']['minor_unit_scale']);
        $this->assertArrayNotHasKey('currency_column', $byKey['amount_excluded']);
        $this->assertArrayNotHasKey('currency_column', $byKey['amount_sensitive_key']);
        $this->assertArrayNotHasKey('currency_column', $byKey['amount_sensitive_attr']);

        $fmtSchema = (new AiFormattingSchemaBuilder)->build($table, $config, $aiConfig, $request);
        $fmtByKey = array_column($fmtSchema->fields, null, 'key');

        $this->assertSame(100, $fmtByKey['amount_excluded']['minor_unit_scale']);
        $this->assertArrayNotHasKey('currency_column', $fmtByKey['amount_excluded']);
        $this->assertArrayNotHasKey('currency_column', $fmtByKey['amount_sensitive_key']);
        $this->assertArrayNotHasKey('currency_column', $fmtByKey['amount_sensitive_attr']);
    }

    private function makeOrdersTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD'),
                    TextColumn::make('order_number'),
                ];
            }
        };
    }
}
