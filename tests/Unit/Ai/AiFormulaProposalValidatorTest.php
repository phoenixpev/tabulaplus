<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Formulas\AiFormulaProposalValidator;
use Tabula\Ai\Formulas\FormulaBridgeConfig;
use Tabula\Ai\Formulas\SafeFormulaAst;
use Tabula\Ai\Formulas\SafeFormulaEngine;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Exceptions\AiProposalException;
use Tabula\TableBuilder;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiFormulaProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_validates_safe_formula_proposals_and_evaluates_all_functions_safely(): void
    {
        $table = $this->makeTestTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $request = Request::create('/orders');
        $bridgeConfig = new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: true);
        $bridge = new AiFormulaBridge;
        $builder = TableBuilder::resolve($table, $config, $request);
        $refCtx = $bridge->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request);
        $schema = $this->makeDummySchema();
        $validator = new AiFormulaProposalValidator;

        $moneyProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormulaDriverResponse(
                label: 'Average Price per Item',
                expression: 'ROUND(IF(quantity > 0, total_price / quantity, NULL), 2)',
                format: 'money',
                decimals: 2,
                currencyCode: 'USD',
                prefix: null,
                suffix: null,
                sqlSortable: true,
                explanation: 'Divides total_price by quantity when positive.',
                confidence: 0.96,
            ),
            bridgeConfig: $bridgeConfig,
            referenceContext: $refCtx,
            request: $request,
        );

        $this->assertInstanceOf(SafeFormulaAst::class, $moneyProposal->ast);
        $this->assertSame(['quantity', 'total_price'], $moneyProposal->referencedColumns);
        $this->assertTrue($moneyProposal->sqlCompilable);
        $this->assertTrue($moneyProposal->sqlSortable);
        $this->assertNull($moneyProposal->sqlNonCompilableReason);
        $this->assertSame('money', $moneyProposal->format);
        $this->assertSame(2, $moneyProposal->decimals);
        $this->assertSame('USD', $moneyProposal->currencyCode);

        $daysProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormulaDriverResponse(
                label: 'Days to Ship',
                expression: 'DAYS_BETWEEN(ordered_at, shipped_at)',
                format: 'number',
                decimals: 0,
                currencyCode: null,
                prefix: null,
                suffix: ' days',
                sqlSortable: true,
                explanation: 'Days elapsed between order and shipment.',
            ),
            bridgeConfig: $bridgeConfig,
            referenceContext: $refCtx,
            request: $request,
        );

        $this->assertSame(['ordered_at', 'shipped_at'], $daysProposal->referencedColumns);
        $this->assertSame(0, $daysProposal->decimals);
        $this->assertSame(' days', $daysProposal->suffix);
        $this->assertTrue($daysProposal->sqlSortable);

        // Verify SafeFormulaEngine handles divide-by-zero, modulo-by-zero, bracketed columns, ??, logical ops, and all 10 functions without eval.
        $engine = new SafeFormulaEngine;
        $row = [
            'quantity' => 0,
            'total_price' => 250.0,
            'ordered_at' => '2026-01-01',
            'shipped_at' => '2026-01-05',
            'order_number' => 'Ord-10',
        ];

        $divZeroAst = $engine->parse('[total_price] / quantity');
        $this->assertNull($engine->evaluate($divZeroAst, $row, $refCtx));

        $modZeroAst = $engine->parse('total_price % quantity');
        $this->assertNull($engine->evaluate($modZeroAst, $row, $refCtx));

        $coalesceAst = $engine->parse('COALESCE(NULL, total_price / quantity, ABS(-12.5))');
        $this->assertSame(12.5, $engine->evaluate($coalesceAst, $row, $refCtx));

        $minMaxAst = $engine->parse('MAX(1, 5, 3) - MIN(10, 2, NULL)');
        $this->assertSame(3, $engine->evaluate($minMaxAst, $row, $refCtx));

        $daysAst = $engine->parse('DAYS_BETWEEN(ordered_at, shipped_at)');
        $this->assertSame(4, $engine->evaluate($daysAst, $row, $refCtx));

        $strAst = $engine->parse("CONCAT(UPPER(order_number), '-', LOWER('OK'))");
        $this->assertSame('ORD-10-ok', $engine->evaluate($strAst, $row, $refCtx));

        $logicAst = $engine->parse('(NOT (quantity > 0) AND TRUE) OR FALSE');
        $this->assertTrue($engine->evaluate($logicAst, $row, $refCtx));

        $nullCoalesceOp = $engine->parse('(total_price / quantity) ?? 99');
        $this->assertSame(99, $engine->evaluate($nullCoalesceOp, $row, $refCtx));
    }

    public function test_rejects_code_injection_sql_injection_and_disallowed_functions(): void
    {
        $table = $this->makeTestTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $request = Request::create('/orders');
        $bridgeConfig = new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: true);
        $bridge = new AiFormulaBridge;
        $builder = TableBuilder::resolve($table, $config, $request);
        $refCtx = $bridge->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request);
        $schema = $this->makeDummySchema();
        $validator = new AiFormulaProposalValidator;

        $maliciousPayloads = [
            "eval('1+1')",
            "system('id')",
            'phpinfo()',
            'SUBSTR(order_number, 1, 2)',
            'user.password',
            '1; DROP TABLE orders--',
            "CONCAT(order_number, '') UNION SELECT password FROM users",
            '`whoami`',
            '${exec("ls")}',
            '1 + /* comment */ 2',
            'quantity == 1',
            'quantity <> 1',
            'NOT()',
            'IF(quantity > 0, 1)',
            '   ',
        ];

        foreach ($maliciousPayloads as $payload) {
            try {
                $validator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    response: new AiFormulaDriverResponse(
                        label: 'Evil',
                        expression: $payload,
                        format: 'number',
                    ),
                    bridgeConfig: $bridgeConfig,
                    referenceContext: $refCtx,
                    request: $request,
                );
                $this->fail("Expected AiProposalException for malicious expression [{$payload}].");
            } catch (AiProposalException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertSame('ai_formula_invalid', $e->errorCode);
            }
        }
    }

    public function test_enforces_ast_dos_caps_and_string_length_limit(): void
    {
        $table = $this->makeTestTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $request = Request::create('/orders');
        $bridgeConfig = new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: true);
        $bridge = new AiFormulaBridge;
        $builder = TableBuilder::resolve($table, $config, $request);
        $refCtx = $bridge->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request);
        $schema = $this->makeDummySchema();
        $validator = new AiFormulaProposalValidator;

        $overLength = str_repeat('1+', 512).'1'; // 1025 chars > 1024
        $deepParens = str_repeat('(', 13).'1'.str_repeat(')', 13); // depth 14 > 12
        $wideNodes = 'MAX('
            .'MAX(1+1,2+2,3+3,4+4,5+5,6+6,7+7,8+8),'
            .'MAX(1+1,2+2,3+3,4+4,5+5,6+6,7+7,8+8),'
            .'MAX(1+1,2+2,3+3,4+4,5+5,6+6,7+7,8+8)'
            .')'; // depth 4, nodeCount > 64

        foreach ([$overLength, $deepParens, $wideNodes] as $bomb) {
            try {
                $validator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    response: new AiFormulaDriverResponse(
                        label: 'DoS Bomb',
                        expression: $bomb,
                        format: 'number',
                    ),
                    bridgeConfig: $bridgeConfig,
                    referenceContext: $refCtx,
                    request: $request,
                );
                $this->fail('Expected AiProposalException for AST DoS payload.');
            } catch (AiProposalException $e) {
                $this->assertSame(422, $e->httpStatus);
                $this->assertSame('ai_formula_invalid', $e->errorCode);
            }
        }

        // String output amplification cap (max_string_length) truncates safely without erroring.
        $engine = new SafeFormulaEngine;
        $longPart = str_repeat('A', 60);
        $concatAst = $engine->parse("CONCAT('{$longPart}', '{$longPart}')");
        $result = $engine->evaluate($concatAst, ['id' => 1], $refCtx, 'UTC', maxStringLength: 100);
        $this->assertSame(100, mb_strlen((string) $result));
    }

    public function test_enforces_non_oracle_column_rejection_formatting_sanitization_and_sql_clamping(): void
    {
        $table = $this->makeTestTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make();
        $request = Request::create('/orders');
        $bridgeConfig = new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: true);
        $bridge = new AiFormulaBridge;
        $builder = TableBuilder::resolve($table, $config, $request);
        $refCtx = $bridge->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request);
        $schema = $this->makeDummySchema();
        $validator = new AiFormulaProposalValidator;

        // Disallowed/masked/unknown column returns uniform non-oracle message and never exposes dropped_fields or detail in HTTP JSON.
        config()->set('app.debug', true);
        $uniformMessages = [];

        foreach (["CONCAT(ssn, '')", 'IF(internal_margin > 0, 1, 0)', 'unknown_col + 1'] as $badExpr) {
            try {
                $validator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    response: new AiFormulaDriverResponse(
                        label: 'Leak',
                        expression: $badExpr,
                        format: 'text',
                    ),
                    bridgeConfig: $bridgeConfig,
                    referenceContext: $refCtx,
                    request: $request,
                );
                $this->fail("Expected AiProposalException for [{$badExpr}].");
            } catch (AiProposalException $e) {
                $uniformMessages[] = $e->getMessage();
                $rendered = $e->render($request)->getData(true);
                $this->assertSame(422, $e->httpStatus);
                $this->assertSame('ai_formula_invalid', $rendered['code']);
                $this->assertArrayNotHasKey('dropped_fields', $rendered);
                $this->assertArrayNotHasKey('detail', $rendered);
                $this->assertStringNotContainsString('ssn', (string) $rendered['message']);
                $this->assertStringNotContainsString('internal_margin', (string) $rendered['message']);
            }
        }

        $this->assertCount(1, array_unique($uniformMessages));
        $this->assertSame('The suggested formula references a column that is not available for formulas.', $uniformMessages[0]);

        // Invalid format rejected.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiFormulaDriverResponse(
                    label: 'Bad format',
                    expression: 'total_price * 2',
                    format: 'html',
                ),
                bridgeConfig: $bridgeConfig,
                referenceContext: $refCtx,
                request: $request,
            );
            $this->fail('Expected AiProposalException for invalid format.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_formula_invalid', $e->errorCode);
        }

        // Formatting clamping and control-byte stripping.
        $sanitized = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormulaDriverResponse(
                label: "  Label\x00 ".str_repeat('X', 200),
                expression: 'total_price * 1.1',
                format: 'money',
                decimals: 99,
                currencyCode: 'usd$',
                prefix: " \x07~".str_repeat('P', 30),
                suffix: str_repeat('S', 30),
                sqlSortable: true,
                explanation: "Desc\x00 ".str_repeat('E', 600),
                confidence: 2.5,
                ambiguities: ['a', 'b', 'c', 'd', 'e', 'f', 'g'],
            ),
            bridgeConfig: $bridgeConfig,
            referenceContext: $refCtx,
            request: $request,
        );

        $this->assertSame(120, mb_strlen($sanitized->label));
        $this->assertStringNotContainsString("\x00", $sanitized->label);
        $this->assertSame(6, $sanitized->decimals);
        $this->assertSame('USD', $sanitized->currencyCode);
        $this->assertNotEmpty($sanitized->warnings);
        $this->assertSame(16, mb_strlen((string) $sanitized->prefix));
        $this->assertSame(16, mb_strlen((string) $sanitized->suffix));
        $this->assertSame(500, mb_strlen($sanitized->explanation));
        $this->assertSame(1.0, $sanitized->confidence);
        $this->assertCount(6, $sanitized->ambiguities);

        // Decimals forced null for text, currency_code forced null for number, CONCAT clamps sql_sortable false.
        $concatText = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormulaDriverResponse(
                label: 'Label',
                expression: "CONCAT(order_number, '!')",
                format: 'text',
                decimals: 2,
                currencyCode: 'EUR',
                sqlSortable: true,
            ),
            bridgeConfig: $bridgeConfig,
            referenceContext: $refCtx,
            request: $request,
        );

        $this->assertNull($concatText->decimals);
        $this->assertNull($concatText->currencyCode);
        $this->assertFalse($concatText->sqlCompilable);
        $this->assertFalse($concatText->sqlSortable);
        $this->assertNotNull($concatText->sqlNonCompilableReason);
        $this->assertNotEmpty($concatText->warnings);

        // allowSqlCompilation(false) + closure/non-SQL column clamps sql_sortable false.
        $disabledSqlConfig = new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: false);
        $noSqlProp = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormulaDriverResponse(
                label: 'Double',
                expression: 'total_price * 2',
                format: 'number',
                decimals: 2,
                currencyCode: 'EUR',
                sqlSortable: true,
            ),
            bridgeConfig: $disabledSqlConfig,
            referenceContext: $refCtx,
            request: $request,
        );

        $this->assertNull($noSqlProp->currencyCode);
        $this->assertFalse($noSqlProp->sqlCompilable);
        $this->assertFalse($noSqlProp->sqlSortable);
        $this->assertNotEmpty($noSqlProp->warnings);

        // Non-SQL CollectionDataSource + closure column mark sql_compilable = false.
        $collectionTable = new class extends AbstractTable
        {
            public function dataSource(): ?DataSource
            {
                return CollectionDataSource::make([['id' => 1, 'total_price' => 10]]);
            }

            public function columns(): array
            {
                return [
                    NumberColumn::make('total_price'),
                    NumberColumn::make('computed_qty')->value(static fn (): int => 2),
                ];
            }
        };
        $colBuilder = TableBuilder::resolve($collectionTable, $collectionTable->resolveConfig(), $request);
        $colCtx = $bridge->resolveFilteredReferenceContext($colBuilder, $collectionTable, $bridgeConfig, $aiConfig, $request);
        $this->assertFalse($colCtx->isSqlCompilable('total_price'));
        $this->assertFalse($colCtx->isSqlCompilable('computed_qty'));

        $clampedCollection = $validator->validate(
            table: $collectionTable,
            config: $collectionTable->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormulaDriverResponse(
                label: 'Total',
                expression: 'total_price + computed_qty',
                format: 'number',
                sqlSortable: true,
            ),
            bridgeConfig: $bridgeConfig,
            referenceContext: $colCtx,
            request: $request,
        );

        $this->assertFalse($clampedCollection->sqlCompilable);
        $this->assertFalse($clampedCollection->sqlSortable);
        $this->assertNotNull($clampedCollection->sqlNonCompilableReason);
        $this->assertNotEmpty($clampedCollection->warnings);
    }

    /**
     * @return AbstractTable<Order>
     */
    private function makeTestTable(): AbstractTable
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
                    TextColumn::make('order_number', 'Order #'),
                    MoneyColumn::make('total_price', 'Total Price')->currency('USD'),
                    NumberColumn::make('quantity', 'Quantity'),
                    DateColumn::make('ordered_at', 'Ordered At'),
                    DateColumn::make('shipped_at', 'Shipped At'),
                    TextColumn::make('ssn', 'SSN')->component(MaskedTextCell::make()),
                    NumberColumn::make('internal_margin', 'Margin')->visible(false),
                ];
            }
        };
    }

    private function makeDummySchema(): AiTableSchema
    {
        return new AiTableSchema(
            tableName: 'orders',
            schemaHash: 'hash',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            searchEnabled: false,
            structuredSearch: false,
            searchMaxLength: 100,
            columns: [],
            sortableColumns: [],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [],
        );
    }
}
