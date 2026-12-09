<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExportGovernanceRedactionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
    }

    protected function tearDown(): void
    {
        RedactedOrdersTable::$mode = ExecutionMode::Sync;
        RedactedOrdersTable::$profileOverride = null;

        parent::tearDown();
    }

    public function test_role_based_redaction_profiles_hash_salts_masked_cells_and_fail_closed_guards(): void
    {
        $customer = Customer::create(['name' => 'John Doe', 'email' => 'john.doe@domain.com']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-RED-1',
            'status' => 'pending',
            'notes' => 'CUST-998877',
            'internal_secret' => '987-65-4321',
        ]);

        Route::table('/redacted-orders', RedactedOrdersTable::class)->name('redacted.orders');

        $standardUser = new GenericUser(['id' => 1, 'role' => 'standard']);
        $analystUser = new GenericUser(['id' => 2, 'role' => 'analyst']);
        $complianceUser = new GenericUser(['id' => 3, 'role' => 'compliance-officer']);

        // 1. Standard user schema omits ssn and marks email/customer_ref/notes redactions; custom Closure serializes as 'static'.
        $schemaRes = $this->actingAs($standardUser)->getJson('/redacted-orders')->assertOk();
        $schemaRes->assertJsonPath('schema.exports.governance.redaction_profile', 'standard')
            ->assertJsonPath('schema.exports.governance.redaction_profile_label', 'Standard (PII Masked)')
            ->assertJsonPath('schema.exports.governance.column_redactions.email', 'partial_mask')
            ->assertJsonPath('schema.exports.governance.column_redactions.notes', 'hash')
            ->assertJsonPath('schema.exports.governance.column_redactions.ssn', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.phone_masked', 'mask')
            ->assertJsonPath('schema.exports.governance.column_redactions.custom_note', 'static');

        // Requesting omitted column 'ssn' explicitly -> 422.
        $this->actingAs($standardUser)->postJson('/redacted-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'ssn'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // Exporting permitted columns applies partial mask, keyed HMAC hash, MaskedTextCell mask, static & custom redaction.
        config()->set('tabula.exports.governance.hash_salt', 'salt-alpha');
        $csvAlpha = $this->actingAs($standardUser)->postJson('/redacted-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'email', 'notes', 'phone_masked', 'static_secret', 'custom_note'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $expectedHashAlpha = substr(hash_hmac('sha256', 'CUST-998877', 'salt-alpha'), 0, 16);
        $this->assertStringContainsString('ORD-RED-1', $csvAlpha);
        $this->assertStringContainsString('j***@d***.com', $csvAlpha);
        $this->assertStringContainsString($expectedHashAlpha, $csvAlpha);
        $this->assertStringContainsString('MASKED:4321', $csvAlpha);
        $this->assertStringContainsString('[REDACTED]', $csvAlpha);
        $this->assertStringContainsString('CUSTOM:ORD-RED-1', $csvAlpha);
        $this->assertStringNotContainsString('john.doe@domain.com', $csvAlpha);
        $this->assertStringNotContainsString('CUST-998877', $csvAlpha);
        $this->assertStringNotContainsString('987-65-4321', $csvAlpha);

        // Different hash salt produces different digest.
        config()->set('tabula.exports.governance.hash_salt', 'salt-beta');
        $csvBeta = $this->actingAs($standardUser)->postJson('/redacted-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['notes'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $expectedHashBeta = substr(hash_hmac('sha256', 'CUST-998877', 'salt-beta'), 0, 16);
        $this->assertNotSame($expectedHashAlpha, $expectedHashBeta);
        $this->assertStringContainsString($expectedHashBeta, $csvBeta);

        // 2. Analyst profile gets hashed MaskedTextCell (raw extracted BEFORE MaskedTextCell bullet masking) and never raw plaintext!
        $csvAnalyst = $this->actingAs($analystUser)->postJson('/redacted-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['phone_masked'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $expectedPhoneHash = substr(hash_hmac('sha256', '987-65-4321', 'salt-beta'), 0, 16);
        $this->assertStringContainsString($expectedPhoneHash, $csvAnalyst);
        $this->assertStringNotContainsString('987-65-4321', $csvAnalyst);
        $this->assertStringNotContainsString('MASKED:', $csvAnalyst);

        // 3. Compliance officer receives unmasked plaintext.
        $csvCompliance = $this->actingAs($complianceUser)->postJson('/redacted-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'email', 'notes', 'ssn', 'phone_masked'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString('john.doe@domain.com', $csvCompliance);
        $this->assertStringContainsString('CUST-998877', $csvCompliance);
        $this->assertStringContainsString('987-65-4321', $csvCompliance);

        // 4. Fail-closed: profile resolver throwing, returning unknown name, or unauthorized profile returns 403.
        foreach (['throw', 'unknown_profile', 'compliance_full'] as $badProfile) {
            RedactedOrdersTable::$profileOverride = $badProfile;
            $this->actingAs($standardUser)->postJson('/redacted-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(403)->assertJsonPath('code', 'export_governance_forbidden');
        }
    }

    public function test_masked_text_cell_never_upgrades_to_plaintext_without_explicit_allow_unmasking_opt_in(): void
    {
        Order::create([
            'order_number' => 'ORD-FAILCLOSED',
            'internal_secret' => 'TOP-SECRET-VALUE',
        ]);

        Route::table('/masked-upgrade-guard', MaskedUpgradeGuardTable::class)->name('masked.upgrade.guard');

        $user = new GenericUser(['id' => 1]);
        $csv = $this->actingAs($user)->postJson('/masked-upgrade-guard/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString('ORD-FAILCLOSED', $csv);
        $this->assertStringNotContainsString('TOP-SECRET-VALUE', $csv);
        $this->assertStringContainsString('••••ALUE', $csv);

        // Even permissive profile without maskMaskedCells() or allowUnmaskingMaskedCells() omits MaskedTextCell columns!
        Route::table('/masked-omit-guard', MaskedOmitWithoutMaskOptInTable::class)->name('masked.omit.guard');
        $schema = $this->actingAs($user)->getJson('/masked-omit-guard')->assertOk();
        $schema->assertJsonPath('schema.exports.governance.column_redactions.internal_secret', 'omit');

        $this->actingAs($user)->postJson('/masked-omit-guard/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
    }

    public function test_queued_eloquent_and_datasource_exports_freeze_redaction_plan_and_exclude_redacted_xlsx_lookup_sheets(): void
    {
        $customer = Customer::create(['name' => 'Jane Roe', 'email' => 'jane.roe@domain.com']);
        Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-Q-1',
            'status' => 'pending',
            'notes' => 'REF-555',
            'internal_secret' => '111-22-3333',
        ]);

        Route::table('/redacted-orders', RedactedOrdersTable::class)->name('redacted.orders');
        Route::table('/redacted-ds', RedactedDataSourceTable::class)->name('redacted.ds');

        $standardUser = new GenericUser(['id' => 1, 'role' => 'standard']);

        // Queued Eloquent XLSX export: verify GenerateTableExportJob serializes cleanly (zero Closures) and omits redacted XLSX lookup sheets!
        RedactedOrdersTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $init = $this->actingAs($standardUser)->postJson('/redacted-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'email', 'status', 'custom_note'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $capturedJob = null;
        Queue::assertPushed(GenerateTableExportJob::class, static function (GenerateTableExportJob $job) use (&$capturedJob): bool {
            $capturedJob = $job;

            return true;
        });

        $this->assertInstanceOf(GenerateTableExportJob::class, $capturedJob);
        $this->assertNotNull($capturedJob->redactionPlan);
        $this->assertSame('standard', $capturedJob->redactionPlan->profileName);
        /** @var GenerateTableExportJob $unserializedJob */
        $unserializedJob = unserialize(serialize($capturedJob));
        $this->app->call([$unserializedJob, 'handle']);

        $statusRes = $this->actingAs($standardUser)->getJson((string) $init->json('status_url'))->assertOk();
        $statusRes->assertJsonPath('status', 'completed');

        $downloadRes = $this->actingAs($standardUser)->get((string) $statusRes->json('download_url'))->assertOk();
        $tempXlsx = sys_get_temp_dir().'/tabula_redacted_'.uniqid('', true).'.xlsx';
        file_put_contents($tempXlsx, $downloadRes->streamedContent());

        try {
            $reader = new Reader;
            $reader->open($tempXlsx);
            $sheetNames = [];
            $primaryRows = [];

            foreach ($reader->getSheetIterator() as $index => $sheet) {
                $sheetNames[] = $sheet->getName();

                if ($index === 1) {
                    foreach ($sheet->getRowIterator() as $row) {
                        $primaryRows[] = $row->toArray();
                    }
                }
            }

            $reader->close();

            // 'status' has strategy 'allow' -> Ref_Status lookup sheet IS included; 'email' has strategy 'partial_mask' -> Ref_Email lookup sheet MUST NOT be included!
            $this->assertContains('Ref_Status', $sheetNames);
            $this->assertNotContains('Ref_Email', $sheetNames);
            $this->assertNotContains('Ref_Ssn', $sheetNames);

            $flatPrimary = json_encode($primaryRows, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('j***@d***.com', $flatPrimary);
            $this->assertStringContainsString('CUSTOM:ORD-Q-1', $flatPrimary);
            $this->assertStringNotContainsString('jane.roe@domain.com', $flatPrimary);
        } finally {
            @unlink($tempXlsx);
        }

        // Queued custom DataSource export applies exact same frozen ExportRedactionPlan!
        $dsInit = $this->actingAs($standardUser)->postJson('/redacted-ds/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['code', 'secret_email'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        Queue::assertPushed(GenerateTableExportJob::class, 2);
        $pushed = Queue::pushedJobs()[GenerateTableExportJob::class];
        /** @var GenerateTableExportJob $dsJob */
        $dsJob = unserialize(serialize($pushed[1]['job']));
        $this->app->call([$dsJob, 'handle']);

        $dsStatus = $this->actingAs($standardUser)->getJson((string) $dsInit->json('status_url'))->assertOk();
        $dsCsv = $this->actingAs($standardUser)->get((string) $dsStatus->json('download_url'))->assertOk()->streamedContent();

        $this->assertStringContainsString('DS-1', $dsCsv);
        $this->assertStringContainsString('a***@e***.org', $dsCsv);
        $this->assertStringNotContainsString('alice@example.org', $dsCsv);
    }
}

final class RedactedOrdersTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public static ?string $profileOverride = null;

    public function query(): Builder
    {
        return Order::query()->with('customer');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('email', 'Email')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::PartialMask),
            Column::make('status', 'Status')
                ->component(SelectCell::make()->options(['pending' => 'Pending', 'completed' => 'Completed'])),
            TextColumn::make('notes', 'Customer Ref')
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::Hash),
            Column::make('ssn', 'SSN')
                ->component(
                    MaskedTextCell::make()
                        ->exportUnmasked(static fn (Request $r): bool => ($r->user()->role ?? null) === 'compliance-officer')
                )
                ->attribute('internal_secret')
                ->sensitive('pii'),
            Column::make('phone_masked', 'Masked Phone')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()
                        ->maskUsing(static fn (string $v): string => 'MASKED:'.substr($v, -4))
                        ->exportUnmasked(static fn (Request $r): bool => ($r->user()->role ?? null) === 'compliance-officer')
                )
                ->sensitive('pii'),
            TextColumn::make('static_secret', 'Static Secret')
                ->value(static fn (): string => 'SECRET-XYZ')
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::StaticPlaceholder),
            TextColumn::make('custom_note', 'Custom Redacted')
                ->value(static fn (Order $o): string => $o->order_number)
                ->sensitive('pii')
                ->exportRedaction(static fn (mixed $v): string => 'CUSTOM:'.$v),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->lookupSheet(XlsxLookupSheet::make('email', 'Ref_Email', ['leaked@domain.com']))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('standard')
                            ->label('Standard (PII Masked)')
                            ->defaultForSensitive(RedactionStrategy::PartialMask)
                            ->column('notes', RedactionStrategy::Hash)
                            ->column('ssn', RedactionStrategy::Omit)
                            ->column('phone_masked', RedactionStrategy::Mask)
                            ->column('static_secret', RedactionStrategy::StaticPlaceholder)
                            ->column('custom_note', static fn (mixed $v): string => 'CUSTOM:'.$v)
                            ->maskMaskedCells(),

                        ExportRedactionProfile::make('analyst_pseudonymized')
                            ->label('Analyst (Hashed)')
                            ->defaultForSensitive(RedactionStrategy::Hash)
                            ->column('ssn', RedactionStrategy::Omit)
                            ->maskMaskedCells(),

                        ExportRedactionProfile::make('compliance_full')
                            ->label('Compliance (Unmasked)')
                            ->authorize(static fn (Request $r): bool => ($r->user()->role ?? null) === 'compliance-officer')
                            ->defaultForSensitive(RedactionStrategy::Allow)
                            ->allowUnmaskingMaskedCells(),
                    ])
                    ->resolveRedactionProfile(static function (Request $request): string {
                        if (self::$profileOverride === 'throw') {
                            throw new RuntimeException('Simulated resolver failure');
                        }

                        if (self::$profileOverride !== null) {
                            return self::$profileOverride;
                        }

                        return match ($request->user()->role ?? null) {
                            'compliance-officer' => 'compliance_full',
                            'analyst' => 'analyst_pseudonymized',
                            default => 'standard',
                        };
                    })
            );
    }
}

final class MaskedUpgradeGuardTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('internal_secret')
                ->component(MaskedTextCell::make()->exportUnmasked(false))
                ->sensitive('pii'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('permissive_without_unmask')
                            ->defaultForSensitive(RedactionStrategy::Allow)
                            ->maskMaskedCells(), // Note: allowUnmaskingMaskedCells() is NOT set!
                    ])
                    ->resolveRedactionProfile('permissive_without_unmask')
            );
    }
}

final class MaskedOmitWithoutMaskOptInTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('internal_secret')
                ->component(MaskedTextCell::make()->exportUnmasked(false))
                ->sensitive('pii'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('no_mask_optin')
                            ->defaultForSensitive(RedactionStrategy::Allow),
                    ])
                    ->resolveRedactionProfile('no_mask_optin')
            );
    }
}

final class RedactedDataSourceTable extends AbstractTable
{
    public function columns(): array
    {
        return [
            TextColumn::make('code'),
            TextColumn::make('secret_email')->sensitive('pii')->exportRedaction(RedactionStrategy::PartialMask),
        ];
    }

    public function dataSource(): ?DataSource
    {
        return new class implements DataSource
        {
            /** @var list<array{id: string, code: string, secret_email: string}> */
            private array $rows = [
                ['id' => '1', 'code' => 'DS-1', 'secret_email' => 'alice@example.org'],
            ];

            public function capabilities(): DataSourceCapabilities
            {
                return new DataSourceCapabilities;
            }

            public function execute(object $context): DataSourceResult
            {
                return new DataSourceResult(
                    rows: new Collection($this->rows),
                    mode: PaginationMode::Offset,
                    currentPage: 1,
                    perPage: 10,
                    total: count($this->rows),
                    totalIsEstimate: false,
                    totalCapped: false,
                    lastPage: 1,
                    from: 1,
                    to: 1,
                );
            }

            public function findRow(string $rowKey, object $context): mixed
            {
                return $this->rows[0];
            }

            public function cursor(object $context): iterable
            {
                return $this->rows;
            }

            public function summarize(object $context, array $summaries): array
            {
                return [];
            }

            public function groupCounts(object $context, object $group, array $summaries): array
            {
                return [];
            }

            public function tabCounts(object $context, array $tabs): array
            {
                return [];
            }

            public function chartSeries(object $context, array $charts): array
            {
                return [];
            }

            public function distinctOptions(object $context, string $column, string $search, int $limit): array
            {
                return [];
            }
        };
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('standard')->defaultForSensitive(RedactionStrategy::PartialMask),
                    ])
                    ->resolveRedactionProfile('standard')
            );
    }
}
