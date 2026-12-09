<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableExportRequested;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportReasonConfig;
use Tabula\Testing\InteractsWithTables;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExportGovernanceReasonTest extends TestCase
{
    use InteractsWithTables;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);

        $migration = require __DIR__.'/../../database/migrations/create_tabula_export_audits_table.php.stub';
        $migration->up();
    }

    public function test_required_reason_presets_validation_and_persistence_in_events_headers_and_audit_ledger(): void
    {
        Event::fake([TableExportRequested::class]);

        Order::create(['order_number' => 'RSN-1', 'status' => 'pending', 'amount_cents' => 1200]);

        Route::table('/gov-reason', ReasonRequiredOrdersTable::class)->name('gov.reason');

        $user = new GenericUser(['id' => 11, 'email' => 'analyst@acme.test', 'name' => 'Alice']);
        $this->actingAs($user);

        // 1. Schema exposes governance.reason metadata.
        $schemaRes = $this->getJson('/gov-reason')->assertOk();
        $schemaRes->assertJsonPath('schema.exports.governance.reason.required', true)
            ->assertJsonPath('schema.exports.governance.reason.min_length', 12)
            ->assertJsonPath('schema.exports.governance.reason.max_length', 200)
            ->assertJsonPath('schema.exports.governance.reason.allow_custom_reason', false)
            ->assertJsonPath('schema.exports.governance.reason.presets.0.code', 'reporting')
            ->assertJsonPath('schema.exports.governance.reason.presets.0.requires_note', false)
            ->assertJsonPath('schema.exports.governance.reason.presets.1.code', 'legal_discovery')
            ->assertJsonPath('schema.exports.governance.reason.presets.1.requires_note', true);

        // 2. Missing reason_code -> 422 on reason_code.
        $this->postJson('/gov-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_code']);

        // 3. Unknown preset when allowCustomReason(false) -> 422 on reason_code.
        $this->postJson('/gov-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'other',
            'reason_note' => 'Custom note longer than twelve chars',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_code']);

        // 4. Preset requiring note rejects missing and too-short/whitespace notes -> 422 on reason_note.
        $this->postJson('/gov-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'legal_discovery',
            'reason_note' => '   short   ',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        // 5. Max length violation -> 422 on reason_note.
        $this->postJson('/gov-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'legal_discovery',
            'reason_note' => str_repeat('x', 201),
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        // 6. Preset NOT in requireNoteWhenPreset succeeds without a note.
        $this->table(ReasonRequiredOrdersTable::class)
            ->withExportReason('reporting')
            ->export('csv', 'filtered', [], ['order_number'])
            ->assertOk();

        // 7. Preset in requireNoteWhenPreset with valid note writes to event, CSV header, and tabula_export_audits.
        $csvRes = $this->postJson('/gov-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'legal_discovery',
            'reason_note' => 'Subpoena case #9941 audit review',
        ])->assertOk();

        $csv = $csvRes->streamedContent();
        $this->assertStringContainsString('Reason,"legal_discovery — Subpoena case #9941 audit review"', $csv);
        $this->assertStringContainsString('Export Fingerprint', $csv);

        Event::assertDispatched(TableExportRequested::class, static function (TableExportRequested $event): bool {
            return $event->audit !== null
                && $event->audit->reasonCode === 'legal_discovery'
                && $event->audit->reasonNote === 'Subpoena case #9941 audit review';
        });

        $auditRow = DB::table('tabula_export_audits')
            ->where('reason_code', 'legal_discovery')
            ->first();

        $this->assertNotNull($auditRow);
        $this->assertSame('Subpoena case #9941 audit review', $auditRow->reason_note);
        $this->assertSame('completed', $auditRow->status);
        $this->assertSame('user:11', $auditRow->actor_id);

        // 8. Metadata header also works in XLSX output.
        $xlsxRes = $this->postJson('/gov-reason/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'legal_discovery',
            'reason_note' => 'Subpoena case #9941 xlsx verification',
        ])->assertOk();

        $tempXlsx = sys_get_temp_dir().'/tabula_reason_'.uniqid('', true).'.xlsx';
        file_put_contents($tempXlsx, $xlsxRes->streamedContent());

        try {
            $reader = new Reader;
            $reader->open($tempXlsx);
            $cells = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells[] = $row->toArray();
                }

                break;
            }

            $reader->close();
            $flat = json_encode($cells, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Subpoena case #9941 xlsx verification', $flat);
        } finally {
            @unlink($tempXlsx);
        }
    }

    public function test_custom_reason_and_optional_reason_modes_behave_per_contract(): void
    {
        Order::create(['order_number' => 'RSN-2', 'status' => 'pending', 'amount_cents' => 500]);

        Route::table('/gov-custom-reason', ReasonCustomAndOptionalTable::class)->name('gov.custom_reason');
        Route::table('/gov-no-presets', ReasonRequiredNoPresetsTable::class)->name('gov.no_presets');

        $user = new GenericUser(['id' => 12]);
        $this->actingAs($user);

        // Optional mode allows empty reason entirely.
        $this->postJson('/gov-custom-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        // Optional mode with preset requiring note still enforces note & min length.
        $this->postJson('/gov-custom-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'incident',
            'reason_note' => 'tiny',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        // allowCustomReason(true) permits 'other' with valid note and omits Reason from header when includeInMetadataHeader(false).
        $customCsv = $this->postJson('/gov-custom-reason/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_code' => 'other',
            'reason_note' => 'Ad-hoc finance check #102',
        ])->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Ad-hoc finance check #102', $customCsv);

        // Required without presets requires reason_note directly.
        $this->postJson('/gov-no-presets/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        $this->postJson('/gov-no-presets/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
            'reason_note' => 'Quarterly reconciliation ticket #412',
        ])->assertOk();
    }
}

final class ReasonRequiredOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->withMetadataHeader()
            ->governance(
                ExportGovernanceConfig::make()
                    ->reason(
                        ExportReasonConfig::make()
                            ->required()
                            ->minLength(12)
                            ->maxLength(200)
                            ->presets([
                                'reporting' => 'Scheduled internal reporting',
                                'legal_discovery' => 'Legal or regulatory request',
                            ])
                            ->allowCustomReason(false)
                            ->requireNoteWhenPreset(['legal_discovery'])
                            ->includeInMetadataHeader(true)
                    )
                    ->audit(enabled: true, store: 'database')
            );
    }
}

final class ReasonCustomAndOptionalTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->withMetadataHeader()
            ->governance(
                ExportGovernanceConfig::make()
                    ->reason(
                        ExportReasonConfig::make()
                            ->optional()
                            ->minLength(10)
                            ->presets(['incident' => 'Security incident'])
                            ->allowCustomReason(true)
                            ->requireNoteWhenPreset(['incident'])
                            ->includeInMetadataHeader(false)
                    )
            );
    }
}

final class ReasonRequiredNoPresetsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->governance(
                ExportGovernanceConfig::make()
                    ->reason(
                        ExportReasonConfig::make()
                            ->required()
                            ->minLength(10)
                    )
            );
    }
}
