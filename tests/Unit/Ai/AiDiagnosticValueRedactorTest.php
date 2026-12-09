<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiDiagnosticValueRedactor;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

final class AiDiagnosticValueRedactorTest extends TestCase
{
    public function test_masked_text_cell_is_always_masked_when_visible_and_suppressed_when_hidden_or_excluded(): void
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
                    TextColumn::make('order_number')->searchable(),
                    TextColumn::make('ssn')
                        ->attribute('internal_secret')
                        ->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_secret')
                        ->attribute('notes')
                        ->visible(false),
                    TextColumn::make('internal_cost_cents')
                        ->attribute('amount_cents'),
                    TextColumn::make('ssn_alias')
                        ->attribute('internal_secret'),
                ];
            }
        };

        $request = Request::create('/');
        $config = TableConfig::make();
        $aiConfig = AiConfig::make()
            ->diagnostics(true)
            ->excludeColumns(['internal_cost_cents']);

        $redactor = (new AiDiagnosticValueRedactor)->forTable($table, $config, $aiConfig, $request);

        $order = new Order([
            'order_number' => 'ORD-2026-0099',
            'currency' => 'EUR',
            'amount_cents' => 98765,
            'notes' => 'secret-internal-note',
            'internal_secret' => '123-45-6789',
        ]);

        // Visible non-masked column formats cleanly with redacted: false.
        $orderCol = $redactor->findVisibleColumn('order_number');
        $this->assertNotNull($orderCol);
        $this->assertSame(['value' => 'ORD-2026-0099', 'redacted' => false], $redactor->formatValueForColumn($order, $orderCol, 'order_number'));

        // Visible MaskedTextCell emits masked representation ONLY and sets redacted: true.
        $ssnCol = $redactor->findVisibleColumn('ssn');
        $this->assertNotNull($ssnCol);
        $masked = $redactor->formatValueForColumn($order, $ssnCol, 'ssn');
        $this->assertTrue($masked['redacted']);
        $this->assertIsString($masked['value']);
        $this->assertStringNotContainsString('123-45', (string) $masked['value']);
        $this->assertStringEndsWith('6789', (string) $masked['value']);

        // Unmasked alias sharing MaskedTextCell's underlying attribute is blocked.
        $aliasCol = $redactor->findVisibleColumn('ssn_alias');
        $this->assertNotNull($aliasCol);
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatValueForColumn($order, $aliasCol, 'internal_secret'));

        // Excluded column emits null + redacted: true even though visible.
        $excludedCol = $redactor->findVisibleColumn('internal_cost_cents');
        $this->assertNotNull($excludedCol);
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatValueForColumn($order, $excludedCol, 'internal_cost_cents'));

        // Hidden column / unmapped column fails closed with null + redacted: true.
        $builder = TableBuilder::resolve($table, $config, $request);
        $hiddenCol = array_values(array_filter(
            $builder->columns(),
            static fn ($col): bool => $col->getKey() === 'hidden_secret',
        ))[0];
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatValueForColumn($order, $hiddenCol, 'notes'));
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatValueForColumn($order, null, 'internal_secret'));

        // Cohort redaction suppresses excluded and hidden cohorts and masks visible MaskedTextCell cohorts.
        $this->assertTrue($redactor->isSensitiveTarget('ssn'));
        $this->assertTrue($redactor->isSensitiveTarget('internal_secret'));
        $this->assertTrue($redactor->isSensitiveTarget('hidden_secret'));
        $this->assertTrue($redactor->isSensitiveTarget('internal_cost_cents'));
        $this->assertFalse($redactor->isSensitiveTarget('order_number'));

        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatCohortValue($order, 'internal_cost_cents', 98765));
        $cohortMasked = $redactor->formatCohortValue($order, 'ssn', '123-45-6789');
        $this->assertTrue($cohortMasked['redacted']);
        $this->assertStringNotContainsString('123-45', (string) $cohortMasked['value']);
    }

    public function test_row_label_never_leaks_masked_hidden_or_excluded_columns_and_sanitizes_control_bytes(): void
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
                    TextColumn::make('ssn')->attribute('internal_secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_code')->attribute('currency')->visible(false)->searchable(),
                    TextColumn::make('excluded_ref')->attribute('order_number')->searchable(),
                ];
            }
        };

        $request = Request::create('/');
        $aiConfig = AiConfig::make()->diagnostics(true)->excludeColumns(['excluded_ref']);
        $redactor = (new AiDiagnosticValueRedactor)->forTable($table, TableConfig::make(), $aiConfig, $request);

        $order = new Order([
            'order_number' => 'SECRET-ORDER-1',
            'currency' => 'CHF',
            'internal_secret' => '999-88-7777',
        ]);

        // Only safe fallback 'Row #1' may be emitted when all columns are masked, hidden, or excluded.
        $this->assertSame('Row #1', $redactor->formatRowLabel($order, 'tb1_abc', 0));
        $this->assertSame('Hello World', $redactor->sanitizeMessage("Hello\x00\x07World\x1F"));
    }
}
