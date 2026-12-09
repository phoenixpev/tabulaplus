<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Exports\ExportConfig;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;
use ZipArchive;

final class ConditionalFormattingExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }

    public function test_xlsx_export_applies_argb_fills_and_bold_when_enabled_and_skips_masked_columns(): void
    {
        Order::create([
            'order_number' => 'ORD-LOW',
            'status' => 'completed',
            'amount_cents' => 2500,
            'internal_secret' => '4111-1111-1111',
        ]);
        Order::create([
            'order_number' => 'ORD-HIGH',
            'status' => 'pending',
            'amount_cents' => 15000,
            'internal_secret' => '4111-2222-2222',
        ]);

        Route::table('/cf-exp-styled', CfStyledExportOrdersTable::class)->name('cf.exp.styled');
        Route::table('/cf-exp-unstyled', CfUnstyledExportOrdersTable::class)->name('cf.exp.unstyled');

        $user = new GenericUser(['id' => 1, 'name' => 'Exporter']);

        // 1. Styled XLSX export using PresetView with formatting rules
        $res = $this->actingAs($user)->postJson('/cf-exp-styled/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'amount_cents', 'ssn'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['view' => 'preset:risk_highlight'],
        ])->assertOk();

        $styledXml = $this->extractXlsxXml($res->streamedContent(), 'xl/styles.xml');
        $sheetXml = $this->extractXlsxXml($res->streamedContent(), 'xl/worksheets/sheet1.xml');

        // Danger fill FFF1F2 and font 9F1239 + bold (<b/>) applied for matching high-value row!
        $this->assertStringContainsString('rgb="FFF1F2"', $styledXml);
        $this->assertStringContainsString('rgb="FF9F1239"', $styledXml);
        $this->assertStringContainsString('<b/>', $styledXml);

        // Verify the ssn column (col D, index 3) stays default style 0 even with exportUnmasked(true)!
        $this->assertMatchesRegularExpression('/<c r="A3"[^>]*s="[1-9]\d*"/', $sheetXml);
        $this->assertMatchesRegularExpression('/<c r="D3"[^>]*s="0"/', $sheetXml);

        // Row 2 (ORD-LOW) does not match -> stays style 0 (or no fill)
        $this->assertDoesNotMatchRegularExpression('/<c r="A2"[^>]*s="[1-9]\d*"/', $sheetXml);

        // 2. CSV export ignores formatting_context cleanly
        $csvRes = $this->actingAs($user)->postJson('/cf-exp-styled/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['view' => 'preset:risk_highlight'],
        ])->assertOk();
        $csv = $csvRes->streamedContent();
        $this->assertStringContainsString('ORD-HIGH', $csv);
        $this->assertStringContainsString('ORD-LOW', $csv);

        // 3. When allowExportStyling = false, XLSX output omits conditional formatting fills completely
        $unstyledRes = $this->actingAs($user)->postJson('/cf-exp-unstyled/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['view' => 'preset:risk_highlight'],
        ])->assertOk();

        $unstyledXml = $this->extractXlsxXml($unstyledRes->streamedContent(), 'xl/styles.xml');
        $this->assertStringNotContainsString('FFF1F2', $unstyledXml);
        $this->assertStringNotContainsString('FF9F1239', $unstyledXml);
    }

    public function test_queued_xlsx_export_serializes_sanitized_rules_and_applies_styles(): void
    {
        Order::create([
            'order_number' => 'Q-HIGH',
            'status' => 'pending',
            'amount_cents' => 20000,
        ]);

        Route::table('/cf-exp-queued', CfQueuedStyledExportOrdersTable::class)->name('cf.exp.queued');
        $user = new GenericUser(['id' => 2, 'name' => 'Queued Exporter']);

        // Save personal formatting rules in DB preferences
        $this->actingAs($user)->postJson('/cf-exp-queued/set', [
            'operation' => 'save_preferences',
            'columns' => ['visible' => ['order_number', 'status', 'amount_cents'], 'order' => ['order_number', 'status', 'amount_cents']],
            'formatting_rules' => [
                ConditionalFormattingRule::cell('q_cell', 'High Cell', 'amount_cents')
                    ->when('amount_cents', '>=', 100)
                    ->palette('emerald')
                    ->emphasis('tinted')
                    ->fontWeight('bold')
                    ->toArray(),
            ],
        ])->assertOk();

        $init = $this->actingAs($user)->postJson('/cf-exp-queued/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $exportId = (string) $init->json('export_id');

        $status = $this->actingAs($user)->getJson("/cf-exp-queued/export/{$exportId}")
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $downloadUrl = (string) $status->json('download_url');
        $download = $this->actingAs($user)->get($downloadUrl)->assertOk();
        $content = $download->streamedContent();
        $stylesXml = $this->extractXlsxXml($content, 'xl/styles.xml');

        // Emerald tinted fill D1FAE5 + font 065F46 + bold
        $this->assertStringContainsString('rgb="D1FAE5"', $stylesXml);
        $this->assertStringContainsString('rgb="FF065F46"', $stylesXml);
        $this->assertStringContainsString('<b/>', $stylesXml);
    }

    public function test_xlsx_export_respects_php_wins_precedence(): void
    {
        Order::create([
            'order_number' => 'ORD-PHP',
            'status' => 'pending',
            'amount_cents' => 15000,
            'is_priority' => true,
        ]);

        Route::table('/cf-exp-php-wins', CfPhpWinsExportOrdersTable::class)->name('cf.exp.phpwins');
        $user = new GenericUser(['id' => 3, 'name' => 'Precedence User']);

        $res = $this->actingAs($user)->postJson('/cf-exp-php-wins/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['view' => 'preset:danger_row'],
        ])->assertOk();

        $stylesXml = $this->extractXlsxXml($res->streamedContent(), 'xl/styles.xml');
        // PHP rowTone('warning') -> FFFBEB / 92400E wins over user danger rule FFF1F2
        $this->assertStringContainsString('rgb="FFFBEB"', $stylesXml);
        $this->assertStringNotContainsString('FFF1F2', $stylesXml);
    }

    public function test_collection_datasource_xlsx_export_merge_strategy_and_non_exportable_column_exclusion(): void
    {
        Route::table('/cf-exp-collection', CfCollectionStyledExportTable::class)->name('cf.exp.collection');
        $user = new GenericUser(['id' => 4, 'name' => 'Collection User']);

        $res = $this->actingAs($user)->postJson('/cf-exp-collection/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['code', 'status'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['view' => 'preset:merged_styles'],
        ])->assertOk();

        $stylesXml = $this->extractXlsxXml($res->streamedContent(), 'xl/styles.xml');
        // Merge folds danger (FFF1F2) + bold (<b/>) + line_through (<strike/>), while non-exportable column rule does NOT add emerald (D1FAE5).
        $this->assertStringContainsString('rgb="FFF1F2"', $stylesXml);
        $this->assertStringContainsString('<b/>', $stylesXml);
        $this->assertStringContainsString('<strike/>', $stylesXml);
        $this->assertStringNotContainsString('D1FAE5', $stylesXml);
    }

    private function extractXlsxXml(string $binary, string $entryName): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'cf_xlsx_');
        $this->assertNotFalse($temp);
        file_put_contents($temp, $binary);

        $zip = new ZipArchive;
        $opened = $zip->open($temp);
        $this->assertTrue($opened === true, 'Failed to open generated XLSX archive.');

        $xml = $zip->getFromName($entryName);
        $zip->close();
        @unlink($temp);

        $this->assertIsString($xml);

        return $xml;
    }
}

