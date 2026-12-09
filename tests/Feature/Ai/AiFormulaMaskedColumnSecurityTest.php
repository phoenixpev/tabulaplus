<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Formulas\FormulaBridgeConfig;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\ProvidesFormulaBridgeConfig;
use Tabula\Contracts\TablePlugin;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiFormulaMaskedColumnSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_excludes_masked_hidden_formula_and_excluded_columns_and_never_sends_rows(): void
    {
        Order::create([
            'order_number' => 'ORD-SEC-1',
            'amount_cents' => 24950,
            'notes' => 'CONFIDENTIAL_NOTE_DO_NOT_LEAK',
            'internal_secret' => 'SSN-999-88-7777',
            'ordered_at' => '2026-01-01 00:00:00',
            'shipped_at' => '2026-01-04 00:00:00',
        ]);

        Route::table('/orders-sec-formula', MaskedSecurityOrdersTable::class)->name('orders.sec_formula');

        $fake = Tabula::fakeAi();
        $fake->respondWithFormula([
            'label' => 'Order Amount Doubled',
            'expression' => 'total_price * 2',
            'format' => 'money',
            'decimals' => 2,
            'currency_code' => 'USD',
            'sql_sortable' => true,
            'explanation' => 'Doubles total_price.',
        ]);

        $res = $this->postJson('/orders-sec-formula/ai/formula', [
            'prompt' => 'Double total price',
        ])->assertOk();

        $fake->assertFormulaRequested(1)
            ->assertFormulaRequestContainsNoRowData()
            ->assertFormulaSchemaNeverContainsColumn('ssn')
            ->assertFormulaSchemaNeverContainsColumn('internal_margin')
            ->assertFormulaSchemaNeverContainsColumn('secret_note')
            ->assertFormulaSchemaNeverContainsColumn('bridge_excluded')
            ->assertFormulaSchemaNeverContainsColumn('existing_metric');

        $recorded = $fake->lastFormulaRequest();
        $this->assertNotNull($recorded);

        $refColKeys = array_column($recorded->schema->formulaSchema['referenceable_columns'] ?? [], 'key');
        $this->assertSame(['total_price', 'quantity', 'ordered_at', 'shipped_at'], $refColKeys);

        $fnNames = array_column($recorded->schema->formulaSchema['functions'] ?? [], 'name');
        $this->assertSame(['IF', 'COALESCE', 'ROUND', 'ABS', 'MIN', 'MAX', 'DAYS_BETWEEN', 'CONCAT', 'LOWER', 'UPPER'], $fnNames);

        // Preview inputs MUST contain strictly AST referenced_columns ('total_price'), never ssn/internal_margin/quantity.
        $previewInputs = $res->json('preview_rows.0.inputs');
        $this->assertIsArray($previewInputs);
        $this->assertSame(['total_price'], array_keys($previewInputs));
        $this->assertArrayNotHasKey('ssn', $previewInputs);
        $this->assertArrayNotHasKey('internal_margin', $previewInputs);
        $this->assertArrayNotHasKey('quantity', $previewInputs);
    }

    public function test_compromised_llm_referencing_restricted_or_unknown_columns_returns_uniform_non_oracle_422(): void
    {
        Order::create([
            'order_number' => 'ORD-SEC-2',
            'amount_cents' => 15000,
            'internal_secret' => 'SECRET_SSN',
            'notes' => 'SECRET_NOTE',
        ]);

        Route::table('/orders-sec-oracle', MaskedSecurityOrdersTable::class)->name('orders.sec_oracle');

        config()->set('app.debug', true);
        config()->set('tabula.ai.expose_error_details', true);

        $attempts = [
            "CONCAT(ssn, '')",
            'IF(internal_margin > 20, 1, 0)',
            'LOWER(secret_note)',
            'bridge_excluded * 2',
            'existing_metric * 2',
            'totally_nonexistent_col + 1',
        ];

        $messages = [];

        foreach ($attempts as $idx => $badExpression) {
            Event::fake([TableAiQueryExecuted::class]);

            $fake = Tabula::fakeAi();
            $fake->respondWithFormula([
                'label' => 'Exfiltrate',
                'expression' => $badExpression,
                'format' => 'text',
            ]);

            $res = $this->postJson('/orders-sec-oracle/ai/formula', [
                'prompt' => "Attempt {$idx}",
            ])->assertStatus(422);

            $res->assertJsonPath('code', 'ai_formula_invalid')
                ->assertJsonMissingPath('dropped_fields')
                ->assertJsonMissingPath('detail');

            $body = (string) $res->getContent();
            $this->assertStringNotContainsString('ssn', $body);
            $this->assertStringNotContainsString('internal_margin', $body);
            $this->assertStringNotContainsString('secret_note', $body);
            $this->assertStringNotContainsString('bridge_excluded', $body);
            $this->assertStringNotContainsString('existing_metric', $body);
            $this->assertStringNotContainsString('totally_nonexistent_col', $body);

            $messages[] = (string) $res->json('message');

            // Server-side audit event still records the rejected column key internally.
            Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
                return $event->capability === 'formula_columns'
                    && $event->status === 'error'
                    && count($event->droppedFields) === 1;
            });
        }

        $this->assertCount(1, array_unique($messages));
        $this->assertSame('The suggested formula references a column that is not available for formulas.', $messages[0]);
        $this->assertSame(1, Order::count());
    }

    public function test_empty_referenceable_allowlist_short_circuits_with_422_without_calling_driver(): void
    {
        Route::table('/orders-no-ref-cols', AllMaskedOrdersTable::class)->name('orders.no_ref_cols');

        $fake = Tabula::fakeAi();

        $this->postJson('/orders-no-ref-cols/ai/formula', ['prompt' => 'anything'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_referenceable_columns');

        $fake->assertFormulaRequested(0);
    }
}

final class MaskedSecurityOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            MoneyColumn::make('total_price', 'Total Price')->value(static fn (Order $o): int => $o->amount_cents),
            NumberColumn::make('quantity', 'Quantity')->value(static fn (): int => 5),
            DateColumn::make('ordered_at', 'Ordered At'),
            DateColumn::make('shipped_at', 'Shipped At'),
            TextColumn::make('ssn', 'SSN')->value(static fn (Order $o): ?string => $o->internal_secret)->component(MaskedTextCell::make()),
            NumberColumn::make('internal_margin', 'Margin')->value(static fn (): int => 42)->visible(static fn (): bool => false),
            TextColumn::make('secret_note', 'Secret Note')->value(static fn (Order $o): ?string => $o->notes),
            NumberColumn::make('bridge_excluded', 'Bridge Excluded')->value(static fn (): int => 7),
            NumberColumn::make('existing_metric', 'Existing Metric')->value(static fn (): int => 9)->meta(['origin' => 'formula']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->use(new class implements ProvidesFormulaBridgeConfig, TablePlugin
            {
                public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void {}

                public function resolveFormulaBridgeConfig(Request $request): ?FormulaBridgeConfig
                {
                    return new FormulaBridgeConfig(
                        authorizedToManage: true,
                        allowSqlCompilation: true,
                        excludedColumns: ['bridge_excluded'],
                    );
                }
            })
            ->ai(static fn (AiConfig $ai): AiConfig => $ai
                ->query(true)
                ->formulaColumns(true)
                ->allowRowSample(true, 5) // Must NEVER cause row data to be sent to authorFormula()
                ->excludeColumns(['secret_note'])
            );
    }
}

final class AllMaskedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->use(new class implements ProvidesFormulaBridgeConfig, TablePlugin
            {
                public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void {}

                public function resolveFormulaBridgeConfig(Request $request): ?FormulaBridgeConfig
                {
                    return new FormulaBridgeConfig(authorizedToManage: true);
                }
            })
            ->ai(static fn (AiConfig $ai): AiConfig => $ai->formulaColumns(true));
    }
}