final class CfStyledExportOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_styled_export_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status'),
            MoneyColumn::make('amount_cents')->currency('USD'),
            Column::make('ssn')->attribute('internal_secret')->component(MaskedTextCell::make()->exportUnmasked(true)),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('risk_highlight', 'Risk Highlight')
                ->formattingRules([
                    ConditionalFormattingRule::row('high_val', 'High Value')
                        ->when('amount_cents', '>=', 100)
                        ->tone('danger')
                        ->fontWeight('bold'),
                    // Tampered/sneaked rule on MaskedTextCell must be ignored in export styling even with exportUnmasked(true)!
                    ConditionalFormattingRule::cell('sneaked_ssn', 'SSN Oracle', 'ssn')
                        ->when('ssn', 'starts_with', '4111')
                        ->tone('info'),
                ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['xlsx', 'csv']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                precedence: FormattingPrecedence::UserWins,
                mergeStrategy: FormattingMergeStrategy::FirstMatch,
                allowExportStyling: true,
            );
    }
}

final class CfUnstyledExportOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_unstyled_export_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status'),
            MoneyColumn::make('amount_cents')->currency('USD'),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('risk_highlight', 'Risk Highlight')
                ->formattingRules([
                    ConditionalFormattingRule::row('high_val', 'High Value')
                        ->when('amount_cents', '>=', 100)
                        ->tone('danger')
                        ->fontWeight('bold'),
                ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['xlsx']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                allowExportStyling: false,
            );
    }
}

final class CfQueuedStyledExportOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_queued_styled_export_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status'),
            MoneyColumn::make('amount_cents')->currency('USD'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx'])
            ->mode(ExecutionMode::Queued);
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(
            enabled: true,
            allowExportStyling: true,
        );
    }
}

final class CfPhpWinsExportOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_php_wins_export_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD'),
        ];
    }

    public function rowTone(mixed $row): ?string
    {
        return $row->is_priority ? 'warning' : null;
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('danger_row', 'Danger Row')
                ->formattingRules([
                    ConditionalFormattingRule::row('r1', 'High')
                        ->when('amount_cents', '>=', 100)
                        ->tone('danger'),
                ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['xlsx']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                precedence: FormattingPrecedence::PhpWins,
                mergeStrategy: FormattingMergeStrategy::FirstMatch,
                allowExportStyling: true,
            );
    }
}

final class CfCollectionStyledExportTable extends AbstractTable
{
    public function name(): string
    {
        return 'cf_collection_styled_export';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'code' => 'C-100', 'status' => 'cancelled', 'internal_score' => 999],
            ['id' => 2, 'code' => 'C-200', 'status' => 'ok', 'internal_score' => 10],
        ], 'id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('code'),
            BadgeColumn::make('status'),
            Column::make('internal_score')->exportable(false),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('merged_styles', 'Merged Styles')
                ->formattingRules([
                    ConditionalFormattingRule::row('r_danger', 'Cancelled')
                        ->when('status', '=', 'cancelled')
                        ->tone('danger')
                        ->priority(0),
                    ConditionalFormattingRule::cell('c_strike', 'Strike Code', 'code')
                        ->when('status', '=', 'cancelled')
                        ->fontWeight('bold')
                        ->textDecoration('line_through')
                        ->priority(1),
                    // References exportable(false) column -> must be ignored during export styling!
                    ConditionalFormattingRule::row('r_non_exportable', 'Hidden Export Col')
                        ->when('internal_score', '>', 500)
                        ->palette('emerald')
                        ->priority(2),
                ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['xlsx']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                precedence: FormattingPrecedence::UserWins,
                mergeStrategy: FormattingMergeStrategy::Merge,
                allowExportStyling: true,
            );
    }
}
